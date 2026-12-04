<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposal_provider_payments', function (Blueprint $table) {
            $table->timestamp('checked_at')->nullable();
            $table->unsignedBigInteger('refunded_amount')->default(0);
            $table->string('review_reason', 24)->nullable();
            $table->index(['status', 'checked_at']);
        });
    }

    public function down(): void
    {
        Schema::table('proposal_provider_payments', function (Blueprint $table) {
            $table->dropIndex(['status', 'checked_at']);
            $table->dropColumn(['checked_at', 'refunded_amount', 'review_reason']);
        });
    }
};
