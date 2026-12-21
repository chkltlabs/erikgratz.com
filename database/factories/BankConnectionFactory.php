<?php

namespace Database\Factories;

use App\Models\BankConnection;
use App\Models\User;
use ChkltLabs\LaravelPlaid\Database\Factories\ConnectionFactory;

class BankConnectionFactory extends ConnectionFactory
{
    protected $model = BankConnection::class;

    public function definition(): array
    {
        return [
            'owner_id' => User::factory()->admin(),
            'owner_type' => 'user',
            'institution' => 'Chase',
            'institution_id' => 'ins_56',
        ] + parent::definition();
    }
}
