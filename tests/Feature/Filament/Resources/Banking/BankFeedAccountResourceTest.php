<?php

namespace Tests\Feature\Filament\Resources\Banking;

use App\Filament\Resources\Banking\BankFeedAccountResource;
use App\Models\Banking\BankFeedAccount;
use Tests\Feature\Filament\Parent\InfolistResource;

class BankFeedAccountResourceTest extends InfolistResource
{
    public static string $resource = BankFeedAccountResource::class;

    public static string $indexPage = BankFeedAccountResource\Pages\ListBankFeedAccounts::class;

    public static string $viewPage = BankFeedAccountResource\Pages\ViewBankFeedAccount::class;

    public static string $model = BankFeedAccount::class;

    protected function getInfolistAttributes($record): array
    {
        return [
            'name' => $record->name,
            'user.name' => $record->user->name,
            'organization.name' => $record->organization->name,
            'currency' => $record->currency,
            'balance' => $record->balance,
            'available_balance' => $record->available_balance,
            'balance_date' => $record->balance_date->format('Y-m-d H:i:s'),
        ];
    }
}
