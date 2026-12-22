<?php

namespace App\Console\Commands;

use App\Models\BankConnection;
use App\Models\User;
use App\Services\Banking\HouseholdBanking;
use App\Services\Banking\PlaidClient;
use App\Services\Banking\PlaidSync;
use App\Services\Banking\Reconciliation;
use DomainException;
use Illuminate\Console\Command;

class SyncBankConnections extends Command
{
    protected $signature = 'banking:sync {--pending : Process due requests recorded by Plaid webhooks}';

    protected $description = 'Refresh approved read-only bank connections';

    public function handle(PlaidClient $client, PlaidSync $sync, HouseholdBanking $household, Reconciliation $reconciliation): int
    {
        if (! $client->configured()) {
            return self::SUCCESS;
        }

        $result = self::SUCCESS;
        $updated = false;
        $pending = (bool) $this->option('pending');
        $connections = BankConnection::where('environment', $client->environment())
            ->dueForSync()->where('owner_type', 'user')->with('user')
            ->when($pending, fn ($query) => $query->pendingSync())->lazyById();

        foreach ($connections as $connection) {
            if (! $household->canSync($connection->user)) {
                continue;
            }

            try {
                $run = $sync->run($connection, pendingOnly: $pending);
                $updated = $updated || $run?->status === 'succeeded';
            } catch (DomainException) {
                $this->error('Bank connection #'.$connection->id.' needs attention.');
                $result = self::FAILURE;
            }
        }

        $manager = $updated ? User::erik() : null;
        if ($manager && $household->canManage($manager)) {
            $reconciliation->acceptHouseholdMatches($manager);
        }

        return $result;
    }
}
