<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class SecurityEventFactory extends Factory
{
    public function definition(): array
    {
        return ['category' => 'form', 'action' => 'observe', 'severity' => 'low', 'detector' => 'spatie', 'surface' => 'contact', 'phase' => 'baseline'];
    }
}
