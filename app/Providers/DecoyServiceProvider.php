<?php

declare(strict_types=1);

namespace App\Providers;

use App\Ai\Agents\PublicFitAgent;
use App\Services\Security\PrivateArtifact;
use App\Services\Security\SecurityMonitor;
use Chkltlabs\Decoy\Decoy;
use Chkltlabs\Decoy\Events\CanaryRotated;
use Chkltlabs\Decoy\Events\DecisionMade;
use Chkltlabs\Decoy\Events\PruneRequested;
use Chkltlabs\Decoy\Events\VerificationFinished;
use Chkltlabs\Decoy\Integrations\Identifier;
use Chkltlabs\Decoy\Integrations\SpatieForm;
use Chkltlabs\Decoy\Signal;
use Illuminate\Auth\Events\Failed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laravel\Ai\Events\AgentPrompted;

final class DecoyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SecurityMonitor::class);
    }

    public function boot(SecurityMonitor $monitor): void
    {
        Decoy::register('contact', new SpatieForm('contact'));
        Decoy::register('login', new Identifier('login', 'identity', 'admin', strtolower(trim((string) config('security.identity')))));
        Event::listen(DecisionMade::class, fn (DecisionMade $event) => $monitor->record($event->decision));
        Event::listen(PruneRequested::class, fn () => $monitor->prune());
        Event::listen(CanaryRotated::class, function (CanaryRotated $event): void {
            if ($event->name === 'artifact') {
                app(PrivateArtifact::class)->place();
            }
        });
        Event::listen(VerificationFinished::class, function (VerificationFinished $event) use ($monitor): void {
            if (SecurityMonitor::enabled()) {
                $monitor->metric('internal', $event->passed ? 'verified' : 'failed', 'self-test');
                if (! $event->passed) {
                    $monitor->report(new Signal('verification-failed', 'health', 'internal', true));
                }
            }
        });
        Event::listen(Failed::class, function (Failed $event): void {
            $email = $event->credentials['email'] ?? null;
            if (! is_string($email) || $event->user !== null || ! SecurityMonitor::enabled()) {
                return;
            }
            $email = strtolower(trim($email));
            app(PrivateArtifact::class)->observe($email);
            if (SecurityMonitor::enabled('identity')) {
                Decoy::detect('login', $email);
            }
        });
        Event::listen(AgentPrompted::class, function (AgentPrompted $event) use ($monitor): void {
            if (SecurityMonitor::enabled() && $event->prompt->agent instanceof PublicFitAgent) {
                $usage = $event->response->usage;
                $monitor->metric('fit', 'tokens', 'provider', $usage->promptTokens + $usage->completionTokens, $event->prompt->model);
                $monitor->metric('fit', 'responses', 'provider', 1, $event->prompt->model);
            }
        });
    }
}
