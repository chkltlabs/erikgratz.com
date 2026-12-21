<?php

namespace Database\Factories\Banking;

use App\Models\Banking\BankFeedAccount;
use App\Models\Banking\BankTransaction;
use Illuminate\Database\Eloquent\Factories\Factory;

class BankTransactionFactory extends Factory
{
    protected $model = BankTransaction::class;

    public function definition()
    {
        return [
            'id' => 'TRX-'.$this->faker->uuid,
            'bank_feed_account_id' => BankFeedAccount::factory(),
            'posted' => $this->faker->dateTimeThisMonth,
            'amount' => $this->faker->randomFloat(2, -1000, 1000),
            'description' => $this->faker->sentence,
            'payee' => $this->faker->company,
            'memo' => $this->faker->optional()->sentence,
            'transacted_at' => $this->faker->optional()->dateTimeThisMonth,
        ];
    }
}
