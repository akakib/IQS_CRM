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
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Sales report: how many orders were confirmed, packed and delivered in the dates (side by side, against
 * the same number of days before), where they came from (channel, returning or new customer), by day
 * (by month past two months), the top items and the categories. Every number opens its orders in a popup
 * (orders()). Print / PDF and Excel give the chosen step's items.
 */
class SalesReportController extends Controller
{
    /** The holds that belong on the Daily packaging sheet: an item of the order is the reason (stock, pre-order), at the desk or at packing. */
    private const STOCK_HOLDS = ['awaiting_stock', 'stock_out', 'item_not_found', 'item_damaged', 'in_godown'];

    public function __construct(private SalesReport $sales) {}

    public function index(Request $request): View
    {
        [$from, $to, $stage] = $this->filters($request);
        if ($request->query('tab') === 'mine') {
            // My list: the products and categories this person keeps an eye on, today, 7 and 30 days, per channel.
            return view('reports.sales-mine', ['stage' => $stage, 'rows' => $this->sales->watch($request->user()->id, $stage)]);
        }
        $start = Carbon::parse($from);
        $days = $start->diffInDays(Carbon::parse($to)) + 1;
        // One day picked: its 24 hours. More days: each day (each month past two months). (owner 2026-12-01)
        $by = $days > 62 ? 'month' : ($from === $to ? 'hour' : 'day');

        // Every hour, day or month in the dates, the empty ones too, oldest first: the bars.
        $found = $this->sales->periods($stage, $from, $to, $by)->keyBy('period');
        $hourName = fn (int $h) => ($h % 12 ?: 12).($h < 12 ? 'am' : 'pm');
        $bars = $by === 'hour' ? collect(range(0, 23))->map(function (int $h) use ($found, $from, $start, $hourName) {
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

        return view('reports.sales', [
            'from' => $from, 'to' => $to, 'stage' => $stage, 'by' => $by,
            'summary' => $this->sales->summary($from, $to),
            'channels' => $this->sales->channels($stage, $from, $to),
            'products' => $this->sales->products($stage, $from, $to),
            'team' => $this->sales->team($stage, $from, $to),
            'bars' => $bars,
        ]);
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

    public function print(Request $request): View
    {
        [$from, $to, $stage] = $this->filters($request);

        return view('reports.sales-print', [
            'from' => $from, 'to' => $to, 'stage' => $stage,
            'summary' => $this->sales->summary($from, $to)[$stage],
            'products' => $this->sales->products($stage, $from, $to),
        ]);
    }

    public function excel(Request $request): BinaryFileResponse
    {
        [$from, $to, $stage] = $this->filters($request);
        $rows = $this->sales->products($stage, $from, $to)->map(fn ($p) => [
            $p->product.($p->variant !== 'Default' ? ' · '.$p->variant : ''), $p->sku, (float) $p->qty,
            $p->grams > 0 ? round($p->grams / 1000, 3) : null, $p->ml > 0 ? round($p->ml / 1000, 3) : null, (float) $p->money,
        ]);
        // Three sheets (owner 2026-11-30): the orders one by one, the team per channel, and the items.
        $statuses = OrderStatus::map();
        $orders = $this->sales->orderRows($stage, $from, $to)->map(fn ($o) => [
            Carbon::parse($o->at)->format('d M Y, g:i A'), $o->order_no, $o->consignment_id ?: '-', $o->ship_name, Order::channelLabel($o->channel), $o->person ?? '-',
            (float) $o->grand_total, (float) $o->cod_amount, __($statuses[$o->status_id]['name'] ?? '-'),
        ]);
        $team = $this->sales->team($stage, $from, $to);
        $teamHead = [__('Person')];
        foreach ($team['channels'] as $c) {
            array_push($teamHead, Order::channelLabel($c).' '.__('orders'), Order::channelLabel($c).' '.__('amount'));
        }
        array_push($teamHead, __('Total orders'), __('Total amount'));
        $teamRow = function (string $name, array $r) use ($team) {
            $row = [$name];
            foreach ($team['channels'] as $c) {
                array_push($row, $r['cells'][$c]['orders'] ?? 0, $r['cells'][$c]['money'] ?? 0);
            }

            return [...$row, $r['orders'], $r['money']];
        };
        $teamRows = [...array_map(fn ($r) => $teamRow($r['name'], $r), $team['rows']), $teamRow(__('Total'), $team['total'])];
        $file = Xlsx::writeSheets([
            [__('Orders'), [__('When'), __('Order'), 'CN', __('Customer'), __('Source'), __('Person'), __('Amount'), 'COD', __('Status now')], $orders, [22, 12, 14, 28, 18, 18, 12, 12, 18]],
            [__('Team'), $teamHead, $teamRows, [22, ...array_fill(0, count($teamHead) - 1, 16)]],
            [__('Items'), [__('Item'), 'SKU', __('Qty'), __('Kg'), __('Litre'), __('Amount')], $rows, [48, 16, 8, 10, 10, 12]],
        ]);

        return response()->download($file, __('Sales :s :f to :t', ['s' => __(SalesReport::STAGES[$stage]), 'f' => $from, 't' => $to]).'.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend();
    }

    /** @return array{0: string, 1: string, 2: string} from, to, step */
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

        return [$from, $to, $stage];
    }
}
