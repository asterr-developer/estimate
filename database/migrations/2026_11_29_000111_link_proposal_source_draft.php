<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->foreignId('source_draft_id')->nullable()->constrained('workspace_records')->nullOnDelete();
            $table->foreignId('source_mini_request_id')->nullable()->constrained('mini_requests')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('source_mini_request_id');
            $table->dropConstrainedForeignId('source_draft_id');
        });
    }
};
