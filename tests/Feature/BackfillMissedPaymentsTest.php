<?php

namespace Tests\Feature;

use App\Enums\CurrencyCode;
use App\Models\Payment;
use App\Models\Spend;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class BackfillMissedPaymentsTest extends TestCase
{
    #[Test]
    public function deployment_marks_unpaid_payments_in_the_regression_window_paid(): void
    {
        $this->travelTo(Carbon::parse('2026-12-28 14:00:00'));
        Http::preventStrayRequests();
        Http::fake([
            'api.frankfurter.dev/v1/2026-12-18*' => Http::response(['rates' => ['EUR' => 0.8]]),
        ]);

        $spend = Spend::factory()->bare()->noPayments()->create();
        $payments = Payment::factory()->for($spend, 'spend')->state(['is_paid' => false]);
        $before = $payments->create(['paid_on' => '2026-12-17']);
        $start = $payments->create(['paid_on' => '2026-12-18', 'currency' => CurrencyCode::EUR, 'amount' => 80]);
        $middle = $payments->create(['paid_on' => '2026-12-22']);
        $deploymentDay = $payments->create(['paid_on' => '2026-12-28']);
        $after = $payments->create(['paid_on' => '2026-12-29']);
        $undated = $payments->create(['paid_on' => null]);
        $alreadyPaid = $payments->create(['paid_on' => '2026-12-22', 'is_paid' => true, 'updated_at' => '2026-12-22 20:00:00']);
        $migration = require database_path('migrations/2026_12_23_192557_backfill_payments_missed_during_daily_upkeep_regression.php');

        $migration->up();

        $this->assertTrue($start->refresh()->is_paid);
        $this->assertSame(CurrencyCode::USD, $start->currency);
        $this->assertEqualsWithDelta(100.0, (float) $start->amount, 0.01);
        $this->assertTrue($middle->refresh()->is_paid);
        $this->assertTrue($deploymentDay->refresh()->is_paid);
        $this->assertFalse($before->refresh()->is_paid);
        $this->assertFalse($after->refresh()->is_paid);
        $this->assertFalse($undated->refresh()->is_paid);
        $this->assertTrue($alreadyPaid->refresh()->is_paid);
        $this->assertSame('2026-12-22 20:00:00', $alreadyPaid->updated_at->toDateTimeString());

        $this->travel(1)->hour();
        $migration->up();

        $this->assertSame('2026-12-28 14:00:00', $start->refresh()->updated_at->toDateTimeString());
        Http::assertSentCount(1);
    }
}
