@use('App\Filament\Pages\Dashboard')
@use('App\Filament\Pages\BookTravel')
@use('App\Filament\Resources\CardBenefits\CardBenefitResource')
@use('App\Filament\Resources\Contacts\ContactResource')
@use('App\Filament\Resources\ActivityResource')
@use('App\Filament\Pages\Banking')
@php
    $link = fn ($key) => Dashboard::getUrl($key === 'today' ? [] : ['view' => $key]);
    $usd = fn ($amount) => ($amount < 0 ? '−' : '').'$'.number_format(abs($amount), 2);
@endphp
<x-filament-panels::page>
    <div class="eg-dashboard">
        <nav class="eg-sections" aria-label="Dashboard">
            @foreach($sections as $key => $label)
                <a href="{{ $link($key) }}" @if($active === $key) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
            <time datetime="{{ today()->toDateString() }}">{{ today()->format('l, M j') }}</time>
        </nav>

        @if($active === 'today')
            @php($tasks = (int) $due->isNotEmpty() + (int) $credits->isNotEmpty() + (int) ($suggestions + $unassigned > 0) + (int) ($unread > 0))
            <div class="eg-grid">
                <section class="eg-panel">
                    <div class="eg-head"><h2>Needs attention</h2><span class="eg-badge">{{ trans_choice('{0} All clear|{1} 1 task|[2,*] :count tasks', $tasks) }}</span></div>
                    @if($due->isNotEmpty())
                        <a class="eg-task" href="{{ $link('flow') }}#payments">
                            <x-heroicon-o-credit-card class="eg-icon eg-red"/>
                            <span><b>Verify {{ $due->count() }} {{ Str::plural('payment', $due->count()) }}</b>
                            <small>{{ $due->first()->spend?->name }} · Due {{ $due->first()->scheduledDate()->format('M j') }} · <span data-money>{{ $usd($due->first()->amountInUsd()) }}</span></small></span>
                            <x-heroicon-o-chevron-right/>
                        </a>
                    @endif
                    @if($credits->isNotEmpty())
                        <a class="eg-task" href="{{ $link('travel') }}#credits">
                            <x-heroicon-o-ticket class="eg-icon eg-gold"/>
                            <span><b>Check {{ $credits->count() }} {{ Str::plural('benefit', $credits->count()) }}</b><small>{{ $credits->first()->benefit }} · <span data-money>{{ $credits->first()->formattedRemaining() }}</span> · Resets {{ $credits->first()->next_refresh_at->format('M j') }}</small></span>
                            <x-heroicon-o-chevron-right/>
                        </a>
                    @endif
                    @if($suggestions + $unassigned > 0)
                        <a class="eg-task" href="{{ $link('review') }}#transactions">
                            <x-heroicon-o-arrows-right-left class="eg-icon"/>
                            <span><b>Review {{ $suggestions + $unassigned }} bank {{ Str::plural('transaction', $suggestions + $unassigned) }}</b><small>{{ $suggestions }} suggested · {{ $unassigned }} uncategorized</small></span>
                            <x-heroicon-o-chevron-right/>
                        </a>
                    @endif
                    @if($unread)
                        <a class="eg-task" href="{{ $link('review') }}">
                            <x-heroicon-o-envelope class="eg-icon eg-blue"/>
                            <span><b>Read {{ $unread }} new {{ Str::plural('inquiry', $unread) }}</b><small>Website · Contact requests</small></span>
                            <x-heroicon-o-chevron-right/>
                        </a>
                    @endif
                    @if(! $tasks)
                        <div class="eg-empty"><x-heroicon-o-check-circle class="eg-icon eg-green"/><b>You’re caught up.</b><p>No payments to verify, upcoming resets or inbox items.</p></div>
                    @endif
                </section>
                <section class="eg-panel eg-outlook">
                    <svg viewBox="0 0 220 140" aria-hidden="true" class="eg-orbits">
                        <g transform="rotate(-32 130 44)" fill="none" stroke="currentColor">
                            @foreach([36,66,96,126] as $radius)
                                <ellipse cx="145" cy="50" rx="{{ $radius }}" ry="{{ $radius * .55 }}"/>
                            @endforeach
                            <circle cx="79" cy="50" r="4" fill="currentColor"/>
                        </g>
                        <path d="M170 8q0 24 22 24q-22 0-22 24q0-24-22-24q22 0 22-24" fill="currentColor"/>
                    </svg>
                    <h2>{{ today()->format('F') }} outlook</h2>
                    <strong data-money @class(['eg-red' => $month['potential'] < 0])>{{ $usd($month['potential']) }}</strong>
                    <p>Projected cash left after cards and loans</p>
                    <div class="eg-bar" aria-hidden="true" data-money>
                        @foreach(['cards', 'loans', 'potential'] as $field)
                            <i style="flex: {{ max(0, $month[$field]) }}"></i>
                        @endforeach
                    </div>
                    @foreach(['Checking + expected income' => $month['checking'] + $month['income'], 'Cards due' => -$month['cards'], 'Loan payments' => -$month['loans'], 'Remaining' => $month['potential']] as $label => $value)
                        <div class="eg-value"><span>{{ $label }}</span><b data-money>{{ $usd($value) }}</b></div>
                    @endforeach
                    <a class="eg-link" href="{{ $link('flow') }}">See three-month forecast →</a>
                </section>
            </div>
        @elseif($active === 'flow')
            <section class="eg-panel">
                <div class="eg-head"><div><h2>Three-month forecast</h2>
                    <p>Checking includes Erik’s accounts. Before the 15th, this month includes half the household’s monthly pay. Later months start with full pay. Each month includes unpaid one-time income on its scheduled date.</p></div>
                </div>
                <div class="eg-scroll">
                    <table class="eg-ledger">
                        <thead><tr><th scope="col">USD</th>@foreach($forecast as $key => $values)<th scope="col">{{ $key }}</th>@endforeach</tr></thead>
                        <tbody>
                            @foreach(['checking' => 'Checking', 'income' => 'Expected income', 'cards' => 'Cards due', 'loans' => 'Loan payments', 'planned' => 'Other planned', 'potential' => 'Remaining'] as $field => $label)
                                <tr><th scope="row">{{ $label }}</th>
                                    @foreach($forecast as $values)
                                        <td data-money>{{ $values[$field] === null ? '—' : $usd($values[$field] * (in_array($field, ['cards','loans','planned']) ? -1 : 1)) }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @foreach($forecast as $key => $values)
                    @if($values['income_items'])
                        <details class="eg-fold"><summary>{{ $key }} · One-time income</summary>
                            @foreach($values['income_items'] as $item)
                                <div class="eg-value"><span>{{ $item['name'] }}</span><b data-money>{{ $usd($item['amount']) }}</b></div>
                            @endforeach
                        </details>
                    @endif
                    @if($values['planned_items'])
                        <details class="eg-fold"><summary>{{ $key }} · {{ count($values['planned_items']) }} planned {{ Str::plural('item', count($values['planned_items'])) }}</summary>
                            @foreach($values['planned_items'] as $item)
                                <div class="eg-value"><span>{{ $item['name'] }}</span><b data-money>{{ $usd(-$item['amount']) }}</b></div>
                            @endforeach
                        </details>
                    @endif
                @endforeach
            </section>
            <section class="eg-panel eg-whatif" x-data="{ reserve: 0, extra: 0 }">
                <div><h2>What if?</h2><p>{{ today()->format('F') }} only · Changes stay here</p></div>
                <label>Keep in reserve ($)<input type="number" step="0.01" min="0" x-model.number="reserve" data-money></label>
                <label>Extra spending ($)<input type="number" step="0.01" min="0" x-model.number="extra" data-money></label>
                <div>Estimated buffer<output data-money aria-live="polite" x-text="({{ (float) $month['potential'] }} - Math.max(0, reserve) - Math.max(0, extra)).toLocaleString('en-US', {style:'currency',currency:'USD'})"></output></div>
            </section>
            <p id="payments">Card projections follow statement cycles and assume past card dues were met. Check unconfirmed expenses separately before spending.</p>
        @elseif($active === 'travel')
            <div class="eg-grid">
                <section class="eg-panel" id="credits">
                    <div class="eg-head"><div><h2>Benefit resets</h2><p>Next 90 days · Matched to upcoming locations</p></div><a class="eg-link" href="{{ CardBenefitResource::getUrl() }}">All benefits →</a></div>
                    @forelse($credits as $credit)
                        <a class="eg-task" href="{{ CardBenefitResource::getUrl('index', ['search' => $credit->benefit]) }}">
                            <time>{{ $credit->next_refresh_at->format('M j') }}</time>
                            <span><b>{{ $credit->benefit }}</b><small>{{ $credit->card?->name ?? $credit->loyaltyMembership?->program?->name }}</small></span>
                            <b data-money>{{ $credit->formattedRemaining() }}</b>
                        </a>
                    @empty
                        <p class="eg-fold">No tracked benefits resetting soon for this itinerary.</p>
                    @endforelse
                </section>
                <section class="eg-panel">
                    <div class="eg-head"><div><h2>On the itinerary</h2><a class="eg-link" href="{{ ActivityResource::getUrl() }}">Map and timeline →</a></div><a class="eg-badge" href="{{ BookTravel::getUrl() }}">Compare bookings</a></div>
                    @forelse($activities as $activity)
                        <div class="eg-task">
                            <x-heroicon-o-map-pin class="eg-icon"/>
                            <span><b><a href="{{ ActivityResource::getUrl('edit', ['record' => $activity]) }}">{{ $activity->name }}</a></b><small>{{ $activity->start_date?->format('M j') }} – {{ $activity->end_date->format('M j') }} · {{ $activity->location_name }}</small></span>
                            <a class="eg-link" href="{{ BookTravel::getUrl(['activity_id' => $activity->id]) }}">Compare →</a>
                        </div>
                    @empty
                        <p class="eg-fold">No upcoming trips. <a class="eg-link" href="{{ ActivityResource::getUrl('create') }}">Plan a trip →</a></p>
                    @endforelse
                </section>
            </div>
        @elseif($active === 'review')
            <section class="eg-panel">
                <div class="eg-head"><h2>New inquiries</h2><a class="eg-link" href="{{ ContactResource::getUrl() }}">Manage requests →</a></div>
                @forelse($inquiries as $inquiry)
                    <a class="eg-task" href="{{ ContactResource::getUrl('index', ['tableAction' => 'view', 'tableActionRecord' => $inquiry->id]) }}">
                        <x-heroicon-o-envelope class="eg-icon eg-blue"/>
                        <span><b>{{ $inquiry->name }}</b><small>{{ Str::limit($inquiry->message, 100) }}</small></span>
                        <small>{{ $inquiry->created_at->diffForHumans() }}</small>
                    </a>
                @empty
                    <p class="eg-fold">No unread requests.</p>
                @endforelse
            </section>
            <h2 id="transactions">Bank transactions</h2>
        @else
            <div class="eg-metrics">
                @foreach(['netWorth' => 'Net worth', 'cash' => 'Cash', 'cardBalance' => 'Cards', 'cardPending' => 'Pending', 'points' => 'Points'] as $key => $label)
                    <div class="eg-panel"><p>{{ $label }}</p><b data-money>{{ $key === 'points' ? number_format($stats[$key]) : $usd($stats[$key]) }}</b></div>
                @endforeach
            </div>
        @endif
        @if(in_array($active, ['today','flow']))
            <a class="eg-freshness" href="{{ Banking::getUrl() }}">
                <x-heroicon-o-clock/> {{ $oldestBalance ? 'Oldest bank update · '.$oldestBalance->diffForHumans() : 'Manual balances' }} · Open banking →
            </a>
        @endif
    </div>
    {{ $this->content }}
</x-filament-panels::page>
