<?php

namespace Tests\Feature\Services\Banking;

use App\Filament\Resources\CardResource\Widgets\SpentPayingSaving;
use App\Jobs\DebitIFB;
use App\Jobs\GuessISB;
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
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PlaidSyncTest extends TestCase
{
    private const API = 'https://production.plaid.com/';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.plaid.liabilities_enabled' => true]);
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
            self::API.'liabilities/get' => fn () => Http::response($this->liabilities(['last_statement_issue_date' => '2026-03-09'])),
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

    private function mappedCard(BankConnection $connection, array $attributes = [], bool $useBalance = true): Card
    {
        $card = Card::factory()->for($connection->user)->create($attributes + [
            'statement_date' => 4, 'due_date' => 28, 'interest_saving_balance' => 0,
            'balance' => 760, 'pending' => 25, 'interest_free_balance' => 0, 'interest_free_balance_payment' => 0,
        ]);
        Feed::factory()->for($connection->user)->for($connection, 'connection')->for($card, 'associated')->create([
            'id' => PlaidSync::feedId($connection, 'account-1'), 'source' => 'plaid',
            'kind' => 'card', 'available_for_sync' => true, 'use_balance' => $useBalance,
        ]);

        return $card;
    }

    private function liabilities(array $statement = []): array
    {
        return [
            'item' => ['institution_id' => 'ins_56', 'item_id' => 'item-1'],
            'liabilities' => ['credit' => [$statement + [
                'account_id' => 'account-1', 'last_statement_issue_date' => '2026-04-04',
                'last_statement_balance' => 600.45, 'next_payment_due_date' => '2026-04-28',
            ]]],
        ];
    }

    #[Test]
    public function a_statement_before_upkeep_includes_one_installment_and_excludes_pending_and_new_spending(): void
    {
        $this->travelTo('2026-04-04 10:00:00');
        $connection = $this->connection(['plaid_item_key' => hash('sha256', 'item-1')]);
        $card = $this->mappedCard($connection, ['interest_free_balance' => 300, 'interest_free_balance_payment' => 50]);
        $accounts = $this->accounts(900);
        $accounts['item']['item_id'] = 'item-1';
        $accounts['accounts'][] = ['account_id' => 'other', 'type' => 'credit', 'balances' => ['iso_currency_code' => 'USD', 'current' => 88]];
        Http::fake([
            self::API.'transactions/sync' => Http::response($this->page('first')),
            self::API.'accounts/get' => Http::response($accounts),
            self::API.'liabilities/get' => Http::response($this->liabilities()),
        ]);

        app(PlaidSync::class)->run($connection);
        DebitIFB::dispatchSync();
        GuessISB::dispatchSync();

        Http::assertSent(fn (Request $request): bool => $request->url() === self::API.'liabilities/get'
            && $request['access_token'] === $connection->access_token && $request['options']['account_ids'] === ['account-1']);
        $this->assertSame(350.45, $card->refresh()->interest_saving_balance);
        $this->assertSame(250.0, $card->interest_free_balance);
        $this->assertSame(900.0, $card->balance);
        $this->assertSame(25.0, $card->pending);
        $this->assertSame('2026-04-04', $card->plaid_statement_date->toDateString());
    }

    #[Test]
    public function delayed_liabilities_replace_an_estimate_after_the_installment_without_replaying_a_paid_statement(): void
    {
        $this->travelTo('2026-04-04 20:10:00');
        $connection = $this->connection();
        $card = $this->mappedCard($connection, ['interest_free_balance' => 300, 'interest_free_balance_payment' => 50]);
        Http::fake([
            self::API.'transactions/sync' => fn () => Http::response($this->page('updated')),
            self::API.'accounts/get' => fn () => Http::response($this->accounts(900)),
            self::API.'liabilities/get' => Http::sequence()
                ->push(['error_code' => 'PRODUCT_NOT_READY'], 400)
                ->push($this->liabilities())->push($this->liabilities(['next_payment_due_date' => null])),
        ]);

        $sync = app(PlaidSync::class);
        $this->assertSame('succeeded', $sync->run($connection)->status);
        DebitIFB::dispatchSync();
        GuessISB::dispatchSync();
        $this->assertSame(675.0, $card->refresh()->interest_saving_balance);

        $this->travelTo('2026-04-05');
        $sync->run($connection);
        $this->assertSame(350.45, $card->refresh()->interest_saving_balance);
        $card->update(['interest_saving_balance' => 125]);
        $sync->run($connection);
        $this->assertSame(125.0, $card->refresh()->interest_saving_balance);

        $this->travelTo('2026-04-28 20:00:00');
        ZeroISB::dispatchSync();
        $sync->run($connection);
        $this->assertSame(0.0, $card->refresh()->interest_saving_balance);
        $this->assertNull($card->plaid_statement_date);
        $this->assertSame(900.0, $card->balance);
        Http::assertSentCount(11);
    }

    #[Test]
    public function a_confirmed_zero_statement_prevents_guessing_and_leaves_new_purchases_for_the_next_cycle(): void
    {
        $this->travelTo('2026-04-04');
        $connection = $this->connection();
        $card = $this->mappedCard($connection);
        Http::fake([
            self::API.'transactions/sync' => Http::response($this->page('zero')),
            self::API.'accounts/get' => Http::response($this->accounts(110)),
            self::API.'liabilities/get' => Http::response($this->liabilities(['last_statement_balance' => 0, 'next_payment_due_date' => null])),
        ]);

        app(PlaidSync::class)->run($connection);
        GuessISB::dispatchSync();

        Http::assertSentCount(3);
        $this->assertSame(0.0, $card->refresh()->interest_saving_balance);
        $this->assertSame(0.0, $card->amount_due);
        $this->assertTrue(Card::hasIsb()->whereKey($card)->exists());
        $this->assertFalse(Card::noISBYet()->whereKey($card)->exists());
        $money = SpentPayingSaving::getMoneyData();
        $this->assertSame(0.0, $money['Apr']['spent']);
        $this->assertSame(135.0, $money['May']['spent']);
    }

    #[Test]
    #[DataProvider('unusableStatements')]
    public function unusable_statements_do_not_disrupt_account_sync_or_the_estimate(array $statement, string $item = 'item-1'): void
    {
        $this->travelTo('2026-04-04');
        $connection = $this->connection(['plaid_item_key' => hash('sha256', 'item-1')]);
        $card = $this->mappedCard($connection);
        $accounts = $this->accounts(800);
        $accounts['item']['item_id'] = 'item-1';
        $response = $this->liabilities($statement);
        $response['item']['item_id'] = $item;
        Http::fake([
            self::API.'transactions/sync' => Http::response($this->page('new')),
            self::API.'accounts/get' => Http::response($accounts),
            self::API.'liabilities/get' => Http::response($response),
        ]);

        $run = app(PlaidSync::class)->run($connection);
        GuessISB::dispatchSync();

        Http::assertSentCount(3);
        $this->assertSame('succeeded', $run->status);
        $this->assertSame(825.0, $card->refresh()->interest_saving_balance);
        $this->assertNull($card->plaid_statement_date);
    }

    public static function unusableStatements(): array
    {
        return [
            'different item' => [[], 'other-item'],
            'different account' => [['account_id' => 'other']],
            'missing balance' => [['last_statement_balance' => null]],
            'missing date' => [['last_statement_issue_date' => null]],
            'invalid date' => [['last_statement_issue_date' => '2026-02-31']],
            'future date' => [['last_statement_issue_date' => '2026-04-05']],
            'previous cycle' => [['last_statement_issue_date' => '2026-03-04']],
            'past due' => [['next_payment_due_date' => '2026-04-03']],
        ];
    }

    #[Test]
    public function the_next_statement_can_fill_a_new_cycle_after_a_short_month_and_final_installment(): void
    {
        $this->travelTo('2026-02-04');
        $connection = $this->connection();
        $card = $this->mappedCard($connection, [
            'due_date' => 31, 'interest_free_balance' => 30, 'interest_free_balance_payment' => 40,
        ]);
        Http::fake([
            self::API.'transactions/sync' => fn () => Http::response($this->page('updated')),
            self::API.'accounts/get' => fn () => Http::response($this->accounts(900)),
            self::API.'liabilities/get' => Http::sequence()
                ->push($this->liabilities(['last_statement_issue_date' => '2026-02-04', 'next_payment_due_date' => '2026-02-28']))
                ->push($this->liabilities(['last_statement_issue_date' => '2026-03-04', 'next_payment_due_date' => '2026-03-31', 'last_statement_balance' => 126.08])),
        ]);

        $sync = app(PlaidSync::class);
        $sync->run($connection);
        DebitIFB::dispatchSync();
        $this->assertSame(600.45, $card->refresh()->interest_saving_balance);
        $this->assertSame(0.0, $card->interest_free_balance_payment);
        $this->travelTo('2026-02-28');
        ZeroISB::dispatchSync();
        $this->assertSame(0.0, $card->refresh()->interest_saving_balance);

        $this->travelTo('2026-03-04');
        $sync->run($connection);

        Http::assertSentCount(6);
        $this->assertSame(126.08, $card->refresh()->interest_saving_balance);
    }

    #[Test]
    public function a_mapping_changed_while_liabilities_are_in_flight_does_not_receive_the_old_statement(): void
    {
        $this->travelTo('2026-04-04');
        $connection = $this->connection();
        $original = $this->mappedCard($connection);
        $replacement = Card::factory()->for($connection->user)->create(['interest_saving_balance' => 0]);
        Http::fake([
            self::API.'transactions/sync' => Http::response($this->page('first')),
            self::API.'accounts/get' => Http::response($this->accounts(900)),
            self::API.'liabilities/get' => function () use ($connection, $replacement): PromiseInterface {
                app(BankLedger::class)->map($connection->user, $connection->ledgerFeeds()->sole()->id, 'card:'.$replacement->id, true);

                return Http::response($this->liabilities());
            },
        ]);

        app(PlaidSync::class)->run($connection);

        Http::assertSentCount(3);
        $this->assertSame(900.0, $replacement->refresh()->balance);
        $this->assertNull($original->refresh()->plaid_statement_date);
        $this->assertNull($replacement->plaid_statement_date);
    }

    #[Test]
    public function a_manual_correction_to_an_estimate_survives_the_first_statement_sync(): void
    {
        $this->travelTo('2026-04-04');
        $connection = $this->connection();
        $card = $this->mappedCard($connection);
        GuessISB::dispatchSync();
        $card->update(['interest_saving_balance' => 394.52]);
        Http::fake([
            self::API.'transactions/sync' => Http::response($this->page('first')),
            self::API.'accounts/get' => Http::response($this->accounts(900)),
            self::API.'liabilities/get' => Http::response($this->liabilities()),
        ]);

        app(PlaidSync::class)->run($connection);

        Http::assertSentCount(3);
        $this->assertSame(394.52, $card->refresh()->interest_saving_balance);
        $this->assertNull($card->plaid_statement_date);
    }

    #[Test]
    #[TestWith([false, true], 'transactions only')]
    #[TestWith([true, false], 'liabilities disabled')]
    public function liabilities_require_a_live_balance_mapping_and_enabled_product(bool $useBalance, bool $enabled): void
    {
        $this->travelTo('2026-04-04');
        config(['services.plaid.liabilities_enabled' => $enabled]);
        $connection = $this->connection();
        $card = $this->mappedCard($connection, useBalance: $useBalance);
        Http::fake([
            self::API.'transactions/sync' => Http::response($this->page('first')),
            self::API.'accounts/get' => Http::response($this->accounts(800)),
        ]);

        app(PlaidSync::class)->run($connection);

        Http::assertSentCount(2);
        $this->assertSame(0.0, $card->refresh()->interest_saving_balance);
        $this->assertNull($card->plaid_statement_date);
    }

    #[Test]
    public function missing_liabilities_consent_offers_reauthorization_and_keeps_transaction_sync_active(): void
    {
        $this->travelTo('2026-04-04');
        $connection = $this->connection();
        $card = $this->mappedCard($connection);
        Http::fake([
            self::API.'transactions/sync' => Http::response($this->page('first')),
            self::API.'accounts/get' => Http::response($this->accounts(800)),
            self::API.'liabilities/get' => Http::response(['error_code' => 'ADDITIONAL_CONSENT_REQUIRED'], 400),
        ]);

        app(PlaidSync::class)->run($connection);
        GuessISB::dispatchSync();

        Http::assertSentCount(3);
        $this->assertSame('synced', $connection->refresh()->status);
        $this->assertSame('update_link', $connection->health_action);
        $this->assertSame(825.0, $card->refresh()->interest_saving_balance);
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
