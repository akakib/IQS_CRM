<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The person who asked to mark an item out of stock can take the ask back while the managers have not decided
 * (owner 2026-12-29): the item came in again, or it was a mistake. Kept as "withdrawn", with who and when.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_issue_reports', function (Blueprint $table) {
            $table->enum('status', ['open', 'marked_out_of_stock', 'marked_pre_order', 'dismissed', 'elsewhere', 'brought', 'damaged', 'withdrawn'])->default('open')->change();
        });
    }

    public function down(): void
    {
        DB::table('stock_issue_reports')->where('status', 'withdrawn')->update(['status' => 'dismissed']);
        Schema::table('stock_issue_reports', function (Blueprint $table) {
            $table->enum('status', ['open', 'marked_out_of_stock', 'marked_pre_order', 'dismissed', 'elsewhere', 'brought', 'damaged'])->default('open')->change();
        });
    }
};
