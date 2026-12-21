<?php

namespace App\Models;

use App\Models\Banking\BankFeedAccount;
use ChkltLabs\LaravelPlaid\Models\Connection;
use Database\Factories\BankConnectionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BankConnection extends Connection
{
    protected static function newFactory(): BankConnectionFactory
    {
        return BankConnectionFactory::new();
    }

    public function scopeForUser(Builder $query, User $user): Builder
    {
        return $this->scopeOwnedBy($query, $user);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function ledgerFeeds(): HasMany
    {
        return $this->hasMany(BankFeedAccount::class, 'bank_connection_id');
    }
}
