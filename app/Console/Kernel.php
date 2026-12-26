<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        $schedule->command('enrollments:expire')
            ->everyFiveMinutes()
            ->withoutOverlapping(10);

        $schedule->command('announcements:publish-due')
            ->everyMinute()
            ->withoutOverlapping(10);

        // Shared hosting cannot keep a long-lived worker alive, so drain one job per
        // scheduler tick; retry_after in config/queue.php keeps long jobs single-run.
        $schedule->command('queue:work --once --timeout=21600 --tries=2')
            ->everyMinute()
            ->withoutOverlapping(10);
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
