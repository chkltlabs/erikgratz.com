<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_daily_metrics', function (Blueprint $table): void {
            $table->id();
            $table->date('day');
            $table->string('metric', 48);
            $table->string('model', 96)->default('');
            $table->unsignedBigInteger('count')->default(0);
            $table->unique(['day', 'phase', 'surface', 'detector', 'metric', 'model'], 'security_metric_key');
            $table->string('surface', 48);
            $table->string('phase', 24);
            $table->string('detector', 48)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('security_daily_metrics');
    }
};
