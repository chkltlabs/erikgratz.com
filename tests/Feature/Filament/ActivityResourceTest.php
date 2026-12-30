<?php

namespace Tests\Feature\Filament;

use App\Enums\CurrencyCode;
use App\Filament\Resources\ActivityResource;
use App\Filament\Resources\ActivityResource\Widgets\ActivityTimelineChart;
use App\Filament\Resources\SpendResource;
use App\Models\Activity;
use App\Models\Payment;
use App\Models\Spend;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ActivityResourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::first() ?? User::factory()->create());
    }

    // -------------------------------
    // Activities - Resource
    // -------------------------------

    public function test_activity_index_renders()
    {
        $this->get(ActivityResource::getUrl('index'))->assertSuccessful();
    }

    public function test_activity_create_renders()
    {
        $this->get(ActivityResource::getUrl('create'))->assertSuccessful();
    }

    public function test_activity_edit_renders()
    {
        $this->get(ActivityResource::getUrl('edit', [
            'record' => Activity::factory()->create(),
        ]))->assertSuccessful();
    }

    public function test_activity_can_list()
    {
        Activity::all()->each->delete();
        $model = Activity::factory()->count(2)->create();

        Livewire::test(ActivityResource\Pages\ListActivities::class)
            ->filterTable('archived', null)
            ->assertCanSeeTableRecords($model);
    }

    private static function filler(array $data): array
    {
        return (new ActivityResource\Pages\EditActivity)->mutateFormDataBeforeFill($data);
    }

    public function test_activity_can_create()
    {
        $model = Activity::factory()->make();
        Livewire::test(ActivityResource\Pages\CreateActivity::class)
            ->fillForm(self::filler($model->toArray()))
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertDatabaseHas($model->getTable(), $model->toArray());
    }

    public function test_activity_edit_fills_form()
    {
        $model = Activity::factory()->create();
        Livewire::test(ActivityResource\Pages\EditActivity::class, [
            'record' => $model->id,
        ])
            ->assertFormSet($model->toArray());
    }

    public function test_activity_can_edit()
    {
        $model = Activity::factory()->create();
        $new = Activity::factory()->make();
        Livewire::test(ActivityResource\Pages\EditActivity::class, [
            'record' => $model->id,
        ])
            ->fillForm(self::filler($new->toArray()))
            ->call('save')
            ->assertHasNoFormErrors();
        $arr = $new->toArray();
        $this->assertDatabaseHas($new->getTable(), $arr);
    }

    public function test_activity_can_delete()
    {
        $model = Activity::factory()->create();
        Livewire::test(ActivityResource\Pages\EditActivity::class, [
            'record' => $model->id,
        ])
            ->callAction('delete')
            ->assertHasNoFormErrors();
        $this->assertDatabaseMissing($model->getTable(), $model->toArray());
    }

    public function test_activity_edit_shows_inclusive_day_count_near_dates()
    {
        $model = Activity::factory()->create([
            'start_date' => '2026-01-01',
            'end_date' => '2026-01-10',
        ]);

        $this->assertSame('10 days', ActivityResource::dayCountLabel('01/01/2026 - 10/01/2026'));
        $this->assertSame('1 day', ActivityResource::dayCountLabel('01/01/2026 - 01/01/2026'));
        $this->assertNull(ActivityResource::dayCountLabel(null));

        Livewire::test(ActivityResource\Pages\EditActivity::class, [
            'record' => $model->id,
        ])
            ->assertSee('10 days')
            ->assertSee('inclusive of the first and last day');
    }

    public function test_activity_edit_has_adjacent_navigation()
    {
        Activity::query()->delete();

        $first = Activity::factory()->create();
        $middle = Activity::factory()->create();
        $last = Activity::factory()->create();

        Livewire::test(ActivityResource\Pages\EditActivity::class, [
            'record' => $middle->id,
        ])
            ->assertActionEnabled('previous')
            ->assertActionEnabled('next')
            ->assertActionHasUrl('previous', ActivityResource::getUrl('edit', ['record' => $first]))
            ->assertActionHasUrl('next', ActivityResource::getUrl('edit', ['record' => $last]));

        Livewire::test(ActivityResource\Pages\EditActivity::class, [
            'record' => $first->id,
        ])
            ->assertActionDisabled('previous')
            ->assertActionEnabled('next')
            ->assertActionHasUrl('next', ActivityResource::getUrl('edit', ['record' => $middle]));

        Livewire::test(ActivityResource\Pages\EditActivity::class, [
            'record' => $last->id,
        ])
            ->assertActionEnabled('previous')
            ->assertActionDisabled('next')
            ->assertActionHasUrl('previous', ActivityResource::getUrl('edit', ['record' => $middle]));
    }

    // -------------------------------
    // Spends - Resource
    // -------------------------------

    public function test_spend_index_renders()
    {
        $this->get(SpendResource::getUrl('index'))->assertSuccessful();
    }

    public function test_spend_create_renders()
    {
        $this->get(SpendResource::getUrl('create'))->assertSuccessful();
    }

    public function test_spend_edit_renders()
    {
        $this->get(SpendResource::getUrl('edit', [
            'record' => Spend::factory()->create(),
        ]))->assertSuccessful();
    }

    public function test_spend_can_list()
    {
        Spend::all()->each->delete();
        $model = Spend::factory()->count(2)->create();

        Livewire::test(SpendResource\Pages\ListSpends::class)
            ->assertCanSeeTableRecords($model);
    }

    #[Test]
    public function trip_summary_timeline_and_activity_list_share_totals_for_usd_and_three_foreign_currencies(): void
    {
        $this->travelTo('2026-12-30 12:00:00');
        Http::preventStrayRequests();
        Http::fake([
            'api.frankfurter.dev/v1/2026-12-30*' => Http::response([
                'rates' => ['MYR' => 4, 'EUR' => 0.8, 'CAD' => 1.25],
            ]),
        ]);
        $trip = Activity::factory()->withoutAfterCreating()->create([
            'name' => 'Winter Trip',
            'start_date' => '2026-12-30',
            'end_date' => '2027-01-08',
        ]);
        $spends = Spend::factory()->noPayments()->for($trip);
        $hotel = $spends->create(['name' => 'Hotel']);
        $train = $spends->create(['name' => 'Train']);
        $taxi = $spends->create(['name' => 'Taxi']);
        $refund = $spends->create(['name' => 'Refund', 'is_income' => true]);
        Payment::factory()->for($hotel, 'spend')->create(['currency' => CurrencyCode::USD, 'amount' => 800, 'is_paid' => true]);
        $unpaid = Payment::factory()->state([
            'is_paid' => false,
            'paid_on' => '2027-01-15',
        ]);
        $unpaid->count(2)->for($hotel, 'spend')->create(['currency' => CurrencyCode::MYR, 'amount' => 100.02]);
        $unpaid->for($train, 'spend')->create(['currency' => CurrencyCode::EUR, 'amount' => 80]);
        $unpaid->for($taxi, 'spend')->create(['currency' => CurrencyCode::CAD, 'amount' => 50]);
        $unpaid->for($refund, 'spend')->create(['currency' => CurrencyCode::MYR, 'amount' => 20]);
        Payment::factory()->for(Spend::factory()->bare()->noPayments(), 'spend')->create(['amount' => 99]);

        Livewire::test(ActivityResource\RelationManagers\SpendsRelationManager::class, [
            'ownerRecord' => $trip,
            'pageClass' => ActivityResource\Pages\EditActivity::class,
        ])
            ->assertTableColumnFormattedStateSet('amount', '$850.02', $hotel)
            ->assertTableColumnFormattedStateSet('amount', '$100.00', $train)
            ->assertTableColumnFormattedStateSet('amount', '$40.00', $taxi)
            ->assertTableColumnFormattedStateSet('amount', '$5.00', $refund)
            ->assertTableColumnSummarySet('amount', 'net_spend', 985.02)
            ->assertSee('$985.02')
            ->searchTable('Refund')
            ->assertTableColumnSummarySet('amount', 'net_spend', -5);

        $series = Livewire::test(ActivityTimelineChart::class)->assertSuccessful()->get('options.series');
        foreach (['Paid', 'Unpaid'] as $name) {
            $segment = collect($series)->sole('name', $name);
            $tooltip = collect($segment['data'])->sole('name', $trip->name);
            $this->assertSame(800.0, $tooltip['paid']);
            $this->assertSame(190.02, $tooltip['unpaid']);
            $this->assertSame(985.02, $tooltip['total_spend']);
        }

        Livewire::test(ActivityResource\Pages\ListActivities::class)
            ->assertTableColumnFormattedStateSet('total_spend', '$985.02', $trip)
            ->assertTableColumnFormattedStateSet('normalized_total_spend', '$98.50', $trip);
    }

    public function test_spend_can_create()
    {
        $model = Spend::factory()->make();
        Livewire::test(SpendResource\Pages\CreateSpend::class)
            ->fillForm($model->toArray())
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertDatabaseHas($model->getTable(), $model->toArray());
    }

    public function test_spend_edit_fills_form()
    {
        $model = Spend::factory()->create();
        Livewire::test(SpendResource\Pages\EditSpend::class, [
            'record' => $model->id,
        ])
            ->assertFormSet($model->toArray());
    }

    public function test_spend_can_edit()
    {
        $model = Spend::factory()->create();
        $new = Spend::factory()->make();
        Livewire::test(SpendResource\Pages\EditSpend::class, [
            'record' => $model->id,
        ])
            ->fillForm($new->toArray())
            ->call('save')
            ->assertHasNoFormErrors();
        $arr = $new->toArray();
        $this->assertDatabaseHas($new->getTable(), $arr);
    }

    public function test_spend_can_delete()
    {
        $model = Spend::factory()->create();
        Livewire::test(SpendResource\Pages\EditSpend::class, [
            'record' => $model->id,
        ])
            ->callAction('delete')
            ->assertHasNoFormErrors();
        $this->assertDatabaseMissing($model->getTable(), $model->toArray());
    }
}
