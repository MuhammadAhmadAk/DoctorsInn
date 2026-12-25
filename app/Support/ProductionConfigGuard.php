<?php

namespace App\Support;

use RuntimeException;

class ProductionConfigGuard
{
    /**
     * @return array<int, string>
     */
    public static function violations(array $config): array
    {
        $violations = [];

        if (empty($config['app_key']) || ! is_string($config['app_key'])) {
            $violations[] = 'APP_KEY must be set.';
        }

        if (! empty($config['app_debug'])) {
            $violations[] = 'APP_DEBUG must be false.';
        }

        $appUrl = (string) ($config['app_url'] ?? '');
        if (! str_starts_with(strtolower($appUrl), 'https://')) {
            $violations[] = 'APP_URL must use https://.';
        }

        if (($config['session_secure'] ?? null) !== true) {
            $violations[] = 'SESSION_SECURE_COOKIE must be true.';
        }

        if (($config['session_http_only'] ?? null) !== true) {
            $violations[] = 'SESSION_HTTP_ONLY must be true.';
        }

        if (! in_array(($config['session_same_site'] ?? null), ['lax', 'strict'], true)) {
            $violations[] = 'SESSION_SAME_SITE must be lax or strict.';
        }

        if (! self::isPersistentDriver($config['session_driver'] ?? null)) {
            $violations[] = 'SESSION_DRIVER must be a persistent driver.';
        }

        if (! self::isPersistentDriver($config['cache_driver'] ?? null)) {
            $violations[] = 'CACHE_DRIVER must be a persistent driver.';
        }

        if (! self::isRealMailTransport($config['mail_mailer'] ?? null)) {
            $violations[] = 'MAIL_MAILER must be a real delivery transport.';
        }

        if (($config['admin_2fa_enforcement'] ?? null) !== 'required') {
            $violations[] = 'ADMIN_2FA_ENFORCEMENT must be required in production.';
        }

        if (! empty($config['password_reset_show_dev_code'])) {
            $violations[] = 'PASSWORD_RESET_SHOW_DEV_CODE must be false.';
        }

        return $violations;
    }

    public static function currentViolations(): array
    {
        return self::violations([
            'app_key' => config('app.key'),
            'app_debug' => config('app.debug'),
            'app_url' => config('app.url'),
            'session_secure' => config('session.secure'),
            'session_http_only' => config('session.http_only'),
            'session_same_site' => config('session.same_site'),
            'session_driver' => config('session.driver'),
            'cache_driver' => config('cache.default'),
            'mail_mailer' => config('mail.default'),
            'admin_2fa_enforcement' => config('admin_2fa.enforcement'),
            'password_reset_show_dev_code' => config('app.password_reset_show_dev_code'),
        ]);
    }

    public static function assertSafe(): void
    {
        if (! app()->environment('production')) {
            return;
        }

        $violations = self::currentViolations();

        if ($violations !== []) {
            throw new RuntimeException('Unsafe production configuration: ' . implode(' ', $violations));
        }
    }

    private static function isPersistentDriver(mixed $driver): bool
    {
        return is_string($driver)
            && trim($driver) !== ''
            && $driver !== 'array'
            && $driver !== 'null';
    }

    private static function isRealMailTransport(mixed $mailer): bool
    {
        return is_string($mailer)
            && trim($mailer) !== ''
            && ! in_array($mailer, ['log', 'array', 'null'], true);
    }
}
