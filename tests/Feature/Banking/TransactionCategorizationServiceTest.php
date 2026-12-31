<?php

namespace Tests\Feature\Banking;

use App\Models\Banking\BankFeedAccount;
use App\Models\Banking\BankTransaction;
use App\Models\Payment;
use App\Models\Spend;
use App\Models\TransactionRule;
use App\Models\User;
use App\Services\Banking\TransactionCategorizationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TransactionCategorizationServiceTest extends TestCase
{
    use DatabaseTransactions;

    protected User $user;

    protected BankFeedAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->account = BankFeedAccount::factory()->create(['user_id' => $this->user->id]);
    }

    public function test_it_categorizes_transactions_using_rules(): void
    {
        $spend = Spend::factory()->create();
        TransactionRule::factory()->create([
            'pattern' => 'Netflix',
            'spend_type' => 'spend',
            'spend_id' => $spend->id,
        ]);

        $transaction = BankTransaction::factory()->create([
            'bank_feed_account_id' => $this->account->id,
            'description' => 'NETFLIX.COM PAYMENT',
            'spend_id' => null,
        ]);

        TransactionCategorizationService::categorize($this->user);

        $transaction->refresh();
        $this->assertEquals($spend->id, $transaction->spend_id);
        $this->assertEquals('spend', $transaction->spend_type);
        $this->assertFalse($transaction->is_confirmed);
    }

    public function test_it_categorizes_transactions_using_balance_match(): void
    {
        $spend = Spend::factory()->create();
        $paymentDate = Carbon::now()->day(15);

        // Create an unpaid payment for this month
        Payment::factory()->create([
            'spend_type' => 'spend',
            'spend_id' => $spend->id,
            'amount' => 123.45,
            'is_paid' => false,
            'paid_on' => $paymentDate,
        ]);

        $transaction = BankTransaction::factory()->create([
            'bank_feed_account_id' => $this->account->id,
            'amount' => -123.45,
            'posted' => $paymentDate->copy()->addDays(1),
            'spend_id' => null,
        ]);

        TransactionCategorizationService::categorize($this->user);

        $transaction->refresh();
        $this->assertEquals($spend->id, $transaction->spend_id);
        $this->assertEquals('spend', $transaction->spend_type);
        $this->assertFalse($transaction->is_confirmed);
    }

    public function test_it_does_not_match_if_already_paid(): void
    {
        $spend = Spend::factory()->create();
        $paymentDate = Carbon::now()->day(15);

        Payment::factory()->create([
            'spend_type' => 'spend',
            'spend_id' => $spend->id,
            'amount' => 123.45,
            'is_paid' => true,
            'paid_on' => $paymentDate,
        ]);

        $transaction = BankTransaction::factory()->create([
            'bank_feed_account_id' => $this->account->id,
            'amount' => -123.45,
            'posted' => $paymentDate->copy()->addDays(1),
            'spend_id' => null,
        ]);

        TransactionCategorizationService::categorize($this->user);

        $transaction->refresh();
        $this->assertNull($transaction->spend_id);
    }

    #[Test]
    public function test_it_does_not_match_if_outside_month(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 31)->midDay());
        $spend = Spend::factory()->create();
        $paymentDate = Carbon::now()->subMonthNoOverflow()->day(15);

        Payment::factory()->create([
            'spend_type' => 'spend',
            'spend_id' => $spend->id,
            'amount' => 123.45,
            'is_paid' => false,
            'paid_on' => $paymentDate,
        ]);

        $transaction = BankTransaction::factory()->create([
            'bank_feed_account_id' => $this->account->id,
            'amount' => -123.45,
            'posted' => Carbon::now()->day(1), // Current month
            'spend_id' => null,
        ]);

        TransactionCategorizationService::categorize($this->user);

        $transaction->refresh();
        $this->assertNull($transaction->spend_id);
    }
}
