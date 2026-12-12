<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\StatusReason;
use App\Services\Packaging\ReturnService;
use App\Support\Lists\ListState;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Returns: parcels the courier sent back. Scan one (label, CN or order no),
 * mark each item Good / Damaged / Not in the parcel, Save. To receive lists
 * what is still on its way back (red after the setting's days); Received
 * lists what came back and how.
 */
class ReturnController extends Controller
{
    public function __construct(private ReturnService $returns) {}

    public function index(Request $request): View
    {
        $list = ListState::from($request, ['id'], ['tab' => ['waiting', 'received'], 'from' => 'date', 'to' => 'date'], 'desc');
        $tab = $list->filter('tab') ?? 'waiting';
        $q = trim($list->search);
        $digits = Phone::searchPrefix($q);
        $states = OrderStatus::idsFor(ReturnService::STATES);

        $base = DB::table('orders as o')->whereIn('o.status_id', $states)
            // Order no, phone, or the courier's CN (the list finds a parcel whose own label is gone).
            ->when($q !== '', fn ($w) => $w->where(fn ($s) => Phone::orWhereOrder($s->where('o.order_no', strtoupper($q)), $digits)
                ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('shipments as sc')->whereColumn('sc.order_id', 'o.id')->where('sc.consignment_id', preg_replace('/\D+/', '', $q) ?: '-'))));
        // When it came back: the courier's last move to Returned or Partial delivered (owner 2026-12-12: "how many came back today").
        $returnedSql = '(SELECT MAX(e.created_at) FROM order_events e WHERE e.order_id = o.id AND e.to_status_id IN ('.implode(',', array_fill(0, count($states), '?')).'))';
        $from = $list->filter('from');
        $to = $list->filter('to');
        $dated = fn ($w) => $w->when($from, fn ($x) => $x->whereRaw($returnedSql.' >= ?', [...$states, $from.' 00:00:00']))
            ->when($to, fn ($x) => $x->whereRaw($returnedSql.' <= ?', [...$states, $to.' 23:59:59']));
        $rows = (clone $base)->when($tab === 'waiting', fn ($w) => $w->whereNull('o.return_received_at'), fn ($w) => $w->whereNotNull('o.return_received_at'))->tap($dated)
            ->leftJoin('users as u', 'u.id', '=', 'o.return_received_by')->leftJoin('shipments as s', 's.id', '=', 'o.active_shipment_id')
            ->select(['o.id', 'o.order_no', 'o.ship_name', 'o.ship_phone', 'o.status_id', 'o.grand_total', 'o.return_received_at', 'u.name as receiver', 's.consignment_id'])
            ->selectRaw($returnedSql.' as returned_at', $states)
            // To receive: the newest return first, under a heading per day; Received: the last one taken in first.
            ->when($tab === 'waiting', fn ($w) => $w->orderByRaw('returned_at IS NULL')->orderByDesc('returned_at'), fn ($w) => $w->orderByDesc('o.return_received_at'))
            ->orderByDesc('o.id')
            ->paginate($list->perPage)->withQueryString();
        // How many came back each day (the whole list, not just this page), for the day headings.
        $perDay = $tab === 'waiting' ? DB::query()->fromSub((clone $base)->whereNull('o.return_received_at')->tap($dated)->selectRaw($returnedSql.' as at', $states), 't')
            ->selectRaw('DATE(at) as d, COUNT(*) as n')->groupBy('d')->pluck('n', 'd') : collect();
        $received = $tab === 'received' ? DB::table('return_items')->whereIn('order_id', $rows->pluck('id'))->groupBy('order_id', 'condition')
            ->selectRaw('order_id, `condition` as c, SUM(qty) as n')->get()->groupBy('order_id') : collect();

        // The reason each one came back with (from the courier: "not set yet" until someone sets it).
        $reasonOf = DB::table('order_events')->whereIn('order_id', $rows->pluck('id'))->whereIn('to_status_id', $states)
            ->orderBy('id')->pluck('reason_id', 'order_id');

        return view('returns.index', [
            'list' => $list, 'tab' => $tab, 'rows' => $rows, 'perDay' => $perDay, 'received' => $received, 'reasonOf' => $reasonOf,
            'reasons' => StatusReason::where('reason_type', 'return')->where('is_active', true)->where('system_key', '!=', 'unclassified')
                ->orderBy('sort_order')->pluck('label_en', 'id')->map(fn ($l) => __($l))->all(),
            'unclassified' => (int) DB::table('status_reasons')->where('reason_type', 'return')->where('system_key', 'unclassified')->value('id'),
            'waitingCount' => (clone $base)->whereNull('o.return_received_at')->count(),
            'alertDays' => (int) settings('returns.alert_days'), 'statuses' => OrderStatus::map(),
        ]);
    }

    /** A scan: the returned parcel and its items, ready to mark. */
    public function find(Request $request): JsonResponse
    {
        $order = $this->returns->find((string) $request->input('code'));
        if (! $order) {
            return response()->json(['ok' => false, 'level' => 'red', 'message' => __('No order with this label, CN or number.')]);
        }
        $key = OrderStatus::map()[$order->status_id]['key'];
        if (! in_array($key, ReturnService::STATES, true)) {
            return response()->json(['ok' => false, 'level' => 'red', 'message' => __(':no is :s, not a return. Do not take it in.', ['no' => $order->order_no, 's' => __(OrderStatus::map()[$order->status_id]['name'])])]);
        }
        if ($order->return_received_at) {
            return response()->json(['ok' => false, 'level' => 'orange', 'message' => __(':no was already received on :d.', ['no' => $order->order_no, 'd' => $order->return_received_at->format('d M')])]);
        }

        return response()->json(['ok' => true, 'level' => 'ok', 'message' => __(':no: mark each item.', ['no' => $order->order_no]), 'order' => [
            'id' => $order->id, 'order_no' => $order->order_no, 'customer' => $order->ship_name, 'partial' => $key === 'partial_delivered',
            'status' => __(OrderStatus::map()[$order->status_id]['name']), 'cn' => DB::table('shipments')->where('id', $order->active_shipment_id)->value('consignment_id'),
            // The pack each one was sold in ("1 kg"): the amounts are typed in that unit.
            'items' => DB::table('order_items as i')->leftJoin('product_variants as v', 'v.id', '=', 'i.variant_id')->leftJoin('products as p', 'p.id', '=', 'v.product_id')->where('i.order_id', $order->id)
                ->get(['i.id', 'i.name_snapshot', 'i.qty', 'i.unit', 'v.name as pack', 'p.image_url'])
                ->map(fn ($i) => ['id' => $i->id, 'name' => $i->name_snapshot, 'qty' => (float) $i->qty, 'unit' => $i->unit, 'image' => $i->image_url,
                    'pack' => $i->pack && ! in_array(strtolower($i->pack), ['default', ''], true) && ! str_contains($i->name_snapshot, $i->pack) ? $i->pack : null])->values(),
        ]]);
    }

    /**
     * Many parcels taken in at once, every item Good (back on the shelf). Only fully returned ones: a partly
     * delivered parcel needs each item marked (what the customer kept), so it stays one by one. One that has
     * something damaged or missing is scanned by itself too.
     */
    public function receiveMany(Request $request): RedirectResponse
    {
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:100'], 'ids.*' => ['integer']]);
        $returned = OrderStatus::idsFor(['returned']);
        $done = 0;
        foreach (Order::whereIn('id', $data['ids'])->whereIn('status_id', $returned)->whereNull('return_received_at')->orderBy('id')->get() as $order) {
            $lines = DB::table('order_items')->where('order_id', $order->id)->pluck('id')->mapWithKeys(fn ($id) => [$id => 'good'])->all();
            try {
                $this->returns->receive($order, $lines, $request->user());
                $done++;
            } catch (ValidationException) {
                // Received by someone else in the meantime: skipped, the count says so.
            }
        }
        $skipped = count($data['ids']) - $done;

        return back()->with($done ? 'success' : 'error', trans_choice(':n parcel received, every item good.|:n parcels received, every item good.', $done, ['n' => $done])
            .($skipped ? ' '.trans_choice(':n was left as it is.|:n were left as they are.', $skipped, ['n' => $skipped]) : ''));
    }

    public function receive(Request $request, Order $order): JsonResponse
    {
        $states = implode(',', array_keys(ReturnService::CONDITIONS));
        $data = $request->validate(['items' => ['required', 'array']]);
        foreach ($data['items'] as $line) {
            $ok = is_array($line)
                ? collect($line)->every(fn ($q, $state) => in_array($state, array_keys(ReturnService::CONDITIONS), true) && is_numeric($q) && $q >= 0)
                : in_array($line, explode(',', $states), true);
            abort_unless($ok, 422);
        }
        $count = $this->returns->receive($order, $data['items'], $request->user());
        $n = fn (float $v) => $v + 0;

        return response()->json(['ok' => true, 'message' => __(':no received: :g good, :d damaged, :m not in the parcel.', [
            'no' => $order->order_no, 'g' => $n($count['good']), 'd' => $n($count['damaged']), 'm' => $n($count['missing']),
        ]).($count['kept'] ? ' '.__(':k kept by the customer.', ['k' => $n($count['kept'])]) : '')]);
    }
}
