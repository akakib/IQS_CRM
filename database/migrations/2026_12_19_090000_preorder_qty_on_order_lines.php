<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a line put on its item's pre-order count (PreorderLimit), so a cancel or an edit gives exactly that back.
 * Nothing to fill in: no pre-order was counted on production before this (checked 2026-12-19).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->decimal('backorder_qty', 12, 3)->nullable()->after('qty');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', fn (Blueprint $table) => $table->dropColumn('backorder_qty'));
    }
};
