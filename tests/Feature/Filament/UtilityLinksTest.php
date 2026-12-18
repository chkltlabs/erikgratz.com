<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Widgets\UtilityLinks;
use App\Models\User;
use App\Services\Dashboard\UtilityLinkStatus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Livewire\Livewire;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class UtilityLinksTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::forget(UtilityLinkStatus::CACHE_KEY);
        $this->actingAs(User::factory()->create());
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
            'https://paper.erikgratz.com/up' => Http::response('<html>Application up</html>', 200),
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
    }

    #[Test]
    public function it_marks_failed_checks_down_and_keeps_telescope_unbadged(): void
    {
        $this->fakeHttp([
            'https://paper.erikgratz.com/up' => Http::response('nope', 500),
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
        $this->assertSame('Paper is down', $links['paper']['tooltip']);
    }

    #[Test]
    public function it_warns_when_brain_upstream_or_horizon_is_degraded(): void
    {
        $this->fakeHttp([
            'https://paper.erikgratz.com/up' => Http::response('up', 200),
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
            'https://paper.erikgratz.com/up' => Http::response('up', 302),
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
            'https://paper.erikgratz.com/up' => Http::response('up', 200),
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
            'https://paper.erikgratz.com/up' => Http::response('up', 200),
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
