<?php

namespace App\Console\Commands;

use App\Models\BankConnection;
use App\Services\Banking\PlaidClient;
use App\Services\Banking\PlaidSync;
use DomainException;
use Illuminate\Console\Command;

class SyncBankConnections extends Command
{
    protected $signature = 'banking:sync';

    protected $description = 'Refresh approved read-only bank connections';

    public function handle(PlaidClient $client, PlaidSync $sync): int
    {
        if (! $client->configured()) {
            return self::SUCCESS;
        }

        $result = self::SUCCESS;
        $connections = BankConnection::where('environment', $client->environment())
            ->whereNotNull('access_token')->whereIn('status', ['ready', 'synced', 'retry'])
            ->where('owner_type', 'user')->with('user')->lazyById();

        foreach ($connections as $connection) {
            if (! $connection->user?->is_admin) {
                continue;
            }

            try {
                $sync->run($connection);
            } catch (DomainException) {
                $this->error('Bank connection #'.$connection->id.' needs attention.');
                $result = self::FAILURE;
            }
        }

        return $result;
    }
}
