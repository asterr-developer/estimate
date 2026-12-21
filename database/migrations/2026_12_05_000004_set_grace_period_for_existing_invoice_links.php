<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('proposal_invoice_shares')->whereNull('expires_at')->whereNull('revoked_at')
            ->update(['expires_at' => now()->addDays(30)]);
    }

    public function down(): void
    {
        // The preceding schema migration removes the expiration column.
    }
};
