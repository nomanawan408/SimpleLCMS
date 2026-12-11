<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Invoice email delivery tracking + client payment reminders.
 *
 * Purely additive: existing invoices keep working untouched, and the
 * reminders flag defaults to off so a deploy never starts emailing real
 * clients on its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('firms', function (Blueprint $table) {
            $table->string('company_number')->nullable();
            $table->string('signature_path')->nullable();
            $table->boolean('invoice_reminders_enabled')->default(false);
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->timestamp('last_emailed_at')->nullable();
            $table->string('last_emailed_to')->nullable();
            $table->unsignedInteger('emails_sent_count')->default(0);
        });

        Schema::create('invoice_emails', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('firm_id');
            $table->uuid('invoice_id');
            $table->uuid('user_id')->nullable();
            $table->string('type', 40);
            $table->string('recipient_email');
            $table->string('recipient_name')->nullable();
            $table->string('subject');
            $table->text('message')->nullable();
            $table->string('status', 20)->default('queued');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->foreign('firm_id')->references('id')->on('firms')->onDelete('cascade');
            $table->foreign('invoice_id')->references('id')->on('invoices')->onDelete('cascade');
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();

            $table->index(['invoice_id', 'type']);
            $table->index(['firm_id', 'status']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_emails');

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn(['last_emailed_at', 'last_emailed_to', 'emails_sent_count']);
        });

        Schema::table('firms', function (Blueprint $table) {
            $table->dropColumn(['company_number', 'signature_path', 'invoice_reminders_enabled']);
        });
    }
};
