<?php

namespace App\Filament\Resources\Banking\TransactionRuleResource\Pages;

use App\Filament\Resources\Banking\TransactionRuleResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListTransactionRules extends ListRecords
{
    protected static string $resource = TransactionRuleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
