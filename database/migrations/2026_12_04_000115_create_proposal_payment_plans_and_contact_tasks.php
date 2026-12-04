<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proposal_payment_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proposal_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->uuid('request_id')->unique();
            $table->json('sources');
            $table->json('allocations');
            $table->timestamp('created_at');
            $table->index(['proposal_id', 'id']);
        });
        Schema::create('proposal_contact_tasks', function (Blueprint $table) {
            $table->foreignId('proposal_id')->primary()->constrained()->cascadeOnDelete();
            $table->string('state', 16);
            $table->timestamp('until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proposal_contact_tasks');
        Schema::dropIfExists('proposal_payment_plans');
    }
};
