<?php

namespace App\Services\Banking;

use App\Models\Account;
use App\Models\Card;
use App\Models\SimpleFin\SimpleFinAccount as Feed;
use App\Models\SimpleFin\SimpleFinOrganization as Institution;
use App\Models\SimpleFin\SimpleFinTransaction as Transaction;
use App\Models\SimpleFinRule;
use App\Models\User;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class BankLedger
{
    private Collection $rules;

    public function target(User $owner, string $key): Card|Account
    {
        [$type, $id] = array_pad(explode(':', $key, 2), 2, null);
        $query = match ($type) {
            'account' => Account::query()->where('currency', 'USD'),
            'card' => Card::query(),
            default => throw new DomainException('Select a bank account or credit card.'),
        };

        return $query->forUser($owner)->lockForUpdate()->findOrFail($id);
    }

    public function organization(string $name): string
    {
        return Institution::firstOrCreate(['id' => 'bank-'.Str::slug($name)], ['name' => $name])->id;
    }

    /** Bank-provided values only. Keep existing category decisions on correction or replay. */
    public function record(Feed $feed, string $key, array $data): Transaction
    {
        $transaction = Transaction::withTrashed()->firstOrNew(['id' => $key, 'simple_fin_account_id' => $feed->id]);
        $transaction->fill($data);
        $transaction->removed_at = null;
        if ($transaction->transfer_pair && $transaction->isDirty(['amount', 'is_pending', 'posted'])) {
            Transaction::where('transfer_pair', $transaction->transfer_pair)->update(['transfer_pair' => null]);
            $transaction->transfer_pair = null;
        }
        if (! $transaction->exists && ! $transaction->is_pending) {
            $this->rules ??= SimpleFinRule::all();
            $text = Str::lower($transaction->payee.' '.$transaction->description);
            $rule = $this->rules->first(fn (SimpleFinRule $rule): bool => filled($rule->pattern)
                && Str::contains($text, Str::lower($rule->pattern)));
            if ($rule) {
                $transaction->fill($rule->only(['spend_type', 'spend_id']));
            }
        }
        $transaction->save();

        return $transaction;
    }

    public function map(User $owner, string $id, string $target, bool $useBalance): void
    {
        DB::transaction(function () use ($owner, $id, $target, $useBalance): void {
            $feed = Feed::where('user_id', $owner->id)->whereNotNull('source')->lockForUpdate()->findOrFail($id);
            if ($target === '' && $feed->source === 'plaid') {
                $feed->associated()->dissociate();
                $feed->update(['use_balance' => false]);

                return;
            }
            $account = $this->target($owner, $target);
            if ($account->getMorphClass() !== $feed->kind || ($feed->source === 'file' && ! $feed->associated?->is($account))) {
                throw new DomainException('The account type or statement destination does not match.');
            }
            if ($useBalance && ($feed->balance === null || ($feed->source === 'plaid'
                && (! $feed->available_for_sync || $feed->connection?->status !== 'synced' || $feed->connection->environment !== 'production')))) {
                throw new DomainException('A successful live sync or dated statement balance is required.');
            }
            if ($account->simpleFinAccount()->whereKeyNot($id)->whereNotNull('source')->where('use_balance', true)->exists() && $useBalance) {
                throw new DomainException('Turn off the previous balance source first.');
            }

            $feed->associated()->associate($account);
            $feed->update(['use_balance' => $useBalance]);
            $this->publish($feed);
        });
    }

    public function publish(Feed $feed): void
    {
        if (! $feed->use_balance || $feed->balance === null) {
            return;
        }

        $target = $this->target($feed->user, $feed->associated_type.':'.$feed->associated_id);
        $target->balance = $feed->balance;
        if ($target instanceof Card && $feed->source === 'plaid'
            && $feed->transactions()->withTrashed()->where('is_pending', true)->exists()) {
            $target->pending = -$feed->transactions()->where('is_pending', true)->sum('amount');
        }
        $target->save();
    }
}
