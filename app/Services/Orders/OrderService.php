<?php

namespace App\Services\Orders;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Courier\BookingService;
use App\Services\Customers\CustomerService;
use App\Services\Customers\CustomerStats;
use App\Services\NotificationService;
use App\Services\Points\PointHooks;
use App\Services\Tracking\TrackingService;
use App\Support\Phone;
use App\Support\Units;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Creating orders, reassigning, notes and payments. Taking orders lives in DeskService. */
class OrderService
{
    public function __construct(
        private OrderCalculator $calculator,
        private CustomerService $customers,
        private NotificationService $notifications,
    ) {}

    /**
     * @param  array{channel: string, phone: string, name: string, customer_address_id?: ?int, address_line?: ?string,
     *     district?: ?string, thana?: ?string, zone_id?: ?int, items: list<array{variant_id: int, qty: float, unit_price?: ?float, line_discount?: ?float}>,
     *     order_discount?: ?float, customer_note?: ?string, external_ref?: ?string, utm?: ?array, fbp?: ?string, fbc?: ?string,
     *     delivery_charge?: ?float, advance?: ?array, alt_phone?: ?string}  $data
     * @param  string  $source  user | webhook
     */
    public function create(array $data, ?User $by, string $source = 'user'): Order
    {
        $phone = Phone::normalize($data['phone'] ?? null)
            ?? throw ValidationException::withMessages(['phone' => __('Phone must be a Bangladesh mobile number like 01XXXXXXXXX.')]);

        return DB::transaction(function () use ($data, $by, $source, $phone) {
            $customer = $this->customers->findByPhone($phone)
                ?? $this->customers->save(new Customer, ['name' => $data['name'] ?: $phone, 'primary_phone' => $phone], [], [], $by?->id);

            $address = ! empty($data['customer_address_id'])
                ? $customer->addresses()->whereKey($data['customer_address_id'])->first()
                : null;
            if (! $address) {
                if (blank($data['address_line'] ?? null)) {
                    throw ValidationException::withMessages(['address_line' => __('Delivery address is required.')]);
                }
                $address = $customer->addresses()->create([
                    'address_line' => trim($data['address_line']),
                    'district' => $data['district'] ?? null,
                    'thana' => $data['thana'] ?? null,
                    'zone_id' => $data['zone_id'] ?? null,
                    'is_default' => ! $customer->addresses()->exists(),
                ]);
            }

            // An exchange (AfterSaleService) keeps the prices the customer paid on the first order.
            $items = $this->buildItems($data['items'] ?? [], $by, $source === 'webhook' || ! empty($data['keep_prices']));
            $totals = $this->calculator->totals($items, $address->zone_id ?? ($data['zone_id'] ?? null), (float) ($data['order_discount'] ?? 0),
                isset($data['delivery_charge']) ? (float) $data['delivery_charge'] : null);

            if ($source === 'user' && $totals['discount_total'] > (float) settings('orders.discount_limit') && ! $by?->can('orders.approve')) {
                throw ValidationException::withMessages(['order_discount' => __('Discounts above ৳:n need a manager. Ask a manager to create or approve this order.', ['n' => settings('orders.discount_limit')])]);
            }

            $isChat = $data['channel'] !== 'web';
            $mine = collect($items)->filter(fn ($i) => $i['variant_id'] ?? null)->groupBy('variant_id')->map(fn ($r) => $r->sum('qty'))->all();
            $related = ! empty($data['exchange_of_id']) || ! empty($data['split_of_id']); // an exchange or the rest of a split order is no duplicate
            // Website orders the customer never paid, whose every item is in this order too, are the same wish: this order takes
            // their place. Another unpaid try closes only smaller ones: beside one with the very same items it is closed itself (WooOrderIntake).
            $replaced = $related ? [] : $this->closeCoveredTries($customer->id, $mine, ! empty($data['website_unpaid']));
            // The customer's latest open order in the window: which one, and are items and address the same?
            $twin = $related ? null : $this->openDuplicateOf($customer->id);
            $duplicate = (bool) $twin;
            $match = $twin ? app(DuplicateCheck::class)->compare($mine, $address->address_line.' '.$address->thana, [$twin->id])[$twin->id] : null;

            $order = Order::create([
                'channel' => $data['channel'],
                'chat_channel_id' => $data['chat_channel_id'] ?? null,
                'external_ref' => $data['external_ref'] ?? null,
                'customer_id' => $customer->id,
                'status_id' => OrderStatus::idFor('new'),
                'moderator_id' => $isChat ? $by?->id : null,
                'assigned_at' => $isChat && $by ? now() : null,
                'queue_since' => $isChat && $by ? null : now(),
                'created_by' => $by?->id,
                'ship_name' => trim($data['name'] ?: $customer->name),
                'ship_phone' => $phone,
                'ship_alt_phone' => Phone::normalize($data['alt_phone'] ?? null),
                'ship_address' => $address->address_line,
                'ship_district' => $address->district,
                'ship_thana' => $address->thana,
                'zone_id' => $address->zone_id,
                // Our own rider takes it, not the courier (Own delivery): nothing is booked at Steadfast for it.
                'delivery_by' => ($data['delivery_by'] ?? null) === 'own' ? 'own' : 'courier',
                'customer_note' => $data['customer_note'] ?? null,
                'utm' => $data['utm'] ?? null,
                'fbp' => $data['fbp'] ?? null,
                'fbc' => $data['fbc'] ?? null,
                'source_campaign' => $data['source_campaign'] ?? null,
                // Picked by hand on the order form; a website order's comes from its attribution.
                'ad_source' => $data['ad_source'] ?? ($data['channel'] === 'web'
                    ? Order::sourceFromUtm($data['utm'] ?? null, CustomerStats::isRepeat($customer)) : null),
                'ad_code' => isset($data['ad_code']) && trim((string) $data['ad_code']) !== '' ? mb_substr(trim((string) $data['ad_code']), 0, 100) : null,
                'exchange_of_id' => $data['exchange_of_id'] ?? null,
                'split_of_id' => $data['split_of_id'] ?? null,
                // The website order waits at bKash or SSLCommerz: here so someone calls, never sent on its own (WooOrderIntake).
                'website_unpaid_at' => empty($data['website_unpaid']) ? null : now(),
                'is_duplicate_flag' => $duplicate,
                'duplicate_of_no' => $twin?->order_no,
                'duplicate_items' => $match['items'] ?? null,
                'duplicate_address' => $match['address'] ?? null,
            ] + $totals + ['cod_amount' => $totals['grand_total']]);

            // The next number in the row: orders brought in from before T5 CRM (their own W numbers) take no IQ number.
            $order->forceFill(['order_no' => 'IQ'.(10000 + $order->id - DB::table('orders')->whereNotNull('imported_at')->where('id', '<', $order->id)->count())])->save();
            $order->items()->createMany($items);
            $this->snapshot($order, 1, $by?->id);
            // A custom size and its price are someone's own call: the order's history says who.
            foreach (array_filter($items, fn ($i) => ! empty($i['custom_unit'])) as $c) {
                $this->note($order, 'system', __('Custom size by :n: :i, price :p.', ['n' => $by?->name ?? __('System'), 'i' => $c['name_snapshot'], 'p' => '৳'.number_format((float) $c['line_total'], 2)]), $by);
            }

            DB::table('order_events')->insert([
                'order_id' => $order->id, 'from_status_id' => null, 'to_status_id' => $order->status_id,
                'source' => $source === 'webhook' ? 'webhook' : 'user', 'user_id' => $by?->id, 'created_at' => now(),
            ]);
            $this->note($order, 'system', __('Order created via :ch:by.', ['ch' => $data['channel'], 'by' => $by ? ' '.__('by :n', ['n' => $by->name]) : '']), $by);
            if ($duplicate) {
                $this->note($order, 'system', __('Possible duplicate of :no (:m). Same customer, open order in the last :h hours.', [
                    'no' => $twin->order_no, 'm' => DuplicateCheck::label($match['items'] ?? null, $match['address'] ?? null), 'h' => settings('orders.duplicate_window_hours'),
                ]), null);
            }
            if ($replaced) {
                $this->note($order, 'system', __('Takes the place of :no: the customer tried these items on the website before and did not pay. Closed as duplicate.', ['no' => implode(', ', $replaced)]), null);
                foreach (Order::whereKey(array_keys($replaced))->get() as $old) {
                    $this->note($old, 'system', __('In its place: :no.', ['no' => $order->order_no]), null);
                }
            }

            if ($isChat && $by) {
                $this->openAssignment($order, $by->id, 'created', null);
            }

            DB::table('customers')->where('id', $customer->id)->update(['first_order_at' => $customer->first_order_at ?? now()]);
            CustomerStats::refresh([$customer->id]);

            if (! empty($data['advance']['amount'])) {
                $this->addPayment($order, $data['advance'] + ['payment_type' => 'advance'], $by);
            }
            if (empty($data['exchange_of_id']) && empty($data['split_of_id'])) {
                app(RefundService::class)->useCredit($order, $by); // money kept from an earlier order (an exchange is paid by the exchange)
            }

            // Not paid on the website yet: no ad platform hears of it as an order until the money comes (WooOrderIntake) or it is confirmed.
            if (empty($data['website_unpaid'])) {
                app(TrackingService::class)->handle($order, 'order_created');
            }

            // No "New order" to everyone: an order is told to one person only, the one it is given to (DeskService::autoAssign).

            return $order->refresh();
        });
    }

    /** Admin only: move the order to another moderator, with a reason (it can count against the previous one). */
    public function reassign(Order $order, User $by, User $to, int $reasonId): Order
    {
        if (OrderStatus::map()[$order->status_id]['final']) {
            throw ValidationException::withMessages(['order' => __(':no is closed: its credit stays with the person who confirmed it.', ['no' => $order->order_no])]);
        }
        // Work is never given to an owner (owner 2026-12-10).
        if ($to->isOwner()) {
            throw ValidationException::withMessages(['user_id' => __(':n is an owner: orders go to staff. Pick someone else.', ['n' => $to->name])]);
        }

        return DB::transaction(function () use ($order, $by, $to, $reasonId) {
            $previous = $order->moderator_id;
            DB::table('order_assignments')->where('order_id', $order->id)->whereNull('ended_at')->update(['ended_at' => now(), 'ended_reason' => 'reassigned']);
            app(DeskService::class)->closeWorkLog($order->id, 'reassigned');
            $order->forceFill(['moderator_id' => $to->id, 'assigned_at' => now(), 'queue_since' => null, 'action_due_at' => null, 'timer_overran_at' => null,
                'lock_version' => $order->lock_version + 1])->save();
            $this->openAssignment($order, $to->id, 'reassigned', $by->id, $reasonId);

            $reason = DB::table('status_reasons')->where('id', $reasonId)->value('label_en');
            $from = $previous ? DB::table('users')->where('id', $previous)->value('name') : __('nobody');
            $this->note($order, 'assignment', __('Reassigned from :a to :b · :r', ['a' => $from, 'b' => $to->name, 'r' => $reason]), $by,
                ['previous_moderator_id' => $previous, 'reason_id' => $reasonId]);
            $order->refresh();
            app(PointHooks::class)->reassigned($order, $previous, $reasonId);

            // Both people are told (owner 2026-12-12): the one it left, and the one it came to.
            if ($previous && (int) $previous !== $to->id) {
                $this->notifications->send('order_moved_away', __(':no went to :b', ['no' => $order->order_no, 'b' => $to->name]),
                    __('Moved by :by · :r', ['by' => $by->name, 'r' => $reason]), ['subject' => ['order', $order->id], 'user_ids' => [(int) $previous], 'only' => true]);
            }
            if ($to->id !== $by->id) {
                $this->notifications->send('order_assigned', __(':no was given to you by :by', ['no' => $order->order_no, 'by' => $by->name]), $reason, [
                    'link' => route('desk.index', ['order' => $order->id]), 'subject' => ['order', $order->id], 'user_ids' => [$to->id], 'only' => true,
                ]);
            }

            // No timer starts here: it starts when the new moderator opens the order.

            return $order;
        });
    }

    /**
     * The COD changed after booking and the courier still has the old amount.
     *
     * @return array{courier: string, cn: ?string, booked: float, now: float}|null
     */
    public function pendingCodUpdate(Order $order): ?array
    {
        if (! DB::table('order_amendments')->where('order_id', $order->id)->where('courier_action', 'update_cod')->whereNull('courier_action_done_at')->exists()) {
            return null;
        }
        $shipment = DB::table('shipments')->where('id', $order->active_shipment_id)->first(['courier', 'consignment_id', 'cod_amount']);

        return [
            'courier' => ucfirst((string) ($shipment->courier ?? 'courier')),
            'cn' => $shipment->consignment_id ?? null,
            'booked' => (float) ($shipment->cod_amount ?? 0),
            'now' => (float) $order->cod_amount,
        ];
    }

    /** Someone changed the COD in the courier's panel by hand: unblock the handover and keep a record. */
    public function markCodUpdated(Order $order, User $by): void
    {
        $pending = $this->pendingCodUpdate($order);
        if (! $pending) {
            return;
        }
        DB::table('order_amendments')->where('order_id', $order->id)->where('courier_action', 'update_cod')->whereNull('courier_action_done_at')
            ->update(['courier_action_done_at' => now(), 'updated_at' => now()]);
        DB::table('shipments')->where('id', $order->active_shipment_id)->update(['cod_amount' => $order->cod_amount, 'updated_at' => now()]);
        $this->note($order, 'courier', __('COD updated at :c by hand: ৳:a → ৳:b (confirmed by :n).', [
            'c' => $pending['courier'], 'a' => number_format($pending['booked']), 'b' => number_format($pending['now']), 'n' => $by->name,
        ]), $by);
    }

    /**
     * Cancelled after the courier was booked, and nobody has confirmed the booking was deleted at the courier.
     *
     * @return array{courier: string, cn: ?string, packed: bool}|null
     */
    public function pendingCourierCancel(Order $order): ?array
    {
        if (! $order->active_shipment_id || (OrderStatus::map()[$order->status_id]['key'] !== 'cancelled' && ! $order->taken_back_at)) {
            return null;
        }
        $shipment = DB::table('shipments')->where('id', $order->active_shipment_id)->whereNull('cancelled_at')->whereNull('final_at')
            ->first(['courier', 'consignment_id']);

        return $shipment ? ['courier' => ucfirst((string) $shipment->courier), 'cn' => $shipment->consignment_id,
            'packed' => $order->packed_at !== null || $order->unpack_needed_at !== null, 'taken_back' => (bool) $order->taken_back_at] : null;
    }

    /**
     * Who delivers was changed to Own delivery after the courier was booked (OwnDelivery::choose): the old parcel still
     * stands at the courier until someone deletes it there and presses "Deleted".
     *
     * @return array{id: int, courier: string, cn: ?string, packed: bool, taken_back: bool, replaced: bool}|null
     */
    public function replacedCourierParcel(Order $order): ?array
    {
        // Only an own delivery can have one: it cannot go back to the courier until that parcel is deleted there
        // (OwnDelivery::changeRefusal), so an order going with the courier never does. No query for the everyday order.
        if ($order->delivery_by === 'courier') {
            return null;
        }
        $shipment = DB::table('shipments')->where('order_id', $order->id)->whereNotNull('delete_asked_at')->whereNull('cancelled_at')
            ->orderByDesc('id')->first(['id', 'courier', 'consignment_id']);

        return $shipment ? ['id' => (int) $shipment->id, 'courier' => ucfirst((string) $shipment->courier), 'cn' => $shipment->consignment_id,
            'packed' => false, 'taken_back' => false, 'replaced' => true] : null;
    }

    /** The booking was deleted at the courier (by hand, or the courier said so). */
    public function markCourierCancelled(Order $order, ?User $by, string $how = 'hand'): void
    {
        // The parcel an own delivery replaced: only a person (or the courier) says it is gone, never the own parcel's closing.
        if ($how !== 'own' && ($old = $this->replacedCourierParcel($order))) {
            DB::table('shipments')->where('id', $old['id'])->update(['cancelled_at' => now(), 'updated_at' => now()]);
            $this->note($order, 'courier', $how === 'courier'
                ? __(':c confirmed the parcel is cancelled (CN :cn).', ['c' => $old['courier'], 'cn' => $old['cn'] ?? '-'])
                : __('Parcel deleted at :c by hand (CN :cn), confirmed by :n.', ['c' => $old['courier'], 'cn' => $old['cn'] ?? '-', 'n' => $by?->name ?? '-']), $by);
        }
        $pending = $this->pendingCourierCancel($order);
        if (! $pending) {
            return;
        }
        DB::table('shipments')->where('id', $order->active_shipment_id)->update(['cancelled_at' => now(), 'updated_at' => now()]);
        if ($order->taken_back_at) {
            // Booked by mistake and now deleted: the order has no parcel any more and may be confirmed again.
            DB::table('shipments')->where('id', $order->active_shipment_id)->update(['is_active' => false]);
            $order->forceFill(['active_shipment_id' => null, 'taken_back_at' => null])->save();
        }
        $this->note($order, 'courier', $how === 'own' ? __('Own delivery parcel closed: nothing to delete at the courier.') : ($how === 'courier'
            ? __(':c confirmed the parcel is cancelled (CN :cn).', ['c' => $pending['courier'], 'cn' => $pending['cn'] ?? '-'])
            : __('Parcel deleted at :c by hand (CN :cn), confirmed by :n.', ['c' => $pending['courier'], 'cn' => $pending['cn'] ?? '-', 'n' => $by?->name ?? '-'])), $by);
    }

    public function note(Order $order, string $type, string $body, ?User $by, array $meta = []): void
    {
        DB::table('order_notes')->insert([
            'order_id' => $order->id, 'note_type' => $type, 'body' => $body, 'meta' => $meta ? json_encode($meta) : null,
            'status_at_time_id' => $order->status_id, 'user_id' => $by?->id, 'created_at' => now(),
        ]);
    }

    /**
     * Advance payments start as "pending verification". A small one (up to
     * payments.trust_up_to for the order) lowers the COD at once and is checked
     * later; a bigger one lowers it only when checked.
     */
    public function addPayment(Order $order, array $p, ?User $by): void
    {
        $method = DB::table('payment_methods')->where('id', $p['method_id'] ?? 0)->first();
        if (! $method) {
            throw ValidationException::withMessages(['advance.method_id' => __('Choose how the customer paid.')]);
        }
        if ($method->requires_trx_id && blank($p['transaction_id'] ?? null)) {
            throw ValidationException::withMessages(['advance.transaction_id' => __('Transaction ID is required for :m.', ['m' => $method->name])]);
        }
        if (! blank($p['transaction_id'] ?? null) && DB::table('order_payments')->where('method_id', $method->id)->where('transaction_id', trim($p['transaction_id']))->exists()) {
            throw ValidationException::withMessages(['advance.transaction_id' => __('This transaction ID was already used on another order.')]);
        }

        $amount = round((float) $p['amount'], 2);
        $type = $p['payment_type'] ?? 'advance';
        $counted = (float) DB::table('order_payments')->where('order_id', $order->id)->where('status', 'pending_verification')->where('counts_now', true)->sum('amount');
        $countsNow = $type === 'advance' && $amount > 0 && $counted + $amount <= (int) settings('payments.trust_up_to');
        $paidOnline = ($p['status'] ?? null) === 'verified'; // the website's payment gateway already confirmed it
        $oldCod = (float) $order->cod_amount;
        try {
            DB::table('order_payments')->insert([
                'order_id' => $order->id, 'payment_type' => $p['payment_type'] ?? 'advance', 'method_id' => $method->id,
                'amount' => round((float) $p['amount'], 2), 'transaction_id' => ($p['transaction_id'] ?? null) ? trim($p['transaction_id']) : null,
                'sender_number' => Phone::normalize($p['sender_number'] ?? null), 'status' => $paidOnline ? 'verified' : 'pending_verification', 'counts_now' => $countsNow,
                'verified_at' => $paidOnline ? now() : null, 'note' => $p['note'] ?? null,
                'received_at' => now(), 'note' => $p['note'] ?? null, 'created_by' => $by?->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Two people typed the same TrxID at the same moment: the database keeps one; the other is told.
            throw ValidationException::withMessages(['advance.transaction_id' => __('This transaction ID was already used on another order.')]);
        }
        if ($order->exists && $order->grand_total !== null) {
            $this->calculator->applyPayments($order->refresh());
            $this->afterPayment($order, $oldCod, $by);
        }
        if ($paidOnline) {
            return;
        }
        app(NotificationService::class)->send('payment_to_check', __('Check payment: :no', ['no' => $order->order_no]),
            __(':m ৳:a, TrxID :t', ['m' => $method->name, 'a' => number_format($amount, 2), 't' => $p['transaction_id'] ?? '-']).($countsNow ? ' '.__('(already lowered the COD)') : ' '.__('(the order waits for this check)')), [
                'link' => route('payments.index'), 'subject' => ['order', $order->id],
                'user_ids' => app(DeskService::class)->managerIds(), // others (e.g. an accounts person) via Settings > Notifications
            ]);
        $this->note($order, 'payment', __('Advance ৳:a via :m (:t) recorded, waiting for verification.', ['a' => number_format((float) $p['amount'], 2), 'm' => $method->name, 't' => $p['transaction_id'] ?? '-']), $by);
    }

    public function verifyPayment(Order $order, int $paymentId, bool $approve, User $by): void
    {
        DB::transaction(function () use ($order, $paymentId, $approve, $by) {
            // Two people pressing Verify at once: the order, then the row, is locked; the second one waits, then finds it already checked.
            Order::whereKey($order->id)->lockForUpdate()->first();
            $payment = DB::table('order_payments')->where('id', $paymentId)->where('order_id', $order->id)->lockForUpdate()->first();
            abort_unless($payment, 404);
            if ($payment->status !== 'pending_verification') {
                throw ValidationException::withMessages(['payment' => __('This payment was already checked by :n.', [
                    'n' => DB::table('users')->where('id', $payment->verified_by)->value('name') ?? __('someone else'),
                ])]);
            }
            if (! $approve && DB::table('order_payments')->where('order_id', $order->id)->where('payment_type', 'refund')->where('status', 'verified')->exists()) {
                throw ValidationException::withMessages(['payment' => __('Money was already given back on this order. Check it with a manager before rejecting the payment.')]);
            }
            $oldCod = (float) $order->fresh()->cod_amount;
            DB::table('order_payments')->where('id', $paymentId)->where('status', 'pending_verification')->update([
                'status' => $approve ? 'verified' : 'rejected', 'verified_by' => $by->id, 'verified_at' => now(), 'updated_at' => now(),
            ]);
            $this->calculator->applyPayments($order->refresh());
            $this->note($order, 'payment', ($approve ? __('Payment ৳:a verified. COD is now ৳:c.', ['a' => $payment->amount, 'c' => $order->cod_amount]) : __('Payment ৳:a rejected (TrxID or amount did not match). COD is now ৳:c.', ['a' => $payment->amount, 'c' => $order->cod_amount])), $by);
            if (! $approve) {
                $this->backOnAdvanceHold($order, $by);
            } elseif ($order->moderator_id && $order->moderator_id !== $by->id) {
                app(NotificationService::class)->send('payment_to_check', __('Payment checked: :no', ['no' => $order->order_no]),
                    __('৳:a, TrxID :t matched.', ['a' => $payment->amount, 't' => $payment->transaction_id ?? '-']), [
                        'link' => route('orders.show', $order), 'subject' => ['order', $order->id], 'user_ids' => [$order->moderator_id], 'only' => true,
                    ]);
            }
            if (! $approve && $order->moderator_id) {
                app(NotificationService::class)->send('payment_to_check', __('Payment rejected: :no', ['no' => $order->order_no]),
                    __('৳:a, TrxID :t did not match. Talk to the customer.', ['a' => $payment->amount, 't' => $payment->transaction_id ?? '-']), [
                        'link' => route('orders.show', $order), 'subject' => ['order', $order->id], 'user_ids' => [$order->moderator_id], 'only' => true,
                    ]);
            }
            $this->afterPayment($order, $oldCod, $by);
        });
    }

    /**
     * The customer confirmed but their advance is still to be checked (bigger than the trust limit): the order waits
     * in On hold as a called advance hold, the moderator's hand is free, and once the payment is checked it goes on to
     * booking by itself (afterPayment); a rejection brings it back to them.
     */
    public function parkForPaymentCheck(Order $order, User $by, ?string $note = null): void
    {
        $this->note($order, 'call', trim(__('Called: customer confirmed. Waiting for the payment check to go on.').($note ? ' · '.$note : '')), $by, ['outcome' => 'confirmed']);
        $reason = (int) DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'advance_wait')->value('id');
        app(OrderStateMachine::class)->transition($order, 'hold', $by, 'user', $reason, __('Waiting for the payment check'));
        $order->forceFill(['hold_note' => __('Customer confirmed. Waiting for the payment check.'), 'hold_note_by' => $by->id, 'hold_note_at' => now()])->save();
    }

    /** A small order (COD up to Settings > Payments) let go without the advance on the moderator's own word, on record. */
    public function selfWaiveAdvance(Order $order, User $by, string $why): void
    {
        $limit = (int) settings('advance.self_waive_up_to');
        if ($limit <= 0 || (float) $order->cod_amount > $limit) {
            throw ValidationException::withMessages(['why' => __('Orders over ৳:l need an admin: use Ask admin.', ['l' => number_format($limit)])]);
        }
        $this->note($order, 'call', __('Called: went without advance on own decision (COD up to ৳:l): :w', ['l' => number_format($limit), 'w' => $why]), $by, ['outcome' => 'self_waived']);
        $order->forceFill(['advance_waiver_note' => $why])->save();
        $this->decideAdvanceWaiver($order, $by, true);
    }

    /** A moderator asks an admin to let an advance-hold order go without the advance. */
    public function requestAdvanceWaiver(Order $order, User $by, string $why): void
    {
        $order->forceFill(['advance_waiver_requested_at' => now(), 'advance_waiver_requested_by' => $by->id, 'advance_waiver_note' => $why])->save();
        // Asked after talking to the customer: it is a call, so the order waits for the admin parked and the hand is
        // free for the next order (it stays theirs; the admin's answer comes back to them).
        $this->note($order, 'call', __('Called: customer asks to go without advance. Asked an admin: :w', ['w' => $why]), $by, ['outcome' => 'waiver_asked']);
        app(NotificationService::class)->send('payment_to_check', __('Without advance? :no', ['no' => $order->order_no]),
            __(':n asks: :w (advance needed ৳:a)', ['n' => $by->name, 'w' => $why, 'a' => number_format((float) $order->advance_required)]), [
                'link' => route('orders.show', $order), 'subject' => ['order', $order->id], 'priority' => 'urgent',
                'user_ids' => app(DeskService::class)->managerIds(),
            ]);
    }

    /**
     * An admin allows (the order goes on) or refuses (it keeps waiting for the advance). Allowed, it goes back
     * to Confirmed when it was confirmed before the hold, or when it was taken in a chat or call (confirmed in
     * that talk) and nothing asks for a person first (a rule's manual review, the same customer's open order).
     * Else to Call.
     */
    public function decideAdvanceWaiver(Order $order, User $by, bool $allow): void
    {
        $asker = $order->advance_waiver_requested_by;
        if ($allow) {
            $order->forceFill(['advance_waived_by' => $by->id, 'advance_waived_at' => now(), 'advance_waiver_requested_at' => null])->save();
            $machine = app(OrderStateMachine::class);
            $to = $this->resumeTarget($order);
            $machine->transition($order, $to, $by, 'user', null,
                __('Allowed without advance by :n', ['n' => $by->name]).($to === 'confirmed' && $machine->heldFrom($order) !== 'confirmed' ? ' · '.__('Confirmed in the chat or call it was taken in') : ''));
        } else {
            $order->forceFill(['advance_waiver_requested_at' => null])->save();
            $this->note($order, 'system', __('Without advance refused by :n: it waits for the advance.', ['n' => $by->name]), $by);
        }
        if ($asker && $asker !== $by->id) {
            app(NotificationService::class)->send('payment_to_check', ($allow ? __('Allowed without advance: :no', ['no' => $order->order_no]) : __('Advance still needed: :no', ['no' => $order->order_no])),
                $allow ? ($to === 'confirmed' ? __(':n allowed it. It goes on to booking.', ['n' => $by->name]) : __(':n allowed it. It is in your Call tab.', ['n' => $by->name])) : __(':n refused. Ask the customer for the delivery charge.', ['n' => $by->name]), [
                    'link' => route('orders.show', $order), 'subject' => ['order', $order->id], 'user_ids' => [$asker], 'only' => true,
                ]);
        }
    }

    /**
     * Items of this order that are out of stock or pre-order here (name => 'out_of_stock' | 'backorder').
     * Such an order cannot be confirmed (go to packaging) unless an admin allows it (stock_waived_at).
     *
     * @return array<string, string>
     */
    public function stockIssues(Order $order): array
    {
        return DB::table('order_items as i')->join('product_variants as v', 'v.id', '=', 'i.variant_id')
            ->where('i.order_id', $order->id)->whereIn('v.availability_status', ['out_of_stock', 'backorder'])->whereNull('i.stock_arrived_at')
            ->pluck('v.availability_status', 'i.name_snapshot')->all();
    }

    /** One SQL condition for lists: an item of the order is out of stock (not only pre-order). */
    public static function stockOutSql(string $alias = 'orders'): string
    {
        return "EXISTS (SELECT 1 FROM order_items so JOIN product_variants sov ON sov.id = so.variant_id WHERE so.order_id = {$alias}.id AND so.stock_arrived_at IS NULL AND sov.availability_status = 'out_of_stock')";
    }

    /**
     * One SQL condition for lists (owner 2026-12-22): nobody talked to the customer since an item of the order became
     * pre-order or out of stock, so they may not know it waits. A call that reached nobody does not count.
     * An order a person made while the item already waited is told: the rest of a split (the customer chose "later"
     * on that call) and an order taken in a chat or call. A website order is not: nobody talked to that customer yet.
     */
    public static function notToldSql(string $alias = 'orders'): string
    {
        $since = "COALESCE((SELECT MAX(ae.created_at) FROM availability_events ae JOIN order_items ti ON ti.variant_id = ae.variant_id
                WHERE ti.order_id = {$alias}.id AND ti.stock_arrived_at IS NULL AND ae.to_status IN ('backorder', 'out_of_stock')), '2000-01-01')";

        return "NOT (({$alias}.split_of_id IS NOT NULL OR {$alias}.created_by IS NOT NULL) AND {$alias}.created_at >= {$since})
            AND NOT EXISTS (SELECT 1 FROM order_notes tn WHERE tn.order_id = {$alias}.id AND tn.note_type = 'call'
            AND tn.body NOT LIKE '%no response%' AND tn.body NOT LIKE '%: No answer%' AND tn.body NOT LIKE '%: Busy or off%' AND tn.body NOT LIKE '%: Wrong number%'
            AND tn.created_at >= {$since})";
    }

    /** One SQL condition for lists (orange flag): the order has an item that is out of stock or pre-order. */
    public static function stockIssueSql(string $alias = 'orders'): string
    {
        return "EXISTS (SELECT 1 FROM order_items si JOIN product_variants sv ON sv.id = si.variant_id WHERE si.order_id = {$alias}.id AND si.stock_arrived_at IS NULL AND sv.availability_status IN ('out_of_stock', 'backorder'))";
    }

    public function requestStockWaiver(Order $order, User $by, string $why): void
    {
        $order->forceFill(['stock_waiver_requested_at' => now(), 'stock_waiver_requested_by' => $by->id, 'stock_waiver_note' => $why])->save();
        $this->note($order, 'system', __('Asked an admin to send it without stock: :w', ['w' => $why]), $by);
        app(NotificationService::class)->send('payment_to_check', __('Without stock? :no', ['no' => $order->order_no]),
            __(':n asks: :w (:i)', ['n' => $by->name, 'w' => $why, 'i' => implode(', ', array_keys($this->stockIssues($order)))]), [
                'link' => route('orders.show', $order), 'subject' => ['order', $order->id], 'priority' => 'urgent',
                'user_ids' => app(DeskService::class)->managerIds(),
            ]);
    }

    /** An admin allows (the order may be confirmed and go to packaging) or refuses (swap, hold or cancel it). */
    public function decideStockWaiver(Order $order, User $by, bool $allow): void
    {
        $asker = $order->stock_waiver_requested_by;
        $order->forceFill($allow ? ['stock_waived_by' => $by->id, 'stock_waived_at' => now(), 'stock_waiver_requested_at' => null] : ['stock_waiver_requested_at' => null])->save();
        $this->note($order, 'system', $allow ? __('Allowed without stock by :n: it may be confirmed.', ['n' => $by->name]) : __('Without stock refused by :n: swap the item, hold or cancel.', ['n' => $by->name]), $by);
        if ($asker && $asker !== $by->id) {
            app(NotificationService::class)->send('payment_to_check', $allow ? __('Allowed without stock: :no', ['no' => $order->order_no]) : __('Stock still needed: :no', ['no' => $order->order_no]),
                $allow ? __(':n allowed it. You can confirm it now.', ['n' => $by->name]) : __(':n refused. Swap the item, hold or cancel.', ['n' => $by->name]), [
                    'link' => route('orders.show', $order), 'subject' => ['order', $order->id], 'user_ids' => [$asker], 'only' => true,
                ]);
        }
    }

    /**
     * Where an order on hold goes when the hold ends (advance allowed, stock back, Resume): Confirmed when it was
     * confirmed before the hold, or when it was taken in a chat or call (confirmed in that talk) and nothing asks
     * for a person first (a rule's manual review, the same customer's open order). Else Call: a website order
     * nobody has confirmed with the customer yet.
     */
    public function resumeTarget(Order $order): string
    {
        if (app(OrderStateMachine::class)->heldFrom($order) === 'confirmed') {
            return 'confirmed';
        }

        return $order->channel !== 'web' && ! $this->askedForReview($order) && ! $this->openDuplicate($order) ? 'confirmed' : 'record_verified';
    }

    /** A verification rule asked for a person to look at this order first (e.g. a blocked customer). */
    private function askedForReview(Order $order): bool
    {
        $run = DB::table('verification_runs')->where('order_id', $order->id)->orderByDesc('id')->first(['outcome', 'matched_rule_id']);

        return $run && $run->outcome === 'manual_review' && $run->matched_rule_id;
    }

    /**
     * The advance this order needed turned out fake (rejected) before the
     * courier was booked: back on the advance hold, with its moderator.
     * Booked already: the COD update at the courier (afterPayment) covers it.
     */
    private function backOnAdvanceHold(Order $order, User $by): void
    {
        $order->refresh();
        $machine = app(OrderStateMachine::class);
        if (! $order->advance_required || $order->advance_waived_at || $order->active_shipment_id
            || ! in_array(OrderStatus::map()[$order->status_id]['key'], ['record_verified', 'no_answer', 'confirmed'], true)
            || (float) $order->advance_verified + 0.001 >= (float) $order->advance_required) {
            return;
        }
        $order->forceFill(['advance_hold_since' => now(), 'advance_reminded_at' => null, 'next_call_at' => null])->save(); // a fresh call, not an old No response wait
        $machine->transition($order, 'hold', null, 'system', app(DeskService::class)->advanceReasonId(), __('Advance rejected: ৳:a needed again', ['a' => number_format((float) $order->advance_required - (float) $order->advance_verified)]));
    }

    /** "Will send the advance by": the call happened, the date is noted, the hold stays. */
    public function advanceWillPayBy(Order $order, User $by, string $date, ?string $why = null): void
    {
        $order->forceFill(['hold_expected_date' => $date, 'hold_date_notified_at' => null, 'next_call_at' => null] + ($why ? ['hold_note' => $why, 'hold_note_by' => $by->id, 'hold_note_at' => now()] : []))->save();
        $this->note($order, 'call', __('Called: will send the advance by :d', ['d' => Carbon::parse($date)->format('d M')]).($why ? ' · '.$why : ''), $by, ['outcome' => 'will_pay']);
    }

    /**
     * The one duplicate rule (order create, booking, the desk): the customer's latest other order that is still
     * open (not final, not cancelled) and was placed within Settings > Orders "duplicate within (hours)".
     */
    public function openDuplicateOf(int $customerId, ?int $exceptOrderId = null): ?object
    {
        $open = array_keys(array_filter(OrderStatus::map(), fn ($s) => ! $s['final'] && $s['key'] !== 'cancelled'));
        // The parts of one order sent in parts (split_of_id) are one order, never each other's duplicate.
        $root = $exceptOrderId ? (DB::table('orders')->where('id', $exceptOrderId)->value('split_of_id') ?: $exceptOrderId) : null;

        return DB::table('orders')->where('customer_id', $customerId)->when($exceptOrderId, fn ($q, $id) => $q->where('id', '!=', $id))
            ->when($root, fn ($q) => $q->where('id', '!=', $root)->where(fn ($w) => $w->whereNull('split_of_id')->orWhere('split_of_id', '!=', $root)))
            ->where('created_at', '>=', now()->subHours((int) settings('orders.duplicate_window_hours')))
            ->whereIn('status_id', $open)->orderByDesc('id')->first(['id', 'order_no', 'created_at']);
    }

    /**
     * Website orders of this customer that nobody paid, confirmed or sent, and whose every item is among $items in the
     * same or a bigger amount, are closed as duplicates: the order that has them all stands.
     *
     * @param  array<int, float>  $items  variant id => qty of the order that stands
     * @param  bool  $smallerOnly  leave a try with the very same items alone
     * @return array<int, string> closed order id => its number
     */
    public function closeCoveredTries(int $customerId, array $items, bool $smallerOnly = false, ?int $exceptId = null, ?string $byNo = null): array
    {
        $tries = $items ? Order::where('customer_id', $customerId)->whereNotNull('website_unpaid_at')->whereNull('active_shipment_id')
            ->when($exceptId, fn ($q, $id) => $q->where('id', '!=', $id))
            ->whereIn('status_id', array_map(fn ($k) => OrderStatus::idFor($k), ['new', 'record_verified', 'no_answer', 'hold']))->get() : collect();
        if ($tries->isEmpty()) {
            return [];
        }
        $lines = DB::table('order_items')->whereIn('order_id', $tries->pluck('id'))->get(['order_id', 'variant_id', 'qty'])->groupBy('order_id');
        $reason = DB::table('status_reasons')->where('reason_type', 'cancel')->where('system_key', 'duplicate')->value('id');
        $closed = [];
        foreach ($tries as $try) {
            $theirs = $lines->get($try->id, collect());
            // A line that is no product cannot be compared: a person decides.
            if ($theirs->isEmpty() || $theirs->contains(fn ($l) => ! $l->variant_id)) {
                continue;
            }
            $had = $theirs->groupBy('variant_id')->map(fn ($r) => round((float) $r->sum('qty'), 3));
            $covered = $had->every(fn ($qty, $v) => round((float) ($items[$v] ?? 0), 3) >= $qty);
            $same = $covered && $had->count() === count($items) && $had->every(fn ($qty, $v) => round((float) $items[$v], 3) == $qty);
            if (! $covered || ($smallerOnly && $same)) {
                continue;
            }
            try {
                app(OrderStateMachine::class)->transition($try, 'cancelled', null, 'system', $reason, $byNo
                    ? __('Not paid on the website, and :no of the same customer has all of these items.', ['no' => $byNo])
                    : __('Not paid on the website, and the customer ordered all of these items again.'));
                $closed[$try->id] = $try->order_no;
            } catch (\Throwable) {
                // stays open, the new order carries its Possible duplicate mark: a person decides
            }
        }

        return $closed;
    }

    /** The order number of another open order of the same customer (openDuplicateOf), if any. */
    public function openDuplicate(Order $order): ?string
    {
        return $this->openDuplicateOf((int) $order->customer_id, $order->id)?->order_no;
    }

    /** Is an advance on this order still waiting for its check without lowering the COD yet? */
    public function hasUncheckedAdvance(Order $order): bool
    {
        return DB::table('order_payments')->where('order_id', $order->id)->where('payment_type', 'advance')
            ->where('status', 'pending_verification')->where('counts_now', false)->exists();
    }

    /**
     * After money came in or a check: the courier must collect the new COD
     * (update it in the courier panel by hand, new label), and an order that
     * only waited for its advance moves on and is booked.
     */
    private function afterPayment(Order $order, float $oldCod, ?User $by): void
    {
        $order->refresh();
        $shipment = $order->active_shipment_id
            ? DB::table('shipments')->where('id', $order->active_shipment_id)->whereNull('cancelled_at')->whereNull('final_at')->first(['id'])
            : null;
        if ($shipment && abs($oldCod - (float) $order->cod_amount) > 0.001 && $by) {
            DB::table('order_amendments')->insert([
                'order_id' => $order->id, 'from_version' => $order->current_version, 'to_version' => $order->current_version,
                'status_at_time_id' => $order->status_id,
                'reason_id' => DB::table('status_reasons')->where('reason_type', 'amendment')->where('system_key', 'payment_cod')->value('id'),
                'edit_class' => 'internal', 'changes' => json_encode(['cod_amount' => [$oldCod, (float) $order->cod_amount]]), 'proposed' => json_encode([]),
                'amount_diff' => round((float) $order->cod_amount - $oldCod, 2), 'requested_by' => $by->id,
                'courier_action' => 'update_cod', 'applied_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            if (in_array($order->status_id, OrderStatus::groupIds('packaging'), true)) {
                app(BookingService::class)->issueLabel($order, $shipment->id, null, __('COD changed by a payment'));
            }
            app(NotificationService::class)->send('cod_update_needed', __('Update the COD of :no at the courier', ['no' => $order->order_no]),
                __('A payment changed the COD from ৳:a to ৳:b. Change it in the courier panel, then press Updated on the order. A new label is ready.', ['a' => $oldCod, 'b' => $order->cod_amount]), [
                    'link' => route('orders.show', $order), 'subject' => ['order', $order->id], 'priority' => 'urgent',
                    'user_ids' => array_values(array_filter([$order->moderator_id, ...app(DeskService::class)->managerIds()])),
                ]);
        }

        // Held only for the advance: the money is in (or counts), so it goes on and is booked.
        $advanceHold = DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'advance_wait')->value('id');
        $machine = app(OrderStateMachine::class);
        if (OrderStatus::map()[$order->status_id]['key'] === 'hold' && (int) $order->hold_reason_id === (int) $advanceHold
            && (float) $order->advance_verified > 0 && $machine->advanceSettled($order) && ! $this->hasUncheckedAdvance($order) && ! $order->taken_back_at) {
            // Where it goes is the one hold rule (resumeTarget): held after Confirmed, or taken in a chat or call
            // (confirmed in that talk): on to booking. A website order already called while asking for the advance
            // goes on too; not called yet: to Call (address check, upsell). Same customer with another open order:
            // never booked by itself (two parcels, two charges); the moderator confirms by hand ("merge first?").
            $called = $order->channel === 'web' && DB::table('order_notes')->where('order_id', $order->id)->where('note_type', 'call')->exists();
            $duplicate = $this->openDuplicate($order);
            // Out of stock or pre-order (and no admin allowed it): to Call, never to booking by itself.
            $short = $order->stock_waived_at ? [] : $this->stockIssues($order);
            $machine->transition($order, ($this->resumeTarget($order) === 'confirmed' || $called) && ! $duplicate && ! $short ? 'confirmed' : 'record_verified', null, 'rule', null,
                $duplicate ? __('Advance received. Same customer has :no open: merge or confirm by hand.', ['no' => $duplicate])
                    : ($short ? (in_array('out_of_stock', $short, true)
                        ? __('Advance received, but out of stock: :i. Change the item, hold it, or ask an admin.', ['i' => implode(', ', array_keys($short))])
                        // Only a pre-order item (owner 2026-12-22): one call to say the days, then Confirm puts it in Pre-order.
                        : __('Advance received. Pre-order item: :i. Tell the customer the days, then Confirm: it waits in Pre-order.', ['i' => implode(', ', array_keys($short))]))
                    : __('Advance received')));
        }
    }

    /** @return list<array> order_items rows with snapshots and weights */
    public function buildItems(array $rows, ?User $by, bool $trustGivenPrice, array $alreadyOnOrder = []): array
    {
        $rows = array_values(array_filter($rows, fn ($r) => ! empty($r['variant_id']) && (float) ($r['qty'] ?? 0) > 0));
        if ($rows === []) {
            throw ValidationException::withMessages(['items' => __('Add at least one product.')]);
        }

        $onlineId = DB::table('price_lists')->where('system_key', 'online')->value('id');
        $variants = ProductVariant::with(['product:id,name,packs', 'prices' => fn ($q) => $q->where('price_list_id', $onlineId)])
            ->whereIn('id', array_column($rows, 'variant_id'))->get()->keyBy('id');
        $mayOverride = $trustGivenPrice || $by?->can('orders.approve');

        return array_map(function ($r) use ($variants, $mayOverride, $trustGivenPrice, $alreadyOnOrder, $by) {
            $v = $variants[$r['variant_id']] ?? throw ValidationException::withMessages(['items' => __('A product in this order no longer exists.')]);
            // A line already on the order may stay even if the item has since gone out of stock.
            if (! $trustGivenPrice && $v->availability_status === 'out_of_stock' && ! in_array($v->id, $alreadyOnOrder, true)) {
                throw ValidationException::withMessages(['items' => __(':p is out of stock.', ['p' => $v->product->name.' · '.$v->name])]);
            }
            $listPrice = (float) ($v->prices->first()?->effective() ?? 0);
            $price = $mayOverride && isset($r['unit_price']) && $r['unit_price'] !== '' ? (float) $r['unit_price'] : $listPrice;
            $qty = round((float) $r['qty'], 3);
            $discount = round((float) ($r['line_discount'] ?? 0), 2);
            if (! $trustGivenPrice && ! empty($r['custom'])) {
                return $this->customItem($v, $r, $by);
            }

            return [
                'variant_id' => $v->id,
                'name_snapshot' => Units::itemName($v->product->name, $v->name),
                'sku_snapshot' => $v->sku,
                'unit' => $v->unit,
                'qty' => $qty,
                'unit_price' => $price,
                'line_discount' => $discount,
                'line_total' => round(max(0, $qty * $price - $discount), 2),
                'weight_g' => Units::weight((float) $qty, $v->unit, $v->weight_g),
            ];
        }, $rows);
    }

    /**
     * A line in another amount than the item's listed size (owner 2026-12-01), for any order and any product, by
     * whoever makes or edits the order: they type the amount, its unit and the price of the line, and their name
     * stays on it. The line's qty is kept in the item's own unit (3 kg of a 250 g item = 12), so stock, cost and
     * the reports count it as they count any line; the name says what was asked for. A pack (box, bag...) whose
     * content the product does not know yet is told here once and remembered on the product.
     */
    private function customItem(ProductVariant $v, array $r, ?User $by): array
    {
        $unit = (string) ($r['custom_unit'] ?? '');
        $amount = (float) ($r['custom_qty'] ?? 0);
        $total = round((float) ($r['custom_price'] ?? -1), 2);
        if ($amount <= 0 || ! isset(Units::CUSTOM[$unit])) {
            throw ValidationException::withMessages(['items' => __(':p: type the custom amount and pick its unit.', ['p' => $v->product->name])]);
        }
        if (! isset($r['custom_price']) || $r['custom_price'] === '' || $total < 0) {
            throw ValidationException::withMessages(['items' => __(':p: type the price of the custom size.', ['p' => $v->product->name])]);
        }
        $packs = (array) ($v->product->packs ?? []);
        if (in_array($unit, Units::PACKS, true) && (float) ($r['pack_qty'] ?? 0) > 0 && in_array($r['pack_of'] ?? null, Units::PACK_OF, true)) {
            $packs[$unit] = ['qty' => round((float) $r['pack_qty'], 3), 'of' => $r['pack_of']];
            if ($packs != (array) ($v->product->packs ?? [])) {
                DB::table('products')->where('id', $v->product_id)->update(['packs' => json_encode($packs)]);
                $v->product->packs = $packs;
            }
        }
        try {
            $qty = Units::customQty($amount, $unit, $v, $packs);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['items' => $v->product->name.': '.$e->getMessage()]);
        }
        // The price is of the whole line. A price per item cannot always say it to the paisa (1000 / 3), so it is
        // rounded up and the few paisa over are taken off as the line's discount: the line total is what was typed.
        $price = ceil(round($total / $qty, 6) * 100) / 100;
        // The listed size is not what is sold (owner 2026-12-03: "1kg · 250 g" read as both): a variant that is only a size
        // ("1kg", "500 gm") is left out of the name, the custom amount takes its place. A variant that is not a size stays.
        $variant = $v->name !== 'Default' && ! Units::sizeFromName($v->name) ? ' · '.$v->name : '';

        return [
            'variant_id' => $v->id,
            'name_snapshot' => mb_substr($v->product->name.$variant, 0, 200).' · '.Units::customLabel($amount, $unit).' ('.__('custom').')',
            'sku_snapshot' => $v->sku,
            'unit' => $v->unit,
            'qty' => $qty,
            'unit_price' => $price,
            'line_discount' => round(max(0, $qty * $price - $total), 2),
            'line_total' => $total,
            'weight_g' => Units::weight($qty, $v->unit, $v->weight_g),
            'custom_qty' => round($amount, 3), 'custom_unit' => $unit, 'custom_by' => $by?->id, 'custom_at' => now()->toDateTimeString(),
        ];
    }

    /** Append-only full snapshot of the order as it is now. */
    public function snapshot(Order $order, int $version, ?int $userId): void
    {
        DB::table('order_versions')->insert([
            'order_id' => $order->id,
            'version_no' => $version,
            'items_snapshot' => json_encode(DB::table('order_items')->where('order_id', $order->id)
                ->get(['variant_id', 'name_snapshot', 'sku_snapshot', 'unit', 'qty', 'unit_price', 'line_discount', 'line_total'])),
            'totals_snapshot' => json_encode($order->only(['subtotal', 'discount_total', 'delivery_charge', 'grand_total', 'advance_verified', 'cod_amount'])),
            'shipping_snapshot' => json_encode($order->only(['ship_name', 'ship_phone', 'ship_alt_phone', 'ship_address', 'ship_district', 'ship_thana', 'zone_id'])),
            'created_by' => $userId,
            'created_at' => now(),
        ]);
    }

    private function openAssignment(Order $order, int $userId, string $how, ?int $by, ?int $reasonId = null): void
    {
        DB::table('order_assignments')->insert([
            'order_id' => $order->id, 'user_id' => $userId, 'role' => 'moderator', 'how' => $how,
            'assigned_by' => $by, 'reason_id' => $reasonId, 'started_at' => now(),
        ]);
        $this->notifications->settle('new_order', 'order', $order->id); // someone has it: nothing left to take
    }
}
