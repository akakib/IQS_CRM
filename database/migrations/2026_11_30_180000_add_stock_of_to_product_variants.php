<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A size made of another size of the same product (a full box of 42 pieces): its stock is the other one's.
 * stock_of_variant_id = the size on the shelf count, stock_units = how many of it one of this holds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->foreignId('stock_of_variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->decimal('stock_units', 12, 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropConstrainedForeignId('stock_of_variant_id');
            $table->dropColumn('stock_units');
        });
    }
};
