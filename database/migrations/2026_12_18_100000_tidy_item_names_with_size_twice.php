<?php

use App\Support\Units;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Order lines saved as "Kunafa Bar – 100g · 100g" (owner 2026-12-18): the size is taken off when the product name
 * already says it, as new orders now save it. Only a line saved exactly as the product's name, " · ", its size name
 * is touched, so a renamed product or a custom line keeps what it had. Packing lists and the return report group
 * by this name, so old and new lines of one item stay one row.
 */
return new class extends Migration
{
    public function up(): void
    {
        $pairs = DB::table('product_variants as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('v.name', '!=', 'Default')->get(['v.id', 'p.name as product', 'v.name as variant'])
            ->filter(fn ($r) => Units::sizeToShow($r->product, $r->variant) === null);

        foreach ($pairs as $r) {
            DB::table('order_items')->where('variant_id', $r->id)
                ->where('name_snapshot', trim($r->product).' · '.trim($r->variant))
                ->update(['name_snapshot' => trim($r->product)]);
        }
    }

    public function down(): void
    {
        // The old names are not needed back: the line still points at its product and size.
    }
};
