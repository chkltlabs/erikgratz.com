<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Exceptions\Ai\UserSafeAiException;
use Chkltlabs\Decoy\Decoy;
use Chkltlabs\Decoy\Signal;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

final class FitBudget
{
    public function __construct(private SecurityMonitor $monitor) {}

    public function reserve(string $client): void
    {
        if (! SecurityMonitor::enabled('budget')) {
            return;
        }
        $unavailable = 'Role Fit is temporarily unavailable. Please try again later.';
        try {
            $global = (int) config('security.daily_limit');
            $total = Cache::store(config('decoy.store'))->lock('decoy:budget', 5)->block(2, function () use ($client, $global, $unavailable): int {
                $now = now();
                $day = $now->format('Ymd');
                $session = request()->hasSession() ? session()->getId() : $client;
                $limits = [
                    'day:'.$day => [$global, $now->copy()->endOfDay()],
                    'client:'.$day.':'.Decoy::subject($client) => [config('security.client_limit'), $now->copy()->endOfDay()],
                    'session:'.$now->format('YmdH').':'.Decoy::subject($session) => [config('security.session_limit'), $now->copy()->endOfHour()],
                ];

                return DB::transaction(function () use ($limits, $day, $unavailable): int {
                    foreach ($limits as $bucket => [$limit, $expiry]) {
                        DB::table('security_budget_counters')->insertOrIgnore(['bucket' => $bucket, 'expires_at' => $expiry]);
                        $reserved = DB::table('security_budget_counters')->where('bucket', $bucket)->where('used', '<', $limit)->increment('used');
                        if ($reserved !== 1) {
                            throw new UserSafeAiException($unavailable);
                        }
                    }

                    return (int) DB::table('security_budget_counters')->where('bucket', 'day:'.$day)->value('used');
                }, 3);
            });
        } catch (Throwable) {
            throw new UserSafeAiException($unavailable);
        }
        $this->monitor->metric('fit', 'reserved');
        if ($total === $global || $total === (int) ceil($global * 0.8)) {
            $this->monitor->report(new Signal($total === $global ? 'budget-exhausted' : 'budget-warning', 'budget', 'fit', true));
        }
    }
}
