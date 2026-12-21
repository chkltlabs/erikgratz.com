<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class BankConnectionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory()->admin(),
            'institution' => 'Chase',
            'institution_id' => 'ins_56',
            'environment' => 'sandbox',
            'access_token' => 'fake-'.fake()->uuid(),
        ];
    }
}
