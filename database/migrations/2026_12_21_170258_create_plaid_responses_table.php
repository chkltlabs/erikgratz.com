<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plaid_responses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('bank_connection_id')->constrained()->cascadeOnDelete();
            $table->string('endpoint', 24);
            $table->char('fingerprint', 64);
            $table->longText('payload');
            $table->timestamps();
            $table->unique(['bank_connection_id', 'endpoint', 'fingerprint'], 'plaid_responses_connection_endpoint_fingerprint_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plaid_responses');
    }
};
