<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Link a payment-receipt email row to the payment it acknowledges, so a
 * delayed/retried receipt always quotes the payment that triggered it —
 * not whatever payment happens to be latest when the job eventually runs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_emails', function (Blueprint $table) {
            $table->uuid('payment_id')->nullable()->after('invoice_id');
            $table->foreign('payment_id')->references('id')->on('payments')->nullOnDelete();
            $table->index(['payment_id']);
        });
    }

    public function down(): void
    {
        Schema::table('invoice_emails', function (Blueprint $table) {
            $table->dropForeign(['payment_id']);
            $table->dropColumn('payment_id');
        });
    }
};
