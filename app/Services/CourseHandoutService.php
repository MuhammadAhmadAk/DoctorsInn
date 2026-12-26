<?php

namespace App\Services;

use App\Models\Course;
use App\Models\CourseHandout;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

class CourseHandoutService
{
    public const FILE_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]*\.(pdf|docx?|pptx?|zip)$/i';

    public function normalizeFileName(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        $path = parse_url($value, PHP_URL_PATH);
        if (! is_string($path) || $path === '') {
            $path = $value;
        }

        $base = basename(str_replace('\\', '/', $path));
        if ($base === '' || $base === '.' || $base === '..') {
            return null;
        }

        return preg_match(self::FILE_PATTERN, $base) ? $base : null;
    }

    /**
     * @return array{disk: string, path: string, size_bytes: ?int, mime: ?string}|null
     */
    public function findOnDisk(string $fileName): ?array
    {
        $fileName = $this->normalizeFileName($fileName);
        if (! $fileName) {
            return null;
        }

        $privatePath = 'handouts/' . $fileName;
        $disk = Storage::disk('learning');
        if ($disk->exists($privatePath)) {
            $size = $disk->size($privatePath);
            $mime = null;
            try {
                $mime = $disk->mimeType($privatePath) ?: null;
            } catch (\Throwable $e) {
                $mime = null;
            }

            return [
                'disk' => 'learning',
                'path' => $privatePath,
                'size_bytes' => $size !== false ? (int) $size : null,
                'mime' => $mime,
            ];
        }

        $publicRoot = realpath(public_path());
        $candidate = public_path('uploads/courses/handouts/' . $fileName);
        if ($publicRoot && is_file($candidate)) {
            $real = realpath($candidate);
            $root = rtrim(str_replace('\\', '/', $publicRoot), '/');
            $realNormalized = $real ? str_replace('\\', '/', $real) : '';
            if ($real && ($realNormalized === $root || str_starts_with($realNormalized, $root . '/'))) {
                $size = @filesize($real);

                return [
                    'disk' => 'legacy',
                    'path' => 'uploads/courses/handouts/' . $fileName,
                    'size_bytes' => $size !== false ? (int) $size : null,
                    'mime' => null,
                ];
            }
        }

        return null;
    }

    public function assign(Course $course, string $fileName, ?User $actor = null, array $metadata = []): ?CourseHandout
    {
        $fileName = $this->normalizeFileName($fileName);
        if (! $fileName) {
            return null;
        }

        $found = $this->findOnDisk($fileName);
        if (! $found) {
            return null;
        }

        $mapping = CourseHandout::firstOrNew([
            'course_id' => $course->id,
            'file_name' => $fileName,
        ]);

        $mapping->fill(array_merge([
            'disk' => $found['disk'],
            'path' => $found['path'],
            'size_bytes' => $found['size_bytes'],
            'mime' => $found['mime'],
            'original_name' => $mapping->original_name ?: $fileName,
        ], $metadata));

        if ($actor) {
            $mapping->uploaded_by = $actor->id;
        }

        $mapping->save();

        return $mapping;
    }

    /**
     * @return array<int, string>
     */
    public function extractFileNamesFromCurriculum($curriculum): array
    {
        $files = [];

        $walk = function ($value) use (&$walk, &$files) {
            if (is_array($value)) {
                foreach ($value as $item) {
                    $walk($item);
                }
                return;
            }

            if (! is_string($value)) {
                return;
            }

            if (! preg_match('~(?:course-handouts/|course-handout/|uploads/courses/handouts/)([^"\'?#\s]+)~i', $value, $match)) {
                return;
            }

            $name = $this->normalizeFileName($match[1]);
            if ($name) {
                $files[$name] = true;
            }
        };

        $walk($curriculum);

        return array_keys($files);
    }

    /**
     * @return array<int, string>
     */
    public function syncFromCurriculum(Course $course, ?User $actor = null): array
    {
        $mapped = [];
        foreach ($this->extractFileNamesFromCurriculum($course->curriculum) as $fileName) {
            if ($this->assign($course, $fileName, $actor)) {
                $mapped[] = $fileName;
            }
        }

        return $mapped;
    }

    /**
     * @return Collection<string, array{disk: string, path: string, size_bytes: ?int, mime: ?string}>
     */
    public function diskFiles(): Collection
    {
        $files = collect();

        foreach (Storage::disk('learning')->files('handouts') as $path) {
            $name = basename((string) $path);
            $name = $this->normalizeFileName($name);
            if (! $name) {
                continue;
            }
            $found = $this->findOnDisk($name);
            if ($found) {
                $files->put($name, $found);
            }
        }

        $legacyDir = public_path('uploads/courses/handouts');
        if (is_dir($legacyDir)) {
            foreach (glob($legacyDir . '/*') ?: [] as $fullPath) {
                if (! is_file($fullPath)) {
                    continue;
                }
                $name = $this->normalizeFileName(basename($fullPath));
                if (! $name || $files->has($name)) {
                    continue;
                }
                $found = $this->findOnDisk($name);
                if ($found) {
                    $files->put($name, $found);
                }
            }
        }

        return $files;
    }

    /**
     * @return Collection<int, Course>
     */
    public function owningCourses(string $fileName): Collection
    {
        $fileName = $this->normalizeFileName($fileName);
        if (! $fileName) {
            return collect();
        }

        return CourseHandout::query()
            ->where('file_name', $fileName)
            ->with('course')
            ->get()
            ->pluck('course')
            ->filter()
            ->values();
    }
}
