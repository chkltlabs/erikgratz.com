<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Widgets\PastStatsChart;
use App\Models\Account;
use App\Models\Card;
use App\Models\LoyaltyMembership;
use App\Models\StateDump;
use App\Models\User;
use App\Services\Dashboard\DumpChartData;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;
use TypeError;

class PastStatsChartTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setDate(2026, 5, 15)->setTime(12, 0));
        Cache::forget(DumpChartData::PAST_STATS_CACHE);
    }

    protected function tearDown(): void
    {
        Cache::forget(DumpChartData::PAST_STATS_CACHE);

        parent::tearDown();
    }

    #[Test]
    public function it_loads_with_the_page_and_appends_live_totals_to_todays_dump(): void
    {
        $this->assertSame('on-load', PastStatsChart::getDefaultProperties()['lazy']);
        $this->assertContains(PastStatsChart::class, filament()->getPanel('admin')->getWidgets());

        $this->actingAs(User::factory()->create());
        $card = Card::factory()->create(['balance' => 250, 'pending' => 50, 'points_balance' => 1600]);
        $account = Account::factory()->create(['balance' => 1250, 'currency' => 'USD']);
        LoyaltyMembership::factory()->for($card, 'conferredByCard')->create(['points_balance' => 400]);
        $dump = StateDump::factory()->create([
            'created_at' => now()->startOfDay(),
            'data' => [
                Card::class => [[
                    'id' => $card->id,
                    'balance' => 200,
                    'pending' => 40,
                    'points_balance' => 1500,
                ]],
                Account::class => [[
                    'id' => $account->id,
                    'balance' => 800,
                    'currency' => 'USD',
                ]],
                'exchange_rates' => [
                    'multipliers' => ['USD' => 1],
                ],
            ],
        ]);

        $widget = Livewire::test(PastStatsChart::class)
            ->assertSuccessful()
            ->assertSet('filter', '6m')
            ->assertSeeInOrder(['1 Month', '3 Months', '6 Months', '1 Year', 'YTD', 'All Time'])
            ->assertSee('Change since May 15, 2026')
            ->assertSee('+69.6% / +$390')
            ->assertSee('+25% / +$60')
            ->assertSee('+56.3% / +$450')
            ->assertSee('+33.3% / +500 pts');

        $options = (new ReflectionMethod(PastStatsChart::class, 'getOptions'))
            ->invoke($widget->instance());

        $this->assertSame('line', $options['chart']['type']);
        $this->assertSame(
            ['Net Worth', 'CC Debt', 'Cash Position', 'Points Balance'],
            array_column($options['series'], 'name'),
        );
        $this->assertSame(
            [560.0, 240.0, 800.0, 1500.0],
            array_map(
                fn (array $series): float => (float) $series['data'][0]['y'],
                $options['series'],
            ),
        );
        $this->assertSame(
            $dump->created_at->getTimestamp(),
            $options['series'][0]['data'][0]['x']->getTimestamp(),
        );
        $this->assertSame(
            [950.0, 300.0, 1250.0, 2000.0],
            array_map(fn (array $series): float => $series['data'][1]['y'], $options['series']),
        );
        $this->assertSame(now()->timestamp, $options['series'][0]['data'][1]['x']->timestamp);
        $this->assertDatabaseCount('state_dumps', 1);
    }

    #[Test]
    public function presets_select_history_from_the_inclusive_calendar_cutoff(): void
    {
        $this->travelTo(now()->setDate(2026, 8, 31));
        $this->actingAs(User::factory()->create());
        $periods = [
            'all' => '2024-01-01',
            '1y' => '2025-08-31',
            'ytd' => '2026-01-01',
            '6m' => '2026-02-28',
            '3m' => '2026-05-31',
            '1m' => '2026-07-31',
        ];

        foreach ($periods as $day) {
            StateDump::factory()->create(['created_at' => $day.' 00:00:00', 'data' => []]);
        }
        StateDump::factory()->create(['created_at' => '2026-09-01 00:00:00', 'data' => []]);

        $widget = Livewire::test(PastStatsChart::class);
        $chartOptions = new ReflectionMethod(PastStatsChart::class, 'getOptions');
        $remaining = count($periods) + 1;
        foreach ($periods as $period => $day) {
            $widget->call('selectPeriod', $period)->assertSet('filter', $period)->assertDispatched('updateOptions');
            $series = $chartOptions->invoke($widget->instance())['series'][0]['data'];

            $this->assertSame($day, $series[0]['x']->toDateString());
            $this->assertSame(now()->timestamp, end($series)['x']->timestamp);
            $this->assertCount($remaining--, $series);
        }

        $widget->call('selectPeriod', 'weekly')->assertSet('filter', '1m')->assertNotDispatched('updateOptions');
    }

    #[Test]
    public function it_measures_changes_from_negative_and_zero_baselines_and_reads_fresh_live_values(): void
    {
        $this->actingAs(User::factory()->create());
        $card = Card::factory()->create(['balance' => 100, 'pending' => 0, 'points_balance' => 0]);
        $account = Account::factory()->create(['balance' => 0, 'currency' => 'USD']);
        StateDump::factory()->create([
            'created_at' => '2026-05-01 00:00:00',
            'data' => [Card::class => [['id' => $card->id, 'balance' => 100]]],
        ]);
        $widget = Livewire::test(PastStatsChart::class);

        $account->update(['balance' => 50]);
        $widget->call('selectPeriod', '1m')
            ->assertSee('+50% / +$50')
            ->assertSee('N/A / +$50')
            ->assertSee('N/A / 0 pts');

        $account->update(['balance' => -50]);
        $widget->call('selectPeriod', '3m')
            ->assertSee('-50% / -$50')
            ->assertSee('N/A / -$50');
    }

    #[Test]
    public function it_shows_the_live_point_without_a_delta_when_no_earlier_dump_is_in_range(): void
    {
        $this->actingAs(User::factory()->create());
        StateDump::factory()->create(['created_at' => '2026-03-01 00:00:00', 'data' => []]);
        StateDump::factory()->create(['created_at' => now(), 'data' => []]);

        $widget = Livewire::test(PastStatsChart::class)->call('selectPeriod', '1m')
            ->assertSee('No saved baseline in this period');

        $options = (new ReflectionMethod(PastStatsChart::class, 'getOptions'))->invoke($widget->instance());
        foreach ($options['series'] as $series) {
            $this->assertCount(1, $series['data']);
            $this->assertSame(now()->timestamp, $series['data'][0]['x']->timestamp);
        }
    }

    #[Test]
    public function flip_to_xy_rounds_values_and_keeps_a_list(): void
    {
        $points = PastStatsChart::flipToXY([
            '2026-05-01 00:00:00' => 10.6,
            '2026-05-02 00:00:00' => 20.2,
        ]);

        $this->assertSame([11.0, 20.0], array_column($points, 'y'));
        $this->assertSame('2026-05-01', $points[0]['x']->toDateString());
        $this->assertTrue(array_is_list($points));
    }

    #[Test]
    public function schema_stubs_are_callable(): void
    {
        $widget = app(PastStatsChart::class);
        $thrown = 0;

        foreach ([
            fn () => $widget->getOldSchemaState('unused'),
            fn () => $widget->getSchema('unused'),
            fn () => $widget->getDefaultTestingSchemaName(),
        ] as $call) {
            try {
                $call();
            } catch (TypeError) {
                $thrown++;
            }
        }

        $this->assertSame(3, $thrown);

        $this->assertNull($widget->currentlyValidatingSchema(null));
        $this->assertNull($widget->currentlyValidatingSchema($this->createMock(Schema::class)));
    }
}
