<?php

namespace Tests\Feature\Filament\Resources\Banking\RelationManagers;

use App\Filament\Resources\Banking\BankFeedAccountResource\Pages\EditBankFeedAccount;
use App\Filament\Resources\Banking\BankFeedAccountResource\RelationManagers\TransactionsRelationManager;
use App\Models\Banking\BankFeedAccount;
use App\Models\Banking\BankTransaction;
use App\Models\Spend;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\Feature\Filament\FilamentTestCase;

class TransactionsRelationManagerTest extends FilamentTestCase
{
    use DatabaseTransactions;

    public function test_pending_transactions_appear_first()
    {
        $account = BankFeedAccount::factory()->create();

        // A non-pending, recent transaction
        $postedTxn = BankTransaction::factory()
            ->recycle($account)
            ->create([
                'description' => 'POSTED TXN',
                'posted' => now()->subDay(),
                'is_pending' => false,
            ]);

        // A pending transaction with an epoch-ish posted date (normalized value)
        $pendingTxn = BankTransaction::factory()
            ->recycle($account)
            ->create([
                'description' => 'PENDING TXN',
                'posted' => now()->setTimestamp(1),
                'is_pending' => true,
            ]);

        Livewire::test(TransactionsRelationManager::class, [
            'ownerRecord' => $account,
            'pageClass' => EditBankFeedAccount::class,
        ])
            ->set('tableRecordsPerPage', 'all')
            // Ensure the pending transaction row is rendered before the posted one
            ->assertSeeInOrder([
                'PENDING TXN',
                'POSTED TXN',
            ]);
    }

    public function test_can_assign_transaction_and_create_rule()
    {
        $account = BankFeedAccount::factory()->create();
        $transaction = BankTransaction::factory()->recycle($account)->create([
            'description' => 'Netflix.com',
            'is_confirmed' => false,
        ]);
        $spend = Spend::factory()->create();

        Livewire::test(TransactionsRelationManager::class, [
            'ownerRecord' => $account,
            'pageClass' => EditBankFeedAccount::class,
        ])
            ->callTableAction('assign', $transaction, data: [
                'spend_type' => 'spend',
                'spend_id' => $spend->id,
                'create_rule' => true,
                'rule_pattern' => 'Netflix',
            ])
            ->assertHasNoTableActionErrors();

        $transaction->refresh();
        $this->assertTrue($transaction->is_confirmed);
        $this->assertEquals($spend->id, $transaction->spend_id);

        $this->assertDatabaseHas('transaction_rules', [
            'pattern' => 'Netflix',
            'spend_id' => $spend->id,
            'spend_type' => 'spend',
        ]);
    }
}
