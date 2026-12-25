<?php

namespace App\Console\Commands;

use App\Services\VideoProcessingService;
use App\Support\ProductionConfigGuard;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Throwable;

class ProductionReadinessCommand extends Command
{
    protected $signature = 'doctorinn:production-readiness';

    protected $description = 'Read-only production readiness inspection of configuration, storage, media binaries, scheduler and queue.';

    public const EXIT_PASS = 0;

    public const EXIT_WARNING = 1;

    public const EXIT_BLOCKED = 2;

    private int $passCount = 0;

    private int $warningCount = 0;

    private int $blockedCount = 0;

    private int $notVerifiedCount = 0;

    public function handle(): int
    {
        $this->passCount = 0;
        $this->warningCount = 0;
        $this->blockedCount = 0;
        $this->notVerifiedCount = 0;

        $this->line('DoctorInn production readiness check (read-only)');
        $this->line('Secrets are never displayed by this command.');

        try {
            $this->checkEnvironment();
            $this->checkProductionGuard();
            $this->checkSessionSettings();
            $this->checkCache();
            $this->checkMail();
            $this->checkStorage();
            $this->checkLearningDisk();
            $this->checkMediaBinaries();
            $this->checkScheduler();
            $this->checkQueue();
            $this->checkExternalServices();

            return $this->finish();
        } catch (Throwable $e) {
            $this->emit('BLOCKED', 'Production readiness check could not complete: ' . class_basename($e) . ' (details suppressed to avoid secret exposure).');

            return $this->finish(self::EXIT_BLOCKED);
        }
    }

    private function checkEnvironment(): void
    {
        $this->section('Application environment');

        $environment = app()->environment();
        if ($environment === 'production') {
            $this->emit('PASS', 'Application environment: production.');
        } else {
            $this->emit('WARNING', "Application environment: {$environment} (production readiness expects production).");
        }

        if ((bool) config('app.debug') === false) {
            $this->emit('PASS', 'APP_DEBUG is false.');
        } else {
            $this->emit('BLOCKED', 'APP_DEBUG is enabled; it must be false in production.');
        }

        $scheme = strtolower((string) parse_url((string) config('app.url'), PHP_URL_SCHEME));
        if ($scheme === 'https') {
            $this->emit('PASS', 'APP_URL scheme is https.');
        } else {
            $this->emit('BLOCKED', 'APP_URL scheme must be https (current: ' . ($scheme !== '' ? $scheme : 'missing') . ').');
        }
    }

    private function checkProductionGuard(): void
    {
        $this->section('Production configuration guard');

        $violations = ProductionConfigGuard::currentViolations();

        if ($violations === []) {
            $this->emit('PASS', 'ProductionConfigGuard: all required production configuration checks pass.');
        } else {
            foreach ($violations as $violation) {
                $this->emit('BLOCKED', 'ProductionConfigGuard: ' . $violation);
            }
        }
    }

    private function checkSessionSettings(): void
    {
        $this->section('Session security');

        $session = (array) config('session', []);

        $this->emit(($session['secure'] ?? null) === true ? 'PASS' : 'BLOCKED', 'SESSION_SECURE_COOKIE is ' . (($session['secure'] ?? null) === true ? 'true.' : 'not true.'));
        $this->emit(($session['http_only'] ?? null) === true ? 'PASS' : 'BLOCKED', 'SESSION_HTTP_ONLY is ' . (($session['http_only'] ?? null) === true ? 'true.' : 'not true.'));

        $sameSite = $session['same_site'] ?? null;
        if (in_array($sameSite, ['lax', 'strict'], true)) {
            $this->emit('PASS', "SESSION_SAME_SITE is {$sameSite}.");
        } else {
            $this->emit('BLOCKED', 'SESSION_SAME_SITE must be lax or strict.');
        }

        $driver = $session['driver'] ?? null;
        if ($this->isPersistentDriver($driver)) {
            $this->emit('PASS', "SESSION_DRIVER uses persistent configuration: {$driver}.");
        } else {
            $this->emit('BLOCKED', 'SESSION_DRIVER must be a persistent driver (not array/null/empty).');
        }

        if (! empty($session['encrypt'])) {
            $this->emit('PASS', 'Session payload encryption is enabled.');
        } else {
            $this->emit('NOT VERIFIED', 'Session payload encryption is disabled; server-side session storage protection must be verified on the server.');
        }
    }

    private function checkCache(): void
    {
        $this->section('Cache configuration');

        $default = config('cache.default');
        if (! $this->isPersistentDriver($default)) {
            $this->emit('BLOCKED', 'CACHE_DRIVER must be a persistent driver (not array/null/empty).');
        } elseif (! is_array(config("cache.stores.{$default}"))) {
            $this->emit('BLOCKED', "Cache store definition is missing for default store '{$default}'.");
        } else {
            $this->emit('PASS', "Cache default store is configured: {$default} (configuration presence only).");
        }

        $this->emit('NOT VERIFIED', 'Cache store connectivity and runtime behavior were not tested (no cache reads, writes or flushes performed).');
    }

    private function checkMail(): void
    {
        $this->section('Mail transport configuration');

        $mailer = config('mail.default');
        if (! $this->isRealMailTransport($mailer)) {
            $this->emit('BLOCKED', 'MAIL_MAILER must be a real delivery transport (configured value is missing, empty, log, array or null).');
        } else {
            $mailerConfig = config("mail.mailers.{$mailer}");
            if (! is_array($mailerConfig)) {
                $this->emit('WARNING', "Mail configuration is missing a mailers definition for default '{$mailer}'.");
            } else {
                $this->emit('PASS', "Mail transport configured: {$mailer} (configuration presence only).");

                if ($mailer === 'smtp' || ($mailerConfig['transport'] ?? null) === 'smtp') {
                    if (! empty($mailerConfig['host'])) {
                        $this->emit('PASS', 'SMTP host is configured (value hidden).');
                    } else {
                        $this->emit('WARNING', 'SMTP host is empty.');
                    }
                }
            }
        }

        $fromAddress = config('mail.from.address');
        if (is_string($fromAddress) && trim($fromAddress) !== '') {
            $this->emit('PASS', 'MAIL_FROM_ADDRESS is configured.');
        } else {
            $this->emit('WARNING', 'MAIL_FROM_ADDRESS is empty.');
        }

        $this->emit('NOT VERIFIED', 'Mail transport connectivity and credentials were not verified; this command sends no email.');
    }

    private function checkStorage(): void
    {
        $this->section('Storage directories');

        $required = [
            'storage' => storage_path(),
            'storage/app' => storage_path('app'),
            'storage/framework' => storage_path('framework'),
            'storage/framework/cache' => storage_path('framework/cache'),
            'storage/framework/sessions' => storage_path('framework/sessions'),
            'storage/framework/views' => storage_path('framework/views'),
            'storage/logs' => storage_path('logs'),
            'bootstrap/cache' => base_path('bootstrap/cache'),
        ];

        foreach ($required as $label => $path) {
            if (! is_dir($path)) {
                $this->emit('BLOCKED', "Required storage directory is missing: {$label}.");
            } elseif (! is_writable($path)) {
                $this->emit('BLOCKED', "Required storage directory is not writable: {$label}.");
            } else {
                $this->emit('PASS', "Storage directory is available and writable: {$label}.");
            }
        }

        $publicRoot = config('filesystems.disks.public.root', storage_path('app/public'));
        if (is_string($publicRoot) && is_dir($publicRoot) && is_writable($publicRoot)) {
            $this->emit('PASS', 'Public storage directory is available and writable: ' . $this->displayPath($publicRoot) . '.');
        } else {
            $this->emit('WARNING', 'Public storage directory is missing or not writable: ' . $this->displayPath((string) $publicRoot) . '.');
        }
    }

    private function checkLearningDisk(): void
    {
        $this->section('Private learning disk');

        $learning = config('filesystems.disks.learning');
        if (! is_array($learning)) {
            $this->emit('BLOCKED', "Private learning disk 'learning' is not configured.");

            return;
        }

        $driver = $learning['driver'] ?? null;
        if ($driver !== 'local') {
            $this->emit('BLOCKED', "Private learning disk 'learning' must use the local driver (current: " . (is_string($driver) && $driver !== '' ? $driver : 'missing') . ').');
        } else {
            $this->emit('PASS', "Private learning disk 'learning' uses the local driver.");
        }

        $visibility = $learning['visibility'] ?? null;
        if ($visibility === 'private') {
            $this->emit('PASS', "Private learning disk 'learning' visibility is private.");
        } else {
            $this->emit('BLOCKED', "Private learning disk 'learning' visibility must be private (current: " . (is_string($visibility) && $visibility !== '' ? $visibility : 'missing') . ').');
        }

        $root = $learning['root'] ?? null;
        if (! is_string($root) || trim($root) === '') {
            $this->emit('BLOCKED', "Private learning disk 'learning' root path is missing.");

            return;
        }

        $publicRoots = [
            public_path(),
            (string) config('filesystems.disks.public.root', storage_path('app/public')),
        ];

        foreach ($publicRoots as $publicRoot) {
            if ($publicRoot !== '' && $this->isPathWithin($root, $publicRoot)) {
                $this->emit('BLOCKED', 'Private learning disk root must not be inside the public directory or public disk root.');

                return;
            }
        }

        $label = $this->displayPath($root);

        if (is_dir($root)) {
            if (is_writable($root)) {
                $this->emit('PASS', "Private learning disk root exists and is writable: {$label}.");
            } else {
                $this->emit('BLOCKED', "Private learning disk root is not writable: {$label}.");
            }

            return;
        }

        $parent = dirname(rtrim($root, '/\\'));
        if (is_dir($parent) && is_writable($parent)) {
            $this->emit('WARNING', "Private learning disk root does not exist yet: {$label}; parent is writable and the directory will be created on first disk use (not created by this check).");
        } else {
            $this->emit('BLOCKED', "Private learning disk root is missing and its parent is unavailable or not writable: {$label}.");
        }
    }

    private function checkMediaBinaries(): void
    {
        $this->section('Media binaries');

        try {
            $binaries = app(VideoProcessingService::class)->binaryStatus();
        } catch (Throwable $e) {
            $this->emit('NOT VERIFIED', 'FFmpeg/FFprobe binary inspection failed: ' . class_basename($e) . '.');

            return;
        }

        foreach (['ffmpeg', 'ffprobe'] as $name) {
            $path = $binaries[$name] ?? null;

            if (! is_string($path) || $path === '') {
                $this->emit('WARNING', strtoupper($name) . ' binary was not found; HLS lecture processing will fail.');
            } elseif (! is_executable($path)) {
                $this->emit('WARNING', strtoupper($name) . " binary was located but is not executable: {$path}.");
            } else {
                $this->emit('PASS', strtoupper($name) . " binary is available: {$path}.");
            }
        }
    }

    private function checkScheduler(): void
    {
        $this->section('Scheduler registration');

        $expected = [
            'enrollments:expire' => 'every five minutes',
            'announcements:publish-due' => 'every minute',
        ];

        try {
            $schedule = app(Schedule::class);
            $events = $schedule->events();
            $commands = [];

            foreach ($events as $event) {
                if (! empty($event->command)) {
                    $commands[] = (string) $event->command;
                }
            }

            foreach ($expected as $command => $cadence) {
                $found = false;
                foreach ($commands as $registered) {
                    if (str_contains($registered, $command)) {
                        $found = true;
                        break;
                    }
                }

                if ($found) {
                    $this->emit('PASS', "Scheduler event is registered: {$command} ({$cadence}).");
                } else {
                    $this->emit('WARNING', "Scheduler event is missing: {$command} ({$cadence}).");
                }
            }
        } catch (Throwable $e) {
            $this->emit('WARNING', 'Scheduler registration could not be inspected: ' . class_basename($e) . '.');
        }

        $this->emit('NOT VERIFIED', 'External cron or scheduler runner invoking php artisan schedule:run is not verified by this command; no scheduled job was executed.');
    }

    private function checkQueue(): void
    {
        $this->section('Queue configuration');

        $default = config('queue.default');

        if (! is_string($default) || trim($default) === '' || $default === 'null') {
            $this->emit('BLOCKED', 'QUEUE_CONNECTION must be configured (current value is empty or null).');
        } elseif ($default === 'sync') {
            $this->emit('PASS', 'Queue configuration: sync default (workerless mode; lecture uploads spawn detached lectures:process with afterResponse fallback).');
            $this->emit('NOT VERIFIED', 'Queue behavior under production load was not exercised; no queue worker or job was started.');
        } elseif (! is_array(config("queue.connections.{$default}"))) {
            $this->emit('BLOCKED', "Queue connection definition is missing for default '{$default}'.");
        } else {
            $connection = (array) config("queue.connections.{$default}");
            $driver = $connection['driver'] ?? null;
            if (is_string($driver) && $driver !== '') {
                $this->emit('PASS', "Queue connection '{$default}' is configured with driver '{$driver}' (configuration presence only).");
            } else {
                $this->emit('BLOCKED', "Queue connection '{$default}' has no driver configured.");
            }

            $this->emit('NOT VERIFIED', 'Queue worker availability and broker connectivity were not verified; no worker was started or inspected.');
        }
    }

    private function checkExternalServices(): void
    {
        $this->section('External services and backups');

        $this->emit('NOT VERIFIED', 'Payment gateway connectivity was not tested; no external payment provider connection was made.');
        $this->emit('NOT VERIFIED', 'Backup creation, backup existence and restore testing were not verified by this command.');
        $this->emit('NOT VERIFIED', 'Production server hardening, TLS termination, cron configuration and real user workflows require live server verification.');
    }

    private function isPersistentDriver(mixed $driver): bool
    {
        return is_string($driver)
            && trim($driver) !== ''
            && ! in_array($driver, ['array', 'null'], true);
    }

    private function isRealMailTransport(mixed $mailer): bool
    {
        return is_string($mailer)
            && trim($mailer) !== ''
            && ! in_array(strtolower($mailer), ['log', 'array', 'null'], true);
    }

    private function isPathWithin(string $path, string $root): bool
    {
        $path = $this->comparablePath($path);
        $root = $this->comparablePath($root);

        return $path === $root || str_starts_with($path, $root . '/');
    }

    private function comparablePath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $path = preg_replace('#/+#', '/', $path) ?: $path;
        $path = rtrim($path, '/');

        return DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path;
    }

    private function displayPath(string $path): string
    {
        $base = rtrim(str_replace('\\', '/', base_path()), '/');
        $normalized = rtrim(str_replace('\\', '/', $path), '/');

        if ($base !== '' && str_starts_with($normalized, $base . '/')) {
            return substr($normalized, strlen($base) + 1);
        }

        return $normalized === '' ? $path : $normalized;
    }

    private function section(string $title): void
    {
        $this->line('');
        $this->line($title . ':');
    }

    private function emit(string $status, string $message): void
    {
        $this->line("[{$status}] {$message}");

        match ($status) {
            'PASS' => $this->passCount++,
            'WARNING' => $this->warningCount++,
            'BLOCKED' => $this->blockedCount++,
            'NOT VERIFIED' => $this->notVerifiedCount++,
            default => null,
        };
    }

    private function finish(?int $forcedExit = null): int
    {
        $this->line('');
        $this->line("Summary: {$this->passCount} PASS, {$this->warningCount} WARNING, {$this->blockedCount} BLOCKED, {$this->notVerifiedCount} NOT VERIFIED.");
        $this->line('Read-only guarantee: no emails were sent, no workers or scheduled jobs were started, no cache or storage files were created or modified, and no external services were contacted.');

        if ($forcedExit !== null) {
            return $forcedExit;
        }

        if ($this->blockedCount > 0) {
            return self::EXIT_BLOCKED;
        }

        if ($this->warningCount > 0) {
            return self::EXIT_WARNING;
        }

        return self::EXIT_PASS;
    }
}
