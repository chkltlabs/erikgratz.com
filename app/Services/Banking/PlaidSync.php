<?php

namespace App\Services\Banking;

use App\Models\BankConnection;
use App\Models\SimpleFin\SimpleFinAccount as Feed;
use App\Models\SimpleFin\SimpleFinTransaction as Transaction;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class PlaidSync
{
    public function __construct(private PlaidClient $client, private BankLedger $ledger) {}

    public function run(BankConnection $connection): void
    {
        $lock = Cache::lock('banking:sync:'.$connection->id, 600);
        if (! $lock->get()) {
            throw new DomainException('This bank is already syncing.');
        }
        try {
            $connection->refresh();
            if (! $connection->user->is_admin || ! $this->client->configured() || ! $connection->access_token
                || $connection->environment !== $this->client->environment()
                || ! in_array($connection->status, ['ready', 'synced', 'retry'], true)) {
                throw new DomainException('This connection is paused.');
            }
            try {
                $this->fetch($connection);
            } catch (Throwable $error) {
                $login = $error instanceof DomainException && $error->getCode() === 401;
                BankConnection::whereKey($connection)->whereIn('status', ['ready', 'synced', 'retry'])
                    ->update(['status' => $login ? 'reauthorize' : 'retry']);
                throw $error instanceof DomainException ? $error : new DomainException('Sync failed. The previous data is unchanged.');
            }
        } finally {
            $lock->release();
        }
    }

    private function fetch(BankConnection $connection): void
    {
        $access = ['access_token' => $connection->access_token];
        $cursor = $connection->cursor;
        $changes = [];
        do {
            $page = $this->client->request('transactions/sync', $access + array_filter(['cursor' => $cursor, 'count' => 500]));
            if (($page['transactions_update_status'] ?? null) === 'NOT_READY') {
                throw new DomainException('The bank is preparing transactions. Sync again shortly.');
            }
            if (! is_bool($page['has_more'] ?? null) || ! is_string($page['next_cursor'] ?? null)
                || ! is_array($page['added'] ?? null) || ! is_array($page['modified'] ?? null)
                || ! is_array($page['removed'] ?? null) || count($changes) >= 50
                || ($page['has_more'] && $cursor === $page['next_cursor'])) {
                throw new DomainException('Incomplete bank update. No changes were applied.');
            }
            $changes[] = $page;
            $cursor = $page['next_cursor'];
        } while ($page['has_more']);

        $response = $this->client->request('accounts/get', $access);
        if (empty($response['accounts']) || ($response['item']['institution_id'] ?? null) !== $connection->institution_id
            || ($connection->plaid_item_key && $connection->plaid_item_key !== hash('sha256', $response['item']['item_id'] ?? ''))) {
            throw new DomainException('The linked accounts could not be verified.');
        }

        DB::transaction(function () use ($connection, $response, $changes, $cursor): void {
            $current = BankConnection::lockForUpdate()->findOrFail($connection->id);
            if ($current->access_token !== $connection->access_token || $current->cursor !== $connection->cursor
                || in_array($current->status, ['revoking', 'disconnected'], true)) {
                throw new DomainException('The connection changed. Sync stopped.');
            }
            $feeds = [];
            $organization = $this->ledger->organization($current->institution);
            foreach ($response['accounts'] as $account) {
                if (! in_array($account['type'], ['depository', 'credit'], true)) {
                    continue;
                }
                $balances = $account['balances'];
                if (($balances['iso_currency_code'] ?? null) !== 'USD' || ! is_numeric($balances['current'] ?? null) || empty($account['account_id'])) {
                    throw new DomainException('This account needs a USD balance. No changes were applied.');
                }
                $id = $account['account_id'];
                $feeds[$id] = Feed::updateOrCreate([
                    'id' => hash('sha256', 'plaid:'.$current->id.':'.$id), 'user_id' => $current->user_id,
                    'bank_connection_id' => $current->id,
                ], [
                    'name' => Str::limit($account['name'], 140, '').(empty($account['mask']) ? '' : ' ••'.substr($account['mask'], -4)),
                    'source' => 'plaid', 'available_for_sync' => true, 'kind' => $account['type'] === 'credit' ? 'card' : 'account',
                    'simple_fin_organization_id' => $organization, 'currency' => 'USD',
                    'balance' => $balances['current'], 'available_balance' => $balances['available'] ?? null,
                    'balance_date' => $balances['last_updated_datetime'] ?? now(),
                ]);
            }
            if (! $feeds) {
                throw new DomainException('No supported checking, savings or credit accounts were returned.');
            }
            $current->accounts()->whereNotIn('id', collect($feeds)->pluck('id'))->update(['use_balance' => false, 'available_for_sync' => false]);
            foreach ($changes as $page) {
                $this->apply($current, $feeds, $page);
            }
            foreach ($feeds as $feed) {
                $this->ledger->publish($feed);
            }
            $current->update(['status' => 'synced', 'cursor' => $cursor, 'last_synced_at' => now()]);
        });
    }

    /** @param array<string, Feed> $feeds */
    private function apply(BankConnection $connection, array $feeds, array $page): void
    {
        $key = static fn (string $id): string => hash('sha256', 'plaid-txn:'.$connection->id.':'.$id);
        foreach ($page['removed'] as $removed) {
            $this->remove($key($removed['transaction_id']));
        }
        foreach (array_merge($page['added'], $page['modified']) as $row) {
            if (! isset($feeds[$row['account_id']])) {
                continue;
            }
            if (($row['iso_currency_code'] ?? null) !== 'USD' || empty($row['transaction_id']) || ! is_numeric($row['amount'] ?? null)) {
                throw new DomainException('This transaction could not be verified.');
            }
            if (! empty($row['pending_transaction_id'])) {
                $this->remove($key($row['pending_transaction_id']));
            }
            $this->ledger->record($feeds[$row['account_id']], $key($row['transaction_id']), [
                'posted' => $row['date'], 'amount' => -$row['amount'], 'description' => $row['name'],
                'payee' => $row['merchant_name'] ?? null, 'is_pending' => $row['pending'],
            ]);
        }
    }

    private function remove(string $id): void
    {
        $transaction = Transaction::find($id);
        if ($transaction?->transfer_pair) {
            Transaction::where('transfer_pair', $transaction->transfer_pair)->update(['transfer_pair' => null]);
        }
        $transaction?->delete();
    }
}
