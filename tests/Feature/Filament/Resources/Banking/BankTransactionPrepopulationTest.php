<?php

namespace Tests\Feature\Filament\Resources\Banking;

use App\Filament\Resources\Banking\BankFeedAccountResource\Pages\ViewBankFeedAccount;
use App\Filament\Resources\Banking\BankFeedAccountResource\RelationManagers\TransactionsRelationManager;
use App\Filament\Resources\Banking\BankTransactionResource;
use App\Models\Activity;
use App\Models\Banking\BankFeedAccount;
use App\Models\Banking\BankTransaction;
use App\Models\PeriodicSpend;
use App\Models\Spend;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class BankTransactionPrepopulationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_spend_association_is_prepopulated_with_spend()
    {
        $activity = Activity::factory()->create(['name' => 'Test Activity']);
        $spend = Spend::factory()->create([
            'name' => 'Test Spend',
            'activity_id' => $activity->id,
        ]);
        $transaction = BankTransaction::factory()->create();
        $transaction->spend()->associate($spend);
        $transaction->save();

        Livewire::test(BankTransactionResource\Pages\EditBankTransaction::class, [
            'record' => $transaction->getRouteKey(),
        ])
            ->assertFormSet([
                'spend_type' => $spend->getMorphClass(),
                'spend_id' => $spend->id,
            ]);
    }

    public function test_spend_association_is_prepopulated_with_periodic_spend()
    {
        $periodicSpend = PeriodicSpend::factory()->create([
            'name' => 'Test Periodic Spend',
        ]);
        $transaction = BankTransaction::factory()->create();
        $transaction->spend()->associate($periodicSpend);
        $transaction->save();

        Livewire::test(BankTransactionResource\Pages\EditBankTransaction::class, [
            'record' => $transaction->getRouteKey(),
        ])
            ->assertFormSet([
                'spend_type' => $periodicSpend->getMorphClass(),
                'spend_id' => $periodicSpend->id,
            ]);
    }

    public function test_spend_association_is_prepopulated_in_relation_manager_modal()
    {
        $activity = Activity::factory()->create(['name' => 'Test Activity']);
        $spend = Spend::factory()->create([
            'name' => 'Test Spend',
            'activity_id' => $activity->id,
        ]);

        $account = BankFeedAccount::factory()->create();
        $transaction = BankTransaction::factory()->create([
            'bank_feed_account_id' => $account->id,
        ]);
        $transaction->spend()->associate($spend);
        $transaction->save();

        Livewire::test(TransactionsRelationManager::class, [
            'ownerRecord' => $account,
            'pageClass' => ViewBankFeedAccount::class,
        ])
            ->mountTableAction('assign', $transaction)
            ->assertTableActionDataSet([
                'spend_type' => $spend->getMorphClass(),
                'spend_id' => $spend->id,
            ]);
    }
}
