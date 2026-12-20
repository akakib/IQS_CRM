<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\User;
use App\Services\Catalog\ProductService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock arrived (owner 2026-12-20): a manager says how much of a product came, picks who gets it (first come by
 * default, a smaller order that still fits is next) and lets those orders go. The rest keep waiting in Pre-order.
 *
 * The lines that get the stock are marked so (order_items.stock_arrived_at): they no longer wait, although the item is
 * still Pre-order or Out of stock for everyone else. An order that still waits for another item keeps what came and
 * stays in Pre-order until that one comes too. Under 7 days old it goes straight to booking; older, the
 * customer is called first (the stock stays kept for it). A booked parcel a packer set aside goes back to packing.
 * What they had put on the pre-order limit is given back. A counted item gets the arrived amount on its shelf count.
 * When nobody waits any more and some is left, the item is In stock again.
 */
class StockArrival
{
    public const CALL_AFTER_DAYS = 7;

    public function __construct(
        private OrderStateMachine $machine,
        private OrderService $orders,
        private DeskService $desk,
    ) {}

    /**
     * Who waits for this product, with how much each needs of it (grams when every line has a weight, else pieces).
     *
     * @return array{unit: string, rows: Collection}
     */
    public function waiting(int $productId): array
    {
        $hold = OrderStatus::idFor('hold');
        $setAside = (int) DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'item_not_found')->value('id');
        $lines = DB::table('order_items as i')->join('orders as o', 'o.id', '=', 'i.order_id')->join('product_variants as v', 'v.id', '=', 'i.variant_id')
            ->where('o.status_id', $hold)->whereNull('i.stock_arrived_at')->whereIn('v.availability_status', ['backorder', 'out_of_stock'])
            ->where(fn ($w) => $w->whereIn('o.hold_reason_id', $this->desk->stockWaitReasonIds())
                ->orWhere(fn ($b) => $b->where('o.hold_reason_id', $setAside)->whereNotNull('o.packaging_sent_at')->whereNotNull('o.active_shipment_id')))
            ->whereIn('o.id', DB::table('order_items as x')->join('product_variants as xv', 'xv.id', '=', 'x.variant_id')->where('xv.product_id', $productId)->select('x.order_id'))
            ->get(['o.id', 'o.order_no', 'o.ship_name', 'o.grand_total', 'o.created_at', 'o.hold_reason_id', 'o.hold_expected_date', 'o.active_shipment_id', 'o.packaging_sent_at',
                'v.product_id', 'v.id as variant_id', 'i.id as line_id', 'i.weight_g', 'i.qty', 'i.name_snapshot']);

        $mine = $lines->where('product_id', $productId);
        $unit = $mine->isNotEmpty() && $mine->every(fn ($l) => (float) $l->weight_g > 0) ? 'kg' : 'pcs';
        $pre = $this->desk->preorderReasonId();
        $rows = $lines->groupBy('id')->map(function ($ls) use ($productId, $unit, $pre, $setAside) {
            $o = $ls->first();
            $here = $ls->where('product_id', $productId);

            return (object) [
                'id' => (int) $o->id, 'order_no' => $o->order_no, 'name' => $o->ship_name, 'total' => (float) $o->grand_total,
                'created_at' => \Illuminate\Support\Carbon::parse($o->created_at), 'days' => (int) now()->diffInDays($o->created_at, true),
                'need' => round($unit === 'kg' ? $here->sum(fn ($l) => (float) $l->weight_g) / 1000 : $here->sum(fn ($l) => (float) $l->qty), 3),
                'variants' => $here->pluck('variant_id')->unique()->values()->all(),
                'lines' => $here->pluck('line_id')->map(fn ($id) => (int) $id)->all(),
                // A booked, labelled parcel a packer set aside (held for stock out from packing): back to packing.
                'kind' => $o->packaging_sent_at && $o->active_shipment_id ? 'booked' : ((int) $o->hold_reason_id === $pre ? 'pre' : 'out'),
                // Waits for another item too: this stock is kept for it, but it goes only when that one comes.
                'also' => $ls->where('product_id', '!=', $productId)->pluck('name_snapshot')->unique()->values()->all(),
            ];
        })->filter(fn ($r) => $r->need > 0)->values();

        return ['unit' => $unit, 'rows' => $rows];
    }

    /**
     * Let the chosen orders go with the stock that came.
     *
     * @param  array<int>  $orderIds
     * @return array{released: list<string>, called: list<string>, kept: list<string>, left: float, unit: string, in_stock: bool}
     */
    public function release(int $productId, float $arrived, array $orderIds, User $by): array
    {
        if ($arrived <= 0) {
            throw ValidationException::withMessages(['qty' => __('Write how much came.')]);
        }

        return DB::transaction(function () use ($productId, $arrived, $orderIds, $by) {
            // One person at a time per product: a second Stock arrived waits here, then sees what is left.
            DB::table('products')->where('id', $productId)->lockForUpdate()->first();
            ['unit' => $unit, 'rows' => $rows] = $this->waiting($productId);
            $orderIds = array_map('intval', $orderIds);
            $chosen = $rows->whereIn('id', $orderIds);
            $gone = array_diff($orderIds, $chosen->pluck('id')->all());
            if ($gone) {
                throw ValidationException::withMessages(['orders' => __('Some ticked orders are not waiting any more (someone changed them). Open Stock arrived again.')]);
            }
            if ($chosen->isEmpty()) {
                throw ValidationException::withMessages(['orders' => __('Tick at least one order.')]);
            }
            $need = round($chosen->sum('need'), 3);
            if ($need > $arrived + 0.001) {
                throw ValidationException::withMessages(['qty' => __('The ticked orders need :n :u, only :a :u came.', ['n' => $need + 0, 'a' => $arrived + 0, 'u' => $unit])]);
            }

            $out = ['released' => [], 'called' => [], 'kept' => [], 'waits' => [], 'unit' => $unit];
            foreach ($chosen as $row) {
                $order = Order::whereKey($row->id)->lockForUpdate()->first();
                $this->giveBackLimit($row->lines);
                DB::table('order_items')->whereIn('id', $row->lines)->update(['stock_arrived_at' => now()]);
                $this->orders->note($order, 'system', __('Stock arrived: :q :u kept for this order. By :n.', ['q' => $row->need + 0, 'u' => $unit, 'n' => $by->name]), $by);
                if ($row->also) {
                    // Still waits for another item: stays in Pre-order with what came kept, goes when that one comes.
                    $this->orders->note($order, 'system', __('Still waits for :i, then it goes.', ['i' => implode(', ', $row->also)]), null);
                    $out['waits'][] = $order->order_no;

                    continue;
                }
                $order->forceFill(['hold_expected_date' => null])->save();
                $where = $this->letGo($order, $row);
                $out[$where][] = $order->order_no;
            }

            $this->addToShelf($productId, $rows, $arrived, $unit, $by);
            $left = round($arrived - $need, 3);
            $still = $rows->whereNotIn('id', $chosen->pluck('id'));
            $out['in_stock'] = false;
            if ($still->isEmpty() && $left > 0) {
                $ids = collect($rows->pluck('variants')->flatten())->unique()->values()->all();
                app(ProductService::class)->setAvailability($ids, 'in_stock', $by->id, null, __('Stock arrived: :l :u left after the waiting orders', ['l' => $left + 0, 'u' => $unit]));
                $out['in_stock'] = true;
            }
            $out['left'] = $left;

            DB::table('restock_releases')->insert([
                'variant_id' => $rows->first()->variants[0] ?? null, 'qty_arrived' => $arrived, 'released_order_ids' => json_encode($chosen->pluck('id')->values()),
                'remaining_waiting_qty' => round($still->sum('need'), 3), 'user_id' => $by->id, 'created_at' => now(),
            ]);

            return $out;
        });
    }

    /** @return string released (to booking or packing), called (to Call first) or kept (on hold, a reason in its notes) */
    private function letGo(Order $order, object $row): string
    {
        try {
            if ($row->kind === 'booked') {
                $this->machine->transition($order, 'ready_for_packaging', null, 'system', null, __('Stock arrived: back to packing.'));
                DB::table('stock_issue_reports')->where('order_id', $order->id)->where('status', 'open')->update(['status' => 'dismissed', 'resolved_at' => now()]);
                DB::table('orders')->where('id', $order->id)->update(['stock_issue_flag' => false]);

                return 'released';
            }
            if ($row->days >= self::CALL_AFTER_DAYS || $this->orders->resumeTarget($order) !== 'confirmed') {
                // Waited long, or never confirmed with the customer (held from Call, a review, an open duplicate): call first.
                $this->machine->transition($order, 'record_verified', null, 'system', null, $row->days >= self::CALL_AFTER_DAYS
                    ? __('Stock arrived after :d days: call the customer before it is booked. The stock is kept for this order.', ['d' => $row->days])
                    : __('Stock arrived: call the customer before it is booked. The stock is kept for this order.'));

                return 'called';
            }
            if ($this->orders->hasUncheckedAdvance($order)) {
                // Waits only for the payment check now, then goes to booking by itself.
                $order->forceFill(['hold_reason_id' => $this->desk->advanceReasonId()])->save();
                $this->orders->note($order, 'system', __('Stock arrived. Waiting for the payment check, then booking.'), null);

                return 'kept';
            }
            $this->machine->transition($order, 'confirmed', null, 'system', null, __('Stock arrived: released.'));

            return 'released';
        } catch (ValidationException $e) {
            $this->orders->note($order, 'system', __('Stock arrived, but the order stays on hold: :e', ['e' => collect($e->errors())->flatten()->first()]), null);

            return 'kept';
        }
    }

    /** These lines no longer wait: what they put on the pre-order limit is given back. */
    private function giveBackLimit(array $lineIds): void
    {
        foreach (DB::table('order_items')->whereIn('id', $lineIds)->where('backorder_qty', '>', 0)->get(['id', 'variant_id', 'backorder_qty']) as $l) {
            $v = DB::table('product_variants')->where('id', $l->variant_id)->lockForUpdate()->first(['backorder_taken_qty', 'backorder_limit_qty', 'availability_status', 'availability_source']);
            $taken = max(0, round((float) $v->backorder_taken_qty - (float) $l->backorder_qty, 3));
            $update = ['backorder_taken_qty' => $taken];
            // Sold out by its limit and room again: a pre-order again, here and on the website (as PreorderLimit does).
            if ($v->availability_status === 'out_of_stock' && $v->availability_source === 'auto' && $v->backorder_limit_qty !== null && $taken < (float) $v->backorder_limit_qty) {
                $update += ['availability_status' => 'backorder'];
                DB::table('availability_events')->insert(['variant_id' => $l->variant_id, 'from_status' => 'out_of_stock', 'to_status' => 'backorder',
                    'source' => 'auto', 'note' => 'Pre-order limit has room again', 'created_at' => now()]);
                app(\App\Services\Catalog\ChannelSync::class)->queue($l->variant_id, ['stock_status']);
            }
            DB::table('product_variants')->where('id', $l->variant_id)->update($update);
            DB::table('order_items')->where('id', $l->id)->update(['backorder_qty' => null]);
        }
    }

    /** A counted item (one shelf for every waiting size) gets what came on its count; packing takes it away again. */
    private function addToShelf(int $productId, Collection $rows, float $arrived, string $unit, User $by): void
    {
        $ids = collect($rows->pluck('variants')->flatten())->unique()->values();
        $shelves = DB::table('product_variants')->whereIn('id', $ids)->get(['id', 'stock_qty', 'stock_of_variant_id', 'weight_g'])
            ->map(fn ($v) => $v->stock_of_variant_id ?: $v->id)->unique();
        if ($shelves->count() !== 1) {
            return;
        }
        $shelf = DB::table('product_variants')->where('id', $shelves->first())->lockForUpdate()->first(['id', 'stock_qty', 'weight_g']);
        if (! $shelf || $shelf->stock_qty === null) {
            return;
        }
        $add = $unit === 'kg' ? ((float) $shelf->weight_g > 0 ? $arrived * 1000 / (float) $shelf->weight_g : 0) : $arrived;
        if ($add <= 0) {
            return;
        }
        $after = round((float) $shelf->stock_qty + $add, 3);
        DB::table('product_variants')->where('id', $shelf->id)->update(['stock_qty' => $after]);
        DB::table('stock_movements')->insert([
            'variant_id' => $shelf->id, 'qty_change' => round($add, 3), 'qty_after' => $after, 'reason' => 'adjust',
            'user_id' => $by->id, 'note' => __('Stock arrived'), 'created_at' => now(),
        ]);
    }

    /**
     * The expected date of these items changed: the orders waiting for them take the new date (the latest of what
     * they wait for), the "date passed" mark and notice start again, and each moderator is told once which of their
     * customers to tell (owner 2026-12-19).
     *
     * @param  list<int>  $variantIds
     */
    public function retime(array $variantIds, ?int $userId): void
    {
        if (! collect(OrderStatus::map())->contains(fn ($st) => $st['key'] === 'hold')) {
            return; // no order flow set up (a catalogue-only install): nothing waits
        }
        $orders = DB::table('order_items as i')->join('orders as o', 'o.id', '=', 'i.order_id')->join('product_variants as v', 'v.id', '=', 'i.variant_id')
            ->where('o.status_id', OrderStatus::idFor('hold'))->whereIn('o.hold_reason_id', $this->desk->stockWaitReasonIds())
            ->whereNull('i.stock_arrived_at')->whereIn('v.availability_status', ['backorder', 'out_of_stock'])
            ->whereIn('o.id', DB::table('order_items')->whereIn('variant_id', $variantIds)->whereNull('stock_arrived_at')->select('order_id'))
            ->groupBy('o.id', 'o.order_no', 'o.moderator_id', 'o.hold_expected_date')
            ->selectRaw('o.id, o.order_no, o.moderator_id, o.hold_expected_date as was, MAX(v.expected_restock_date) as date')->get()
            ->filter(fn ($o) => $o->date && $o->date !== $o->was);
        if ($orders->isEmpty()) {
            return;
        }
        foreach ($orders as $o) {
            DB::table('orders')->where('id', $o->id)->update(['hold_expected_date' => $o->date, 'hold_date_notified_at' => null]);
        }
        foreach ($orders->whereNotNull('moderator_id')->groupBy('moderator_id') as $mod => $mine) {
            if ((int) $mod === (int) $userId) {
                continue;
            }
            app(\App\Services\NotificationService::class)->send('hold_date_reached', __('New expected date for :n of your pre-orders', ['n' => $mine->count()]),
                __('Tell the customers: :o', ['o' => $mine->map(fn ($o) => $o->order_no.' '.\Illuminate\Support\Carbon::parse($o->date)->format('d M'))->take(10)->join(', ').($mine->count() > 10 ? ' +'.($mine->count() - 10) : '')]), [
                    'link' => route('desk.index', ['tab' => 'preorder']), 'user_ids' => [(int) $mod], 'only' => true,
                ]);
        }
    }
}
