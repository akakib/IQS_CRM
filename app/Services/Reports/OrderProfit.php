<?php

namespace App\Services\Reports;

use App\Models\OrderStatus;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Order P&L for orders that reached delivered / partial / returned in a date
 * range.
 *
 *   revenue   delivered: money collected + verified advance; returned: verified advance kept.
 *             What the customer paid for delivery is in the money collected, so it counts here.
 *   cogs      cost snapshot frozen at confirmation. Partly delivered: once the parcel is received
 *             at the shop, only what the customer kept; before that, scaled by what was collected
 *   delivery  what the courier charged us, paid or not by the customer: the payout statement's
 *             charge, else the courier's own (webhook), else the order's delivery charge
 *   cod_fee   courier COD fee % on the cash collected
 *   own delivery (our own rider, shipments.courier = own): delivery is what the rider was paid (typed, else 0), no COD fee
 *   packaging per shipped order (setting)
 *   ad_cost   the order's share of the ad cost of the day it was confirmed (ad_cost_days: the day's FIFO taka over the
 *             orders confirmed that day, owner 2026-12-07); an exchange parcel gets none
 *   returns   the courier's charge for a return (kept on the order) + items that came back
 *             damaged or did not come back (not in the parcel), at cost. Good ones are on the shelf.
 *   refunds   money given back or kept as the customer's credit comes off revenue
 *   exchange  an exchange order's credit is not revenue; pieces sent back good after delivery come off cogs
 *   credit    an order counts for confirmed_by (who held it when confirmed), not whoever holds it now
 */
class OrderProfit
{
    public const GROUPS = ['day', 'channel', 'source', 'moderator', 'product', 'category'];

    /** One row per settled order (a subquery to group on). */
    public function orders(string $from, string $to, ?string $channel = null): Builder
    {
        $delivered = OrderStatus::groupIds('delivered');
        $settled = OrderStatus::idsFor(['delivered', 'partial_delivered', 'returned']);
        $pct = (float) settings('analysis.cod_fee_percent') / 100;
        $packaging = (float) settings('orders.packaging_cost');
        $in = implode(',', array_map('intval', $delivered)) ?: '0';

        $finals = DB::table('order_events')->whereIn('to_status_id', $settled)
            ->whereBetween('created_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->groupBy('order_id')->selectRaw('order_id, MAX(created_at) as final_at');

        $collected = 'COALESCE(s.payout_collected, s.collected_amount, o.cod_amount)';
        $isDelivered = "o.status_id IN ($in)";
        $cogs = '(SELECT COALESCE(SUM(i.qty * COALESCE(i.cost_price_snapshot, 0)), 0) FROM order_items i WHERE i.order_id = o.id)';
        $share = "CASE WHEN o.grand_total > 0 THEN ($collected + o.advance_verified) / o.grand_total ELSE 1 END";
        // Received at the shop: what the customer kept is known item by item (a partial parcel marks it Customer kept).
        $received = 'EXISTS (SELECT 1 FROM return_items rx WHERE rx.order_id = o.id)';
        $keptCost = "(SELECT COALESCE(SUM(rk.qty * COALESCE(ik.cost_price_snapshot, 0)), 0) FROM return_items rk JOIN order_items ik ON ik.id = rk.order_item_id
            WHERE rk.order_id = o.id AND rk.`condition` = 'kept')";
        $refunds = "(SELECT COALESCE(SUM(rp.amount), 0) FROM order_payments rp WHERE rp.order_id = o.id AND rp.payment_type = 'refund' AND rp.status = 'verified')";
        // An exchange order's items are paid by the exchange credit: not new money (the first order has it).
        $exchangeCredit = "(SELECT COALESCE(SUM(xp.amount), 0) FROM order_payments xp JOIN payment_methods xm ON xm.id = xp.method_id
            WHERE xp.order_id = o.id AND xm.system_key = 'exchange' AND xp.status = 'verified')";
        // Pieces the customer sent back after delivery (exchange or refund) that went on the shelf are no longer sold.
        $goodBack = '(SELECT COALESCE(SUM(ab.good_qty * COALESCE(ib.cost_price_snapshot, 0)), 0) FROM after_sale_items ab JOIN order_items ib ON ib.id = ab.order_item_id
            WHERE ib.order_id = o.id AND ab.good_qty > 0)';
        $lostItems = "(SELECT COALESCE(SUM(ri.qty * COALESCE(ii.cost_price_snapshot, 0)), 0) FROM return_items ri JOIN order_items ii ON ii.id = ri.order_item_id
            WHERE ri.order_id = o.id AND ri.`condition` IN ('damaged', 'missing'))";

        return DB::table('orders as o')
            ->joinSub($finals, 'f', 'f.order_id', '=', 'o.id')
            ->leftJoin('shipments as s', 's.id', '=', 'o.active_shipment_id')
            ->leftJoin('ad_cost_days as ad', fn ($j) => $j->on(DB::raw('DATE(o.confirmed_at)'), '=', 'ad.day'))
            ->whereIn('o.status_id', $settled)
            ->when($channel, fn ($q) => $q->where('o.channel', $channel))
            ->selectRaw("o.id, o.order_no, o.channel, o.ad_source, COALESCE(o.confirmed_by, o.moderator_id) as moderator_id, f.final_at,
                CASE WHEN $isDelivered THEN 1 ELSE 0 END as delivered,
                CASE WHEN o.exchange_of_id IS NULL AND o.split_of_id IS NULL THEN 1 ELSE 0 END as counted,
                CASE WHEN o.exchange_of_id IS NULL OR o.grand_total - o.delivery_charge <= 0 THEN 1 WHEN $exchangeCredit >= o.grand_total - o.delivery_charge THEN 0
                    ELSE 1 - $exchangeCredit / (o.grand_total - o.delivery_charge) END as new_share,
                (CASE WHEN $isDelivered THEN $collected + o.advance_verified ELSE o.advance_verified END) - $refunds - $exchangeCredit as revenue,
                COALESCE(o.return_charge, 0) + $lostItems as returns,
                CASE WHEN NOT $isDelivered THEN 0 WHEN $received THEN $keptCost ELSE $cogs * (CASE WHEN $share < 1 THEN $share ELSE 1 END) - $goodBack END as cogs,
                CASE WHEN s.courier = 'own' THEN COALESCE(s.delivery_charge, 0) ELSE COALESCE(s.payout_charge, s.delivery_charge, o.delivery_charge) END as delivery,
                CASE WHEN $isDelivered AND COALESCE(s.courier, '') != 'own' THEN $collected * $pct ELSE 0 END as cod_fee,
                $packaging as packaging,
                CASE WHEN o.confirmed_at IS NULL OR o.exchange_of_id IS NOT NULL OR o.split_of_id IS NOT NULL THEN 0 ELSE COALESCE(ad.per_order, 0) END as ad_cost");
    }

    /** @return array{revenue: float, cogs: float, delivery: float, cod_fee: float, packaging: float, returns: float, ad_cost: float, profit_before_ads: float, profit: float, orders: int, delivered: int} */
    public function totals(string $from, string $to, ?string $channel = null): array
    {
        $t = DB::query()->fromSub($this->orders($from, $to, $channel), 'x')
            ->selectRaw('SUM(counted) as orders, SUM(delivered * counted) as delivered, SUM(revenue) as revenue, SUM(cogs) as cogs, SUM(delivery) as delivery, SUM(cod_fee) as cod_fee, SUM(packaging) as packaging, SUM(returns) as returns, SUM(ad_cost) as ad_cost')
            ->first();
        $r = array_map(fn ($v) => (float) $v, (array) $t);
        if (! $channel) {
            // Every taka spent on ads in the period, including the share of orders cancelled or still on the way.
            $r['ad_cost'] = (float) DB::table('ad_cost_days')->whereBetween('day', [$from, $to])->sum('bdt_cost');
        }
        $r['profit_before_ads'] = $r['revenue'] - $r['cogs'] - $r['delivery'] - $r['cod_fee'] - $r['packaging'] - $r['returns'];
        $r['profit'] = $r['profit_before_ads'] - $r['ad_cost'];
        $r['orders'] = (int) $r['orders'];
        $r['delivered'] = (int) $r['delivered'];

        return $r;
    }

    /** Delivered orders in the range with an item that has no cost price (its whole price shows as profit). */
    public function missingCost(string $from, string $to, ?string $channel = null): int
    {
        return DB::query()->fromSub($this->orders($from, $to, $channel), 'x')->where('x.delivered', 1)
            ->whereExists(fn ($q) => $q->from('order_items as mi')->whereColumn('mi.order_id', 'x.id')->whereNull('mi.cost_price_snapshot'))->count();
    }

    /** Grouped rows, paginated. Product/category rows are line level: revenue, cogs and gross profit only (no ads). */
    public function grouped(string $group, string $from, string $to, ?string $channel, int $perPage)
    {
        if (in_array($group, ['product', 'category'], true)) {
            $key = $group === 'product' ? 'p.id' : 'p.category_id';
            $label = $group === 'product' ? 'MAX(p.name)' : 'MAX(c.name)';
            // Pieces of a partly delivered parcel that came back are not sold.
            $sold = "(i.qty - (SELECT COALESCE(SUM(rs.qty), 0) FROM return_items rs WHERE rs.order_item_id = i.id AND rs.`condition` <> 'kept'))";

            return DB::query()->fromSub($this->orders($from, $to, $channel), 'x')
                ->join('order_items as i', 'i.order_id', '=', 'x.id')
                ->join('product_variants as v', 'v.id', '=', 'i.variant_id')
                ->join('products as p', 'p.id', '=', 'v.product_id')
                ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
                ->where('x.delivered', 1)
                ->groupByRaw($key)
                ->selectRaw("$key as g, $label as label, MAX(p.image_url) as image, COUNT(DISTINCT x.id) as orders, SUM($sold) as qty,
                    SUM(i.line_total * $sold / i.qty * x.new_share) as revenue, SUM($sold * COALESCE(i.cost_price_snapshot, 0)) as cogs,
                    SUM(i.line_total * $sold / i.qty * x.new_share) - SUM($sold * COALESCE(i.cost_price_snapshot, 0)) as profit")
                ->orderByDesc('revenue')->paginate($perPage)->withQueryString();
        }

        $key = match ($group) {
            'channel' => 'x.channel', 'source' => 'x.ad_source', 'moderator' => 'x.moderator_id', default => 'DATE(x.final_at)'
        };

        return DB::query()->fromSub($this->orders($from, $to, $channel), 'x')
            ->groupByRaw($key)
            ->selectRaw("$key as g, SUM(counted) as orders, SUM(delivered * counted) as delivered, SUM(revenue) as revenue, SUM(cogs) as cogs,
                SUM(delivery) as delivery, SUM(cod_fee) as cod_fee, SUM(packaging) as packaging, SUM(returns) as returns, SUM(ad_cost) as ad_cost,
                SUM(revenue) - SUM(cogs) - SUM(delivery) - SUM(cod_fee) - SUM(packaging) - SUM(returns) - SUM(ad_cost) as profit")
            ->orderByRaw($group === 'day' ? 'g DESC' : 'revenue DESC')->paginate($perPage)->withQueryString();
    }
}
