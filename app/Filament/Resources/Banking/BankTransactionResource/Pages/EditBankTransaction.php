<?php

namespace App\Filament\Resources\Banking\BankTransactionResource\Pages;

use App\Filament\Resources\Banking\BankTransactionResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditBankTransaction extends EditRecord
{
    protected static string $resource = BankTransactionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\ViewAction::make(),
            Actions\DeleteAction::make(),
        ];
    }
}
