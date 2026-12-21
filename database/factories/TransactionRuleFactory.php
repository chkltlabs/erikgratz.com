<?php

namespace Database\Factories;

use App\Models\Spend;
use App\Models\TransactionRule;
use Illuminate\Database\Eloquent\Factories\Factory;

class TransactionRuleFactory extends Factory
{
    protected $model = TransactionRule::class;

    public function definition()
    {
        return [
            'pattern' => $this->faker->word,
            'spend_type' => 'spend',
            'spend_id' => Spend::factory(),
        ];
    }
}
