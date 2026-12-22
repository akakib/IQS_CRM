<?php

namespace App\Services\Catalog;

use App\Models\Order;
use App\Models\ProductVariant;
use App\Services\Orders\OrderService;
use App\Support\Units;
use Illuminate\Support\Facades\DB;

/**
 * A pre-order item's limit (backorder_limit_qty) counts what confirmed orders took (backorder_taken_qty). Each order
 * line remembers what it put on the count (order_items.backorder_qty), so a line counts once however often its order
 * is confirmed, and gives its amount back when the order is cancelled or the line is taken off or made smaller
 * (owner 2026-12-19: a cancelled 20 kg pre-order kept 20 kg of the limit and could make the item sold out early).
 * When the item stops being a pre-order the count starts again at 0 and the lines forget (ProductService).
 */
class PreorderLimit
{
    /**
     * Put an order's pre-order lines on the count: each line once, however often its order is confirmed (held and
     * confirmed again), only what it has not put there yet, remembered on the line so a cancel gives it back. Reaching
     * the limit makes the item Out of stock, here and on the website. Used when an order is confirmed, and when an
     * item becomes Pre-order while confirmed orders already hold it (owner 2026-12-22: those were not counted).
     */
    public function take(int $orderId): void
    {
        $lines = DB::table('order_items as i')->join('product_variants as v', 'v.id', '=', 'i.variant_id')
            ->where('i.order_id', $orderId)->whereNull('i.stock_arrived_at')->where('v.availability_status', 'backorder')
            ->orderBy('i.id')->get(['i.id', 'i.variant_id', 'i.qty', 'i.backorder_qty', 'v.backorder_limit_qty']);
        foreach ($lines as $line) {
            $add = round((float) $line->qty - (float) ($line->backorder_qty ?? 0), 3);
            if ($add <= 0) {
                continue;
            }
            DB::table('order_items')->where('id', $line->id)->update(['backorder_qty' => (float) $line->qty]);
            $taken = (float) DB::table('product_variants')->where('id', $line->variant_id)->lockForUpdate()->value('backorder_taken_qty') + $add;
            $update = ['backorder_taken_qty' => $taken];
            if ($line->backorder_limit_qty !== null && $taken >= (float) $line->backorder_limit_qty) {
                $update['availability_status'] = 'out_of_stock';
                $update['availability_source'] = 'auto';
                DB::table('availability_events')->insert([
                    'variant_id' => $line->variant_id, 'from_status' => 'backorder', 'to_status' => 'out_of_stock',
                    'source' => 'auto', 'note' => 'Pre-order limit reached', 'created_at' => now(),
                ]);
                app(ChannelSync::class)->queue($line->variant_id, ['stock_status']);
            }
            ProductVariant::whereKey($line->variant_id)->update($update);
        }
    }

    /**
     * Give back what an order's lines took: all of it (cancelled), or down to the amount kept per item (an edit).
     *
     * @param  array<int, float>|null  $keep  variant_id => qty still on the order; null = nothing kept
     */
    public function giveBack(Order $order, ?array $keep = null): void
    {
        $lines = DB::table('order_items')->where('order_id', $order->id)->where('backorder_qty', '>', 0)->orderBy('id')->get(['id', 'variant_id', 'backorder_qty']);
        if ($lines->isEmpty()) {
            return;
        }
        $back = [];
        foreach ($lines->groupBy('variant_id') as $variantId => $rows) {
            $had = (float) $rows->sum('backorder_qty');
            $stays = min($had, (float) ($keep[$variantId] ?? 0));
            // What stays is on the first line of that item; the rest of the lines forget.
            DB::table('order_items')->whereIn('id', $rows->pluck('id'))->update(['backorder_qty' => null]);
            if ($stays > 0) {
                DB::table('order_items')->where('id', $rows->first()->id)->update(['backorder_qty' => round($stays, 3)]);
            }
            if ($had - $stays > 0.0005) {
                $back[(int) $variantId] = round($had - $stays, 3);
            }
        }
        $names = [];
        foreach ($back as $variantId => $qty) {
            $v = DB::table('product_variants as v')->join('products as p', 'p.id', '=', 'v.product_id')->where('v.id', $variantId)->lockForUpdate()
                ->first(['v.id', 'v.name', 'v.unit', 'v.availability_status', 'v.availability_source', 'v.backorder_limit_qty', 'v.backorder_taken_qty', 'p.name as product']);
            // Only while the count is running: a pre-order, or sold out by the limit itself.
            $limitSoldOut = $v && $v->availability_status === 'out_of_stock' && $v->availability_source === 'auto' && $v->backorder_limit_qty !== null;
            if (! $v || ($v->availability_status !== 'backorder' && ! $limitSoldOut)) {
                continue;
            }
            $taken = max(0, round((float) $v->backorder_taken_qty - $qty, 3));
            $update = ['backorder_taken_qty' => $taken];
            if ($limitSoldOut && $taken < (float) $v->backorder_limit_qty) {
                // Room again under the limit: a pre-order again, here and on the website.
                $update += ['availability_status' => 'backorder', 'availability_source' => 'auto'];
                DB::table('availability_events')->insert([
                    'variant_id' => $v->id, 'from_status' => 'out_of_stock', 'to_status' => 'backorder',
                    'source' => 'auto', 'note' => 'Pre-order limit has room again', 'created_at' => now(),
                ]);
                app(ChannelSync::class)->queue($v->id, ['stock_status']);
            }
            DB::table('product_variants')->where('id', $v->id)->update($update);
            $names[] = Units::itemName($v->product, $v->name).' '.rtrim(rtrim(number_format($qty, 3, '.', ''), '0'), '.');
        }
        if ($names) {
            app(OrderService::class)->note($order, 'system', __('Given back to the pre-order limit: :i.', ['i' => implode(', ', $names)]), null);
        }
    }

    /** The item is no longer a pre-order: its count went back to 0, so no line holds any of it now. */
    public function forget(int $variantId): void
    {
        DB::table('order_items')->where('variant_id', $variantId)->whereNotNull('backorder_qty')->update(['backorder_qty' => null]);
    }
}
