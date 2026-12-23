@props(['rows', 'showOwner' => false])
@php
    $usd = fn ($value) => $value === null ? '—' : (($value < 0 ? '−' : '').'$'.number_format(abs($value), 2));
@endphp

<div>
    @if($rows)
        <div class="eg-bank-block">
            <p>Compare the balances before saving. Turning on dashboard updates replaces the saved balance now and on future syncs. Turning them off keeps the last amount. Card debt is shown as positive.</p>
        </div>
    @endif
    @forelse($rows as ['feed' => $feed, 'options' => $options, 'target' => $target, 'canToggleUpdates' => $canToggleUpdates])
        <form class="eg-bank-block eg-feed" wire:key="balance-source-{{ $feed->id }}"
              wire:submit="mapFeed(@js($feed->id))"
              wire:confirm="Save this mapping? If updates are enabled the bank balance will replace your dashboard balance.">
            <div>
                <b>{{ $feed->name }}</b>
                <small>
                    @if($showOwner){{ $feed->user->name }} · @endif
                    @if($feed->source === 'plaid')
                        {{ $feed->connection?->institution ?? 'Plaid' }} · {{ $feed->available_for_sync ? 'Checked' : 'Inactive' }} ·
                    @else
                        File ·
                    @endif
                    {{ $feed->balance_date?->format('M j, Y') ?? 'No balance supplied' }}
                </small>
                @if($feed->kind === 'card')
                    <small>{{ $feed->source === 'file' ? 'Keep pending charges up to date manually.' : 'Pending amounts stay manual until this feed supplies pending charges.' }}</small>
                @endif
            </div>
            <div>
                <small>Bank / dashboard</small>
                <b data-money>{{ $usd($feed->balance) }} / {{ $usd($target?->balance) }}</b>
                @if($feed->available_balance !== null)<small data-money>{{ $usd($feed->available_balance) }} available</small>@endif
            </div>
            <div>
                @if($feed->source === 'plaid')
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model.change="mapping.{{ $feed->id }}" aria-label="Map {{ $feed->name }}">
                            <option value="">Unlinked</option>
                            @foreach($options as $key => $option)
                                <option value="{{ $key }}">{{ $option->name }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                @elseif($target)
                    <small>{{ $target->name }}</small>
                @endif
                <label><x-filament::input.checkbox wire:model="publish.{{ $feed->id }}" :disabled="! $canToggleUpdates"/> Update dashboard</label>
                @error('balanceSource.'.$feed->id)<small class="eg-red" role="alert">{{ $message }}</small>@enderror
            </div>
            <x-filament::button type="submit" size="sm" color="gray" wire:loading.attr="disabled">Save</x-filament::button>
        </form>
    @empty
        <p class="eg-empty">{{ $slot }}</p>
    @endforelse
</div>
