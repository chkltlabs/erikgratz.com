<?php

namespace Tests\Feature\Filament\Resources\Banking;

use App\Filament\Resources\Banking\BankTransactionResource;
use App\Models\Banking\BankTransaction;
use Tests\Feature\Filament\Parent\InfolistResource;

class BankTransactionResourceTest extends InfolistResource
{
    public static string $resource = BankTransactionResource::class;

    public static string $indexPage = BankTransactionResource\Pages\ListBankTransactions::class;

    public static string $viewPage = BankTransactionResource\Pages\ViewBankTransaction::class;

    public static string $model = BankTransaction::class;

    protected function getInfolistAttributes($record): array
    {
        return [
            'posted' => $record->posted->format('Y-m-d H:i:s'),
            'amount' => $record->amount,
            'description' => $record->description,
            'payee' => $record->payee,
            'account.name' => $record->account->name,
            'memo' => $record->memo,
            'transacted_at' => $record->transacted_at?->format('Y-m-d H:i:s'),
            'is_pending' => $record->is_pending,
        ];
    }
}
