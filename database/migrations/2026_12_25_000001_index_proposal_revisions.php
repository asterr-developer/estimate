<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->index(['owner', 'revision_of'], 'proposals_owner_revision_index');
        });
        Schema::table('workspace_records', function (Blueprint $table) {
            $table->index(['user_id', 'kind', 'id'], 'workspace_catalog_index');
        });
    }

    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->dropIndex('proposals_owner_revision_index');
        });
        Schema::table('workspace_records', function (Blueprint $table) {
            $table->dropIndex('workspace_catalog_index');
        });
    }
};
