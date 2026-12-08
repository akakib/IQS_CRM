<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An exchange may take more items than it gives back (owner 2026-12-08, IQ11741): picked in the exchange popup while
 * talking to the customer, kept on the ask until it is approved, then put on the new order at their price, which the
 * customer pays. [{variant_id, qty}]
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('after_sales', function (Blueprint $table) {
            $table->json('extra_items')->nullable()->after('refund_delivery');
        });
    }

    public function down(): void
    {
        Schema::table('after_sales', fn (Blueprint $table) => $table->dropColumn('extra_items'));
    }
};
