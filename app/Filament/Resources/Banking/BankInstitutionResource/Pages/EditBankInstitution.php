<?php

namespace App\Filament\Resources\Banking\BankInstitutionResource\Pages;

use App\Filament\Resources\Banking\BankInstitutionResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditBankInstitution extends EditRecord
{
    protected static string $resource = BankInstitutionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\ViewAction::make(),
            Actions\DeleteAction::make(),
        ];
    }
}
