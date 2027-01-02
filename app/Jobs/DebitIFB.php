<?php

namespace App\Jobs;

use App\Models\Card;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class DebitIFB implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(): void
    {
        $cards = Card::where('interest_free_balance', '>', 0)
            ->statementClosesToday()
            ->get();
        foreach ($cards as $card) {
            if ($card->interest_free_balance_debited_on?->isToday()) {
                continue;
            }
            $card->interest_free_balance_debited_on = today();
            $card->interest_free_balance = $card->interestFreeBalanceAfterPayment();
            if ($card->interest_free_balance == 0) {
                $card->interest_free_balance_payment = 0;
            }
            $card->save();
        }
    }
}
