<?php

namespace Tests\Feature;

use App\Support\ProductionConfigGuard;
use RuntimeException;
use Tests\TestCase;

class ProductionConfigGuardTest extends TestCase
{
    private function safeConfig(array $overrides = []): array
    {
        return array_merge([
            'app_key' => 'base64:example',
            'app_debug' => false,
            'app_url' => 'https://doctorsinn.example',
            'session_secure' => true,
            'session_http_only' => true,
            'session_same_site' => 'lax',
            'session_driver' => 'file',
            'cache_driver' => 'file',
            'mail_mailer' => 'smtp',
            'admin_2fa_enforcement' => 'required',
            'password_reset_show_dev_code' => false,
        ], $overrides);
    }

    public function test_safe_production_configuration_passes(): void
    {
        $this->assertSame([], ProductionConfigGuard::violations($this->safeConfig()));

        ProductionConfigGuard::assertSafe();
    }

    public function test_admin_2fa_enforcement_must_be_required(): void
    {
        $this->assertSame([], ProductionConfigGuard::violations(
            $this->safeConfig(['admin_2fa_enforcement' => 'required'])
        ));

        foreach (['optional', 'disabled', '', 'unknown', null] as $value) {
            $violations = ProductionConfigGuard::violations(
                $this->safeConfig(['admin_2fa_enforcement' => $value])
            );

            $this->assertContains(
                'ADMIN_2FA_ENFORCEMENT must be required in production.',
                $violations,
                'Expected enforcement value to fail: ' . var_export($value, true)
            );
        }

        $missing = $this->safeConfig();
        unset($missing['admin_2fa_enforcement']);
        $this->assertContains(
            'ADMIN_2FA_ENFORCEMENT must be required in production.',
            ProductionConfigGuard::violations($missing)
        );
    }

    public function test_unsafe_production_configuration_reports_every_violation(): void
    {
        $violations = ProductionConfigGuard::violations($this->safeConfig([
            'app_key' => '',
            'app_debug' => true,
            'app_url' => 'http://doctorsinn.example',
            'session_secure' => false,
            'session_http_only' => false,
            'session_same_site' => 'none',
            'session_driver' => 'array',
            'cache_driver' => 'array',
            'mail_mailer' => 'log',
            'admin_2fa_enforcement' => 'disabled',
            'password_reset_show_dev_code' => true,
        ]));

        $this->assertCount(11, $violations);
        $this->assertContains('APP_KEY must be set.', $violations);
        $this->assertContains('APP_DEBUG must be false.', $violations);
        $this->assertContains('APP_URL must use https://.', $violations);
        $this->assertContains('SESSION_SECURE_COOKIE must be true.', $violations);
        $this->assertContains('SESSION_HTTP_ONLY must be true.', $violations);
        $this->assertContains('SESSION_SAME_SITE must be lax or strict.', $violations);
        $this->assertContains('SESSION_DRIVER must be a persistent driver.', $violations);
        $this->assertContains('CACHE_DRIVER must be a persistent driver.', $violations);
        $this->assertContains('MAIL_MAILER must be a real delivery transport.', $violations);
        $this->assertContains('ADMIN_2FA_ENFORCEMENT must be required in production.', $violations);
        $this->assertContains('PASSWORD_RESET_SHOW_DEV_CODE must be false.', $violations);
    }

    public function test_empty_drivers_and_log_mailer_are_rejected(): void
    {
        $violations = ProductionConfigGuard::violations($this->safeConfig([
            'session_driver' => '',
            'cache_driver' => null,
            'mail_mailer' => 'array',
        ]));

        $this->assertContains('SESSION_DRIVER must be a persistent driver.', $violations);
        $this->assertContains('CACHE_DRIVER must be a persistent driver.', $violations);
        $this->assertContains('MAIL_MAILER must be a real delivery transport.', $violations);
    }

    public function test_guard_is_enforced_in_production_and_fails_before_serving(): void
    {
        $this->app['env'] = 'production';

        config()->set([
            'app.key' => 'base64:secret-key-that-must-not-be-logged',
            'app.debug' => true,
            'app.url' => 'http://doctorsinn.example',
            'session.secure' => false,
            'session.http_only' => true,
            'session.same_site' => 'lax',
            'session.driver' => 'file',
            'cache.default' => 'file',
            'mail.default' => 'smtp',
            'admin_2fa.enforcement' => 'optional',
            'app.password_reset_show_dev_code' => false,
        ]);

        try {
            ProductionConfigGuard::assertSafe();
            $this->fail('Unsafe production configuration must throw.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Unsafe production configuration:', $e->getMessage());
            $this->assertStringContainsString('APP_DEBUG must be false.', $e->getMessage());
            $this->assertStringContainsString('APP_URL must use https://.', $e->getMessage());
            $this->assertStringContainsString('SESSION_SECURE_COOKIE must be true.', $e->getMessage());
            $this->assertStringContainsString('ADMIN_2FA_ENFORCEMENT must be required in production.', $e->getMessage());
            $this->assertStringNotContainsString('secret-key-that-must-not-be-logged', $e->getMessage());
        }
    }

    public function test_guard_is_not_enforced_outside_production(): void
    {
        config()->set([
            'app.debug' => true,
            'app.url' => 'http://localhost',
            'session.secure' => null,
            'session.driver' => 'array',
            'cache.default' => 'array',
            'mail.default' => 'array',
            'admin_2fa.enforcement' => 'optional',
            'app.password_reset_show_dev_code' => true,
        ]);

        foreach (['local', 'testing'] as $environment) {
            $this->app['env'] = $environment;
            ProductionConfigGuard::assertSafe();
        }

        $this->assertTrue(true);
    }
}
