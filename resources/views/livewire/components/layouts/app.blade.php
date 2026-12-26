<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
@php
    $active = match ($pageTitle ?? '') {
        'Work', 'Portfolio' => 'portfolio',
        'Playground' => 'play',
        default => strtolower($pageTitle ?? 'Home'),
    };
    $project = request()->route('project');
    $study = $project ? collect(config('portfolio'))->firstWhere('slug', $project) : null;
    $canonical = $study ? route('portfolio.show', $project) : route($active);
    $headline = $study['title'] ?? match ($active) {
        'home' => 'Senior backend engineer',
        'fit' => 'Role fit',
        'photo' => 'Photography',
        default => ucfirst($active),
    };
    $description = $study['summary'] ?? match ($active) {
        'portfolio' => 'Explore Laravel Porthole, OpenBrain and travel software by Erik Gratz.',
        'experience' => 'Engineering experience in fintech, AI, infrastructure and Laravel at Pocketnest and beyond.',
        'fit' => 'Compare a job description with Erik’s public engineering experience and projects.',
        'photo' => 'Andromeda and other photographs by Erik Gratz, with notes from behind the camera.',
        'contact' => 'Talk to Erik Gratz about a software engineering role or collaboration.',
        default => 'Erik Gratz builds financial software, AI assistants and developer tools with Laravel.',
    };
@endphp
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $headline }} · Erik Gratz</title>
    <meta name="description" content="{{ $description }}">
    <link rel="canonical" href="{{ $canonical }}">
    <link rel="icon" href="{{ asset('images/favicon_io/favicon-32x32.png') }}">
    <meta property="og:type" content="website">
    <meta property="og:title" content="{{ $headline }} · Erik Gratz">
    <meta property="og:description" content="{{ $description }}">
    <meta property="og:url" content="{{ $canonical }}">
    <meta property="og:image" content="{{ asset($study['imgUrl'] ?? 'images/webp/andromeda-1440.webp') }}">
    <meta name="twitter:card" content="summary_large_image">
    @vite('resources/js/livewire.js')
    @livewireStyles
</head>
<body class="site">
    <a class="skip" href="#content">Skip to content</a>
    @include('livewire.components.header')
    <main id="content" class="frame">{{ $slot }}</main>
    <footer class="frame">
        <span>© {{ now()->year }} Erik Gratz</span>
        <a href="{{ route('security') }}" wire:navigate>Security</a>
        <a href="https://github.com/chkltlabs" rel="noopener">GitHub <span class="diagonal" aria-hidden="true">→</span></a>
        <a href="https://calendly.com/erikgratz/30min">Schedule a call <span class="diagonal" aria-hidden="true">→</span></a>
        <a href="{{ route('contact') }}" wire:navigate>Contact →</a>
    </footer>
    @livewireScripts
</body>
</html>
