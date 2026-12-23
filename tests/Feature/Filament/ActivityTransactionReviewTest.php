<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\ActivityResource;
use App\Filament\Resources\ActivityResource\Pages\EditActivity;
use App\Filament\Resources\ActivityResource\RelationManagers\BankTransactionsRelationManager;
use App\Filament\Resources\ActivityResource\RelationManagers\SpendsRelationManager;
use App\Filament\Resources\SpendResource;
use App\Filament\Resources\SpendResource\Widgets\SpendDuringTrip;
use App\Models\Activity;
use App\Models\BankConnection;
use App\Models\Banking\BankFeedAccount;
use App\Models\Banking\BankTransaction;
use App\Models\User;
use App\Services\Banking\ActivityTransactionReview;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ActivityTransactionReviewTest extends TestCase
{
    #[Test]
    public function it_suggests_inclusive_purchase_dates_and_located_late_postings(): void
    {
        $this->actingAs(User::erik());
        $activity = Activity::factory()->withLocation('Istanbul', 41.0082, 28.9784)
            ->create(['start_date' => '2025-03-10', 'end_date' => '2025-03-15']);
        $connection = BankConnection::factory()->for(User::amy())->create();
        $feed = BankFeedAccount::factory()->for(User::amy())->for($connection, 'connection')->create(['source' => 'plaid', 'kind' => 'card']);
        $istanbul = ['city' => 'Istanbul', 'country' => 'TR', 'lat' => 41.015, 'lon' => 28.981];
        $firstDay = $this->transaction($feed, ['posted' => '2025-03-10 01:00:00']);
        $lastDay = $this->transaction($feed, ['posted' => '2025-03-15 23:59:59']);
        $authorized = $this->plaidTransaction($feed, '2025-03-20', '2025-03-14');
        $nearby = $this->plaidTransaction($feed, '2025-03-18', location: $istanbul);
        $preparation = $this->plaidTransaction($feed, '2025-03-11', '2025-03-08');
        $nearbyButBeforeTrip = $this->plaidTransaction($feed, '2025-03-09', location: $istanbul);
        $knownAfter = $this->plaidTransaction($feed, '2025-03-17', '2025-03-16', $istanbul);
        $tooLate = $this->plaidTransaction($feed, '2025-03-19', location: $istanbul);
        $farAway = $this->plaidTransaction($feed, '2025-03-17', location: ['lat' => 52.52, 'lon' => 13.405]);
        $noCoordinates = $this->plaidTransaction($feed, '2025-03-17', location: ['city' => 'Istanbul']);
        $statement = BankFeedAccount::factory()->for(User::erik())->create(['source' => 'file']);
        $file = $this->transaction($statement, ['posted' => '2025-03-11']);
        $filePurchasedDuringTrip = $this->transaction($statement, ['transacted_at' => '2025-03-15 18:00:00', 'posted' => '2025-03-20']);
        $credit = $this->transaction($feed, ['posted' => '2025-03-11', 'amount' => 20]);
        $pending = $this->transaction($feed, ['posted' => '2025-03-11', 'is_pending' => true]);
        $legacyTransfer = $this->transaction($feed, ['posted' => '2025-03-11', 'transfer_pair' => (string) Str::uuid()]);
        $householdTransfer = $this->transaction($feed, ['posted' => '2025-03-11', 'household_transfer_pair' => (string) Str::uuid()]);
        $outside = BankFeedAccount::factory()->create(['source' => 'plaid']);
        $unrelated = $this->transaction($outside, ['posted' => '2025-03-11']);

        $this->get(ActivityResource::getUrl('edit', ['record' => $activity]))->assertOk()->assertSee('Trip transactions');
        Livewire::test(BankTransactionsRelationManager::class, $this->relation($activity))
            ->assertCanSeeTableRecords([$firstDay, $lastDay, $authorized, $nearby, $file, $filePurchasedDuringTrip])
            ->assertCanNotSeeTableRecords([
                $preparation, $nearbyButBeforeTrip, $knownAfter, $tooLate, $farAway, $noCoordinates,
                $credit, $pending, $legacyTransfer, $householdTransfer, $unrelated,
            ])
            ->assertSee('Istanbul, TR')->assertSee('Nearby merchant')->assertSee('Trip dates')
            ->searchTable($nearby->description)
            ->assertCanSeeTableRecords([$nearby])->assertCanNotSeeTableRecords([$firstDay]);
    }

    #[Test]
    public function approval_denial_and_undo_control_the_trip_subtotals_without_creating_planned_spends(): void
    {
        $this->actingAs(User::erik());
        $activity = Activity::factory()->create(['start_date' => '2025-03-10', 'end_date' => '2025-03-15']);
        $otherTrip = Activity::factory()->create(['start_date' => '2025-03-10', 'end_date' => '2025-03-16']);
        $feed = BankFeedAccount::factory()->for(User::amy())->create(['source' => 'file']);
        $approved = $this->transaction($feed, ['posted' => '2025-03-13', 'amount' => -42.75]);
        $denied = $this->transaction($feed, ['posted' => '2025-03-14', 'amount' => -12.50]);
        $baseline = $activity->spends()->count();

        $review = Livewire::test(BankTransactionsRelationManager::class, $this->relation($activity))
            ->callTableAction('approve', $approved)
            ->callTableAction('deny', $denied)
            ->assertCanNotSeeTableRecords([$approved, $denied]);
        $this->assertDatabaseHas('activity_bank_transaction', [
            'activity_id' => $activity->id, 'bank_transaction_id' => $approved->id, 'approved' => true,
        ]);
        $this->assertDatabaseHas('activity_bank_transaction', [
            'activity_id' => $activity->id, 'bank_transaction_id' => $denied->id, 'approved' => false,
        ]);
        $this->assertSame($baseline, $activity->spends()->count());
        $this->assertNull($approved->fresh()->spend_id);
        Livewire::test(BankTransactionsRelationManager::class, $this->relation($otherTrip))
            ->assertCanSeeTableRecords([$denied])->assertCanNotSeeTableRecords([$approved]);
        $this->assertThrows(
            fn () => app(ActivityTransactionReview::class)->decide(User::erik(), $otherTrip, $approved, true),
            DomainException::class,
            'This transaction is no longer available for review.',
        );

        Livewire::test(SpendsRelationManager::class, $this->relation($activity))
            ->assertSee('Spend During Trip')->assertSee('$42.75');
        $activity->spends()->get()->each->delete();
        Livewire::test(SpendsRelationManager::class, $this->relation($activity))
            ->assertSee('Spend During Trip · $42.75');
        $this->get(SpendResource::getUrl('index'))->assertOk()->assertSeeLivewire(SpendDuringTrip::class);
        Livewire::test(SpendDuringTrip::class)->assertSee('Spend During Trip')->assertSee('$42.75');

        $approved->forceFill(['household_transfer_pair' => (string) Str::uuid()])->save();
        Livewire::test(SpendDuringTrip::class)->assertSee('$0.00');
        $approved->forceFill(['household_transfer_pair' => null])->save();

        $review->filterTable('review', 'denied')->assertCanSeeTableRecords([$denied])->assertCanNotSeeTableRecords([$approved])
            ->callTableAction('undo', $denied)
            ->filterTable('review', 'approved')->assertCanSeeTableRecords([$approved])->assertCanNotSeeTableRecords([$denied])
            ->callTableAction('undo', $approved)
            ->filterTable('review', 'possible')->assertCanSeeTableRecords([$approved, $denied]);
        $this->assertDatabaseCount('activity_bank_transaction', 0);
        Livewire::test(SpendDuringTrip::class)->assertSee('$0.00');
    }

    #[Test]
    public function other_administrators_cannot_review_or_total_household_transactions(): void
    {
        $admin = User::factory()->admin()->create();
        $activity = Activity::factory()->create(['start_date' => '2025-03-10', 'end_date' => '2025-03-15']);
        $householdFeed = BankFeedAccount::factory()->for(User::amy())->create(['source' => 'plaid']);
        $ownFeed = BankFeedAccount::factory()->for($admin)->create(['source' => 'file']);
        $household = $this->transaction($householdFeed, ['posted' => '2025-03-12', 'amount' => -211.87]);
        $own = $this->transaction($ownFeed, ['posted' => '2025-03-12', 'amount' => -15.23]);
        $activity->bankTransactions()->attach($household, ['approved' => true]);
        $this->actingAs($admin);

        Livewire::test(BankTransactionsRelationManager::class, $this->relation($activity))
            ->assertCanSeeTableRecords([$own])->assertCanNotSeeTableRecords([$household])
            ->callTableAction('approve', $own);
        $this->assertThrows(
            fn () => app(ActivityTransactionReview::class)->decide($admin, $activity, $household, true),
            ModelNotFoundException::class,
        );
        Livewire::test(SpendDuringTrip::class)->assertSee('$15.23')->assertDontSee('$211.87');
    }

    private function relation(Activity $activity): array
    {
        return ['ownerRecord' => $activity, 'pageClass' => EditActivity::class];
    }

    private function transaction(BankFeedAccount $feed, array $attributes): BankTransaction
    {
        return BankTransaction::factory()->for($feed, 'account')->create($attributes + [
            'amount' => -20, 'is_pending' => false, 'transacted_at' => null,
        ]);
    }

    private function plaidTransaction(BankFeedAccount $feed, string $posted, ?string $authorized = null, ?array $location = null): BankTransaction
    {
        $provider = $feed->connection->transactions()->create([
            'provider_id' => (string) Str::uuid(),
            'date' => $posted,
            'authorized_date' => $authorized,
            'payload' => ['location' => $location],
        ]);

        return $this->transaction($feed, ['posted' => $posted, 'plaid_transaction_id' => $provider->id]);
    }
}
