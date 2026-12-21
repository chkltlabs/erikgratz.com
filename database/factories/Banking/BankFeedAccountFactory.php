<?php

namespace Database\Factories\Banking;

use App\Models\Banking\BankFeedAccount;
use App\Models\Banking\BankInstitution;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class BankFeedAccountFactory extends Factory
{
    protected $model = BankFeedAccount::class;

    public function definition()
    {
        return [
            'id' => 'ACT-'.$this->faker->uuid,
            'user_id' => User::factory(),
            'bank_institution_id' => BankInstitution::factory(),
            'name' => $this->faker->words(3, true),
            'currency' => 'USD',
            'balance' => $this->faker->randomFloat(2, 0, 10000),
            'available_balance' => $this->faker->randomFloat(2, 0, 10000),
            'balance_date' => now(),
        ];
    }
}
