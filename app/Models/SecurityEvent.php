<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

final class SecurityEvent extends Model
{
    use HasFactory, HasUlids;

    protected $guarded = ['id'];

    public function alertKey(): string
    {
        return 'decoy:alerts:'.$this->detector.':'.$this->subject;
    }

    public function elapsedMilliseconds(): int
    {
        return max(0, now()->getTimestampMs() - ($this->detected_ms ?? $this->created_at->getTimestampMs()));
    }

    protected function casts(): array
    {
        return ['synthetic' => 'boolean', 'reviewed_at' => 'datetime', 'restricted_until' => 'datetime'];
    }
}
