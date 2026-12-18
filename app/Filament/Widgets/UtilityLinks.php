<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Filament\Concerns\LoadsOnPageLoad;
use App\Services\Dashboard\UtilityLinkStatus;
use Filament\Widgets\Widget;

class UtilityLinks extends Widget
{
    use LoadsOnPageLoad;

    protected static ?int $sort = -10;

    protected static bool $isLazy = true;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.utility-links';

    /**
     * @return array{links: list<array<string, mixed>>}
     */
    protected function getViewData(): array
    {
        return [
            'links' => app(UtilityLinkStatus::class)->links(),
        ];
    }
}
