<div class="page">
    @if (isset($study))
        <a href="{{ route('portfolio') }}" wire:navigate>← Portfolio</a>
        <h1>{{ $study['title'] }}</h1>
        <p class="lead">{{ $study['problem'] }}</p>
        <div class="study">
            <section>
                <span class="mono">{{ $study['stack'] }}</span>
                @foreach (['architecture' => 'How it works', 'tradeoff' => 'The tradeoff', 'outcome' => 'What changed'] as $field => $title)
                    <h2>{{ $title }}</h2>
                    <p>{{ $study[$field] }}</p>
                @endforeach
                <div class="actions">
                    @foreach ([$study, ...($study['extraLinks'] ?? [])] as $link)
                        @if ($url = $link['link'] ?? $link['href'] ?? null)
                            <a class="secondary" href="{{ $url }}">{{ $link['linkText'] ?? $link['text'] }} <span class="diagonal" aria-hidden="true">→</span></a>
                        @endif
                    @endforeach
                </div>
            </section>
            @if ($study['slug'] === 'travel-wallet')
                <section class="pane" x-data="{ credit: true }">
                    <div class="mono">Interactive example · Fictional prices</div>
                    <h2>Two nights in Lisbon</h2>
                    <p>Same $480 room, same cancellation terms. Points are valued at one cent each.</p>
                    <label class="choice"><input type="checkbox" x-model="credit"> Apply a $75 hotel credit</label>
                    <div class="quote"><strong>Travel portal</strong><strong x-text="credit ? '$384.75' : '$456.00'"></strong></div>
                    <p x-text="credit ? '$405 after credit, less $20.25 in rewards at 5×.' : '$480 less $24 in rewards at 5×.'"></p>
                    <div class="quote"><strong>Book direct</strong><strong>$435.60</strong></div>
                    <p>$480 less $14.40 in rewards at 3× and a $30 breakfast perk.</p>
                    <p class="result" aria-live="polite" x-text="credit ? 'The portal wins by $50.85.' : 'Booking direct wins by $20.40.'"></p>
                </section>
            @else
                <a href="{{ asset($study['imgUrl']) }}"><img src="{{ asset($study['imgUrl']) }}" alt="Enlarge {{ $study['title'] }} screenshot"></a>
            @endif
        </div>
    @else
        <h1>Portfolio</h1>
        <p class="lead">Developer tools, long-term memory and the software I use to plan my life.</p>
        @foreach($this->portfolioItems as $project)
            <article class="work-item" id="{{ Str::slug($project['title']) }}">
                <a href="{{ asset($project['imgUrl']) }}"><img src="{{ asset($project['imgUrl']) }}" alt="Enlarge {{ $project['title'] }} screenshot" loading="{{ $loop->first ? 'eager' : 'lazy' }}"></a>
                <div>
                    <h2>{{ $project['title'] }}</h2>
                    <p>{{ $project['problem'] ?? $project['text'] }}</p>
                    @if (isset($project['slug']))<p>{{ $project['outcome'] }}</p>@endif
                    <div class="actions">
                        @if(isset($project['slug']))<a href="{{ route('portfolio.show', $project['slug']) }}" wire:navigate>Case study →</a>@endif
                        @if(isset($project['link']))<a href="{{ $project['link'] }}">{{ $project['linkText'] }} <span class="diagonal" aria-hidden="true">→</span></a>@endif
                        @foreach($project['extraLinks'] ?? [] as $link)<a href="{{ $link['href'] }}">{{ $link['text'] }} <span class="diagonal" aria-hidden="true">→</span></a>@endforeach
                    </div>
                </div>
            </article>
        @endforeach
    @endif
</div>
