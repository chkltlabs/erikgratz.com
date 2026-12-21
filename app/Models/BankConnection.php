<?php

namespace App\Models;

use App\Models\Banking\BankFeedAccount;
use App\Models\Banking\PlaidResponse;
use App\Models\Traits\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BankConnection extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = ['user_id', 'institution', 'institution_id', 'environment', 'plaid_item_key', 'access_token', 'status', 'last_synced_at', 'cursor'];

    protected $hidden = ['plaid_item_key', 'access_token', 'cursor'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'cursor' => 'encrypted',
            'last_synced_at' => 'datetime',
        ];
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(BankFeedAccount::class);
    }

    public function plaidResponses(): HasMany
    {
        return $this->hasMany(PlaidResponse::class);
    }
}
