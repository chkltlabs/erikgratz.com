@use('App\Filament\Resources\AiImportedConversationResource')
<x-filament-panels::page>
    <div class="eg-dashboard">
        <a class="eg-link" href="{{ AiImportedConversationResource::getUrl() }}">Imported conversations and indexing status →</a>
        @foreach($transcript as $turn)
            <section class="eg-panel" wire:key="recall-{{ $loop->index }}">
                <div class="eg-head"><h2>{{ $turn['role_label'] }}</h2></div>
                <div class="eg-fold fi-prose">{!! str($turn['content'])->markdown(['html_input' => 'strip', 'allow_unsafe_links' => false])->sanitizeHtml() !!}</div>
                @foreach($turn['sources'] as $source)
                    <a class="eg-task eg-link" target="_blank" rel="noopener" href="{{ AiImportedConversationResource::getUrl('view', ['record' => $source['conversation']]) }}#message-{{ $source['sequence'] }}">
                        {{ $source['label'] }} <x-heroicon-o-arrow-top-right-on-square/>
                    </a>
                @endforeach
            </section>
        @endforeach
    </div>
    {{ $this->content }}
</x-filament-panels::page>
