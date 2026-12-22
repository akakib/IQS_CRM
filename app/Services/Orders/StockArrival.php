<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\User;
use App\Services\Catalog\ProductService;
use App\Support\Units;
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
 * A size is In stock again only when the manager ticks it. What came is put on the size's stock count (a count starts
 * then if it had none), so packing takes it down and below one the size goes Out of stock by itself (owner 2026-12-21).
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
     * Who waits for this product, with how much each needs of it (grams when every line has a weight or a size in grams, else pieces),
     * per size too: a size that did not come leaves its orders waiting (owner 2026-12-21).
     *
     * @return array{unit: string, rows: Collection, sizes: Collection}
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
                'v.product_id', 'v.id as variant_id', 'i.id as line_id', DB::raw(Units::lineGramsSql('i', 'v').' as grams'), 'i.qty', 'i.name_snapshot']);

        $mine = $lines->where('product_id', $productId);
        $unit = $mine->isNotEmpty() && $mine->every(fn ($l) => (float) $l->grams > 0) ? 'kg' : 'pcs';
        $amount = fn ($l) => $unit === 'kg' ? (float) $l->grams / 1000 : (float) $l->qty;
        $pre = $this->desk->preorderReasonId();
        $rows = $lines->groupBy('id')->map(function ($ls) use ($productId, $amount, $pre) {
            $o = $ls->first();
            $here = $ls->where('product_id', $productId);

            return (object) [
                'id' => (int) $o->id, 'order_no' => $o->order_no, 'name' => $o->ship_name, 'total' => (float) $o->grand_total,
                'created_at' => \Illuminate\Support\Carbon::parse($o->created_at), 'days' => (int) now()->diffInDays($o->created_at, true),
                'need' => round($here->sum($amount), 3),
                // How much of each size of this product it needs (variant id => amount).
                'needs' => $here->groupBy('variant_id')->map(fn ($g) => round($g->sum($amount), 3))->all(),
                'variants' => $here->pluck('variant_id')->unique()->values()->all(),
                'lines' => $here->map(fn ($l) => ['id' => (int) $l->line_id, 'variant' => (int) $l->variant_id, 'name' => $l->name_snapshot])->values()->all(),
                // A booked, labelled parcel a packer set aside (held for stock out from packing): back to packing.
                'kind' => $o->packaging_sent_at && $o->active_shipment_id ? 'booked' : ((int) $o->hold_reason_id === $pre ? 'pre' : 'out'),
                // Waits for another item too: this stock is kept for it, but it goes only when that one comes.
                'also' => $ls->where('product_id', '!=', $productId)->pluck('name_snapshot')->unique()->values()->all(),
            ];
        })->filter(fn ($r) => $r->need > 0)->values();

        // The sizes of this product that are Pre-order or Out of stock: the ones that may have come.
        $sizes = DB::table('product_variants')->where('product_id', $productId)->where('is_active', true)->whereNull('deleted_at')
            ->whereIn('availability_status', ['backorder', 'out_of_stock'])->orderBy('id')->get(['id', 'name'])
            ->map(fn ($v) => (object) ['id' => (int) $v->id, 'name' => $v->name, 'waiting' => round($rows->sum(fn ($r) => $r->needs[$v->id] ?? 0), 3)]);

        return ['unit' => $unit, 'rows' => $rows, 'sizes' => $sizes];
    }

    /**
     * Let the chosen orders go with the sizes that came. A size ticked In stock is In stock again here and on the
     * website, and everyone else waiting for it goes too (an In stock size cannot keep orders waiting for it).
     *
     * @param  array<int, float>  $came  variant id => how much of that size came
     * @param  array<int>  $orderIds
     * @param  array<int>  $inStock  sizes (of the ones that came) to make In stock
     * @return array{released: list<string>, called: list<string>, kept: list<string>, waits: list<string>, also_went: int, left: float, unit: string, in_stock: list<string>}
     */
    public function release(int $productId, array $came, array $orderIds, User $by, array $inStock = []): array
    {
        $came = collect($came)->mapWithKeys(fn ($q, $v) => [(int) $v => round((float) $q, 3)]);
        if ($came->isEmpty() || $came->contains(fn ($q) => $q <= 0)) {
            throw ValidationException::withMessages(['came' => __('Tick the sizes that came and write how much of each.')]);
        }
        $inStock = array_values(array_unique(array_map('intval', $inStock)));
        if (array_diff($inStock, $came->keys()->all())) {
            throw ValidationException::withMessages(['in_stock' => __('Only a size that came can be made In stock.')]);
        }

        return DB::transaction(function () use ($productId, $came, $orderIds, $inStock, $by) {
            // One person at a time per product: a second Stock arrived waits here, then sees what is left.
            DB::table('products')->where('id', $productId)->lockForUpdate()->first();
            ['unit' => $unit, 'rows' => $rows, 'sizes' => $sizes] = $this->waiting($productId);
            if ($came->keys()->diff($sizes->pluck('id'))->isNotEmpty()) {
                throw ValidationException::withMessages(['came' => __('A ticked size is not Pre-order or Out of stock any more (someone changed it). Open Stock arrived again.')]);
            }
            $orderIds = array_map('intval', $orderIds);
            $chosen = $rows->whereIn('id', $orderIds);
            $gone = array_diff($orderIds, $chosen->pluck('id')->all());
            if ($gone) {
                throw ValidationException::withMessages(['orders' => __('Some ticked orders are not waiting any more (someone changed them). Open Stock arrived again.')]);
            }
            $gets = fn ($r) => round(collect($r->needs)->only($came->keys()->all())->sum(), 3);
            if ($none = $chosen->filter(fn ($r) => $gets($r) <= 0)->pluck('order_no')->all()) {
                throw ValidationException::withMessages(['orders' => __('These ticked orders wait only for a size that did not come: :o', ['o' => implode(', ', $none)])]);
            }
            // In stock only when what came is enough for everyone waiting for that size (owner 2026-12-21: 5000 kg wait,
            // 3000 came: those it covers go, the rest stay Pre-order).
            foreach ($inStock as $v) {
                $all = round($rows->sum(fn ($r) => $r->needs[$v] ?? 0), 3);
                if ($all > $came[$v] + 0.001) {
                    throw ValidationException::withMessages(['in_stock' => __(':s: :w :u wait for it, only :c :u came. It stays Pre-order until there is enough for everyone.', [
                        's' => $sizes->firstWhere('id', $v)->name, 'w' => $all + 0, 'c' => $came[$v] + 0, 'u' => $unit])]);
                }
            }
            // The others waiting for a size made In stock go too (there is enough for them).
            $extra = $rows->whereNotIn('id', $orderIds)->filter(fn ($r) => collect($r->needs)->keys()->intersect($inStock)->isNotEmpty());
            if ($chosen->isEmpty() && $extra->isEmpty() && ! $inStock) {
                throw ValidationException::withMessages(['orders' => __('Tick at least one order.')]);
            }
            $name = $sizes->pluck('name', 'id');
            foreach ($came as $v => $q) {
                $n = round($chosen->sum(fn ($r) => $r->needs[$v] ?? 0), 3);
                if ($n > $q + 0.001) {
                    throw ValidationException::withMessages(['came' => __('The ticked orders need :n :u of :s, only :a :u came.', ['n' => $n + 0, 'a' => $q + 0, 'u' => $unit, 's' => $name[$v]])]);
                }
            }

            $out = ['released' => [], 'called' => [], 'kept' => [], 'waits' => [], 'also_went' => $extra->count(), 'unit' => $unit, 'in_stock' => []];
            // A ticked order takes every size that came; another order that goes because a size was made In stock takes
            // only that size: what came of the other sizes is counted for the ticked orders alone (review 2026-12-22).
            $chosenIds = array_flip($chosen->pluck('id')->all());
            $takes = fn ($row) => isset($chosenIds[$row->id]) ? $came->keys()->all() : $inStock;
            $gets = fn ($r) => round(collect($r->needs)->only($takes($r))->sum(), 3);
            foreach ($chosen->concat($extra) as $row) {
                $order = Order::whereKey($row->id)->lockForUpdate()->first();
                $got = collect($row->lines)->filter(fn ($l) => in_array($l['variant'], $takes($row), true));
                $missing = collect($row->lines)->reject(fn ($l) => in_array($l['variant'], $takes($row), true))->pluck('name')->unique();
                $this->giveBackLimit($got->pluck('id')->all());
                DB::table('order_items')->whereIn('id', $got->pluck('id'))->update(['stock_arrived_at' => now()]);
                $this->orders->note($order, 'system', __('Stock arrived: :q :u kept for this order. By :n.', ['q' => $gets($row) + 0, 'u' => $unit, 'n' => $by->name]), $by);
                $also = $missing->concat($row->also)->unique()->values()->all();
                if ($also) {
                    // Still waits for another item or size: stays in Pre-order with what came kept, goes when that one comes.
                    $this->orders->note($order, 'system', __('Still waits for :i, then it goes.', ['i' => implode(', ', $also)]), null);
                    $out['waits'][] = $order->order_no;

                    continue;
                }
                $order->forceFill(['hold_expected_date' => null])->save();
                $where = $this->letGo($order, $row);
                $out[$where][] = $order->order_no;
            }

            $this->addToShelf($came, $unit, $by);
            $out['left'] = round($came->sum() - $chosen->concat($extra)->sum($gets), 3);
            foreach ($came as $v => $q) {
                DB::table('restock_releases')->insert([
                    'variant_id' => $v, 'qty_arrived' => $q,
                    'released_order_ids' => json_encode($chosen->concat($extra)->filter(fn ($r) => isset($r->needs[$v]))->pluck('id')->values()),
                    'remaining_waiting_qty' => in_array($v, $inStock, true) ? 0 : round($rows->whereNotIn('id', $orderIds)->sum(fn ($r) => $r->needs[$v] ?? 0), 3),
                    'user_id' => $by->id, 'created_at' => now(),
                ]);
            }
            if ($inStock) {
                // Only when the manager ticks it (owner 2026-12-21): a size that came is not In stock by itself.
                app(ProductService::class)->setAvailability($inStock, 'in_stock', $by->id, null, __('Stock arrived'));
                $out['in_stock'] = collect($inStock)->map(fn ($v) => $name[$v])->all();
            }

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

    /**
     * What came goes on the size's stock count; a size with no count starts one with it (owner 2026-12-21: the system
     * knows how much came, so nobody types it twice). Packing takes it away again. A size that takes its stock from
     * another size adds to that one only when it is counted: its own boxes may be on the shelf uncounted.
     */
    private function addToShelf(Collection $came, string $unit, User $by): void
    {
        $sizes = DB::table('product_variants')->whereIn('id', $came->keys())->get(['id', 'stock_of_variant_id', 'stock_units'])->keyBy('id');
        foreach ($came as $v => $q) {
            $size = $sizes[$v] ?? null;
            if (! $size) {
                continue;
            }
            $shelf = DB::table('product_variants')->where('id', $size->stock_of_variant_id ?: $size->id)->lockForUpdate()->first(['id', 'stock_qty', 'weight_g', 'size_qty', 'size_unit']);
            if (! $shelf || ($shelf->stock_qty === null && $shelf->id !== $size->id)) {
                continue;
            }
            // In kg: packs of the shelf's weight. In pieces: a pack that uses a shared shelf is its stock units of it (as packing counts).
            $each = Units::pieceGrams($shelf->weight_g, $shelf->size_qty, $shelf->size_unit);
            $add = $unit === 'kg' ? ($each > 0 ? $q * 1000 / $each : 0)
                : ($shelf->id === $size->id ? $q : $q * (float) ($size->stock_units ?: 1));
            if ($add <= 0) {
                continue;
            }
            $after = round((float) $shelf->stock_qty + $add, 3);
            DB::table('product_variants')->where('id', $shelf->id)->update(['stock_qty' => $after] + ($shelf->stock_qty === null ? ['stock_counted_at' => now()] : []));
            DB::table('stock_movements')->insert([
                'variant_id' => $shelf->id, 'qty_change' => round($add, 3), 'qty_after' => $after, 'reason' => 'adjust',
                'user_id' => $by->id, 'note' => $shelf->stock_qty === null ? __('Stock arrived: counted from now on') : __('Stock arrived'), 'created_at' => now(),
            ]);
        }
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
