<?php

namespace App\Services\Banking;

use App\Models\BankConnection;
use App\Models\Card;
use ChkltLabs\LaravelPlaid\Events\SyncCompleted;
use ChkltLabs\LaravelPlaid\PlaidApi;
use ChkltLabs\Plaid\Exceptions\ApiException;
use ChkltLabs\Plaid\PlaidException;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

final class PlaidLiabilities
{
    public function __construct(private PlaidApi $api, private HouseholdBanking $household) {}

    public function handle(SyncCompleted $event): void
    {
        if (! config('services.plaid.liabilities_enabled') || $this->api->environment() !== 'production') {
            return;
        }

        $connection = BankConnection::where('owner_type', 'user')->where('environment', 'production')
            ->where('status', 'synced')->whereNotNull('access_token')->find($event->connectionId);
        if (! $connection || ! $this->household->canSync($connection->user)) {
            return;
        }

        $feeds = $this->cardFeeds($connection)->pluck('associated_id', 'id');
        if ($feeds->isEmpty()) {
            return;
        }

        $accounts = $connection->accounts()->where('active', true)->where('type', 'credit')
            ->where('iso_currency_code', 'USD')->pluck('provider_id')
            ->filter(fn (string $id): bool => $feeds->has(PlaidSync::feedId($connection, $id)))->values();
        if ($accounts->isEmpty()) {
            return;
        }

        try {
            $response = $this->api->sdk()->liabilities->list($connection->access_token, ['account_ids' => $accounts->all()]);
        } catch (PlaidException $error) {
            if ($error instanceof ApiException && in_array($error->errorCode(), ['ADDITIONAL_CONSENT_REQUIRED', 'ACCESS_NOT_GRANTED'], true)) {
                $connection->update(['health_action' => 'update_link']);
            }
            Log::warning('Plaid card statements unavailable.', ['connection_id' => $connection->id] + $error->getLogContext());

            return;
        }

        $itemId = $response->item->item_id ?? null;
        if (($response->item->institution_id ?? null) !== $connection->institution_id
            || ($connection->plaid_item_key && (! is_string($itemId) || hash('sha256', $itemId) !== $connection->plaid_item_key))
            || ! is_array($response->liabilities->credit ?? null)) {
            return;
        }

        foreach ($response->liabilities->credit as $statement) {
            $accountId = $statement->account_id ?? null;
            if (! $accounts->containsStrict($accountId) || ! $this->isCurrentStatement($statement)) {
                continue;
            }

            $feedId = PlaidSync::feedId($connection, $accountId);
            DB::transaction(function () use ($connection, $feedId, $feeds, $statement): void {
                $feed = $this->cardFeeds($connection)->where('associated_id', $feeds[$feedId])->lockForUpdate()->find($feedId);
                if (! $feed) {
                    return;
                }

                $card = Card::forUser($connection->user)->lockForUpdate()->find($feed->associated_id);
                if ($card) {
                    $this->apply($card, $statement);
                }
            });
        }
    }

    private function cardFeeds(BankConnection $connection): HasMany
    {
        return $connection->ledgerFeeds()->withoutGlobalScope('feedOwner')
            ->where('user_id', $connection->owner_id)->where('source', 'plaid')
            ->where('kind', 'card')->where('associated_type', 'card')
            ->whereIn('associated_id', Card::forUser($connection->user)->whereNull('plaid_statement_date')->select('id'))
            ->where('use_balance', true)->where('available_for_sync', true);
    }

    private function isCurrentStatement(object $statement): bool
    {
        return Validator::make((array) $statement, [
            'last_statement_balance' => ['required', 'numeric:strict'],
            'last_statement_issue_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'next_payment_due_date' => ['nullable', 'date_format:Y-m-d', 'after:today'],
        ])->passes();
    }

    private function apply(Card $card, object $statement): void
    {
        // Only a blank ISB or an untouched GuessISB result can be replaced.
        if ($card->plaid_statement_date || $card->interest_saving_balance != ($card->estimated_isb ?? 0)) {
            return;
        }

        $today = today();
        $lastDue = Card::dateOnDay($today, $card->due_date);
        if ($lastDue->gt($today)) {
            $lastDue = Card::dateOnDay($today->copy()->subMonthNoOverflow(), $card->due_date);
        }
        if ($statement->last_statement_issue_date <= $lastDue->toDateString()) {
            return;
        }

        // DebitIFB may run before or after this statement arrives.
        $remaining = $card->interest_free_balance_debited_on?->gt($lastDue)
            ? $card->interest_free_balance
            : $card->interestFreeBalanceAfterPayment();
        $card->interest_saving_balance = max(0.0, round($statement->last_statement_balance - $remaining, 2));
        $card->plaid_statement_date = $statement->last_statement_issue_date;
        $card->estimated_isb = null;
        $card->save();
    }
}
