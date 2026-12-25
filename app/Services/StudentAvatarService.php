<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class StudentAvatarService
{
    public const MAX_BYTES = 2 * 1024 * 1024;
    public const DIRECTORY = 'uploads/avatars';
    public const DEFAULT_AVATAR = 'student/img/icons/avatar.png';

    protected array $allowedTypes = [
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG => 'png',
        IMAGETYPE_WEBP => 'webp',
    ];

    protected array $allowedMimes = [
        'image/jpeg',
        'image/png',
        'image/webp',
    ];

    public function replace(User $user, UploadedFile $file): string
    {
        $this->validateImageContent($file);
        $extension = $this->detectExtension($file);

        $directory = public_path(self::DIRECTORY);
        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new RuntimeException('Avatar storage directory could not be created.');
        }

        $realDirectory = realpath($directory);
        if (! $realDirectory || ! is_writable($realDirectory)) {
            throw new RuntimeException('Avatar storage directory is not writable.');
        }

        $filename = sprintf('avatar-%d-%s.%s', (int) $user->id, Str::lower(Str::random(32)), $extension);
        $newPath = self::DIRECTORY . '/' . $filename;
        $target = $realDirectory . DIRECTORY_SEPARATOR . $filename;

        try {
            $file->move($realDirectory, $filename);
        } catch (\Throwable $e) {
            throw new RuntimeException('Avatar file could not be stored.');
        }

        $realTarget = realpath($target);
        if (! $realTarget
            || ! is_file($realTarget)
            || ! str_starts_with($realTarget, $realDirectory . DIRECTORY_SEPARATOR)
            || filesize($realTarget) === false
            || filesize($realTarget) > self::MAX_BYTES
        ) {
            $this->unlinkContained($target, $realDirectory);
            throw new RuntimeException('Avatar file could not be verified after upload.');
        }

        $oldAvatar = $user->avatar;
        try {
            $user->forceFill(['avatar' => $newPath])->save();
        } catch (\Throwable $e) {
            $this->unlinkContained($realTarget, $realDirectory);
            throw new RuntimeException('Avatar could not be saved to your profile.');
        }

        $this->syncSession($user, $newPath);

        if ($oldAvatar && $oldAvatar !== $newPath) {
            $this->deleteDedicatedAvatarFile($oldAvatar, (int) $user->id);
        }

        return $newPath;
    }

    public function remove(User $user): void
    {
        $oldAvatar = $user->avatar;
        $user->forceFill(['avatar' => null])->save();

        $this->syncSession($user, self::DEFAULT_AVATAR);

        if ($oldAvatar) {
            $this->deleteDedicatedAvatarFile($oldAvatar, (int) $user->id);
        }
    }

    protected function validateImageContent(UploadedFile $file): void
    {
        if (! $file->isValid()) {
            throw new RuntimeException('The uploaded avatar file is invalid.');
        }

        $realPath = $file->getRealPath();
        if (! $realPath || ! is_file($realPath) || ! is_readable($realPath)) {
            throw new RuntimeException('The uploaded avatar file could not be read.');
        }

        $size = filesize($realPath);
        if ($size === false || $size <= 0) {
            throw new RuntimeException('The uploaded avatar file is empty.');
        }
        if ($size > self::MAX_BYTES) {
            throw new RuntimeException('The avatar must not be larger than 2 MB.');
        }

        $info = @getimagesize($realPath);
        if (! is_array($info) || empty($info[2]) || ! isset($this->allowedTypes[$info[2]])) {
            throw new RuntimeException('Only JPEG, PNG and WebP images are allowed.');
        }

        $width = (int) ($info[0] ?? 0);
        $height = (int) ($info[1] ?? 0);
        if ($width < 1 || $height < 1 || $width > 8192 || $height > 8192) {
            throw new RuntimeException('The image dimensions are not supported.');
        }

        $mime = $this->detectMime($realPath);
        if (! in_array($mime, $this->allowedMimes, true)) {
            throw new RuntimeException('Only JPEG, PNG and WebP images are allowed.');
        }
    }

    protected function detectMime(string $path): ?string
    {
        if (function_exists('finfo_open')) {
            $finfo = @finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $mime = @finfo_file($finfo, $path);
                @finfo_close($finfo);
                if (is_string($mime) && $mime !== '') {
                    return strtolower($mime);
                }
            }
        }

        if (function_exists('mime_content_type')) {
            $mime = @mime_content_type($path);
            if (is_string($mime) && $mime !== '') {
                return strtolower($mime);
            }
        }

        return null;
    }

    protected function detectExtension(UploadedFile $file): string
    {
        $info = @getimagesize((string) $file->getRealPath());
        $type = is_array($info) ? ($info[2] ?? null) : null;
        if (! isset($this->allowedTypes[$type])) {
            throw new RuntimeException('Only JPEG, PNG and WebP images are allowed.');
        }

        return $this->allowedTypes[$type];
    }

    protected function syncSession(User $user, string $avatar): void
    {
        $sessionUser = session('user');
        if (is_array($sessionUser)) {
            $sessionUser['avatar'] = $avatar;
            session(['user' => $sessionUser]);
        }
    }

    protected function deleteDedicatedAvatarFile(string $path, int $ownerId): void
    {
        $path = trim($path);
        if ($path === ''
            || preg_match('#^(https?:)?//#i', $path)
            || stripos($path, 'data:') === 0
            || str_contains($path, "\0")
            || $path === self::DEFAULT_AVATAR
        ) {
            return;
        }

        $relative = ltrim($path, '/');
        if (! str_starts_with($relative, self::DIRECTORY . '/')) {
            return;
        }

        $base = realpath(public_path(self::DIRECTORY));
        if (! $base) {
            return;
        }

        $candidate = public_path($relative);
        $realFile = realpath($candidate);
        if (! $realFile
            || ! is_file($realFile)
            || ! str_starts_with($realFile, $base . DIRECTORY_SEPARATOR)
        ) {
            return;
        }

        // Never delete a file that is still referenced by another account.
        $shared = User::query()
            ->where('avatar', $relative)
            ->where('id', '!=', $ownerId)
            ->exists();
        if ($shared) {
            return;
        }

        if (! @unlink($realFile)) {
            Log::warning('Avatar file could not be removed', [
                'user_id' => $ownerId,
                'path' => $relative,
            ]);
        }
    }

    protected function unlinkContained(string $path, string $base): void
    {
        if ($path !== '' && is_file($path) && str_starts_with($path, $base . DIRECTORY_SEPARATOR)) {
            @unlink($path);
        }
    }
}
