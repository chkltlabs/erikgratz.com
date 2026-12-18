<div class="page" x-data="{ image: '', title: '', zoom: false, show(url, title) { this.image = url; this.title = title; this.zoom = false; this.$refs.viewer.showModal() } }">
    <span class="mono">Photography / M31</span>
    <h1>Three hours of light</h1>
    <p class="lead">From Sarandë, Albania, I tracked Andromeda through more than 1,000 long exposures. I stacked and aligned them in PixInsight to bring the dust lanes into view.</p>
    <button class="plate" type="button" @click="show(@js(asset('images/webp/andromeda-2400.webp')), 'M31 Andromeda')" aria-label="Enlarge Andromeda">
        <img src="{{ asset('images/webp/andromeda-1440.webp') }}" srcset="{{ asset('images/webp/andromeda-720.webp') }} 720w, {{ asset('images/webp/andromeda-1440.webp') }} 1440w, {{ asset('images/webp/andromeda-2400.webp') }} 2400w" sizes="(max-width: 720px) 94vw, 1100px" width="2457" height="1593" alt="M31 Andromeda, a pale spiral galaxy surrounded by stars">
    </button>
    <div class="section-title"><span>Sony a7CR · 200 mm · MSM Nomad</span><span class="mono">February 2026</span></div>
    @php($others = collect($this->photos)->reject(fn ($photo) => $photo['title'] === 'M31 Andromeda'))
    @if($others->count() > 1)
        <div class="actions">
            @foreach (array_unique(['all', ...$others->pluck('tags')->flatten()->filter()->all()]) as $tag)
                <button type="button" class="secondary" aria-pressed="{{ $selectedTag === $tag ? 'true' : 'false' }}" wire:click="filterByTag({{ Js::from($tag) }})">{{ ucfirst($tag) }}</button>
            @endforeach
        </div>
    @endif
    <div class="gallery">
        @foreach ($this->filteredPhotos as $photo)
            @continue ($photo['title'] === 'M31 Andromeda')
            <figure wire:key="photo-{{ $photo['id'] }}">
                <button class="plate" @click="show(@js($photo['url']), @js($photo['title']))">
                    <img src="{{ $photo['url'] }}" alt="{{ $photo['title'] }}" loading="lazy">
                </button>
                <figcaption><h2>{{ $photo['title'] }}</h2><p>{{ $photo['description'] }}</p></figcaption>
            </figure>
        @endforeach
    </div>
    <dialog x-ref="viewer" class="viewer" aria-label="Photo viewer" @click.self="$refs.viewer.close()" @close="image = ''">
        <div class="actions">
            <strong x-text="title"></strong>
            <button type="button" class="secondary" @click="zoom = !zoom" x-text="zoom ? 'Fit' : 'Zoom in'"></button>
            <button type="button" class="primary" @click="$refs.viewer.close()" autofocus>Close</button>
        </div>
        <div class="pan" tabindex="0" role="region" aria-label="Scrollable photograph"><img :src="image || null" :alt="title" :class="{ zoomed: zoom }"></div>
    </dialog>
</div>
