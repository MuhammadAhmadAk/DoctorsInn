<?php

namespace Tests\Feature;

use App\Console\Commands\ProductionReadinessCommand;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\TestCase;

class ProductionReadinessCommandTest extends TestCase
{
    private function runReadiness(): array
    {
        $this->withoutMockingConsoleOutput();

        $command = $this->app->make(ProductionReadinessCommand::class);
        $command->setLaravel($this->app);
        $tester = new CommandTester($command);
        $exitCode = $tester->execute([]);

        return [$exitCode, $tester->getDisplay(true)];
    }

    private function applyProductionSafeConfig(): void
    {
        $this->app['env'] = 'production';

        config([
            'app.key' => 'base64:' . str_repeat('A', 40),
            'app.debug' => false,
            'app.url' => 'https://doctorinn.test',
            'app.password_reset_show_dev_code' => false,
            'session.secure' => true,
            'session.http_only' => true,
            'session.same_site' => 'lax',
            'session.driver' => 'file',
            'session.encrypt' => true,
            'cache.default' => 'file',
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.example.test',
            'mail.mailers.smtp.password' => 'SECRET_MAIL_PASSWORD',
            'mail.from.address' => 'no-reply@doctorinn.test',
            'admin_2fa.enforcement' => 'required',
            'filesystems.disks.learning.driver' => 'local',
            'filesystems.disks.learning.visibility' => 'private',
            'filesystems.disks.learning.root' => storage_path('app/lectures'),
            'video.ffmpeg' => PHP_BINARY,
            'video.ffprobe' => PHP_BINARY,
            'queue.default' => 'sync',
        ]);
    }

    public function test_safe_production_configuration_passes_with_connectivity_marked_not_verified(): void
    {
        Mail::fake();
        $this->applyProductionSafeConfig();

        [$exitCode, $output] = $this->runReadiness();

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('[PASS] Application environment: production.', $output);
        $this->assertStringContainsString('[PASS] APP_DEBUG is false.', $output);
        $this->assertStringContainsString('[PASS] APP_URL scheme is https.', $output);
        $this->assertStringContainsString('[PASS] ProductionConfigGuard: all required production configuration checks pass.', $output);
        $this->assertStringContainsString('[PASS] SESSION_SECURE_COOKIE is true.', $output);
        $this->assertStringContainsString('[PASS] SESSION_HTTP_ONLY is true.', $output);
        $this->assertStringContainsString('[PASS] Cache default store is configured: file', $output);
        $this->assertStringContainsString('[PASS] Mail transport configured: smtp (configuration presence only).', $output);
        $this->assertStringContainsString('[PASS] SMTP host is configured (value hidden).', $output);
        $this->assertStringContainsString('[PASS] Private learning disk \'learning\' visibility is private.', $output);
        $this->assertStringContainsString('[PASS] FFMPEG binary is available:', $output);
        $this->assertStringContainsString('[PASS] FFPROBE binary is available:', $output);
        $this->assertStringContainsString('[PASS] Scheduler event is registered: enrollments:expire (every five minutes).', $output);
        $this->assertStringContainsString('[PASS] Scheduler event is registered: announcements:publish-due (every minute).', $output);
        $this->assertStringContainsString('[PASS] Queue configuration: sync default', $output);
        $this->assertStringContainsString('[NOT VERIFIED] Mail transport connectivity and credentials were not verified; this command sends no email.', $output);
        $this->assertStringContainsString('[NOT VERIFIED] Payment gateway connectivity was not tested', $output);
        $this->assertStringContainsString('[NOT VERIFIED] Backup creation, backup existence and restore testing were not verified', $output);
        $this->assertStringContainsString('Read-only guarantee: no emails were sent, no workers or scheduled jobs were started, no cache or storage files were created or modified, and no external services were contacted.', $output);
        $this->assertStringContainsString('0 WARNING, 0 BLOCKED', $output);
        $this->assertStringNotContainsString('SECRET_MAIL_PASSWORD', $output);
        $this->assertStringNotContainsString(str_repeat('A', 40), $output);

        Mail::assertNothingSent();
    }

    public function test_unsafe_configuration_is_blocked_and_secrets_are_not_exposed(): void
    {
        config([
            'app.key' => 'base64:SECRET_APP_KEY_VALUE',
            'app.debug' => true,
            'app.url' => 'http://localhost',
            'app.password_reset_show_dev_code' => true,
            'session.secure' => false,
            'session.http_only' => false,
            'session.same_site' => 'none',
            'session.driver' => 'array',
            'cache.default' => 'array',
            'mail.default' => 'log',
            'admin_2fa.enforcement' => 'optional',
            'queue.default' => 'null',
            'filesystems.disks.learning.visibility' => 'public',
        ]);

        [$exitCode, $output] = $this->runReadiness();

        $this->assertSame(2, $exitCode, $output);
        $this->assertStringContainsString('[WARNING] Application environment: testing', $output);
        $this->assertStringContainsString('[BLOCKED] APP_DEBUG is enabled', $output);
        $this->assertStringContainsString('[BLOCKED] APP_URL scheme must be https', $output);
        $this->assertStringContainsString('[BLOCKED] ProductionConfigGuard: ADMIN_2FA_ENFORCEMENT must be required in production.', $output);
        $this->assertStringContainsString('[BLOCKED] ProductionConfigGuard: APP_DEBUG must be false.', $output);
        $this->assertStringContainsString('[BLOCKED] SESSION_SECURE_COOKIE is not true.', $output);
        $this->assertStringContainsString('[BLOCKED] CACHE_DRIVER must be a persistent driver', $output);
        $this->assertStringContainsString('[BLOCKED] MAIL_MAILER must be a real delivery transport', $output);
        $this->assertStringContainsString('[BLOCKED] Private learning disk \'learning\' visibility must be private', $output);
        $this->assertStringContainsString('[BLOCKED] QUEUE_CONNECTION must be configured', $output);
        $this->assertStringContainsString('[NOT VERIFIED] Mail transport connectivity and credentials were not verified', $output);
        $this->assertStringNotContainsString('SECRET_APP_KEY_VALUE', $output);
        $this->assertStringNotContainsString(env('MAIL_PASSWORD') ?: '___never_match___', $output);
    }

    public function test_missing_learning_disk_root_warns_without_creating_directory(): void
    {
        $this->applyProductionSafeConfig();
        $missingRoot = storage_path('app/readiness-missing-' . bin2hex(random_bytes(6)));
        config(['filesystems.disks.learning.root' => $missingRoot]);

        [$exitCode, $output] = $this->runReadiness();

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('[WARNING] Private learning disk root does not exist yet:', $output);
        $this->assertStringContainsString('not created by this check', $output);
        $this->assertDirectoryDoesNotExist($missingRoot);
    }

    public function test_learning_disk_root_inside_public_directory_is_blocked_without_creation(): void
    {
        $this->applyProductionSafeConfig();
        $publicRoot = public_path('readiness-learning-' . bin2hex(random_bytes(6)));
        config(['filesystems.disks.learning.root' => $publicRoot]);

        [$exitCode, $output] = $this->runReadiness();

        $this->assertSame(2, $exitCode, $output);
        $this->assertStringContainsString('[BLOCKED] Private learning disk root must not be inside the public directory or public disk root.', $output);
        $this->assertDirectoryDoesNotExist($publicRoot);
    }
}
