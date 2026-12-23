<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Services\Courier\OwnDelivery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Own delivery (owner 2026-12-23): the orders our own rider takes, not Steadfast. One page, four tabs in the order
 * the work happens: Not packed yet, To give (packed), With the rider, Finished (with the cash each one brought).
 * Everything here needs orders.own_delivery: managers for every order, moderators for the orders they hold (owner 2026-12-23).
 */
class OwnDeliveryController extends Controller
{
    public const TABS = ['waiting', 'ready', 'out', 'done'];

    public function index(Request $request): View
    {
        $s = fn (array $keys) => OrderStatus::idsFor($keys) ?: [0];
        // A moderator: only the orders they hold, as on every other page. A manager: all of them.
        $mine = $request->user()->permissionScope('orders.view') === 'all' ? null : $request->user()->id;
        $base = fn () => DB::table('orders as o')->leftJoin('shipments as sh', 'sh.id', '=', 'o.active_shipment_id')->where('o.delivery_by', OwnDelivery::COURIER)
            ->when($mine, fn ($q) => $q->where('o.moderator_id', $mine));
        $where = [
            'waiting' => fn ($q) => $q->whereIn('o.status_id', $s(['new', 'record_verified', 'no_answer', 'hold', 'confirmed', 'ready_for_packaging'])),
            'ready' => fn ($q) => $q->whereIn('o.status_id', $s(['packed', 'ready_for_pickup'])),
            'out' => fn ($q) => $q->whereIn('o.status_id', $s(['handed_over', 'in_transit']))->where('sh.courier', OwnDelivery::COURIER)->whereNull('sh.final_at'),
            // Finished in the last 30 days: delivered, partly delivered or returned by our own rider.
            'done' => fn ($q) => $q->where('sh.courier', OwnDelivery::COURIER)->where('sh.final_at', '>=', now()->subDays(30)),
        ];
        // One query for the four tab counts.
        $counts = $base()->selectRaw(collect([
            'waiting' => 'o.status_id IN ('.implode(',', $s(['new', 'record_verified', 'no_answer', 'hold', 'confirmed', 'ready_for_packaging'])).')',
            'ready' => 'o.status_id IN ('.implode(',', $s(['packed', 'ready_for_pickup'])).')',
            'out' => 'o.status_id IN ('.implode(',', $s(['handed_over', 'in_transit'])).") AND sh.courier = 'own' AND sh.final_at IS NULL",
        // n_ before each name: "out" alone is a reserved word in MySQL.
        ])->map(fn ($sql, $k) => "COALESCE(SUM(CASE WHEN $sql THEN 1 ELSE 0 END), 0) as n_$k")->implode(', '))->first();

        $tab = $request->query('tab');
        if (! in_array($tab, self::TABS, true)) {
            $tab = $counts->n_out ? 'out' : ($counts->n_ready ? 'ready' : ($counts->n_waiting ? 'waiting' : 'out'));
        }
        $rows = $where[$tab]($base())
            ->leftJoin('users as u', 'u.id', '=', 'sh.own_done_by')
            ->orderByDesc($tab === 'done' ? 'sh.final_at' : 'o.id')
            ->select(['o.id', 'o.order_no', 'o.status_id', 'o.ship_name', 'o.ship_phone', 'o.ship_address', 'o.ship_thana', 'o.ship_district', 'o.cod_amount', 'o.grand_total', 'o.advance_verified',
                'sh.own_rider_name', 'sh.own_rider_phone', 'sh.own_given_at', 'sh.final_at', 'sh.collected_amount', 'sh.delivery_charge as rider_cost', 'sh.courier_status', 'u.name as done_by'])
            ->selectRaw('(SELECT COUNT(*) FROM order_items i WHERE i.order_id = o.id) as items')
            ->paginate(30)->withQueryString();

        return view('own-delivery.index', [
            'tab' => $tab, 'counts' => $counts, 'rows' => $rows, 'statuses' => OrderStatus::map(),
            'riders' => $tab === 'ready' ? DB::table('riders')->orderByDesc('last_used_at')->orderBy('name')->limit(100)->get(['name', 'phone'])->map(fn ($r) => ['name' => $r->name, 'phone' => (string) $r->phone])->values() : collect(),
            'reasons' => $tab === 'out' ? DB::table('status_reasons')->where('reason_type', 'return')->where('is_active', true)->where(fn ($q) => $q->whereNull('system_key')->orWhere('system_key', '!=', 'unclassified'))->orderBy('sort_order')->pluck('label_en', 'id')->map(fn ($l) => __($l))->all() : [],
            // What the finished ones listed brought in (the whole 30 days, not only this page).
            'total' => $tab === 'done' ? $where['done']($base())->selectRaw('COUNT(*) as n, COALESCE(SUM(sh.collected_amount), 0) as cash, COALESCE(SUM(sh.delivery_charge), 0) as cost')->first() : null,
        ]);
    }

    /** Packed parcels go to a rider. */
    public function give(Request $request, OwnDelivery $own): RedirectResponse
    {
        $data = $request->validate([
            'order_ids' => ['required', 'array', 'min:1', 'max:100'], 'order_ids.*' => ['integer'],
            'rider_name' => ['required', 'string', 'max:100'], 'rider_phone' => ['nullable', 'string', 'max:20'],
        ], ['order_ids.required' => __('Tick at least one parcel.'), 'rider_name.required' => __('Type the rider\'s name.')]);
        $r = $own->give($data['order_ids'], $data['rider_name'], $data['rider_phone'] ?? null, $request->user());

        return redirect()->route('own-delivery.index', ['tab' => $r['done'] ? 'out' : 'ready'])
            ->with($r['done'] ? 'success' : 'error', trans_choice('{0} Nothing was given.|{1} :count parcel given to :r.|[2,*] :count parcels given to :r.', $r['done'], ['count' => $r['done'], 'r' => trim($data['rider_name'])]))
            ->with('refused', $r['refused']);
    }

    /** The rider is back: delivered, partly delivered or returned. */
    public function finish(Order $order, Request $request, OwnDelivery $own): RedirectResponse
    {
        $data = $request->validate([
            'outcome' => ['required', Rule::in(array_keys(OwnDelivery::OUTCOMES))],
            'cash' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'rider_cost' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'reason_id' => ['nullable', 'integer'],
            'note' => ['nullable', 'string', 'max:255'],
        ], ['outcome.required' => __('Choose what happened: Delivered, Partly delivered or Returned.')]);
        abort_unless($own->mayTouch($order, $request->user()), 403, __('This order is not yours.'));
        $own->finish($order, $data['outcome'], isset($data['cash']) ? (float) $data['cash'] : null, isset($data['rider_cost']) ? (float) $data['rider_cost'] : null,
            isset($data['reason_id']) ? (int) $data['reason_id'] : null, $data['note'] ?? null, $request->user());

        return redirect()->route('own-delivery.index', ['tab' => 'out'])->with('success', match ($data['outcome']) {
            'returned' => __(':no marked Returned. Receive the pieces on Returns.', ['no' => $order->order_no]),
            'partial_delivered' => __(':no marked Partly delivered with ৳:c. Receive the pieces that came back on Returns.', ['no' => $order->order_no, 'c' => number_format((float) $data['cash'])]),
            default => __(':no marked Delivered with ৳:c.', ['no' => $order->order_no, 'c' => number_format((float) $data['cash'])]),
        });
    }

    /** Delivered pressed by mistake. */
    public function undo(Order $order, Request $request, OwnDelivery $own): RedirectResponse
    {
        abort_unless($own->mayTouch($order, $request->user()), 403, __('This order is not yours.'));
        $own->undo($order, $request->user());

        return redirect()->route('own-delivery.index', ['tab' => 'out'])->with('success', __(':no is with the rider again. Its cash was taken off.', ['no' => $order->order_no]));
    }

    /** On the order page: our own rider or the courier, before the order has a parcel. */
    public function choose(Order $order, Request $request, OwnDelivery $own): RedirectResponse
    {
        $data = $request->validate(['delivery_by' => ['required', Rule::in(array_keys(OwnDelivery::choices()))]]);
        abort_unless($own->mayTouch($order, $request->user()), 403, __('This order is not yours.'));
        $booked = (bool) $order->active_shipment_id;
        $own->choose($order, $data['delivery_by'], $request->user());

        return back()->with('success', match (true) {
            $data['delivery_by'] === OwnDelivery::COURIER && $booked => __(':no is an Own delivery now, with a new label. Delete its old parcel in the courier panel, then press "Deleted" on the order.', ['no' => $order->order_no]),
            $data['delivery_by'] === OwnDelivery::COURIER => __('Own delivery: our own rider takes :no. Nothing will be booked at the courier.', ['no' => $order->order_no]),
            $booked => __(':no is booked at the courier now, with a new label.', ['no' => $order->order_no]),
            default => __(':no goes with the courier again.', ['no' => $order->order_no]),
        });
    }
}
