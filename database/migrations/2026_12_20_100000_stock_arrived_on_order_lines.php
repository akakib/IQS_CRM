<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stock arrived for this line (StockArrival): it no longer waits, though the item may still be Pre-order or Out of
 * stock for everyone else. Per line, so an order waiting for two items keeps the one that came and waits for the other.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->timestamp('stock_arrived_at')->nullable()->after('backorder_qty');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('stock_arrived_at');
        });
    }
};
