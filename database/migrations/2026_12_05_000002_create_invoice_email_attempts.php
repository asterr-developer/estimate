<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_email_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained('proposal_invoices')->cascadeOnDelete();
            $table->foreignId('share_id')->constrained('proposal_invoice_shares')->cascadeOnDelete();
            $table->uuid('request_id')->unique();
            $table->string('kind', 12);
            $table->string('status', 20);
            $table->string('recipient_hash', 64);
            $table->timestamp('created_at');
            $table->timestamp('sent_at')->nullable();
            $table->index(['invoice_id', 'kind', 'id']);
        });
        Schema::table('proposal_receipts', function (Blueprint $table) {
            $table->foreignId('invoice_id')->nullable()->constrained('proposal_invoices')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('proposal_receipts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('invoice_id');
        });
        Schema::dropIfExists('invoice_email_attempts');
    }
};
