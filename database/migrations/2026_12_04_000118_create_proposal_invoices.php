<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proposal_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proposal_id')->constrained()->restrictOnDelete();
            $table->uuid('request_id')->unique();
            $table->date('issued_on');
            $table->json('snapshot');
            $table->json('summary');
            $table->timestamp('cancelled_at')->nullable();
            $table->index(['proposal_id', 'cancelled_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proposal_invoices');
    }
};
