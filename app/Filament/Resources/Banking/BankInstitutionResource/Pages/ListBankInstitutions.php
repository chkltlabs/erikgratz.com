<?php

namespace App\Filament\Resources\Banking\BankInstitutionResource\Pages;

use App\Filament\Resources\Banking\BankInstitutionResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListBankInstitutions extends ListRecords
{
    protected static string $resource = BankInstitutionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
