<?php

namespace Database\Factories\Banking;

use App\Models\Banking\BankInstitution;
use Illuminate\Database\Eloquent\Factories\Factory;

class BankInstitutionFactory extends Factory
{
    protected $model = BankInstitution::class;

    public function definition()
    {
        return [
            'id' => 'ORG-'.$this->faker->uuid,
            'name' => $this->faker->company,
            'domain' => $this->faker->domainName,
            'url' => $this->faker->url,
        ];
    }
}
