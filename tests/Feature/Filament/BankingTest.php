<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Banking;
use App\Filament\Resources\Banking\BankFeedAccountResource;
use App\Filament\Resources\Banking\BankTransactionResource;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\Banking\BankFeedAccount as Feed;
use App\Models\Banking\BankTransaction as Transaction;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class BankingTest extends TestCase
{
    #[Test]
    public function banking_requires_an_authenticated_administrator(): void
    {
        $this->get(Banking::getUrl())->assertRedirect();
        $this->actingAs(User::factory()->create())->get(Banking::getUrl())->assertForbidden();
    }

    #[Test]
    public function an_admin_can_preview_discard_and_import_with_no_api_configuration(): void
    {
        $user = User::factory()->admin()->create();
        $this->actingAs($user);
        $account = Account::factory()->for($user)->create(['display_name' => 'Household checking']);
        Http::preventStrayRequests();
        $csv = "Date,Description,Amount\n04/05/2026,<script>shop</script>,-16.25\n";

        $page = Livewire::test(Banking::class)
            ->assertSee('Wright-Patt')->assertSee('Household checking')
            ->call('importFile')->assertHasErrors('statement')
            ->set('destination', 'account:'.$account->id)
            ->set('statement', UploadedFile::fake()->createWithContent('wpcu.csv', $csv))
            ->call('previewFile')->assertHasNoErrors()->assertSee('1 new')->assertSee('&lt;script&gt;shop', false)
            ->assertDontSee('<script>shop', false)
            ->call('discard')->assertSet('statement', null)->assertSet('preview', null);
        $this->assertDatabaseCount('bank_transactions', 0);

        $page->set('statement', UploadedFile::fake()->createWithContent('wpcu.csv', $csv))
            ->call('previewFile')->set('reverse', true)->assertSet('preview', null)
            ->set('reverse', false)->call('previewFile')
            ->call('importFile')->assertHasNoErrors()->assertSee('No balance supplied');
        $this->assertSame('-16.25', Transaction::sole()->amount);
        $page->set('publish.'.Feed::sole()->id, true)->call('mapFeed', Feed::sole()->id)->assertHasErrors('balanceSource.'.Feed::sole()->id);
        Http::assertNothingSent();
    }

    #[Test]
    public function other_admins_cannot_see_or_change_bank_feeds(): void
    {
        $connection = BankConnection::factory()->create();
        $feed = Feed::factory()->for($connection->user)->create(['source' => 'plaid', 'kind' => 'card', 'name' => 'Private card', 'bank_connection_id' => $connection->id]);
        Transaction::factory()->for($feed, 'account')->create();
        $this->actingAs(User::factory()->admin()->create());
        Http::preventStrayRequests();

        Livewire::test(Banking::class)->assertDontSee('Private card')->call('disconnect', $connection->id)->assertNotFound();
        Livewire::test(Banking::class)->call('mapFeed', $feed->id)->assertNotFound();
        $this->assertSame(0, Transaction::count());
        $this->assertSame('ready', $connection->fresh()->status);
        Http::assertNothingSent();
    }

    #[Test]
    public function imported_records_are_read_only_and_an_account_can_only_have_one_active_balance_source(): void
    {
        $user = User::factory()->admin()->create();
        $this->actingAs($user);
        $account = Account::factory()->for($user)->create(['balance' => 80]);
        $connection = BankConnection::factory()->for($user)->create(['status' => 'synced', 'environment' => 'production']);
        $feed = Feed::factory()->for($user)->create([
            'bank_connection_id' => $connection->id, 'available_for_sync' => true,
            'source' => 'plaid', 'kind' => 'account', 'balance' => 145,
        ]);
        $statement = Feed::factory()->for($user)->create([
            'source' => 'file', 'kind' => 'account', 'balance' => 86,
            'associated_id' => $account->id, 'associated_type' => 'account',
        ]);
        $row = Transaction::factory()->for($feed, 'account')->create();
        $this->get(BankFeedAccountResource::getUrl('edit', ['record' => $feed]))->assertNotFound();
        $this->get(BankTransactionResource::getUrl('edit', ['record' => $row]))->assertForbidden();
        $this->assertFalse(BankTransactionResource::canDelete($row));

        $page = Livewire::test(Banking::class)
            ->assertSeeHtml('wire:model.change="mapping.'.$feed->id.'"')
            ->assertSeeHtml('wire:submit="mapFeed(\''.$feed->id.'\')"')
            ->assertSeeHtml('wire:confirm="Save this mapping?')
            ->assertDontSeeHtml('wire:model.change="mapping.'.$statement->id.'"')
            ->set('mapping.'.$feed->id, 'account:'.$account->id)
            ->assertSee('$145.00 / $80.00');
        $this->assertNull($feed->fresh()->associated_id);
        $this->assertSame(80.0, $account->fresh()->balance);

        $page->set('publish.'.$feed->id, true)->call('mapFeed', $feed->id)->assertHasNoErrors();
        $this->assertSame(145.0, $account->fresh()->balance);
        $page->set('publish.'.$statement->id, true)->call('mapFeed', $statement->id)->assertHasErrors('balanceSource.'.$statement->id);
        $this->assertFalse($statement->fresh()->use_balance);
        $page->set('mapping.'.$feed->id, '')->call('mapFeed', $feed->id)->assertHasNoErrors();
        $this->assertNull($feed->fresh()->associated_id);
        $this->assertFalse($feed->fresh()->use_balance);
    }

    #[Test]
    public function searching_the_directory_checks_coverage_without_creating_a_session_or_requesting_account_data(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        config(['plaid' => ['environment' => 'sandbox', 'client_id' => 'demo', 'secret' => 'demo'] + config('plaid')]);
        Http::preventStrayRequests();
        Http::fake([
            'https://sandbox.plaid.com/institutions/search' => Http::sequence()->push(['institutions' => [
                ['name' => 'Wright-Patt Credit Union', 'oauth' => true, 'products' => ['transactions', 'balance']],
                ['name' => 'Another credit union', 'oauth' => false, 'products' => ['auth']],
            ]])->push(['institutions' => []]),
        ]);

        Livewire::test(Banking::class)
            ->call('checkCoverage')->assertHasErrors('institutionSearch')
            ->set('institutionSearch', 'Wright-Patt')->call('checkCoverage')->assertHasNoErrors()
            ->assertSee('Wright-Patt Credit Union')->assertSee('Transactions listed')
            ->assertSee('Bank sign-in offered')->assertSee('No bank-hosted sign-in listed')
            ->assertSee('Transactions not listed')->assertSee('Balance not listed')
            ->set('institutionSearch', 'Unknown')->call('checkCoverage')->assertSee('No matches')
            ->assertDontSee('Wright-Patt Credit Union');

        Http::assertSent(fn (Request $request): bool => $request['query'] === 'Wright-Patt'
            && $request['country_codes'] === ['US']
            && array_key_exists('products', $request->data()) && $request['products'] === null);
        $this->assertFalse(session()->has('banking.link'));
        $this->assertDatabaseCount('plaid_connections', 0);
    }

    #[Test]
    public function connection_health_explains_waiting_and_ended_access(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        $config = ['environment' => 'sandbox', 'client_id' => 'demo', 'secret' => 'demo'];
        config(['plaid' => $config + config('plaid')]);
        BankConnection::factory()->for($admin)->create([
            'institution' => 'Waiting credit union', 'status' => 'retry', 'history_status' => 'NOT_READY',
            'health_action' => 'wait_for_data',
        ]);
        BankConnection::factory()->for($admin)->create([
            'institution' => 'Former credit union', 'status' => 'disconnected', 'health_action' => 'stop_sync',
            'access_token' => null,
        ]);

        Livewire::test(Banking::class)
            ->assertSee('Waiting credit union')->assertSee('Waiting for transactions')
            ->assertSee('Former credit union')->assertSee('Plaid access ended');
    }

    #[Test]
    public function an_admin_cannot_reauthorize_someone_elses_connection(): void
    {
        $connection = BankConnection::factory()->create(['status' => 'reauthorize']);
        $this->actingAs(User::factory()->admin()->create());
        config(['plaid' => ['environment' => 'sandbox', 'client_id' => 'demo', 'secret' => 'demo'] + config('plaid')]);
        Http::preventStrayRequests();

        Livewire::test(Banking::class)->call('startLink', $connection->id)->assertNotFound();

        Http::assertNothingSent();
    }

    #[Test]
    public function the_hosted_flow_binds_the_selected_institution_to_the_admin_and_reauthorizes_by_connection_id(): void
    {
        config(['services.plaid.liabilities_enabled' => true]);
        $user = User::factory()->admin()->create();
        $this->actingAs($user);
        config(['plaid' => ['environment' => 'sandbox', 'client_id' => 'demo', 'secret' => 'server-only'] + config('plaid')]);
        config(['app.url' => 'https://erikgratz.com/']);
        Sleep::fake();
        $base = 'https://sandbox.plaid.com/';
        $session = [
            'finished_at' => '2026-03-01', 'events' => [
                ['event_name' => 'OPEN_OAUTH', 'event_metadata' => ['institution_id' => 'ins_56']],
                ['event_name' => 'HANDOFF'],
            ],
            'results' => ['item_add_results' => [['institution' => ['name' => 'Chase', 'institution_id' => 'ins_56'], 'public_token' => 'public-test']]],
        ];
        Http::preventStrayRequests();
        $link = ['link_token' => 'private-token', 'hosted_link_url' => 'https://secure.plaid.com/hl/123', 'request_id' => 'link', 'expiration' => now()->addMinutes(15)->toIso8601String()];
        $page = ['added' => [], 'removed' => [], 'modified' => [], 'next_cursor' => 'first', 'has_more' => false,
            'accounts' => [], 'transactions_update_status' => 'HISTORICAL_UPDATE_COMPLETE', 'request_id' => 'sync'];
        $accounts = [
            'item' => ['institution_id' => 'ins_56', 'item_id' => 'first-item'],
            'accounts' => [['name' => 'Test checking', 'type' => 'depository', 'account_id' => 'test', 'balances' => ['current' => 130, 'iso_currency_code' => 'USD']]],
        ];
        Http::fake([
            $base.'link/token/create' => Http::sequence()->push($link)->push($link),
            $base.'link/token/get' => Http::sequence()->push(['link_sessions' => []])->push(['link_sessions' => [$session]])->push(['link_sessions' => [$session]]),
            $base.'item/public_token/exchange' => Http::response(['item_id' => 'first-item', 'access_token' => 'very-private', 'request_id' => 'exchange']),
            $base.'transactions/sync' => Http::sequence()->push($page)->push($page)->push($page),
            $base.'accounts/get' => Http::sequence()->push($accounts)->push($accounts)->push($accounts),
            $base.'item/remove' => Http::response(['request_id' => 'ok']),
        ]);

        Livewire::test(Banking::class)->assertSee('Connect with Plaid')->assertDontSee('Files only')
            ->call('startLink')->assertRedirect('https://secure.plaid.com/hl/123');
        Http::assertSent(fn (Request $request): bool => $request['products'] === ['transactions']
            && $request['additional_consented_products'] === ['liabilities']
            && $request->hasHeader('PLAID-CLIENT-ID', 'demo') && $request->hasHeader('PLAID-SECRET', 'server-only')
            && ! array_key_exists('client_id', $request->data()) && ! array_key_exists('secret', $request->data())
            && $request['user']['client_user_id'] === hash('sha256', 'user|'.$user->id)
            && ($request['enable_multi_item_link'] ?? null) === false
            && $request['hosted_link']['completion_redirect_uri'] === 'https://erikgratz.com/admin/banking?plaid_return=1');
        $this->actingAs(User::factory()->admin()->create());
        Livewire::test(Banking::class)->call('finishLink', true)->assertHasErrors('banking');
        $this->actingAs($user);
        Livewire::test(Banking::class)->assertSee('Finish connection')
            ->assertDontSeeHtml('wire:init="finishLink(true)"');
        Livewire::withQueryParams(['plaid_return' => '1'])->test(Banking::class)
            ->assertSeeHtml('wire:init="finishLink(true)"')
            ->call('finishLink', true)->assertHasNoErrors()->assertSee('Test checking')->assertDontSee('very-private')
            ->assertDontSeeHtml('wire:init="finishLink(true)"');
        Sleep::assertSleptTimes(1);
        $this->assertCount(1, Http::recorded(fn (Request $request): bool => $request->url() === $base.'item/public_token/exchange'));
        $connection = BankConnection::sole();
        $this->assertSame('synced', $connection->status);
        $this->assertNotSame('very-private', $connection->getRawOriginal('access_token'));
        $this->assertSame('very-private', $connection->access_token);
        $this->assertArrayNotHasKey('access_token', $connection->toArray());
        $connection->update(['status' => 'reauthorize']);

        Livewire::test(Banking::class)->call('startLink', $connection->id)->assertRedirect();
        Livewire::test(Banking::class)->call('finishLink')->assertHasNoErrors()
            ->call('syncBank', $connection->id)->assertHasNoErrors()
            ->call('disconnect', $connection->id)->assertHasNoErrors();
        $this->assertNull($connection->fresh()->access_token);
        $this->assertSame('disconnected', $connection->fresh()->status);
        $this->assertSame(['accounts/get', 'transactions/sync'], $connection->responses()->orderBy('endpoint')->pluck('endpoint')->all());
        Http::assertSent(fn (Request $request): bool => $request->url() === $base.'link/token/create'
            && ($request['access_token'] ?? null) === 'very-private'
            && $request['additional_consented_products'] === ['liabilities']
            && ! array_key_exists('products', $request->data())
            && ! array_key_exists('enable_multi_item_link', $request->data()));
    }

    #[Test]
    #[TestWith([['link_sessions' => []], 2, 'Waiting for Plaid'], 'unfinished')]
    #[TestWith([['link_sessions' => [['finished_at' => '2026-03-01', 'exit' => []]]], 0, 'Plaid did not return a completed bank connection'], 'cancelled')]
    public function an_unsuccessful_plaid_return_leaves_the_manual_retry_available(array $details, int $backoffs, string $message): void
    {
        $this->actingAs(User::factory()->admin()->create());
        config(['plaid' => ['environment' => 'sandbox', 'client_id' => 'demo', 'secret' => 'server-only'] + config('plaid')]);
        Sleep::fake();
        Http::preventStrayRequests();
        Http::fake([
            'https://sandbox.plaid.com/link/token/create' => Http::response([
                'link_token' => 'private-token', 'hosted_link_url' => 'https://secure.plaid.com/hl/123',
                'request_id' => 'link', 'expiration' => now()->addMinutes(15)->toIso8601String(),
            ]),
            'https://sandbox.plaid.com/link/token/get' => fn () => Http::response($details),
        ]);

        Livewire::test(Banking::class)->call('startLink')->assertRedirect();
        Livewire::withQueryParams(['plaid_return' => '1'])->test(Banking::class)
            ->call('finishLink', true)->assertHasErrors('banking')->assertSee($message)->assertSee('Retry');

        Sleep::assertSleptTimes($backoffs);
        Http::assertSentCount(2 + $backoffs);
        $this->assertDatabaseCount('plaid_connections', 0);
    }
}
