{{-- Later in the head than the Vite theme, so equal-specificity rules win once that file arrives. Menu panels open via an inline display, so this rule must not use !important. --}}
<style>
    .fi-dropdown-panel {
        display: none;
    }

    .filament-apex-charts-chart,
    .filament-apex-charts-chart-object {
        min-height: 18rem;
        width: 100%;
    }

    @media (min-width: 1024px) {
        .fi-body:not(.fi-body-has-sidebar-fully-collapsible-on-desktop) .fi-sidebar:not(.fi-sidebar-open) {
            transform: translateX(0);
        }
    }

    .fi-body.fi-body-has-navigation:not(.fi-body-has-sidebar-collapsible-on-desktop):not(.fi-body-has-sidebar-fully-collapsible-on-desktop):not(.fi-body-has-top-navigation) .fi-main-ctn {
        opacity: 1;
    }
</style>
<script>
    try {
        for (const key of ['masked', 'compact']) {
            document.documentElement.toggleAttribute('data-' + key, localStorage.getItem('eg.' + key) === '1')
        }
    } catch {}
    document.addEventListener('livewire:init', () => {
        let frame
        const fitCharts = () => {
            cancelAnimationFrame(frame)
            frame = requestAnimationFrame(() => window.dispatchEvent(new Event('resize')))
        }
        fitCharts()
        Livewire.hook('commit', ({ component, succeed }) => {
            if (component.name.includes('chart')) succeed(fitCharts)
        })
    })
</script>
