<?php

namespace App\Services\Catalog;

use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Packaging\StockIssueService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock on the shelf, per variant, with a line for every change.
 *
 * Only counted variants move (stock_qty not null): count them once on the
 * Stock count page, and from then on packing takes away, a box put back or a
 * good item from a return brings back. An order's own lines are kept as
 * movements, so a repack after an edit moves only the difference.
 * At 0 a counted variant goes Out of stock by itself; back above 0 it returns
 * to In stock only if the count had put it out (a manual Out of stock stays).
 */
class StockService
{
    public const REASONS = [
        'count' => 'Counted', 'packed' => 'Packed', 'unpacked' => 'Box put back', 'return_good' => 'Return, good',
        'damaged' => 'Return, damaged', 'adjust' => 'Adjusted',
    ];

    public function __construct(private ProductService $products) {}

    /**
     * Everything that changed one variant's stock, newest first: the number (count, packing, returns)
     * and the status (In stock / Out of stock / Pre-order), each with who and when. Two queries.
     *
     * @return list<array{at: Carbon, kind: string, why: string, change: ?float, after: ?float, who: ?string, order: ?string, note: ?string}>
     */
    public function history(int $variantId, int $limit = 50): array
    {
        $labels = ProductVariant::AVAILABILITY;
        $qty = DB::table('stock_movements as m')->leftJoin('users as u', 'u.id', '=', 'm.user_id')->leftJoin('orders as o', 'o.id', '=', 'm.order_id')
            ->where('m.variant_id', $variantId)->orderByDesc('m.id')->limit($limit)
            ->get(['m.qty_change', 'm.qty_after', 'm.reason', 'm.note', 'm.created_at', 'u.name as person', 'o.order_no'])
            ->map(fn ($r) => ['at' => Carbon::parse($r->created_at), 'kind' => 'qty', 'why' => __(self::REASONS[$r->reason] ?? $r->reason),
                'change' => (float) $r->qty_change + 0, 'after' => (float) $r->qty_after + 0, 'who' => $r->person, 'order' => $r->order_no, 'note' => $r->note]);
        $status = DB::table('availability_events as e')->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->where('e.variant_id', $variantId)->orderByDesc('e.id')->limit($limit)
            ->get(['e.from_status', 'e.to_status', 'e.source', 'e.note', 'e.created_at', 'u.name as person'])
            ->map(fn ($r) => ['at' => Carbon::parse($r->created_at), 'kind' => 'status',
                'why' => __($labels[$r->from_status] ?? (string) $r->from_status).' → '.__($labels[$r->to_status] ?? (string) $r->to_status),
                'change' => null, 'after' => null, 'who' => $r->person ?? ($r->source === 'manual' ? null : __('System')), 'order' => null, 'note' => $r->note]);

        // Same second: the status first, it follows the number that caused it (the last one packed: Out of stock).
        return $qty->concat($status)->sort(fn ($a, $b) => [$b['at']->getTimestamp(), $b['kind'] === 'status'] <=> [$a['at']->getTimestamp(), $a['kind'] === 'status'])
            ->take($limit)->values()->all();
    }

    /**
     * The last change of each variant on a page (number or status, whichever is later): what, who, when.
     * Two queries for the whole page.
     *
     * @param  list<int>  $ids
     * @return array<int, array{why: string, who: ?string, at: Carbon}>
     */
    public function lastChanges(array $ids): array
    {
        if (! $ids) {
            return [];
        }
        $labels = ProductVariant::AVAILABILITY;
        $last = fn (string $table) => DB::table($table)->whereIn('variant_id', $ids)->groupBy('variant_id')->selectRaw('MAX(id) as id');
        $out = [];
        foreach (DB::table('stock_movements as m')->joinSub($last('stock_movements'), 'x', 'x.id', '=', 'm.id')->leftJoin('users as u', 'u.id', '=', 'm.user_id')
            ->get(['m.variant_id', 'm.reason', 'm.qty_after', 'm.created_at', 'u.name']) as $r) {
            $out[$r->variant_id] = ['why' => __(self::REASONS[$r->reason] ?? $r->reason).' '.((float) $r->qty_after + 0), 'who' => $r->name, 'at' => Carbon::parse($r->created_at)];
        }
        foreach (DB::table('availability_events as e')->joinSub($last('availability_events'), 'x', 'x.id', '=', 'e.id')->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->get(['e.variant_id', 'e.to_status', 'e.created_at', 'u.name']) as $r) {
            $at = Carbon::parse($r->created_at);
            if (! isset($out[$r->variant_id]) || $at->gt($out[$r->variant_id]['at'])) {
                $out[$r->variant_id] = ['why' => __($labels[$r->to_status] ?? (string) $r->to_status), 'who' => $r->name, 'at' => $at];
            }
        }

        return $out;
    }

    /** A count on the shelf: the number is set, the difference is recorded. */
    public function count(int $variantId, float $qty, ?User $by, ?string $note = null): void
    {
        $qty = round($qty, 3);
        DB::transaction(function () use ($variantId, $qty, $by, $note) {
            $v = DB::table('product_variants')->where('id', $variantId)->lockForUpdate()->first(['id', 'stock_qty', 'stock_of_variant_id']);
            abort_unless($v, 404);
            if ($v->stock_of_variant_id) {
                throw ValidationException::withMessages(['qty' => __('This size takes its stock from another size: count that one.')]);
            }
            $change = round($qty - (float) ($v->stock_qty ?? 0), 3);
            DB::table('product_variants')->where('id', $variantId)->update(['stock_qty' => $qty, 'stock_counted_at' => now()]);
            DB::table('stock_movements')->insert([
                'variant_id' => $variantId, 'qty_change' => $change, 'qty_after' => $qty, 'reason' => 'count',
                'user_id' => $by?->id, 'note' => $note, 'created_at' => now(),
            ]);
            $this->followAvailability($variantId, $qty, $by, true);
        });
    }

    /**
     * Make what this order has taken from the shelf equal $want (variant => qty):
     * packed = its items, put back = nothing. Only the difference moves.
     *
     * @param  array<int, float>  $want
     */
    public function settleOrder(Order $order, array $want, string $reason, ?User $by): void
    {
        $want = $this->inShelfUnits($want);
        DB::transaction(function () use ($order, $want, $reason, $by) {
            $taken = DB::table('stock_movements')->where('order_id', $order->id)->whereIn('reason', ['packed', 'unpacked'])
                ->groupBy('variant_id')->selectRaw('variant_id, -SUM(qty_change) as n')->pluck('n', 'variant_id')->map(fn ($n) => round((float) $n, 3));
            $ids = collect(array_keys($want))->merge($taken->keys())->unique()->all();
            $counted = DB::table('product_variants')->whereIn('id', $ids)->whereNotNull('stock_qty')->lockForUpdate()->get(['id', 'stock_qty'])->keyBy('id');
            foreach ($counted as $id => $v) {
                $change = round((float) ($taken[$id] ?? 0) - (float) ($want[$id] ?? 0), 3); // taking more = negative
                if (abs($change) < 0.0005) {
                    continue;
                }
                $after = round((float) $v->stock_qty + $change, 3);
                DB::table('product_variants')->where('id', $id)->update(['stock_qty' => $after]);
                DB::table('stock_movements')->insert([
                    'variant_id' => $id, 'qty_change' => $change, 'qty_after' => $after, 'reason' => $change < 0 ? 'packed' : $reason,
                    'order_id' => $order->id, 'user_id' => $by?->id, 'created_at' => now(),
                ]);
                $this->followAvailability($id, $after, $by);
            }
        });
    }

    /** A return received: good items back on the shelf, fractions too (0.9 of a 1 kg pack). @param array<int, float> $good variant => qty */
    public function returnGood(Order $order, array $good, ?User $by): void
    {
        $good = $this->inShelfUnits($good);
        $counted = DB::table('product_variants')->whereIn('id', array_keys($good))->whereNotNull('stock_qty')->lockForUpdate()->get(['id', 'stock_qty']);
        foreach ($counted as $v) {
            $add = round((float) $good[$v->id], 3);
            if ($add <= 0) {
                continue;
            }
            $after = round((float) $v->stock_qty + $add, 3);
            DB::table('product_variants')->where('id', $v->id)->update(['stock_qty' => $after]);
            DB::table('stock_movements')->insert([
                'variant_id' => $v->id, 'qty_change' => $add, 'qty_after' => $after, 'reason' => 'return_good',
                'order_id' => $order->id, 'user_id' => $by?->id, 'created_at' => now(),
            ]);
            $this->followAvailability($v->id, $after, $by);
        }
    }

    /**
     * A size made of another size (a full box of 42 pieces) holds no stock of its own: its amounts are moved onto
     * the size on the shelf count (1 box = 42 pieces). One query, none when nothing is asked.
     *
     * @param  array<int, float>  $qty  variant => qty
     * @return array<int, float>
     */
    private function inShelfUnits(array $qty): array
    {
        if (! $qty) {
            return $qty;
        }
        foreach (DB::table('product_variants')->whereIn('id', array_keys($qty))->whereNotNull('stock_of_variant_id')->get(['id', 'stock_of_variant_id', 'stock_units']) as $v) {
            $qty[$v->stock_of_variant_id] = round((float) ($qty[$v->stock_of_variant_id] ?? 0) + (float) $qty[$v->id] * (float) $v->stock_units, 3);
            unset($qty[$v->id]);
        }

        return $qty;
    }

    /** What the order's items are now, as variant => qty. */
    public function itemsOf(Order $order): array
    {
        return DB::table('order_items')->where('order_id', $order->id)->whereNotNull('variant_id')
            ->groupBy('variant_id')->selectRaw('variant_id, SUM(qty) as n')->pluck('n', 'variant_id')
            ->map(fn ($n) => round((float) $n, 3))->all();
    }

    /** Less than one whole unit left (e.g. 0.9 of a 1 kg pack) cannot fill an order: Out of stock. */
    /**
     * Orders still wait on hold for this size (stock out or pre-order, their line not given stock yet). Then a count
     * that is up again is the stock kept for the orders Stock arrived let go, not stock for everyone: back In stock by
     * itself would let all the others go too (review 2026-12-22). They get it through Stock arrived.
     */
    private function ordersWaitFor(int $variantId): bool
    {
        return DB::table('orders as o')->join('order_items as i', 'i.order_id', '=', 'o.id')
            ->where('o.status_id', \App\Models\OrderStatus::idFor('hold'))->whereIn('o.hold_reason_id', app(\App\Services\Orders\DeskService::class)->stockWaitReasonIds())
            ->where('i.variant_id', $variantId)->whereNull('i.stock_arrived_at')->exists();
    }

    private function followAvailability(int $variantId, float $qty, ?User $by, bool $typed = false): void
    {
        // A number typed by a person is only an ask for Out of stock (two people, owner 2026-12-06); packing down to
        // nothing is arithmetic and still marks it out by itself.
        $out = fn (int $id, string $why) => $typed
            ? app(StockIssueService::class)->askOut($id, $by, $why)
            : $this->products->setAvailability([$id], 'out_of_stock', $by?->id, null, $why, 'stock');
        $v = DB::table('product_variants')->where('id', $variantId)->first(['availability_status', 'availability_source']);
        if ($qty < 1 && $v->availability_status === 'in_stock') {
            $out($variantId, $qty <= 0 ? __('Stock count reached 0') : __('Less than one left'));
        } elseif ($qty >= 1 && $v->availability_status === 'out_of_stock' && $v->availability_source === 'stock' && ! $this->ordersWaitFor($variantId)) {
            $this->products->setAvailability([$variantId], 'in_stock', $by?->id, null, __('Back in stock: :n on the shelf', ['n' => $qty]), 'stock');
        }
        // The sizes made of this one (a full box of 42): out when not enough is left for one, back when there is.
        foreach (DB::table('product_variants')->where('stock_of_variant_id', $variantId)->whereNull('deleted_at')->get(['id', 'stock_units', 'availability_status', 'availability_source']) as $pack) {
            $enough = $qty >= (float) $pack->stock_units;
            if (! $enough && $pack->availability_status === 'in_stock') {
                $out((int) $pack->id, __('Not enough left for one: :n on the shelf', ['n' => $qty]));
            } elseif ($enough && $pack->availability_status === 'out_of_stock' && $pack->availability_source === 'stock' && ! $this->ordersWaitFor((int) $pack->id)) {
                $this->products->setAvailability([$pack->id], 'in_stock', $by?->id, null, __('Back in stock: :n on the shelf', ['n' => $qty]), 'stock');
            }
        }
    }
}
