<?php

namespace App\Filament\Resources\Banking\BankTransactionResource\Pages;

use App\Filament\Resources\Banking\BankTransactionResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

class ViewBankTransaction extends ViewRecord
{
    protected static string $resource = BankTransactionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\EditAction::make(),
        ];
    }
}
