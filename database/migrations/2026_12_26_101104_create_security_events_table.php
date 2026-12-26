<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_events', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('category', 48);
            $table->string('severity', 12)->index();
            $table->string('action', 32);
            $table->string('outcome', 32)->nullable();
            $table->char('subject', 64)->nullable()->index();
            $table->char('version', 12)->nullable();
            $table->boolean('synthetic')->default(false);
            $table->timestamp('restricted_until')->nullable();
            $table->string('notification', 20)->default('none');
            $table->string('status', 20)->default('new')->index();
            $table->unsignedBigInteger('reviewer')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->index('created_at');
            $table->string('surface', 48);
            $table->string('phase', 24);
            $table->string('detector', 48)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('security_events');
    }
};
