<?php

namespace App\Filament\Resources\SpendResource\Widgets;

use App\Services\Banking\ActivityTransactionReview;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Number;

class SpendDuringTrip extends StatsOverviewWidget
{
    protected ?string $pollingInterval = null;

    protected function getStats(): array
    {
        $total = app(ActivityTransactionReview::class)->total(auth()->user());

        return [
            Stat::make('Spend During Trip', Number::currency($total))
                ->description('Approved transactions across activities'),
        ];
    }
}
