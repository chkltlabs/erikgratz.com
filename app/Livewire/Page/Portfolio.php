<?php

namespace App\Livewire\Page;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('livewire.components.layouts.app', ['pageTitle' => self::TITLE])]
class Portfolio extends Component
{
    public const TITLE = 'Portfolio';

    #[Computed]
    public function portfolioItems(): array
    {
        return config('portfolio');
    }

    #[Locked]
    public ?string $project = null;

    public function mount(?string $project = null): void
    {
        $this->project = $project;
        abort_if($project !== null && ! collect($this->portfolioItems())->contains('slug', $project), 404);
    }

    public function render(): View
    {
        return view('livewire.page.work', [
            'study' => $this->project ? collect($this->portfolioItems())->firstWhere('slug', $this->project) : null,
        ]);
    }
}
