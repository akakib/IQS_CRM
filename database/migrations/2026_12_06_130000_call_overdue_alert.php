<?php

use Database\Seeders\NotificationSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** A due call nobody made for hours (owner 2026-12-06): the type, and on an installed system the default rule (managers, in the app and on Telegram). */
return new class extends Migration
{
    public function up(): void
    {
        if (! DB::table('notification_rules')->exists()) {
            return; // a fresh database: NotificationSeeder adds it
        }
        $type = DB::table('notification_types')->where('system_key', 'call_overdue')->value('id')
            ?? DB::table('notification_types')->insertGetId(['system_key' => 'call_overdue', 'name' => 'A call that is due was not made for hours',
                'default_priority' => 'normal', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        if (DB::table('notification_rules')->where('type_id', $type)->exists()) {
            return;
        }
        $roles = DB::table('roles')->whereNotNull('system_key')->pluck('id', 'system_key');
        foreach (NotificationSeeder::defaultsFor('call_overdue') as [$target, $roleKey, $inApp, $telegram]) {
            if ($roleKey && ! isset($roles[$roleKey])) {
                continue;
            }
            DB::table('notification_rules')->insert(['type_id' => $type, 'target' => $target, 'role_id' => $roleKey ? $roles[$roleKey] : null,
                'channel_in_app' => $inApp, 'channel_telegram' => $telegram, 'channel_sms' => false, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void {}
};
