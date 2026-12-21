<?php

namespace Tests\Feature\Services\Banking;

use App\Filament\Pages\Banking;
use App\Models\SimpleFin\SimpleFinAccount as Feed;
use App\Models\SimpleFin\SimpleFinTransaction as Transaction;
use App\Models\User;
use App\Services\Banking\Reconciliation;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ReconciliationTest extends TestCase
{
    #[Test]
    public function matching_a_payment_removes_both_sides_from_activity_and_is_reversible(): void
    {
        $this->travelTo(now()->setDate(2026, 9, 15));
        $user = User::factory()->admin()->create();
        $this->actingAs($user);
        $account = Feed::factory()->for($user)->create(['source' => 'file', 'kind' => 'account']);
        $card = Feed::factory()->for($user)->create(['source' => 'file', 'kind' => 'card']);
        $debit = Transaction::factory()->for($account, 'account')->create(['posted' => today()->subDays(3), 'amount' => -240]);
        $credit = Transaction::factory()->for($card, 'account')->create(['posted' => today(), 'amount' => 240]);
        $other = Transaction::factory()->for($card, 'account')->create(['posted' => today()->subDays(12), 'amount' => 240]);
        Transaction::factory()->for($card, 'account')->create(['posted' => today(), 'amount' => -9, 'is_pending' => true]);
        foreach ([0, 1, 2] as $month) {
            Transaction::factory()->for($card, 'account')->create(['posted' => today()->subMonths($month), 'amount' => -15, 'payee' => 'Example media']);
        }
        $service = app(Reconciliation::class);
        $this->assertSame(255.0, $service->summary($user)['spending']);
        $page = Livewire::test(Banking::class)->assertSee('Example media')
            ->call('pair', $debit->id, $other->id)->assertHasErrors('banking')
            ->call('pair', $debit->id, $credit->id)->assertHasNoErrors()->assertSee('Undo');

        $this->assertSame(15.0, $service->summary($user)['spending']);
        $this->assertSame(4, Transaction::postedActivity()->count());
        $this->assertSame($debit->fresh()->transfer_pair, $credit->fresh()->transfer_pair);
        $page->call('undoPair', $debit->fresh()->transfer_pair)->assertSee('Match payment');
        $this->assertSame(6, Transaction::postedActivity()->count());
    }
}
