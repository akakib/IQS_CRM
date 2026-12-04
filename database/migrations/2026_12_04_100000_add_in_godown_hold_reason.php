<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A packer's hold reason (owner 2026-12-04): the item is in stock but not at hand (a locked room, the godown, the shop),
 * to be brought. Not a stock out: nothing changes in stock or on the website.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The item to bring is kept on stock_issue_reports too (elsewhere -> brought), apart from the asks to the managers (open).
        Schema::table('stock_issue_reports', function (Blueprint $table) {
            $table->enum('status', ['open', 'marked_out_of_stock', 'marked_pre_order', 'dismissed', 'elsewhere', 'brought'])->default('open')->change();
        });
        if (DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'in_godown')->exists()) {
            return;
        }
        $after = DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'item_not_found')->value('sort_order');
        DB::table('status_reasons')->insert([
            'reason_type' => 'hold', 'label_en' => 'In godown or shop', 'blame_stage' => 'none', 'system_key' => 'in_godown',
            'release_mode' => 'manual', 'counts_as_break' => true, 'is_active' => true, 'sort_order' => $after ?? 99, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'in_godown')->delete();
        DB::table('stock_issue_reports')->whereIn('status', ['elsewhere', 'brought'])->delete();
        Schema::table('stock_issue_reports', function (Blueprint $table) {
            $table->enum('status', ['open', 'marked_out_of_stock', 'marked_pre_order', 'dismissed'])->default('open')->change();
        });
    }
};
