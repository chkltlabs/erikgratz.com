<?php

namespace App\Services\Banking;

use App\Models\Banking\BankTransaction as Transaction;
use App\Models\User;
use DomainException;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;

final class Reconciliation
{
    public function __construct(private HouseholdBanking $householdBanking) {}

    private function activity(User $user, bool $household): Builder
    {
        if ($household) {
            return $this->householdBanking->transactions($user)->where('is_pending', false);
        }

        return Transaction::whereHas('account', fn (Builder $feeds) => $feeds
            ->where('user_id', $user->id)->whereNotNull('source')->where('currency', 'USD'))
            ->with('account')->where('is_pending', false);
    }

    /** @return array{pairs:Collection|Paginator, matched:Collection, recurring:Collection, spending:float, previous:float} */
    public function summary(User $user, bool $household = false): array
    {
        $rows = $this->activity($user, $household)->where('posted', '>=', today()->subDays(119))
            ->latest('posted')->get();
        $activity = $rows->whereNull('transfer_pair');
        if ($household) {
            $activity = $activity->whereNull('household_transfer_pair');
        }
        $candidates = $household ? $this->householdCandidates($user) : $activity->where('is_confirmed', false);
        $pairs = LazyCollection::make(fn (): Generator => $this->candidatePairs($candidates));

        $expenses = $activity->where('amount', '<', 0);
        $recurring = $expenses->groupBy(fn (Transaction $row): string => $row->bank_feed_account_id.'|'
            .Str::lower($row->payee ?: $row->description).'|'.$row->amount)
            ->filter(fn (Collection $group): bool => $group->map(fn (Transaction $row): string => $row->posted->format('Y-m'))->unique()->count() >= 3)
            ->map->first()->take(5);

        return [
            'pairs' => $household ? $this->paginateHouseholdPairs($pairs) : $pairs->take(8)->collect(),
            'matched' => $household
                ? $this->activity($user, true)->whereNotNull('household_transfer_pair')->where('amount', '<', 0)->latest('posted')->limit(5)->get()
                : $rows->whereNotNull('transfer_pair')->where('amount', '<', 0)->take(5),
            'recurring' => $recurring,
            'spending' => -$expenses->where('posted', '>=', today()->subDays(29))->sum('amount'),
            'previous' => -$expenses->where('posted', '>=', today()->subDays(59))->where('posted', '<', today()->subDays(29))->sum('amount'),
        ];
    }

    public function pair(User $user, string $debit, string $credit, bool $household = false): void
    {
        if (! $this->savePair($user, $debit, $credit, $household)) {
            throw new DomainException('These transactions no longer match. Review the latest suggestions.');
        }
    }

    public function acceptHouseholdMatches(User $manager): void
    {
        $byDebit = [];
        $creditCounts = [];
        $rows = $this->householdCandidates($manager)->where('household_auto_match_excluded', false);
        foreach ($this->candidatePairs($rows) as [$debit, $credit]) {
            if ($this->hasPaymentReference($debit, $credit) || $this->hasPaymentReference($credit, $debit)) {
                $byDebit[$debit->id][] = $credit->id;
                $creditCounts[$credit->id] = ($creditCounts[$credit->id] ?? 0) + 1;
            }
        }

        foreach ($byDebit as $debit => $credits) {
            if (count($credits) === 1 && $creditCounts[$credits[0]] === 1) {
                $this->savePair($manager, $debit, $credits[0], household: true, automatic: true);
            }
        }
    }

    private function savePair(User $user, string $debit, string $credit, bool $household, bool $automatic = false): bool
    {
        return DB::transaction(function () use ($user, $debit, $credit, $household, $automatic): bool {
            $activity = $this->activity($user, $household)->postedActivity()->where('is_confirmed', false)
                ->whereKey([$debit, $credit]);
            if ($household) {
                $activity->whereNull('household_transfer_pair');
            }
            if ($automatic) {
                $activity->where('household_auto_match_excluded', false);
            }
            $rows = (clone $activity)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if (! isset($rows[$debit], $rows[$credit]) || ! $this->matches($rows[$debit], $rows[$credit])) {
                return false;
            }
            if ($automatic && ! $this->hasPaymentReference($rows[$debit], $rows[$credit]) && ! $this->hasPaymentReference($rows[$credit], $rows[$debit])) {
                return false;
            }
            $activity->update([$this->pairColumn($household) => (string) Str::uuid()]);

            return true;
        });
    }

    public function undo(User $user, string $pair, bool $household = false): void
    {
        $column = $this->pairColumn($household);
        $values = [$column => null];
        if ($household) {
            $values['household_auto_match_excluded'] = true;
        }
        $this->activity($user, $household)->where($column, $pair)->update($values);
    }

    private function pairColumn(bool $household): string
    {
        return $household ? 'household_transfer_pair' : 'transfer_pair';
    }

    /** @return Collection<int, Transaction> */
    private function householdCandidates(User $manager): Collection
    {
        return $this->activity($manager, true)->postedActivity()->whereNull('household_transfer_pair')
            ->where('is_confirmed', false)->latest('posted')->orderBy('id')->get();
    }

    private function paginateHouseholdPairs(LazyCollection $pairs): Paginator
    {
        $perPage = 8;
        $page = Paginator::resolveCurrentPage('paymentsPage');

        return new Paginator($pairs->skip(($page - 1) * $perPage)->take($perPage + 1), $perPage, $page, [
            'pageName' => 'paymentsPage',
            'path' => Paginator::resolveCurrentPath(),
        ]);
    }

    /** @return Generator<int, array{Transaction, Transaction}> */
    private function candidatePairs(Collection $rows): Generator
    {
        $credits = $rows->filter(fn (Transaction $row): bool => $row->account->kind === 'card' && $row->amount > 0)
            ->groupBy('amount');
        foreach ($rows as $out) {
            if ($out->account->kind !== 'account' || $out->amount >= 0) {
                continue;
            }
            foreach ($credits->get(substr($out->amount, 1), []) as $in) {
                if ($this->matches($out, $in)) {
                    yield [$out, $in];
                }
            }
        }
    }

    private function hasPaymentReference(Transaction $source, Transaction $opposing): bool
    {
        $details = implode(' ', [$source->description, $source->payee, $source->memo]);
        $description = ' '.$this->normalizeReference($details).' ';
        $institution = $this->normalizeReference($opposing->account->organization?->name);
        if (strlen($institution) >= 3 && $institution !== 'statement imports'
            && $institution !== $this->normalizeReference($source->account->organization?->name)
            && str_contains($description, ' '.$institution.' ')) {
            return true;
        }

        $name = $this->normalizeReference($opposing->account->name);
        if (str_contains($name, ' ') && ! in_array($name, ['credit card', 'checking account', 'savings account'], true)
            && $name !== $this->normalizeReference($source->account->name) && str_contains($description, ' '.$name.' ')) {
            return true;
        }

        $lastFour = Str::afterLast($opposing->account->name, '••');

        return preg_match('/^\d{4}$/D', $lastFour) === 1
            && $lastFour !== Str::afterLast($source->account->name, '••')
            && preg_match('/(?:ending\s+in|(?:acct|account|card)\s*#?|[•*x]{2,})\s*'.$lastFour.'\b/iu', $details) === 1;
    }

    private function normalizeReference(?string $value): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii($value ?? ''))));
    }

    private function matches(Transaction $out, Transaction $in): bool
    {
        return $out->account->kind === 'account' && $in->account->kind === 'card'
            && $out->amount < 0 && $out->amount === '-'.$in->amount
            && abs($out->posted->diffInDays($in->posted)) <= 5;
    }
}
