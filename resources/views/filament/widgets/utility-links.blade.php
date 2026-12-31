<x-filament-widgets::widget>
    <div class="eg-panel eg-services" wire:poll.30s.visible>
        <h2 class="eg-health"><x-heroicon-o-signal/> System health</h2>
        <nav aria-label="Utilities">
            @foreach ($links as $link)
                @if($link['url'])
                    <a href="{{ $link['url'] }}" title="{{ $link['tooltip'] }}" @if($link['key'] === 'paper') aria-description="{{ $link['tooltip'] }}" @endif @if($link['external']) target="_blank" rel="noopener noreferrer" @endif>
                @else
                    <span title="{{ $link['tooltip'] }}">
                @endif
                    {{ $link['label'] }}
                    <small data-state="{{ $link['status'] }}">{{ $link['status_label'] ?? 'Logs' }}</small>
                @if($link['url'])
                    </a>
                @else
                    </span>
                @endif
            @endforeach
        </nav>
    </div>
</x-filament-widgets::widget>
