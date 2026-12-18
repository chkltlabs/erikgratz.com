<?php

namespace App\Livewire\Page;

use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('livewire.components.layouts.app', ['pageTitle' => self::TITLE])]
class Photo extends Component
{
    public const TITLE = 'Photo';

    #[Computed]
    public function photos(): array
    {
        return Cache::remember(
            'photos.all',
            3600,
            fn () => \App\Models\Photo::all()->map(fn ($p) => $p->toArray())->toArray()
        );
    }

    #[Computed]
    public function tags(): array
    {
        $photos = $this->photos();
        $tags = array_unique(array_merge(...array_filter(array_column($photos, 'tags'), 'is_array')));

        return array_merge(['all'], $tags);
    }

    public string $selectedTag = 'all';

    public function filterByTag(string $tag): void
    {
        $this->selectedTag = $tag;
    }

    #[Computed]
    public function filteredPhotos(): array
    {
        if ($this->selectedTag === 'all') {
            return $this->photos();
        }

        return array_filter($this->photos(), function ($photo) {
            return in_array($this->selectedTag, $photo['tags'] ?? [], true);
        });
    }

    public function render(): View
    {
        return view('livewire.page.photo');
    }
}
