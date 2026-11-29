<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('mini_requests', function (Blueprint $table) {
            $table->uuid('idempotency_key')->nullable();
            $table->string('request_fingerprint', 64)->nullable();
            $table->unique(['user_id', 'visitor', 'idempotency_key'], 'mini_request_idempotency_unique');
        });
    }

    public function down(): void
    {
        Schema::table('mini_requests', function (Blueprint $table) {
            $table->dropUnique('mini_request_idempotency_unique');
            $table->dropColumn(['idempotency_key', 'request_fingerprint']);
        });
    }
};
