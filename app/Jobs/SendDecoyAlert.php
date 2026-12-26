<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Filament\Pages\Security;
use App\Models\SecurityEvent;
use App\Services\Security\SecurityMonitor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

final class SendDecoyAlert implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 4;

    public array $backoff = [30, 120, 300];

    public function __construct(public string $eventId) {}

    public function handle(SecurityMonitor $monitor): void
    {
        $row = SecurityEvent::find($this->eventId);
        if (! $row || ! in_array($row->notification, ['pending', 'failed'], true)) {
            return;
        }
        if (! SecurityMonitor::enabled('slack')) {
            $monitor->endDelivery($row, 'cancelled');

            return;
        }
        $url = config('security.slack');
        if (! str_starts_with($url, 'https://hooks.slack.com/services/')) {
            throw new RuntimeException('Invalid Slack destination');
        }
        $count = SecurityEvent::where('detector', $row->detector)->where('subject', $row->subject)->where('created_at', '>=', now()->subMinutes(15))->count();
        $link = Security::getUrl(panel: 'admin');
        $text = "Laravel Decoy • {$row->severity} • {$row->surface} / {$row->detector} • {$row->action} • {$row->created_at} • {$count} in 15 min • <{$link}|Review {$row->id}>";
        try {
            $ok = SecurityMonitor::privateCall(fn (): bool => Http::withoutRedirecting()->timeout(5)->post($url, ['text' => $text, 'unfurl_links' => false])->successful());
        } catch (Throwable) {
            $ok = false;
        }
        if (! $ok) {
            throw new RuntimeException('Security alert delivery failed');
        }
        $row->update(['notification' => 'sent']);
        $monitor->metric($row->surface, 'alert_ms', $row->detector, $row->elapsedMilliseconds());
        $monitor->metric($row->surface, 'sent', $row->detector);
    }

    public function failed(?Throwable $exception): void
    {
        $row = SecurityEvent::find($this->eventId);
        if ($row && $row->notification === 'pending') {
            app(SecurityMonitor::class)->endDelivery($row, 'failed');
        }
    }
}
