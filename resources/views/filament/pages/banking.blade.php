@use('App\Filament\Pages\Dashboard')
@use('App\Filament\Resources\SimpleFin\SimpleFinTransactionResource')
@use('App\Filament\Resources\AccountResource')
@php
    $usd = fn ($value) => $value === null ? '—' : (($value < 0 ? '−' : '').'$'.number_format(abs($value), 2));
@endphp
<x-filament-panels::page>
    <div class="eg-dashboard eg-banking">
        <nav class="eg-sections" aria-label="Banking">
            <a href="#sources" aria-current="page">Sources</a>
            <a href="#mapping">Balances <span>{{ $feeds->count() }}</span></a>
            <a href="#matches">Card payments <span>{{ $pairs->count() }}</span></a>
            <a href="{{ SimpleFinTransactionResource::getUrl() }}">Transactions →</a>
            <a href="{{ Dashboard::getUrl(['view' => 'review']) }}#transactions">Inbox →</a>
        </nav>

        @error('banking')
            <div class="eg-panel eg-empty eg-red" role="alert">{{ $message }}</div>
        @enderror

        <div class="eg-grid" id="sources">
            <section class="eg-panel">
                <header class="eg-head">
                    <h2>Bank connections</h2>
                    <span class="eg-badge">{{ $banks ? ($environment === 'production' ? 'Read only' : 'Sandbox') : 'Off' }}</span>
                </header>
                @if(session()->has('banking.link'))
                    <div class="eg-bank-block">
                        <b>Back from your bank?</b>
                        <p>Finish to verify the sign-in and fetch your accounts. Cancel if you did not authorize it.</p>
                        <div class="eg-bank-actions">
                            <x-filament::button wire:click="finishLink">Finish connection</x-filament::button>
                            <x-filament::button color="gray" wire:click="cancelLink">Cancel</x-filament::button>
                        </div>
                    </div>
                @endif
                @forelse(collect($banks)->merge($connections->keys())->unique() as $bank)
                    @php($connection = $connections->get($bank))
                    <div class="eg-bank-block">
                        <div class="eg-bank-line">
                            <b>{{ $bank }}</b>
                            @if($connection && $connection->status !== 'disconnected')
                                <span @class(['eg-red' => in_array($connection->status, ['reauthorize','retry','revoking'])])>
                                    {{ match($connection->status) {
                                        'reauthorize' => 'Sign in again', 'retry' => 'Sync incomplete', 'revoking' => 'Stopped · removal pending',
                                        default => !in_array($bank, $banks) ? 'Paused' : ($connection->last_synced_at?->diffForHumans() ?? 'Ready'),
                                    } }}
                                </span>
                            @else
                                <x-filament::button color="gray" size="sm" wire:click="startLink('{{ $bank }}')"
                                    wire:confirm="Choose only {{ $bank }}. Sign in on the bank’s own website or app. Cancel if Plaid asks for a bank password.">Connect</x-filament::button>
                            @endif
                        </div>
                        @if($connection && $connection->status !== 'disconnected')
                            <div class="eg-bank-actions">
                                @if(in_array($bank, $banks) && $connection->status !== 'revoking')
                                    @if($connection->status === 'reauthorize')
                                        <x-filament::button size="sm" wire:click="startLink('{{ $bank }}')">Reauthorize</x-filament::button>
                                    @else
                                        <x-filament::button size="sm" color="gray" wire:click="syncBank({{ $connection->id }})">Sync now</x-filament::button>
                                    @endif
                                @endif
                                <x-filament::button size="sm" color="danger" outlined wire:click="disconnect({{ $connection->id }})"
                                    wire:confirm="Stop sync and remove Plaid access? Imported history and the last dashboard amounts will remain.">
                                    {{ $connection->status === 'revoking' ? 'Retry removal' : 'Disconnect' }}
                                </x-filament::button>
                            </div>
                            <small>Last successful check · {{ $connection->last_synced_at ? $connection->last_synced_at->format('M j, Y · H:i').' UTC' : 'Never' }}</small>
                        @endif
                    </div>
                @empty
                    <div class="eg-bank-block">
                        <x-heroicon-o-shield-check class="eg-icon"/>
                        <h2>Start with a statement</h2>
                        <p>Imports work without linking a bank. To enable Plaid, configure the server keys and select approved institutions in PLAID_BANKS.</p>
                    </div>
                @endforelse
                <div class="eg-bank-block">
                    <b>Wright-Patt · Files only</b>
                    <p>Export from My Accounts → Account History. Choose Quicken for a dated balance when available.</p>
                    @if($banks)
                        <p>Sign in only at your bank. Cancel any password prompt on Plaid. Checks run every six hours and balances may be cached.</p>
                    @endif
                </div>
            </section>

            <section class="eg-panel">
                <header class="eg-head"><h2>Import a statement</h2><span class="eg-badge">USD</span></header>
                @if($targets['account']->isEmpty() && $targets['card']->isEmpty())
                    <div class="eg-bank-block"><a class="eg-link" href="{{ AccountResource::getUrl() }}">Add your first USD account →</a></div>
                @else
                    <form class="eg-bank-block eg-bank-form" wire:submit="previewFile">
                        <label for="destination">Destination</label>
                        <x-filament::input.wrapper>
                            <x-filament::input.select id="destination" wire:model.live="destination">
                                <option value="">Choose account or card</option>
                                @foreach($targets as $kind => $options)
                                    <optgroup label="{{ $kind === 'card' ? 'Cards' : 'Accounts' }}">
                                        @foreach($options as $key => $label)
                                            <option value="{{ $key }}">{{ $label }}</option>
                                        @endforeach
                                    </optgroup>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                        @error('destination')<small role="alert">{{ $message }}</small>@enderror
                        <label class="eg-file-drop">
                            <input type="file" wire:model="statement" accept=".csv,.qfx,.ofx,.qbo" aria-label="Statement file"/>
                            <x-heroicon-o-arrow-up-tray class="eg-icon"/>
                            <b wire:loading.remove wire:target="statement">{{ $statement ? 'File selected · Drop to replace' : 'Drop a file or browse' }}</b>
                            <b wire:loading wire:target="statement">Uploading…</b>
                            <small>CSV, QFX, OFX or QBO · 2 MB max</small>
                        </label>
                        @error('statement')<small role="alert">{{ $message }}</small>@enderror
                        <label><x-filament::input.checkbox wire:model.live="reverse"/> Reverse signs for CSVs with positive purchases</label>
                        <p>Save Excel files as CSV. Use one export format per account. A CSV without a dated balance keeps your current dashboard value.</p>
                        <div class="eg-bank-actions">
                            <x-filament::button type="submit" color="gray" wire:loading.attr="disabled">Preview file</x-filament::button>
                            @if($statement)<x-filament::button color="gray" wire:click="discard">Discard</x-filament::button>@endif
                        </div>
                    </form>
                @endif
                @if($preview)
                    <div class="eg-bank-block">
                        <b>{{ $preview['name'] }} · {{ $preview['new'] }} new · {{ $preview['skipped'] }} skipped</b>
                        @foreach($preview['sample'] as $row)
                            <div class="eg-bank-line"><small>{{ $row['posted'] }} · {{ $row['description'] }}</small><b data-money>{{ $usd($row['amount']) }}</b></div>
                        @endforeach
                        @if($preview['balance'] !== null)
                            <p>Statement balance · {{ $preview['as_of'] }} <b data-money>{{ $usd($preview['balance']) }}</b></p>
                        @endif
                        <div class="eg-bank-actions"><x-filament::button wire:click="importFile">Confirm import</x-filament::button></div>
                    </div>
                @endif
            </section>
        </div>

        <section class="eg-panel" id="mapping">
            <div class="eg-head"><h2>Balance sources</h2><a class="eg-link" href="{{ Dashboard::getUrl(['view'=>'balances']) }}">Dashboard →</a></div>
            <div class="eg-bank-block">
                <p>Compare the numbers first. Turning on dashboard updates replaces the saved balance now and on future syncs. Turning them off keeps the last amount. Card debt is shown as positive.</p>
            </div>
            @forelse($feeds as $feed)
                <div class="eg-bank-block eg-feed" wire:key="feed-{{ $feed->id }}">
                    <div>
                        <b>{{ $feed->name }}</b>
                        <small>{{ $feed->connection?->institution ?? 'File' }} · @if($feed->source === 'plaid'){{ $feed->available_for_sync ? 'Checked' : 'Inactive' }} @endif{{ $feed->balance_date?->format('M j, Y') ?? 'No balance supplied' }}</small>
                        @if($feed->kind === 'card' && ($feed->source === 'file' || $feed->connection?->institution === 'Capital One'))
                            <small>Keep pending charges up to date manually.</small>
                        @endif
                    </div>
                    <div>
                        <small>Bank / dashboard</small>
                        <b data-money>{{ $usd($feed->balance) }} / {{ $usd($feed->associated?->balance) }}</b>
                        @if($feed->available_balance !== null)<small data-money>{{ $usd($feed->available_balance) }} available</small>@endif
                    </div>
                    <div>
                        @if($feed->source === 'plaid')
                            <x-filament::input.wrapper>
                                <x-filament::input.select wire:model="mapping.{{ $feed->id }}" aria-label="Map {{ $feed->name }}">
                                    <option value="">Unlinked</option>
                                    @foreach($targets[$feed->kind] as $key => $label)
                                        <option value="{{ $key }}">{{ $label }}</option>
                                    @endforeach
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        @endif
                        <label><x-filament::input.checkbox wire:model="publish.{{ $feed->id }}" :disabled="$feed->balance === null || ($feed->source === 'plaid' && (! $feed->available_for_sync || $feed->connection?->environment !== 'production'))"/> Update dashboard</label>
                    </div>
                    <x-filament::button size="sm" color="gray" wire:click="mapFeed('{{ $feed->id }}')" wire:confirm="Save this mapping? If updates are enabled the bank balance will replace your dashboard balance.">Save</x-filament::button>
                </div>
            @empty
                <p class="eg-empty">Your first import or sync will appear here. Dashboard balances stay manual until you opt in.</p>
            @endforelse
        </section>

        <div class="eg-grid">
            <section class="eg-panel" id="matches">
                <div class="eg-head"><h2>Possible card payments</h2><span class="eg-badge">{{ $pairs->count() }}</span></div>
                <div class="eg-bank-block"><p>Match a withdrawal to a card credit within five days. Both stay in your history and drop out of spending and income.</p></div>
                @forelse($pairs as [$debit, $credit])
                    <div class="eg-bank-block">
                        @foreach([$debit, $credit] as $row)
                            <div class="eg-bank-line"><span>{{ $row->account->name }}<small>{{ $row->posted->format('M j') }} · {{ $row->description }}</small></span><b data-money>{{ $usd($row->amount) }}</b></div>
                        @endforeach
                        <div class="eg-bank-actions"><x-filament::button color="gray" size="sm" wire:click="pair('{{ $debit->id }}','{{ $credit->id }}')">Match payment</x-filament::button></div>
                    </div>
                @empty
                    <p class="eg-empty">No unmatched pairs in the last 120 days.</p>
                @endforelse
                @foreach($matched as $row)
                    <div class="eg-bank-block eg-bank-line">
                        <span>Matched · {{ $row->posted->format('M j') }} <b data-money>{{ $usd($row->amount) }}</b></span>
                        <x-filament::button size="sm" color="gray" wire:click="undoPair('{{ $row->transfer_pair }}')">Undo</x-filament::button>
                    </div>
                @endforeach
            </section>
            <section class="eg-panel">
                <div class="eg-head"><h2>Posted outflows</h2><span class="eg-badge">30 days</span></div>
                <div class="eg-bank-block">
                    <strong data-money>{{ $usd($spending) }}</strong>
                    <p>Previous 30 days · <span data-money>{{ $usd($previous) }}</span></p>
                    <p>Includes unmatched payments. Excludes pending charges and matched transfers.</p>
                </div>
                <div class="eg-bank-block">
                    <b>Possible recurring charges</b>
                    <small>Same payee and amount in at least three months</small>
                    @forelse($recurring as $row)
                        <div class="eg-bank-line"><span>{{ $row->payee ?: $row->description }}</span><b data-money>{{ $usd(-$row->amount) }}</b></div>
                    @empty
                        <p>No repeating charges found yet.</p>
                    @endforelse
                </div>
            </section>
        </div>
    </div>
</x-filament-panels::page>
