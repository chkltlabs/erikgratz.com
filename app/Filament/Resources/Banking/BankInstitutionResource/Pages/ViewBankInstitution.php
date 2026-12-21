<?php

namespace App\Filament\Resources\Banking\BankInstitutionResource\Pages;

use App\Filament\Resources\Banking\BankInstitutionResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

class ViewBankInstitution extends ViewRecord
{
    protected static string $resource = BankInstitutionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\EditAction::make(),
        ];
    }
}
