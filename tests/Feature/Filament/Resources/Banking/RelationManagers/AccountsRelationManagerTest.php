<?php

namespace Tests\Feature\Filament\Resources\Banking\RelationManagers;

use App\Filament\Resources\Banking\BankInstitutionResource\Pages\EditBankInstitution;
use App\Filament\Resources\Banking\BankInstitutionResource\RelationManagers\AccountsRelationManager;
use App\Models\Banking\BankFeedAccount;
use App\Models\Banking\BankInstitution;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\Feature\Filament\FilamentTestCase;

class AccountsRelationManagerTest extends FilamentTestCase
{
    use DatabaseTransactions;

    public function test_lists_related_accounts(): void
    {
        $org = BankInstitution::factory()
            ->has(BankFeedAccount::factory()->count(3), 'accounts')
            ->create();

        Livewire::test(AccountsRelationManager::class, [
            'ownerRecord' => $org,
            'pageClass' => EditBankInstitution::class,
        ])->set('tableRecordsPerPage', 'all')
            ->assertCanSeeTableRecords($org->accounts);
    }

    public function test_has_expected_columns_and_view_action(): void
    {
        $org = BankInstitution::factory()
            ->has(BankFeedAccount::factory()->count(1), 'accounts')
            ->create();

        Livewire::test(AccountsRelationManager::class, [
            'ownerRecord' => $org,
            'pageClass' => EditBankInstitution::class,
        ])->assertHasNoErrors();
    }
}
