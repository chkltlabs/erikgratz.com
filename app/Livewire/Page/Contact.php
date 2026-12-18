<?php

namespace App\Livewire\Page;

use App\Http\Requests\ContactStoreRequest;
use App\Models\Contact as ContactModel;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('livewire.components.layouts.app', ['pageTitle' => self::TITLE])]
class Contact extends Component
{
    public const TITLE = 'Contact';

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
        $this->phone = (string) config('contact.phone');
        $this->email = (string) config('contact.email');
        $this->resumeUrl = (string) config('contact.resumeUrl');
    }

    public function submit(): void
    {
        $validated = $this->validate(ContactStoreRequest::rulesArray());
        $key = 'contact:'.hash('sha256', request()->ip() ?? 'unknown');
        if (! RateLimiter::attempt($key, 5, fn () => ContactModel::create($validated), 60)) {
            $this->addError('message', 'Too many messages. Please wait a minute and try again.');

            return;
        }

        $this->reset('contact', 'name', 'message');
        session()->flash('success', 'Thanks for your message. It’s in my inbox.');
    }

    public function render(): View
    {
        return view('livewire.page.contact');
    }
}
