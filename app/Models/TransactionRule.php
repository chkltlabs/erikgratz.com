<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class TransactionRule extends Model
{
    use HasFactory;

    protected $fillable = [
        'pattern',
        'spend_type',
        'spend_id',
    ];

    public function spend(): MorphTo
    {
        return $this->morphTo();
    }
}
