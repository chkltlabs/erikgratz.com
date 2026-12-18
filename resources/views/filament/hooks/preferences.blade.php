<div class="eg-preferences" x-data="{
    masked: document.documentElement.hasAttribute('data-masked'),
    compact: document.documentElement.hasAttribute('data-compact'),
    toggle(key) {
        this[key] = !this[key]
        document.documentElement.toggleAttribute('data-' + key, this[key])
        try { localStorage.setItem('eg.' + key, this[key] ? '1' : '0') } catch {}
    }
}">
    <button type="button" @click="toggle('masked')" :aria-pressed="masked" :aria-label="masked ? 'Show amounts' : 'Hide amounts'" :title="masked ? 'Show amounts' : 'Hide amounts'">
        <x-heroicon-o-eye-slash x-show="!masked"/>
        <x-heroicon-o-eye x-show="masked" x-cloak/>
        <span x-text="masked ? 'Show amounts' : 'Hide amounts'"></span>
    </button>
    <button type="button" @click="toggle('compact')" :aria-pressed="compact" title="Compact rows" aria-label="Compact rows">
        <x-heroicon-o-bars-3/>
    </button>
</div>
