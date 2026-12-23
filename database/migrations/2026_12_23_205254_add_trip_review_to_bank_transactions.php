<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_transactions', function (Blueprint $table) {
            $table->foreignId('plaid_transaction_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::create('activity_bank_transaction', function (Blueprint $table) {
            $table->foreignId('activity_id')->constrained()->cascadeOnDelete();
            $table->string('bank_transaction_id');
            $table->foreign('bank_transaction_id')->references('id')->on('bank_transactions')->cascadeOnDelete();
            $table->boolean('approved');
            $table->primary(['activity_id', 'bank_transaction_id'], 'activity_bank_transaction_primary');
            $table->index(['bank_transaction_id', 'approved']);
        });

        DB::table('plaid_transactions')->select(['id', 'connection_id', 'provider_id'])->chunkById(500, function (Collection $rows): void {
            foreach ($rows as $row) {
                // Match the ledger IDs created before there was a Plaid foreign key.
                $id = hash('sha256', 'plaid-txn:'.$row->connection_id.':'.$row->provider_id);
                DB::table('bank_transactions')->where('id', $id)->whereNull('plaid_transaction_id')
                    ->update(['plaid_transaction_id' => $row->id]);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_bank_transaction');
        Schema::table('bank_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('plaid_transaction_id');
        });
    }
};
