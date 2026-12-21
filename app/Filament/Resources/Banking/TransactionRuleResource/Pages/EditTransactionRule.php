<?php

namespace App\Filament\Resources\Banking\TransactionRuleResource\Pages;

use App\Filament\Resources\Banking\TransactionRuleResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditTransactionRule extends EditRecord
{
    protected static string $resource = TransactionRuleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make(),
        ];
    }
}
