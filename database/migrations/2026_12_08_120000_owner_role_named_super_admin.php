<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The full-access role is called Super Admin (owner 2026-12-08): "Owner" was confusing, as the business partners are
 * owners too but do not hold this role. Only the name changes (system_key stays 'owner'); a name someone already
 * changed by hand is left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('roles')->where('system_key', 'owner')->where('name', 'Owner')->update(['name' => 'Super Admin', 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('roles')->where('system_key', 'owner')->where('name', 'Super Admin')->update(['name' => 'Owner', 'updated_at' => now()]);
    }
};
