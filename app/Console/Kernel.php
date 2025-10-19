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
        // Gap Analysis - каждый час (находит пропущенные ID сделок)
        $schedule->command('app:sync-stage-history', ['--gap-analysis'])
            ->hourly()
            ->withoutOverlapping()
            ->runInBackground()
            ->appendOutputTo(storage_path('logs/sync-gap-analysis.log'));

        // Incremental Sync - каждые 5 минут (синхронизирует изменения)
        $schedule->command('app:verify-sync', ['--fix'])
            ->everyFiveMinutes()
            ->withoutOverlapping()
            ->runInBackground()
            ->appendOutputTo(storage_path('logs/sync-incremental.log'));

        // Verify Sync - каждые 15 минут (проверяет консистентность)
        $schedule->command('app:verify-sync')
            ->everyFifteenMinutes()
            ->withoutOverlapping()
            ->runInBackground()
            ->appendOutputTo(storage_path('logs/sync-verify.log'));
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
