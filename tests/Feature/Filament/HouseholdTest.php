<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Banking;
use App\Filament\Pages\Household;
use App\Models\BankConnection;
use App\Models\Banking\BankFeedAccount as Feed;
use App\Models\Banking\BankInstitution;
use App\Models\Banking\BankTransaction as Transaction;
use App\Models\User;
use App\Services\Banking\PlaidClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HouseholdTest extends TestCase
{
    #[Test]
    public function visitors_and_other_administrators_cannot_open_the_household_dashboard(): void
    {
        $this->get(Household::getUrl())->assertRedirect();
        $this->actingAs(User::factory()->admin()->create())->get(Household::getUrl())->assertForbidden();
    }

    #[Test]
    public function the_manager_can_open_the_separate_dashboard(): void
    {
        $this->actingAs(User::erik())
            ->get(Household::getUrl())->assertOk()->assertSee('Household balances');
    }

    #[Test]
    public function old_payments_can_match_and_only_unambiguous_references_are_accepted_automatically(): void
    {
        $manager = User::erik();
        $account = Feed::factory()->for($manager)->for(BankInstitution::factory()->create(['name' => 'North Bank']), 'organization')
            ->create(['source' => 'file', 'kind' => 'account', 'name' => 'Household checking']);
        $card = Feed::factory()->for(User::amy())->for(BankInstitution::factory()->create(['name' => 'Chase']), 'organization')
            ->create(['source' => 'file', 'kind' => 'card', 'name' => 'Travel Card ••8842']);

        $bankDebit = $this->posted($account, 190, -350, 'ACH payment to CHASE');
        $bankCredit = $this->posted($card, 185, 350, 'Payment received');
        $accountDebit = $this->posted($account, 20, -90, 'Payment to card ending in 8842');
        $accountCredit = $this->posted($card, 19, 90, 'Payment received');
        $reverseDebit = $this->posted($account, 250, -180, 'Online bill pay');
        $reverseCredit = $this->posted($card, 249, 180, 'Payment from North Bank');
        $unreferenced = $this->posted($account, 283, -210, 'Online bill pay');
        $manualCredit = $this->posted($card, 282, 210, 'Payment received');
        $ambiguous = $this->posted($account, 31, -300, 'ACH payment to Chase');
        $this->posted($card, 30, 300, 'Payment received');
        $this->posted($card, 29, 300, 'Payment received');
        $differentAmount = $this->posted($account, 34, -220, 'ACH payment to Chase');
        $this->posted($card, 33, 221, 'Payment received');
        $differentDates = $this->posted($account, 34, -500, 'ACH payment to Chase');
        $this->posted($card, 28, 500, 'Payment received');
        foreach (range(1, 8) as $offset) {
            $amount = 600 + $offset;
            $this->posted($account, 35, -$amount, 'Online bill pay');
            $this->posted($card, 34, $amount, 'Payment received');
        }

        $household = Livewire::actingAs($manager)->test(Household::class)
            ->assertSeeHtml('wire:init="acceptMatchedPayments"')->call('acceptMatchedPayments')->assertHasNoErrors();

        foreach ([[$bankDebit, $bankCredit], [$accountDebit, $accountCredit], [$reverseDebit, $reverseCredit]] as [$debit, $credit]) {
            $pair = $debit->fresh()->household_transfer_pair;
            $this->assertNotNull($pair);
            $this->assertSame($pair, $credit->fresh()->household_transfer_pair);
            $this->assertNull($debit->fresh()->transfer_pair);
        }
        foreach ([$unreferenced, $ambiguous, $differentAmount, $differentDates] as $entry) {
            $this->assertNull($entry->fresh()->household_transfer_pair);
        }

        $household->call('undoPair', $bankDebit->fresh()->household_transfer_pair)->call('acceptMatchedPayments');
        $this->assertNull($bankDebit->fresh()->household_transfer_pair);
        $this->assertNull($bankCredit->fresh()->household_transfer_pair);
        $household->call('gotoPage', 2, 'paymentsPage');
        $this->assertContains($unreferenced->id, collect($household->viewData('pairs')->items())->pluck('0.id'));
        $household->call('pair', $unreferenced->id, $manualCredit->id)->assertHasNoErrors();
        $this->assertNotNull($unreferenced->fresh()->household_transfer_pair);
    }

    #[Test]
    public function the_dashboard_matches_between_profiles_without_reclassifying_legacy_activity(): void
    {
        $manager = User::erik();
        $wife = User::amy();
        $other = User::factory()->admin()->create();
        $account = Feed::factory()->for($manager)->create(['source' => 'file', 'kind' => 'account', 'name' => 'Erik Checking']);
        $card = Feed::factory()->for($wife)->create(['source' => 'file', 'kind' => 'card', 'name' => 'Amy Card']);
        $unrelated = Feed::factory()->for($other)->create(['source' => 'file', 'kind' => 'card', 'name' => 'Private card']);
        $manual = Feed::factory()->for($manager)->create(['name' => 'Manual checking']);
        $debit = Transaction::factory()->for($account, 'account')->create(['posted' => today()->subDays(3), 'amount' => -250]);
        $credit = Transaction::factory()->for($card, 'account')->create(['posted' => today(), 'amount' => 250]);
        $older = Transaction::factory()->for($card, 'account')->create(['posted' => today()->subDays(10), 'amount' => 250]);
        $private = Transaction::factory()->for($unrelated, 'account')->create(['posted' => today(), 'amount' => 250]);
        Transaction::factory()->for($card, 'account')->create(['posted' => today(), 'amount' => -45]);

        $this->actingAs($manager);
        $page = Livewire::test(Household::class)->assertSee('Erik Checking')->assertSee('Amy Card')->assertSee('$295.00')
            ->assertDontSee($unrelated->name)->assertDontSee($manual->name)
            ->call('pair', $debit->id, $private->id)->assertHasErrors('banking')
            ->call('pair', $debit->id, $older->id)->assertHasErrors('banking')
            ->call('pair', $debit->id, $credit->id)->assertHasNoErrors()->assertSee('Undo')->assertSee('$45.00');

        $pair = $debit->fresh()->household_transfer_pair;
        $this->assertNotNull($pair);
        $this->assertSame($pair, $credit->fresh()->household_transfer_pair);
        $this->assertNull($debit->fresh()->transfer_pair);
        $this->assertNull($credit->fresh()->transfer_pair);
        Livewire::test(Banking::class)->assertDontSee('Amy Card')->assertSee('$250.00');

        $page->call('undoPair', $pair)->assertSee('$295.00')->assertSee('Match payment');
        $this->assertNull($debit->fresh()->household_transfer_pair);
        $this->assertNull($credit->fresh()->household_transfer_pair);

        $page->call('pair', $debit->id, $credit->id)->assertHasNoErrors();
        $debit->update(['amount' => -251]);
        $this->assertNull($debit->fresh()->household_transfer_pair);
        $this->assertNull($credit->fresh()->household_transfer_pair);

        $page->set('profile', (string) $wife->id);
        $this->assertSame([$card->id], $page->viewData('feeds')->modelKeys());
        $page->assertDontSee('Private card');
    }

    #[Test]
    public function the_manager_can_link_and_sync_a_non_admin_profiles_accounts(): void
    {
        $manager = User::erik();
        $wife = User::amy();
        $other = User::factory()->create();
        $this->actingAs($manager);
        config(['plaid' => ['environment' => 'sandbox', 'client_id' => 'demo', 'secret' => 'server-only'] + config('plaid')]);
        config(['app.url' => 'https://erikgratz.com/']);
        $base = 'https://sandbox.plaid.com/';
        $session = ['finished_at' => now()->toIso8601String(), 'results' => ['item_add_results' => [[
            'institution' => ['institution_id' => 'ins_56', 'name' => 'Chase'], 'public_token' => 'public-test',
        ]]]];
        $accounts = ['item' => ['institution_id' => 'ins_56', 'item_id' => 'amy-item'], 'accounts' => [[
            'name' => 'Household card', 'type' => 'credit', 'account_id' => 'card', 'balances' => ['current' => 125, 'iso_currency_code' => 'USD'],
        ]]];
        $page = ['added' => [], 'modified' => [], 'removed' => [], 'accounts' => [], 'next_cursor' => 'next',
            'has_more' => false, 'transactions_update_status' => 'HISTORICAL_UPDATE_COMPLETE', 'request_id' => 'sync'];
        Http::preventStrayRequests();
        Http::fake([
            $base.'link/token/create' => Http::response(['link_token' => 'private-token', 'hosted_link_url' => 'https://secure.plaid.com/hl/123',
                'request_id' => 'link', 'expiration' => now()->addMinutes(15)->toIso8601String()]),
            $base.'link/token/get' => Http::response(['link_sessions' => [$session]]),
            $base.'item/public_token/exchange' => Http::response(['item_id' => 'amy-item', 'access_token' => 'amy-secret', 'request_id' => 'exchange']),
            $base.'transactions/sync' => fn () => Http::response($page),
            $base.'accounts/get' => fn () => Http::response($accounts),
            $base.'item/remove' => Http::response(['request_id' => 'remove']),
        ]);

        Livewire::test(Household::class)->call('startLink', $other->id)->assertNotFound();
        Http::assertNothingSent();
        Livewire::test(Household::class)->call('startLink', $wife->id)->assertRedirect('https://secure.plaid.com/hl/123');
        Http::assertSent(fn (Request $request): bool => $request->url() === $base.'link/token/create'
            && $request['user']['client_user_id'] === hash('sha256', 'user|'.$wife->id)
            && $request['hosted_link']['completion_redirect_uri'] === 'https://erikgratz.com/admin/household?plaid_return=1');
        $dashboard = Livewire::withQueryParams(['plaid_return' => '1'])->test(Household::class)
            ->assertSeeHtml('wire:init="finishLink(true)"')
            ->call('finishLink', true)->assertHasNoErrors()->assertSee('Household card')->assertDontSee('amy-secret');

        $connection = BankConnection::sole();
        $this->assertSame($wife->id, $connection->user->id);
        $this->assertSame('synced', $connection->status);
        $this->assertNull(session(PlaidClient::HOUSEHOLD_LINK_SESSION));
        $dashboard->call('syncBank', $connection->id)->assertHasNoErrors();
        $this->assertDatabaseCount('bank_feed_accounts', 1);
        $this->assertDatabaseHas('bank_feed_accounts', ['user_id' => $wife->id, 'bank_connection_id' => $connection->id, 'use_balance' => false]);
        $dashboard->call('disconnect', $connection->id)->assertHasNoErrors();
        $this->assertSame('disconnected', $connection->fresh()->status);
        $this->assertDatabaseHas('bank_feed_accounts', ['bank_connection_id' => $connection->id, 'available_for_sync' => false]);
    }

    private function posted(Feed $feed, int $daysAgo, int $amount, string $description): Transaction
    {
        return Transaction::factory()->for($feed, 'account')->create([
            'posted' => today()->subDays($daysAgo), 'amount' => $amount, 'description' => $description,
        ]);
    }
}
