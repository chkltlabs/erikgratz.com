<?php

namespace Tests\Feature\Filament\Resources\Banking;

use App\Filament\Resources\Banking\BankInstitutionResource;
use App\Models\Banking\BankInstitution;
use Tests\Feature\Filament\Parent\InfolistResource;

class BankInstitutionResourceTest extends InfolistResource
{
    public static string $resource = BankInstitutionResource::class;

    public static string $indexPage = BankInstitutionResource\Pages\ListBankInstitutions::class;

    public static string $viewPage = BankInstitutionResource\Pages\ViewBankInstitution::class;

    public static string $model = BankInstitution::class;

    protected function getInfolistAttributes($record): array
    {
        return [
            'name' => $record->name,
            'domain' => $record->domain,
            'url' => $record->url,
        ];
    }
}
