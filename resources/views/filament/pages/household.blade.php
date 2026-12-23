@use('Illuminate\Support\Number')

<x-filament-panels::page>
    <div class="eg-dashboard eg-banking">
        <nav class="eg-sections" aria-label="Household dashboard">
            <a href="#connections">Connections</a>
            <a href="#accounts">Accounts</a>
            <a href="#payments">Card payments</a>
            <a href="#activity">Transactions</a>
        </nav>

        @error('banking')
            <div class="eg-panel eg-empty eg-red" role="alert">{{ $message }}</div>
        @enderror

        <div class="eg-grid">
            <section class="eg-panel">
                <header class="eg-head"><h2>Household balances</h2></header>
                <div class="eg-bank-block">
                    <div class="eg-bank-line"><span>Cash accounts</span><strong data-money>{{ $cash === null ? '—' : Number::currency($cash) }}</strong></div>
                    <div class="eg-bank-line"><span>Credit card balances</span><strong data-money>{{ $cards === null ? '—' : Number::currency($cards) }}</strong></div>
                </div>
            </section>
            <section class="eg-panel">
                <header class="eg-head"><h2>Posted outflows</h2><span class="eg-badge">30 days</span></header>
                <div class="eg-bank-block">
                    <strong data-money>{{ Number::currency($spending) }}</strong>
                    <p>Previous 30 days · <span data-money>{{ Number::currency($previous) }}</span></p>
                    <p>Includes unmatched payments. Excludes pending charges and matched transfers.</p>
                </div>
            </section>
        </div>

        <section class="eg-panel" id="connections">
            <header class="eg-head"><h2>Bank connections</h2></header>
            @if($pendingLink)
                <div class="eg-bank-block" @if(request()->boolean('plaid_return')) wire:init="finishLink(true)" @endif>
                    <b wire:loading wire:target="finishLink" role="status">Finishing connection…</b>
                    <div class="eg-bank-actions" wire:loading.remove wire:target="finishLink">
                        <x-filament::button wire:click="finishLink">{{ $errors->has('banking') ? 'Retry' : 'Finish connection' }}</x-filament::button>
                        <x-filament::button color="gray" wire:click="cancelLink">Cancel</x-filament::button>
                    </div>
                </div>
            @elseif($configured)
                <div class="eg-bank-block eg-bank-actions">
                    @foreach($profiles as $owner)
                        <x-filament::button wire:click="startLink({{ $owner->id }})">Connect for {{ $owner->name }}</x-filament::button>
                    @endforeach
                </div>
            @else
                <p class="eg-empty">Plaid is off.</p>
            @endif
            @foreach($connections as $connection)
                <div class="eg-bank-block" wire:key="household-connection-{{ $connection->id }}">
                    <div class="eg-bank-line">
                        <span><b>{{ $connection->institution }}</b><small>{{ $connection->user->name }}</small></span>
                        <span class="eg-badge">{{ str($connection->status)->replace('_', ' ')->headline() }}</span>
                    </div>
                    @if($configured)
                        <div class="eg-bank-actions">
                            @if(!$pendingLink && ($connection->status === 'reauthorize' || $connection->health_action === 'update_link'))
                                <x-filament::button color="gray" size="sm" wire:click="startLink({{ $connection->owner_id }}, {{ $connection->id }})">Reauthorize</x-filament::button>
                            @elseif(in_array($connection->status, \App\Models\BankConnection::SYNCABLE, true) && $connection->health_action !== 'update_link')
                                <x-filament::button color="gray" size="sm" wire:click="syncBank({{ $connection->id }})">Sync now</x-filament::button>
                            @endif
                            <x-filament::button color="danger" outlined size="sm" wire:click="disconnect({{ $connection->id }})" wire:confirm="Stop syncing this connection and remove Plaid access?">{{ $connection->status === 'revoking' ? 'Retry removal' : 'Disconnect' }}</x-filament::button>
                        </div>
                    @endif
                </div>
            @endforeach
        </section>

        <section class="eg-panel" id="accounts">
            <header class="eg-head"><h2>Accounts</h2></header>
            <div class="eg-bank-block">
                <label for="household-profile">Show accounts and transactions for</label>
                <x-filament::input.wrapper>
                    <x-filament::input.select id="household-profile" wire:model.live="profile">
                        <option value="">Everyone</option>
                        @foreach($profiles as $owner)
                            <option value="{{ $owner->id }}">{{ $owner->name }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>
            @forelse($feeds as $feed)
                <div class="eg-bank-block eg-bank-line" wire:key="household-feed-{{ $feed->id }}">
                    <span>
                        <b>{{ $feed->name }}</b><small>{{ $feed->user->name }}{{ $feed->balance_date ? ' · '.$feed->balance_date->format('M j, Y') : '' }}</small>
                        @if($feed->source === 'plaid' && $feed->associated?->user_id === $feed->user_id)
                            <small>Mapped to {{ $feed->associated->name }}@if($feed->use_balance) · Updates dashboard @endif</small>
                        @endif
                    </span>
                    <div class="eg-bank-actions">
                        <b data-money>{{ $feed->balance === null ? '—' : Number::currency((float) $feed->balance) }}</b>
                        @if($feed->source === 'plaid')
                            {{ ($this->mapBalanceAction)(['feed' => $feed->id]) }}
                        @endif
                    </div>
                </div>
            @empty
                <p class="eg-empty">No connected accounts or imported statements for this view.</p>
            @endforelse
        </section>

        <section class="eg-panel" id="payments" @unless($pendingLink) wire:init="acceptMatchedPayments" @endunless>
            <header class="eg-head"><h2>Possible household card payments</h2></header>
            @forelse($pairs as [$debit, $credit])
                <div class="eg-bank-block" wire:key="household-suggestion-{{ $debit->id }}-{{ $credit->id }}">
                    @foreach([$debit, $credit] as $entry)
                        <div class="eg-bank-line">
                            <span>{{ $entry->account->name }}<small>{{ $entry->account->user->name }} · {{ $entry->posted->format('M j, Y') }} · {{ $entry->description }}</small></span>
                            <b data-money>{{ Number::currency((float) $entry->amount) }}</b>
                        </div>
                    @endforeach
                    <div class="eg-bank-actions">{{ ($this->matchPaymentAction)(['debit' => $debit->id, 'credit' => $credit->id]) }}</div>
                </div>
            @empty
                <p class="eg-empty">No unmatched payment pairs.</p>
            @endforelse
            @if($pairs->hasPages())
                <div class="eg-bank-block">{{ $pairs->links() }}</div>
            @endif
            @foreach($matched as $entry)
                <div class="eg-bank-block eg-bank-line" wire:key="household-match-{{ $entry->household_transfer_pair }}">
                    <span>{{ $entry->account->name }}<small>Matched · {{ $entry->account->user->name }} · {{ $entry->posted->format('M j, Y') }}</small></span>
                    <b data-money>{{ Number::currency((float) $entry->amount) }}</b>
                    {{ ($this->undoPaymentAction)(['pair' => $entry->household_transfer_pair]) }}
                </div>
            @endforeach
        </section>

        <section class="eg-panel" id="activity">
            <header class="eg-head"><h2>Transactions</h2></header>
            @forelse($transactions as $entry)
                <div class="eg-bank-block eg-bank-line" wire:key="household-transaction-{{ $entry->id }}">
                    <span>
                        <b>{{ $entry->payee ?: $entry->description }}</b>
                        <small>{{ $entry->posted->format('M j, Y') }} · {{ $entry->account->user->name }} · {{ $entry->account->name }}
                            @if($entry->transfer_pair || $entry->household_transfer_pair) · Transfer @elseif($entry->is_pending) · Pending @endif
                        </small>
                    </span>
                    <b data-money>{{ Number::currency((float) $entry->amount) }}</b>
                    @if($entry->household_transfer_pair)
                        {{ ($this->undoPaymentAction)(['pair' => $entry->household_transfer_pair]) }}
                    @endif
                </div>
            @empty
                <p class="eg-empty">No transactions for this view.</p>
            @endforelse
            @if($transactions->hasPages())
                <div class="eg-bank-block">{{ $transactions->links() }}</div>
            @endif
        </section>
    </div>
</x-filament-panels::page>
