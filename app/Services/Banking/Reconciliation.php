<?php

namespace App\Services\Banking;

use App\Models\SimpleFin\SimpleFinTransaction as Transaction;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Reconciliation
{
    private function activity(User $user): Builder
    {
        return Transaction::whereHas('account', fn (Builder $feeds) => $feeds
            ->where('user_id', $user->id)->whereNotNull('source')->where('currency', 'USD'))
            ->with('account')->where('is_pending', false);
    }

    /** @return array{pairs:Collection, matched:Collection, recurring:Collection, spending:float, previous:float} */
    public function summary(User $user): array
    {
        $rows = $this->activity($user)->where('posted', '>=', today()->subDays(119))
            ->latest('posted')->get();
        $activity = $rows->whereNull('transfer_pair');
        $unconfirmed = $activity->where('is_confirmed', false);
        $credits = $unconfirmed->filter(fn (Transaction $row): bool => $row->account->kind === 'card' && $row->amount > 0)
            ->groupBy('amount');
        $pairs = [];
        foreach ($unconfirmed as $out) {
            if ($out->account->kind !== 'account' || $out->amount >= 0) {
                continue;
            }
            foreach ($credits->get(substr($out->amount, 1), []) as $in) {
                if ($this->matches($out, $in)) {
                    $pairs[] = [$out, $in];
                    if (count($pairs) >= 8) {
                        break 2;
                    }
                }
            }
        }

        $expenses = $activity->where('amount', '<', 0);
        $recurring = $expenses->groupBy(fn (Transaction $row): string => $row->simple_fin_account_id.'|'
            .Str::lower($row->payee ?: $row->description).'|'.$row->amount)
            ->filter(fn (Collection $group): bool => $group->map(fn (Transaction $row): string => $row->posted->format('Y-m'))->unique()->count() >= 3)
            ->map->first()->take(5);

        return [
            'pairs' => collect($pairs),
            'matched' => $rows->whereNotNull('transfer_pair')->where('amount', '<', 0)->take(5),
            'recurring' => $recurring,
            'spending' => -$expenses->where('posted', '>=', today()->subDays(29))->sum('amount'),
            'previous' => -$expenses->where('posted', '>=', today()->subDays(59))->where('posted', '<', today()->subDays(29))->sum('amount'),
        ];
    }

    public function pair(User $user, string $debit, string $credit): void
    {
        DB::transaction(function () use ($user, $debit, $credit): void {
            $rows = $this->activity($user)->postedActivity()->where('is_confirmed', false)
                ->whereKey([$debit, $credit])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if (! isset($rows[$debit], $rows[$credit]) || ! $this->matches($rows[$debit], $rows[$credit])) {
                throw new DomainException('These transactions no longer match. Review the latest suggestions.');
            }
            Transaction::whereKey([$debit, $credit])->update(['transfer_pair' => (string) Str::uuid()]);
        });
    }

    public function undo(User $user, string $pair): void
    {
        $this->activity($user)->where('transfer_pair', $pair)->update(['transfer_pair' => null]);
    }

    private function matches(Transaction $out, Transaction $in): bool
    {
        return $out->account->kind === 'account' && $in->account->kind === 'card'
            && $out->amount < 0 && $out->amount === '-'.$in->amount
            && abs($out->posted->diffInDays($in->posted)) <= 5;
    }
}
