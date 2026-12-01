<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A line sold in another amount than the product's listed size (owner 2026-12-01): 3 kg of dates listed as 250 g, a
 * box of a thing listed by the piece. custom_qty + custom_unit = what was asked for; the line's qty stays in the
 * item's own unit (12 of the 250 g), so stock, cost and the reports count it with no change. custom_by = who set it
 * and its price. products.packs = how much one box, bag, carton... of a product holds, set once on the product.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $t) {
            $t->decimal('custom_qty', 12, 3)->nullable();
            $t->string('custom_unit', 10)->nullable();
            $t->unsignedBigInteger('custom_by')->nullable();
            $t->timestamp('custom_at')->nullable();
        });
        Schema::table('products', function (Blueprint $t) {
            $t->json('packs')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', fn (Blueprint $t) => $t->dropColumn(['custom_qty', 'custom_unit', 'custom_by', 'custom_at']));
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn('packs'));
    }
};
