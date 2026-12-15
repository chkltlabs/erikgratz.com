<?php

namespace App\Filament\Widgets;

use App\Filament\Concerns\LoadsOnPageLoad;
use App\Models\Collections\StateDumpCollection;
use App\Services\Dashboard\DumpChartData;
use Carbon\Carbon;
use Filament\Schemas\Schema;
use Illuminate\Support\Number;
use Leandrocfe\FilamentApexCharts\Widgets\ApexChartWidget;
use Livewire\Attributes\Locked;

/**
 * Uses Apex Charts: https://apexcharts.com/docs/
 * And this filament plugin: https://filamentphp.com/plugins/leandrocfe-apex-charts
 */
class PastStatsChart extends ApexChartWidget
{
    use LoadsOnPageLoad;

    /**
     * Chart Id
     */
    protected static ?string $chartId = 'PastStatsChart';

    /**
     * Widget Title
     */
    protected static ?string $heading = 'Past Stats';

    protected string $view = 'filament.widgets.past-stats-chart';

    protected int|string|array $columnSpan = 4;

    protected ?string $pollingInterval = null;

    #[Locked]
    public ?string $filter = '6m';

    private ?array $periodStats = null;

    protected const PERIODS = [
        '1m' => '1 Month',
        '3m' => '3 Months',
        '6m' => '6 Months',
        '1y' => '1 Year',
        'ytd' => 'YTD',
        'all' => 'All Time',
    ];

    public function selectPeriod(string $period): void
    {
        if (! array_key_exists($period, self::PERIODS)) {
            return;
        }

        $this->filter = $period;
        $this->periodStats = null;
        $this->updatedFilter();
    }

    protected function getOptions(): array
    {
        $stats = $this->getPeriodStats();

        return [
            'chart' => [
                'type' => 'line',
                'zoom' => [
                    'enabled' => false,
                ],
            ],
            'colors' => array_column($stats, 'color'),
            'series' => array_map(fn (array $stat): array => [
                'name' => $stat['name'],
                'data' => $stat['data'],
            ], $stats),
            'markers' => [
                'discrete' => array_map(fn (int $index, array $stat): array => [
                    'seriesIndex' => $index,
                    'dataPointIndex' => array_key_last($stat['data']),
                    'fillColor' => $stat['color'],
                    'strokeColor' => $stat['color'],
                    'size' => 5,
                ], array_keys($stats), $stats),
            ],
            'xaxis' => [
                'type' => 'datetime',
                'labels' => [
                    'style' => [
                        'fontFamily' => 'inherit',
                    ],
                ],
            ],
            'yaxis' => [
                [
                    'title' => [
                        'text' => 'USD',
                        'style' => [
                            'color' => $stats[2]['color'],
                        ],
                    ],
                    'seriesName' => ['Cash Position', 'CC Debt', 'Net Worth'],
                    'labels' => [
                        'style' => [
                            'fontFamily' => 'inherit',
                        ],
                    ],
                ],
                [
                    'opposite' => true,
                    'seriesName' => 'Points Balance',
                    'title' => [
                        'text' => 'Points Balance',
                        'style' => [
                            'color' => $stats[3]['color'],
                        ],
                    ],
                    'labels' => [
                        'style' => [
                            'fontFamily' => 'inherit',
                        ],
                    ],
                ],
            ],
            'stroke' => [
                'curve' => 'smooth',
            ],
        ];
    }

    protected function getPeriodDeltas(): array
    {
        $stats = $this->getPeriodStats();

        return [
            'since' => $stats[0]['since']?->format('M j, Y'),
            'metrics' => array_map(function (array $stat): array {
                $baseline = $stat['baseline'];
                $delta = $baseline === null ? null : round($stat['current'] - $baseline, 2);
                $percent = $delta === null || $baseline == 0.0 ? null : round($delta / abs($baseline) * 100, 1);

                return [
                    'name' => $stat['name'],
                    'color' => $stat['color'],
                    'percent' => $percent === null ? 'N/A' : self::sign($percent).Number::percentage(abs($percent), maxPrecision: 1),
                    'amount' => $delta === null ? 'N/A' : self::sign($delta).($stat['currency'] ? '$' : '')
                        .Number::format(abs($delta), maxPrecision: 2).($stat['currency'] ? '' : ' pts'),
                ];
            }, $stats),
        ];
    }

    private static function sign(float $value): string
    {
        return match (true) {
            $value > 0 => '+',
            $value < 0 => '-',
            default => '',
        };
    }

    private function getPeriodStats(): array
    {
        if ($this->periodStats !== null) {
            return $this->periodStats;
        }

        $now = now();
        $start = match ($this->filter) {
            '1m' => $now->copy()->subMonthNoOverflow()->startOfDay(),
            '3m' => $now->copy()->subMonthsNoOverflow(3)->startOfDay(),
            '1y' => $now->copy()->subYearNoOverflow()->startOfDay(),
            'ytd' => $now->copy()->startOfYear(),
            'all' => null,
            default => $now->copy()->subMonthsNoOverflow(6)->startOfDay(),
        };
        [$netWorth, $cardBalances, $cardPending, $cash, $points] = DumpChartData::pastStats();
        $current = DumpChartData::currentStats();

        $metrics = [
            ['name' => 'Net Worth', 'color' => '#56f5ec', 'currency' => true, 'history' => $netWorth, 'current' => $current['netWorth']],
            ['name' => 'CC Debt', 'color' => '#f55656', 'currency' => true, 'history' => StateDumpCollection::combineArrs($cardBalances, $cardPending), 'current' => $current['cardBalance'] + $current['cardPending']],
            ['name' => 'Cash Position', 'color' => '#56f570', 'currency' => true, 'history' => $cash, 'current' => $current['cash']],
            ['name' => 'Points Balance', 'color' => '#565ff5', 'currency' => false, 'history' => $points, 'current' => $current['points']],
        ];

        return $this->periodStats = array_map(function (array $metric) use ($start, $now): array {
            $history = array_filter(
                $metric['history'],
                fn (int $timestamp): bool => $timestamp < $now->timestamp && ($start === null || $timestamp >= $start->timestamp),
                ARRAY_FILTER_USE_KEY,
            );
            $first = array_key_first($history);
            unset($metric['history']);

            return [
                ...$metric,
                'since' => $first === null ? null : Carbon::createFromTimestamp($first, $now->tz),
                'baseline' => $first === null ? null : $history[$first],
                'data' => self::flipToXY($history + [$now->timestamp => $metric['current']]),
            ];
        }, $metrics);
    }

    public static function flipToXY(array $arr): array
    {
        $arr = collect($arr)->map(fn ($val, $key) => [
            'x' => Carbon::parse($key),
            'y' => round($val, 0),
        ])->toArray();

        return array_values($arr);
    }

    public function getOldSchemaState(string $statePath): mixed
    {
        // TODO: Implement getOldSchemaState() method.
    }

    public function getSchema(string $name): ?Schema
    {
        // TODO: Implement getSchema() method.
    }

    public function currentlyValidatingSchema(?Schema $schema): void
    {
        // TODO: Implement currentlyValidatingSchema() method.
    }

    public function getDefaultTestingSchemaName(): ?string
    {
        // TODO: Implement getDefaultTestingSchemaName() method.
    }
}
