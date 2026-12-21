<?php

namespace App\Filament\Resources\Banking\BankFeedAccountResource\Pages;

use App\Filament\Resources\Banking\BankFeedAccountResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditBankFeedAccount extends EditRecord
{
    protected static string $resource = BankFeedAccountResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\ViewAction::make(),
            Actions\DeleteAction::make(),
        ];
    }
}
