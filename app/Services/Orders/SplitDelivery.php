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

    /** Shown nowhere: there is simply nothing to split (all here, or nothing paid here). */
    public const NOTHING = ['Every item on this order is in stock.', 'No item on this order is in stock yet.'];

    /** Why this order cannot be split now, or null. */
    public function refusal(Order $order): ?string
    {
        $key = OrderStatus::map()[$order->status_id]['key'] ?? null;
        // From Verify and Call too (owner 2026-12-20): the customer says "send what is here" in the call.
        if (! in_array($key, ['new', 'record_verified', 'no_answer', 'hold', 'confirmed'], true)) {
            return __('Only an order not sent yet can send part now.');
        }
        // Booked, or on its way to the courier right now (the booking run took it): its amounts are with the courier.
        if ($order->active_shipment_id || ($key === 'confirmed' && $order->booking_state === 'queued')) {
            return __('This order is booked at the courier already.');
        }
        if ($order->exchange_of_id) {
            return __('An exchange order goes as one parcel.');
        }
        // Still waiting for the advance it needs: that comes first, for the whole order.
        $advanceHold = $key === 'hold' && (int) $order->hold_reason_id === app(DeskService::class)->advanceReasonId();
        if (($advanceHold && ! $this->machine->advanceSettled($order)) || $this->machine->advanceOwed($order)) {
            return __('This order waits for its advance (৳:a) first.', ['a' => number_format((float) $order->advance_required)]);
        }
        $lines = $this->lines($order);
        // Everything here (owner 2026-12-22): the customer may still take some items now, the rest later; that needs two paid items.
        if ($lines->where('waits', true)->isEmpty() && $lines->where('free', false)->count() < 2) {
            return __('Every item on this order is in stock.');
        }
        // Something paid must be here to send now: a free gift alone is no parcel.
        if ($lines->where('waits', false)->where('free', false)->isEmpty()) {
            return __('No item on this order is in stock yet.');
        }

        return null;
    }

    /**
     * A later parcel the customer gave a day for ("Deliver on a date"): that day it is confirmed and goes on to
     * booking by itself (desk:tick, before any call-back is handed round). Out of stock by then: Confirm holds it in Pre-order.
     */
    public function releaseDue(): int
    {
        $n = 0;
        $reason = $this->holdReason('scheduled');
        foreach (Order::where('status_id', OrderStatus::idFor('hold'))->whereNotNull('split_of_id')->where('hold_reason_id', $reason)
            ->whereNotNull('hold_expected_date')->where('hold_expected_date', '<=', today())->orderBy('id')->limit(100)->get() as $rest) {
            try {
                $this->machine->transition($rest, 'confirmed', null, 'system', null, __('The customer\'s day came: sent on to booking.'));
                $n++;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $n;
    }

    private function holdReason(string $key): int
    {
        $id = (int) DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', $key)->value('id');
        if (! $id) {
            throw ValidationException::withMessages(['split' => __('The hold reason ":k" is missing in Settings.', ['k' => $key])]);
        }

        return $id;
    }

    /** @var array<int, \Illuminate\Support\Collection> one read per order for this instance (the Desk asks refusal, then the lines) */
    private array $read = [];

    public function lines(Order $order)
    {
        return $this->read[$order->id] ??= DB::table('order_items as i')->join('product_variants as v', 'v.id', '=', 'i.variant_id')
            ->where('i.order_id', $order->id)->orderBy('i.id')
            ->get(['i.id', 'i.name_snapshot', 'i.qty', 'i.line_total', 'i.stock_arrived_at', 'v.availability_status'])
            ->map(function ($l) {
                $l->waits = ! $l->stock_arrived_at && in_array($l->availability_status, ['out_of_stock', 'backorder'], true);
                $l->free = (float) $l->line_total <= 0;

                return $l;
            });
    }

    /**
     * @param  array<int>  $laterIds  lines that are here but the customer takes later, with the waiting ones
     * @return Order the rest order
     */
    public function split(Order $order, User $by, float $restDelivery = 0.0, array $laterIds = [], ?string $restDate = null): Order
    {
        return DB::transaction(function () use ($order, $by, $restDelivery, $laterIds, $restDate) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            unset($this->read[$order->id]); // read again under the lock
            if ($why = $this->refusal($order)) {
                throw ValidationException::withMessages(['split' => $why]);
            }
            $restDelivery = round(max(0, $restDelivery), 2);
            $lines = $this->lines($order);
            $laterIds = array_map('intval', $laterIds);
            // Waiting lines always wait; a paid line that is here waits too when the customer chose so. Free stays.
            $moveIds = $lines->filter(fn ($l) => $l->waits || (! $l->free && in_array((int) $l->id, $laterIds, true)))->pluck('id')->all();
            if (! $moveIds) {
                throw ValidationException::withMessages(['split' => __('Mark at least one item Later.')]);
            }
            if ($lines->whereNotIn('id', $moveIds)->where('free', false)->isEmpty()) {
                throw ValidationException::withMessages(['split' => __('Keep at least one item to send now.')]);
            }
            // Something of the later parcel waits for stock: that stock lets it go, a date is not asked.
            $restWaits = $lines->whereIn('id', $moveIds)->where('waits', true)->isNotEmpty();
            $restDate = $restWaits || ! $restDate ? null : \Illuminate\Support\Carbon::parse($restDate)->toDateString();
            if ($restDate && $restDate <= today()->toDateString()) {
                throw ValidationException::withMessages(['rest_date' => __('The day for the later parcel must be after today.')]);
            }
            $holdReason = $restWaits ? null : $this->holdReason($restDate ? 'scheduled' : 'customer_wait');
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
                'split_of_id' => $root, 'delivery_by' => $order->delivery_by,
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
            // One open assignment, its moderator's (create() opened one for the person splitting).
            DB::table('order_assignments')->where('order_id', $rest->id)->delete();
            if ($order->moderator_id) {
                DB::table('order_assignments')->insert([
                    'order_id' => $rest->id, 'user_id' => $order->moderator_id, 'role' => 'moderator', 'how' => 'assigned',
                    'assigned_by' => $by->id, 'started_at' => now(),
                ]);
            }
            DB::table('order_versions')->where('order_id', $rest->id)->delete();
            $this->orders->snapshot($rest->refresh(), 1, $by->id);

            // An advance not checked yet stays on this parcel and is checked there; more than this parcel: check first.
            // Any advance not checked yet (trusted to count now or not): only a checked one is moved to the rest.
            $pending = (float) DB::table('order_payments')->where('order_id', $order->id)->where('payment_type', 'advance')
                ->where('status', 'pending_verification')->sum('amount');
            $checked = (float) DB::table('order_payments')->where('order_id', $order->id)->whereIn('payment_type', ['advance', 'adjustment'])->where('status', 'verified')->sum('amount');
            if ($pending > 0 && $checked + $pending > (float) $order->refresh()->grand_total + 0.001) {
                throw ValidationException::withMessages(['split' => __('Check the advance first (Payments to check): it is more than the parcel that goes now.')]);
            }
            $this->moveExtraAdvance($order, $rest, $by);

            $restNames = $lines->whereIn('id', $moveIds)->pluck('name_snapshot')->join(', ');
            $version = (int) $order->current_version + 1;
            $order->forceFill(['current_version' => $version])->save();
            $this->orders->snapshot($order->refresh(), $version, $by->id);
            $this->orders->note($order, 'system', __('Customer takes these now. The rest (:i) moved to :no, delivery ৳:d. By :n.', [
                'i' => $restNames, 'no' => $rest->order_no, 'd' => number_format($restDelivery), 'n' => $by->name]), $by);
            $this->orders->note($rest, 'system', match (true) {
                $restWaits => __('Rest of :no: waits for :i, goes by itself when it comes, no call needed.', ['no' => $order->order_no, 'i' => $restNames]),
                (bool) $restDate => __('Rest of :no: the customer takes :i later; it goes to booking by itself on :d.', ['no' => $order->order_no, 'i' => $restNames, 'd' => \Illuminate\Support\Carbon::parse($restDate)->format('d M')]),
                default => __('Rest of :no: the customer takes :i later; it waits On hold until someone sends it.', ['no' => $order->order_no, 'i' => $restNames]),
            }, $by);

            // The rest waits for its stock (ConfirmationEffects puts it on hold); the first part goes on.
            $this->machine->transition($rest->refresh(), 'record_verified', $by, 'system', null, __('Rest of :no', ['no' => $order->order_no]));
            $this->machine->transition($rest->refresh(), 'confirmed', $by, 'system', null, __('Rest of :no: confirmed with the first order.', ['no' => $order->order_no]));
            // Everything here: the later parcel waits On hold for the customer's day (or for someone), held from confirmed.
            if ($holdReason && (OrderStatus::map()[$rest->refresh()->status_id]['key'] ?? null) === 'confirmed') {
                $this->machine->transition($rest, 'hold', $by, 'system', $holdReason, __('Customer takes it later'));
                $rest->refresh()->forceFill(['hold_expected_date' => $restDate, 'hold_date_notified_at' => null,
                    'hold_note' => $restDate ? __('Customer takes it later: send on :d', ['d' => \Illuminate\Support\Carbon::parse($restDate)->format('d M')]) : __('Customer takes it later'),
                    'hold_note_by' => $by->id, 'hold_note_at' => now()])->save();
            }
            $this->confirmFirst($order->refresh(), $by, __('Customer takes the items here now, the rest on :no.', ['no' => $rest->order_no]));

            return $rest->refresh();
        });
    }

    /**
     * "Confirm and send": the person talked to the customer, so the part that goes now is confirmed as the Desk's
     * Confirm does (website order: the call is noted; an advance not checked yet: it waits on hold for the check,
     * then goes to booking by itself).
     */
    private function confirmFirst(Order $order, User $by, string $note): void
    {
        $key = OrderStatus::map()[$order->status_id]['key'] ?? null;
        if ($key === 'confirmed') {
            return;
        }
        if ($this->orders->hasUncheckedAdvance($order) && $key === 'hold') {
            // Already on hold: it now waits only for the payment check (that check lets it go to booking).
            $this->orders->note($order, 'call', __('Called: customer confirmed. Waiting for the payment check to go on.').' · '.$note, $by, ['outcome' => 'confirmed']);
            $order->forceFill(['hold_reason_id' => app(DeskService::class)->advanceReasonId(), 'hold_expected_date' => null,
                'hold_note' => __('Customer confirmed. Waiting for the payment check.'), 'hold_note_by' => $by->id, 'hold_note_at' => now()])->save();

            return;
        }
        if ($key === 'new') {
            $this->machine->transition($order, 'record_verified', $by, 'user', null, $note);
            $order->refresh();
        }
        if ($this->orders->hasUncheckedAdvance($order)) {
            $this->orders->parkForPaymentCheck($order, $by, $note);

            return;
        }
        if ($order->channel === 'web') {
            $this->orders->note($order, 'call', __('Called: customer confirmed').' · '.$note, $by, ['outcome' => 'confirmed']);
        }
        $this->machine->transition($order, 'confirmed', $by, 'user', null, $note);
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
