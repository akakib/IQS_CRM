<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Services\NotificationService;
use Illuminate\Support\Facades\DB;

/**
 * When a variant's availability changes:
 * - Out of stock / Pre-order: open, unpacked orders containing it move to
 *   Hold (stock out / stock arriving); the assigned moderator gets a task. A booked order
 *   also gets a "cancel the booking" note for the courier desk.
 * - Back in stock: orders waiting on Hold "stock arriving" whose items are
 *   all sellable again are released to Confirmed, oldest first.
 */
class AvailabilityEffects
{
    /** Orders still open for an item change (also counted on the Products quick edit). */
    public const OPEN = ['new', 'record_verified', 'no_answer', 'confirmed', 'ready_for_packaging'];

    public function __construct(private OrderStateMachine $machine, private OrderService $orders, private NotificationService $notifications) {}

    public function changed(int $variantId, string $from, string $to): void
    {
        if ($to === 'in_stock') {
            $this->release($variantId);

            return;
        }

        $reasonKey = $to === 'backorder' ? 'awaiting_stock' : 'stock_out';
        $reasonId = DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', $reasonKey)->value('id');
        // A line that already got its stock (Stock arrived) is not touched: that stock is here, kept for it.
        // An order an admin allowed without stock is not held again either: that was the admin's call.
        $orders = Order::whereIn('status_id', OrderStatus::idsFor(self::OPEN))->whereNull('stock_waived_at')
            ->whereIn('id', DB::table('order_items')->select('order_id')->where('variant_id', $variantId)->whereNull('stock_arrived_at'))
            ->orderBy('id')->get();

        foreach ($orders as $order) {
            // Not confirmed yet: no hold. It stays in Verify or Call with the orange flag and cannot be confirmed
            // until the item is swapped or an admin allows it; the person who has it is told.
            if (in_array(OrderStatus::map()[$order->status_id]['key'], ['new', 'record_verified', 'no_answer'], true)) {
                $this->orders->note($order, 'system', $to === 'backorder' ? __('An item became pre-order: swap it, hold the order, or ask an admin.') : __('An item went out of stock: swap it, hold the order, or ask an admin.'), null);
                $this->notifications->send('order_held_for_stock', __(':no: an item is out of stock', ['no' => $order->order_no]), null, [
                    'link' => route('orders.show', $order), 'subject' => ['order', $order->id], 'user_ids' => array_filter([$order->moderator_id]), 'only' => true,
                ]);

                continue;
            }
            $wasBooked = OrderStatus::map()[$order->status_id]['key'] === 'ready_for_packaging';
            $this->machine->transition($order, 'hold', null, 'system', $reasonId, $to === 'backorder' ? __('Item became pre-order') : __('Item went out of stock'));
            if ($to === 'backorder') {
                // Confirmed already, so ConfirmationEffects will not count it: it goes on the pre-order count here (once per line).
                app(\App\Services\Catalog\PreorderLimit::class)->take($order->id);
            }
            if ($wasBooked) {
                $this->orders->note($order, 'courier', __('Booked parcel is on hold: cancel or keep the Steadfast booking.'), null);
            }
            $this->notifications->send('order_held_for_stock', __(':no on hold: offer a substitute or wait', ['no' => $order->order_no]), null, [
                'link' => route('orders.show', $order), 'subject' => ['order', $order->id], 'user_ids' => array_filter([$order->moderator_id]), 'only' => true,
            ]);
        }
    }

    public function release(int $variantId): void
    {
        $awaiting = DB::table('status_reasons')->where('reason_type', 'hold')->whereIn('system_key', ['awaiting_stock', 'stock_out', 'item_not_found'])->pluck('id');
        $orders = Order::where('status_id', OrderStatus::idFor('hold'))->whereIn('hold_reason_id', $awaiting)
            ->whereIn('id', DB::table('order_items')->select('order_id')->where('variant_id', $variantId))
            ->orderBy('id')->get();

        $released = [];
        foreach ($orders as $order) {
            $blocked = DB::table('order_items as i')->join('product_variants as v', 'v.id', '=', 'i.variant_id')
                ->where('i.order_id', $order->id)->whereNull('i.stock_arrived_at')->whereIn('v.availability_status', ['out_of_stock', 'backorder'])->exists();
            if ($blocked) {
                continue;
            }
            try {
                // Held by a packer (booked, labelled, the box set aside): straight back to packing with its label and
                // booking, the packers and its moderator told (owner 2026-12-04). The packer's ask is answered by the stock.
                if ($order->packaging_sent_at && $order->active_shipment_id) {
                    $this->machine->transition($order, 'ready_for_packaging', null, 'system', null, __('Stock arrived: back to packing.'));
                    DB::table('stock_issue_reports')->where('order_id', $order->id)->where('status', 'open')->update(['status' => 'dismissed', 'resolved_at' => now()]);
                    DB::table('orders')->where('id', $order->id)->update(['stock_issue_flag' => false]);
                    $this->notifications->send('order_held_for_stock', __(':no: stock arrived, back to packing', ['no' => $order->order_no]), null, [
                        'link' => route('orders.show', $order), 'subject' => ['order', $order->id], 'only' => true,
                        'user_ids' => array_values(array_unique(array_filter(array_merge([$order->moderator_id], $this->packerIds())))),
                    ]);
                    $released[] = $order->id;

                    continue;
                }
                if ($this->orders->resumeTarget($order) === 'confirmed') {
                    $this->machine->transition($order, 'confirmed', null, 'system', null, __('Stock arrived: released (first come, first served).'));
                } else {
                    $this->machine->transition($order, 'record_verified', null, 'system', null, __('Stock arrived: call the customer before it is booked.'));
                }
                $released[] = $order->id;
            } catch (\Illuminate\Validation\ValidationException $e) {
                // This order cannot move on by itself (an advance to check, a parcel to delete): it stays on hold, its person is told.
                $this->orders->note($order, 'system', __('Stock arrived, but the order stays on hold: :e', ['e' => collect($e->errors())->flatten()->first()]), null);
            }
        }

        if ($released) {
            DB::table('restock_releases')->insert([
                'variant_id' => $variantId, 'qty_arrived' => null, 'released_order_ids' => json_encode($released),
                'remaining_waiting_qty' => null, 'user_id' => auth()->id(), 'created_at' => now(),
            ]);
        }
    }

    /** @return list<int> the active packers */
    private function packerIds(): array
    {
        return DB::table('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')->join('users as u', 'u.id', '=', 'ur.user_id')
            ->where('r.system_key', 'packaging')->whereNull('r.deleted_at')->where('u.is_active', true)->distinct()->pluck('ur.user_id')->map(fn ($id) => (int) $id)->all();
    }
}
