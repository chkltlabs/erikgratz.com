<?php

namespace App\Jobs;

use App\Models\Card;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

class GuessISB implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(): void
    {
        DB::transaction(function (): void {
            $cards = Card::where('interest_saving_balance', 0)
                ->whereNull('plaid_statement_date')
                ->whereNull('estimated_isb')
                ->statementClosesToday()
                ->lockForUpdate()->get();

            foreach ($cards as $card) {
                $card->estimated_isb = $card->balance + $card->pending - $card->interest_free_balance;
                $card->interest_saving_balance = $card->estimated_isb;
                $card->save();
            }
        });
    }
}
