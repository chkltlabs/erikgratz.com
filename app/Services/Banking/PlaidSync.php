<?php

namespace App\Services\Banking;

use App\Models\BankConnection;
use App\Models\Banking\BankFeedAccount as Feed;
use App\Models\Banking\BankTransaction as Transaction;
use ChkltLabs\LaravelPlaid\Events\AccessEnded;
use ChkltLabs\LaravelPlaid\Events\ApplyingSync;
use ChkltLabs\LaravelPlaid\Events\SyncStarting;
use ChkltLabs\LaravelPlaid\Models\SyncRun;
use ChkltLabs\LaravelPlaid\SyncConnection;
use DomainException;
use Illuminate\Support\Str;

final class PlaidSync
{
    public function __construct(private PlaidClient $client, private SyncConnection $sync, private BankLedger $ledger, private HouseholdBanking $household) {}

    public function run(BankConnection $connection, bool $pendingOnly = false): ?SyncRun
    {
        return $pendingOnly ? $this->sync->runPending($connection) : $this->sync->run($connection);
    }

    public function authorize(SyncStarting $event): void
    {
        $connection = $event->connection;
        if ($connection->owner_type !== 'user' || ! $this->household->canSync($connection->owner) || ! $this->client->configured()) {
            throw new DomainException('This connection is paused.');
        }
    }

    public function stop(AccessEnded $event): void
    {
        Feed::withoutGlobalScope('feedOwner')->where('bank_connection_id', $event->connection->getKey())
            ->update(['use_balance' => false, 'available_for_sync' => false]);
    }

    public function handle(ApplyingSync $event): void
    {
        if ($event->connection->owner_type !== 'user') {
            return;
        }
        $connection = BankConnection::findOrFail($event->connection->id);
        if (! $this->household->canSync($connection->user) || ! $this->client->configured()) {
            throw new DomainException('This connection is paused.');
        }

        $feeds = [];
        $organization = $this->ledger->organization($connection->institution);
        foreach ($event->connection->accounts()->where('active', true)->where('iso_currency_code', 'USD')->whereIn('type', ['depository', 'credit'])->lazyById() as $account) {
            $feeds[$account->id] = Feed::withoutGlobalScope('feedOwner')->updateOrCreate([
                'id' => self::feedId($connection, $account->provider_id),
                'user_id' => $connection->user->id,
                'bank_connection_id' => $connection->id,
            ], [
                'name' => Str::limit($account->name ?? 'Account', 140, '').(empty($account->mask) ? '' : ' ••'.substr($account->mask, -4)),
                'source' => 'plaid', 'available_for_sync' => true, 'kind' => $account->type === 'credit' ? 'card' : 'account',
                'bank_institution_id' => $organization, 'currency' => 'USD',
                'balance' => $account->current, 'available_balance' => $account->available,
                'balance_date' => $account->provider_updated_at ?? $event->run->created_at,
            ]);
        }
        $connection->ledgerFeeds()->withoutGlobalScope('feedOwner')->whereNotIn('id', collect($feeds)->pluck('id'))
            ->update(['use_balance' => false, 'available_for_sync' => false]);

        foreach ($event->connection->transactions()->where('sync_run_id', $event->run->id)->lazyById() as $row) {
            $id = $this->ledgerId($connection, $row->provider_id);
            if ($row->removed_at !== null) {
                Transaction::withoutGlobalScope('feedOwner')->whereIn('bank_feed_account_id', $connection->ledgerFeeds()
                    ->withoutGlobalScope('feedOwner')->select('id'))->find($id)?->delete();

                continue;
            }

            $feed = $feeds[$row->account_id] ?? null;
            if ($feed === null || $row->iso_currency_code !== 'USD') {
                continue;
            }

            $stored = $this->ledger->record($feed, $id, [
                'plaid_transaction_id' => $row->id,
                'posted' => $row->date->toDateString(),
                'transacted_at' => $row->authorized_datetime,
                'amount' => -$row->amount, 'description' => $row->name ?? 'Transaction',
                'payee' => $row->merchant_name, 'is_pending' => $row->pending,
            ]);
            if ($stored->wasRecentlyCreated && $row->pending_provider_id) {
                $pending = $feed->transactions()->withoutGlobalScope('feedOwner')->withTrashed()
                    ->find($this->ledgerId($connection, $row->pending_provider_id));
                if ($pending?->spend_id !== null) {
                    $stored->update([
                        'spend_id' => $pending->spend_id, 'spend_type' => $pending->spend_type,
                        'is_confirmed' => $pending->is_confirmed && $pending->amount === $stored->amount,
                    ]);
                }
            }
        }

        foreach ($feeds as $feed) {
            $this->ledger->publish($feed);
        }
    }

    public static function feedId(BankConnection $connection, string $providerId): string
    {
        return hash('sha256', 'plaid:'.$connection->id.':'.$providerId);
    }

    private function ledgerId(BankConnection $connection, string $providerId): string
    {
        return hash('sha256', 'plaid-txn:'.$connection->id.':'.$providerId);
    }
}
