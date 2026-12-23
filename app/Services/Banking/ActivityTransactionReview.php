<?php

namespace App\Services\Banking;

use App\Models\Activity;
use App\Models\Banking\BankTransaction;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class ActivityTransactionReview
{
    private const LOCATION_RADIUS_KM = 25;

    private const LATE_POSTING_DAYS = 3;

    public function __construct(private HouseholdBanking $household) {}

    public function visibleTransactions(User $user): Builder
    {
        abort_unless($user->is_admin, 403);

        if ($this->household->canManage($user)) {
            return $this->household->transactions($user);
        }

        return BankTransaction::whereHas('account', fn (Builder $feeds) => $feeds
            ->where('user_id', $user->id)->whereNotNull('source')->where('currency', 'USD'))->with('account');
    }

    public function forReview(Builder $query, Activity $activity, string $status): Builder
    {
        if (in_array($status, ['approved', 'denied'], true)) {
            return $query->whereHas('activities', fn (Builder $activities) => $activities
                ->whereKey($activity->id)->where('activity_bank_transaction.approved', $status === 'approved'));
        }

        $this->expenses($query)->whereDoesntHave('activities', fn (Builder $activities) => $activities
            ->where(fn (Builder $excluded) => $excluded->whereKey($activity->id)->orWhere('activity_bank_transaction.approved', true)));

        $dates = [$activity->start_date->toDateString(), $activity->end_date->toDateString()];
        $timestamps = [$activity->start_date->startOfDay(), $activity->end_date->endOfDay()];
        $nearby = $this->lateLocationMatches(clone $query, $activity);

        return $query->where(fn (Builder $matches) => $matches
            ->whereHas('plaidTransaction', fn (Builder $plaid) => $plaid->whereBetween('authorized_date', $dates))
            ->orWhere(fn (Builder $ledger) => $ledger
                ->whereDoesntHave('plaidTransaction', fn (Builder $plaid) => $plaid->whereNotNull('authorized_date'))
                ->where(fn (Builder $date) => $date->whereBetween('bank_transactions.transacted_at', $timestamps)
                    ->orWhere(fn (Builder $posted) => $posted->whereNull('bank_transactions.transacted_at')
                        ->whereBetween('bank_transactions.posted', $timestamps))))
            ->orWhereIn('bank_transactions.id', $nearby));
    }

    public function decide(User $user, Activity $activity, BankTransaction $record, ?bool $approved): void
    {
        DB::transaction(function () use ($user, $activity, $record, $approved): void {
            $transaction = $this->visibleTransactions($user)->lockForUpdate()->findOrFail($record->id);

            if ($approved === null) {
                $activity->bankTransactions()->detach($transaction);

                return;
            }

            $activity = Activity::findOrFail($activity->id);
            if (! $this->forReview($this->visibleTransactions($user)->whereKey($transaction->id), $activity, 'possible')->exists()) {
                throw new DomainException('This transaction is no longer available for review.');
            }

            $activity->bankTransactions()->attach($transaction, ['approved' => $approved]);
        });
    }

    public function total(User $user, ?Activity $activity = null): float
    {
        return -(float) $this->expenses($this->visibleTransactions($user))
            ->whereHas('activities', fn (Builder $activities) => $activities
                ->when($activity, fn (Builder $query) => $query->whereKey($activity->id))
                ->where('activity_bank_transaction.approved', true))
            ->sum('bank_transactions.amount');
    }

    private function expenses(Builder $query): Builder
    {
        return $query->postedActivity()->whereNull('bank_transactions.household_transfer_pair')
            ->where('bank_transactions.amount', '<', 0);
    }

    /** @return list<string> */
    private function lateLocationMatches(Builder $query, Activity $activity): array
    {
        if (! $activity->hasCoordinates()) {
            return [];
        }

        return $query->whereBetween('bank_transactions.posted', [
            $activity->end_date->copy()->addDay()->startOfDay(),
            $activity->end_date->copy()->addDays(self::LATE_POSTING_DAYS)->endOfDay(),
        ])
            ->whereNull('bank_transactions.transacted_at')
            ->whereHas('plaidTransaction', fn (Builder $plaid) => $plaid->whereNull('authorized_date'))
            ->withoutEagerLoads()
            ->with('plaidTransaction:id,payload')
            ->get(['bank_transactions.id', 'bank_transactions.plaid_transaction_id'])
            ->filter(fn (BankTransaction $row): bool => $this->nearby($activity, $row->plaidTransaction->payload?->location ?? null))
            ->modelKeys();
    }

    private function nearby(Activity $activity, ?object $location): bool
    {
        if (! is_numeric($location->lat ?? null) || ! is_numeric($location->lon ?? null)) {
            return false;
        }

        $latitude = deg2rad($activity->latitude);
        $merchantLatitude = deg2rad((float) $location->lat);
        $longitudeDelta = deg2rad((float) $location->lon - $activity->longitude);
        $distance = sin(($merchantLatitude - $latitude) / 2) ** 2
            + cos($latitude) * cos($merchantLatitude) * sin($longitudeDelta / 2) ** 2;

        return 2 * 6371 * asin(sqrt(min(1, $distance))) <= self::LOCATION_RADIUS_KM;
    }
}
