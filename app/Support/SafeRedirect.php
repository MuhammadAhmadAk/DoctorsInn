<?php

namespace App\Support;

use Illuminate\Http\Request;

class SafeRedirect
{
    /**
     * Return a safe local path or same-origin absolute URL, or null when the
     * target could redirect the user to another origin or unsafe scheme.
     */
    public static function resolve(?string $target, ?Request $request = null, ?string $default = null): ?string
    {
        $target = trim((string) $target);
        if ($target === '') {
            return $default;
        }

        if (preg_match('/[\x00-\x20\x7f]/', $target)) {
            return $default;
        }

        $decoded = $target;
        for ($i = 0; $i < 3; $i++) {
            $next = rawurldecode($decoded);
            if ($next === $decoded) {
                break;
            }
            $decoded = $next;
        }

        if (str_contains($decoded, '\\') || preg_match('/[\x00-\x1f\x7f]/', $decoded)) {
            return $default;
        }

        $request = $request ?? request();
        $hasScheme = preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:/', $target) === 1;

        if (! $hasScheme) {
            if (! str_starts_with($target, '/') || str_starts_with($target, '//')) {
                return $default;
            }
            if (str_starts_with($decoded, '//')) {
                return $default;
            }

            return $target;
        }

        $parts = parse_url($target);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return $default;
        }

        $scheme = strtolower($parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            return $default;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return $default;
        }

        $requestHost = strtolower($request->getHost());
        if ($requestHost === '' || strtolower($parts['host']) !== $requestHost) {
            return $default;
        }

        $targetPort = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if ($targetPort !== (int) $request->getPort()) {
            return $default;
        }

        $path = $parts['path'] ?? '/';
        if ($path === '' || ! str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return $default;
        }
        if (str_starts_with($decoded, '//')) {
            return $default;
        }

        return $target;
    }
}
