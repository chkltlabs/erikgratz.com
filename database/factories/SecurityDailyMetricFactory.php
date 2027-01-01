<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class SecurityDailyMetricFactory extends Factory
{
    public function definition(): array
    {
        return ['day' => now()->toDateString(), 'count' => 1, 'metric' => 'traffic', 'detector' => 'spatie', 'surface' => 'contact', 'phase' => 'baseline'];
    }
}
