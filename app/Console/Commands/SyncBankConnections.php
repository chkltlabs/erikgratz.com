<?php

namespace App\Console\Commands;

use App\Models\BankConnection;
use App\Services\Banking\PlaidClient;
use App\Services\Banking\PlaidSync;
use DomainException;
use Illuminate\Console\Command;

class SyncBankConnections extends Command
{
    protected $signature = 'banking:sync {--pending : Process due requests recorded by Plaid webhooks}';

    protected $description = 'Refresh approved read-only bank connections';

    public function handle(PlaidClient $client, PlaidSync $sync): int
    {
        if (! $client->configured()) {
            return self::SUCCESS;
        }

        $result = self::SUCCESS;
        $pending = (bool) $this->option('pending');
        $connections = BankConnection::where('environment', $client->environment())
            ->dueForSync()->where('owner_type', 'user')->with('user')
            ->when($pending, fn ($query) => $query->pendingSync())->lazyById();

        foreach ($connections as $connection) {
            if (! $connection->user?->is_admin) {
                continue;
            }

            try {
                $sync->run($connection, pendingOnly: $pending);
            } catch (DomainException) {
                $this->error('Bank connection #'.$connection->id.' needs attention.');
                $result = self::FAILURE;
            }
        }

        return $result;
    }
}
