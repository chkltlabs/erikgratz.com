<div>
    <div class="intro">
        <section>
            <h1>Senior backend<br><em>engineer.</em></h1>
            @php($pocketnest = collect($this->jerbs)->firstWhere('company', 'Pocketnest'))
            <p>I build financial software with Laravel. At <a href="{{ route('experience') }}#pocketnest" title="{{ $pocketnest['title'] ?? 'Experience' }}">Pocketnest</a>, I led backend development through 40× user growth and built Birdie, an AI assistant.</p>
            <div class="actions">
                <a class="primary" href="#selected">Explore my work ↓</a>
                <a class="secondary" href="{{ route('fit') }}" wire:navigate>Check role fit</a>
            </div>
        </section>
        <a href="{{ route('photo') }}" wire:navigate class="sky" aria-label="Read the story behind my Andromeda photograph">
            <img src="{{ asset('images/webp/andromeda-720.webp') }}" srcset="{{ asset('images/webp/andromeda-720.webp') }} 720w, {{ asset('images/webp/andromeda-1440.webp') }} 1440w" sizes="(max-width: 720px) 95vw, 48vw" fetchpriority="high" alt="The luminous core of the Andromeda Galaxy">
            <span class="mono">M31 &nbsp; / &nbsp; Andromeda <b>↗</b></span>
            <span>Photographed by Erik Gratz <small class="mono">02 / 2026</small></span>
        </a>
    </div>
    <section id="selected">
        <div class="section-title"><h2>Selected work</h2><a href="{{ route('portfolio') }}" wire:navigate>All projects →</a></div>
        @foreach($this->projects as $project)
            <details class="project-row">
                <summary><span class="mono">0{{ $loop->iteration }}</span><strong>{{ $project['title'] }}</strong><span>{{ $project['summary'] }}</span></summary>
                <div><p>{{ $project['architecture'] }}</p><a href="{{ route('portfolio.show', $project['slug']) }}" wire:navigate>Read case study →</a></div>
            </details>
        @endforeach
    </section>
    <section class="about">
        <img src="{{ asset('images/webp/github-avatar.webp') }}" width="90" height="90" loading="lazy" alt="Erik Gratz">
        <div><h2>Off the clock</h2><p>Rescue diver, distance hiker, occasional Dungeon Master. Sometimes I spend three hours collecting light from another galaxy.</p></div>
        <a href="{{ route('experience') }}" wire:navigate>My experience →</a>
    </section>
</div>
