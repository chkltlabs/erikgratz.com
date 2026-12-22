@use('App\Filament\Pages\Dashboard')
@use('App\Filament\Resources\Banking\BankTransactionResource')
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
            <a href="{{ BankTransactionResource::getUrl() }}">Transactions →</a>
            <a href="{{ Dashboard::getUrl(['view' => 'review']) }}#transactions">Inbox →</a>
        </nav>

        @error('banking')
            <div class="eg-panel eg-empty eg-red" role="alert">{{ $message }}</div>
        @enderror

        <div class="eg-grid" id="sources">
            <section class="eg-panel">
                <header class="eg-head">
                    <h2>Bank connections</h2>
                    <span class="eg-badge">{{ $configured ? ($environment === 'production' ? 'Read only' : 'Sandbox') : 'Off' }}</span>
                </header>
                @if(session()->has('banking.link'))
                    <div class="eg-bank-block" @if(request()->boolean('plaid_return')) wire:init="finishLink(true)" @endif>
                        <b wire:loading wire:target="finishLink" role="status">Finishing connection…</b>
                        <div wire:loading.remove wire:target="finishLink">
                            <b>Back from Plaid?</b>
                            <p>Finish to fetch the accounts you authorized. Cancel if you did not approve the connection.</p>
                            <div class="eg-bank-actions">
                                <x-filament::button wire:click="finishLink">{{ $errors->has('banking') ? 'Retry' : 'Finish connection' }}</x-filament::button>
                                <x-filament::button color="gray" wire:click="cancelLink">Cancel</x-filament::button>
                            </div>
                        </div>
                    </div>
                @elseif($configured)
                    <div class="eg-bank-block">
                        <b>Choose your bank or credit union in Plaid</b>
                        <p>Use your institution’s own sign-in when available. If Plaid asks for a bank password, check that your bank permits this method before continuing.</p>
                        <div class="eg-bank-actions">
                            <x-filament::button wire:click="startLink" icon="heroicon-o-plus">Connect with Plaid</x-filament::button>
                        </div>
                        <small>Use a separate connection for each login. Linking the same accounts twice can duplicate transactions.</small>
                    </div>
                    <form class="eg-bank-block eg-bank-form" wire:submit="checkCoverage">
                        <label for="institution-search">Check Plaid coverage without signing in</label>
                        <x-filament::input.wrapper>
                            <x-filament::input id="institution-search" wire:model="institutionSearch" placeholder="Bank or credit union name" maxlength="150" />
                        </x-filament::input.wrapper>
                        @error('institutionSearch')<small role="alert">{{ $message }}</small>@enderror
                        <div><x-filament::button type="submit" color="gray" size="sm">Check coverage</x-filament::button></div>
                        @if($coverage !== null)
                            <div aria-live="polite">
                                @forelse($coverage as $entry)
                                    <div class="eg-bank-line">
                                        <span><b>{{ $entry['name'] }}</b>
                                            <small>{{ $entry['transactions'] ? 'Transactions listed' : 'Transactions not listed' }} · {{ $entry['balance'] ? 'Balance listed' : 'Balance not listed' }}</small>
                                            <small>{{ match ($entry['oauth']) { true => 'Bank sign-in offered for some accounts', false => 'No bank-hosted sign-in listed', null => 'Sign-in method unknown' } }}</small>
                                        </span>
                                    </div>
                                @empty
                                    <p>No matches. Try a shorter name or check Plaid’s picker.</p>
                                @endforelse
                                <p>{{ $environment === 'sandbox' ? 'Sandbox results are for testing only.' : 'Availability depends on your account and the permissions your bank grants.' }}</p>
                            </div>
                        @endif
                    </form>
                @else
                    <div class="eg-bank-block">
                        <x-heroicon-o-shield-check class="eg-icon"/>
                        <h2>Start with a statement</h2>
                        <p>Imports work without linking a bank. To enable Plaid, configure the environment and keys on the server.</p>
                    </div>
                @endif
                @foreach($connections as $connection)
                    <div class="eg-bank-block" wire:key="bank-{{ $connection->id }}">
                        <div class="eg-bank-line">
                            <b>{{ $connection->institution }}</b>
                            <span @class(['eg-red' => in_array($connection->status, ['reauthorize','retry','revoking'])])>
                                {{ match($connection->status) {
                                    'reauthorize' => 'Sign in again', 'revoking' => 'Stopped · removal pending', 'disconnected' => 'Plaid access ended',
                                    'retry' => $connection->health_action === 'wait_for_data' ? 'Waiting for transactions' : 'Sync incomplete',
                                    default => ! $configured ? 'Paused' : ($connection->last_synced_at?->diffForHumans() ?? 'Ready'),
                                } }}
                            </span>
                        </div>
                        <small data-money>Connection #{{ $connection->id }} · {{ $connection->ledgerFeeds->where('available_for_sync', true)->pluck('name')->join(', ') ?: 'No current accounts' }}</small>
                        <div class="eg-bank-actions">
                            @if($configured && ! in_array($connection->status, ['revoking', 'disconnected'], true))
                                @if($connection->status === 'reauthorize' || $connection->health_action === 'update_link')
                                    <x-filament::button size="sm" wire:click="startLink({{ $connection->id }})">Reauthorize</x-filament::button>
                                @else
                                    <x-filament::button size="sm" color="gray" wire:click="syncBank({{ $connection->id }})">Sync now</x-filament::button>
                                @endif
                            @endif
                            @if($connection->status !== 'disconnected')
                                <x-filament::button size="sm" color="danger" outlined wire:click="disconnect({{ $connection->id }})"
                                    wire:confirm="Stop sync and remove Plaid access? Imported history and the last dashboard amounts will remain.">
                                    {{ $connection->status === 'revoking' ? 'Retry removal' : 'Disconnect' }}
                                </x-filament::button>
                            @endif
                        </div>
                        <small>Last successful check · {{ $connection->last_synced_at ? $connection->last_synced_at->format('M j, Y · H:i').' UTC' : 'Never' }}</small>
                        @if($connection->history_status === 'INITIAL_UPDATE_COMPLETE' && in_array($connection->status, ['synced', 'retry'], true))
                            <small>Plaid is still loading older transactions.</small>
                        @endif
                        @if($connection->consent_expires_at?->isFuture() && $connection->consent_expires_at->lt(now()->addWeek()))
                            <small>Consent expires {{ $connection->consent_expires_at->format('M j, Y') }}.</small>
                        @endif
                    </div>
                @endforeach
                <div class="eg-bank-block">
                    <b>Prefer a file?</b>
                    <p>At Wright-Patt, export from My Accounts → Account History. Choose Quicken for a dated balance when available.</p>
                    @if($configured)
                        <p>{{ config('plaid.webhook_url') ? 'Plaid updates trigger a refresh. We also check every six hours.' : 'Connected accounts are checked every six hours.' }} Balances may be cached.</p>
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
                        @if($feed->kind === 'card')
                            <small>{{ $feed->source === 'file' ? 'Keep pending charges up to date manually.' : 'Pending amounts stay manual until this feed supplies pending charges.' }}</small>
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
