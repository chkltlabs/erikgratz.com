<?php

namespace App\Models\Banking;

use App\Models\Activity;
use Carbon\CarbonInterface;
use ChkltLabs\LaravelPlaid\Models\Transaction as PlaidTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class BankTransaction extends Model
{
    use HasFactory, SoftDeletes;

    public const DELETED_AT = 'removed_at';

    protected static function booted(): void
    {
        static::addGlobalScope('feedOwner', function (Builder $query): void {
            if (auth()->check()) {
                $query->whereHas('account');
            }
        });
        static::updating(function (self $transaction): void {
            if ($transaction->isDirty(['amount', 'is_pending', 'posted'])) {
                $transaction->clearTransferPairs();
            }
        });
        static::deleting(function (self $transaction): void {
            $transaction->clearTransferPairs();
        });
    }

    private function clearTransferPairs(): void
    {
        $columns = ['transfer_pair', 'household_transfer_pair'];
        $current = static::withoutGlobalScope('feedOwner')->whereKey($this->getKey())->lockForUpdate()->first($columns);
        foreach ($columns as $column) {
            if ($pair = $current?->getAttribute($column)) {
                static::withoutGlobalScope('feedOwner')->where($column, $pair)->update([$column => null]);
                $this->setAttribute($column, null);
            }
        }
    }

    public function scopePostedActivity(Builder $query): Builder
    {
        return $query->where('is_pending', false)->whereNull('transfer_pair');
    }

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'bank_feed_account_id',
        'plaid_transaction_id',
        'posted',
        'amount',
        'description',
        'payee',
        'memo',
        'transacted_at',
        'is_pending',
        'is_confirmed',
        'spend_type',
        'spend_id',
    ];

    protected $casts = [
        'posted' => 'datetime',
        'amount' => 'decimal:2',
        'transacted_at' => 'datetime',
        'is_pending' => 'boolean',
        'is_confirmed' => 'boolean',
        'household_auto_match_excluded' => 'boolean',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(BankFeedAccount::class, 'bank_feed_account_id');
    }

    public function plaidTransaction(): BelongsTo
    {
        return $this->belongsTo(PlaidTransaction::class);
    }

    public function activities(): BelongsToMany
    {
        return $this->belongsToMany(Activity::class)->withPivot('approved');
    }

    public function purchaseDate(): CarbonInterface
    {
        return $this->plaidTransaction?->authorized_date ?? $this->transacted_at ?? $this->posted;
    }

    public function spend(): MorphTo
    {
        return $this->morphTo(__FUNCTION__);
    }
}
