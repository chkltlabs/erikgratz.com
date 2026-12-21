<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_connections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('environment', 16);
            $table->string('institution');
            $table->string('institution_id');
            $table->text('access_token')->nullable();
            $table->text('cursor')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->string('status')->default('ready');
            $table->timestamps();
            $table->unique(['user_id', 'environment', 'institution']);
        });

        Schema::table('simple_fin_accounts', function (Blueprint $table): void {
            $table->foreignId('bank_connection_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source', 16)->nullable();
            $table->string('statement_account', 64)->nullable();
            $table->string('kind', 16)->nullable();
            $table->boolean('available_for_sync')->default(false);
            $table->boolean('use_balance')->default(false);
            $table->decimal('balance', 15, 2)->nullable()->change();
            $table->decimal('available_balance', 15, 2)->nullable()->change();
            $table->timestamp('balance_date')->nullable()->change();
        });

        Schema::table('simple_fin_transactions', function (Blueprint $table): void {
            $table->timestamp('removed_at')->nullable();
            $table->string('transfer_pair', 64)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('simple_fin_transactions', function (Blueprint $table): void {
            $table->dropColumn(['removed_at', 'transfer_pair']);
        });
        Schema::table('simple_fin_accounts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('bank_connection_id');
            $table->dropColumn(['source', 'kind', 'use_balance', 'statement_account', 'available_for_sync']);
        });
        // Imported rows can have unknown balances. Preserve null rather than inventing a value.
        Schema::dropIfExists('bank_connections');
    }
};
