<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = [
        'simple_fin_organizations' => 'bank_institutions',
        'simple_fin_accounts' => 'bank_feed_accounts',
        'simple_fin_transactions' => 'bank_transactions',
        'simple_fin_rules' => 'transaction_rules',
    ];

    private const COLUMNS = [
        'simple_fin_organization_id' => 'bank_institution_id',
        'simple_fin_account_id' => 'bank_feed_account_id',
    ];

    private const OLD_SNAPSHOT_KEY = 'App\Models\SimpleFin\SimpleFinAccount';

    private const SNAPSHOT_KEY = 'App\Models\Banking\BankFeedAccount';

    public function up(): void
    {
        $this->renameLedger(reverse: false);
        $this->renameSnapshotAccounts(reverse: false);

        Schema::table('bank_feed_accounts', function (Blueprint $table): void {
            $table->foreignId('bank_connection_id')->nullable()->constrained('plaid_connections')->nullOnDelete();
            $table->string('source', 16)->nullable();
            $table->string('statement_account', 64)->nullable();
            $table->string('kind', 16)->nullable();
            $table->boolean('available_for_sync')->default(false);
            $table->boolean('use_balance')->default(false);
            $table->decimal('balance', 15, 2)->nullable()->change();
            $table->decimal('available_balance', 15, 2)->nullable()->change();
            $table->timestamp('balance_date')->nullable()->change();
        });
        Schema::table('bank_transactions', function (Blueprint $table): void {
            $table->timestamp('removed_at')->nullable();
            $table->string('transfer_pair', 64)->nullable()->index();
        });

        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('simple_fin_url'));
        Schema::table('bank_institutions', fn (Blueprint $table) => $table->dropColumn('sfin_url'));
    }

    public function down(): void
    {
        Schema::table('bank_transactions', fn (Blueprint $table) => $table->dropColumn(['removed_at', 'transfer_pair']));
        Schema::table('bank_feed_accounts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('bank_connection_id');
            $table->dropColumn(['source', 'kind', 'use_balance', 'statement_account', 'available_for_sync']);
        });
        $this->renameLedger(reverse: true);
        $this->renameSnapshotAccounts(reverse: true);

        // Rollback restores the columns without restoring obsolete credentials.
        Schema::table('users', fn (Blueprint $table) => $table->string('simple_fin_url', 1024)->nullable());
        Schema::table('simple_fin_organizations', fn (Blueprint $table) => $table->string('sfin_url')->nullable());
    }

    private function renameLedger(bool $reverse): void
    {
        $tables = $reverse ? array_flip(self::TABLES) : self::TABLES;
        $columns = $reverse ? array_flip(self::COLUMNS) : self::COLUMNS;
        [$institutions, $accounts, $transactions] = array_keys($tables);
        [$institutionId, $feedId] = array_keys($columns);

        Schema::table($transactions, fn (Blueprint $table) => $table->dropForeign([$feedId]));
        Schema::table($accounts, function (Blueprint $table) use ($institutionId): void {
            $table->dropForeign([$institutionId]);
            $table->dropForeign(['user_id']);
        });

        foreach ($tables as $old => $new) {
            Schema::rename($old, $new);
        }

        Schema::table($tables[$accounts], fn (Blueprint $table) => $table->renameColumn($institutionId, $columns[$institutionId]));
        Schema::table($tables[$transactions], fn (Blueprint $table) => $table->renameColumn($feedId, $columns[$feedId]));

        foreach ($tables as $name) {
            foreach (Schema::getIndexes($name) as $index) {
                $renamedIndex = strtr($index['name'], $tables + $columns);
                if ($renamedIndex !== $index['name']) {
                    Schema::table($name, fn (Blueprint $table) => $table->renameIndex($index['name'], $renamedIndex));
                }
            }
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement($reverse
                ? 'ALTER SEQUENCE transaction_rules_id_seq RENAME TO simple_fin_rules_id_seq'
                : 'ALTER SEQUENCE simple_fin_rules_id_seq RENAME TO transaction_rules_id_seq');
        }

        Schema::table($tables[$accounts], function (Blueprint $table) use ($columns, $institutionId, $tables, $institutions): void {
            $table->foreign($columns[$institutionId])->references('id')->on($tables[$institutions])->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
        Schema::table($tables[$transactions], function (Blueprint $table) use ($columns, $feedId, $tables, $accounts): void {
            $table->foreign($columns[$feedId])->references('id')->on($tables[$accounts])->cascadeOnDelete();
        });
    }

    private function renameSnapshotAccounts(bool $reverse): void
    {
        [$oldKey, $newKey] = $reverse
            ? [self::SNAPSHOT_KEY, self::OLD_SNAPSHOT_KEY]
            : [self::OLD_SNAPSHOT_KEY, self::SNAPSHOT_KEY];
        [$oldColumn, $newColumn] = $reverse
            ? ['bank_institution_id', 'simple_fin_organization_id']
            : ['simple_fin_organization_id', 'bank_institution_id'];

        DB::table('state_dumps')->select(['id', 'data'])->chunkById(100, function ($snapshots) use ($oldKey, $newKey, $oldColumn, $newColumn): void {
            foreach ($snapshots as $snapshot) {
                $data = json_decode($snapshot->data, flags: JSON_THROW_ON_ERROR);
                if (! isset($data->{$oldKey})) {
                    continue;
                }

                $data->{$newKey} = $data->{$oldKey};
                unset($data->{$oldKey});

                foreach ($data->{$newKey} as $account) {
                    if (isset($account->{$oldColumn})) {
                        $account->{$newColumn} = $account->{$oldColumn};
                        unset($account->{$oldColumn});
                    }
                }

                DB::table('state_dumps')->where('id', $snapshot->id)->update([
                    'data' => json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                ]);
            }
        });
    }
};
