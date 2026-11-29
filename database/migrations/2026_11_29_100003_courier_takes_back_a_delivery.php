<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The courier sometimes takes back Delivered / Partial delivered (the parcel is pending again, or it sends another
 * outcome). The order may then go back to In transit, by the system only (owner 2026-11-29).
 */
return new class extends Migration
{
    public function up(): void
    {
        $ids = DB::table('order_statuses')->whereIn('system_key', ['delivered', 'partial_delivered', 'in_transit'])->pluck('id', 'system_key');
        if (! isset($ids['in_transit'])) {
            return; // a fresh database: the seeder adds them
        }
        foreach (['delivered', 'partial_delivered'] as $from) {
            if (isset($ids[$from]) && ! DB::table('order_status_transitions')->where('from_status_id', $ids[$from])->where('to_status_id', $ids['in_transit'])->exists()) {
                DB::table('order_status_transitions')->insert(['from_status_id' => $ids[$from], 'to_status_id' => $ids['in_transit'], 'permission_key' => null,
                    'requires_reason' => false, 'system_only' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('order_statuses')->whereIn('system_key', ['delivered', 'partial_delivered', 'in_transit'])->pluck('id', 'system_key');
        DB::table('order_status_transitions')->whereIn('from_status_id', [$ids['delivered'] ?? 0, $ids['partial_delivered'] ?? 0])->where('to_status_id', $ids['in_transit'] ?? 0)->delete();
    }
};
