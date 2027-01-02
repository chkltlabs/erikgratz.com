<?php

namespace App\Models;

use App\Enums\PointsProgram;
use App\Models\Banking\BankFeedAccount;
use App\Models\Traits\BelongsToUser;
use App\Models\Traits\GetsDumped;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Facades\Cache;

class Card extends Model
{
    use BelongsToUser, GetsDumped, HasFactory;

    public const SUB_DUMP_SPEND_CACHE_PREFIX = 'card-sub-dump-isb-spend:';

    protected $hidden = ['estimated_isb', 'plaid_statement_date', 'interest_free_balance_debited_on'];

    protected $fillable = [
        'name', 'user_id', 'limit',
        'due_date', 'statement_date',
        'annual_fee', 'balance', 'pending',
        'interest_saving_balance',
        'interest_free_balance',
        'interest_free_balance_payment',
        'points_balance', 'points_bonus',
        'points_bonus_spend', 'date_opened',
        'points_bonus_period', 'color',
        'points_program',
    ];

    protected $casts = [
        'date_opened' => 'date:Y-m-d',
        'plaid_statement_date' => 'date:Y-m-d',
        'interest_free_balance_debited_on' => 'date:Y-m-d',
        'points_program' => PointsProgram::class,
    ];

    public function benefits(): HasMany
    {
        return $this->hasMany(CardBenefit::class);
    }

    public function loyaltyMemberships(): HasMany
    {
        return $this->hasMany(LoyaltyMembership::class, 'conferred_by_card_id');
    }

    public function earningPromotions(): HasMany
    {
        return $this->hasMany(EarningPromotion::class);
    }

    public function earningRates(): HasMany
    {
        return $this->hasMany(CardEarningRate::class);
    }

    public function bookingPerks(): HasMany
    {
        return $this->hasMany(BookingPerk::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function paid_payments()
    {
        return $this->payments()
            ->where('is_paid', true);
    }

    public function planned_payments()
    {
        return $this->payments()
            ->where('is_paid', false);
    }

    public function interestFreeBalanceAfterPayment(): float
    {
        return max(0.0, round($this->interest_free_balance - $this->interest_free_balance_payment, 2));
    }

    public function hasInterestSavingBalance(): bool
    {
        return $this->interest_saving_balance != 0 || $this->plaid_statement_date !== null;
    }

    public function amountDue(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->hasInterestSavingBalance()
                ? $this->interest_saving_balance
                : ($this->balance
                    + $this->pending
                    + $this->interest_free_balance_payment
                    - $this->interest_free_balance)
        );
    }

    public function hasSatisfiedSub(): Attribute
    {
        return Attribute::make(
            get: function (): bool {
                if ($this->subBonusPeriodHasEnded()) {
                    return true;
                }

                $requirement = (float) $this->points_bonus_spend;

                return $requirement > 0 && $this->subSpendProgress() >= $requirement;
            },
        );
    }

    /**
     * True once the bonus window is over. Callers must use this (or has_satisfied_sub)
     * before subSpendProgress() so expired cards never load dumps or planned payments.
     */
    public function subBonusPeriodHasEnded(): bool
    {
        return now()->gt($this->points_bonus_deadline);
    }

    /**
     * SUB spend during an open window: ISB payment events from StateDumps, current
     * outstanding since the last payoff, and planned charges still due inside the
     * bonus window, minus the annual fee (it posts in balance / dump payoffs).
     * Expired windows skip this work; satisfaction is already true.
     */
    public function subSpendProgress(): float
    {
        if ($this->subBonusPeriodHasEnded()) {
            return 0.0;
        }

        return max(
            0.0,
            $this->postedSubSpendFromDumpsAndCurrent()
                + $this->plannedSubSpend()
                - (float) $this->annual_fee,
        );
    }

    /**
     * Cached dump spend is completed ISB payoffs only. Live balance+pending is spend
     * since the last payoff and is not read from dumps.
     */
    private function postedSubSpendFromDumpsAndCurrent(): float
    {
        return $this->cachedDumpSubSpend()
            + (float) $this->balance
            + (float) $this->pending;
    }

    private function cachedDumpSubSpend(): float
    {
        return (float) Cache::remember(
            $this->subDumpSpendCacheKey(),
            $this->subDumpCacheExpiresAt(),
            fn (): float => $this->computeDumpSubSpend(),
        );
    }

    public function subDumpSpendCacheKey(): string
    {
        return self::SUB_DUMP_SPEND_CACHE_PREFIX.$this->getKey();
    }

    public function refreshDumpSubSpendCache(): void
    {
        Cache::forget($this->subDumpSpendCacheKey());
        $this->cachedDumpSubSpend();
    }

    public function subDumpCacheExpiresAt(): Carbon
    {
        $dueDay = max(1, (int) $this->due_date);
        $thisMonthDue = self::dateOnDay(now(), $dueDay)->endOfDay();

        if ($thisMonthDue->gt(now())) {
            return $thisMonthDue;
        }

        return self::dateOnDay(now()->copy()->addMonthNoOverflow(), $dueDay)->endOfDay();
    }

    /**
     * A dump where ISB drops to 0 is a payment event; count the preceding dump's ISB.
     * Ignore dump balance and Payment rows — those move with spend and credits.
     */
    private function computeDumpSubSpend(): float
    {
        $opened = Carbon::parse($this->date_opened)->startOfDay();
        $deadline = $this->points_bonus_deadline;

        $dumps = StateDump::query()
            ->where('created_at', '>=', $opened)
            ->where('created_at', '<=', $deadline->copy()->endOfDay())
            ->orderBy('created_at')
            ->get();

        $spend = 0.0;
        $previousIsb = null;

        foreach ($dumps as $dump) {
            $isb = (float) $dump->getStatForModel($this, 'interest_saving_balance');

            if ($previousIsb !== null && $isb <= 0.0 && $previousIsb > 0) {
                $spend += $previousIsb;
            }

            $previousIsb = $isb;
        }

        return $spend;
    }

    private function plannedSubSpend(): float
    {
        return (float) $this->planned_payments
            ->where('paid_on', '<=', $this->points_bonus_deadline)
            ->sum('amount');
    }

    public function pointsBonusDeadline(): Attribute
    {
        return Attribute::make(
            get: fn () => Carbon::parse($this->date_opened)->add($this->points_bonus_period ?? '3 months')
        );
    }

    public function plannedPaymentTotal(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->planned_payments()->sum('amount')
        );
    }

    public function paidPaymentTotal(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->paid_payments()->sum('amount')
        );
    }

    public function scopeFutureDue($query)
    {
        return $query->where('due_date', '>=', now()->day);
    }

    public function scopePastDue($query)
    {
        return $query->where('due_date', '<', now()->day);
    }

    public function scopeStatementClosesToday(Builder $query): Builder
    {
        $today = today();

        return $query->where('statement_date', $today->isLastOfMonth() ? '>=' : '=', $today->day);
    }

    public function scopeNoISBYet(Builder $query): Builder
    {
        return $query->where('balance', '>', 0)
            ->whereNull('plaid_statement_date')
            ->where('interest_saving_balance', 0);
    }

    public function scopeHasIsb(Builder $query): Builder
    {
        return $query->where(fn (Builder $cards): Builder => $cards
            ->where('interest_saving_balance', '!=', 0)->orWhereNotNull('plaid_statement_date'));
    }

    /**
     * SumCard-style stock: balance + pending - IFB + IFBP.
     */
    public function stockBalance(): float
    {
        return (float) $this->balance
            + (float) $this->pending
            - (float) $this->interest_free_balance
            + (float) $this->interest_free_balance_payment;
    }

    /**
     * When a spend on this card becomes cash-flow due, from statement close → due date.
     */
    public function cashflowDueDateForSpendDate(Carbon $spendDate): Carbon
    {
        $statementDay = max(1, (int) $this->statement_date);
        $dueDay = max(1, (int) $this->due_date);

        if ($spendDate->day <= $statementDay) {
            $statementClose = self::dateOnDay($spendDate, $statementDay);
        } else {
            $statementClose = self::dateOnDay($spendDate->copy()->addMonthNoOverflow(), $statementDay);
        }

        if ($dueDay > $statementDay) {
            return self::dateOnDay($statementClose, $dueDay);
        }

        return self::dateOnDay($statementClose->copy()->addMonthNoOverflow(), $dueDay);
    }

    public static function dateOnDay(Carbon $base, int $day): Carbon
    {
        $date = $base->copy()->startOfMonth()->startOfDay();

        return $date->day(min($day, $date->daysInMonth));
    }

    public function bankFeedAccount(): MorphOne
    {
        return $this->morphOne(BankFeedAccount::class, 'associated');
    }
}
