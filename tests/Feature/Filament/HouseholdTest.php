<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Banking;
use App\Filament\Pages\Household;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\Banking\BankFeedAccount as Feed;
use App\Models\Banking\BankInstitution;
use App\Models\Banking\BankTransaction as Transaction;
use App\Models\Card;
use App\Models\User;
use App\Services\Banking\PlaidClient;
use Dom\HTMLDocument;
use Filament\Forms\Components\Toggle;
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

        $household->callAction('undoPayment', arguments: ['pair' => $bankDebit->fresh()->household_transfer_pair])
            ->assertNotified('Payment match undone')->call('acceptMatchedPayments');
        $this->assertNull($bankDebit->fresh()->household_transfer_pair);
        $this->assertNull($bankCredit->fresh()->household_transfer_pair);
        $household->call('gotoPage', 2, 'paymentsPage');
        $this->assertContains($unreferenced->id, collect($household->viewData('pairs')->items())->pluck('0.id'));
        $household->callAction('matchPayment', arguments: ['debit' => $unreferenced->id, 'credit' => $manualCredit->id])
            ->assertNotified('Payment matched');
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
            ->assertDontSee($unrelated->name)->assertDontSee($manual->name);
        $this->assertRendersAction($page->html(), 'Match payment', 'matchPayment', [$debit->id, $credit->id]);
        $page->callAction('matchPayment', arguments: ['debit' => $debit->id, 'credit' => $private->id])
            ->assertNotified('These transactions no longer match. Review the latest suggestions.');
        $page->callAction('matchPayment', arguments: ['debit' => $debit->id, 'credit' => $older->id])
            ->assertNotified('These transactions no longer match. Review the latest suggestions.');
        $this->assertNull($debit->fresh()->household_transfer_pair);

        $arguments = ['debit' => $debit->id, 'credit' => $credit->id];
        $page->callAction('matchPayment', arguments: $arguments)->assertHasNoErrors()
            ->assertNotified('Payment matched')->assertSee('$45.00');

        $pair = $debit->fresh()->household_transfer_pair;
        $this->assertNotNull($pair);
        $this->assertSame($pair, $credit->fresh()->household_transfer_pair);
        $this->assertNull($debit->fresh()->transfer_pair);
        $this->assertNull($credit->fresh()->transfer_pair);
        Livewire::test(Banking::class)->assertDontSee('Amy Card')->assertSee('$250.00');

        $this->assertRendersAction($page->html(), 'Undo match', 'undoPayment', [$pair]);
        $page->callAction('undoPayment', arguments: ['pair' => $pair])
            ->assertNotified('Payment match undone')->assertSee('$295.00')->assertSee('Match payment');
        $this->assertNull($debit->fresh()->household_transfer_pair);
        $this->assertNull($credit->fresh()->household_transfer_pair);

        $page->callAction('matchPayment', arguments: $arguments)->assertHasNoErrors();
        $debit->update(['amount' => -251]);
        $this->assertNull($debit->fresh()->household_transfer_pair);
        $this->assertNull($credit->fresh()->household_transfer_pair);

        $page->set('profile', (string) $wife->id);
        $this->assertSame([$card->id], $page->viewData('feeds')->modelKeys());
        $page->assertDontSee('Private card');
    }

    #[Test]
    public function the_manager_can_map_publish_and_unlink_a_household_members_card(): void
    {
        $member = User::amy();
        $card = Card::factory()->for($member)->create(['name' => 'Manual travel card', 'balance' => 25, 'pending' => 10]);
        $feed = $this->linkedFeed($member, ['kind' => 'card']);
        Transaction::factory()->for($feed, 'account')->create(['amount' => -9, 'is_pending' => true]);
        $target = 'card:'.$card->id;
        $arguments = ['feed' => $feed->id];
        $page = Livewire::actingAs(User::erik())->test(Household::class);
        $this->assertRendersAction($page->html(), 'Map balance', 'mapBalance', [$feed->id]);

        $page->mountAction('mapBalance', $arguments)
            ->assertSchemaStateSet(['target' => null, 'use_balance' => false])
            ->fillForm(['target' => $target])
            ->callMountedAction()->assertHasNoActionErrors()->assertNotified('Balance settings saved')
            ->assertSee($card->name)->assertSee('Mapped');
        $this->assertTrue($feed->fresh()->associated->is($card));
        $this->assertFalse($feed->fresh()->use_balance);
        $this->assertEquals(25, $card->fresh()->balance);
        $this->assertEquals(10, $card->fresh()->pending);

        $page->mountAction('mapBalance', $arguments)
            ->assertSchemaStateSet(['target' => $target, 'use_balance' => false])
            ->fillForm(['use_balance' => true])
            ->callMountedAction()->assertHasNoActionErrors()->assertSee('Updates dashboard');
        $this->assertTrue($feed->fresh()->use_balance);
        $this->assertEquals(125, $card->fresh()->balance);
        $this->assertEquals(9, $card->fresh()->pending);

        $page->mountAction('mapBalance', $arguments)
            ->assertSchemaStateSet(['target' => $target, 'use_balance' => true])
            ->fillForm(['use_balance' => false])
            ->callMountedAction()->assertHasNoActionErrors()->assertSee('Mapped');
        $this->assertTrue($feed->fresh()->associated->is($card));
        $this->assertFalse($feed->fresh()->use_balance);

        $page->mountAction('mapBalance', $arguments)->fillForm(['target' => null])
            ->callMountedAction()->assertHasNoActionErrors()->assertDontSee($card->name);
        $this->assertNull($feed->fresh()->associated_id);
        $this->assertFalse($feed->fresh()->use_balance);
        $this->assertEquals(125, $card->fresh()->balance);
    }

    #[Test]
    public function balance_mapping_uses_the_feeds_owner_account_type_and_currency(): void
    {
        $manager = User::erik();
        $member = User::amy();
        $account = Account::factory()->for($member)->create(['display_name' => 'Household savings', 'balance' => 50]);
        $managersAccount = Account::factory()->for($manager)->create(['display_name' => 'Other profile savings']);
        $foreignAccount = Account::factory()->for($member)->create(['display_name' => 'Euro savings', 'currency' => 'EUR']);
        $card = Card::factory()->for($member)->create();
        $feed = $this->linkedFeed($member, ['kind' => 'account']);
        $arguments = ['feed' => $feed->id];
        $page = Livewire::actingAs($manager)->test(Household::class)->mountAction('mapBalance', $arguments);

        foreach (['account:'.$managersAccount->id, 'account:'.$foreignAccount->id, 'card:'.$card->id] as $target) {
            $page->fillForm(['target' => $target])->callMountedAction()->assertHasActionErrors(['target' => 'in']);
            $this->assertNull($feed->fresh()->associated_id);
        }

        $page->fillForm(['target' => 'account:'.$account->id, 'use_balance' => true])
            ->callMountedAction()->assertHasNoActionErrors()->assertSee('Household savings');
        $this->assertTrue($feed->fresh()->associated->is($account));
        $this->assertEquals(125, $account->fresh()->balance);
    }

    #[Test]
    public function balance_mapping_rejects_non_plaid_and_outside_household_feeds(): void
    {
        $outsideFeed = $this->linkedFeed(User::factory()->admin()->create(), ['kind' => 'account']);
        $statement = Feed::factory()->for(User::amy())->create(['source' => 'file', 'kind' => 'account']);

        foreach ([$outsideFeed, $statement] as $feed) {
            Livewire::actingAs(User::erik())->test(Household::class)->assertDontSee('Map balance')
                ->mountAction('mapBalance', ['feed' => $feed->id])->assertNotFound();
            $this->assertNull($feed->fresh()->associated_id);
        }
    }

    #[Test]
    public function only_one_live_feed_can_publish_a_household_members_balance(): void
    {
        $member = User::amy();
        $account = Account::factory()->for($member)->create(['balance' => 50]);
        $source = $this->linkedFeed($member, ['kind' => 'account']);
        $replacement = $this->linkedFeed($member, ['kind' => 'account', 'balance' => 300]);
        $target = 'account:'.$account->id;
        $page = Livewire::actingAs(User::erik())->test(Household::class)
            ->mountAction('mapBalance', ['feed' => $source->id])
            ->fillForm(['target' => $target])->fillForm(['use_balance' => true])
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertTrue($source->fresh()->use_balance);

        $page->mountAction('mapBalance', ['feed' => $replacement->id])
            ->fillForm(['target' => $target])->fillForm(['use_balance' => true])
            ->callMountedAction()
            ->assertNotified('Turn off the previous balance source first.');
        $this->assertTrue($source->fresh()->use_balance);
        $this->assertNull($replacement->fresh()->associated_id);
        $this->assertEquals(125, $account->fresh()->balance);
    }

    #[Test]
    public function a_sandbox_feed_can_be_mapped_without_publishing_a_balance(): void
    {
        $member = User::amy();
        $card = Card::factory()->for($member)->create(['balance' => 50]);
        $feed = $this->linkedFeed($member, ['kind' => 'card'], environment: 'sandbox');

        Livewire::actingAs(User::erik())->test(Household::class)
            ->mountAction('mapBalance', ['feed' => $feed->id])
            ->fillForm(['target' => 'card:'.$card->id])
            ->assertSchemaComponentExists('use_balance', checkComponentUsing: fn (Toggle $toggle): bool => $toggle->isDisabled())
            ->fillForm(['use_balance' => true])
            ->callMountedAction()->assertHasNoActionErrors()->assertNotified('Balance settings saved');

        $this->assertTrue($feed->fresh()->associated->is($card));
        $this->assertFalse($feed->fresh()->use_balance);
        $this->assertEquals(50, $card->fresh()->balance);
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

    private function linkedFeed(User $user, array $attributes, string $environment = 'production'): Feed
    {
        $connection = BankConnection::factory()->create([
            'owner_id' => (string) $user->id, 'environment' => $environment, 'status' => 'synced',
        ]);

        return Feed::factory()->for($user)->for($connection, 'connection')->create($attributes + [
            'source' => 'plaid', 'available_for_sync' => true, 'balance' => 125,
        ]);
    }

    private function assertRendersAction(string $html, string $label, string $action, array $ids): void
    {
        $page = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $buttons = collect(iterator_to_array($page->querySelectorAll('button')))
            ->filter(fn ($button): bool => trim($button->textContent) === $label);
        $this->assertNotEmpty($buttons);

        foreach ($buttons as $button) {
            $handler = $button->getAttribute('wire:click');
            $this->assertStringStartsWith("mountAction('{$action}',", $handler);
            foreach ($ids as $id) {
                $this->assertStringContainsString($id, $handler);
            }
        }
    }
}
