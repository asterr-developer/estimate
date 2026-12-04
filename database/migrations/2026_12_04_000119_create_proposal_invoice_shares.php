<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proposal_invoice_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained('proposal_invoices')->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->timestamp('created_at');
            $table->timestamp('revoked_at')->nullable();
            $table->index(['invoice_id', 'revoked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proposal_invoice_shares');
    }
};
