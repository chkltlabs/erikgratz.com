@php($deltas = $this->getPeriodDeltas())

<x-filament-widgets::widget class="fi-wi-chart filament-apex-charts-widget">
    <x-filament::section :heading="$this->getHeading()" class="filament-apex-charts-section">
        <div class="mb-4 flex flex-wrap gap-2" role="group" aria-label="Chart period">
            @foreach (static::PERIODS as $period => $label)
                <x-filament::button
                    :color="$filter === $period ? 'primary' : 'gray'"
                    :outlined="$filter !== $period"
                    :aria-pressed="$filter === $period ? 'true' : 'false'"
                    :loading-indicator="false"
                    size="sm"
                    wire:click="selectPeriod('{{ $period }}')"
                    wire:target="selectPeriod"
                >
                    {{ $label }}
                </x-filament::button>
            @endforeach
        </div>

        <div x-data="{ dropdownOpen: false }">
            <x-filament-apex-charts::chart
                :chart-id="$this->getChartId()"
                :chart-options="$this->getOptions()"
                :content-height="$this->getContentHeight()"
                :polling-interval="$this->getPollingInterval()"
                :loading-indicator="$this->getLoadingIndicator()"
                :dark-mode="$this->getDarkMode()"
                :defer-loading="$this->getDeferLoading()"
                :ready-to-load="$readyToLoad"
                :extra-js-options="$this->extraJsOptions()"
            />
        </div>

        <div class="mt-4 border-t border-gray-200 pt-4 dark:border-white/10" aria-live="polite">
            <p class="mb-2 text-sm text-gray-600 dark:text-gray-400">
                {{ $deltas['since'] ? 'Change since '.$deltas['since'] : 'No saved baseline in this period' }}
            </p>

            <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                @foreach ($deltas['metrics'] as $metric)
                    <div>
                        <dt class="flex items-center gap-2 text-sm text-gray-600 dark:text-gray-400">
                            <span class="size-2 shrink-0 rounded-full" style="background-color: {{ $metric['color'] }}" aria-hidden="true"></span>
                            {{ $metric['name'] }}
                        </dt>
                        <dd class="text-sm font-semibold tabular-nums text-gray-950 dark:text-white">
                            {{ $deltas['since'] ? $metric['percent'].' / '.$metric['amount'] : 'N/A' }}
                        </dd>
                    </div>
                @endforeach
            </dl>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
