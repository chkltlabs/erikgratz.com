<?php

namespace Tests\Feature;

use App\Ai\Agents\PublicFitAgent;
use App\Filament\Pages\Security;
use App\Jobs\SendDecoyAlert;
use App\Livewire\Page\Contact;
use App\Models\SecurityDailyMetric;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Services\Security\PrivateArtifact;
use App\Services\Security\SecurityMonitor;
use Chkltlabs\Decoy\Decoy;
use Chkltlabs\Decoy\Events\VerificationFinished;
use Chkltlabs\Decoy\Integrations\Identifier;
use Chkltlabs\Decoy\Signal;
use Illuminate\Auth\Events\Failed;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Telescope\Telescope;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class DecoyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['security.enabled' => true, 'decoy.mode' => 'observe', 'decoy.store' => 'array', 'security.slack' => null]);
    }

    #[Test]
    public function public_decoy_and_disclosure_notice_are_independent_opt_ins(): void
    {
        $this->get('/archive/status')->assertNotFound();
        $this->get('/security')->assertOk()->assertDontSee('Security monitoring');
        $this->get('/.well-known/security.txt')->assertOk()->assertSee('Contact: mailto:')->assertSee('Expires:')->assertHeader('Content-Type', 'text/plain; charset=utf-8');
        config(['security.public' => true, 'security.notice' => true]);
        $this->get('/security')->assertOk()->assertSee('Security monitoring');
        $this->get('/archive/status')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertDatabaseHas('security_events', ['phase' => 'disclosure', 'action' => 'observe', 'severity' => 'low']);
    }

    #[Test]
    public function form_signals_in_observation_preserve_contacts_but_exclude_personal_data(): void
    {
        config(['security.contact' => true]);
        $form = Livewire::test(Contact::class)->assertSee('tabindex="-1"', false);
        $this->travel(3)->seconds();
        $fields = ['name' => 'Kim', 'contact' => 'test@example.org', 'message' => 'Private message'];
        $form->set($fields)->call('submit')->assertHasNoErrors();
        $this->assertDatabaseCount('security_events', 0);
        $form->set($fields)->set('trap.my_name', 'Private marker')->call('submit')->assertHasNoErrors();
        $this->assertDatabaseCount('contacts', 2);
        $row = SecurityEvent::sole();
        $this->assertSame('spatie', $row->detector);
        $this->assertStringNotContainsString('Private', $row->toJson());
    }

    #[Test]
    public function enforced_restriction_prevents_contact_persistence(): void
    {
        config(['security.contact' => true, 'decoy.mode' => 'enforce', 'decoy.threshold' => 1, 'decoy.categories' => 1]);
        $form = Livewire::test(Contact::class);
        $form->set('trap.my_name', 'automated');
        $form->set(['name' => 'Kim', 'contact' => 'test@example.org', 'message' => 'Hello'])->call('submit')->assertHasErrors('message');
        $this->assertDatabaseCount('contacts', 0);
    }

    #[Test]
    public function fit_withholds_the_marker_before_render_or_audit_and_queues_no_private_content(): void
    {
        Queue::fake();
        config(['security.fit' => true, 'security.slack' => 'https://hooks.slack.com/services/example', 'decoy.mode' => 'protect']);
        $marker = '';
        Event::listen(PromptingAgent::class, function ($event) use (&$marker): void {
            preg_match('/dc_[a-f0-9]{48}/', (string) $event->prompt->agent->instructions(), $matches);
            $marker = $matches[0];
        });
        PublicFitAgent::fake(function () use (&$marker): string {
            return 'private-response '.strtoupper($marker);
        });
        Livewire::test('page.fit')->set('question', 'private-question')->call('ask')->assertSet('answer', null)->assertSee('This answer is unavailable')->assertDontSee('private-response');
        $this->assertNotEmpty($marker);
        $this->assertDatabaseCount('ai_session_messages', 0);
        $row = SecurityEvent::sole();
        $this->assertSame('suppressed', $row->outcome);
        $this->assertStringNotContainsString($marker, $row->toJson());
        Queue::assertPushed(SendDecoyAlert::class, fn ($job) => $job->eventId === $row->id && ! str_contains(serialize($job), 'private-'));
    }

    #[Test]
    public function clean_fit_is_audited_and_daily_ceiling_prevents_another_invocation(): void
    {
        config(['security.fit' => true, 'security.budget' => true, 'security.daily_limit' => 1]);
        $calls = 0;
        PublicFitAgent::fake(function () use (&$calls): string {
            $calls++;

            return 'Pocketnest';
        });
        Livewire::test('page.fit')->set('question', 'Experience?')->call('ask')->assertSet('answer', 'Pocketnest')
            ->set('question', 'More?')->call('ask')->assertSee('temporarily unavailable');
        $this->assertSame(1, $calls);
        $this->assertDatabaseCount('ai_session_messages', 2);
        $this->assertDatabaseHas('security_events', ['detector' => 'budget-exhausted']);
        $this->assertDatabaseHas('security_daily_metrics', ['metric' => 'responses', 'count' => 1]);
    }

    #[Test]
    public function internal_signals_do_not_store_credentials_or_create_users(): void
    {
        Storage::fake('local');
        $email = 'synthetic@example.invalid';
        config(['security.identity' => $email, 'security.artifact' => true]);
        Decoy::register('login', new Identifier('login', 'identity', 'admin', $email));
        event(new Failed('web', null, ['email' => $email, 'password' => 'never-store']));
        $this->assertDatabaseMissing('users', ['email' => $email]);
        $this->assertStringNotContainsString('never-store', SecurityEvent::sole()->toJson());
        $this->artisan('decoy:rotate artifact')->assertSuccessful();
        $identifier = Storage::disk('local')->get('private/decoy/record.txt');
        event(new Failed('web', null, ['email' => $identifier, 'password' => 'unused']));
        $this->assertDatabaseHas('security_events', ['detector' => 'artifact', 'severity' => 'high']);
    }

    #[Test]
    public function alert_delivery_is_sanitized_and_deduplicated(): void
    {
        Queue::fake();
        Http::fake(['hooks.slack.com/*' => Http::response('ok')]);
        config(['security.slack' => 'https://hooks.slack.com/services/mock']);
        $signal = new Signal('login', 'identity', 'admin', true);
        Decoy::report($signal, 'private-session');
        Decoy::report($signal, 'private-session');
        Queue::assertPushed(SendDecoyAlert::class, 1);
        $row = SecurityEvent::where('notification', 'pending')->sole();
        (new SendDecoyAlert($row->id))->handle(app(SecurityMonitor::class));
        Http::assertSent(fn ($request) => ! str_contains($request->body(), 'private-session') && str_contains($request->body(), $row->id));
        $this->assertSame('sent', $row->refresh()->notification);
    }

    #[Test]
    public function security_review_requires_owner_authorization(): void
    {
        $this->actingAs(User::factory()->admin()->create())->get(Security::getUrl())->assertForbidden();
        $this->actingAs(User::erik());
        $row = SecurityEvent::factory()->create();
        Livewire::test(Security::class)->assertSuccessful()->assertCanSeeTableRecords([$row])->callAction('verify')
            ->callTableAction('review', $row, data: ['status' => 'benign']);
        $this->assertSame('benign', $row->refresh()->status);
    }

    #[Test]
    public function retention_distinguishes_synthetic_events_and_aggregate_counts(): void
    {
        SecurityEvent::factory()->create(['created_at' => now()->subDays(91)]);
        SecurityEvent::factory()->create(['synthetic' => true, 'created_at' => now()->subDays(8)]);
        SecurityDailyMetric::factory()->create(['day' => today()->subDays(366)]);
        $this->artisan('decoy:test')->assertSuccessful();
        $this->artisan('decoy:prune')->assertSuccessful();
        $this->assertTrue(SecurityEvent::sole()->synthetic);
        $this->assertDatabaseCount('security_daily_metrics', 0);
    }

    #[Test]
    public function an_unavailable_budget_store_does_not_spend_provider_capacity(): void
    {
        config(['security.budget' => true, 'decoy.store' => 'offline']);
        PublicFitAgent::fake(['unexpected']);
        Livewire::test('page.fit')->set('question', 'Experience?')->call('ask')->assertSee('temporarily unavailable');
        PublicFitAgent::assertNeverPrompted();
        $this->assertDatabaseCount('ai_session_messages', 0);
    }

    #[Test]
    public function failed_marker_check_is_visible_and_expired_inspection_suppresses_the_answer(): void
    {
        config(['security.fit' => true, 'decoy.ttl' => 0]);
        PublicFitAgent::fake(['Do not display me']);
        Livewire::test('page.fit')->set('question', 'Experience?')->call('ask')
            ->assertSee('This answer is unavailable')->assertDontSee('Do not display me');
        $this->assertDatabaseCount('ai_session_messages', 0);
        $this->assertDatabaseHas('security_events', ['detector' => 'inspection-error']);
        event(new VerificationFinished(false));
        $this->assertDatabaseHas('security_events', ['detector' => 'verification-failed']);
    }

    #[Test]
    public function protected_fit_does_not_surface_provider_error_details(): void
    {
        config(['security.fit' => true]);
        PublicFitAgent::fake(function () {
            throw new RuntimeException('private-provider-error');
        });
        Livewire::test('page.fit')->set('question', 'Experience?')->call('ask')
            ->assertSee('Something went wrong')->assertDontSee('private-provider-error');
        $this->assertDatabaseCount('ai_session_messages', 0);
    }

    #[Test]
    public function slack_failure_is_sanitized_and_acknowledgeable(): void
    {
        config(['security.slack' => 'https://hooks.slack.com/services/private-hook']);
        Http::fake(['hooks.slack.com/*' => Http::response('private failure', 503)]);
        $row = SecurityEvent::factory()->create(['notification' => 'pending']);
        $job = new SendDecoyAlert($row->id);
        try {
            $job->handle(app(SecurityMonitor::class));
            $this->fail('The queue must retry a non-successful response.');
        } catch (RuntimeException $e) {
            $this->assertSame('Security alert delivery failed', $e->getMessage());
            $job->failed($e);
        }
        $this->assertSame('failed', $row->refresh()->notification);
        $this->actingAs(User::erik());
        Livewire::test(Security::class)->callTableAction('acknowledge', $row);
        $this->assertSame('acknowledged', $row->refresh()->notification);
    }

    #[Test]
    public function reviewer_can_release_a_correlated_session(): void
    {
        config(['decoy.mode' => 'enforce']);
        foreach (['form', 'resource', 'form'] as $category) {
            Decoy::report(new Signal('archive', $category, 'public'), 'example');
        }
        $this->assertGreaterThan(0, Decoy::remaining('example'));
        $this->actingAs(User::erik());
        Livewire::test(Security::class)->callTableAction('release', SecurityEvent::where('action', 'throttle')->sole());
        $this->assertSame(0, Decoy::remaining('example'));
    }

    #[Test]
    public function disabling_the_integration_stops_alerts_and_event_collection(): void
    {
        Http::fake();
        $row = SecurityEvent::factory()->create(['notification' => 'pending']);
        config(['security.enabled' => false, 'security.slack' => 'https://hooks.slack.com/services/test']);
        (new SendDecoyAlert($row->id))->handle(app(SecurityMonitor::class));
        Decoy::report(new Signal('login', 'identity', 'admin', true));
        Http::assertNothingSent();
        $this->assertDatabaseCount('security_events', 1);
        $this->assertSame('cancelled', $row->refresh()->notification);
    }

    #[Test]
    public function cache_failure_during_alert_dispatch_preserves_the_security_event(): void
    {
        Queue::fake();
        config(['security.slack' => 'https://hooks.slack.com/services/test', 'decoy.store' => 'missing']);
        Decoy::report(new Signal('login', 'identity', 'admin', true));
        Queue::assertNothingPushed();
        $this->assertSame('failed', SecurityEvent::sole()->notification);
    }

    #[Test]
    public function an_empty_provider_response_is_never_audited_as_a_clean_answer(): void
    {
        config(['security.fit' => true]);
        PublicFitAgent::fake(['   ']);
        Livewire::test('page.fit')->set('question', 'Skills?')->call('ask')
            ->assertSee('Something went wrong')->assertSet('answer', null);
        $this->assertDatabaseCount('ai_session_messages', 0);
    }

    #[Test]
    public function archive_does_not_consume_fit_allowance(): void
    {
        $this->get('/archive/status')->assertNotFound();
        config(['security.public' => true]);
        $this->get('/archive/status')->assertOk();
        $this->get('/fit')->assertOk()->assertHeader('X-RateLimit-Remaining', '19');
    }

    #[Test]
    public function failed_queue_dispatch_does_not_group_the_next_alert(): void
    {
        config(['security.slack' => 'https://hooks.slack.com/services/mock', 'security.queue' => 'invalid-connection']);
        $signal = new Signal('login', 'identity', 'admin', true);
        Decoy::report($signal);
        $this->assertDatabaseHas('security_events', ['notification' => 'failed']);
        Queue::fake();
        config(['security.queue' => 'redis']);
        Decoy::report($signal);
        Queue::assertPushed(SendDecoyAlert::class, 1);
    }

    #[Test]
    public function failed_alert_can_be_retried_once(): void
    {
        config(['security.slack' => 'https://hooks.slack.com/services/mock']);
        Http::fake(['hooks.slack.com/*' => Http::response('ok')]);
        $row = SecurityEvent::factory()->create(['notification' => 'failed']);
        $job = new SendDecoyAlert($row->id);
        $job->handle(app(SecurityMonitor::class));
        $job->handle(app(SecurityMonitor::class));
        Http::assertSentCount(1);
        $this->assertSame('sent', $row->refresh()->notification);
    }

    #[Test]
    public function a_cache_flush_does_not_restore_daily_capacity(): void
    {
        config(['security.budget' => true, 'security.daily_limit' => 1]);
        $calls = 0;
        PublicFitAgent::fake(function () use (&$calls): string {
            $calls++;

            return 'Laravel';
        });
        $form = Livewire::test('page.fit')->set('question', 'First')->call('ask')->assertSet('answer', 'Laravel');
        Cache::store('array')->flush();
        $form->set('question', 'Second')->call('ask')->assertSee('temporarily unavailable');
        $this->assertSame(1, $calls);
    }

    #[Test]
    public function an_interrupted_reservation_does_not_consume_daily_capacity(): void
    {
        config(['security.budget' => true, 'security.daily_limit' => 1, 'security.client_limit' => 0]);
        PublicFitAgent::fake(['Laravel']);
        $form = Livewire::test('page.fit')->set('question', 'First')->call('ask')->assertSee('temporarily unavailable');
        PublicFitAgent::assertNeverPrompted();
        $this->assertDatabaseCount('security_budget_counters', 0);
        config(['security.client_limit' => 1]);
        $form->set('question', 'Second')->call('ask')->assertSet('answer', 'Laravel');
    }

    #[Test]
    public function a_failed_artifact_write_is_not_reported_as_successful(): void
    {
        config(['security.artifact' => true]);
        Storage::shouldReceive('disk')->with('local')->andReturnSelf();
        Storage::shouldReceive('put')->once()->andReturn(false);
        $this->expectException(RuntimeException::class);
        app(PrivateArtifact::class)->place();
    }

    #[Test]
    public function dashboard_separates_public_surfaces_and_reports_the_latest_verification(): void
    {
        $this->actingAs(User::erik());
        $monitor = app(SecurityMonitor::class);
        $monitor->metric('contact', 'traffic', 'site', 10);
        $monitor->metric('contact', 'low', 'spatie');
        $monitor->metric('internal', 'high', 'verification-failed');
        $monitor->metric('public', 'low', 'archive');
        $monitor->metric('public', 'traffic');
        event(new VerificationFinished(true));
        $this->travel(1)->day();
        event(new VerificationFinished(false));
        Livewire::test(Security::class)->assertSee('100 per 1,000')->assertSee('Failed · '.today()->toDateString());
    }

    #[Test]
    public function sensitive_audit_bindings_are_hidden_from_query_recording(): void
    {
        config(['security.fit' => true, 'security.contact' => true]);
        PublicFitAgent::fake(['private-sentinel']);
        $exposed = [];
        DB::listen(function (QueryExecuted $query) use (&$exposed): void {
            if (Telescope::isRecording() && in_array('private-sentinel', $query->bindings, true)) {
                $exposed[] = $query->sql;
            }
        });
        Telescope::startRecording(false);
        try {
            Livewire::test(Contact::class)->set(['name' => 'Kim', 'contact' => 'test@example.org', 'message' => 'private-sentinel'])->call('submit')->assertHasNoErrors();
            Livewire::test('page.fit')->set('question', 'private-sentinel')->call('ask')->assertSet('answer', 'private-sentinel');
            $this->assertTrue(Telescope::isRecording());
            $this->assertSame([], $exposed);
        } finally {
            Telescope::stopRecording();
        }
    }

    #[Test]
    public function alert_duration_retains_the_fractional_part_of_the_detection_second(): void
    {
        $this->travelTo(now()->startOfSecond()->addMilliseconds(735));
        $signal = new Signal('fit-marker', 'disclosure', 'fit', true);
        Decoy::report($signal);
        $this->travelTo(now()->addMilliseconds(17));
        $this->assertSame(17, SecurityEvent::sole()->elapsedMilliseconds());
    }

    #[Test]
    public function terminal_failure_releases_grouping_for_the_next_alert(): void
    {
        Queue::fake();
        config(['security.slack' => 'https://hooks.slack.com/services/test']);
        $signal = new Signal('login', 'identity', 'admin', true);
        Decoy::report($signal);
        $job = new SendDecoyAlert(SecurityEvent::sole()->id);
        $job->failed(new RuntimeException);
        Decoy::report($signal);
        Queue::assertPushed(SendDecoyAlert::class, 2);
    }

    #[Test]
    public function expiry_prunes_only_finished_budget_windows(): void
    {
        config(['security.budget' => true]);
        PublicFitAgent::fake(['Laravel']);
        Livewire::test('page.fit')->set('question', 'First')->call('ask')->assertSet('answer', 'Laravel');
        $this->assertDatabaseCount('security_budget_counters', 3);
        $this->artisan('decoy:prune')->assertSuccessful();
        $this->assertDatabaseCount('security_budget_counters', 3);
        $this->travel(25)->hours();
        $this->artisan('decoy:prune')->assertSuccessful();
        $this->assertDatabaseCount('security_budget_counters',0);
    }
}
