<?php

namespace Tests\Feature;

use App\Jobs\DailyUpkeep;
use App\Jobs\DebitIFB;
use App\Jobs\GuessISB;
use App\Jobs\ZeroISB;
use App\Models\Payment;
use App\Models\Spend;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DailyUpkeepTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function daily_upkeep_runs_without_contacting_bank_connections(): void
    {
        // Prevent other jobs from running if they use classes that might not exist or need mocking
        Bus::fake([
            ZeroISB::class,
            DebitIFB::class,
            GuessISB::class,
        ]);

        Http::fake();

        $payment = Payment::factory()->for(Spend::factory()->bare()->noPayments(), 'spend')
            ->create(['paid_on' => today(), 'is_paid' => false]);
        DailyUpkeep::dispatch();

        $this->assertFalse($payment->fresh()->is_paid);

        Http::assertNothingSent();

        Bus::assertDispatched(ZeroISB::class);
        Bus::assertDispatched(DebitIFB::class);
        Bus::assertDispatched(GuessISB::class);
    }
}
