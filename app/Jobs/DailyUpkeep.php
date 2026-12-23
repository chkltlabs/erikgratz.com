<?php

namespace App\Jobs;

use App\Models\Payment;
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

    public function handle(): void
    {
        $today = now()->toDateString();
        Payment::markScheduledPaymentsPaid($today, $today);

        Artisan::call('fx:refresh');

        app(BenefitRefresher::class)->refreshAll();

        ZeroISB::dispatch();
        DebitIFB::dispatch();
        GuessISB::dispatch()->delay(600);
    }
}
