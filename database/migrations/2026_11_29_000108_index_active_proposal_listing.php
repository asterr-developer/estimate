<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', fn (Blueprint $table) => $table->index(['owner', 'archived_at', 'id'], 'proposals_owner_archive_id'));
    }

    public function down(): void
    {
        Schema::table('proposals', fn (Blueprint $table) => $table->dropIndex('proposals_owner_archive_id'));
    }
};
