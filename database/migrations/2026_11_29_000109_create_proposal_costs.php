<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('proposal_costs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proposal_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('line_index');
            $table->unsignedBigInteger('unit_cost_cents');
            $table->unique(['proposal_id', 'line_index']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proposal_costs');
    }
};
