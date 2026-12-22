<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\DB;

/**
 * What happens the moment an order becomes Confirmed:
 * - cost price is frozen on each line (for order P&L),
 * - item availability decides the path: all in stock -> stays Confirmed for
 *   booking; any Pre-order item -> Hold (stock arriving); any out-of-stock
 *   item -> Hold (stock out). Pre-order quantities are counted against the
 *   variant's limit, which flips it to Out of stock when reached.
 */
class ConfirmationEffects
{
    public function __construct(private OrderStateMachine $machine) {}

    public function handle(Order $order, array $from, array $to): void
    {
        if ($to['key'] !== 'confirmed') {
            return;
        }

        DB::statement('UPDATE order_items SET cost_price_snapshot = (SELECT cost_price FROM product_variants WHERE product_variants.id = order_items.variant_id) WHERE order_id = ?', [$order->id]);

        // An admin allowed it without stock: it goes on to booking, not on hold, and it waits for no stock, so it puts
        // nothing on the pre-order limit either.
        if ($order->stock_waived_at) {
            return;
        }

        $items = DB::table('order_items as i')->join('product_variants as v', 'v.id', '=', 'i.variant_id')
            ->where('i.order_id', $order->id)->whereNull('i.stock_arrived_at')->get(['i.variant_id', 'i.name_snapshot', 'v.availability_status']);

        $out = $items->where('availability_status', 'out_of_stock');
        $pre = $items->where('availability_status', 'backorder');

        if ($out->isNotEmpty()) {
            $this->hold($order, 'stock_out', __('Out of stock: :i', ['i' => $out->pluck('name_snapshot')->join(', ')]));

            return;
        }

        if ($pre->isNotEmpty()) {
            app(\App\Services\Catalog\PreorderLimit::class)->take($order->id); // each line once; the limit may make the item Out of stock
            $expected = ProductVariant::whereIn('id', $pre->pluck('variant_id'))->max('expected_restock_date');
            $this->hold($order, 'awaiting_stock', __('Pre-order: :i', ['i' => $pre->pluck('name_snapshot')->join(', ')]));
            if ($expected) {
                $order->forceFill(['hold_expected_date' => $expected])->save();
            }
        }
    }

    private function hold(Order $order, string $reasonKey, string $note): void
    {
        $reason = DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', $reasonKey)->value('id');
        $this->machine->transition($order, 'hold', null, 'system', $reason, $note);
    }
}
