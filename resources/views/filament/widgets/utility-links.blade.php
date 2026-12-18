<x-filament-widgets::widget>
    <nav aria-label="Utilities" class="flex flex-wrap items-center gap-2">
        @foreach ($links as $link)
            <x-filament::button
                :tag="$link['url'] ? 'a' : 'span'"
                :href="$link['url']"
                :target="$link['external'] ? '_blank' : null"
                :rel="$link['external'] ? 'noopener noreferrer' : null"
                color="gray"
                :badge="$link['status_label']"
                :badge-color="$link['badge_color']"
                :tooltip="$link['tooltip']"
                :loading-indicator="false"
                size="sm"
                outlined
            >
                {{ $link['label'] }}
            </x-filament::button>
        @endforeach
    </nav>
</x-filament-widgets::widget>
