<?php

namespace App\Console;

use App\Jobs\DailyUpkeep;
use App\Jobs\DumpState;
use App\Jobs\HourlyUpkeep;
use App\Jobs\IngestTravelPromos;
use App\Services\Security\SecurityMonitor;
use Chkltlabs\Decoy\Signal;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Log;

class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        //
    ];

    /**
     * Define the application's command schedule.
     *
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        $schedule->command('decoy:prune')->daily()->withoutOverlapping();
        $schedule->command('decoy:verify')->dailyAt('06:00')->when(fn (): bool => config('security.enabled'));
        $schedule->call(function (): void {
            if (now()->addDays(30)->gte(config('security.expires'))) {
                Log::channel('daily')->warning('Renew the security.txt expiration date within 30 days.');
                if (SecurityMonitor::enabled()) {
                    app(SecurityMonitor::class)->report(new Signal('disclosure-expiry', 'health', 'internal', true));
                }
            }
        })->daily();
        $schedule->command('cache:prune-stale-tags')->hourly();
        $schedule->command('telescope:prune')->daily();
        $schedule->command('horizon:snapshot')->everyFiveMinutes();
        $schedule->job(HourlyUpkeep::class)->hourly();
        $schedule->command('banking:sync')->everySixHours()->withoutOverlapping(60);
        if (filled(config('plaid.webhook_url'))) {
            $schedule->command('banking:sync --pending')->everyMinute()->withoutOverlapping(10);
        }
        $schedule->job(DailyUpkeep::class)->dailyAt('20:00');
        $schedule->job(IngestTravelPromos::class)->dailyAt('06:30');
        $schedule->command('fx:refresh')->dailyAt('17:30');
        $schedule->job(DumpState::class)->dailyAt('23:50');
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
