<?php

namespace App\Services;

use App\Models\LectureVideo;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class VideoProcessingService
{
    /**
     * Resolve the configured ffmpeg/ffprobe binaries.
     *
     * @return array{ffmpeg: ?string, ffprobe: ?string}
     */
    public function binaryStatus(): array
    {
        return [
            'ffmpeg' => $this->resolveBinary(config('video.ffmpeg'), 'ffmpeg'),
            'ffprobe' => $this->resolveBinary(config('video.ffprobe'), 'ffprobe'),
        ];
    }

    /**
     * Containers browsers can play directly only when their metadata is also
     * verified locally; everything else needs the FFmpeg HLS pipeline.
     *
     * @return array<int, string>
     */
    public function directPlaybackExtensions(): array
    {
        return ['mp4', 'm4v', 'webm'];
    }

    public function isDirectPlaybackExtension(?string $extension): bool
    {
        return in_array(strtolower(ltrim((string) $extension, '.')), $this->directPlaybackExtensions(), true);
    }

    public function isDirectPlaybackPath(?string $path): bool
    {
        return $this->isDirectPlaybackExtension(pathinfo((string) $path, PATHINFO_EXTENSION));
    }

    /**
     * @return array{allowed: bool, mime: ?string, error: ?string}
     */
    public function directPlaybackSupport(?string $absolutePath, string $extension): array
    {
        $extension = strtolower(ltrim($extension, '.'));
        $rejected = static fn (string $error): array => [
            'allowed' => false,
            'mime' => null,
            'error' => $error,
        ];

        if (! $this->isDirectPlaybackExtension($extension)) {
            return $rejected(
                'This video format requires FFmpeg / FFprobe for browser playback. Install FFmpeg and retry processing.'
            );
        }

        if (! $absolutePath || ! is_file($absolutePath) || ! is_readable($absolutePath)) {
            return $rejected('The uploaded video file could not be verified.');
        }

        $size = @filesize($absolutePath);
        if (! $size || $size < 16) {
            return $rejected('The uploaded video file is empty or has invalid metadata.');
        }

        try {
            if (in_array($extension, ['mp4', 'm4v'], true)) {
                return $this->hasBrowserCompatibleMp4Metadata($absolutePath, $size)
                    ? ['allowed' => true, 'mime' => 'video/mp4', 'error' => null]
                    : $rejected(
                        'This video does not contain verifiable browser-compatible MP4 (H.264) metadata. Install FFmpeg and retry processing.'
                    );
            }

            return $this->hasBrowserCompatibleWebmMetadata($absolutePath, $size)
                ? ['allowed' => true, 'mime' => 'video/webm', 'error' => null]
                : $rejected(
                    'This video does not contain verifiable browser-compatible WebM (VP8/VP9/AV1) metadata. Install FFmpeg and retry processing.'
                );
        } catch (\Throwable $e) {
            return $rejected('The uploaded video file metadata could not be verified. Install FFmpeg and retry processing.');
        }
    }

    /**
     * Transcode an uploaded lecture into an adaptive HLS ladder.
     *
     * @param  callable(int):void|null  $onProgress  Receives 0-100.
     */
    public function process(LectureVideo $video, ?callable $onProgress = null): void
    {
        $binaries = $this->binaryStatus();
        if (! $binaries['ffmpeg'] || ! $binaries['ffprobe']) {
            throw new RuntimeException(
                'FFmpeg / FFprobe is not installed or not reachable on this server. '
                . 'Install FFmpeg and set FFMPEG_BINARY / FFPROBE_BINARY in .env, then retry processing.'
            );
        }

        $input = $video->originalAbsolutePath();
        if (! $input) {
            throw new RuntimeException('Original video file is missing from private storage.');
        }

        $this->report($onProgress, 2);

        $meta = $this->probe($binaries['ffprobe'], $input);
        $video->forceFill([
            'duration_seconds' => $meta['duration'] > 0 ? (int) round($meta['duration']) : null,
            'width' => $meta['width'] ?: null,
            'height' => $meta['height'] ?: null,
            'progress' => 4,
        ])->save();
        $this->report($onProgress, 4);

        if ($meta['height'] < 2 || $meta['width'] < 2) {
            throw new RuntimeException('Could not detect a valid video stream in the uploaded file.');
        }

        $renditions = $this->buildRenditionLadder($meta['height']);
        $disk = Storage::disk(LectureVideo::diskName());
        $hlsRelative = 'hls/' . $video->id;

        if ($disk->exists($hlsRelative)) {
            $disk->deleteDirectory($hlsRelative);
        }
        $disk->makeDirectory($hlsRelative);
        $hlsDir = $disk->path($hlsRelative);

        $totalRenditions = count($renditions);
        $completed = 0;
        $ladder = [];
        $lastReportedAt = 0.0;

        foreach ($renditions as $index => $rendition) {
            $outDir = $hlsDir . DIRECTORY_SEPARATOR . $rendition['height'] . 'p';
            if (! is_dir($outDir) && ! @mkdir($outDir, 0775, true) && ! is_dir($outDir)) {
                throw new RuntimeException('Unable to create HLS output directory.');
            }

            $this->runFfmpeg(
                $binaries['ffmpeg'],
                $input,
                $outDir,
                $rendition,
                $meta['duration'],
                function (float $ratio) use ($index, $totalRenditions, $onProgress, &$lastReportedAt) {
                    $now = microtime(true);
                    if ($now - $lastReportedAt < 1.5) {
                        return;
                    }
                    $lastReportedAt = $now;
                    $percent = (int) floor(8 + ((($index + min(1, $ratio)) / max(1, $totalRenditions)) * 84));
                    $this->report($onProgress, min(95, $percent));
                }
            );

            $completed++;
            $outWidth = max(2, (int) (round(($meta['width'] * $rendition['height'] / $meta['height']) / 2) * 2));
            $bandwidth = (int) round(($rendition['video_bitrate'] + $rendition['audio_bitrate']) * 1.08);

            $ladder[$rendition['height'] . 'p'] = [
                'height' => $rendition['height'],
                'width' => $outWidth,
                'bandwidth' => $bandwidth,
                'codecs' => $rendition['codecs'],
            ];

            $this->report($onProgress, min(95, (int) floor(8 + (($completed / max(1, $totalRenditions)) * 84))));
        }

        $master = $this->writeMasterPlaylist($ladder);
        $disk->put($hlsRelative . '/master.m3u8', $master);

        $video->forceFill([
            'status' => 'ready',
            'progress' => 100,
            'error_message' => null,
            'qualities' => $ladder,
            'hls_path' => $hlsRelative,
            'master_playlist' => 'master.m3u8',
            'processed_at' => now(),
        ])->save();

        $this->report($onProgress, 100);
    }

    protected function hasBrowserCompatibleMp4Metadata(string $path, int $size): bool
    {
        $handle = @fopen($path, 'rb');
        if (! $handle) {
            return false;
        }

        try {
            $offset = 0;
            $boxes = 0;
            $hasFtyp = false;
            $hasMoov = false;
            $hasMediaData = false;
            $moovOffset = null;
            $moovPayloadSize = 0;
            $allowedBrands = [
                'isom', 'iso2', 'iso3', 'iso4', 'iso5', 'iso6',
                'mp41', 'mp42', 'avc1', 'M4V ', 'm4v ', 'dash', 'msnv', 'MSNV',
            ];

            while ($offset + 8 <= $size && $boxes < 10000) {
                if (fseek($handle, $offset) !== 0) {
                    return false;
                }

                $header = fread($handle, 8);
                if ($header === false || strlen($header) < 8) {
                    return false;
                }

                $headerSize = 8;
                $boxSize = unpack('N', substr($header, 0, 4))[1];
                $type = substr($header, 4, 4);

                if ($boxSize === 1) {
                    $large = fread($handle, 8);
                    if ($large === false || strlen($large) < 8) {
                        return false;
                    }
                    $parts = unpack('Nhigh/Nlow', $large);
                    $boxSize = ((int) $parts['high'] * 4294967296) + (int) $parts['low'];
                    $headerSize = 16;
                } elseif ($boxSize === 0) {
                    $boxSize = $size - $offset;
                }

                if ($boxSize < $headerSize || $offset + $boxSize > $size) {
                    return false;
                }

                if ($boxes === 0) {
                    if ($type !== 'ftyp') {
                        return false;
                    }

                    $payloadSize = min($boxSize - $headerSize, 64);
                    $payload = $payloadSize >= 8 ? fread($handle, $payloadSize) : false;
                    if ($payload === false || strlen($payload) < 8) {
                        return false;
                    }

                    $majorBrand = substr($payload, 0, 4);
                    if ($majorBrand === 'qt  ') {
                        return false;
                    }

                    $brands = [$majorBrand];
                    for ($i = 8; $i + 4 <= strlen($payload); $i += 4) {
                        $brands[] = substr($payload, $i, 4);
                    }

                    if (array_intersect($brands, $allowedBrands) === []) {
                        return false;
                    }

                    $hasFtyp = true;
                } elseif ($type === 'moov') {
                    $hasMoov = true;
                    $moovOffset = $offset + $headerSize;
                    $moovPayloadSize = $boxSize - $headerSize;
                } elseif ($type === 'mdat' || $type === 'moof') {
                    $hasMediaData = true;
                }

                $offset += $boxSize;
                $boxes++;
            }

            if (! $hasFtyp || ! $hasMoov || ! $hasMediaData || $moovOffset === null) {
                return false;
            }

            return $this->rangeContainsAny($handle, $moovOffset, $moovPayloadSize, ['avc1', 'avc3']);
        } finally {
            fclose($handle);
        }
    }

    protected function hasBrowserCompatibleWebmMetadata(string $path, int $size): bool
    {
        $handle = @fopen($path, 'rb');
        if (! $handle) {
            return false;
        }

        try {
            $head = fread($handle, min($size, 4096));
            if ($head === false || substr($head, 0, 4) !== "\x1A\x45\xDF\xA3") {
                return false;
            }

            if (preg_match('/\x42\x82.{1,8}webm/s', $head) !== 1) {
                return false;
            }

            return $this->rangeContainsAny($handle, 0, $size, ['V_VP8', 'V_VP9', 'V_AV1']);
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  resource  $handle
     * @param  array<int, string>  $needles
     */
    protected function rangeContainsAny($handle, int $offset, int $length, array $needles): bool
    {
        $remaining = min($length, 32 * 1024 * 1024);
        if ($remaining <= 0 || fseek($handle, $offset) !== 0) {
            return false;
        }

        $carry = '';
        $chunkSize = 1024 * 1024;
        while ($remaining > 0) {
            $chunk = fread($handle, min($chunkSize, $remaining));
            if ($chunk === false || $chunk === '') {
                break;
            }

            $buffer = $carry . $chunk;
            foreach ($needles as $needle) {
                if (strpos($buffer, $needle) !== false) {
                    return true;
                }
            }

            $carry = substr($buffer, -16);
            $remaining -= strlen($chunk);
        }

        return false;
    }

    /**
     * @return array{duration: float, width: int, height: int}
     */
    public function probe(string $ffprobe, string $input): array
    {
        $process = new Process([
            $ffprobe,
            '-v', 'error',
            '-print_format', 'json',
            '-show_format',
            '-show_streams',
            $input,
        ]);
        $process->setTimeout(120);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException('FFprobe could not read the video: ' . trim($process->getErrorOutput()));
        }

        $data = json_decode($process->getOutput(), true);
        if (! is_array($data)) {
            throw new RuntimeException('FFprobe returned invalid metadata.');
        }

        $videoStream = null;
        foreach (($data['streams'] ?? []) as $stream) {
            if (($stream['codec_type'] ?? '') === 'video') {
                $videoStream = $stream;
                break;
            }
        }

        if (! $videoStream) {
            throw new RuntimeException('The uploaded file does not contain a video stream.');
        }

        $duration = (float) ($data['format']['duration'] ?? $videoStream['duration'] ?? 0);
        if ($duration <= 0 && ! empty($videoStream['nb_frames']) && ! empty($videoStream['avg_frame_rate'])) {
            [$num, $den] = array_pad(explode('/', (string) $videoStream['avg_frame_rate']), 2, 1);
            if ((float) $den > 0) {
                $duration = (float) $videoStream['nb_frames'] * ((float) $den / (float) $num);
            }
        }

        return [
            'duration' => max(0, $duration),
            'width' => (int) ($videoStream['width'] ?? 0),
            'height' => (int) ($videoStream['height'] ?? 0),
        ];
    }

    /**
     * Only renditions at or below the source height (never upscale).
     *
     * @return array<int, array<string, mixed>>
     */
    protected function buildRenditionLadder(int $sourceHeight): array
    {
        $configured = collect(config('video.renditions', []))
            ->filter(fn ($r) => (int) $r['height'] <= $sourceHeight)
            ->sortBy('height')
            ->values()
            ->all();

        if (! empty($configured)) {
            return $configured;
        }

        // Source is smaller than 360p: encode a single rendition at source height.
        $height = max(2, $sourceHeight - ($sourceHeight % 2));
        $videoBitrate = (int) max(250000, min(800000, $height * 2500));

        return [[
            'height' => $height,
            'video_bitrate' => $videoBitrate,
            'maxrate' => (int) round($videoBitrate * 1.12),
            'bufsize' => $videoBitrate * 2,
            'audio_bitrate' => 96000,
            'level' => '3.0',
            'codecs' => 'avc1.4d401e,mp4a.40.2',
        ]];
    }

    protected function runFfmpeg(
        string $ffmpeg,
        string $input,
        string $outDir,
        array $rendition,
        float $duration,
        callable $onRatio
    ): void {
        $segmentSeconds = max(2, (int) config('video.hls_segment_seconds', 6));
        $gop = $segmentSeconds * 25;

        $command = [
            $ffmpeg,
            '-y',
            '-hide_banner',
            '-loglevel', 'error',
            '-progress', 'pipe:1',
            '-nostats',
            '-i', $input,
            '-map', '0:v:0',
            '-map', '0:a:0?',
            '-vf', 'scale=-2:' . $rendition['height'] . ':flags=lanczos,setsar=1,format=yuv420p',
            '-c:v', 'libx264',
            '-preset', (string) ($rendition['preset'] ?? config('video.ffmpeg_preset', 'superfast')),
            '-threads', (string) max(1, (int) config('video.ffmpeg_threads', 4)),
            '-profile:v', 'main',
            '-level', (string) $rendition['level'],
            '-b:v', (string) $rendition['video_bitrate'],
            '-maxrate', (string) $rendition['maxrate'],
            '-bufsize', (string) $rendition['bufsize'],
            '-g', (string) $gop,
            '-keyint_min', (string) $gop,
            '-sc_threshold', '0',
            '-force_key_frames', 'expr:gte(t,n_forced*' . $segmentSeconds . ')',
            '-c:a', 'aac',
            '-b:a', (string) $rendition['audio_bitrate'],
            '-ac', '2',
            '-ar', '48000',
            '-af', 'loudnorm=I=-16:TP=-1.5:LRA=11',
            '-hls_time', (string) $segmentSeconds,
            '-hls_playlist_type', 'vod',
            '-hls_flags', 'independent_segments',
            '-hls_segment_filename', $outDir . DIRECTORY_SEPARATOR . 'segment_%04d.ts',
            $outDir . DIRECTORY_SEPARATOR . 'index.m3u8',
        ];

        $process = new Process($command);
        $process->setTimeout((int) config('video.process_timeout_seconds', 3600));

        $buffer = '';
        $process->run(function (string $type, string $chunk) use (&$buffer, $duration, $onRatio) {
            if ($type !== Process::OUT) {
                return;
            }

            $buffer .= $chunk;
            while (($pos = strpos($buffer, "\n")) !== false) {
                $line = trim(substr($buffer, 0, $pos));
                $buffer = substr($buffer, $pos + 1);

                if ($duration > 0 && preg_match('/^out_time_ms=(\d+)$/', $line, $m)) {
                    // ffmpeg reports microseconds despite the name.
                    $seconds = ((int) $m[1]) / 1_000_000;
                    $onRatio(max(0.0, min(1.0, $seconds / $duration)));
                }
            }
        });

        if (! $process->isSuccessful()) {
            $error = trim($process->getErrorOutput());
            throw new RuntimeException(
                'FFmpeg failed for ' . $rendition['height'] . 'p: ' . ($error !== '' ? $error : 'unknown encoder error')
            );
        }
    }

    protected function writeMasterPlaylist(array $ladder): string
    {
        $lines = ['#EXTM3U', '#EXT-X-VERSION:3', '#EXT-X-INDEPENDENT-SEGMENTS'];

        foreach ($ladder as $quality) {
            $lines[] = sprintf(
                '#EXT-X-STREAM-INF:BANDWIDTH=%d,RESOLUTION=%dx%d,CODECS="%s"',
                $quality['bandwidth'],
                $quality['width'],
                $quality['height'],
                $quality['codecs']
            );
            $lines[] = $quality['height'] . 'p/index.m3u8';
        }

        return implode("\n", $lines) . "\n";
    }

    protected function report(?callable $callback, int $percent): void
    {
        if ($callback) {
            $callback(max(0, min(100, $percent)));
        }
    }

    protected function resolveBinary(?string $configured, string $fallback): ?string
    {
        if (! empty($configured)) {
            if (is_file($configured)) {
                return $configured;
            }

            $found = (new ExecutableFinder())->find($configured);
            if ($found) {
                return $found;
            }
        }

        return (new ExecutableFinder())->find($fallback);
    }
}
