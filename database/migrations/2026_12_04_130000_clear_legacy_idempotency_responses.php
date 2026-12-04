<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('idempotency_keys')->delete();
    }

    public function down(): void
    {
        // Expired responses cannot be replayed.
    }
};
