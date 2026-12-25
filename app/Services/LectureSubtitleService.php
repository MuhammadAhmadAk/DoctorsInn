<?php

namespace App\Services;

use App\Models\LectureSubtitle;
use App\Models\LectureVideo;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class LectureSubtitleService
{
    /**
     * Validate and normalise an uploaded subtitle file. Both WebVTT and SRT
     * are accepted; SRT is converted to WebVTT so every browser and Video.js
     * receives a single, safe playback format.
     *
     * @return array{content: string, source_format: string}
     */
    public function validateFile(UploadedFile $file): array
    {
        if (! $file->isValid()) {
            $this->failFile('The subtitle upload did not complete. Please try again.');
        }

        $extension = strtolower((string) $file->getClientOriginalExtension());
        if (! in_array($extension, ['vtt', 'srt'], true)) {
            $this->failFile('Only WebVTT (.vtt) and SubRip (.srt) subtitle files are allowed.');
        }

        $maxKb = max(16, (int) config('video.subtitle_max_kb', 512));
        $size = (int) $file->getSize();
        if ($size <= 0) {
            $this->failFile('The subtitle file is empty.');
        }
        if ($size > $maxKb * 1024) {
            $this->failFile('The subtitle file must not be larger than ' . $maxKb . ' KB.');
        }

        $realPath = $file->getRealPath();
        $raw = $realPath ? @file_get_contents($realPath) : false;
        if ($raw === false || $raw === '') {
            $this->failFile('The subtitle file could not be read.');
        }

        if (strpos($raw, "\0") !== false || preg_match('/^(MZ|ELF|PK\x03\x04|%PDF)/', $raw)) {
            $this->failFile('The uploaded file does not contain plain-text subtitle data.');
        }

        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $raw)) {
            $this->failFile('The subtitle file contains unsupported binary control characters.');
        }

        $text = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
        if (! mb_check_encoding($text, 'UTF-8')) {
            $this->failFile('The subtitle file must be UTF-8 encoded.');
        }

        if (preg_match('/<\?|<!DOCTYPE|<\s*\/?\s*(script|style|iframe|object|embed|html|body|svg|img|link|meta|form|input|video|audio|source)\b|javascript\s*:|vbscript\s*:/i', $text)) {
            $this->failFile('Executable, HTML, script or unrelated content is not allowed in subtitle files.');
        }

        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = rtrim($text, "\n") . "\n";

        if ($extension === 'vtt') {
            $content = $this->normaliseVtt($text);

            return ['content' => $content, 'source_format' => 'vtt'];
        }

        $content = $this->convertSrtToVtt($text);

        return ['content' => $content, 'source_format' => 'srt'];
    }

    public function create(LectureVideo $lecture, UploadedFile $file, string $languageCode, string $languageLabel, ?User $creator): LectureSubtitle
    {
        [$code, $label] = $this->validateLanguage($languageCode, $languageLabel);

        $duplicate = LectureSubtitle::query()
            ->where('lecture_video_id', $lecture->id)
            ->where('language_code', $code)
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages([
                'language_code' => ['A subtitle track for this language already exists on this lecture. Replace the existing track instead.'],
            ]);
        }

        $normalized = $this->validateFile($file);
        $path = $this->storeFile($lecture, $normalized['content']);

        try {
            return LectureSubtitle::create([
                'lecture_video_id' => $lecture->id,
                'created_by' => $creator?->id,
                'language_code' => $code,
                'language_label' => $label,
                'original_filename' => Str::limit(basename((string) $file->getClientOriginalName()), 240, ''),
                'file_path' => $path,
                'source_format' => $normalized['source_format'],
                'size_bytes' => strlen($normalized['content']),
            ]);
        } catch (Throwable $e) {
            $this->deleteDedicatedFile($path, (int) $lecture->id);
            throw $e;
        }
    }

    /**
     * Update a track's language metadata and/or replace its file.
     */
    public function update(LectureSubtitle $subtitle, string $languageCode, string $languageLabel, ?UploadedFile $file = null): LectureSubtitle
    {
        [$code, $label] = $this->validateLanguage($languageCode, $languageLabel);

        $conflict = LectureSubtitle::query()
            ->where('lecture_video_id', $subtitle->lecture_video_id)
            ->where('language_code', $code)
            ->where('id', '!=', $subtitle->id)
            ->exists();
        if ($conflict) {
            throw ValidationException::withMessages([
                'language_code' => ['Another subtitle track already uses this language on this lecture.'],
            ]);
        }

        $oldPath = $subtitle->file_path;
        $newPath = null;
        $updates = [
            'language_code' => $code,
            'language_label' => $label,
        ];

        if ($file) {
            $normalized = $this->validateFile($file);
            $newPath = $this->storeFile($subtitle->lecture, $normalized['content']);
            $updates['file_path'] = $newPath;
            $updates['source_format'] = $normalized['source_format'];
            $updates['size_bytes'] = strlen($normalized['content']);
            $updates['original_filename'] = Str::limit(basename((string) $file->getClientOriginalName()), 240, '');
        }

        try {
            DB::transaction(function () use ($subtitle, $updates) {
                $locked = LectureSubtitle::query()->whereKey($subtitle->id)->lockForUpdate()->first();
                if (! $locked) {
                    throw new RuntimeException('Subtitle track no longer exists.');
                }
                $locked->fill($updates)->save();
            });
        } catch (Throwable $e) {
            if ($newPath) {
                $this->deleteDedicatedFile($newPath, (int) $subtitle->lecture_video_id);
            }
            throw $e;
        }

        if ($newPath && $oldPath && $oldPath !== $newPath) {
            $this->deleteDedicatedFile($oldPath, (int) $subtitle->lecture_video_id);
            $this->cleanupDedicatedDirectory((int) $subtitle->lecture_video_id);
        }

        return $subtitle->fresh();
    }

    public function delete(LectureSubtitle $subtitle): void
    {
        $lectureId = (int) $subtitle->lecture_video_id;
        $path = $subtitle->file_path;

        $subtitle->delete();
        $this->deleteDedicatedFile($path, $lectureId);
        $this->cleanupDedicatedDirectory($lectureId);
    }

    /**
     * Remove every subtitle record and dedicated file for a lecture without
     * touching originals, HLS output or files belonging to other lectures.
     */
    public function deleteForLecture(LectureVideo $lecture): void
    {
        $subtitles = LectureSubtitle::query()
            ->where('lecture_video_id', $lecture->id)
            ->get();

        foreach ($subtitles as $subtitle) {
            $path = $subtitle->file_path;
            $subtitle->delete();
            $this->deleteDedicatedFile($path, (int) $lecture->id);
        }

        $this->cleanupDedicatedDirectory((int) $lecture->id);
    }

    /**
     * Signed, time-limited WebVTT URLs for the authorised playback response.
     *
     * @return array<int, array{id: int, language_code: string, language_label: string, type: string, src: string}>
     */
    public function playbackTracks(LectureVideo $video): array
    {
        $expiry = now()->addMinutes((int) config('video.playback_url_ttl_minutes', 180));

        return LectureSubtitle::query()
            ->where('lecture_video_id', $video->id)
            ->orderBy('language_label')
            ->get()
            ->map(function (LectureSubtitle $subtitle) use ($video, $expiry) {
                return [
                    'id' => (int) $subtitle->id,
                    'language_code' => $subtitle->language_code,
                    'language_label' => $subtitle->language_label,
                    'type' => 'text/vtt',
                    'src' => URL::temporarySignedRoute('lectures.subtitle', $expiry, [
                        'video' => $video->id,
                        'subtitle' => $subtitle->id,
                    ]),
                ];
            })
            ->values()
            ->all();
    }

    public function streamAbsolutePath(LectureSubtitle $subtitle): ?string
    {
        if (! $this->isDedicatedPath($subtitle->file_path, (int) $subtitle->lecture_video_id)) {
            return null;
        }

        $disk = Storage::disk(LectureVideo::diskName());
        if (! $disk->exists($subtitle->file_path)) {
            return null;
        }

        $path = $disk->path($subtitle->file_path);

        return is_file($path) ? $path : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function serialize(LectureSubtitle $subtitle): array
    {
        return [
            'id' => (int) $subtitle->id,
            'lecture_id' => (int) $subtitle->lecture_video_id,
            'language_code' => $subtitle->language_code,
            'language_label' => $subtitle->language_label,
            'original_filename' => $subtitle->original_filename,
            'source_format' => $subtitle->source_format,
            'size_bytes' => (int) $subtitle->size_bytes,
            'updated_at' => optional($subtitle->updated_at)->toIso8601String(),
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function validateLanguage(string $code, string $label): array
    {
        $code = strtolower(trim($code));
        $code = str_replace('_', '-', $code);
        $label = trim(strip_tags($label));

        if ($code === '' || strlen($code) > 12 || ! preg_match('/^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/', $code)) {
            throw ValidationException::withMessages([
                'language_code' => ['Use a valid language code such as en, ur or en-US.'],
            ]);
        }

        if ($label === '' || mb_strlen($label) > 80) {
            throw ValidationException::withMessages([
                'language_label' => ['Enter a language label between 1 and 80 characters.'],
            ]);
        }

        if (preg_match('/[\x00-\x1F\x7F<>]/', $label)) {
            throw ValidationException::withMessages([
                'language_label' => ['The language label contains invalid characters.'],
            ]);
        }

        return [$code, $label];
    }

    protected function storeFile(LectureVideo $lecture, string $content): string
    {
        $path = 'subtitles/' . (int) $lecture->id . '/' . (string) Str::uuid() . '.vtt';
        $disk = Storage::disk(LectureVideo::diskName());

        if (! $disk->put($path, $content)) {
            throw new RuntimeException('The subtitle file could not be stored.');
        }

        return $path;
    }

    protected function deleteDedicatedFile(?string $path, int $lectureId): void
    {
        if (! $path || ! $this->isDedicatedPath($path, $lectureId)) {
            return;
        }

        if (LectureSubtitle::query()->where('file_path', $path)->exists()) {
            return;
        }

        try {
            $disk = Storage::disk(LectureVideo::diskName());
            if ($disk->exists($path)) {
                $disk->delete($path);
            }
        } catch (Throwable $e) {
            // Old subtitle cleanup is best-effort and never removes unrelated media.
        }
    }

    protected function cleanupDedicatedDirectory(int $lectureId): void
    {
        $directory = 'subtitles/' . $lectureId;

        try {
            $disk = Storage::disk(LectureVideo::diskName());
            if ($disk->exists($directory) && $disk->files($directory) === [] && $disk->directories($directory) === []) {
                $disk->deleteDirectory($directory);
            }
        } catch (Throwable $e) {
            // Cleanup is best-effort and must not remove unrelated media.
        }
    }

    protected function isDedicatedPath(?string $path, int $lectureId): bool
    {
        if (! $path) {
            return false;
        }

        if (strpos($path, '..') !== false || strpos($path, '\\') !== false || strpos($path, "\0") !== false) {
            return false;
        }

        return (bool) preg_match('#^subtitles/' . $lectureId . '/[A-Za-z0-9-]+\.vtt$#', $path);
    }

    protected function normaliseVtt(string $text): string
    {
        $lines = explode("\n", rtrim($text, "\n"));
        $header = $lines[0] ?? '';
        if (! preg_match('/^WEBVTT(?:[ \t].*)?$/', $header)) {
            $this->failFile('The file is not a valid WebVTT subtitle: missing WEBVTT header.');
        }

        $index = 1;
        while ($index < count($lines) && trim($lines[$index]) !== '') {
            $index++;
        }
        $index++;

        $cueLines = array_slice($lines, $index);
        $cues = $this->parseCueBlocks($cueLines, false);

        if ($cues === []) {
            $this->failFile('The WebVTT file does not contain any valid subtitle cues.');
        }

        return "WEBVTT\n\n" . implode("\n\n", $cues) . "\n";
    }

    protected function convertSrtToVtt(string $text): string
    {
        $lines = explode("\n", rtrim($text, "\n"));
        $cues = $this->parseCueBlocks($lines, true);

        if ($cues === []) {
            $this->failFile('The SRT file does not contain any valid subtitle cues.');
        }

        return "WEBVTT\n\n" . implode("\n\n", $cues) . "\n";
    }

    /**
     * Parse WebVTT or SRT blocks into canonical WebVTT cue blocks. Cue
     * settings/position metadata are intentionally dropped to keep output
     * minimal and identical across formats.
     *
     * @param  array<int, string>  $lines
     * @return array<int, string>
     */
    protected function parseCueBlocks(array $lines, bool $isSrt): array
    {
        $blocks = [];
        $current = [];
        foreach ($lines as $line) {
            if (trim($line) === '') {
                if ($current !== []) {
                    $blocks[] = $current;
                    $current = [];
                }
                continue;
            }
            $current[] = rtrim($line, " \t");
        }
        if ($current !== []) {
            $blocks[] = $current;
        }

        $maxCues = max(1, (int) config('video.subtitle_max_cues', 5000));
        $cues = [];
        $timingPattern = $isSrt
            ? '/^(\d{2}:\d{2}:\d{2},\d{3})[ \t]*-->[ \t]*(\d{2}:\d{2}:\d{2},\d{3})(?:[ \t]+.*)?$/'
            : '/^((?:\d{2,}:)?\d{2}:\d{2}\.\d{3})[ \t]+-->[ \t]+((?:\d{2,}:)?\d{2}:\d{2}\.\d{3})(?:[ \t]+.*)?$/';

        foreach ($blocks as $block) {
            if ($block === []) {
                continue;
            }

            $first = ltrim($block[0]);
            if (! $isSrt && preg_match('/^(NOTE|STYLE|REGION)(?:[ \t]|$)/', $first)) {
                if (stripos($first, 'NOTE') !== 0) {
                    $this->failFile('WebVTT STYLE and REGION blocks are not supported.');
                }
                continue;
            }

            $timingIndex = null;
            if (count($block) >= 2 && preg_match($timingPattern, $block[1])) {
                $timingIndex = 1;
                $identifier = trim($block[0]);
                if ($identifier === '' || strlen($identifier) > 200 || strpos($identifier, '-->') !== false) {
                    $this->failFile('The subtitle file contains an invalid cue identifier.');
                }
            } elseif (preg_match($timingPattern, $block[0])) {
                $timingIndex = 0;
            } elseif ($isSrt && count($block) >= 3 && ctype_digit(trim($block[0])) && preg_match($timingPattern, $block[1])) {
                $timingIndex = 1;
            } else {
                $this->failFile('The subtitle file contains a block without a valid timing line.');
            }

            $textLines = array_slice($block, $timingIndex + 1);
            if ($textLines === []) {
                $this->failFile('Every subtitle cue must contain caption text.');
            }

            foreach ($textLines as $textLine) {
                $this->assertSafeCueText($textLine);
            }

            if (! preg_match($timingPattern, $block[$timingIndex], $matches)) {
                $this->failFile('The subtitle file contains an invalid timing line.');
            }

            $startRaw = $isSrt ? str_replace(',', '.', $matches[1]) : $matches[1];
            $endRaw = $isSrt ? str_replace(',', '.', $matches[2]) : $matches[2];
            $startMs = $this->timestampToMilliseconds($startRaw, $isSrt);
            $endMs = $this->timestampToMilliseconds($endRaw, $isSrt);

            if ($startMs === null || $endMs === null || $endMs <= $startMs) {
                $this->failFile('The subtitle file contains an invalid cue time range.');
            }

            $start = $this->formatVttTimestamp($startMs);
            $end = $this->formatVttTimestamp($endMs);
            $cues[] = $start . ' --> ' . $end . "\n" . implode("\n", $textLines);

            if (count($cues) > $maxCues) {
                $this->failFile('The subtitle file contains too many cues (maximum ' . $maxCues . ').');
            }
        }

        return $cues;
    }

    protected function timestampToMilliseconds(string $value, bool $isSrt): ?int
    {
        if ($isSrt) {
            if (! preg_match('/^(\d{2}):(\d{2}):(\d{2})\.(\d{3})$/', $value, $m)) {
                return null;
            }
            $hours = (int) $m[1];
            $minutes = (int) $m[2];
            $seconds = (int) $m[3];
            $ms = (int) $m[4];
        } elseif (preg_match('/^(\d{2,}):(\d{2}):(\d{2})\.(\d{3})$/', $value, $m)) {
            $hours = (int) $m[1];
            $minutes = (int) $m[2];
            $seconds = (int) $m[3];
            $ms = (int) $m[4];
        } elseif (preg_match('/^(\d{2}):(\d{2})\.(\d{3})$/', $value, $m)) {
            $hours = 0;
            $minutes = (int) $m[1];
            $seconds = (int) $m[2];
            $ms = (int) $m[3];
        } else {
            return null;
        }

        if ($minutes >= 60 || $seconds >= 60 || $hours > 999) {
            return null;
        }

        return ((($hours * 60 + $minutes) * 60) + $seconds) * 1000 + $ms;
    }

    protected function formatVttTimestamp(int $totalMs): string
    {
        $ms = $totalMs % 1000;
        $totalSeconds = intdiv($totalMs, 1000);
        $seconds = $totalSeconds % 60;
        $minutes = intdiv($totalSeconds, 60) % 60;
        $hours = intdiv($totalSeconds, 3600);

        return sprintf('%02d:%02d:%02d.%03d', $hours, $minutes, $seconds, $ms);
    }

    protected function assertSafeCueText(string $text): void
    {
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text)) {
            $this->failFile('The subtitle cue text contains unsupported control characters.');
        }

        if (strpos($text, '-->') !== false) {
            $this->failFile('The subtitle cue text contains an invalid timing separator.');
        }

        if (preg_match('/javascript\s*:|vbscript\s*:|data\s*:|<\s*\/?\s*(script|style|iframe|object|embed|html|body|svg|img|link|meta|form|input|a|video|audio|source)\b/i', $text)) {
            $this->failFile('HTML, script or executable markup is not allowed in subtitle cues.');
        }

        $allowedTag = '/<\/?(?:c|i|b|u|v|lang|ruby|rt)(?:\.[A-Za-z0-9_-]+)?(?:\s+[^<>]*)?>|<\d{2,}:\d{2}(?::\d{2})?\.\d{3}>/i';
        $stripped = preg_replace($allowedTag, '', $text);
        if ($stripped === null || strpos($stripped, '<') !== false) {
            $this->failFile('The subtitle cue text contains unsupported markup.');
        }
    }

    protected function failFile(string $message): void
    {
        throw ValidationException::withMessages(['file' => [$message]]);
    }
}
