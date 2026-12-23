<?php

namespace App\Filament\Resources\SpendResource\Pages;

use App\Filament\Resources\SpendResource;
use App\Filament\Resources\SpendResource\Widgets\SpendDuringTrip;
use Filament\Resources\Pages\ListRecords;

class ListSpends extends ListRecords
{
    protected static string $resource = SpendResource::class;

    protected function getHeaderWidgets(): array
    {
        return [SpendDuringTrip::class];
    }
}
