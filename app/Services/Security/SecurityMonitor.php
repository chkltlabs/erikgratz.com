<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Jobs\SendDecoyAlert;
use App\Models\SecurityDailyMetric;
use App\Models\SecurityEvent;
use Chkltlabs\Decoy\Decision;
use Chkltlabs\Decoy\Decoy;
use Chkltlabs\Decoy\Events\ResponseExecuted;
use Chkltlabs\Decoy\Signal;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Nightwatch\Facades\Nightwatch;
use Laravel\Telescope\Telescope;
use Throwable;
use WeakMap;

final class SecurityMonitor
{
    /** @var WeakMap<Decision, SecurityEvent> */
    private WeakMap $events;

    public function __construct()
    {
        $this->events = new WeakMap;
    }

    public static function privateCall(#[\SensitiveParameter] callable $callback): mixed
    {
        $paused = Nightwatch::paused();
        Nightwatch::pause();
        try {
            return Telescope::withoutRecording($callback);
        } finally {
            if (! $paused) {
                Nightwatch::resume();
            }
        }
    }

    public static function enabled(?string $feature = null): bool
    {
        return config('security.enabled') && config('decoy.mode') !== 'disabled' && ($feature === null || (bool) config("security.$feature"));
    }

    public static function phase(): string
    {
        if (self::enabled('notice')) {
            return 'disclosure';
        }

        return self::enabled('public') ? 'detection' : 'baseline';
    }

    public function metric(string $surface, string $metric, string $detector = 'site', int $amount = 1, string $model = ''): void
    {
        if (! self::enabled()) {
            return;
        }
        try {
            $dimensions = ['day' => today()->toDateString(), 'phase' => self::phase(), 'model' => substr($model, 0, 96), 'surface' => $surface, 'metric' => $metric, 'detector' => $detector];
            SecurityDailyMetric::query()->firstOrCreate($dimensions)->increment('count', $amount);
        } catch (Throwable) {
            error_log('Decoy metric unavailable');
        }
    }

    public function restricted(): bool
    {
        return self::enabled() && request()->hasSession() && Decoy::remaining(session()->getId()) > 0;
    }

    public function report(Signal $signal): ?Decision
    {
        try {
            return Decoy::report($signal, request()->hasSession() ? session()->getId() : null);
        } catch (Throwable) {
            error_log('Decoy signal unavailable');

            return null;
        }
    }

    public function record(Decision $decision): void
    {
        if (! self::enabled()) {
            return;
        }
        $signal = $decision->signal;
        try {
            $alert = $signal->confirmed && ! $signal->test && filled(config('security.slack'));
            $row = SecurityEvent::create([
                'detected_ms' => now()->getTimestampMs(),
                'detector' => $signal->detector, 'surface' => $signal->surface, 'phase' => self::phase(),
                'severity' => $decision->severity(), 'category' => $signal->category, 'subject' => $decision->subject,
                'action' => $decision->action, 'synthetic' => $signal->test, 'version' => $signal->version,
                'restricted_until' => $decision->action === 'throttle' ? now()->addSeconds($decision->seconds) : null,
                'notification' => $alert ? 'pending' : 'none',
            ]);
            $this->events[$decision] = $row;
            if (! $signal->test) {
                $this->metric($signal->surface, $decision->severity(), $signal->detector);
            }
            if ($alert) {
                DB::afterCommit(fn () => $this->queueAlert($row));
            }
        } catch (Throwable) {
            error_log('Decoy recording or notification unavailable');
        }
    }

    private function queueAlert(SecurityEvent $row): void
    {
        try {
            $lock = Cache::store(config('decoy.store'))->lock($row->alertKey(), 900, $row->id);
            if (! $lock->get()) {
                $row->update(['notification' => 'grouped']);

                return;
            }
            Bus::dispatch((new SendDecoyAlert($row->id))->onConnection(config('security.queue')));
        } catch (Throwable) {
            $this->endDelivery($row, 'failed');
        }
    }

    public function endDelivery(SecurityEvent $row, string $state): void
    {
        try {
            Cache::store(config('decoy.store'))->restoreLock($row->alertKey(), $row->id)->release();
        } catch (Throwable) {
            error_log('Decoy alert cooldown unavailable');
        }
        try {
            $row->update(['notification' => $state]);
        } catch (Throwable) {
            error_log('Decoy alert status unavailable');
        }
    }

    public function acted(Decision $decision, string $outcome): void
    {
        try {
            if (isset($this->events[$decision])) {
                $row = $this->events[$decision];
                $row->update(['outcome' => $outcome]);
                $this->metric($row->surface, 'response_ms', $row->detector, $row->elapsedMilliseconds());
                $this->metric($row->surface, 'acted', $row->detector);
            }
            event(new ResponseExecuted($decision));
        } catch (Throwable) {
            error_log('Decoy outcome unavailable');
        }
    }

    public function prune(): void
    {
        DB::table('security_budget_counters')->where('expires_at', '<', now())->delete();
        SecurityEvent::where('created_at', '<', now()->subDays(90))->orWhere(fn ($query) => $query->where('synthetic', true)->where('created_at', '<', now()->subDays(7)))->delete();
        SecurityDailyMetric::where('day', '<', today()->subDays(365))->delete();
    }
}
