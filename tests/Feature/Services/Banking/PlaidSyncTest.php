<?php

namespace Tests\Feature\Services\Banking;

use App\Jobs\ZeroISB;
use App\Models\BankConnection;
use App\Models\Banking\BankFeedAccount as Feed;
use App\Models\Banking\BankTransaction as Transaction;
use App\Models\Card;
use App\Models\Spend;
use App\Models\User;
use App\Services\Banking\BankLedger;
use App\Services\Banking\PlaidClient;
use App\Services\Banking\PlaidSync;
use ChkltLabs\Plaid\Testing\Fixtures;
use DomainException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PlaidSyncTest extends TestCase
{
    private const API = 'https://production.plaid.com/';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['plaid' => ['environment' => 'production', 'client_id' => 'client', 'secret' => 'test-only'] + config('plaid')]);
    }

    private function connection(array $attributes = []): BankConnection
    {
        return BankConnection::factory()->create(['environment' => 'production', ...$attributes]);
    }

    private function accounts(float $balance): array
    {
        return [
            'item' => ['institution_id' => 'ins_56'],
            'accounts' => [[
                'account_id' => 'account-1', 'type' => 'credit', 'name' => 'Freedom', 'mask' => '1234',
                'balances' => ['iso_currency_code' => 'USD', 'current' => $balance, 'available' => null],
            ]],
        ];
    }

    private function transaction(string $id, float $amount, bool $pending = false): array
    {
        return [
            'account_id' => 'account-1', 'transaction_id' => $id,
            'iso_currency_code' => 'USD', 'amount' => $amount, 'date' => '2026-04-04',
            'name' => 'Book store', 'pending' => $pending,
        ];
    }

    private function page(string $cursor, array $added = [], array $modified = [], array $removed = [], bool $more = false): array
    {
        return [
            'added' => $added, 'modified' => $modified, 'removed' => $removed, 'next_cursor' => $cursor, 'has_more' => $more,
            'accounts' => [], 'transactions_update_status' => 'HISTORICAL_UPDATE_COMPLETE', 'request_id' => 'page-'.$cursor,
        ];
    }

    #[Test]
    public function sync_handles_pagination_posting_corrections_and_removals_without_double_counting_a_payment(): void
    {
        $this->travelTo(now()->setDate(2026, 4, 4));
        $connection = $this->connection();
        $card = Card::factory()->for($connection->user)->create(['balance' => 1000, 'pending' => 0, 'interest_saving_balance' => 300, 'due_date' => 4]);
        $accounts = $this->accounts(700);
        $accounts['item']['available_products'] = ['balance'];
        $accounts['accounts'][0]['balances']['limit'] = 2500;
        $accounts['accounts'][] = ['account_id' => 'loan-1', 'type' => 'loan', 'name' => 'Loan'];
        $pending = [...$this->transaction('pending', 9, true), 'personal_finance_category' => ['primary' => 'GENERAL_MERCHANDISE']];
        Http::fake([
            self::API.'transactions/sync' => Http::sequence()
                ->push($this->page('p1', [$pending], more: true) + ['future_metadata' => (object) []])
                ->push($this->page('p2', [$this->transaction('posted', 20)]))
                ->push($this->page('p3', [[...$this->transaction('settled', 10), 'pending_transaction_id' => 'pending']], [$this->transaction('posted', 19)]))
                ->push($this->page('p4', removed: [['transaction_id' => 'posted']])),
            self::API.'accounts/get' => Http::sequence()->push($accounts)->push($this->accounts(710))->push($this->accounts(691)),
        ]);
        $sync = app(PlaidSync::class);
        $sync->run($connection);

        $accountSnapshot = $connection->responses()->where('endpoint', 'accounts/get')->sole();
        $this->assertSame(2500, $accountSnapshot->payload->accounts[0]->balances->limit);
        $this->assertSame('loan-1', $accountSnapshot->payload->accounts[1]->account_id);
        $this->assertSame(['balance'], $accountSnapshot->payload->item->available_products);
        $this->assertStringNotContainsString('Freedom', $accountSnapshot->getRawOriginal('payload'));
        $this->assertArrayNotHasKey('payload', $accountSnapshot->toArray());

        $firstPage = $connection->responses()->where('endpoint', 'transactions/sync')->oldest('id')->firstOrFail();
        $this->assertSame('GENERAL_MERCHANDISE', $firstPage->payload->added[0]->personal_finance_category->primary);
        $this->assertInstanceOf(\stdClass::class, $firstPage->payload->future_metadata);

        $feed = Feed::sole();
        $this->assertSame('Freedom ••1234', $feed->name);
        $this->assertNull($feed->available_balance);
        $this->assertSame(1000.0, $card->fresh()->balance);
        $this->assertSame('p2', $connection->fresh()->cursor);
        $this->assertSame(1, Transaction::postedActivity()->count());
        app(BankLedger::class)->map($connection->user, $feed->id, 'card:'.$card->id, true);
        $this->assertSame(9.0, $card->fresh()->pending);
        (new ZeroISB)->handle();
        $this->assertSame(700.0, $card->fresh()->balance);
        $this->assertEquals(0, $card->fresh()->interest_saving_balance);

        $confirmed = Transaction::postedActivity()->sole();
        $confirmed->update(['is_confirmed' => true]);
        $spend = Spend::factory()->create();
        $pendingTransaction = Transaction::where('is_pending', true)->sole();
        $pendingTransaction->spend()->associate($spend);
        $pendingTransaction->update(['is_confirmed' => true]);
        $sync->run($connection);

        $this->assertSame('-19.00', $confirmed->fresh()->amount);
        $this->assertTrue($confirmed->fresh()->is_confirmed);
        $settled = Transaction::whereKeyNot($confirmed->id)->sole();
        $this->assertTrue($settled->spend->is($spend));
        $this->assertFalse($settled->is_confirmed);
        $this->assertSame(2, Transaction::postedActivity()->count());
        $this->assertSame(0.0, $card->fresh()->pending);
        $this->assertSame(710.0, $card->fresh()->balance);

        $sync->run($connection);

        $this->assertSame('-10.00', Transaction::sole()->amount);
        $this->assertSame(3, Transaction::withTrashed()->count());
        $lastPage = $connection->responses()->where('endpoint', 'transactions/sync')->latest('id')->firstOrFail();
        $this->assertSame('posted', $lastPage->payload->removed[0]->transaction_id);
        $this->assertDatabaseCount('plaid_api_responses', 7);
        Http::assertSent(fn (Request $request): bool => ($request['cursor'] ?? null) === 'p2' && $request->hasHeader('PLAID-SECRET', 'test-only') && ! array_key_exists('secret', $request->data()) && $request->hasHeader('Plaid-Version', '2020-09-14'));
    }

    #[Test]
    public function an_interrupted_second_page_never_commits_the_first_page_or_logs_the_bank_response(): void
    {
        $connection = $this->connection(['cursor' => 'original']);
        Http::fake([self::API.'transactions/sync' => Http::sequence()
            ->push($this->page('next', [$this->transaction('pending', 9)], more: true))
            ->push(['display_message' => 'private account details', 'request_id' => 'req_123'], 503)]);

        $this->artisan('banking:sync')->assertFailed()->doesntExpectOutputToContain('private account details');

        $this->assertSame('original', $connection->fresh()->cursor);
        $this->assertDatabaseCount('plaid_api_responses', 0);
        $this->assertSame('retry', $connection->fresh()->status);
        $this->assertDatabaseCount('bank_transactions', 0);
        Http::assertSentCount(2);
    }

    #[Test]
    public function the_local_copy_keeps_foreign_currency_while_the_site_ledger_projects_usd(): void
    {
        $connection = $this->connection();
        Http::fake([
            self::API.'transactions/sync' => Http::response($this->page('partial', [
                [...$this->transaction('first', 10), 'authorized_date' => '2025-03-10', 'location' => ['city' => 'Istanbul']],
                [...$this->transaction('other', 20), 'iso_currency_code' => 'CAD'],
            ])),
            self::API.'accounts/get' => Http::response($this->accounts(123)),
        ]);
        $this->artisan('banking:sync')->assertSuccessful();
        $this->assertDatabaseCount('bank_feed_accounts', 1);
        $this->assertDatabaseCount('bank_transactions', 1);
        $this->assertDatabaseCount('plaid_transactions', 2);
        $ledgerTransaction = Transaction::sole();
        $this->assertSame('Istanbul', $ledgerTransaction->plaidTransaction->payload->location->city);
        $this->assertSame('2025-03-10', $ledgerTransaction->purchaseDate()->toDateString());
        $this->assertSame('CAD', $connection->transactions()->where('provider_id', 'other')->sole()->iso_currency_code);
        $this->assertSame('partial', $connection->fresh()->cursor);
        $this->assertDatabaseCount('plaid_api_responses', 2);
        $page = $connection->responses()->where('endpoint', 'transactions/sync')->sole();
        $this->assertSame('CAD', $page->payload->added[1]->iso_currency_code);
    }

    #[Test]
    public function responses_from_a_different_plaid_item_are_never_cached(): void
    {
        $connection = $this->connection(['plaid_item_key' => hash('sha256', 'expected-item')]);
        $accounts = $this->accounts(42);
        $accounts['item']['item_id'] = 'another-item';
        Http::fake([
            self::API.'transactions/sync' => Http::response($this->page('updated', [$this->transaction('new', 20)])),
            self::API.'accounts/get' => Http::response($accounts),
        ]);

        $this->artisan('banking:sync')->assertFailed();
        $this->assertDatabaseCount('plaid_api_responses', 0);
        $this->assertDatabaseCount('bank_transactions', 0);
        $this->assertNull($connection->fresh()->cursor);
    }

    #[Test]
    public function suspended_links_do_not_retry_or_send_data_after_consent_expires(): void
    {
        $connection = $this->connection();
        $this->connection(['environment' => 'sandbox']);
        $this->connection(['status' => 'disconnected']);
        Http::fake([self::API.'transactions/sync' => Http::response(['error_code' => 'ITEM_LOGIN_REQUIRED'], 400)]);

        $this->artisan('banking:sync')->assertFailed();
        $this->artisan('banking:sync')->assertSuccessful();

        $this->assertSame('reauthorize', $connection->fresh()->status);
        Http::assertSentCount(1);
    }

    #[Test]
    public function a_direct_package_sync_cannot_contact_plaid_for_an_owner_without_admin_access(): void
    {
        $connection = $this->connection(['owner_id' => User::factory()->create()->id]);

        $this->artisan('plaid:sync', ['--connection' => $connection->id])->assertFailed();

        Http::assertNothingSent();
        $this->assertSame(0, $connection->syncRuns()->count());
    }

    #[Test]
    public function revoked_plaid_access_stops_publishing_the_feed_and_keeps_imported_transactions(): void
    {
        $connection = $this->connection();
        Http::fake([
            self::API.'transactions/sync' => Http::response($this->page('p1', [$this->transaction('posted', 20)])),
            self::API.'accounts/get' => Http::response($this->accounts(700)),
            self::API.'item/get' => Http::response(Fixtures::item('USER_PERMISSION_REVOKED')),
        ]);
        app(PlaidSync::class)->run($connection);
        $feed = $connection->ledgerFeeds()->sole();
        $feed->update(['use_balance' => true]);
        $connection->refresh()->update(['sync_requested_generation' => 1, 'health_requested_generation' => 1]);

        $this->artisan('banking:sync', ['--pending' => true])->assertFailed();

        $this->assertSame('disconnected', $connection->refresh()->status);
        $this->assertFalse($feed->refresh()->available_for_sync);
        $this->assertFalse($feed->use_balance);
        $this->assertDatabaseCount('bank_transactions', 1);
        Http::assertSentCount(3);
    }

    #[Test]
    public function failed_revocation_pauses_sync_until_the_token_is_removed(): void
    {
        $connection = $this->connection();
        $client = app(PlaidClient::class);
        Http::fake([self::API.'item/remove' => Http::sequence()->push([], 503)->push(['request_id' => 'ok'])]);
        try {
            $client->disconnect($connection);
            $this->fail('A failed remote revocation should be reported.');
        } catch (DomainException) {
            $this->assertSame('revoking', $connection->fresh()->status);
        }
        $this->artisan('banking:sync')->assertSuccessful();
        $client->disconnect($connection);
        $this->assertNull($connection->fresh()->access_token);
        $this->assertSame('disconnected', $connection->fresh()->status);
        Http::assertSentCount(2);
    }

    #[Test]
    #[DataProvider('invalidLinks')]
    public function link_fails_closed_before_exchanging_incomplete_results(array $results): void
    {
        $user = User::factory()->admin()->create();
        $client = app(PlaidClient::class);
        Http::fake([
            self::API.'link/token/create' => Http::response(['link_token' => 'private', 'hosted_link_url' => 'https://secure.plaid.com/hl/123', 'request_id' => 'link', 'expiration' => now()->addMinutes(15)->toIso8601String()]),
            self::API.'link/token/get' => Http::response(['link_sessions' => [[
                'finished_at' => '2026-03-01',
                'results' => ['item_add_results' => $results],
            ]]]),
        ]);
        $client->begin($user, 'https://example.test/admin/banking');
        try {
            $client->finish($user);
            $this->fail('Expected bank verification failure.');
        } catch (DomainException) {
            $this->assertDatabaseCount('plaid_connections', 0);
            Http::assertSentCount(2);
        }
    }

    #[Test]
    public function a_missing_account_stops_publishing_without_removing_its_history(): void
    {
        $connection = $this->connection();
        $old = Feed::factory()->for($connection->user)->create([
            'kind' => 'card', 'source' => 'plaid', 'bank_connection_id' => $connection->id,
            'use_balance' => true, 'available_for_sync' => true,
        ]);
        $transaction = Transaction::factory()->for($old, 'account')->create(['is_confirmed' => true]);
        Http::fake([
            self::API.'transactions/sync' => Http::response($this->page('updated')),
            self::API.'accounts/get' => Http::response($this->accounts(42)),
        ]);

        $this->artisan('banking:sync')->assertSuccessful();

        $this->assertFalse($old->fresh()->available_for_sync);
        $this->assertFalse($old->fresh()->use_balance);
        $this->assertTrue($transaction->fresh()->is_confirmed);
        Http::assertSentCount(2);
    }

    #[Test]
    public function a_non_plaid_redirect_is_refused_before_saving_any_session(): void
    {
        Http::fake([self::API.'link/token/create' => Http::response([
            'hosted_link_url' => 'https://secure.plaid.com.example.test/hl/foo', 'link_token' => 'unused',
            'request_id' => 'link', 'expiration' => now()->addMinutes(15)->toIso8601String(),
        ])]);
        $client = app(PlaidClient::class);

        try {
            $client->begin(User::factory()->admin()->create(), 'https://example.test/admin/banking');
            $this->fail('An untrusted link must not be used.');
        } catch (DomainException) {
            $this->assertFalse(session()->has('banking.link'));
        }
        Http::assertSentCount(1);
    }

    #[Test]
    public function plaid_hosted_logins_for_the_same_credit_union_sync_independently_without_a_bank_list(): void
    {
        $owner = User::factory()->admin()->create();
        $client = app(PlaidClient::class);
        $session = static fn (string $token): array => ['link_sessions' => [[
            'finished_at' => '2026-03-01',
            'events' => [['event_name' => 'SUBMIT_CREDENTIALS'], ['event_name' => 'HANDOFF']],
            'results' => ['item_add_results' => [[
                'institution' => ['name' => 'Wright-Patt Credit Union', 'institution_id' => 'ins_example'],
                'public_token' => $token,
            ]]],
        ]]];
        $data = $this->accounts(42);
        $data['item'] = ['institution_id' => 'ins_example', 'item_id' => 'first'];
        $second = $this->accounts(83);
        $second['item'] = ['institution_id' => 'ins_example', 'item_id' => 'second'];
        $link = ['link_token' => 'token', 'hosted_link_url' => 'https://secure.plaid.com/hl/123', 'request_id' => 'link', 'expiration' => now()->addMinutes(15)->toIso8601String()];
        Http::fake([
            self::API.'link/token/create' => Http::sequence()->push($link)->push($link),
            self::API.'link/token/get' => Http::sequence()->push($session('one'))->push($session('two')),
            self::API.'item/public_token/exchange' => Http::sequence()
                ->push(['item_id' => 'first', 'access_token' => 'access-one', 'request_id' => 'item-one'])
                ->push(['item_id' => 'second', 'access_token' => 'access-two', 'request_id' => 'item-two']),
            self::API.'transactions/sync' => Http::sequence()
                ->push($this->page('one', [$this->transaction('first', 20)]))->push($this->page('two')),
            self::API.'accounts/get' => Http::sequence()->push($data)->push($second),
        ]);

        $client->begin($owner, 'https://example.test/admin/banking');
        $first = $client->finish($owner);
        $client->begin($owner, 'https://example.test/admin/banking');
        $other = $client->finish($owner);
        $this->artisan('banking:sync')->assertSuccessful();

        $this->assertNotSame($first->id, $other->id);
        $this->assertSame('Wright-Patt Credit Union', $first->institution);
        $this->assertSame('42.00', $first->ledgerFeeds()->sole()->balance);
        $this->assertSame('83.00', $other->ledgerFeeds()->sole()->balance);
        $this->assertSame('second', $other->responses()->where('endpoint', 'accounts/get')->sole()->payload->item->item_id);
        $this->assertSame('first', $first->responses()->where('endpoint', 'accounts/get')->sole()->payload->item->item_id);
        $this->assertSame('-20.00', Transaction::sole()->amount);
        $this->assertSame('synced', $first->fresh()->status);
        Http::assertSentCount(10);
    }

    #[Test]
    public function failed_transport_and_invalid_response_do_not_drop_a_revocation_token(): void
    {
        $connection = $this->connection(['access_token' => 'saved-token']);
        $client = app(PlaidClient::class);

        $invalidBodies = ['null', '{}', '[{"request_id":"unexpected"}]'];
        $responses = Http::sequence()->pushFailedConnection();
        foreach ($invalidBodies as $body) {
            $responses->push($body);
        }
        Http::fake([self::API.'item/remove' => $responses]);
        try {
            $client->disconnect($connection);
            $this->fail('Expected a transport failure.');
        } catch (DomainException $error) {
            $this->assertSame('Plaid is unavailable. Try again later.', $error->getMessage());
        }

        foreach ($invalidBodies as $body) {
            try {
                $client->disconnect($connection);
                $this->fail('Expected an invalid response for '.$body);
            } catch (DomainException $error) {
                $this->assertSame('Plaid returned an invalid response.', $error->getMessage());
            }
        }

        $this->assertSame('revoking', $connection->fresh()->status);
        $this->assertSame('saved-token', $connection->fresh()->access_token);
    }

    #[Test]
    public function sync_does_not_contact_plaid_when_the_server_has_no_keys(): void
    {
        $this->connection();
        config(['plaid.secret' => null]);

        $this->artisan('banking:sync')->assertSuccessful();

        Http::assertNothingSent();
    }

    #[Test]
    public function a_card_with_no_pending_history_preserves_the_manual_pending_amount_regardless_of_issuer(): void
    {
        $connection = $this->connection(['institution' => 'Any credit union']);
        $card = Card::factory()->for($connection->user)->create(['pending' => 47]);
        Http::fake([
            self::API.'transactions/sync' => Http::response($this->page('one', [$this->transaction('posted', 12)])),
            self::API.'accounts/get' => Http::response($this->accounts(42)),
        ]);

        app(PlaidSync::class)->run($connection);
        app(BankLedger::class)->map($connection->user, $connection->ledgerFeeds()->sole()->id, 'card:'.$card->id, true);

        $this->assertSame(47.0, $card->fresh()->pending);
        $this->assertSame(42.0, $card->fresh()->balance);
        Http::assertSentCount(2);
    }

    public static function invalidLinks(): array
    {
        $item = ['institution' => ['name' => 'Example', 'institution_id' => 'ins_56'], 'public_token' => 'public'];

        return [
            'cancelled' => [[]],
            'missing institution id' => [[['institution' => ['name' => 'Example'], 'public_token' => 'public']]],
            'missing token' => [[['institution' => $item['institution']]]],
            'unexpected multiple results' => [[$item, $item]],
        ];
    }
}
