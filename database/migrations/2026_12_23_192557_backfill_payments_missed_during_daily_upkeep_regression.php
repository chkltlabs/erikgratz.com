<?php

use App\Models\Payment;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        Payment::markScheduledPaymentsPaid('2026-12-18', now()->toDateString());
    }

    public function down(): void
    {
        // Keep settled payments intact if the release is rolled back.
    }
};
