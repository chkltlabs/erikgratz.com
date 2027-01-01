<div class="page study">
    <section>
        <h1>Get in touch</h1>
        <p class="lead">Tell me what you’re building, where your team needs help and how to reach you.</p>
        <div class="actions">
            <a href="mailto:{{ $email }}">{{ $email }}</a>
            <a href="tel:{{ preg_replace('/\s+/', '', $phone) }}">{{ $phone }}</a>
        </div>
        <a class="secondary" href="https://calendly.com/erikgratz/30min">Schedule a call <span class="diagonal" aria-hidden="true">→</span></a>
    </section>
    <form class="pane" wire:submit="submit">
        @if (session('success'))<p role="status" class="result">{{ session('success') }}</p>@endif
        @if($trap)
            <x-honeypot livewire-model="trap" />
        @endif
        <label for="name">Your name</label>
        <input id="name" wire:model="name" required autocomplete="name" maxlength="45">
        @error('name')<p role="alert">{{ $message }}</p>@enderror
        <label for="contact">Email or phone</label>
        <input id="contact" wire:model="contact" required maxlength="45">
        @error('contact')<p role="alert">{{ $message }}</p>@enderror
        <label for="message">Message</label>
        <textarea id="message" wire:model="message" rows="6" required maxlength="5000"></textarea>
        @error('message')<p role="alert">{{ $message }}</p>@enderror
        <button class="primary" type="submit" wire:loading.attr="disabled">Send message →</button>
    </form>
</div>
