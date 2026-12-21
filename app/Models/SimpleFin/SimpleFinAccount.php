<?php

namespace App\Models\SimpleFin;

use App\Models\BankConnection;
use App\Models\Traits\GetsDumped;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class SimpleFinAccount extends Model
{
    use GetsDumped, HasFactory;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $hidden = ['statement_account'];

    protected $fillable = [
        'id',
        'user_id',
        'simple_fin_organization_id',
        'name',
        'currency',
        'balance',
        'available_balance',
        'balance_date',
        'associated_id',
        'associated_type',
        'bank_connection_id',
        'source',
        'kind',
        'use_balance',
        'available_for_sync',
    ];

    protected $casts = [
        'use_balance' => 'boolean',
        'available_for_sync' => 'boolean',
        'balance' => 'decimal:2',
        'available_balance' => 'decimal:2',
        'balance_date' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('feedOwner', function (Builder $query): void {
            if (auth()->check()) {
                $query->where(fn (Builder $accounts) => $accounts->whereNull('source')->orWhere('user_id', auth()->id()));
            }
        });
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(BankConnection::class, 'bank_connection_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(SimpleFinOrganization::class, 'simple_fin_organization_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(SimpleFinTransaction::class);
    }

    public function associated(): MorphTo
    {
        return $this->morphTo();
    }
}
