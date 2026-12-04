<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proposal_email_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proposal_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20);
            $table->timestamp('created_at');
            $table->index(['proposal_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proposal_email_attempts');
    }
};
