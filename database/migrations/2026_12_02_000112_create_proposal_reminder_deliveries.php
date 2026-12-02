<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proposal_reminder_deliveries', function (Blueprint $table) {
            $table->string('event_key', 64)->primary();
            $table->foreignId('proposal_id')->constrained()->cascadeOnDelete();
            $table->string('status', 16);
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proposal_reminder_deliveries');
    }
};
