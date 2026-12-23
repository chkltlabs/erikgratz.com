<?php

namespace App\Models;

use App\Enums\CurrencyCode;
use App\Enums\Period;
use App\Models\Traits\GetsDumped;
use App\Services\Currency\ExchangeRateService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

class Payment extends Model
{
    use GetsDumped, HasFactory;

    public const RECENTLY_PAID_WITHIN_DAYS = 90;

    protected $fillable = ['spend_id', 'spend_type', 'amount', 'currency', 'is_paid', 'paid_on', 'card_id'];

    protected function casts(): array
    {
        return [
            'paid_on' => 'date',
            'is_paid' => 'boolean',
            'confirmed_cycle' => 'date',
            'currency' => CurrencyCode::class,
        ];
    }

    protected static function booted(): void
    {
        static::saved(function (Payment $payment): void {
            if ($payment->shouldSettleToUsd()) {
                $payment->settleToUsd();
            }
        });
    }

    public function spend(): MorphTo
    {
        return $this->morphTo();
    }

    public function card(): BelongsTo
    {
        return $this->belongsTo(Card::class);
    }

    /**
     * USD amount for dashboards and aggregates. Paid foreign payments are stored in USD after settlement.
     * Unpaid foreign payments use the latest available rate.
     */
    public function amountInUsd(): float
    {
        $amount = (float) $this->amount;

        if ($this->currency->isUsd()) {
            return round($amount, 2);
        }

        if ($this->is_paid) {
            return round($amount, 2);
        }

        return app(ExchangeRateService::class)->convertToUsd($amount, $this->currency);
    }

    /**
     * Calendar date when this unpaid spend becomes CC cash-flow due.
     * Uses the card statement close → due cycle; null card floats +1 month from paid_on.
     * Returns null when paid_on is missing — those payments are excluded from unspent.
     */
    public function cashflowDueDate(): ?Carbon
    {
        if ($this->paid_on === null) {
            return null;
        }

        $paidOn = Carbon::parse($this->paid_on)->startOfDay();

        $card = $this->relationLoaded('card') ? $this->card : $this->card()->first();

        if ($card === null) {
            return $paidOn->copy()->addMonthNoOverflow();
        }

        return $card->cashflowDueDateForSpendDate($paidOn);
    }

    public function cashflowDueFallsInMonth(Carbon $month): bool
    {
        $due = $this->cashflowDueDate();

        if ($due === null) {
            return false;
        }

        return $due->month === $month->month && $due->year === $month->year;
    }

    public function shouldSettleToUsd(): bool
    {
        if ($this->currency->isUsd() || ! $this->is_paid) {
            return false;
        }

        return $this->wasRecentlyCreated
            || $this->wasChanged('is_paid')
            || ($this->wasChanged('paid_on') && $this->is_paid);
    }

    public function settleToUsd(): void
    {
        if ($this->currency->isUsd()) {
            return;
        }

        $settlementDate = $this->paid_on ?? now();
        $usdAmount = app(ExchangeRateService::class)->convertToUsd(
            (float) $this->amount,
            $this->currency,
            Carbon::parse($settlementDate),
        );

        $this->updateQuietly([
            'amount' => $usdAmount,
            'currency' => CurrencyCode::USD,
        ]);
    }

    public static function markScheduledPaymentsPaid(string $from, string $through): void
    {
        static::query()
            ->whereBetween('paid_on', [$from, $through])
            ->where('is_paid', false)
            ->eachById(fn (Payment $payment): bool => $payment->updateOrFail(['is_paid' => true]));
    }

    public function scopeForPaymentCheck(Builder $query): void
    {
        $query->whereNotNull('paid_on')->where(function ($due): void {
            $due->where(fn ($once) => $once->oneTimeDueThisMonth())
                ->orWhere(fn ($late) => $late->oneTimeUnpaid()->whereDate('paid_on', '<', today()))
                ->orWhere(function ($repeat): void {
                    $repeat->where(fn ($cycle) => $cycle->where(fn ($monthly) => $monthly->monthly())
                        ->orWhere(fn ($yearly) => $yearly->yearlyDueThisMonth()))
                        ->whereDate('paid_on', '<=', today()->endOfMonth())
                        ->whereHasMorph('spend', PeriodicSpend::class, fn ($spend) => $spend
                            ->where(fn ($q) => $q->whereNull('start_date')->orWhereDate('start_date', '<=', today()->endOfMonth()))
                            ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', today()->startOfMonth())));
                });
        });
    }

    public function scheduledDate(): Carbon
    {
        if ($this->spend_type === (new PeriodicSpend)->getMorphClass()) {
            return today()->day(min($this->paid_on->day, today()->daysInMonth));
        }

        return $this->paid_on;
    }

    public function isConfirmed(): bool
    {
        return $this->is_paid || $this->confirmed_cycle?->isSameMonth($this->scheduledDate());
    }

    public function paymentStatus(): string
    {
        return match (true) {
            $this->isConfirmed() => 'Confirmed',
            $this->scheduledDate()->isBefore(today()) => 'Past due · Unconfirmed',
            $this->scheduledDate()->isToday() => 'Due today',
            default => 'Upcoming',
        };
    }

    public function confirmPayment(): void
    {
        if ($this->spend_type === (new PeriodicSpend)->getMorphClass()) {
            // A recurring amount is a template. Confirm just this occurrence.
            $this->confirmed_cycle = $this->scheduledDate();
        } else {
            $this->is_paid = true;
        }

        $this->save();
    }

    public function scopeOneTimeDueThisMonth($query)
    {
        return $query
            ->whereMorphedTo('spend', Spend::class)
            ->whereMonth('paid_on', now()->month)
            ->whereYear('paid_on', now()->year);
    }

    public function scopeOneTimeDueNextMonth($query)
    {
        return $query
            ->whereMorphedTo('spend', Spend::class)
            ->whereMonth('paid_on', now()->addMonthNoOverflow()->month)
            ->whereYear('paid_on', now()->addMonthNoOverflow()->year);
    }

    public function scopeOneTimeUnpaidDueThisMonth($query)
    {
        return $query
            ->whereMorphedTo('spend', Spend::class)
            ->whereMonth('paid_on', now()->month)
            ->whereYear('paid_on', now()->year)
            ->where('is_paid', false);
    }

    public function scopeOneTimeUnpaidDueNextMonth($query)
    {
        return $query
            ->whereMorphedTo('spend', Spend::class)
            ->whereMonth('paid_on', now()->addMonthNoOverflow()->month)
            ->whereYear('paid_on', now()->addMonthNoOverflow()->year)
            ->where('is_paid', false);
    }

    public function scopeMonthly($query)
    {
        return $query
            ->whereMorphRelation('spend', PeriodicSpend::class, 'period', '=', Period::Monthly);
    }

    public function scopeMonthlyUnpaid($query)
    {
        return $query
            ->where(fn ($cycle) => $cycle->whereNull('confirmed_cycle')->orWhereDate('confirmed_cycle', '<', today()->startOfMonth()))
            ->whereMorphRelation('spend', PeriodicSpend::class, 'period', '=', Period::Monthly)
            ->where('is_paid', false)
            ->whereNotNull('paid_on')
            ->whereDay('paid_on', '>=', now()->day);
    }

    public function scopeMonthlyAllUnpaid($query)
    {
        return $query
            ->whereMorphRelation('spend', PeriodicSpend::class, 'period', '=', Period::Monthly)
            ->where('is_paid', false)
            ->whereNotNull('paid_on');
    }

    public function scopeYearlyUnpaid($query)
    {
        return $query
            ->whereMorphRelation('spend', PeriodicSpend::class, 'period', '=', Period::Yearly)
            ->where('is_paid', false)
            ->whereNotNull('paid_on')
            ->whereDay('paid_on', '>=', now()->day)
            ->whereMonth('paid_on', '>=', now()->month);
    }

    public function scopeYearlyUnpaidDueThisMonth($query)
    {
        return $query
            ->whereMorphRelation('spend', PeriodicSpend::class, 'period', '=', Period::Yearly)
            ->where('is_paid', false)
            ->whereNotNull('paid_on')
            ->whereDay('paid_on', '>=', now()->day)
            ->whereMonth('paid_on', '=', now()->month);
    }

    public function scopeYearlyDueNextMonth($query)
    {
        return $query
            ->whereMorphRelation('spend', PeriodicSpend::class, 'period', '=', Period::Yearly)
            ->whereNotNull('paid_on')
            ->whereMonth('paid_on', '=', now()->addMonthNoOverflow()->month);
    }

    public function scopeYearlyUnpaidAll($query)
    {
        return $query
            ->whereMorphRelation('spend', PeriodicSpend::class, 'period', '=', Period::Yearly)
            ->where('is_paid', false)
            ->whereNotNull('paid_on');
    }

    public function scopeOneTimeUnpaid($query)
    {
        return $query
            ->whereMorphedTo('spend', Spend::class)
            ->where('is_paid', false)
            ->whereNotNull('paid_on');
    }

    public function scopeYearlyDueThisMonth($query)
    {
        return $query
            ->whereMorphRelation('spend', PeriodicSpend::class, 'period', '=', Period::Yearly)
            ->whereNotNull('paid_on')
            ->whereMonth('paid_on', '=', now()->month);
    }

    public function scopeUpcoming($query)
    {
        return $query->where('is_paid', false);
    }

    public function scopeRecentlyPaid($query, ?int $days = null)
    {
        $days ??= self::RECENTLY_PAID_WITHIN_DAYS;

        return $query
            ->where('is_paid', true)
            ->whereNotNull('paid_on')
            ->whereDate('paid_on', '>=', now()->subDays($days)->toDateString());
    }

    public function scopeUpcomingOrRecentlyPaid($query, ?int $days = null)
    {
        return $query->where(function ($visible) use ($days) {
            $visible->upcoming()
                ->orWhere(fn ($paid) => $paid->recentlyPaid($days));
        });
    }
}
