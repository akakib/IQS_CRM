<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many days a Pre-order size takes to deliver, as the website shows it ("15" or "7-10"; empty = the website's own
 * 7-10). Sent with the stock status as the variation's meta _t5_pre_days (owner 2026-12-21).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->string('preorder_days', 10)->nullable()->after('expected_restock_date');
        });
    }

    public function down(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropColumn('preorder_days');
        });
    }
};
