<?php

namespace App\Livewire\Page;

use App\Http\Requests\ContactStoreRequest;
use App\Models\Contact as ContactModel;
use App\Services\Security\SecurityMonitor;
use Chkltlabs\Decoy\Decoy;
use Chkltlabs\Decoy\Signal;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Spatie\Honeypot\Http\Livewire\Concerns\HoneypotData;
use Throwable;

#[Layout('livewire.components.layouts.app', ['pageTitle' => self::TITLE])]
class Contact extends Component
{
    public const TITLE = 'Contact';

    public ?HoneypotData $trap = null;

    public string $contact = '';

    public string $name = '';

    public string $message = '';

    #[Locked]
    public string $phone = '';

    #[Locked]
    public string $email = '';

    public string $resumeUrl = '';

    public function mount(): void
    {
        if (SecurityMonitor::enabled('contact')) {
            $this->trap = new HoneypotData;
        }
        $this->phone = (string) config('contact.phone');
        $this->email = (string) config('contact.email');
        $this->resumeUrl = (string) config('contact.resumeUrl');
    }

    public function submit(): void
    {
        $validated = $this->validate(ContactStoreRequest::rulesArray());
        $monitor = app(SecurityMonitor::class);
        $monitor->metric('contact', 'traffic');
        if (SecurityMonitor::enabled('contact')) {
            $decision = null;
            if (! $monitor->restricted()) {
                try {
                    $decision = $this->trap
                        ? Decoy::detect('contact', $this->trap->toArray(), session()->getId())
                        : $monitor->report(new Signal('missing-fields', 'form', 'contact'));
                } catch (Throwable) {
                    error_log('Contact form detector unavailable');
                }
            }
            if ($monitor->restricted() || $decision?->action === 'throttle') {
                if ($decision) {
                    $monitor->acted($decision, 'restricted');
                }
                $this->addError('message', 'Please wait 15 minutes and try again, or use the email link.');

                return;
            }
        }
        $key = 'contact:'.hash('sha256', request()->ip() ?? 'unknown');
        if (! RateLimiter::attempt($key, 5, fn (): ContactModel => SecurityMonitor::privateCall(fn (): ContactModel => ContactModel::create($validated)), 60)) {
            $this->addError('message', 'Too many messages. Please wait a minute and try again.');

            return;
        }

        $this->reset('contact', 'name', 'message');
        if ($this->trap !== null) {
            $this->trap = new HoneypotData;
        }
        session()->flash('success', 'Thanks for your message. It’s in my inbox.');
    }

    public function render(): View
    {
        return view('livewire.page.contact');
    }
}
