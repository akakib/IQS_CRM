<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A packer who holds an order for "Damaged or wrong item on the shelf" ticks which item (owner 2026-12-06), so On hold
 * and the Daily packaging sheet can name it. Kept on stock_issue_reports as "damaged": not an ask to the managers,
 * stock and the website stay as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_issue_reports', function (Blueprint $table) {
            $table->enum('status', ['open', 'marked_out_of_stock', 'marked_pre_order', 'dismissed', 'elsewhere', 'brought', 'damaged'])->default('open')->change();
        });
    }

    public function down(): void
    {
        DB::table('stock_issue_reports')->where('status', 'damaged')->delete();
        Schema::table('stock_issue_reports', function (Blueprint $table) {
            $table->enum('status', ['open', 'marked_out_of_stock', 'marked_pre_order', 'dismissed', 'elsewhere', 'brought'])->default('open')->change();
        });
    }
};
