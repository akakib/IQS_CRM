<?php

use App\Services\PermissionService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Out of stock needs two people (owner 2026-12-06): packers and moderators only ask, the asks wait on
 * stock_issue_reports, and two different people with products.stock_out (Owner and Manager) say yes before the item
 * goes out here and on the website. The first yes is kept on the item's open asks.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_issue_reports', function (Blueprint $table) {
            $table->foreignId('approved_by')->nullable()->after('note')->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable()->after('approved_by');
            $table->date('approved_restock_date')->nullable()->after('approved_at');
        });

        Artisan::call('permissions:sync');
        $permission = DB::table('permissions')->where('key', 'products.stock_out')->value('id');
        $manager = DB::table('roles')->where('system_key', 'manager')->whereNull('deleted_at')->value('id');
        if ($permission && $manager && ! DB::table('role_permissions')->where('role_id', $manager)->where('permission_id', $permission)->exists()) {
            DB::table('role_permissions')->insert(['role_id' => $manager, 'permission_id' => $permission, 'data_scope' => 'all']);
        }
        app(PermissionService::class)->bump();
    }

    public function down(): void
    {
        Schema::table('stock_issue_reports', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['approved_at', 'approved_restock_date']);
        });
    }
};
