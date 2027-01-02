<?php

namespace Tests\Feature;

use App\Jobs\DailyUpkeep;
use App\Jobs\DebitIFB;
use App\Jobs\GuessISB;
use App\Jobs\ZeroISB;
use App\Models\Card;
use App\Models\Payment;
use App\Models\Spend;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DailyUpkeepTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_manual_card_keeps_the_estimate_and_one_installment_when_the_statement_day_exceeds_the_month(): void
    {
        $this->travelTo('2026-02-28');
        $card = Card::factory()->create([
            'statement_date' => 31, 'due_date' => 24, 'interest_saving_balance' => 0,
            'balance' => 800, 'pending' => 25, 'interest_free_balance' => 300, 'interest_free_balance_payment' => 50,
        ]);

        DebitIFB::dispatchSync();
        DebitIFB::dispatchSync();
        GuessISB::dispatchSync();

        $this->assertSame(250.0, $card->refresh()->interest_free_balance);
        $this->assertSame(575.0, $card->interest_saving_balance);

        $this->travelTo('2026-03-24');
        ZeroISB::dispatchSync();
        $this->assertSame(225.0, $card->refresh()->balance);
        $this->assertSame(0.0, $card->interest_saving_balance);
        $this->assertNull($card->estimated_isb);
    }

    #[Test]
    public function daily_upkeep_marks_payments_paid_on_their_scheduled_date_without_contacting_bank_connections(): void
    {
        $this->travelTo(Carbon::parse('2026-12-23 20:00:00'));

        // Prevent other jobs from running if they use classes that might not exist or need mocking
        Bus::fake([
            ZeroISB::class,
            DebitIFB::class,
            GuessISB::class,
        ]);

        Http::fake();

        $spend = Spend::factory()->bare()->noPayments()->create();
        $payments = Payment::factory()->for($spend, 'spend')->state(['is_paid' => false]);
        $due = $payments->create(['paid_on' => '2026-12-23']);
        $overdue = $payments->create(['paid_on' => '2026-12-22']);
        $future = $payments->create(['paid_on' => '2026-12-24']);
        $undated = $payments->create(['paid_on' => null]);

        DailyUpkeep::dispatchSync();

        $this->assertTrue($due->refresh()->is_paid);
        $this->assertFalse($overdue->refresh()->is_paid);
        $this->assertFalse($future->refresh()->is_paid);
        $this->assertFalse($undated->refresh()->is_paid);

        Http::assertNothingSent();

        Bus::assertDispatched(ZeroISB::class);
        Bus::assertDispatched(DebitIFB::class);
        Bus::assertDispatched(GuessISB::class);
    }
}
