<?php

namespace App\Services\Reports;

use App\Models\OrderStatus;
use App\Services\Customers\CustomerStats;
use App\Support\Units;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Sales over a date range, at three steps, each on its own day: Confirmed (the day it was confirmed),
 * Packed (the day it was packed) and Delivered (the day the courier delivered it, partly too).
 * Orders, money (the order totals) and how much went out: grams and ml, from each item's size
 * (product_variants.size_qty / size_unit, read from the names) times how many. A dozen grouped queries.
 */
class SalesReport
{
    public const STAGES = ['confirmed' => 'Confirmed', 'packed' => 'Packed', 'delivered' => 'Delivered'];

    /**
     * The note for dates that start before packing was recorded in the CRM (owner 2026-12-01): before that day,
     * and for the old orders brought in from previous data, orders were packed outside it, so Packed looks low.
     * Null when the dates start on or after that day. One cached MIN(packed_at).
     */
    public static function packingNote(string $from): ?string
    {
        $since = Cache::remember('packing-since', now()->addDay(), fn () => DB::table('orders')->min('packed_at'));
        if (! $since || $from >= substr((string) $since, 0, 10)) {
            return null;
        }

        return __('Packing is recorded in T5 CRM from :d. Orders before that, and the old orders brought in from previous data, were packed outside it, so Packed counts only from that day.',
            ['d' => Carbon::parse($since)->format('d M Y')]);
    }

    /** Orders on one page of a popup list. */
    public const PER_PAGE = 25;

    /**
     * The shop's day for the handover ends at this hour of the next morning (owner 2026-12-06): the rider may come
     * at 8 PM or after midnight, and a parcel given at 00:30 still belongs to the day that was being closed.
     */
    public const HANDOVER_DAY_ENDS = 6;

    /** The shop day a moment belongs to for the handover (before 6 in the morning: the day before). */
    public static function shopDay(?\DateTimeInterface $at = null): Carbon
    {
        return Carbon::parse($at ?? now())->subHours(self::HANDOVER_DAY_ENDS)->startOfDay();
    }

    /**
     * The orders that reached this step in the range (once each). An order cancelled since, or on hold now, is not
     * counted (owner 2026-11-30: a cancelled order is no sale; 2026-12-01: nor is one on hold, until it is confirmed
     * again, when it counts on the day of its first confirm), here and so in everything that reads this: the tiles, where
     * the orders came from, by day, by person, the dashboard and the Telegram summaries. $withCancelled = as it was,
     * for the line that says how many were left out.
     * An order that waits only for its stock (pre-order, stock out) is not such a hold: the customer said yes, so it
     * stays counted on its confirm day (owner 2026-12-22). See onHoldSql().
     *
     * @return array{order_id: int, at: string}
     */
    public function stage(string $stage, string $from, string $to, bool $withCancelled = false): Builder
    {
        $range = [$from.' 00:00:00', $to.' 23:59:59'];
        // Left out: cancelled, and on hold now (but not a hold that only waits for stock).
        $leftOut = '(status_id IN ('.(implode(',', array_map('intval', OrderStatus::idsFor(['cancelled']))) ?: '0').') OR '.self::onHoldSql().')';
        // Given to the rider: the shop day, which runs to 6 the next morning (HANDOVER_DAY_ENDS).
        $shopDays = [$from.' 0'.self::HANDOVER_DAY_ENDS.':00:00', Carbon::parse($to)->addDay()->toDateString().' 0'.(self::HANDOVER_DAY_ENDS - 1).':59:59'];
        // An exchange parcel (orders.exchange_of_id) sends again what was already sold: no new order and no new sale, so
        // Confirmed and Delivered leave it out. It is still a parcel packed and given to the rider (owner 2026-12-06).
        // The rest of a split order (orders.split_of_id) is the same sale sent later: its money counts, but it is no new
        // order, so the order counts below take only split_of_id IS NULL (owner 2026-12-19).
        $event = fn (array $keys, ?array $in = null, bool $sale = true) => DB::table('order_events')->whereIn('to_status_id', OrderStatus::idsFor($keys))->whereBetween('created_at', $in ?? $range)
            ->when(! $withCancelled, fn ($q) => $q->whereNotIn('order_id', DB::table('orders')->select('id')->whereRaw($leftOut)))
            ->when($sale, fn ($q) => $q->whereNotIn('order_id', DB::table('orders')->select('id')->whereNotNull('exchange_of_id')))
            ->groupBy('order_id')->selectRaw('order_id, MIN(created_at) as at');

        return match ($stage) {
            'packed' => DB::table('orders')->whereBetween('packed_at', $range)->when(! $withCancelled, fn ($q) => $q->whereRaw('NOT '.$leftOut))->selectRaw('id as order_id, packed_at as at'),
            'delivered' => $event(['delivered', 'partial_delivered']),
            // Given to the rider (the dashboard's top card; not a Sales report tile).
            'handed_over' => $event(['handed_over'], $shopDays, false),
            default => $event(['confirmed']),
        };
    }

    /**
     * SQL: this order is on hold now in the way that takes it out of the sales counts. A hold that only waits for
     * stock (pre-order, stock out: the Pre-order tab) is not one. $prefix: the orders table's alias with its dot.
     */
    public static function onHoldSql(string $prefix = ''): string
    {
        return '('.$prefix.'status_id IN ('.(implode(',', array_map('intval', OrderStatus::idsFor(['hold']))) ?: '0').') AND NOT '.self::waitsForStockSql($prefix).')';
    }

    /** SQL: on hold now only because an item is pre-order or out of stock (the Pre-order tab). */
    public static function waitsForStockSql(string $prefix = ''): string
    {
        $reasons = implode(',', array_map('intval', app(\App\Services\Orders\DeskService::class)->stockWaitReasonIds())) ?: '0';

        return '('.$prefix.'status_id IN ('.(implode(',', array_map('intval', OrderStatus::idsFor(['hold']))) ?: '0').') AND '.$prefix.'hold_reason_id IS NOT NULL AND '.$prefix.'hold_reason_id IN ('.$reasons.'))';
    }

    /**
     * Exchange parcels that reached a sale step in the dates: Confirmed and Delivered leave them out (they send again
     * what was already sold), so the tile says how many and what new money they brought (a dearer item, a delivery
     * charge the customer pays). Never hidden.
     *
     * @return array{exchange: int, exchange_money: float}
     */
    private function exchangesLeftOut(string $stage, string $from, string $to): array
    {
        $keys = ['confirmed' => ['confirmed'], 'delivered' => ['delivered', 'partial_delivered']][$stage] ?? null;
        if (! $keys) {
            return ['exchange' => 0, 'exchange_money' => 0.0];
        }
        $credit = "(SELECT COALESCE(SUM(xp.amount), 0) FROM order_payments xp JOIN payment_methods xm ON xm.id = xp.method_id
            WHERE xp.order_id = o.id AND xm.system_key = 'exchange' AND xp.status = 'verified')";
        $r = DB::table('orders as o')->whereNotNull('o.exchange_of_id')->whereNotIn('o.status_id', OrderStatus::idsFor(['cancelled', 'hold']) ?: [0])
            ->whereExists(fn ($q) => $q->from('order_events as e')->whereColumn('e.order_id', 'o.id')->whereIn('e.to_status_id', OrderStatus::idsFor($keys))
                ->whereBetween('e.created_at', [$from.' 00:00:00', $to.' 23:59:59']))
            ->selectRaw("COUNT(*) as n, COALESCE(SUM(o.grand_total - $credit), 0) as money")->first();

        return ['exchange' => (int) $r->n, 'exchange_money' => max(0.0, (float) $r->money)];
    }

    /**
     * Orders at one step in the dates, each once; for one person: packed by the packer, confirmed and delivered by
     * whoever confirmed it (the moderator when nobody did), the same credit as KPI and Scorecard. The dashboard
     * tiles and the Telegram summaries read this, so they always agree with this report.
     */
    public function count(string $stage, string $from, string $to, ?int $userId = null): int
    {
        $col = ['packed' => 'packer_id', 'delivered' => 'COALESCE(confirmed_by, moderator_id)'][$stage] ?? 'confirmed_by';

        return DB::query()->fromSub($this->stage($stage, $from, $to), 's')
            // The rest of a split order is no new order (as the report's own counts); a parcel packed still is.
            ->when($stage !== 'packed', fn ($q) => $q->whereNotIn('s.order_id', DB::table('orders')->select('id')->whereNotNull('split_of_id')))
            ->when($userId, fn ($q) => $q->whereIn('s.order_id', DB::table('orders')->select('id')->whereRaw("{$col} = ?", [$userId])))->count();
    }

    /**
     * Orders, money, grams and ml at each step. A step counts what happened in the dates (an order confirmed
     * today stays in today's Confirmed), so what became of them since is told beside it: now cancelled,
     * on hold, or returned. An order held and confirmed again counts once (its first confirm).
     * orders and money leave out the ones cancelled since and the ones on hold now; cancelled, hold and their money say
     * what was left out, all_orders and all_money are the numbers with them.
     */
    public function summary(string $from, string $to): array
    {
        $now = fn (string $key) => 'COALESCE(SUM(CASE WHEN o.split_of_id IS NULL AND o.status_id IN ('.implode(',', array_map('intval', OrderStatus::idsFor([$key]) ?: [0])).') THEN 1 ELSE 0 END), 0)';
        $moneyNow = fn (string $key) => 'COALESCE(SUM(CASE WHEN o.status_id IN ('.implode(',', array_map('intval', OrderStatus::idsFor([$key]) ?: [0])).') THEN o.grand_total ELSE 0 END), 0)';
        // On hold and so left out: not the orders that only wait for stock (they stay counted).
        $held = 'COALESCE(SUM(CASE WHEN o.split_of_id IS NULL AND '.self::onHoldSql('o.').' THEN 1 ELSE 0 END), 0)';
        $heldMoney = 'COALESCE(SUM(CASE WHEN '.self::onHoldSql('o.').' THEN o.grand_total ELSE 0 END), 0)';
        $out = [];
        foreach (array_keys(self::STAGES) as $stage) {
            $orders = DB::table('orders as o')->joinSub($this->stage($stage, $from, $to, true), 's', 's.order_id', '=', 'o.id')
                ->selectRaw('COALESCE(SUM(CASE WHEN o.split_of_id IS NULL THEN 1 ELSE 0 END), 0) as orders, COALESCE(SUM(o.grand_total), 0) as money, '.$now('cancelled').' as cancelled, '.$held.' as hold, '.$now('returned').' as returned, '
                    .$moneyNow('cancelled').' as cancelled_money, '.$heldMoney.' as hold_money')
                ->first();
            $amount = $this->items($stage, $from, $to)->selectRaw($this->gramsSql().' as grams, '.$this->mlSql().' as ml')->first();
            $out[$stage] = ['orders' => (int) $orders->orders - (int) $orders->cancelled - (int) $orders->hold, 'money' => (float) $orders->money - (float) $orders->cancelled_money - (float) $orders->hold_money,
                'all_orders' => (int) $orders->orders, 'all_money' => (float) $orders->money, 'cancelled' => (int) $orders->cancelled, 'cancelled_money' => (float) $orders->cancelled_money, 'hold' => (int) $orders->hold, 'hold_money' => (float) $orders->hold_money, 'returned' => (int) $orders->returned,
                'grams' => (float) ($amount->grams ?? 0), 'ml' => (float) ($amount->ml ?? 0)] + $this->exchangesLeftOut($stage, $from, $to);
        }

        return $out;
    }

    /** The tabs of the Sales report (owner 2026-12-06): each a portion of it with its own Print / PDF and Excel. My list was taken away the same day. */
    public const TABS = ['all', 'team', 'time', 'items', 'categories'];

    /** Money as the report writes it: whole taka, with the paisa when there are any, so a total never looks a taka off its parts. */
    public static function taka(float|int|string|null $n): string
    {
        $n = round((float) $n, 2);

        return ($n < 0 ? '-' : '').'৳'.number_format(abs($n), abs($n - round($n)) >= 0.005 ? 2 : 0);
    }

    /** One day picked: its hours. More days: each day; past two months: each month. */
    public static function periodBy(string $from, string $to): string
    {
        return Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1 > 62 ? 'month' : ($from === $to ? 'hour' : 'day');
    }

    /**
     * How a list of items closes on the money of its orders (owner 2026-12-06: the bottom of a list is the top of the
     * page, to the taka): the item lines listed, the delivery charges, the discounts, and whatever is left (a line that
     * is not a product, as on an order from before T5 CRM), shown and never hidden. total is the step's own money.
     *
     * @return array{items: float, delivery: float, discount: float, other: float, total: float, orders: int}
     */
    public function closing(string $stage, string $from, string $to, float $listed): array
    {
        $o = DB::table('orders as o')->joinSub($this->stage($stage, $from, $to), 's', 's.order_id', '=', 'o.id')
            ->selectRaw('COALESCE(SUM(CASE WHEN o.split_of_id IS NULL THEN 1 ELSE 0 END), 0) as orders, COALESCE(SUM(o.grand_total), 0) as total, COALESCE(SUM(o.delivery_charge), 0) as delivery, COALESCE(SUM(o.discount_total), 0) as discount')->first();
        $total = round((float) $o->total, 2);
        $delivery = round((float) $o->delivery, 2);
        $discount = round((float) $o->discount, 2);
        $listed = round($listed, 2);

        return ['items' => $listed, 'delivery' => $delivery, 'discount' => $discount, 'other' => round($total - $listed - $delivery + $discount, 2), 'total' => $total, 'orders' => (int) $o->orders];
    }

    /** One row per item sold at this step: how many, how much (g / ml) and the money of those lines. Most money first. */
    public function products(string $stage, string $from, string $to): Collection
    {
        return $this->items($stage, $from, $to)->join('products as p', 'p.id', '=', 'v.product_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->groupBy('v.id', 'p.id', 'p.name', 'p.image_url', 'v.name', 'v.sku', 'v.unit', 'v.size_qty', 'v.size_unit', 'v.availability_status', 'c.name')
            ->selectRaw('v.id, p.id as product_id, p.name as product, p.image_url, v.name as variant, v.sku, v.unit, v.size_qty, v.size_unit, v.availability_status as stock, c.name as category, SUM(i.qty) as qty, '.$this->gramsSql().' as grams, '.$this->mlSql().' as ml, SUM(i.line_total) as money')
            ->orderByDesc('money')->get();
    }

    /**
     * The sold items (from products()) by category, then by item with its sizes: Dates 38.5 kg > Ajwa Large
     * 12.5 kg > 3kg ×3, 1kg ×2. Grams and ml are added up apart (never mixed); an item with no size counts in
     * pieces. Most money first at each level. No query: it reshapes what products() returned.
     */
    public function categories(Collection $products): Collection
    {
        $sum = fn (Collection $rows) => ['money' => (float) $rows->sum('money'), 'grams' => (float) $rows->sum('grams'), 'ml' => (float) $rows->sum('ml'),
            'pcs' => (float) $rows->filter(fn ($r) => (float) $r->grams + (float) $r->ml == 0)->sum('qty')];

        return $products->groupBy(fn ($r) => $r->category ?: __('No category'))->map(fn ($rows, $cat) => ['name' => $cat] + $sum($rows) + [
            'items' => $rows->groupBy('product_id')->map(fn ($v) => ['name' => $v->first()->product, 'product_id' => $v->first()->product_id, 'image' => $v->first()->image_url] + $sum($v) + [
                'sizes' => $v->sortByDesc('money')->map(fn ($r) => [
                    'label' => $r->variant !== 'Default' ? $r->variant : (in_array($r->size_unit, ['g', 'ml'], true) ? Units::amount($r->size_unit === 'g' ? (float) $r->size_qty : 0, $r->size_unit === 'ml' ? (float) $r->size_qty : 0) : null),
                    'qty' => Units::qty($r->qty, $r->unit),
                    'unsized' => $r->size_unit === null && ! Units::measured($r->unit),
                ])->values()->all(),
            ])->sortByDesc('money')->values()->all(),
        ])->sortByDesc('money')->values();
    }

    /**
     * The sold items (from products()) one row per product, all its sizes together (owner 2026-12-08: Dry Fig once,
     * not once per size). Grams and ml are added up apart, in the small unit; qty is the packs (an item sold by weight
     * has no packs, its amount is in the grams); pcs is what has no size, so a weight is never short without saying so.
     * Most money first. No query: it reshapes what products() returned.
     */
    public function byProduct(Collection $products): Collection
    {
        return $products->groupBy('product_id')->map(function (Collection $v) {
            $unsized = $v->filter(fn ($r) => (float) $r->grams + (float) $r->ml == 0);
            $stock = $v->pluck('stock')->unique();

            return [
                'product_id' => (int) $v->first()->product_id, 'name' => $v->first()->product, 'image' => $v->first()->image_url,
                'money' => round((float) $v->sum('money'), 2),
                'qty' => (float) $v->reject(fn ($r) => Units::measured($r->unit))->sum('qty'),
                'grams' => (float) $v->sum('grams'), 'ml' => (float) $v->sum('ml'),
                'pcs' => (float) $unsized->reject(fn ($r) => Units::measured($r->unit))->sum('qty'),
                'sizes' => $v->count(),
                // Out of stock now: every size sold here, or only some of them.
                'out' => $stock->every(fn ($s) => $s === 'out_of_stock') ? 'all' : ($stock->contains('out_of_stock') ? 'some' : null),
            ];
        })->sortByDesc('money')->values();
    }

    /**
     * The line under a product (from byProduct): its grams or ml (owner 2026-12-08: a pack count across sizes, with
     * custom amounts as part packs, reads wrong; grams are always right), with the pieces that have no size beside
     * it. A product with no size at all says its qty. Sales report Items and the Dashboard both show it.
     */
    public static function amountLine(array $p): string
    {
        $n = fn (float $x) => rtrim(rtrim(number_format($x, 3), '0'), '.');

        return $p['grams'] + $p['ml'] > 0
            ? self::small($p['grams'], $p['ml']).($p['pcs'] > 0 ? ' · '.__(':n pcs with no size', ['n' => $n($p['pcs'])]) : '')
            : ($p['qty'] > 0 ? __('Qty :n', ['n' => $n($p['qty'])]) : '-');
    }

    /**
     * "13,000 g (13 kg)", "1,080 g (1.08 kg)", "600 ml (0.6 L)": the small unit first, the kilos or litres beside it in
     * brackets (owner 2026-12-08). Both exact, never rounded.
     */
    public static function small(float $grams, float $ml = 0): string
    {
        $n = fn (float $x, int $dp) => rtrim(rtrim(number_format($x, $dp), '0'), '.');
        $one = fn (float $x, string $small, string $big) => $n($x, 2).' '.$small.' ('.$n($x / 1000, 5).' '.$big.')';

        return collect([$grams > 0 ? $one($grams, 'g', 'kg') : null, $ml > 0 ? $one($ml, 'ml', 'L') : null])->filter()->join(' · ');
    }

    /** By hour (one day picked), by day or by month: orders, money, grams and ml at this step. Newest first. */
    public function periods(string $stage, string $from, string $to, string $by): Collection
    {
        $key = 'substr(s.at, 1, '.(['month' => 7, 'hour' => 13][$by] ?? 10).')';
        $orders = DB::table('orders as o')->joinSub($this->stage($stage, $from, $to), 's', 's.order_id', '=', 'o.id')
            ->groupByRaw($key)->selectRaw($key.' as period, SUM(CASE WHEN o.split_of_id IS NULL THEN 1 ELSE 0 END) as orders, SUM(o.grand_total) as money')->get()->keyBy('period');
        $amount = $this->items($stage, $from, $to)->groupByRaw($key)->selectRaw($key.' as period, '.$this->gramsSql().' as grams, '.$this->mlSql().' as ml')->get()->keyBy('period');

        return $orders->map(fn ($r, $p) => (object) ['period' => $p, 'orders' => (int) $r->orders, 'money' => (float) $r->money,
            'grams' => (float) ($amount[$p]->grams ?? 0), 'ml' => (float) ($amount[$p]->ml ?? 0)])->sortKeysDesc()->values();
    }

    /**
     * Where the orders at this step came from: per channel, how many and the money, and how many of
     * them were from returning customers (an earlier order of theirs was delivered). One grouped query.
     */
    public function channels(string $stage, string $from, string $to): Collection
    {
        $returning = $this->returningSql();

        return DB::table('orders as o')->joinSub($this->stage($stage, $from, $to), 's', 's.order_id', '=', 'o.id')
            ->groupBy('o.channel')
            ->selectRaw("o.channel, SUM(CASE WHEN o.split_of_id IS NULL THEN 1 ELSE 0 END) as orders, COALESCE(SUM(o.grand_total), 0) as money,
                SUM(CASE WHEN o.split_of_id IS NULL AND $returning THEN 1 ELSE 0 END) as ret, COALESCE(SUM(CASE WHEN $returning THEN o.grand_total ELSE 0 END), 0) as ret_money")
            ->orderByDesc('orders')->get();
    }

    /**
     * The team (owner 2026-11-30): for each person, the orders and money at this step in the dates, per channel
     * (Website, WhatsApp, Messenger, Facebook comments, Instagram... each on its own). Credit as in count(): packed
     * by the packer, confirmed and delivered by whoever confirmed it (the moderator when nobody did). One query.
     *
     * @return array{channels: list<string>, rows: list<array{name: string, cells: array<string, array{orders: int, money: float}>, orders: int, money: float}>, total: array}
     */
    public function team(string $stage, string $from, string $to): array
    {
        $who = $stage === 'packed' ? 'o.packer_id' : 'COALESCE(o.confirmed_by, o.moderator_id)';
        $found = DB::table('orders as o')->joinSub($this->stage($stage, $from, $to), 's', 's.order_id', '=', 'o.id')
            ->leftJoin('users as u', 'u.id', '=', DB::raw($who))
            ->groupBy('u.id', 'u.name', 'o.channel')
            ->selectRaw('u.id as user_id, u.name, o.channel, SUM(CASE WHEN o.split_of_id IS NULL THEN 1 ELSE 0 END) as orders, COALESCE(SUM(o.grand_total), 0) as money')->get();

        $cell = fn ($g) => ['orders' => (int) $g->sum('orders'), 'money' => (float) $g->sum('money')];
        $channels = $found->groupBy('channel')->map($cell)->sortByDesc('orders');
        $rows = $found->groupBy('user_id')->map(fn ($g) => ['name' => $g->first()->name ?? __('Nobody'), 'cells' => $g->groupBy('channel')->map($cell)->all()] + $cell($g))
            ->sortByDesc('orders')->values()->all();

        return ['channels' => $channels->keys()->all(), 'rows' => $rows, 'total' => ['cells' => $channels->all()] + $cell($found)];
    }

    /** The orders at this step, one a row, for the Excel file: when, order no, customer, channel, who, amount, what it is now. */
    public function orderRows(string $stage, string $from, string $to, int $limit = 10000): Collection
    {
        $who = $stage === 'packed' ? 'o.packer_id' : 'COALESCE(o.confirmed_by, o.moderator_id)';

        return DB::table('orders as o')->joinSub($this->stage($stage, $from, $to), 's', 's.order_id', '=', 'o.id')
            ->leftJoin('users as u', 'u.id', '=', DB::raw($who))
            ->leftJoin('shipments as sh', 'sh.id', '=', 'o.active_shipment_id') // the CN (owner 2026-12-05: Excel needs it)
            ->orderBy('s.at')->orderBy('o.id')->limit($limit)
            ->get(['s.at', 'o.order_no', 'sh.consignment_id', 'o.ship_name', 'o.channel', 'u.name as person', 'o.grand_total', 'o.cod_amount', 'o.status_id']);
    }

    /**
     * The orders behind a number on the page, for its popup: one day (or month), one item, or one channel
     * or the whole step (its card), at this step. Oldest first, a page of PER_PAGE at a time, searched by order no,
     * customer name or phone; with how many there are and how many came back (returned).
     *
     * @param  array{day?: string, item?: int, product?: int, channel?: string, all?: bool}  $only
     */
    public function orders(string $stage, string $from, string $to, array $only, string $search = '', int $page = 1): array
    {
        $returned = implode(',', array_map('intval', OrderStatus::idsFor(['returned']) ?: [0]));
        $like = '%'.addcslashes($search, '%_\\').'%';
        $q = DB::table('orders as o')->joinSub($this->stage($stage, $from, $to), 's', 's.order_id', '=', 'o.id')->join('customers as cu', 'cu.id', '=', 'o.customer_id')
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('o.order_no', 'like', $like)->orWhere('cu.name', 'like', $like)->orWhere('o.ship_phone', 'like', $like)))
            ->when($only['day'] ?? null, fn ($q, $d) => $q->whereRaw('substr(s.at, 1, '.strlen($d).') = ?', [$d]))
            ->when($only['channel'] ?? null, fn ($q, $c) => $q->where('o.channel', $c))
            ->when($only['item'] ?? null, fn ($q, $v) => $q->whereExists(fn ($e) => $e->from('order_items as x')->whereColumn('x.order_id', 'o.id')->where('x.variant_id', $v)))
            ->when($only['product'] ?? null, fn ($q, $p) => $q->whereExists(fn ($e) => $e->from('order_items as x')->join('product_variants as xv', 'xv.id', '=', 'x.variant_id')->whereColumn('x.order_id', 'o.id')->where('xv.product_id', $p)));
        $count = (clone $q)->selectRaw("COUNT(*) as n, COALESCE(SUM(CASE WHEN o.status_id IN ($returned) THEN 1 ELSE 0 END), 0) as returned")->first();
        $item = (int) ($only['item'] ?? 0);
        $pages = max(1, (int) ceil($count->n / self::PER_PAGE));
        $rows = $q->leftJoin('users as u', 'u.id', '=', 'o.moderator_id')->leftJoin('shipments as cs', 'cs.id', '=', 'o.active_shipment_id')
            ->selectRaw('o.id, o.order_no, o.channel, o.status_id, o.grand_total, s.at, cu.name as customer, u.name as moderator, cs.courier, cs.courier_status, CASE WHEN '.$this->returningSql().' THEN 1 ELSE 0 END as is_returning,
                (SELECT COUNT(*) FROM order_items x WHERE x.order_id = o.id) as line_count,
                (SELECT SUM(x.qty) FROM order_items x WHERE x.order_id = o.id AND x.variant_id = ?) as item_qty', [$item])
            ->orderBy('s.at')->orderBy('o.id')->offset((min($page, $pages) - 1) * self::PER_PAGE)->limit(self::PER_PAGE)->get();
        $first = DB::table('order_items as x')->join('product_variants as v', 'v.id', '=', 'x.variant_id')->join('products as p', 'p.id', '=', 'v.product_id')
            ->whereIn('x.order_id', $rows->pluck('id'))->orderBy('x.id')->get(['x.order_id', 'p.name', 'p.image_url'])->unique('order_id')->keyBy('order_id');

        return ['rows' => $rows->each(function ($r) use ($first) {
            $r->first_item = $first[$r->id]->name ?? null;
            $r->first_image = $first[$r->id]->image_url ?? null;
        }), 'count' => (int) $count->n, 'returned' => (int) $count->returned, 'pages' => $pages];
    }

    /** An earlier order of the same customer was delivered (fully or partly). */
    private function returningSql(): string
    {
        return CustomerStats::repeatBeforeSql('o');
    }

    /** The order lines of the orders at this step, with their item. */
    private function items(string $stage, string $from, string $to): Builder
    {
        return DB::table('order_items as i')->joinSub($this->stage($stage, $from, $to), 's', 's.order_id', '=', 'i.order_id')
            ->join('product_variants as v', 'v.id', '=', 'i.variant_id');
    }

    /** Grams of a line: sold by weight (g or kg) as is, else pieces times the item's size in grams. */
    private function gramsSql(): string
    {
        return $this->amountSql('g');
    }

    private function mlSql(): string
    {
        return $this->amountSql('ml');
    }

    /** The CASE for one measure (g or ml) from Units::GRAMS_PER: a line sold in the other measure counts 0 here. */
    private function amountSql(string $small): string
    {
        $big = $small === 'g' ? 'kg' : 'l';
        $other = $small === 'g' ? "'ml', 'l'" : "'g', 'kg'";
        $per = Units::GRAMS_PER[$big];

        return "COALESCE(SUM(CASE WHEN i.unit = '{$small}' THEN i.qty WHEN i.unit = '{$big}' THEN i.qty * {$per} WHEN i.unit IN ({$other}) THEN 0"
            ." WHEN v.size_unit = '{$small}' THEN i.qty * v.size_qty ELSE 0 END), 0)";
    }
}
