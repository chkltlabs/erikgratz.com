<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cards', function (Blueprint $table): void {
            $table->date('plaid_statement_date')->nullable();
            $table->double('estimated_isb')->nullable();
            $table->date('interest_free_balance_debited_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('cards', function (Blueprint $table): void {
            $table->dropColumn(['plaid_statement_date', 'estimated_isb', 'interest_free_balance_debited_on']);
        });
    }
};
