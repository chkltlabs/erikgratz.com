<?php

namespace App\Livewire\Page;

use App\Content\WorkHistory;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('livewire.components.layouts.app', ['pageTitle' => self::TITLE])]
class Home extends Component
{
    public const TITLE = 'Home';

    #[Computed]
    public function jerbs(): array
    {
        return app(WorkHistory::class)->roles();
    }

    #[Computed]
    public function projects(): array
    {
        return collect(config('portfolio'))->whereNotNull('slug')->values()->all();
    }

    public function render(): View
    {
        return view('livewire.page.home');
    }
}
