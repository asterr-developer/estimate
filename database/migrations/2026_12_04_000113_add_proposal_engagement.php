<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->timestamp('first_viewed_at')->nullable();
            $table->json('change_followups')->nullable();
        });
        Schema::create('proposal_payment_links', function (Blueprint $table) {
            $table->foreignId('proposal_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('payment_index');
            $table->unsignedBigInteger('remaining');
            $table->string('url', 2048);
            $table->primary(['proposal_id', 'payment_index']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proposal_payment_links');
        Schema::table('proposals', fn (Blueprint $table) => $table->dropColumn(['first_viewed_at', 'change_followups']));
    }
};
