<?php

namespace App\Filament\Resources\Banking\BankTransactionResource\Pages;

use App\Filament\Resources\Banking\BankTransactionResource;
use Filament\Resources\Pages\CreateRecord;

class CreateBankTransaction extends CreateRecord
{
    protected static string $resource = BankTransactionResource::class;
}
