<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Database\Migrations\Migration;

/** The night alert for a handover left open: the type, and on an installed system the default rule (manager and owner, in the app). */
return new class extends Migration
{
    public function up(): void
    {
        if (! DB::table('notification_rules')->exists()) {
            return; // a fresh database: NotificationSeeder adds it
        }
        $type = DB::table('notification_types')->where('system_key', 'handover_left_open')->value('id')
            ?? DB::table('notification_types')->insertGetId(['system_key' => 'handover_left_open', 'name' => 'A handover was not finished by night',
                'default_priority' => 'normal', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        if (DB::table('notification_rules')->where('type_id', $type)->exists()) {
            return;
        }
        $roles = DB::table('roles')->whereNotNull('system_key')->pluck('id', 'system_key');
        foreach (\Database\Seeders\NotificationSeeder::defaultsFor('handover_left_open') as [$target, $roleKey, $inApp, $telegram]) {
            if ($roleKey && ! isset($roles[$roleKey])) {
                continue;
            }
            DB::table('notification_rules')->insert(['type_id' => $type, 'target' => $target, 'role_id' => $roleKey ? $roles[$roleKey] : null,
                'channel_in_app' => $inApp, 'channel_telegram' => $telegram, 'channel_sms' => false, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void {}
};
