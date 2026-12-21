<?php

namespace Database\Seeders;

use App\Models\BankConnection;
use App\Models\User;
use Illuminate\Database\Seeder;

class BankConnectionSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isLocal() && ($user = User::erik())) {
            BankConnection::factory()->for($user)->create([
                'institution' => 'Demo bank', 'status' => 'disconnected', 'access_token' => null,
            ]);
        }
    }
}
