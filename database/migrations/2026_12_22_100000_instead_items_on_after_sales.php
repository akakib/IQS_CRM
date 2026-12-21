<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An exchange for a different item, picked in the same popup (owner 2026-12-22): the customer gives back some pieces and
 * takes these instead, at today's price. The pieces' worth pays for them; less, the rest goes back to the customer; more,
 * the rider collects the difference. [{variant_id, qty}]
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('after_sales', function (Blueprint $table) {
            $table->json('instead_items')->nullable()->after('extra_items');
        });
    }

    public function down(): void
    {
        Schema::table('after_sales', fn (Blueprint $table) => $table->dropColumn('instead_items'));
    }
};
