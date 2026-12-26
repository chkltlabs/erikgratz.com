<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">
            <span class="flex items-center gap-3">
                <img src="{{ asset('images/decoy/icon.svg') }}" alt="" width="32" height="32">
                Laravel Decoy · {{ ucfirst($phase) }}
            </span>
        </x-slot>
        <x-slot name="description">Enabled features · {{ implode(', ', $enabled) ?: 'None' }}</x-slot>
        <dl style="display:grid;grid-template-columns:repeat(auto-fit,minmax(12rem,1fr));gap:1.5rem">
            @foreach($summary as $label => $value)
                <div>
                    <dt class="text-sm text-gray-500">{{ $label }}</dt>
                    <dd class="font-semibold" style="font-size:1.25rem">{{ $value }}</dd>
                </div>
            @endforeach
        </dl>
    </x-filament::section>

    {{ $this->table }}

    <x-filament::section heading="Detector activity" description="Last 14 days. The private identifier detects attempted use at login. Direct file reads require host monitoring.">
        @forelse ($detectors as $detector => $checks)
            <p>{{ $detector }} · {{ $checks->sum('count') }} observations · last seen {{ $checks->first()->day }}</p>
        @empty
            <p>No recorded signals or verification checks yet.</p>
        @endforelse
    </x-filament::section>
    <x-filament::section heading="Detection trends" description="The last 14 days with activity. Test events are excluded.">
        @forelse ($days as $day => $rows)
            <p>{{ $day }} · {{ $rows->whereIn('metric', ['low','medium','high'])->sum('count') }} signals ·
                {{ $rows->where('metric','traffic')->sum('count') }} eligible requests ·
                {{ $rows->where('metric','tokens')->sum('count') }} tokens
                {{ $rows->pluck('model')->filter()->unique()->implode(', ') }}</p>
        @empty
            <p>No activity recorded yet.</p>
        @endforelse
    </x-filament::section>
    <x-filament::section heading="Deterrence experiment" description="Form signals and Fit disclosures per 1,000 requests on each surface. Only compare phases with matching detector coverage.">
        @forelse($phases as $name => $rows)
            @php($requests = $rows->where('metric','traffic')->sum('total'))
            @php($signals = $rows->where('metric','!=','traffic')->sum('total'))
            <p>{{ ucfirst($name) }} · {{ $requests ? round(1000 * $signals / $requests, 2) : '—' }} per 1,000 · {{ $requests }} requests</p>
        @empty
            <p>Waiting for baseline measurements.</p>
        @endforelse
    </x-filament::section>
</x-filament-panels::page>
