<?php

namespace App\Jobs;

use App\Models\Card;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ZeroISB implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(): void
    {
        $today = today();
        $cards = Card::where('due_date', $today->isLastOfMonth() ? '>=' : '=', $today->day)->get();
        foreach ($cards as $card) {
            if (! $card->bankFeedAccount()->where('use_balance', true)->exists()) {
                $card->balance -= $card->interest_saving_balance;
            }
            $card->interest_saving_balance = 0;
            $card->estimated_isb = null;
            $card->plaid_statement_date = null;
            $card->save();
        }
    }
}
