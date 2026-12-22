<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_transactions', function (Blueprint $table): void {
            $table->uuid('household_transfer_pair')->nullable()->index();
            $table->boolean('household_auto_match_excluded')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('bank_transactions', function (Blueprint $table): void {
            $table->dropIndex(['household_transfer_pair']);
            $table->dropColumn(['household_transfer_pair', 'household_auto_match_excluded']);
        });
    }
};
