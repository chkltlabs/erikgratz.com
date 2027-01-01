<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Enums\AccountType;
use App\Enums\BenefitTrackingMode;
use App\Enums\Period;
use App\Events\ContactReqCreated;
use App\Filament\Pages\Dashboard;
use App\Filament\Resources\CardResource\Widgets\SpentPayingSaving;
use App\Filament\Resources\Contacts\Pages\ManageContacts;
use App\Filament\Widgets\PendingReviewTransactions;
use App\Filament\Widgets\SpendsThisMonth;
use App\Models\Account;
use App\Models\Banking\BankTransaction;
use App\Models\Card;
use App\Models\CardBenefit;
use App\Models\Contact;
use App\Models\LoanAgainstSavings;
use App\Models\Payment;
use App\Models\PeriodicSpend;
use App\Models\Spend;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    #[Test]
    public function admin_access_is_explicit_and_secrets_are_hidden(): void
    {
        $this->get('/admin')->assertRedirect(route('filament.admin.auth.login'));
        $user = User::factory()->create();
        $this->actingAs($user)->get('/admin')->assertForbidden();
        $this->getJson(route('admin.location-search', ['q' => 'Berlin']))->assertForbidden();

        $panel = filament()->getPanel('admin');
        $this->assertFalse($panel->isMultiFactorAuthenticationRequired());
        $this->app->detectEnvironment(fn () => 'production');
        $this->assertTrue($panel->isMultiFactorAuthenticationRequired());
        $this->app->detectEnvironment(fn () => 'testing');

        $admin = User::factory()->admin()->create();
        $admin->saveAppAuthenticationSecret('test-secret');
        $this->assertNotSame('test-secret', $admin->getRawOriginal('app_authentication_secret'));
        $this->assertArrayNotHasKey('app_authentication_secret', $admin->toArray());
    }

    #[Test]
    public function all_dashboard_views_render_without_an_owner_or_bank_feed(): void
    {
        User::erik()->update(['email' => 'absent@example.org']);
        $this->actingAs(User::factory()->admin()->create());
        foreach (Dashboard::SECTIONS as $key => $label) {
            $this->get('/admin?view='.$key)->assertOk()->assertSee($label)->assertSee('eg-preferences');
        }
        $this->get('/admin?view=unknown')->assertOk()->assertSee('You’re caught up.');
    }

    #[Test]
    public function today_prioritizes_unconfirmed_payments_matching_credits_and_unread_requests(): void
    {
        Event::fake([ContactReqCreated::class]);
        $this->travelTo(now()->setDate(2026, 6, 12));
        $owner = User::erik();
        $owner->update(['monthly_pay' => 4400]);
        $this->actingAs($owner);
        Account::factory()->for($owner)->create(['type' => AccountType::Checking, 'balance' => 2600]);
        $card = Card::factory()->for($owner)->create([
            'name' => 'Travel card', 'due_date' => 16, 'balance' => 1820, 'pending' => 0,
            'interest_saving_balance' => 1820, 'interest_free_balance' => 0, 'interest_free_balance_payment' => 0,
        ]);
        LoanAgainstSavings::factory()->create(['card_id' => $card->id, 'paid_on' => today()->addDay(), 'balance' => 250]);
        $spend = Spend::factory()->bare()->noPayments()->create(['name' => 'Internet bill']);
        $late = Payment::factory()->for($card)->for($spend, 'spend')->create(['paid_on' => today()->subDay(), 'is_paid' => false, 'amount' => 85]);
        $early = Payment::factory()->for($card)->for($spend, 'spend')->create(['paid_on' => today()->addDays(2), 'is_paid' => true]);
        CardBenefit::factory()->for($card)->create(['benefit' => 'Hotel credit', 'next_refresh_at' => today()->addDays(3), 'value' => 75]);
        CardBenefit::factory()->for($card)->create(['benefit' => 'Ignored perk', 'next_refresh_at' => today()->addDay(), 'tracking_mode' => BenefitTrackingMode::Ignore]);
        $contact = Contact::factory()->create(['name' => 'Jordan Lee', 'message' => 'Backend role']);
        $match = BankTransaction::factory()->for($spend, 'spend')->create(['is_confirmed' => false]);

        $this->get('/admin')->assertOk()->assertSee('Verify 1 payment')->assertSee('Internet bill')
            ->assertSee('Hotel credit')->assertDontSee('Ignored perk')->assertSee('Read 1 new inquiry')
            ->assertSee('Review 1 bank transaction')->assertSee('$2,730.00')->assertSee('$1,820.00')->assertSee('$250.00');
        $this->get('/admin?view=travel')->assertOk()->assertSee('Hotel credit')->assertDontSee('Ignored perk');
        $this->get('/admin?view=review')->assertOk()->assertSee('Jordan Lee');
        $this->get('/admin?view=flow')->assertOk()->assertSee('Three-month forecast')->assertSee('$4,400.00');

        $payments = Livewire::test(SpendsThisMonth::class)
            ->assertTableColumnStateSet('is_paid', 'Past due · Unconfirmed', record: $late)
            ->assertTableColumnStateSet('is_paid', 'Confirmed', record: $early)
            ->callTableAction('confirmPayment', $late)->assertHasNoTableActionErrors();
        $this->assertTrue($late->refresh()->is_paid);

        Livewire::test(ManageContacts::class)
            ->call('updateTableColumnState', 'status', (string) $contact->id, 'reviewed');
        $this->assertSame('reviewed', $contact->fresh()->status);
        $this->get('/admin')->assertDontSee('Verify 1 payment')->assertDontSee('Read 1 new inquiry');

        $payments->callTableAction('undoPayment')->assertHasNoTableActionErrors();
        $this->assertFalse($late->refresh()->is_paid);

        $widget = Livewire::test(PendingReviewTransactions::class)->callTableAction('confirm', $match);
        $this->assertTrue($match->refresh()->is_confirmed);
        $widget->callTableAction('undoConfirm')->assertHasNoTableActionErrors();
        $this->assertFalse($match->refresh()->is_confirmed);
    }

    #[Test]
    public function today_and_cash_flow_include_one_time_income_alongside_expected_pay(): void
    {
        $this->travelTo('2027-01-05');
        $owner = User::erik();
        $owner->update(['monthly_pay' => 4000]);
        $this->actingAs($owner);
        Account::factory()->for($owner)->create(['type' => AccountType::Checking, 'balance' => 1000]);
        $income = Spend::factory()->bare()->noPayments()->create(['name' => 'Travel refund', 'is_income' => true]);
        Payment::factory()->for($income, 'spend')->create([
            'paid_on' => '2027-01-22', 'is_paid' => false, 'amount' => 123.45, 'card_id' => null,
        ]);

        $this->get('/admin')->assertOk()->assertSeeTextInOrder(['January outlook', '$3,123.45']);
        $this->get('/admin?view=flow')->assertOk()->assertSeeTextInOrder([
            'Expected income', '$2,123.45', '$4,000.00', '$4,000.00',
            'Remaining', '$3,123.45', '$4,000.00', '$4,000.00',
            'Jan · One-time income', 'Travel refund', '$123.45',
        ]);
    }

    #[Test]
    public function recurring_confirmation_is_reversible_and_expires_next_cycle(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $this->travelTo(now()->setDate(2026, 1, 31));
        $plan = PeriodicSpend::factory()->create([
            'period' => Period::Monthly, 'start_date' => '2025-01-01', 'end_date' => '2027-01-01',
        ]);
        $charge = Payment::factory()->for($plan, 'spend')->create(['paid_on' => '2025-01-31', 'is_paid' => false]);
        $this->assertSame(['Jan', 'Feb', 'Mar'], array_keys(SpentPayingSaving::getMoneyData()));
        $table = Livewire::test(SpendsThisMonth::class)->callTableAction('confirmPayment', $charge);
        $this->assertTrue($charge->refresh()->isConfirmed());
        $this->assertFalse($charge->is_paid);
        $table->callTableAction('undo', $charge);
        $this->assertFalse($charge->refresh()->isConfirmed());
        $charge->confirmPayment();
        $this->travelTo(now()->setDate(2026, 2, 28));
        $this->assertSame('Due today', $charge->refresh()->paymentStatus());
    }
}
