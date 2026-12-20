<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Send what is here now, the rest later (owner 2026-12-19): an order waiting for an item that is out of stock or a
 * pre-order keeps its items that are here and goes on; the waiting lines move, as they are, to a rest order linked
 * to the first one (split_of_id). The rest order waits on Hold and is let go by itself when the stock comes, with
 * no call. Its delivery is free unless the person sets one. The order-wide discount is shared by price; the advance
 * stays on the first order and only what is more than its new total moves to the rest order.
 */
class SplitDelivery
{
    public function __construct(
        private OrderService $orders,
        private OrderCalculator $calculator,
        private OrderStateMachine $machine,
    ) {}

    /** Why this order cannot be split now, or null. */
    public function refusal(Order $order): ?string
    {
        $key = OrderStatus::map()[$order->status_id]['key'] ?? null;
        if (! in_array($key, ['hold', 'confirmed'], true)) {
            return __('Only a confirmed order or one on hold can send part now.');
        }
        if ($order->active_shipment_id) {
            return __('This order is booked at the courier already.');
        }
        if ($order->exchange_of_id) {
            return __('An exchange order goes as one parcel.');
        }
        // The first part goes on to booking: an advance not checked yet would give the courier a wrong COD.
        if ($this->orders->hasUncheckedAdvance($order)) {
            return __('An advance on this order waits for its check: check it first (Payments to check), then send part now.');
        }
        $lines = $this->lines($order);
        $waiting = $lines->filter(fn ($l) => $l->waits);
        if ($waiting->isEmpty()) {
            return __('Every item on this order is in stock.');
        }
        if ($waiting->count() === $lines->count()) {
            return __('No item on this order is in stock yet.');
        }

        return null;
    }

    /** The lines and whether each one waits for stock. */
    public function lines(Order $order)
    {
        return DB::table('order_items as i')->join('product_variants as v', 'v.id', '=', 'i.variant_id')
            ->where('i.order_id', $order->id)->orderBy('i.id')
            ->get(['i.id', 'i.name_snapshot', 'i.qty', 'i.line_total', 'v.availability_status'])
            ->map(function ($l) {
                $l->waits = in_array($l->availability_status, ['out_of_stock', 'backorder'], true);

                return $l;
            });
    }

    /** @return Order the rest order */
    public function split(Order $order, User $by, float $restDelivery = 0.0): Order
    {
        return DB::transaction(function () use ($order, $by, $restDelivery) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($why = $this->refusal($order)) {
                throw ValidationException::withMessages(['split' => $why]);
            }
            $restDelivery = round(max(0, $restDelivery), 2);
            $lines = $this->lines($order);
            $moveIds = $lines->where('waits', true)->pluck('id')->all();
            $root = $order->split_of_id ?: $order->id;

            // The order-wide discount (not a line's own) shared by what each part's lines cost.
            $orderDiscount = app(OrderEditor::class)->orderDiscount($order);
            $all = (float) $lines->sum('line_total');
            $moved = (float) $lines->whereIn('id', $moveIds)->sum('line_total');
            $restDiscount = $all > 0 ? round($orderDiscount * $moved / $all, 2) : 0.0;

            $first = DB::table('order_items')->where('id', $moveIds[0])->first(['variant_id', 'qty', 'unit_price']);
            $address = DB::table('customer_addresses')->where('customer_id', $order->customer_id)
                ->where('address_line', $order->ship_address)->orderByDesc('id')->value('id');
            $rest = $this->orders->create([
                'channel' => $order->channel, 'chat_channel_id' => $order->chat_channel_id,
                'name' => $order->ship_name, 'phone' => $order->ship_phone, 'alt_phone' => $order->ship_alt_phone,
                'customer_address_id' => $address, 'address_line' => $order->ship_address,
                'district' => $order->ship_district, 'thana' => $order->ship_thana, 'zone_id' => $order->zone_id,
                'items' => [['variant_id' => $first->variant_id, 'qty' => $first->qty, 'unit_price' => $first->unit_price]],
                'keep_prices' => true, 'delivery_charge' => $restDelivery,
                'ad_source' => $order->ad_source, 'ad_code' => $order->ad_code,
                'customer_note' => __('Rest of :no', ['no' => DB::table('orders')->where('id', $root)->value('order_no')]),
                'split_of_id' => $root,
            ], $by);

            // The waiting lines move as they are: price, custom size, cost and what they put on a pre-order limit.
            DB::table('order_items')->where('order_id', $rest->id)->delete();
            DB::table('order_items')->whereIn('id', $moveIds)->update(['order_id' => $rest->id]);
            $this->retotal($rest, $restDiscount, $restDelivery);
            $this->retotal($order, round($orderDiscount - $restDiscount, 2), (float) $order->delivery_charge);
            $rest->forceFill([
                'created_by' => $order->created_by, 'moderator_id' => $order->moderator_id, 'assigned_at' => $order->moderator_id ? now() : null, 'queue_since' => null,
                'advance_required' => 0, 'utm' => $order->utm, 'source_campaign' => $order->source_campaign,
            ])->save();
            if ($order->moderator_id) {
                DB::table('order_assignments')->insert([
                    'order_id' => $rest->id, 'user_id' => $order->moderator_id, 'role' => 'moderator', 'how' => 'assigned',
                    'assigned_by' => $by->id, 'started_at' => now(),
                ]);
            }
            DB::table('order_versions')->where('order_id', $rest->id)->delete();
            $this->orders->snapshot($rest->refresh(), 1, $by->id);

            $this->moveExtraAdvance($order, $rest, $by);

            $restNames = $lines->whereIn('id', $moveIds)->pluck('name_snapshot')->join(', ');
            $version = (int) $order->current_version + 1;
            $order->forceFill(['current_version' => $version])->save();
            $this->orders->snapshot($order->refresh(), $version, $by->id);
            $this->orders->note($order, 'system', __('Sent the items in stock now. The rest (:i) moved to :no, delivery ৳:d. By :n.', [
                'i' => $restNames, 'no' => $rest->order_no, 'd' => number_format($restDelivery), 'n' => $by->name]), $by);
            $this->orders->note($rest, 'system', __('Rest of :no: waits for :i, goes by itself when it comes, no call needed.', [
                'no' => $order->order_no, 'i' => $restNames]), $by);

            // The rest waits for its stock (ConfirmationEffects puts it on hold); the first part goes on.
            $this->machine->transition($rest->refresh(), 'record_verified', $by, 'system', null, __('Rest of :no', ['no' => $order->order_no]));
            $this->machine->transition($rest->refresh(), 'confirmed', $by, 'system', null, __('Rest of :no: confirmed with the first order.', ['no' => $order->order_no]));
            $order->refresh();
            if ((OrderStatus::map()[$order->status_id]['key'] ?? null) === 'hold') {
                $this->machine->transition($order, $this->orders->resumeTarget($order), null, 'system', null, __('Items in stock sent now, the rest is on :no.', ['no' => $rest->order_no]));
            }

            return $rest->refresh();
        });
    }

    /** Totals from the lines the order has now. */
    private function retotal(Order $order, float $orderDiscount, float $delivery): void
    {
        $items = DB::table('order_items')->where('order_id', $order->id)->get(['qty', 'unit_price', 'line_discount', 'weight_g'])
            ->map(fn ($i) => (array) $i)->all();
        $order->forceFill($this->calculator->totals($items, $order->zone_id, $orderDiscount, $delivery))->save();
        $this->calculator->applyPayments($order->refresh());
    }

    /** Checked advance above the first part's new total pays for the rest order (a credit moved, nothing new paid). */
    private function moveExtraAdvance(Order $order, Order $rest, User $by): void
    {
        $checked = (float) DB::table('order_payments')->where('order_id', $order->id)->whereIn('payment_type', ['advance', 'adjustment'])
            ->where('status', 'verified')->sum('amount');
        $extra = round(min($checked - (float) $order->grand_total, (float) $rest->grand_total), 2);
        if ($extra <= 0) {
            return;
        }
        $method = app(RefundService::class)->creditMethodId();
        foreach ([[$order, -$extra, __('Moved to :no', ['no' => $rest->order_no])], [$rest, $extra, __('From the advance on :no', ['no' => $order->order_no])]] as [$o, $amount, $note]) {
            DB::table('order_payments')->insert([
                'order_id' => $o->id, 'payment_type' => 'adjustment', 'method_id' => $method, 'amount' => $amount,
                'status' => 'verified', 'verified_by' => $by->id, 'verified_at' => now(), 'received_at' => now(),
                'note' => $note, 'created_by' => $by->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->calculator->applyPayments($o->refresh());
        }
        $this->orders->note($order, 'payment', __('৳:a of the advance is more than this order now: it pays for :no.', ['a' => number_format($extra, 2), 'no' => $rest->order_no]), $by);
    }
}
