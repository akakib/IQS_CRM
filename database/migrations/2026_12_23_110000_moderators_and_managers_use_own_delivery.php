<?php

use App\Services\PermissionService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Own delivery is used by moderators and managers (owner 2026-12-23), not only the Super Admin: the Manager role gets
 * orders.own_delivery for every order, the Moderator role for the orders they hold (the same reach as their orders).
 * A role made by hand gets it when the owner ticks it in Roles.
 */
return new class extends Migration
{
    public function up(): void
    {
        Artisan::call('permissions:sync');
        $permission = DB::table('permissions')->where('key', 'orders.own_delivery')->value('id');
        foreach (['manager' => 'all', 'moderator' => 'own'] as $role => $scope) {
            $roleId = DB::table('roles')->where('system_key', $role)->whereNull('deleted_at')->value('id');
            if ($permission && $roleId && ! DB::table('role_permissions')->where('role_id', $roleId)->where('permission_id', $permission)->exists()) {
                DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permission, 'data_scope' => $scope]);
            }
        }
        app(PermissionService::class)->bump();
    }

    public function down(): void
    {
        $permission = DB::table('permissions')->where('key', 'orders.own_delivery')->value('id');
        DB::table('role_permissions')->where('permission_id', $permission)
            ->whereIn('role_id', DB::table('roles')->whereIn('system_key', ['manager', 'moderator'])->pluck('id'))->delete();
        app(PermissionService::class)->bump();
    }
};
