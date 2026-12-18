<div class="page">
    <h1>Experience</h1>
    <p class="lead">From hands-on PHP development to leading backend engineering for a fintech platform.</p>
    <div class="highlights">
        <div><strong>40×</strong> user growth supported</div>
        <div><strong>20×</strong> faster routes after profiling</div>
        <div><strong>MVP → acquisition</strong> backend leadership</div>
    </div>
    @foreach ($this->experience as $role)
        <article class="role" id="{{ Str::slug($role['company']) }}">
            <div>
                <span class="mono">{{ $role['timeframe'] }}</span>
                <h2>{{ $role['company'] }}</h2>
                <p>{{ str_replace('->', '→', $role['location']) }}</p>
            </div>
            <div>
                <h3>{{ $role['title'] }}</h3>
                <ul>@foreach(array_slice($role['bullets'],0,2) as $bullet)<li>{{ $bullet }}</li>@endforeach</ul>
                <details>
                    <summary>More responsibilities and technologies</summary>
                    <ul>@foreach(array_slice($role['bullets'],2) as $bullet)<li>{{ $bullet }}</li>@endforeach</ul>
                    <p>{{ implode(' · ', $role['technologies']) }}</p>
                </details>
            </div>
        </article>
    @endforeach
    <a class="secondary" href="{{ route('fit') }}" wire:navigate>Check role fit →</a>
</div>
