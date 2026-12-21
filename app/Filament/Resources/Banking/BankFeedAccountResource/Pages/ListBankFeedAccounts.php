<?php

namespace App\Filament\Resources\Banking\BankFeedAccountResource\Pages;

use App\Filament\Resources\Banking\BankFeedAccountResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListBankFeedAccounts extends ListRecords
{
    protected static string $resource = BankFeedAccountResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
