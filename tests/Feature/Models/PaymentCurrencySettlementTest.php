<?php

namespace Tests\Feature\Models;

use App\Enums\CurrencyCode;
use App\Jobs\DailyUpkeep;
use App\Jobs\DebitIFB;
use App\Jobs\GuessISB;
use App\Jobs\ZeroISB;
use App\Models\Payment;
use App\Models\Spend;
use App\Services\Currency\ExchangeRateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class PaymentCurrencySettlementTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    #[Test]
    public function marking_foreign_payment_paid_converts_amount_using_paid_on_date_rate(): void
    {
        Http::fake([
            'api.frankfurter.dev/v1/2024-06-01*' => Http::response([
                'amount' => 1,
                'base' => 'USD',
                'date' => '2024-06-01',
                'rates' => ['CAD' => 1.25],
            ]),
        ]);

        $payment = Payment::factory()->create([
            'spend_type' => getMorphAliasForClass(Spend::class),
            'spend_id' => Spend::factory()->bare()->noPayments()->create()->id,
            'currency' => CurrencyCode::CAD,
            'amount' => 125,
            'is_paid' => false,
            'paid_on' => '2024-06-01',
        ]);

        $payment->update(['is_paid' => true]);

        $payment->refresh();

        $this->assertSame(CurrencyCode::USD, $payment->currency);
        $this->assertEqualsWithDelta(100.0, (float) $payment->amount, 0.01);
    }

    #[Test]
    public function daily_upkeep_settles_foreign_payments_due_today(): void
    {
        $this->travelTo(Carbon::parse('2024-06-01 20:00:00'));
        Bus::fake([ZeroISB::class, DebitIFB::class, GuessISB::class]);
        Http::preventStrayRequests();

        Http::fake([
            'api.frankfurter.dev/v1/2024-06-01*' => Http::response([
                'amount' => 1,
                'base' => 'USD',
                'date' => '2024-06-01',
                'rates' => ['EUR' => 0.8],
            ]),
        ]);

        $payment = Payment::factory()->create([
            'spend_type' => getMorphAliasForClass(Spend::class),
            'spend_id' => Spend::factory()->bare()->noPayments()->create()->id,
            'currency' => CurrencyCode::EUR,
            'amount' => 80,
            'is_paid' => false,
            'paid_on' => '2024-06-01',
        ]);

        DailyUpkeep::dispatchSync();

        $payment->refresh();

        $this->assertTrue($payment->is_paid);
        $this->assertSame(CurrencyCode::USD, $payment->currency);
        $this->assertEqualsWithDelta(100.0, (float) $payment->amount, 0.01);
    }

    #[Test]
    public function daily_upkeep_leaves_a_payment_unpaid_when_currency_settlement_fails(): void
    {
        $this->travelTo(Carbon::parse('2024-06-01 20:00:00'));
        $payment = Payment::factory()->for(Spend::factory()->bare()->noPayments(), 'spend')->create([
            'currency' => CurrencyCode::EUR,
            'amount' => 80,
            'is_paid' => false,
            'paid_on' => '2024-06-01',
        ]);
        $this->mock(ExchangeRateService::class)
            ->shouldReceive('convertToUsd')->once()->andThrow(new RuntimeException('Exchange rate unavailable'));

        $this->assertThrows(fn () => DailyUpkeep::dispatchSync(), RuntimeException::class, 'Exchange rate unavailable');

        $this->assertDatabaseHas(Payment::class, [
            'id' => $payment->id,
            'is_paid' => false,
            'currency' => CurrencyCode::EUR->value,
            'amount' => 80,
        ]);
    }

    #[Test]
    public function unpaid_foreign_payment_amount_in_usd_uses_latest_rate(): void
    {
        Http::fake([
            'api.frankfurter.dev/*' => Http::response([
                'amount' => 1,
                'base' => 'USD',
                'date' => now()->toDateString(),
                'rates' => ['CAD' => 1.25],
            ]),
        ]);

        $payment = Payment::factory()->create([
            'spend_type' => getMorphAliasForClass(Spend::class),
            'spend_id' => Spend::factory()->bare()->noPayments()->create()->id,
            'currency' => CurrencyCode::CAD,
            'amount' => 125,
            'is_paid' => false,
        ]);

        app(ExchangeRateService::class)->ensureRatesForDate(
            now()->toDateString(),
            ['CAD'],
        );

        $this->assertEqualsWithDelta(100.0, $payment->amountInUsd(), 0.01);
    }
}
