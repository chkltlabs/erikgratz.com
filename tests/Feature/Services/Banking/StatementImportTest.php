<?php

namespace Tests\Feature\Services\Banking;

use App\Models\Account;
use App\Models\Card;
use App\Models\SimpleFin\SimpleFinAccount as Feed;
use App\Models\SimpleFin\SimpleFinTransaction as Transaction;
use App\Models\SimpleFinRule;
use App\Models\Spend;
use App\Models\User;
use App\Services\Banking\BankLedger;
use App\Services\Banking\StatementImport;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StatementImportTest extends TestCase
{
    #[Test]
    public function preview_does_not_write_and_repeating_an_import_preserves_identical_purchases_and_review_decisions(): void
    {
        $user = User::factory()->admin()->create();
        $account = Account::factory()->for($user)->create(['balance' => 80]);
        $spend = Spend::factory()->bare()->noPayments()->create();
        SimpleFinRule::factory()->create(['pattern' => 'coffee', 'spend_id' => $spend->id, 'spend_type' => 'spend']);
        $service = app(StatementImport::class);
        $file = UploadedFile::fake()->createWithContent('wpcu.csv', "\xEF\xBB\xBFDate,Description,Amount\n02/10/2026,Coffee,-3.45\n02/10/2026,Coffee,-3.45\n02/13/2026,Pay,\"$1,235.40\"\n");
        $target = 'account:'.$account->id;

        $preview = $service->run($user, $file, $target, false);

        $this->assertSame(3, $preview['new']);
        $this->assertNull($preview['balance']);
        $this->assertDatabaseCount('simple_fin_accounts', 0);
        $this->assertDatabaseCount('simple_fin_transactions', 0);

        $service->run($user, $file, $target, false, $preview['digest']);
        $first = Transaction::where('spend_id', $spend->id)->firstOrFail();
        $first->update(['is_confirmed' => true]);
        $repeat = $service->run($user, $file, $target, false, $preview['digest']);

        $this->assertSame(3, $repeat['skipped']);
        $this->assertDatabaseCount('simple_fin_transactions', 3);
        $this->assertSame('-3.45', $first->amount);
        $this->assertTrue($first->fresh()->is_confirmed);
        $this->assertDatabaseHas('simple_fin_transactions', ['amount' => 1235.40]);
        $this->assertSame(80.0, $account->fresh()->balance);
    }

    #[Test]
    public function quicken_uses_stable_ids_and_only_applies_a_dated_balance_after_approval(): void
    {
        $user = User::factory()->admin()->create();
        $account = Account::factory()->for($user)->create(['balance' => 80]);
        $service = app(StatementImport::class);
        $target = 'account:'.$account->id;
        $text = '<OFX><STMTRS><CURDEF>USD<ACCTID>123456<STMTTRN><DTPOSTED>20260703120000<TRNAMT>-7.80<FITID>xyz<NAME>Shop &amp; Co</STMTTRN><LEDGERBAL><BALAMT>72.20<DTASOF>20260704000000</LEDGERBAL>';
        $file = UploadedFile::fake()->createWithContent('wpcu.qfx', $text);
        $preview = $service->run($user, $file, $target, false);
        $service->run($user, $file, $target, false, $preview['digest']);

        $feed = Feed::sole();
        $this->assertSame('Shop & Co', $feed->transactions()->sole()->description);
        $this->assertSame('72.20', $feed->balance);
        $this->assertSame(80.0, $account->fresh()->balance);
        $this->assertStringNotContainsString('123456', $feed->toJson());
        app(BankLedger::class)->map($user, $feed->id, $target, true);
        $this->assertSame(72.2, $account->fresh()->balance);

        $other = UploadedFile::fake()->createWithContent('other.ofx', str_replace('123456', '654321', $text));
        $this->expectExceptionMessage('different account');
        $service->run($user, $other, $target, false);
    }

    #[Test]
    public function debit_credit_columns_and_reversed_card_amounts_are_normalized(): void
    {
        $user = User::factory()->admin()->create();
        $target = 'card:'.Card::factory()->for($user)->create()->id;
        $service = app(StatementImport::class);
        $file = UploadedFile::fake()->createWithContent('card.csv', "Post Date,Description,Debit,Credit\n2026-03-05,Shop,17.90,\n2026-03-07,Refund,,10");
        $this->assertSame(['-17.90', '10.00'], array_column($service->run($user, $file, $target, false)['sample'], 'amount'));
        $file = UploadedFile::fake()->createWithContent('amex.csv', "Date,Description,Amount\n03/05/2026,Shop,17.90");
        $this->assertSame('-17.90', $service->run($user, $file, $target, true)['sample'][0]['amount']);
    }

    #[Test]
    public function another_owners_account_cannot_be_chosen(): void
    {
        $user = User::factory()->admin()->create();
        $target = 'account:'.Account::factory()->create()->id;
        $file = UploadedFile::fake()->createWithContent('wpcu.csv', "Date,Description,Amount\n2026-02-10,Coffee,-3.45");
        $this->expectException(ModelNotFoundException::class);
        app(StatementImport::class)->run($user, $file, $target, false);
    }

    #[Test]
    #[DataProvider('badFiles')]
    public function invalid_statements_never_reach_the_ledger(string $name, string $text, string $reason): void
    {
        $user = User::factory()->admin()->create();
        $account = Account::factory()->for($user)->create();
        $file = UploadedFile::fake()->createWithContent($name, $text);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($reason);
        app(StatementImport::class)->run($user, $file, 'account:'.$account->id, false, 'invalid');
    }

    public static function badFiles(): array
    {
        return [
            ['bad.csv', 'foo', 'CSV needs'],
            ['bad.csv', "Date,Description,Amount\n02/30/2026,Shop,4", 'valid posting dates'],
            ['bad.csv', "Date,Description,Amount\n02/01/2026,Shop,4.234", 'amount is invalid'],
            ['bad.csv', "Date,Description,Amount\n02/01/2026,Shop,4", 'destination changed'],
            ['bad.csv', "Date,Description,Amount,Account\n02/01/2026,Shop,4,one\n02/01/2026,Gas,7,two", 'one account'],
            ['bad.csv', "Date,Description,Amount,Currency\n02/01/2026,Shop,4,CAD", 'use USD'],
            ['bad.ofx', '<!DOCTYPE OFX><OFX><STMTRS>', 'single account'],
            ['bad.ofx', '<OFX><STMTRS><CURDEF>EUR', 'Only USD'],
            ['bad.xlsx', 'spreadsheet', 'Save Excel'],
        ];
    }
}
