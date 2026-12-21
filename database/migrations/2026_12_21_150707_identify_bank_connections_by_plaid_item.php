<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_connections', function (Blueprint $table): void {
            $table->string('plaid_item_key', 64)->nullable();
            $table->unique(['user_id', 'environment', 'plaid_item_key']);
            $table->dropUnique(['user_id', 'environment', 'institution']);
        });
    }

    public function down(): void
    {
        Schema::table('bank_connections', function (Blueprint $table): void {
            $table->unique(['user_id', 'environment', 'institution']);
            $table->dropUnique(['user_id', 'environment', 'plaid_item_key']);
            $table->dropColumn('plaid_item_key');
        });
    }
};
