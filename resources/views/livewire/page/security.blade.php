<?php

use App\Services\Security\SecurityMonitor;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('livewire.components.layouts.app', ['pageTitle' => 'Security'])] class extends Component {};
?>
<div class="page study">
    <section>
        <h1>Security</h1>
        <p class="lead">If you find a security issue on this site, please report it privately.</p>
        <p>Email <a href="mailto:{{ config('contact.email') }}">{{ config('contact.email') }}</a> with the page address, what you observed and when it happened. Please leave out passwords, personal data and access tokens.</p>
        <p>Give me time to investigate and coordinate a fix before sharing details publicly.</p>
        @if (SecurityMonitor::enabled('notice'))
            <h2>Security monitoring</h2>
            <p>This site uses automated monitoring and decoys to detect unauthorized activity. Suspicious activity may trigger review and temporary restrictions.</p>
        @endif
        <a class="secondary" href="{{ route('security.txt') }}">security.txt</a>
    </section>
</div>
