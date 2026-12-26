<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Exceptions\Ai\UserSafeAiException;
use Chkltlabs\Decoy\Decoy;
use Chkltlabs\Decoy\Signal;
use Illuminate\Support\Facades\Cache;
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
            $cache = Cache::store(config('decoy.store'));
            $global = (int) config('security.daily_limit');
            $total = $cache->lock('decoy:budget', 5)->block(2, function () use ($client, $cache, $unavailable, $global): int {
                $day = now()->format('Ymd');
                $session = request()->hasSession() ? session()->getId() : $client;
                $counts = [];
                $limits = [
                    'day:'.$day => $global,
                    'client:'.$day.':'.Decoy::subject($client) => config('security.client_limit'),
                    'session:'.now()->format('YmdH').':'.Decoy::subject($session) => config('security.session_limit'),
                ];
                foreach ($limits as $name => $limit) {
                    $key = 'decoy:budget:'.$name;
                    $counts[$key] = (int) $cache->get($key, 0);
                    if ($counts[$key] >= $limit) {
                        throw new UserSafeAiException($unavailable);
                    }
                }
                foreach ($counts as $key => $count) {
                    if (! $cache->put($key, $count + 1, now()->endOfDay()->addHour())) {
                        throw new UserSafeAiException($unavailable);
                    }
                }

                return $counts['decoy:budget:day:'.$day] + 1;
            });
            $this->monitor->metric('fit', 'reserved');
            if ($total === $global || $total === (int) ceil($global * 0.8)) {
                $this->monitor->report(new Signal($total === $global ? 'budget-exhausted' : 'budget-warning', 'budget', 'fit', true));
            }
        } catch (Throwable) {
            throw new UserSafeAiException($unavailable);
        }
    }
}
