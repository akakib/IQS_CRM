<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An advance hold whose customer did not answer 3 times goes to No response (owner 2026-12-06), so it is called
 * again like any other order and the website shows No Response instead of Processing. By the system only.
 */
return new class extends Migration
{
    public function up(): void
    {
        $ids = DB::table('order_statuses')->whereIn('system_key', ['hold', 'no_answer'])->pluck('id', 'system_key');
        if (! isset($ids['hold'], $ids['no_answer'])) {
            return; // a fresh database: the seeder adds it
        }
        if (! DB::table('order_status_transitions')->where('from_status_id', $ids['hold'])->where('to_status_id', $ids['no_answer'])->exists()) {
            DB::table('order_status_transitions')->insert(['from_status_id' => $ids['hold'], 'to_status_id' => $ids['no_answer'], 'permission_key' => null,
                'requires_reason' => false, 'system_only' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        $ids = DB::table('order_statuses')->whereIn('system_key', ['hold', 'no_answer'])->pluck('id', 'system_key');
        DB::table('order_status_transitions')->where('from_status_id', $ids['hold'] ?? 0)->where('to_status_id', $ids['no_answer'] ?? 0)->delete();
    }
};
