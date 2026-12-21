<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposal_invoice_shares', function (Blueprint $table) {
            $table->timestamp('expires_at')->nullable();
        });
        Schema::table('proposal_email_attempts', function (Blueprint $table) {
            $table->uuid('request_id')->nullable();
            $table->string('recipient_hash', 64)->nullable();
            $table->unique(['proposal_id', 'request_id']);
        });
    }

    public function down(): void
    {
        Schema::table('proposal_email_attempts', function (Blueprint $table) {
            $table->dropUnique(['proposal_id', 'request_id']);
            $table->dropColumn(['request_id', 'recipient_hash']);
        });
        Schema::table('proposal_invoice_shares', fn (Blueprint $table) => $table->dropColumn('expires_at'));
    }
};
