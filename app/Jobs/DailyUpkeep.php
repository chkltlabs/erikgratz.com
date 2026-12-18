<?php

namespace App\Jobs;

use App\Services\TravelWallet\BenefitRefresher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;

class DailyUpkeep implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        Artisan::call('fx:refresh');

        app(BenefitRefresher::class)->refreshAll();

        Artisan::call('app:simple-fin-intake', ['--start-date' => now()->subDays(14)->toDateString()]);

        ZeroISB::dispatch();
        DebitIFB::dispatch();
        GuessISB::dispatch()->delay(600);
    }
}
