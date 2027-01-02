<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\ProductVariant;
use App\Services\NotificationService;
use App\Support\Phone;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Turns a stored WooCommerce order webhook (integration_inbox row) into an
 * IQS order. Idempotent: an inbox row is processed once, and a Woo order id
 * already imported is never created twice. Prices, discounts and delivery
 * charge are what the customer saw on the website.
 */
class WooOrderIntake
{
    public function __construct(
        private OrderService $orders,
        private OrderStateMachine $machine,
        private NotificationService $notifications,
    ) {}

    public function process(int $inboxId): ?Order
    {
        $inbox = DB::table('integration_inbox')->where('id', $inboxId)->first();
        if (! $inbox || $inbox->status === 'processed') {
            return null;
        }
        $p = json_decode($inbox->payload, true);

        // Webhooks of one order are handled one at a time, in arrival order, whatever Woo sends in parallel.
        return Cache::lock('woo:order:'.$p['id'], 30)->block(15, function () use ($inboxId, $p) {
            try {
                $existing = Order::where('channel', 'web')->where('external_ref', (string) $p['id'])->first();
                if ($existing) {
                    $this->update($existing, $p);
                    $this->finish($inboxId, 'processed', null, $existing->id);

                    return $existing;
                }
                // Only an order the website considers placed, or one the customer did not finish paying at the gateway
                // (pending). Most pay within minutes, so a pending one waits first; after that it comes in for a call.
                $status = strtolower((string) ($p['status'] ?? ''));
                $unpaid = $status === 'pending';
                if (! in_array($status, self::PLACED, true) && ! ($unpaid && self::waitedForPayment($p))) {
                    $this->finish($inboxId, 'ignored', "website status '{$status}'");

                    return null;
                }
                // Orders placed before IQS took over stay on the website (they were handled there).
                $from = (string) settings('website.orders_from');
                if ($from !== '' && ! empty($p['date_created']) && \Illuminate\Support\Carbon::parse($p['date_created'])->lt(\Illuminate\Support\Carbon::parse($from))) {
                    $this->finish($inboxId, 'ignored', "placed before {$from}");

                    return null;
                }

                $order = DB::transaction(fn () => $this->create($p, $unpaid));
                $this->finish($inboxId, 'processed', null, $order->id);
                if (OrderStatus::map()[$order->refresh()->status_id]['key'] === 'cancelled') {
                    return $order; // not paid, and the customer's other order already has the same items: nothing to call about
                }
                app(VerificationEngine::class)->run($order);
                if ($status === 'call-verified') {
                    $this->calledOnWebsite($order->fresh());
                }
                // Given to a free person right away (Settings), after the website has its answer.
                if (settings('desk.assign_on_arrival')) {
                    app()->terminating(fn () => app(DeskService::class)->autoAssign());
                }

                return $order;
            } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
                // Made a moment ago by another path (the per-order lock was lost): the database kept one; update that one.
                $existing = Order::where('channel', 'web')->where('external_ref', (string) $p['id'])->first();
                if (! $existing) {
                    $this->failed($inboxId, $p, $e);

                    return null;
                }
                $this->update($existing, $p);
                $this->finish($inboxId, 'processed', null, $existing->id);

                return $existing;
            } catch (Throwable $e) {
                $this->failed($inboxId, $p, $e);

                return null;
            }
        });
    }

    /**
     * Website statuses that mean "this is an order" (the rest: pending, failed, cancelled, checkout-draft, trash).
     * The IQS main site gives a new checkout order "record-verified" (its order guard) and staff there mark
     * "call-verified" after calling, and "paid-by-bkash" once the customer paid by bKash: all are real orders.
     */
    private const PLACED = ['processing', 'on-hold', 'completed', 'record-verified', 'call-verified', 'paid-by-bkash'];

    /** A website order waiting at the gateway comes in only after this many minutes without its money. */
    public const UNPAID_WAIT_MINUTES = 15;

    /** Has a pending website order waited long enough for its payment? No time on it = not known, so not yet. */
    public static function waitedForPayment(array $p): bool
    {
        $made = filled($p['date_created_gmt'] ?? null) ? \Illuminate\Support\Carbon::parse($p['date_created_gmt'], 'UTC')
            : (filled($p['date_created'] ?? null) ? \Illuminate\Support\Carbon::parse($p['date_created']) : null);

        return $made !== null && $made->lte(now()->subMinutes(self::UNPAID_WAIT_MINUTES));
    }

    /** Already called and verified on the website: confirmed here too when the checks passed, else a note for the desk. */
    private function calledOnWebsite(Order $order): void
    {
        $note = __('Called and verified on the website before it reached IQS.');
        if (OrderStatus::map()[$order->status_id]['key'] !== 'record_verified') {
            $this->orders->note($order, 'system', $note.' '.__('Not confirmed here: it waits for the checks above.'), null);

            return;
        }
        try {
            $this->machine->transition($order, 'confirmed', null, 'webhook', null, $note);
            // While the website still books its own called orders, the courier is not booked again from here.
            if (! settings('courier.book_website_called')) {
                DB::table('orders')->where('id', $order->id)->where('booking_state', 'queued')->update(['booking_state' => 'none']);
                $this->orders->note($order, 'system', __('Booked on the website: not booked from here.'), null);
            }
        } catch (Throwable $e) {
            $this->orders->note($order, 'system', $note.' '.__('Could not confirm it here: :m', ['m' => $e->getMessage()]), null);
        }
    }

    private function failed(int $inboxId, array $p, Throwable $e): void
    {
        try {
            $this->finish($inboxId, 'failed', $e->getMessage());
            $this->notifications->send('sync_failed', __('Website order #:id could not be imported', ['id' => $p['id'] ?? '?']), mb_substr($e->getMessage(), 0, 400), [
                'link' => route('settings.integrations'), 'group_key' => 'woo_intake_failed',
            ]);
        } catch (Throwable) {
            // telling failed too: the inbox row still says failed
        }
    }

    private function create(array $p, bool $unpaid = false): Order
    {
        $billing = $p['billing'] ?? [];
        $shipping = array_filter($p['shipping'] ?? []);
        $phone = Phone::normalize($billing['phone'] ?? null) ?? Phone::normalize($shipping['phone'] ?? null);
        if (! $phone) {
            throw new \RuntimeException('No valid Bangladesh phone number on the website order ('.($billing['phone'] ?? 'empty').').');
        }

        $addr = $shipping['address_1'] ?? null ? $shipping : $billing;
        $line = trim(implode(', ', array_filter([$addr['address_1'] ?? null, $addr['address_2'] ?? null])));
        $city = trim((string) ($addr['city'] ?? ''));
        $state = trim((string) ($addr['state'] ?? ''));
        $zoneKey = str_contains(strtolower($city.' '.$state), 'dhaka') ? 'inside_dhaka' : 'outside_dhaka';

        [$items, $outOfStock] = $this->items($p['line_items'] ?? []);
        $meta = collect($p['meta_data'] ?? [])->pluck('value', 'key');
        // An ad's name arrives with + for each space: read as the name was typed.
        $plain = fn ($v) => is_string($v) && $v !== '' ? str_replace('+', ' ', $v) : null;

        $order = $this->orders->create([
            'channel' => 'web',
            'external_ref' => (string) $p['id'],
            'phone' => $phone,
            'name' => trim(($addr['first_name'] ?? $billing['first_name'] ?? '').' '.($addr['last_name'] ?? $billing['last_name'] ?? '')) ?: $phone,
            'address_line' => $line ?: ($city ?: 'Address not given'),
            'district' => $state ?: null,
            'thana' => $city ?: null,
            'zone_id' => DB::table('delivery_zones')->where('system_key', $zoneKey)->value('id'),
            'items' => $items,
            'order_discount' => 0,
            'delivery_charge' => (float) ($p['shipping_total'] ?? 0),
            'customer_note' => ($p['customer_note'] ?? '') ?: null,
            'fbp' => $meta['_fbp'] ?? null,
            'fbc' => $meta['_fbc'] ?? null,
            // The whole attribution the website kept, so the source is told from all of it (ad ids, the first page's address).
            'utm' => array_filter([
                'source' => $meta['_wc_order_attribution_utm_source'] ?? null,
                'medium' => $meta['_wc_order_attribution_utm_medium'] ?? null,
                'campaign' => $plain($meta['_wc_order_attribution_utm_campaign'] ?? null),
                'content' => $plain($meta['_wc_order_attribution_utm_content'] ?? null),
                'term' => $plain($meta['_wc_order_attribution_utm_term'] ?? null),
                'id' => $meta['_wc_order_attribution_utm_id'] ?? null,
                'source_type' => $meta['_wc_order_attribution_source_type'] ?? null,
                'referrer' => $meta['_wc_order_attribution_referrer'] ?? null,
                'entry' => $meta['_wc_order_attribution_session_entry'] ?? null,
                'device' => $meta['_wc_order_attribution_device_type'] ?? null,
            ]) ?: null,
            'source_campaign' => $plain($meta['_wc_order_attribution_utm_campaign'] ?? null),
            'ad_code' => $plain($meta['_wc_order_attribution_utm_content'] ?? null), // the ad's name, when the ad's link carries utm_content
            'website_unpaid' => $unpaid,
        ], null, 'webhook');

        $this->orders->note($order, 'system', __('Imported from website order #:n (:m).', ['n' => $p['number'] ?? $p['id'], 'm' => $p['payment_method_title'] ?? $p['payment_method'] ?? 'COD']), null);
        $this->payment($order, $p, $meta);
        $order->forceFill(['external_status' => strtolower((string) ($p['status'] ?? '')), 'external_paid_at' => $this->paidAt($p), 'external_total' => (float) ($p['total'] ?? 0)])->save();

        if ((float) ($p['total'] ?? 0) && abs((float) $p['total'] - (float) $order->grand_total) > 0.5) {
            $this->orders->note($order, 'system', __('Website total was ৳:w, IQS computed ৳:i. Please check.', ['w' => $p['total'], 'i' => $order->grand_total]), null);
        }

        // Sync delay: an item that is out of stock here is not held: the order goes through Verify and Call with an
        // orange flag, and it cannot be confirmed unless the item is swapped or an admin allows it (OrderStateMachine).
        if ($outOfStock) {
            $this->orders->note($order, 'system', __('Out of stock in T5 CRM: :i. Swap it, hold the order, or ask an admin.', ['i' => implode(', ', $outOfStock)]), null);
        }

        if ($unpaid) {
            $this->orders->note($order, 'system', __('Not paid on the website: the customer chose :m and did not finish paying. Call and ask: pay again, or cash on delivery? If the money comes later, it is added to this same order.', ['m' => $p['payment_method_title'] ?? $p['payment_method'] ?? __('online payment')]), null);
            // The customer's other open order already has the same items (ordered again, or ordered first): this try adds nothing.
            if ($order->is_duplicate_flag && $order->duplicate_items === 'same') {
                try {
                    $this->machine->transition($order, 'cancelled', null, 'system',
                        DB::table('status_reasons')->where('reason_type', 'cancel')->where('system_key', 'duplicate')->value('id'),
                        __('Not paid on the website, and :no of the same customer has the same items.', ['no' => $order->duplicate_of_no]));
                } catch (Throwable) {
                    // stays New with its Possible duplicate mark: a person decides
                }
            }
        }

        return $order;
    }

    /** @return array{0: list<array>, 1: list<string>} items and names of out-of-stock ones */
    /**
     * Money already paid on the website. Paid through a gateway (WooCommerce
     * says date_paid): verified. Only a TrxID typed by the customer (manual
     * bKash, order on hold): to check on the Payments page. Cash on delivery: none.
     */
    private function payment(Order $order, array $p, \Illuminate\Support\Collection $meta): void
    {
        $gateway = $this->gateway($p);
        if ($gateway === ' ' || str_contains($gateway, 'cod') || str_contains($gateway, 'cash on delivery')) {
            return;
        }
        // SSLCommerz first: its title on the website names card and bank too, and its money is counted on its own.
        $methodKey = collect(['sslcommerz', 'bkash', 'nagad', 'rocket', 'bank', 'card'])->first(fn ($k) => str_contains($gateway, $k)) ?? 'card';
        $methodId = DB::table('payment_methods')->where('system_key', $methodKey)->value('id');
        $trx = trim((string) ($p['transaction_id'] ?? '')) ?: (string) ($meta->first(fn ($v, $k) => is_scalar($v) && preg_match('/trx|transaction/i', (string) $k)) ?? '');
        // Verified only when a gateway that confirms money itself says paid. A manual method (send money,
        // TrxID typed by the customer) is checked in IQS, whatever status the website is given later.
        $paid = $this->paidAt($p) !== null && $this->onlineGateway($gateway);
        if (! $methodId || (! $paid && $trx === '')) {
            return;
        }
        $total = (float) ($p['total'] ?? 0);
        if ($paid && abs($total - (float) $order->grand_total) > 1) {
            $this->orders->note($order, 'system', __('Website paid ৳:w but the order total here is ৳:t. Check the difference.', ['w' => number_format($total, 2), 't' => number_format((float) $order->grand_total, 2)]), null);
        }
        try {
            $this->orders->addPayment($order->refresh(), [
                'payment_type' => 'advance', 'method_id' => $methodId, 'amount' => (float) ($p['total'] ?? 0), 'transaction_id' => $trx ?: null,
                'status' => $paid ? 'verified' : null,
                'note' => $paid ? __('Paid on the website') : __('TrxID typed on the website; amount = website total, check it'),
            ], null);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->orders->note($order, 'system', __('Website payment not added: :e', ['e' => collect($e->errors())->flatten()->first()]), null);
        }
    }

    private function gateway(array $p): string
    {
        return strtolower((string) ($p['payment_method'] ?? '').' '.($p['payment_method_title'] ?? ''));
    }

    private function onlineGateway(string $gateway): bool
    {
        foreach (array_filter(array_map('trim', explode(',', strtolower((string) settings('payments.online_gateways'))))) as $name) {
            if (str_contains($gateway, $name)) {
                return true;
            }
        }

        return false;
    }

    private function paidAt(array $p): ?\Illuminate\Support\Carbon
    {
        $raw = $p['date_paid_gmt'] ?? $p['date_paid'] ?? null;

        return filled($raw) ? \Illuminate\Support\Carbon::parse($raw) : null;
    }

    /**
     * A later webhook of an order IQS already has. Only real changes act, once:
     *  - became paid at an online gateway: a verified payment (the advance hold releases itself);
     *  - cancelled / refunded on the website: cancelled here only while nobody called and nothing is
     *    booked, otherwise the moderator is told and decides;
     *  - anything else (items, address edited on the website): IQS owns the order, a note only.
     */
    private function update(Order $order, array $p): void
    {
        $status = strtolower((string) ($p['status'] ?? ''));
        $paidAt = $this->paidAt($p);
        $total = (float) ($p['total'] ?? 0);
        $before = ['status' => $order->external_status, 'paid' => $order->external_paid_at, 'total' => $order->external_total];
        $wasUnpaid = $order->website_unpaid_at !== null;
        $paidNow = $paidAt && ! $before['paid'] && $this->onlineGateway($this->gateway($p));

        // Paid at the gateway now, or given a real status on the website (staff there, a manual method): an order like any other.
        // (A status we sent there ourselves comes back as the same status: that is no news.)
        if ($paidNow || ($wasUnpaid && in_array($status, self::PLACED, true) && $before['status'] !== $status)) {
            if ($paidNow) {
                $this->closeOtherTries($order); // the customer tried several times and paid this one
                $this->reopenPaid($order);
            }
            if ($wasUnpaid) {
                $order->forceFill(['website_unpaid_at' => null])->save();
                app(\App\Services\Tracking\TrackingService::class)->handle($order, 'order_created'); // held back while it was unpaid
            }
            $this->payment($order->refresh(), $p, collect($p['meta_data'] ?? [])->pluck('value', 'key'));
            if (OrderStatus::map()[$order->fresh()->status_id]['key'] === 'new') {
                app(VerificationEngine::class)->run($order->fresh()); // the rules may now pass it
            }
        }

        if ($wasUnpaid && ! $paidNow && $status === 'cancelled' && $before['status'] !== $status) {
            // The website closed its own unpaid order (its timer, or the customer left the payment page): the try stays here for a call.
            $this->orders->note($order, 'system', __('The website closed its unpaid order. It stays here: call the customer, or cancel it here.'), null);
        } elseif (in_array($status, ['cancelled', 'refunded', 'trash'], true) && $before['status'] !== $status) {
            $this->websiteCancelled($order->fresh(), $status);
        } elseif ($before['status'] !== null && $before['total'] !== null && abs($total - (float) $before['total']) > 0.01) {
            $this->orders->note($order, 'system', __('Edited on the website after import (total ৳:a, was ৳:b). This order is managed here; the website change was not applied.', ['a' => number_format($total, 2), 'b' => number_format((float) $before['total'], 2)]), null);
        }

        $order->forceFill(['external_status' => $status, 'external_paid_at' => $paidAt ?? $before['paid'], 'external_total' => $total])->save();
    }

    /**
     * The customer paid this order: their other website tries for the same items that nobody paid or confirmed
     * are closed as duplicates, so one order stands however many times they tried.
     */
    private function closeOtherTries(Order $order): void
    {
        $others = Order::where('customer_id', $order->customer_id)->where('id', '!=', $order->id)->whereNotNull('website_unpaid_at')->pluck('id')
            ->filter(fn ($id) => $this->orders->unpaidTry((int) $id))->values()->all();
        if (! $others) {
            return;
        }
        $mine = DB::table('order_items')->where('order_id', $order->id)->whereNotNull('variant_id')->get(['variant_id', 'qty'])
            ->groupBy('variant_id')->map(fn ($r) => $r->sum('qty'))->all();
        $same = app(DuplicateCheck::class)->compare($mine, $order->ship_address.' '.$order->ship_thana, $others)->filter(fn ($m) => $m['items'] === 'same')->keys();
        $reason = DB::table('status_reasons')->where('reason_type', 'cancel')->where('system_key', 'duplicate')->value('id');
        foreach ($same as $id) {
            try {
                $this->machine->transition(Order::findOrFail($id), 'cancelled', null, 'system', $reason,
                    __('The customer paid :no for the same items on the website.', ['no' => $order->order_no]));
            } catch (Throwable) {
                // stays open: the notice below names it when this order had been cancelled, else its Possible duplicate mark shows
            }
        }
    }

    /**
     * The money came for an order already cancelled here (nobody reached the customer, or they ordered again):
     * it is opened again so the money is not lost, and its moderator or the managers are told to look.
     */
    private function reopenPaid(Order $order): void
    {
        if (OrderStatus::map()[$order->status_id]['key'] !== 'cancelled') {
            return;
        }
        try {
            $this->machine->transition($order, 'new', null, 'webhook',
                DB::table('status_reasons')->where('reason_type', 'status')->where('system_key', 'reopen_customer')->value('id'),
                __('Paid on the website after it was cancelled here.'));
        } catch (Throwable $e) {
            $this->orders->note($order, 'system', __('Paid on the website, but it could not be opened again here: :m', ['m' => $e->getMessage()]), null);
        }
        $other = $this->orders->openDuplicate($order->fresh());
        $body = $other
            ? __('The customer also has :no open. Check both before sending, so one parcel goes.', ['no' => $other])
            : __('It was cancelled here before the money came. It is open again: check it and go on.');
        $this->orders->note($order, 'system', __('Paid on the website after it was cancelled here.').' '.$body, null);
        $this->notifications->send('sync_failed', __('Paid after cancel: :no', ['no' => $order->order_no]), $body, [
            'link' => route('orders.show', $order), 'subject' => ['order', $order->id], 'priority' => 'urgent',
            'user_ids' => array_filter([$order->moderator_id]) ?: app(DeskService::class)->managerIds(),
        ]);
    }

    private function websiteCancelled(Order $order, string $status): void
    {
        $key = OrderStatus::map()[$order->status_id]['key'];
        $called = DB::table('order_notes')->where('order_id', $order->id)->where('note_type', 'call')->exists();
        $untouched = ! $called && ! $order->active_shipment_id && in_array($key, ['new', 'record_verified', 'no_answer', 'hold'], true);
        if ($untouched) {
            $reason = DB::table('status_reasons')->where('reason_type', 'cancel')->where('system_key', 'website_cancelled')->value('id');
            $this->machine->transition($order, 'cancelled', null, 'webhook', $reason, __('Cancelled on the website (:s)', ['s' => $status]));

            return;
        }
        $this->orders->note($order, 'system', __('The customer :s this order on the website. Already :k here: decide what to do.', ['s' => $status === 'refunded' ? 'refunded' : 'cancelled', 'k' => strtolower(OrderStatus::map()[$order->status_id]['name'])]), null);
        $this->notifications->send('sync_failed', __(':s on the website: :no', ['s' => ucfirst($status), 'no' => $order->order_no]),
            __('Already :k here. Cancel it (and the parcel at the courier) if the customer really does not want it.', ['k' => strtolower(OrderStatus::map()[$order->status_id]['name'])]), [
                'link' => route('orders.show', $order), 'subject' => ['order', $order->id], 'priority' => 'urgent',
                'user_ids' => array_filter([$order->moderator_id]) ?: app(DeskService::class)->managerIds(),
            ]);
    }

    private function items(array $lines): array
    {
        if ($lines === []) {
            throw new \RuntimeException('The website order has no products.');
        }

        $items = [];
        $outOfStock = [];
        foreach ($lines as $l) {
            $variantId = DB::table('channel_product_links')->where('channel', 'woocommerce')
                ->where('external_product_id', (string) $l['product_id'])
                ->where(fn ($q) => ! empty($l['variation_id'])
                    ? $q->where('external_variant_id', (string) $l['variation_id'])
                    : $q->whereNull('external_variant_id'))
                ->value('variant_id')
                ?? (! empty($l['sku']) ? ProductVariant::where('sku', $l['sku'])->value('id') : null);

            if (! $variantId) {
                throw new \RuntimeException("Unknown product on the website order: {$l['name']} (SKU ".($l['sku'] ?: '-').'). Import products first.');
            }

            $qty = (float) $l['quantity'];
            $subtotal = (float) ($l['subtotal'] ?? $l['total']);
            $total = (float) $l['total'];
            $items[] = [
                'variant_id' => $variantId,
                'qty' => $qty,
                'unit_price' => $qty > 0 ? round($subtotal / $qty, 2) : 0,
                'line_discount' => round(max(0, $subtotal - $total), 2),
            ];

            if (ProductVariant::whereKey($variantId)->value('availability_status') === 'out_of_stock') {
                $outOfStock[] = $l['name'];
            }
        }

        return [$items, $outOfStock];
    }

    private function finish(int $inboxId, string $status, ?string $error, ?int $orderId = null): void
    {
        DB::table('integration_inbox')->where('id', $inboxId)->update([
            'status' => $status, 'error' => $error, 'order_id' => $orderId, 'processed_at' => now(),
        ]);
    }
}
