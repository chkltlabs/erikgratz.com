<?php

use ChkltLabs\LaravelPlaid\Models\Connection;
use ChkltLabs\LaravelPlaid\Models\Institution;
use ChkltLabs\LaravelPlaid\StoreFinancialData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            DB::table('bank_connections')->chunkById(100, function ($connections): void {
                foreach ($connections as $old) {
                    $institution = Institution::firstOrCreate([
                        'environment' => $old->environment, 'provider_id' => $old->institution_id,
                    ], ['name' => $old->institution]);
                    DB::table('plaid_connections')->insertOrIgnore([
                        'id' => $old->id, 'owner_type' => 'user', 'owner_id' => (string) $old->user_id,
                        'environment' => $old->environment, 'plaid_institution_id' => $institution->id,
                        'institution' => $old->institution, 'institution_id' => $old->institution_id,
                        'plaid_item_key' => $old->plaid_item_key, 'access_token' => $old->access_token,
                        'cursor' => null, 'status' => $old->status, 'last_synced_at' => $old->last_synced_at,
                        'created_at' => $old->created_at, 'updated_at' => $old->updated_at,
                    ]);

                    $this->restoreArchivedData(Connection::findOrFail($old->id));
                }
            });
            $this->resetPostgresSequence('plaid_connections');
        });

        $this->pointFeedsAt('plaid_connections');

        DB::transaction(function (): void {
            DB::table('bank_connections')->update(['access_token' => null, 'cursor' => null]);
            DB::table('plaid_responses')->delete();
        });
    }

    private function restoreArchivedData(Connection $connection): void
    {
        $current = null;
        $pages = [];
        $commit = function () use ($connection, &$current, &$pages): void {
            if ($current !== null) {
                [$accountResponse, $observedAt] = $current;
                $run = $connection->syncRuns()->create([
                    'status' => 'imported', 'page_count' => count($pages), 'created_at' => $observedAt,
                ]);
                app(StoreFinancialData::class)->store($connection, $run, $accountResponse, $pages);
            }
            $pages = [];
        };
        DB::table('plaid_responses')->where('bank_connection_id', $connection->id)->orderBy('id')->chunkById(100, function ($rows) use ($connection, $commit, &$current, &$pages): void {
            foreach ($rows as $row) {
                DB::table('plaid_api_responses')->insertOrIgnore([
                    'connection_id' => $connection->id, 'endpoint' => $row->endpoint,
                    'fingerprint' => $row->fingerprint, 'payload' => $row->payload,
                    'created_at' => $row->created_at, 'updated_at' => $row->updated_at,
                ]);
                $payload = json_decode(app('encrypter')->decrypt($row->payload, false), flags: JSON_THROW_ON_ERROR);
                if ($row->endpoint === 'accounts/get' && is_array($payload->accounts ?? null)) {
                    $commit();
                    $current = [$payload, $row->created_at];
                } elseif ($row->endpoint === 'transactions/sync') {
                    $pages[] = $payload;
                }
            }
        });
        $commit();
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            DB::table('plaid_connections')->where('owner_type', 'user')->chunkById(100, function ($connections): void {
                foreach ($connections as $connection) {
                    DB::table('bank_connections')->updateOrInsert(['id' => $connection->id], [
                        'user_id' => $connection->owner_id, 'environment' => $connection->environment,
                        'institution' => $connection->institution, 'institution_id' => $connection->institution_id,
                        'plaid_item_key' => $connection->plaid_item_key, 'access_token' => $connection->access_token,
                        'cursor' => $connection->cursor, 'status' => $connection->status,
                        'last_synced_at' => $connection->last_synced_at,
                        'created_at' => $connection->created_at, 'updated_at' => $connection->updated_at,
                    ]);
                    DB::table('plaid_api_responses')->where('connection_id', $connection->id)->orderBy('id')->chunkById(100, function ($rows) use ($connection): void {
                        foreach ($rows as $row) {
                            DB::table('plaid_responses')->insertOrIgnore([
                                'bank_connection_id' => $connection->id, 'endpoint' => $row->endpoint,
                                'fingerprint' => $row->fingerprint, 'payload' => $row->payload,
                                'created_at' => $row->created_at, 'updated_at' => $row->updated_at,
                            ]);
                        }
                    });
                }
            });
            $this->resetPostgresSequence('bank_connections');
        });

        $this->pointFeedsAt('bank_connections');
    }

    private function pointFeedsAt(string $tableName): void
    {
        Schema::table('bank_feed_accounts', fn (Blueprint $table) => $table->dropForeign(['bank_connection_id']));
        Schema::table('bank_feed_accounts', fn (Blueprint $table) => $table->foreign('bank_connection_id')
            ->references('id')->on($tableName)->nullOnDelete());
    }

    private function resetPostgresSequence(string $table): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $last = DB::table($table)->max('id');
            DB::statement("SELECT setval(pg_get_serial_sequence(?, 'id'), ?, ?)", [$table, $last ?? 1, $last !== null]);
        }
    }
};
