<?php

namespace App\Models\Banking;

use Illuminate\Database\Eloquent\Model;

class PlaidResponse extends Model
{
    protected $fillable = ['endpoint', 'fingerprint', 'payload'];

    protected $hidden = ['payload', 'fingerprint'];

    protected function casts(): array
    {
        return ['payload' => 'encrypted:object'];
    }
}
