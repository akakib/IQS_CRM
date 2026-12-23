<?php

namespace App\Services\Courier;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\User;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderStateMachine;
use App\Services\Packaging\ScanService;
use App\Services\Reports\SalesReport;
use App\Support\Phone;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Own delivery (owner 2026-12-23): an order our own rider takes to the customer, not Steadfast.
 *
 * The order says so itself (orders.delivery_by = own). On Confirmed, BookingService gives it a parcel of its own
 * (shipments.courier = own, number OWN-<order no>) without sending anything to the courier, so the label, packaging,
 * stock, Returns, the Sales report and the profit all read it like any other parcel. What the courier does for a
 * Steadfast parcel, a person does here, on the Own delivery page:
 *   give()    packed parcels go to a rider by name (a finished handover of its own: the slip to sign is on Handover)
 *   finish()  the rider is back: Delivered or Partly delivered with the cash he brought, or Returned with its reason
 *   undo()    Delivered pressed by mistake: on its way again, the cash taken off
 * The cash is in our hands the moment it is typed: it never waits in "Steadfast will pay" and no COD fee is counted.
 */
class OwnDelivery
{
    public const COURIER = 'own';

    public const PREFIX = 'OWN-';

    public const OUTCOMES = ['delivered' => 'Delivered', 'partial_delivered' => 'Partly delivered', 'returned' => 'Returned'];

    public function __construct(private OrderStateMachine $machine, private OrderService $orders) {}

    /**
     * Whose orders: a manager (sees every order) any order; a moderator only the orders they hold, as everywhere else
     * (owner 2026-12-23: moderators and managers use Own delivery).
     */
    public function mayTouch(Order $order, User $user): bool
    {
        return $user->can('orders.own_delivery') && ($user->permissionScope('orders.view') === 'all' || (int) $order->moderator_id === (int) $user->id);
    }

    /** The order's parcel now, when it is an own delivery parcel. */
    public function parcel(Order $order): ?object
    {
        $s = $order->active_shipment_id ? DB::table('shipments')->where('id', $order->active_shipment_id)->first() : null;

        return $s && $s->courier === self::COURIER ? $s : null;
    }

    /** Why who delivers cannot be changed now (null: it can). Only before the order has a parcel. */
    public function changeRefusal(Order $order): ?string
    {
        $status = OrderStatus::map()[$order->status_id];

        return match (true) {
            (bool) $order->active_shipment_id => $this->parcel($order)
                ? __('This order already has its own delivery parcel. Take the booking back first, then change it.')
                : __('This order is already booked at the courier. Take the booking back first (and delete it at the courier), then change it.'),
            $order->booking_state === 'queued' || $order->booking_claim => __('The courier is being booked right now. Try again in a few seconds.'),
            $status['key'] === 'cancelled' || $status['final'] => __('This order is :s: who delivers it cannot be changed.', ['s' => $status['name']]),
            (bool) $order->taken_back_at => __('The old parcel still stands at the courier: delete it there and press "Deleted" first.'),
            default => null,
        };
    }

    /** Who delivers: our own rider or the courier. Refused once the order has a parcel. */
    public function choose(Order $order, string $deliveryBy, User $by): void
    {
        DB::transaction(function () use ($order, $deliveryBy, $by) {
            $fresh = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($fresh->delivery_by === $deliveryBy) {
                return;
            }
            if ($why = $this->changeRefusal($fresh)) {
                throw ValidationException::withMessages(['delivery_by' => $why]);
            }
            $fresh->forceFill(['delivery_by' => $deliveryBy])->save();
            $this->orders->note($fresh, 'courier', $deliveryBy === self::COURIER
                ? __('Delivery changed to Own delivery (our own rider, nothing booked at the courier) by :n.', ['n' => $by->name])
                : __('Delivery changed to the courier by :n.', ['n' => $by->name]), $by);
        });
    }

    /**
     * Packed parcels go to a rider. One finished handover of its own (courier "own"), so each parcel passes the same
     * checks as a handover by hand (label, repack, edited order) and the slip can be printed for the rider to sign.
     *
     * @param  list<int>  $orderIds
     * @return array{done: int, refused: list<string>, session: ?int}
     */
    public function give(array $orderIds, string $riderName, ?string $riderPhone, User $by): array
    {
        $riderName = trim($riderName);
        $riderPhone = Phone::normalize($riderPhone);
        $orders = Order::whereIn('id', $orderIds)->where('delivery_by', self::COURIER)->get()->filter(fn (Order $o) => $this->mayTouch($o, $by))->values();
        $done = 0;
        $refused = [];
        if ($orders->isEmpty()) {
            return ['done' => 0, 'refused' => [__('Tick at least one parcel.')], 'session' => null];
        }
        $session = DB::table('handover_sessions')->insertGetId([
            'courier' => self::COURIER, 'pickup_date' => SalesReport::shopDay(), 'rider_name' => $riderName, 'rider_phone' => $riderPhone,
            'started_by' => $by->id, 'started_at' => now(), 'closed_at' => now(), 'closed_by' => $by->id, 'left_order_ids' => json_encode([]),
        ]);
        foreach ($orders as $order) {
            if (! $this->parcel($order)) {
                $refused[] = $order->order_no.': '.__('No own delivery parcel yet: it is made when the order is confirmed.');

                continue;
            }
            $r = app(ScanService::class)->handoverByHand($session, $order, $by);
            if (! $r['ok']) {
                $refused[] = $order->order_no.': '.$r['message'];

                continue;
            }
            DB::table('shipments')->where('id', $order->active_shipment_id)->update([
                'own_rider_name' => $riderName, 'own_rider_phone' => $riderPhone, 'own_given_at' => now(), 'updated_at' => now(),
            ]);
            $done++;
        }
        if ($done) {
            $rider = DB::table('riders')->where('name', $riderName)->first();
            $rider
                ? DB::table('riders')->where('id', $rider->id)->update(['phone' => $riderPhone ?: $rider->phone, 'last_used_at' => now(), 'updated_at' => now()])
                : DB::table('riders')->insert(['name' => $riderName, 'phone' => $riderPhone, 'last_used_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }

        return ['done' => $done, 'refused' => $refused, 'session' => $done ? $session : null];
    }

    /**
     * The rider is back. Delivered or Partly delivered: the cash he brought (another amount than the order's needs a
     * note saying why). Returned: its reason, no cash. $riderCost is what the rider was paid for the trip (the order's
     * delivery cost in the profit; nothing when left empty).
     */
    public function finish(Order $order, string $outcome, ?float $cash, ?float $riderCost, ?int $reasonId, ?string $note, User $by): void
    {
        DB::transaction(function () use ($order, $outcome, $cash, $riderCost, $reasonId, $note, $by) {
            $fresh = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $parcel = $this->parcel($fresh);
            $key = OrderStatus::map()[$fresh->status_id]['key'];
            if (! $parcel || $parcel->final_at) {
                throw ValidationException::withMessages(['order' => __(':no is not out with our own rider.', ['no' => $fresh->order_no])]);
            }
            if (! in_array($key, ['handed_over', 'in_transit'], true)) {
                throw ValidationException::withMessages(['order' => __(':no is :s: give it to the rider first.', ['no' => $fresh->order_no, 's' => OrderStatus::map()[$fresh->status_id]['name']])]);
            }
            $note = trim((string) $note);
            $cod = (float) $fresh->cod_amount;
            if ($outcome === 'returned') {
                $cash = 0.0;
                if (! $reasonId || ! DB::table('status_reasons')->where('id', $reasonId)->where('reason_type', 'return')->where('is_active', true)
                    ->where(fn ($q) => $q->whereNull('system_key')->orWhere('system_key', '!=', 'unclassified'))->exists()) {
                    throw ValidationException::withMessages(['reason_id' => __('Choose why it came back.')]);
                }
            } else {
                $reasonId = null;
                if ($cash === null || $cash < 0) {
                    throw ValidationException::withMessages(['cash' => __('Type the cash the rider brought.')]);
                }
                if ($outcome === 'delivered' && abs($cash - $cod) >= 1 && $note === '') {
                    throw ValidationException::withMessages(['note' => __('The order says ৳:a to collect but ৳:b was typed. Write why in the note.', ['a' => number_format($cod), 'b' => number_format($cash)])]);
                }
                if ($outcome === 'partial_delivered' && $cash >= $cod && $cod > 0) {
                    throw ValidationException::withMessages(['cash' => __('Partly delivered means less than the whole ৳:a. If the customer took everything, choose Delivered.', ['a' => number_format($cod)])]);
                }
            }
            $rider = trim((string) $parcel->own_rider_name);
            $this->machine->transition($fresh, $outcome, $by, 'system', $reasonId, implode(' · ', array_filter([
                __('Own delivery'), $rider !== '' ? __('rider :r', ['r' => $rider]) : null,
                $outcome === 'returned' ? null : __('cash ৳:c', ['c' => number_format((float) $cash)]), $note !== '' ? $note : null,
            ])));
            DB::table('shipments')->where('id', $parcel->id)->update([
                'final_at' => now(), 'collected_amount' => $cash, 'delivery_charge' => max(0, (float) $riderCost),
                'courier_status' => $outcome === 'returned' ? 'cancelled' : $outcome, 'own_done_by' => $by->id, 'updated_at' => now(),
            ]);
        });
    }

    /** Delivered or Partly delivered pressed by mistake: the parcel is on its way again and the cash is taken off. */
    public function undo(Order $order, User $by): void
    {
        DB::transaction(function () use ($order, $by) {
            $fresh = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $parcel = $this->parcel($fresh);
            $key = OrderStatus::map()[$fresh->status_id]['key'];
            if (! $parcel || ! $parcel->final_at || ! in_array($key, ['delivered', 'partial_delivered'], true)) {
                throw ValidationException::withMessages(['order' => __('Only an own delivery marked Delivered or Partly delivered can be undone.')]);
            }
            if (DB::table('return_items')->where('order_id', $fresh->id)->exists() || DB::table('after_sales')->where('order_id', $fresh->id)->exists()) {
                throw ValidationException::withMessages(['order' => __(':no already has pieces received back or an exchange or refund on it: it cannot be undone.', ['no' => $fresh->order_no])]);
            }
            $this->machine->transition($fresh, 'in_transit', $by, 'system', null, __('Own delivery: marked by mistake, undone by :n.', ['n' => $by->name]));
            DB::table('shipments')->where('id', $parcel->id)->update(['final_at' => null, 'collected_amount' => null, 'delivery_charge' => null, 'courier_status' => 'pending', 'own_done_by' => null, 'updated_at' => now()]);
        });
    }

    /**
     * The order was cancelled or its booking taken back while it had an own delivery parcel: there is nothing to delete
     * at a courier, so the "Deleted" step is done by itself. True when it was an own parcel.
     */
    public function dropIfOwn(Order $order, ?User $by): bool
    {
        $order = $order->fresh();
        if (! $order || ! $this->parcel($order)) {
            return false;
        }
        if ($this->orders->pendingCourierCancel($order)) {
            $this->orders->markCourierCancelled($order, $by, 'own');
        }

        return true;
    }
}
