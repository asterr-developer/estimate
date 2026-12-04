<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proposal_provider_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('proposal_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('payment_index');
            $table->unsignedBigInteger('amount');
            $table->uuid('external_id')->nullable()->unique();
            $table->string('status', 20);
            $table->string('confirmation_url', 2048)->nullable();
            $table->timestamp('created_at');
            $table->index(['proposal_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proposal_provider_payments');
    }
};
