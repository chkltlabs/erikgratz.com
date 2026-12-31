<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Widgets\UtilityLinks;
use App\Models\User;
use App\Services\Dashboard\UtilityLinkStatus;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Livewire\Livewire;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class UtilityLinksTest extends TestCase
{
    private const PAPER = 'https://paper.erikgratz.com/health/summary';

    private string $credential;

    protected function setUp(): void
    {
        parent::setUp();

        $this->credential = tempnam(sys_get_temp_dir(), 'paper-widget-');
        file_put_contents($this->credential, str_repeat('b', 64)."\n");
        config(['services.paper.health_token_file' => $this->credential]);
        $this->freezeTime();
        Cache::forget(UtilityLinkStatus::CACHE_KEY);
        $this->actingAs(User::factory()->create());
    }

    protected function tearDown(): void
    {
        if (isset($this->credential)) {
            unlink($this->credential);
        }
        parent::tearDown();
    }

    /** @return array{status: string, asof: int, errors: list<string>, warnings: list<string>} */
    private function healthyPaper(): array
    {
        return ['status' => 'healthy', 'asof' => now()->timestamp, 'errors' => [], 'warnings' => []];
    }

    #[Test]
    public function it_is_the_first_dashboard_widget_and_loads_with_the_page(): void
    {
        $this->assertSame('on-load', UtilityLinks::getDefaultProperties()['lazy']);
        $this->assertSame(-10, UtilityLinks::getSort());

        $first = collect(filament()->getPanel('admin')->getWidgets())
            ->sortBy(fn (string $widget): int => $widget::getSort())
            ->first();

        $this->assertSame(UtilityLinks::class, $first);
    }

    #[Test]
    public function it_links_homepages_and_shows_healthy_status(): void
    {
        $this->fakeHttp([
            self::PAPER => Http::response($this->healthyPaper()),
            'https://brain.erikgratz.com/health' => Http::response([
                'status' => 'OK',
                'upstream' => ['status' => 'OK'],
            ]),
            'https://openbrain.erikgratz.com/up' => Http::response('up', 200),
        ]);
        $this->horizonMasters([(object) ['status' => 'running']]);

        Livewire::test(UtilityLinks::class)
            ->assertSee('Paper')
            ->assertSee('Brain')
            ->assertSee('OpenBrain')
            ->assertSee('Telescope')
            ->assertSee('Horizon')
            ->assertSee('Up')
            ->assertSee('href="https://paper.erikgratz.com"', false)
            ->assertSee('href="https://openbrain.erikgratz.com"', false)
            ->assertSee('target="_blank"', false)
            ->assertSee('rel="noopener noreferrer"', false)
            ->assertSee('href="/telescope"', false)
            ->assertSee('href="/horizon"', false)
            ->assertDontSee('href="https://brain.erikgratz.com"', false)
            ->assertDontSee('href="/telescope" target', false);

        app(UtilityLinkStatus::class)->links();

        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::PAPER
            && $request->hasHeader('Authorization', 'Bearer '.str_repeat('b', 64)));
        Http::assertNotSent(fn (Request $request): bool => $request->url() !== self::PAPER && $request->hasHeader('Authorization'));
    }

    #[Test]
    public function it_marks_failed_checks_down_and_keeps_telescope_unbadged(): void
    {
        $this->fakeHttp([
            self::PAPER => Http::response('nope', 500),
            'https://brain.erikgratz.com/health' => Http::response(['status' => 'error'], 200),
            'https://openbrain.erikgratz.com/up' => Http::failedConnection('timed out'),
        ]);
        $this->horizonMasters([]);

        $links = collect(app(UtilityLinkStatus::class)->links())->keyBy('key');

        $this->assertSame('down', $links['paper']['status']);
        $this->assertSame('Down', $links['paper']['status_label']);
        $this->assertSame('danger', $links['paper']['badge_color']);
        $this->assertSame('down', $links['brain']['status']);
        $this->assertNull($links['brain']['url']);
        $this->assertSame('down', $links['openbrain']['status']);
        $this->assertNull($links['telescope']['status']);
        $this->assertNull($links['telescope']['status_label']);
        $this->assertSame('gray', $links['telescope']['badge_color']);
        $this->assertSame('Telescope', $links['telescope']['tooltip']);
        $this->assertSame('down', $links['horizon']['status']);
        $this->assertSame("Paper is down\nHealth check returned HTTP 500", $links['paper']['tooltip']);
    }

    #[Test]
    public function it_warns_when_brain_upstream_or_horizon_is_degraded(): void
    {
        $this->fakeHttp([
            self::PAPER => Http::response($this->healthyPaper()),
            'https://brain.erikgratz.com/health' => Http::response([
                'status' => 'ok',
                'upstream' => ['status' => 'down'],
            ]),
            'https://openbrain.erikgratz.com/up' => Http::response('up', 200),
        ]);
        $this->horizonMasters([
            (object) ['status' => 'running'],
            (object) ['status' => 'paused'],
        ]);

        $links = collect(app(UtilityLinkStatus::class)->links())->keyBy('key');

        $this->assertSame('ok', $links['paper']['status']);
        $this->assertSame('warning', $links['brain']['status']);
        $this->assertSame('Degraded', $links['brain']['status_label']);
        $this->assertSame('warning', $links['brain']['badge_color']);
        $this->assertSame('Brain is degraded', $links['brain']['tooltip']);
        $this->assertFalse($links['brain']['external']);
        $this->assertSame('warning', $links['horizon']['status']);
        $this->assertSame('Paused', $links['horizon']['status_label']);
        $this->assertSame('Horizon is paused', $links['horizon']['tooltip']);
        $this->assertSame('/horizon', $links['horizon']['url']);
        $this->assertFalse($links['horizon']['external']);
    }

    #[Test]
    public function it_treats_missing_upstream_as_up_and_a_non_array_horizon_payload_as_down(): void
    {
        $this->fakeHttp([
            self::PAPER => Http::response('up', 302),
            'https://brain.erikgratz.com/health' => Http::response(['status' => 'ok']),
            'https://openbrain.erikgratz.com/up' => Http::response('up', 200),
        ]);
        $this->horizonMasters('inactive');

        $links = collect(app(UtilityLinkStatus::class)->links())->keyBy('key');

        $this->assertSame('down', $links['paper']['status']);
        $this->assertSame('ok', $links['brain']['status']);
        $this->assertSame('Up', $links['brain']['status_label']);
        $this->assertSame('success', $links['brain']['badge_color']);
        $this->assertSame('down', $links['horizon']['status']);
    }

    #[Test]
    public function it_warns_on_a_non_string_upstream_and_ignores_masters_without_a_paused_status(): void
    {
        $this->fakeHttp([
            self::PAPER => Http::response($this->healthyPaper()),
            'https://brain.erikgratz.com/health' => Http::response([
                'status' => 'ok',
                'upstream' => ['status' => ['nested' => true]],
            ]),
            'https://openbrain.erikgratz.com/up' => Http::response('up', 200),
        ]);
        $this->horizonMasters([
            'running',
            (object) [],
        ]);

        $links = collect(app(UtilityLinkStatus::class)->links())->keyBy('key');

        $this->assertSame('warning', $links['brain']['status']);
        $this->assertSame('ok', $links['horizon']['status']);
        $this->assertSame('Up', $links['horizon']['status_label']);
    }

    #[Test]
    public function it_marks_a_non_string_brain_status_and_a_horizon_exception_as_down(): void
    {
        $this->fakeHttp([
            self::PAPER => Http::response($this->healthyPaper()),
            'https://brain.erikgratz.com/health' => Http::response(['status' => 1]),
            'https://openbrain.erikgratz.com/up' => Http::response('up', 200),
        ]);
        $this->mock(MasterSupervisorRepository::class, function (MockInterface $repository): void {
            $repository->shouldReceive('all')->once()->andThrow(new RuntimeException('redis unavailable'));
        });

        $links = collect(app(UtilityLinkStatus::class)->links())->keyBy('key');

        $this->assertSame('down', $links['brain']['status']);
        $this->assertSame('down', $links['horizon']['status']);
        $this->assertSame('Down', $links['horizon']['status_label']);
        $this->assertSame('danger', $links['horizon']['badge_color']);
    }

    #[Test]
    public function it_explains_degradation_in_an_escaped_tooltip_without_showing_private_fields(): void
    {
        $this->fakeHttp([
            self::PAPER => Http::response([
                'asof' => now()->timestamp, 'status' => 'degraded', 'errors' => [],
                'warnings' => ['ES — missing bars', 'Depth strategies 10/11 — missing DRP4B', 'Unexpected "><script>alert(1)</script>'],
                'extra' => 'private account data',
            ]),
            '*' => Http::response('up'),
        ]);
        $this->horizonMasters([]);

        $widget = Livewire::test(UtilityLinks::class);

        $widget->assertSee('Degraded')
            ->assertSee('wire:poll.30s.visible', false)
            ->assertSee('aria-description="Paper is degraded', false)
            ->assertSee('title="Paper is degraded', false)
            ->assertSee('ES — missing bars')
            ->assertSee('Depth strategies 10/11 — missing DRP4B')
            ->assertSee('Unexpected "><script>alert(1)</script>')
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('private account data')
            ->assertDontSee(str_repeat('b', 64));
    }

    #[Test]
    public function it_keeps_the_errors_and_warnings_from_an_unhealthy_503(): void
    {
        $this->fakeHttp([
            self::PAPER => Http::response([
                'status' => 'unhealthy', 'asof' => now()->timestamp,
                'errors' => ['IBKR Gateway — check login'], 'warnings' => ['ES — missing bars'],
            ], 503),
            '*' => Http::response('up'),
        ]);
        $this->horizonMasters([]);

        $paper = collect(app(UtilityLinkStatus::class)->links())->firstWhere('key', 'paper');

        $this->assertSame('danger', $paper['badge_color']);
        $this->assertSame('Unhealthy', $paper['status_label']);
        $this->assertSame("Paper is unhealthy\nIBKR Gateway — check login\nES — missing bars", $paper['tooltip']);
    }

    #[Test]
    public function it_skips_paper_without_a_credential_and_never_uses_the_public_liveness_check(): void
    {
        config(['services.paper.health_token_file' => null]);
        $this->fakeHttp(['*' => Http::response('up')]);
        $this->horizonMasters([]);

        $paper = collect(app(UtilityLinkStatus::class)->links())->firstWhere('key', 'paper');

        $this->assertSame('Unknown', $paper['status_label']);
        $this->assertSame('warning', $paper['badge_color']);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'paper.erikgratz.com'));
    }

    /** @return array<string, array{int, array<string, mixed>, string}> */
    public static function untrustedReports(): array
    {
        return [
            'rejected' => [401, [], 'Health credential rejected'],
            'throttled' => [429, [], 'Health check rate limited'],
            'stale' => [200, ['asof' => 1], 'Missing or stale health report'],
            'invalid errors' => [200, ['errors' => 'private data'], 'Invalid health report'],
            'nested message' => [200, ['warnings' => [['bad']]], 'Invalid health report'],
            'contradictory status' => [200, ['errors' => ['failed']], 'Inconsistent health report'],
        ];
    }

    #[Test]
    #[DataProvider('untrustedReports')]
    public function it_reports_unknown_for_untrusted_results(int $code, array $fields, string $reason): void
    {
        $this->fakeHttp([
            self::PAPER => Http::response($fields + $this->healthyPaper(), $code),
            '*' => Http::response('up'),
        ]);
        $this->horizonMasters([]);

        $paper = collect(app(UtilityLinkStatus::class)->links())->firstWhere('key', 'paper');

        $this->assertSame('Unknown', $paper['status_label']);
        $this->assertSame('warning', $paper['badge_color']);
        $this->assertStringContainsString($reason, $paper['tooltip']);
    }

    #[Test]
    public function it_does_not_confuse_a_503_error_page_with_a_verified_report(): void
    {
        $this->fakeHttp([self::PAPER => Http::response('<html>private error</html>', 503), '*' => Http::response('up')]);
        $this->horizonMasters([]);

        $paper = collect(app(UtilityLinkStatus::class)->links())->firstWhere('key', 'paper');

        $this->assertSame('Down', $paper['status_label']);
        $this->assertSame("Paper is down\nHealth service unavailable", $paper['tooltip']);
    }

    #[Test]
    public function it_marks_paper_down_on_a_connection_failure(): void
    {
        $this->fakeHttp([self::PAPER => Http::failedConnection('timeout'), '*' => Http::response('up')]);
        $this->horizonMasters([]);

        $paper = collect(app(UtilityLinkStatus::class)->links())->firstWhere('key', 'paper');

        $this->assertSame('Down', $paper['status_label']);
        $this->assertStringContainsString('could not connect', $paper['tooltip']);
    }

    /**
     * @param  array<string, mixed>  $stubs
     */
    private function fakeHttp(array $stubs): void
    {
        Http::preventStrayRequests();
        Http::fake($stubs);
    }

    private function horizonMasters(mixed $masters): void
    {
        $this->mock(MasterSupervisorRepository::class, function (MockInterface $repository) use ($masters): void {
            $repository->shouldReceive('all')->once()->andReturn($masters);
        });
    }
}
