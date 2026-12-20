<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Split delivery (owner 2026-12-19): the items in stock go now, the ones still waiting go later on a linked order
 * (orders.split_of_id), free delivery unless someone types a charge. That order is the same sale, never a new order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('split_of_id')->nullable()->after('exchange_of_id')->constrained('orders')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('split_of_id');
        });
    }
};
