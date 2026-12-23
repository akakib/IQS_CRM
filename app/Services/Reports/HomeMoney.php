<?php

namespace App\Services\Reports;

use App\Console\Commands\PullCourierPayouts;
use App\Models\OrderStatus;
use Carbon\CarbonPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The money part of the Dashboard home (Owner and Manager): sales, what it cost, profit, cash, and when orders come in.
 * Every number is read from the same place as its report (Sales report, Order P&L, COD payouts), so they agree.
 * Eight grouped queries whatever the range.
 */
class HomeMoney
{
    public function __construct(private SalesReport $sales, private OrderProfit $profit) {}

    public function build(string $from, string $to): array
    {
        $range = [$from.' 00:00:00', $to.' 23:59:59'];
        $step = fn (string $stage) => DB::table('orders as o')->joinSub($this->sales->stage($stage, $from, $to), 's', 's.order_id', '=', 'o.id')
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(o.grand_total), 0) as money')->first();

        $cancelled = OrderStatus::idsFor(['cancelled']) ?: [0];

        // Steadfast will pay (our own sum, beside Steadfast's balance so the two can be compared, owner 2026-12-08):
        // delivered, the courier has the cash, and it is not in a payout yet (as Payments > COD counts it).
        $atCourier = DB::table('shipments')->whereNotNull('final_at')->where('collected_amount', '>', 0)->whereNull('payout_id')
            ->where('courier', '!=', \App\Services\Courier\OwnDelivery::COURIER) // own delivery cash is in our hands, never in a payout
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(collected_amount - COALESCE(delivery_charge, 0)), 0) as money')->first();
        // The rider says delivered but has not paid the cash in, so Steadfast has not approved it (not in its balance yet).
        $riderHas = DB::table('shipments')->whereIn('courier_status', ['delivered_approval_pending', 'partial_delivered_approval_pending'])->whereNull('payout_id')
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(COALESCE(NULLIF(collected_amount, 0), cod_amount)), 0) as money')->first();

        return [
            // preorder: how many of them wait only for their stock now (the Pre-order tab), shown under Confirmed (owner 2026-12-23).
            'confirmed' => DB::table('orders as o')->joinSub($this->sales->stage('confirmed', $from, $to), 's', 's.order_id', '=', 'o.id')
                ->selectRaw('COUNT(*) as n, COALESCE(SUM(o.grand_total), 0) as money, COALESCE(SUM(CASE WHEN '.SalesReport::waitsForStockSql('o.').' THEN 1 ELSE 0 END), 0) as preorder')->first(),
            // Under Confirmed: how many came from each channel (owner 2026-12-08).
            'confirmedBy' => DB::table('orders as o')->joinSub($this->sales->stage('confirmed', $from, $to), 's', 's.order_id', '=', 'o.id')
                ->groupBy('o.channel')->selectRaw('o.channel, COUNT(*) as n')->pluck('n', 'channel')->map(fn ($n) => (int) $n)->all(),
            'delivered' => $step('delivered'),
            'packed' => $step('packed'),
            'handed' => $step('handed_over'),
            // Cancelled in the dates and still cancelled now.
            'cancelled' => DB::table('orders as o')->whereIn('o.status_id', $cancelled)
                ->whereExists(fn ($e) => $e->selectRaw('1')->from('order_events as e')->whereColumn('e.order_id', 'o.id')->whereIn('e.to_status_id', $cancelled)->whereBetween('e.created_at', $range))
                ->selectRaw('COUNT(*) as n, COALESCE(SUM(o.grand_total), 0) as money')->first(),
            'pl' => $this->profit->totals($from, $to),
            'missingCost' => config('app.dashboard_profit') ? $this->profit->missingCost($from, $to) : 0, // only the Profit card reads it
            // What Steadfast itself says it will pay (read every 30 minutes; null until first read). Owner only, in the view.
            'sfBalance' => Cache::get(PullCourierPayouts::BALANCE_KEY),
            'atCourier' => $atCourier,
            'riderHas' => $riderHas,
            // Not the old orders brought in on 1 Dec (PRE-CRM): that money was paid long before, not on that day.
            'paidOut' => (float) DB::table('courier_payouts')->whereBetween('paid_on', [$from, $to])->where(fn ($q) => $q->whereNull('reference')->orWhere('reference', '!=', 'PRE-CRM'))
                ->sum(DB::raw('total_collected - total_charge')),
            // Ad dollars spent in the dates, over the orders confirmed in them = Cost per order, in dollars (owner 2026-12-07:
            // dollars are bought at a different rate each time, so taka per order moves with the rate, not the ads).
            'adUsd' => (float) DB::table('ad_spend_daily')->whereBetween('spend_date', [$from, $to])->sum('spend_usd'),
            'advance' => (float) DB::table('order_payments')->where('payment_type', 'advance')->where('status', 'verified')->whereBetween('verified_at', $range)->sum('amount'),
            ...$this->arrivals($from, $to, $range),
            ...$this->products($from, $to),
        ];
    }

    /**
     * Products and stock: the items in orders confirmed in the dates (most money first), and what is out of stock
     * now (newest first). Ten each, with a photo. Three queries.
     */
    private function products(string $from, string $to): array
    {
        // One row per product, all its sizes together, with how much went out (owner 2026-12-08: this list is to read
        // the stock, so the grams, not the orders). The same rows as Sales report > Top items.
        $selling = $this->sales->byProduct($this->sales->products('confirmed', $from, $to));

        $out = DB::table('product_variants as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('v.availability_status', 'out_of_stock')->where('p.status', 'active');

        return [
            // The ten biggest by money; how many items sold in all is said beside them (owner 2026-12-07: ten alone
            // read as "only ten items sold").
            'selling' => $selling->take(10),
            'sellingCount' => $selling->count(),
            'outCount' => (clone $out)->count(),
            'out' => $out->orderByDesc('v.oos_marked_at')->orderByDesc('v.id')->limit(10)->get(['p.name', 'v.name as variant', 'p.image_url', 'v.oos_marked_at']),
        ];
    }

    /** Orders that arrived in the range: per hour of the day (0 to 23) and per day (per month past two months). One query. */
    private function arrivals(string $from, string $to, array $range): array
    {
        $rows = DB::table('orders')->whereBetween('created_at', $range)->whereNull('exchange_of_id')->whereNull('split_of_id') // an exchange parcel did not arrive: we made it
            ->selectRaw('substr(created_at, 1, 10) as d, substr(created_at, 12, 2) as h, COUNT(*) as n')->groupByRaw('substr(created_at, 1, 10), substr(created_at, 12, 2)')->get();

        $hours = array_fill(0, 24, 0);
        $byDay = [];
        foreach ($rows as $r) {
            $hours[(int) $r->h] += (int) $r->n;
            $byDay[$r->d] = ($byDay[$r->d] ?? 0) + (int) $r->n;
        }

        $monthly = CarbonPeriod::create($from, $to)->count() > 62;
        $days = [];
        $start = $monthly ? Carbon::parse($from)->startOfMonth() : $from;
        foreach (CarbonPeriod::create($start, $monthly ? '1 month' : '1 day', $to) as $d) {
            $key = $monthly ? $d->format('Y-m') : $d->toDateString();
            $days[$key] = ['label' => $monthly ? $d->format('M Y') : $d->format('d M'), 'n' => 0];
        }
        foreach ($byDay as $d => $n) {
            $key = $monthly ? substr($d, 0, 7) : $d;
            if (isset($days[$key])) {
                $days[$key]['n'] += $n;
            }
        }

        return ['hours' => $hours, 'days' => array_values($days), 'monthly' => $monthly, 'arrived' => array_sum($hours)];
    }
}
