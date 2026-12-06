<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Services\Reports\SalesReport;
use App\Support\ProductSearch;
use App\Support\Xlsx;
use Carbon\CarbonPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Sales report: how many orders were confirmed, packed and delivered in the dates (side by side, against
 * the same number of days before), where they came from (channel, returning or new customer), by day
 * (by month past two months), the top items and the categories. Every number opens its orders in a popup
 * (orders()). The portions are tabs (All sales, Team, By hour, Top items, By category), and Print / PDF and Excel give
 * the open tab for the chosen step, each list closed by totals that match the step's tile.
 */
class SalesReportController extends Controller
{
    /** The holds that belong on the Daily packaging sheet: an item of the order is the reason (stock, pre-order), at the desk or at packing. */
    private const STOCK_HOLDS = ['awaiting_stock', 'stock_out', 'item_not_found', 'item_damaged', 'in_godown'];

    public function __construct(private SalesReport $sales) {}

    public function index(Request $request): View
    {
        [$from, $to, $stage, $tab] = $this->filters($request);
        if ($tab === 'mine') {
            // My list: the products and categories this person keeps an eye on, today, 7 and 30 days, per channel.
            return view('reports.sales-mine', ['stage' => $stage, 'rows' => $this->sales->watch($request->user()->id, $stage)]);
        }
        $by = SalesReport::periodBy($from, $to);
        // Each tab reads only what it shows (owner 2026-12-06: the portions side by side as tabs, each with its own Print / PDF and Excel).
        $products = in_array($tab, ['items', 'categories'], true) ? $this->sales->products($stage, $from, $to) : collect();

        return view('reports.sales', [
            'from' => $from, 'to' => $to, 'stage' => $stage, 'by' => $by, 'tab' => $tab,
            'summary' => $this->sales->summary($from, $to),
            'channels' => $tab === 'all' ? $this->sales->channels($stage, $from, $to) : collect(),
            'products' => $products,
            'closing' => $products->isNotEmpty() ? $this->sales->closing($stage, $from, $to, (float) $products->sum('money')) : null,
            'team' => $tab === 'team' ? $this->sales->team($stage, $from, $to) : ['channels' => [], 'rows' => [], 'total' => ['cells' => [], 'orders' => 0, 'money' => 0.0]],
            'bars' => $tab === 'time' ? $this->bars($stage, $from, $to, $by) : collect(),
        ]);
    }

    /** Every hour, day or month in the dates, the empty ones too, oldest first: the bars. One day picked: its 24 hours (owner 2026-12-01). */
    private function bars(string $stage, string $from, string $to, string $by): Collection
    {
        $start = Carbon::parse($from);
        $found = $this->sales->periods($stage, $from, $to, $by)->keyBy('period');
        $hourName = fn (int $h) => ($h % 12 ?: 12).($h < 12 ? 'am' : 'pm');

        return $by === 'hour' ? collect(range(0, 23))->map(function (int $h) use ($found, $from, $start, $hourName) {
            $key = $from.' '.sprintf('%02d', $h);
            $r = $found[$key] ?? null;

            return ['key' => $key, 'label' => $h % 3 === 0 ? $hourName($h) : '', 'title' => $start->format('d M').', '.$hourName($h).' to '.$hourName(($h + 1) % 24),
                'orders' => $r->orders ?? 0, 'money' => $r->money ?? 0, 'kg' => round(($r->grams ?? 0) / 1000, 2)];
        }) : collect(CarbonPeriod::create($from, $by === 'month' ? '1 month' : '1 day', $by === 'month' ? Carbon::parse($to)->startOfMonth() : $to))
            ->map(function ($d) use ($found, $by) {
                $key = $d->format($by === 'month' ? 'Y-m' : 'Y-m-d');
                $r = $found[$key] ?? null;

                return ['key' => $key, 'label' => $d->format($by === 'month' ? 'M' : 'j'), 'title' => $d->format($by === 'month' ? 'M Y' : 'd M, D'),
                    'orders' => $r->orders ?? 0, 'money' => $r->money ?? 0, 'kg' => round(($r->grams ?? 0) / 1000, 2)]; // weight only: litres are not kilos
            })->values();
    }

    /** My list: products and categories to pick from (?q=), as the search box wants them. */
    public function watchOptions(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q'));
        $like = '%'.$q.'%';
        $cats = DB::table('categories')->when($q !== '', fn ($w) => $w->where('name', 'like', $like))->orderBy('name')->limit(6)->get(['id', 'name']);
        $products = DB::table('products as p')->whereNull('p.deleted_at')->where('p.status', '!=', 'archived')
            ->when($q !== '', fn ($w) => $w->whereIn('p.id', ProductSearch::apply(DB::table('product_variants')->select('product_id'), $q)))
            ->orderBy('p.name')->limit(14)->get(['p.id', 'p.name']);

        return response()->json($cats->map(fn ($c) => ['value' => 'category:'.$c->id, 'label' => $c->name, 'sub' => __('Category')])
            ->concat($products->map(fn ($p) => ['value' => 'product:'.$p->id, 'label' => $p->name, 'sub' => __('Product')]))->values());
    }

    public function watchAdd(Request $request): RedirectResponse
    {
        $data = $request->validate(['item' => ['required', 'regex:/^(product|category):\d+$/']]);
        [$kind, $id] = explode(':', $data['item']);
        abort_unless(DB::table($kind === 'product' ? 'products' : 'categories')->where('id', $id)->exists(), 404);
        DB::table('sales_watch_items')->insertOrIgnore(['user_id' => $request->user()->id, 'kind' => $kind, 'ref_id' => (int) $id, 'created_at' => now()]);

        return back()->with('success', __('Added to My list.'));
    }

    public function watchRemove(Request $request, int $item): RedirectResponse
    {
        DB::table('sales_watch_items')->where('id', $item)->where('user_id', $request->user()->id)->delete(); // only your own list

        return back()->with('success', __('Removed from My list.'));
    }

    /** A popup's orders: one day (or month), one item or one channel at the chosen step. */
    public function orders(Request $request): Response
    {
        [$from, $to, $stage] = $this->filters($request);
        $only = array_filter([
            'day' => preg_match('/^\d{4}-\d{2}(-\d{2}( \d{2})?)?$/', (string) $request->query('day')) ? $request->query('day') : null,
            'item' => (int) $request->query('item') ?: null,
            'product' => (int) $request->query('product') ?: null,
            'channel' => array_key_exists((string) $request->query('channel'), Order::CHANNELS) ? $request->query('channel') : null,
            'all' => $request->boolean('all') ?: null, // a whole step (its card)
        ]);
        abort_if($only === [], 404);
        $list = $this->sales->orders($stage, $from, $to, $only, mb_substr(trim((string) $request->query('q')), 0, 60), max(1, (int) $request->query('page', 1)));

        return response()->view('reports._sales-orders', $list + ['only' => $only, 'canOpen' => $request->user()->can('orders.edit')])->header('X-Pages', (string) $list['pages']);
    }

    /** Print / PDF of the open tab: its rows, closed by totals that are the step's own numbers. */
    public function print(Request $request): View
    {
        [$from, $to, $stage, $tab] = $this->filters($request);
        $tab = $tab === 'mine' ? 'all' : $tab;

        return view('reports.sales-print', [
            'from' => $from, 'to' => $to, 'stage' => $stage, 'tab' => $tab,
            'summary' => $this->sales->summary($from, $to)[$stage],
            'portion' => $this->portion($tab, $stage, $from, $to),
        ]);
    }

    /** Excel of the open tab, the same rows and totals as its Print / PDF. From All sales: every tab, a sheet each (the orders first). */
    public function excel(Request $request): BinaryFileResponse
    {
        [$from, $to, $stage, $tab] = $this->filters($request);
        $tabs = in_array($tab, ['all', 'mine'], true) ? SalesReport::TABS : [$tab];
        $portions = array_map(fn (string $t) => $this->portion($t, $stage, $from, $to), $tabs);
        $file = Xlsx::writeSheets(array_map(fn (array $p) => $this->sheet($p), $portions));
        $name = __('Sales :s :f to :t', ['s' => __(SalesReport::STAGES[$stage]).(count($tabs) === 1 ? ' '.$portions[0]['name'] : ''), 'f' => $from, 't' => $to]);

        return response()->download($file, $name.'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend();
    }

    /**
     * One tab of the Sales report as a table, for Print / PDF and Excel alike (owner 2026-12-06): what the tab shows,
     * row by row, closed by totals that are the step's own numbers, so the bottom of a list is the top of the page to
     * the taka. A column has a label, a type (text, int, num, money, or amount: a [grams, ml] pair, one cell on paper
     * and Kg and Litre in Excel), and may have a width and another label for Excel.
     *
     * @return array{name: string, cols: list<array{label: string, type: string, w: ?int, xl: ?string}>, rows: list<list<mixed>>, foot: list<list<mixed>>, note: ?string}
     */
    private function portion(string $tab, string $stage, string $from, string $to): array
    {
        $col = fn (string $label, string $type = 'text', ?int $w = null, ?string $xl = null) => ['label' => $label, 'type' => $type, 'w' => $w, 'xl' => $xl];
        $moneyCol = $col(__('Money'), 'money', 14, __('Amount'));
        $note = null;

        if ($tab === 'team') {
            $team = $this->sales->team($stage, $from, $to);
            $cols = [$col(__('Person'), 'text', 22)];
            foreach ($team['channels'] as $c) {
                array_push($cols, $col(Order::channelLabel($c).' '.__('orders'), 'int', 16), $col(Order::channelLabel($c).' '.__('amount'), 'money', 16));
            }
            array_push($cols, $col(__('Total orders'), 'int', 16), $col(__('Total amount'), 'money', 16));
            $row = function (string $name, array $r) use ($team) {
                $out = [$name];
                foreach ($team['channels'] as $c) {
                    array_push($out, $r['cells'][$c]['orders'] ?? 0, (float) ($r['cells'][$c]['money'] ?? 0));
                }

                return [...$out, (int) $r['orders'], (float) $r['money']];
            };

            return ['name' => __('Team'), 'cols' => $cols, 'rows' => array_map(fn ($r) => $row($r['name'], $r), $team['rows']), 'foot' => [$row(__('Total'), $team['total'])], 'note' => $note];
        }

        if ($tab === 'time') {
            $by = SalesReport::periodBy($from, $to);
            $hour = fn (int $h) => ($h % 12 ?: 12).($h < 12 ? 'am' : 'pm');
            $label = fn (string $p) => match ($by) {
                'hour' => $hour((int) substr($p, 11, 2)).' '.__('to').' '.$hour(((int) substr($p, 11, 2) + 1) % 24),
                'month' => Carbon::parse($p.'-01')->format('M Y'),
                default => Carbon::parse($p)->format('d M Y, D'),
            };
            $periods = $this->sales->periods($stage, $from, $to, $by)->sortBy('period')->values();

            return ['name' => ['hour' => __('By hour'), 'month' => __('By month')][$by] ?? __('By day'),
                'cols' => [$col(['hour' => __('Hour'), 'month' => __('Month')][$by] ?? __('Day'), 'text', 22), $col(__('Orders'), 'int', 10), $moneyCol, $col(__('Amount'), 'amount')],
                'rows' => $periods->map(fn ($r) => [$label($r->period), (int) $r->orders, (float) $r->money, [(float) $r->grams, (float) $r->ml]])->all(),
                'foot' => [[__('Total'), (int) $periods->sum('orders'), round((float) $periods->sum('money'), 2), [(float) $periods->sum('grams'), (float) $periods->sum('ml')]]], 'note' => $note];
        }

        if (in_array($tab, ['items', 'categories'], true)) {
            $products = $this->sales->products($stage, $from, $to);
            $close = $this->sales->closing($stage, $from, $to, (float) $products->sum('money'));
            $weight = [(float) $products->sum('grams'), (float) $products->sum('ml')];
            // The closing lines: what the list adds up to, then what takes it to the money of its orders.
            $lines = array_filter([
                [__('Items'), $close['items'], true],
                $close['delivery'] != 0 ? [__('Delivery charge'), $close['delivery'], false] : null,
                $close['discount'] != 0 ? [__('Discount'), -$close['discount'], false] : null,
                abs($close['other']) >= 0.005 ? [__('Other lines and adjustments'), $close['other'], false] : null,
                [trans_choice('Total of the :n order|Total of the :n orders', $close['orders'], ['n' => number_format($close['orders'])]), $close['total'], false],
            ]);
            if ($tab === 'items') {
                return ['name' => __('Items'),
                    'cols' => [$col(__('Item'), 'text', 48), $col('SKU', 'text', 16), $col(__('Qty'), 'num', 8), $col(__('Amount'), 'amount'), $moneyCol],
                    'rows' => $products->map(fn ($p) => [$p->product.($p->variant !== 'Default' ? ' · '.$p->variant : ''), $p->sku, (float) $p->qty, [(float) $p->grams, (float) $p->ml], (float) $p->money])->all(),
                    'foot' => array_values(array_map(fn ($l) => [$l[0], '', $l[2] ? (float) $products->sum('qty') : '', $l[2] ? $weight : null, $l[1]], $lines)), 'note' => $note];
            }
            $cats = $this->sales->categories($products);
            $all = (float) $cats->sum('money');

            return ['name' => __('Categories'),
                'cols' => [$col(__('Category'), 'text', 30), $col(__('Amount'), 'amount'), $col(__('Pieces (no size set)'), 'num', 18), $moneyCol, $col(__('Share'), 'text', 10)],
                'rows' => $cats->map(fn ($c) => [$c['name'], [$c['grams'], $c['ml']], $c['pcs'] > 0 ? $c['pcs'] : '', $c['money'], $all > 0 ? (int) round($c['money'] / $all * 100).'%' : '-'])->all(),
                'foot' => array_values(array_map(fn ($l) => [$l[0], $l[2] ? $weight : null, $l[2] && $cats->sum('pcs') > 0 ? (float) $cats->sum('pcs') : '', $l[1], ''], $lines)), 'note' => $note];
        }

        // All sales: the orders of the step, one a row (who: packed by the packer, else whoever confirmed).
        $statuses = OrderStatus::map();
        $limit = 100000;
        $orders = $this->sales->orderRows($stage, $from, $to, $limit);
        if ($orders->count() >= $limit) {
            $note = __('Only the first :n orders are listed, and the total below is theirs. Pick fewer days for the rest.', ['n' => number_format($limit)]);
        }

        return ['name' => __('Orders'),
            'cols' => [$col(__('When'), 'text', 22), $col(__('Order'), 'text', 12), $col('CN', 'text', 14), $col(__('Customer'), 'text', 28), $col(__('Source'), 'text', 18), $col(__('Person'), 'text', 18),
                $col(__('Money'), 'money', 12, __('Amount')), $col('COD', 'money', 12), $col(__('Status now'), 'text', 18)],
            'rows' => $orders->map(fn ($o) => [Carbon::parse($o->at)->format('d M Y, g:i A'), $o->order_no, $o->consignment_id ?: '-', $o->ship_name, Order::channelLabel($o->channel), $o->person ?? '-',
                (float) $o->grand_total, (float) $o->cod_amount, __($statuses[$o->status_id]['name'] ?? '-')])->all(),
            'foot' => [[__('Total'), trans_choice(':n order|:n orders', $orders->count(), ['n' => number_format($orders->count())]), '', '', '', '', round((float) $orders->sum('grand_total'), 2), round((float) $orders->sum('cod_amount'), 2), '']],
            'note' => $note];
    }

    /** A portion as an Excel sheet: [name, headings, rows with the totals last, widths]. */
    private function sheet(array $p): array
    {
        $head = [];
        $widths = [];
        foreach ($p['cols'] as $c) {
            if ($c['type'] === 'amount') {
                array_push($head, __('Kg'), __('Litre'));
                array_push($widths, 10, 10);

                continue;
            }
            $head[] = $c['xl'] ?? $c['label'];
            $widths[] = $c['w'] ?? ($c['type'] === 'text' ? 22 : 12);
        }
        $flat = function (array $row) use ($p) {
            $out = [];
            foreach ($row as $i => $v) {
                if ($p['cols'][$i]['type'] === 'amount') {
                    array_push($out, ($v[0] ?? 0) > 0 ? round($v[0] / 1000, 3) : null, ($v[1] ?? 0) > 0 ? round($v[1] / 1000, 3) : null);
                } else {
                    $out[] = $v === '' ? null : $v;
                }
            }

            return $out;
        };

        return [$p['name'], $head, [...array_map($flat, $p['rows']), ...array_map($flat, $p['foot'])], $widths];
    }

    /** @return array{0: string, 1: string, 2: string, 3: string} from, to, step, tab */
    /**
     * The daily sales sheet (owner 2026-12-01, from the sheet the moderators used to send): the orders booked with
     * the courier that day, one line each with source, customer, CN, amount, delivery charge and what is left after
     * it, a note for money paid in advance, the totals; then the orders on hold now. For one person or everyone.
     * A page to print or save as PDF, the same way as every list here. No business name on it (owner's rule).
     */
    /**
     * The daily packaging sheet (owner 2026-12-06; it was the Daily sales sheet): every parcel packed on the day, each with the day its order was placed,
     * whenever the order came in (orders of last night packed today are today's). Who took the parcels is the
     * Handover's job, not this sheet's. The day is the shop day (to 6 the next morning, SalesReport::shopDay).
     * An exchange parcel is on it, but the pieces paid by the exchange credit are not counted in the money.
     * Below: what waits to be packed now, and the orders on hold because of an item (stock, pre-order; no other
     * hold), each naming the item: the pieces the packer reported, else the order's items that are out of stock or
     * pre-order now, else the note written with the hold.
     */
    public function dailySheet(Request $request): View
    {
        $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('day')) ? Carbon::parse($request->query('day'))->startOfDay() : SalesReport::shopDay();
        $person = (int) $request->query('person') ?: null;
        $window = [$day->copy()->addHours(SalesReport::HANDOVER_DAY_ENDS), $day->copy()->addDay()->addHours(SalesReport::HANDOVER_DAY_ENDS)->subSecond()];
        $off = [OrderStatus::idFor('cancelled') => __('Cancelled now'), OrderStatus::idFor('hold') => __('On hold now')];
        $who = 'COALESCE(o.confirmed_by, o.moderator_id)';
        $rows = DB::table('orders as o')->leftJoin('shipments as s', 's.id', '=', 'o.active_shipment_id')->leftJoin('users as u', 'u.id', '=', DB::raw($who))
            ->whereBetween('o.packed_at', $window)->when($person, fn ($q) => $q->whereRaw($who.' = ?', [$person]))
            ->orderBy('o.packed_at')->orderBy('o.id')
            ->select(['o.id', 'o.order_no', 'o.created_at as placed_at', 'o.channel', 'o.ship_name', 's.consignment_id', 'o.grand_total', 'o.delivery_charge', 'o.advance_verified', 'o.status_id', 'u.name as person'])
            // An exchange parcel (AfterSaleService): the pieces are paid by the exchange credit, which is not new money.
            ->selectSub(DB::table('order_payments as xp')->join('payment_methods as xm', 'xm.id', '=', 'xp.method_id')->whereColumn('xp.order_id', 'o.id')
                ->where('xm.system_key', 'exchange')->where('xp.status', 'verified')->selectRaw('COALESCE(SUM(xp.amount), 0)'), 'exchange_credit')
            ->selectSub(DB::table('orders as xo')->whereColumn('xo.id', 'o.exchange_of_id')->select('xo.order_no'), 'exchange_of')
            ->get()
            ->map(function ($o) use ($off) {
                // The sheet counts new money only: the credit comes off the amount and off what was paid before.
                $credit = min((float) $o->exchange_credit, (float) $o->grand_total);
                $o->grand_total = (float) $o->grand_total - $credit;
                $o->advance_verified = max(0, (float) $o->advance_verified - $credit);
                $total = (float) $o->grand_total;
                $advance = (float) $o->advance_verified;
                // Cancelled or put on hold since it was packed: shown, not counted.
                $o->cancelled = isset($off[(int) $o->status_id]);
                $o->after = $total - (float) $o->delivery_charge;
                // What was paid before delivery, in plain words.
                $o->note = match (true) {
                    $o->cancelled => $off[(int) $o->status_id],
                    $credit > 0 || $o->exchange_of => __('Exchange for :no', ['no' => $o->exchange_of ?? '-']).($credit > 0 ? ': '.__('pieces of ৳:a not counted', ['a' => number_format($credit)]) : ''),
                    $advance <= 0 => '',
                    $advance >= $total - 0.5 => __('Full amount paid in advance'),
                    abs($advance - (float) $o->delivery_charge) < 1 => __('Delivery charge paid in advance'),
                    default => __('৳:a paid in advance', ['a' => number_format($advance)]),
                };

                return $o;
            });
        $counted = $rows->where('cancelled', false);

        // Confirmed and waiting to be packed now: tomorrow's work, whatever day this sheet is of.
        $toPack = DB::table('orders as o')->whereIn('o.status_id', OrderStatus::idsFor(['confirmed', 'ready_for_packaging']) ?: [0])
            ->when($person, fn ($q) => $q->whereRaw($who.' = ?', [$person]))->selectRaw('COUNT(*) as n, COALESCE(SUM(o.grand_total), 0) as money')->first();

        $hold = DB::table('orders as o')->leftJoin('shipments as s', 's.id', '=', 'o.active_shipment_id')
            ->join('status_reasons as r', 'r.id', '=', 'o.hold_reason_id')->leftJoin('users as u', 'u.id', '=', 'o.moderator_id')
            ->where('o.status_id', OrderStatus::idFor('hold'))->whereIn('r.system_key', self::STOCK_HOLDS)
            ->when($person, fn ($q) => $q->where('o.moderator_id', $person))
            ->orderBy('o.id')->get(['o.id', 'o.order_no', 'o.created_at as placed_at', 'o.channel', 'o.ship_name', 's.consignment_id', 'o.grand_total', 'o.delivery_charge', 'r.label_en as reason', 'o.hold_note', 'u.name as person']);
        // Which item holds each order (owner 2026-12-06): two queries for the whole list.
        $reported = $hold->isEmpty() ? collect() : DB::table('stock_issue_reports as x')->join('product_variants as v', 'v.id', '=', 'x.variant_id')->join('products as p', 'p.id', '=', 'v.product_id')
            ->leftJoin('order_items as i', fn ($j) => $j->on('i.order_id', '=', 'x.order_id')->on('i.variant_id', '=', 'x.variant_id'))
            ->whereIn('x.order_id', $hold->pluck('id'))->whereNotIn('x.status', ['brought', 'dismissed'])->orderBy('x.id')
            // Of this hold only: a piece reported on an earlier hold of the order is not why it waits now.
            ->whereRaw('x.created_at >= COALESCE((SELECT MAX(e.created_at) FROM order_events e WHERE e.order_id = x.order_id AND e.to_status_id = ?), x.created_at)', [OrderStatus::idFor('hold')])
            ->get(['x.order_id', DB::raw('COALESCE(i.name_snapshot, p.name) as item')])->groupBy('order_id');
        $short = $hold->isEmpty() ? collect() : DB::table('order_items as i')->join('product_variants as v', 'v.id', '=', 'i.variant_id')
            ->whereIn('i.order_id', $hold->pluck('id'))->whereIn('v.availability_status', ['out_of_stock', 'backorder'])->orderBy('i.id')
            ->get(['i.order_id', 'i.name_snapshot as item'])->groupBy('order_id');
        $hold->each(function ($o) use ($reported, $short) {
            $items = ($reported[$o->id] ?? $short[$o->id] ?? collect())->pluck('item')->unique()->join(', ');
            // The note the system wrote when it held the order only repeats the item: left out when the item is named.
            $note = $items !== '' && preg_match('/^(Out of stock:|Pre-order:|Item went out of stock|Item became pre-order)/', (string) $o->hold_note) ? '' : (string) $o->hold_note;
            $o->why = ($o->reason ? __($o->reason) : '-').($items !== '' ? ': '.$items : '').($note !== '' ? ' · '.$note : '');
        });

        return view('reports.daily-sheet', [
            'day' => $day, 'rows' => $rows, 'hold' => $hold, 'toPack' => $toPack, 'isToday' => $day->equalTo(SalesReport::shopDay()),
            'person' => $person ? DB::table('users')->where('id', $person)->value('name') : null,
            'totals' => ['orders' => $counted->count(), 'amount' => $counted->sum('grand_total'), 'delivery' => $counted->sum('delivery_charge'), 'after' => $counted->sum('after'),
                'advance' => $counted->sum('advance_verified'), 'cod' => $counted->sum('grand_total') - $counted->sum('advance_verified')],
            'bySource' => $counted->groupBy('channel')->map(fn ($g) => ['n' => $g->count(), 'amount' => $g->sum('grand_total')])->sortByDesc('n'),
            'people' => DB::table('users')->where('is_active', true)->orderBy('name')->pluck('name', 'id'),
        ]);
    }

    private function filters(Request $request): array
    {
        $valid = fn ($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
        $from = $valid($request->query('from')) ? $request->query('from') : today()->toDateString();
        $to = $valid($request->query('to')) ? $request->query('to') : today()->toDateString();
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        $stage = array_key_exists((string) $request->query('stage'), SalesReport::STAGES) ? $request->query('stage') : 'confirmed';
        $tab = in_array($request->query('tab'), [...SalesReport::TABS, 'mine'], true) ? $request->query('tab') : 'all';

        return [$from, $to, $stage, $tab];
    }
}
