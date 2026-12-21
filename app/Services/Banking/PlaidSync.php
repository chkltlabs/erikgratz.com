<?php

namespace App\Services\Banking;

use App\Models\BankConnection;
use App\Models\Banking\BankFeedAccount as Feed;
use App\Models\Banking\BankTransaction as Transaction;
use ChkltLabs\Plaid\Responses\TransactionSyncPage;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;
use Throwable;

final class PlaidSync
{
    public function __construct(private PlaidApi $api, private BankLedger $ledger) {}

    public function run(BankConnection $connection): void
    {
        $lock = Cache::lock('banking:sync:'.$connection->id, 600);
        if (! $lock->get()) {
            throw new DomainException('This bank is already syncing.');
        }
        try {
            $connection->refresh();
            if (! $connection->user->is_admin || ! $this->api->configured() || ! $connection->access_token
                || $connection->environment !== $this->api->environment()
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
        $accessToken = $connection->access_token;
        $cursor = $connection->cursor;
        $changes = [];
        do {
            $page = $this->api->transactions($accessToken, $cursor);
            if ($page->transactions_update_status === 'NOT_READY') {
                throw new DomainException('The bank is preparing transactions. Sync again shortly.');
            }
            if (count($changes) >= 50 || ($page->has_more && $cursor === $page->next_cursor)) {
                throw new DomainException('Incomplete bank update. No changes were applied.');
            }
            $changes[] = $page;
            $cursor = $page->next_cursor;
        } while ($page->has_more);

        $response = $this->api->accounts($accessToken);
        if (! is_array($response->accounts ?? null) || ($response->item->institution_id ?? null) !== $connection->institution_id
            || ($connection->plaid_item_key && $connection->plaid_item_key !== hash('sha256', $response->item->item_id ?? ''))) {
            throw new DomainException('The linked accounts could not be verified.');
        }

        $issue = DB::transaction(function () use ($connection, $response, $changes, $cursor): ?DomainException {
            $current = BankConnection::lockForUpdate()->findOrFail($connection->id);
            if ($current->access_token !== $connection->access_token || $current->cursor !== $connection->cursor
                || in_array($current->status, ['revoking', 'disconnected'], true)) {
                throw new DomainException('The connection changed. Sync stopped.');
            }
            $this->remember($current, 'accounts/get', $response);
            foreach ($changes as $page) {
                $this->remember($current, 'transactions/sync', $page->raw());
            }

            // Keep the verified responses even if the USD ledger cannot use them.
            try {
                DB::transaction(fn () => $this->publish($current, $response->accounts, $changes, $cursor));
            } catch (DomainException $issue) {
                return $issue;
            }

            return null;
        });

        if ($issue !== null) {
            throw $issue;
        }
    }

    private function remember(BankConnection $connection, string $endpoint, #[SensitiveParameter] object $payload): void
    {
        $connection->plaidResponses()->firstOrCreate([
            'endpoint' => $endpoint,
            'fingerprint' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)),
        ], ['payload' => $payload]);
    }

    /** @param list<TransactionSyncPage> $changes */
    private function publish(BankConnection $current, #[SensitiveParameter] array $accounts, array $changes, string $cursor): void
    {
        $feeds = [];
        $organization = $this->ledger->organization($current->institution);
        foreach ($accounts as $account) {
            if (! in_array($account->type ?? null, ['depository', 'credit'], true)) {
                continue;
            }
            $balances = $account->balances ?? null;
            if (($balances->iso_currency_code ?? null) !== 'USD' || ! is_numeric($balances->current ?? null) || empty($account->account_id)) {
                throw new DomainException('This account needs a USD balance. No changes were applied.');
            }
            $id = $account->account_id;
            $feeds[$id] = Feed::updateOrCreate([
                'id' => hash('sha256', 'plaid:'.$current->id.':'.$id), 'user_id' => $current->user_id,
                'bank_connection_id' => $current->id,
            ], [
                'name' => Str::limit($account->name, 140, '').(empty($account->mask) ? '' : ' ••'.substr($account->mask, -4)),
                'source' => 'plaid', 'available_for_sync' => true, 'kind' => $account->type === 'credit' ? 'card' : 'account',
                'bank_institution_id' => $organization, 'currency' => 'USD',
                'balance' => $balances->current, 'available_balance' => $balances->available ?? null,
                'balance_date' => $balances->last_updated_datetime ?? now(),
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
    }

    /** @param array<string, Feed> $feeds */
    private function apply(BankConnection $connection, array $feeds, #[SensitiveParameter] TransactionSyncPage $page): void
    {
        $key = static fn (string $id): string => hash('sha256', 'plaid-txn:'.$connection->id.':'.$id);
        foreach ($page->removed as $removed) {
            $this->remove($key($removed->transaction_id));
        }
        foreach (array_merge($page->added, $page->modified) as $row) {
            if (! isset($feeds[$row->account_id])) {
                continue;
            }
            if (($row->iso_currency_code ?? null) !== 'USD' || empty($row->transaction_id) || ! is_numeric($row->amount ?? null)) {
                throw new DomainException('This transaction could not be verified.');
            }
            if (! empty($row->pending_transaction_id)) {
                $this->remove($key($row->pending_transaction_id));
            }
            $this->ledger->record($feeds[$row->account_id], $key($row->transaction_id), [
                'posted' => $row->date, 'amount' => -$row->amount, 'description' => $row->name,
                'payee' => $row->merchant_name ?? null, 'is_pending' => $row->pending,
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
