<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\User;
use App\Services\Catalog\StockService;
use App\Services\NotificationService;
use App\Support\Units;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Exchange and refund after delivery (owner 2026-12-05).
 *
 * Someone on the order asks (which pieces, why, who pays the delivery, do the old pieces come back); a manager or
 * owner approves (their own request is approved at once).
 *   Exchange: a new order for the same pieces, linked by orders.exchange_of_id, paid by an "Exchange" credit worth
 *             the pieces, so the customer pays only the delivery (unless we pay it) or a difference if the items
 *             are changed on it. Once approved it is confirmed by itself and goes to booking and packaging (owner
 *             2026-12-06: the customer asked for it, so no verification and no call); only when the customer wants a
 *             different item or size (change_items) does it wait at Record verified for the person who asked.
 *   Refund:   the amount is owed on the order (OrderCalculator::applyPayments) and paid out on Payments > Refunds:
 *             give back (method, TrxID) or keep as the customer's credit.
 * Money never goes back twice (owner 2026-12-06): a refund is at most what the chosen pieces were sold for (and the
 * delivery charge, once); the worth of exchanged pieces leaves the first order's refundable money and sits on the
 * exchange order; an exchange whose new parcel was cancelled or came back did not happen (undone()).
 * A parcel delivered in part must have its returned pieces received first, so only kept pieces can be asked for.
 * Old pieces that come back are marked here: Good goes on the shelf, Damaged does not.
 * Money and stock stay right in Analysis (OrderProfit): the credit is not revenue, good pieces back lower the cost.
 */
class AfterSaleService
{
    public const STATES = ['delivered', 'partial_delivered'];

    public const REASONS = ['problem' => 'Product had a problem', 'not_liked' => 'Customer did not like it', 'other' => 'Other'];

    public function __construct(
        private OrderService $orders,
        private OrderCalculator $calculator,
        private OrderStateMachine $machine,
        private StockService $stock,
        private NotificationService $notifications,
    ) {}

    /**
     * Pieces of each line that can still be exchanged or refunded: delivered, less earlier open or approved cases
     * (an exchange whose new parcel never reached the customer gives its pieces back, see undone()).
     * unit is what the customer paid for one piece: the line's price less its share of the order's discount
     * (exact is the same, unrounded, for adding up).
     */
    public function openQty(Order $order): array
    {
        $lines = DB::table('order_items')->where('order_id', $order->id)->get(['id', 'qty', 'line_total', 'name_snapshot', 'variant_id']);
        $back = DB::table('return_items')->where('order_id', $order->id)->where('condition', '<>', 'kept')->groupBy('order_item_id')->selectRaw('order_item_id, SUM(qty) as n')->pluck('n', 'order_item_id');
        $taken = DB::table('after_sale_items as i')->join('after_sales as a', 'a.id', '=', 'i.after_sale_id')->where('a.order_id', $order->id)
            ->where('a.status', '<>', 'rejected')->whereNotIn('a.id', $this->undone($order->id)->pluck('id'))
            ->groupBy('i.order_item_id')->selectRaw('i.order_item_id, SUM(i.qty) as n')->pluck('n', 'order_item_id');
        // Items the customer paid for (after every discount) over the lines' own prices: 1 unless the order has a discount of its own.
        $listed = (float) $lines->sum('line_total');
        $share = $listed > 0 ? min(1, max(0, (float) $order->grand_total - (float) $order->delivery_charge) / $listed) : 0;

        return $lines->mapWithKeys(function ($l) use ($back, $taken, $share) {
            $exact = (float) $l->qty > 0 ? (float) $l->line_total / (float) $l->qty * $share : 0;

            return [$l->id => [
                'name' => $l->name_snapshot, 'variant_id' => $l->variant_id, 'unit' => round($exact, 2), 'exact' => round($exact, 6),
                'open' => max(0, round((float) $l->qty - (float) ($back[$l->id] ?? 0) - (float) ($taken[$l->id] ?? 0), 3)),
            ]];
        })->all();
    }

    /**
     * Approved exchanges of this order whose new parcel never reached the customer (its order was cancelled or came
     * back) while the old pieces are still with the customer: the exchange did not happen. Its pieces can be asked
     * for again and its credit is no longer money moved off this order. Read from the new order's status, so a
     * courier correction (returned, then delivered after all) puts it back by itself.
     */
    public function undone(int $orderId): Collection
    {
        return DB::table('after_sales as a')->join('orders as x', 'x.id', '=', 'a.exchange_order_id')
            ->where('a.order_id', $orderId)->where('a.kind', 'exchange')->where('a.status', 'approved')
            ->whereIn('x.status_id', [OrderStatus::idFor('cancelled'), OrderStatus::idFor('returned')])
            ->where(fn ($q) => $q->where('a.item_back', 'kept')->orWhereNull('a.received_at'))
            ->get(['a.id', 'a.amount', 'a.exchange_order_id', 'x.order_no']);
    }

    /**
     * Pieces of a case that are no longer open on the order, because another exchange or refund took them: the names,
     * or null when all are still open. Used while the case itself does not count (its exchange did not happen).
     *
     * @param  iterable<object{order_item_id: int, qty: float|string}>  $rows
     */
    private function givenAgain(Order $order, iterable $rows): ?string
    {
        $open = $this->openQty($order);
        $names = [];
        foreach ($rows as $r) {
            if ((float) ($open[$r->order_item_id]['open'] ?? 0) + 0.0005 < (float) $r->qty) {
                $names[] = $open[$r->order_item_id]['name'] ?? '?';
            }
        }

        return $names ? implode(', ', $names) : null;
    }

    /**
     * A cancelled exchange order is being opened again: refused in words when its pieces were asked again since (the
     * same pieces would go out twice). Null when it may be opened.
     */
    public function reopenRefusal(Order $exchange): ?string
    {
        $case = DB::table('after_sales')->where('exchange_order_id', $exchange->id)->where('kind', 'exchange')->first();
        $first = $case ? Order::find($case->order_id) : null;
        if (! $first || ! $this->undone($first->id)->contains('id', $case->id)) {
            return null;
        }
        $again = $this->givenAgain($first, DB::table('after_sale_items')->where('after_sale_id', $case->id)->get(['order_item_id', 'qty']));

        return $again ? __('This exchange was cancelled and its pieces were asked again on :no since (:i). Opening it again would send the same pieces twice.', ['no' => $first->order_no, 'i' => $again]) : null;
    }

    /** Is this order an exchange parcel sent free for the customer? Its delivery stays 0 whatever is put on it. */
    public static function isFreeExchange(Order $order): bool
    {
        return $order->exchange_of_id && DB::table('after_sales')->where('exchange_order_id', $order->id)->where('we_pay_delivery', true)->exists();
    }

    /** Is this order the new parcel of an exchange that did not happen (see undone())? Its exchange credit is then owed to nobody. */
    public static function isUndoneExchange(Order $order): bool
    {
        return $order->exchange_of_id && DB::table('after_sales')->where('exchange_order_id', $order->id)->where('kind', 'exchange')
            ->where(fn ($q) => $q->where('item_back', 'kept')->orWhereNull('received_at'))->exists()
            && in_array(OrderStatus::map()[$order->status_id]['key'] ?? null, ['cancelled', 'returned'], true);
    }

    /**
     * Does the order carry the stand-in line of an order brought in from before T5 CRM (its real products are only
     * words in the line's name)? An exchange of such a line cannot be packed as it is: the products are put on the
     * new order by hand first.
     */
    public static function hasStandInItem(int $orderId): bool
    {
        return DB::table('order_items as i')->join('product_variants as v', 'v.id', '=', 'i.variant_id')
            ->where('i.order_id', $orderId)->where('v.sku', HistoryOrderImport::PLACEHOLDER_SKU)->exists();
    }

    /** May the delivery charge still be given back on this order: there is one, and no earlier case took it. */
    public function deliveryOpen(Order $order): bool
    {
        return (float) $order->delivery_charge > 0
            && ! DB::table('after_sales')->where('order_id', $order->id)->where('kind', 'refund')->where('refund_delivery', true)->where('status', '<>', 'rejected')->exists();
    }

    /**
     * What the customer paid on this order and has not had back: cash collected + advance - refunds - refunds still
     * open - the worth of the pieces sent again as an exchange (that money now sits on the exchange order as its
     * credit, and can be given back there; never on both).
     */
    public function refundable(Order $order): float
    {
        $collected = (float) (DB::table('shipments')->where('id', $order->active_shipment_id)->value('collected_amount') ?? $order->cod_amount);
        $refunded = (float) DB::table('order_payments')->where('order_id', $order->id)->where('payment_type', 'refund')->where('status', 'verified')->sum('amount');
        $open = (float) DB::table('after_sales')->where('order_id', $order->id)->where('kind', 'refund')->where('status', 'pending')->sum('amount');
        // Approved and not yet paid out is still in refund_due; once paid it is in $refunded.
        $owed = max(0, (float) $order->refund_due);

        return round(max(0, $collected + (float) $order->advance_verified - $refunded - $owed - $open - $this->movedToExchanges($order)), 2);
    }

    /** Money of this order that now sits on its exchange orders as their credit (asked or approved). */
    private function movedToExchanges(Order $order): float
    {
        $undone = $this->undone($order->id)->keyBy('id');
        $moved = 0.0;
        foreach (DB::table('after_sales')->where('order_id', $order->id)->where('kind', 'exchange')->where('status', '<>', 'rejected')->get(['id', 'amount']) as $c) {
            if (! isset($undone[$c->id])) {
                $moved += (float) $c->amount;

                continue;
            }
            // The exchange did not happen, but money given back on its order beyond what the customer paid there came out of the credit.
            $x = $undone[$c->id]->exchange_order_id;
            $out = (float) DB::table('order_payments')->where('order_id', $x)->where('payment_type', 'refund')->where('status', 'verified')->sum('amount');
            $in = (float) DB::table('order_payments')->where('order_id', $x)->whereIn('payment_type', ['advance', 'adjustment'])->where('status', 'verified')
                ->where('method_id', '<>', $this->exchangeMethodId())->sum('amount');
            $moved += min((float) $c->amount, max(0, $out - $in));
        }

        return $moved;
    }

    /**
     * @param  array{kind: string, reason: string, item_back: string, we_pay_delivery?: bool, refund_delivery?: bool, amount?: ?float, note?: ?string, items: array<int, float>}  $data
     */
    public function ask(Order $order, array $data, User $by): int
    {
        $id = DB::transaction(function () use ($order, $data, $by) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $key = OrderStatus::map()[$order->status_id]['key'];
            if (! in_array($key, self::STATES, true)) {
                throw ValidationException::withMessages(['order' => __('Exchange and refund are for delivered orders only.')]);
            }
            if ($key === 'partial_delivered' && ! $order->return_received_at) {
                throw ValidationException::withMessages(['order' => __('This parcel was delivered in part and the pieces that came back are not received yet. Receive them on Returns first, so the pieces the customer kept are known.')]);
            }
            $open = $this->openQty($order);
            // An order from before T5 CRM is one line holding the whole parcel, and its price had the delivery charge
            // inside. So its pieces are said in taka: the price typed for what is exchanged, or the money going back,
            // uses up that much of the parcel and the rest stays open for a later ask (owner 2026-12-06).
            $fixed = null;
            if (count($open) === 1 && self::hasStandInItem($order->id)) {
                $lineId = array_key_first($open);
                $typed = round((float) ($data['kind'] === 'exchange' ? ($data['worth'] ?? 0) : ($data['amount'] ?? 0)), 2);
                $left = min(round($open[$lineId]['open'] * $open[$lineId]['exact'], 2), $this->refundable($order)); // in money: a share of 1 piece rounds
                if ($typed > 0 && $left > 0) {
                    if ($typed > $left + 0.005) {
                        throw ValidationException::withMessages(['amount' => __('At most ৳:m is left of this old parcel.', ['m' => number_format($left, 2)])]);
                    }
                    $data['items'] = [$lineId => $typed >= $left - 0.05 ? $open[$lineId]['open'] : max(0.001, round($typed / $open[$lineId]['exact'], 3))];
                    $fixed = $typed;
                }
            }
            $items = [];
            $value = 0.0;
            foreach ($data['items'] as $lineId => $qty) {
                $qty = round((float) $qty, 3);
                if ($qty <= 0) {
                    continue;
                }
                if (! isset($open[$lineId])) {
                    throw ValidationException::withMessages(['items' => __('An item is not on this order.')]);
                }
                if ($qty > $open[$lineId]['open']) {
                    throw ValidationException::withMessages(['items' => __(':i: only :n left to exchange or refund.', ['i' => $open[$lineId]['name'], 'n' => $open[$lineId]['open'] + 0])]);
                }
                $items[$lineId] = $qty;
                $value += $open[$lineId]['exact'] * $qty;
            }
            $value = $fixed ?? round($value, 2);

            $extra = $data['kind'] === 'exchange' ? $this->extraItems($data['extra'] ?? []) : [];
            // A different item picked here: the new order carries it instead of the pieces, and nobody changes it later.
            $instead = $data['kind'] === 'exchange' && (! empty($data['change_items']) || self::hasStandInItem($order->id)) ? $this->extraItems($data['instead'] ?? []) : [];
            if ($instead) {
                $extra = []; // the items taken instead are the whole new parcel
            }
            if ($data['kind'] === 'exchange') {
                if (! $items) {
                    throw ValidationException::withMessages(['items' => __('Choose the pieces to exchange.')]);
                }
                $amount = $value;
            } else {
                $wanted = round((float) ($data['amount'] ?? 0), 2);
                if (! $items && empty($data['refund_delivery'])) {
                    throw ValidationException::withMessages(['items' => __('Choose the pieces, or the delivery charge, to give money back for.')]);
                }
                if ($wanted <= 0) {
                    throw ValidationException::withMessages(['amount' => __('Type how much money goes back.')]);
                }
                if (! empty($data['refund_delivery']) && ! $this->deliveryOpen($order)) {
                    throw ValidationException::withMessages(['items' => (float) $order->delivery_charge > 0
                        ? __('The delivery charge of this order was already given back.') : __('This order has no delivery charge to give back.')]);
                }
                $max = $this->refundable($order);
                if ($wanted > $max) {
                    throw ValidationException::withMessages(['amount' => __('At most ৳:m can go back on this order (what the customer paid, less earlier refunds and exchanges).', ['m' => number_format($max, 2)])]);
                }
                // Never more than what the chosen pieces were sold for (and the delivery charge, when ticked).
                $worth = round($value + (empty($data['refund_delivery']) ? 0 : (float) $order->delivery_charge), 2);
                if ($wanted > $worth) {
                    throw ValidationException::withMessages(['amount' => empty($data['refund_delivery'])
                        ? __('At most ৳:m can go back for the pieces chosen: that is what the customer paid for them.', ['m' => number_format($worth, 2)])
                        : __('At most ৳:m can go back for the pieces chosen and the delivery charge: that is what the customer paid for them.', ['m' => number_format($worth, 2)])]);
                }
                $amount = $wanted;
            }

            $id = DB::table('after_sales')->insertGetId([
                'order_id' => $order->id, 'kind' => $data['kind'], 'reason' => $data['reason'],
                'item_back' => $items ? $data['item_back'] : 'kept',
                'we_pay_delivery' => $data['kind'] === 'exchange' && ! empty($data['we_pay_delivery']),
                // An order from before T5 CRM has no real products on it: its exchange always waits to be given them.
                'change_items' => $data['kind'] === 'exchange' && ! $instead && (! empty($data['change_items']) || self::hasStandInItem($order->id)),
                'instead_items' => $instead ? json_encode($instead) : null,
                'refund_delivery' => $data['kind'] === 'refund' && ! empty($data['refund_delivery']),
                'extra_items' => $extra ? json_encode($extra) : null,
                'amount' => $amount, 'note' => $data['note'] ?? null, 'status' => 'pending', 'requested_by' => $by->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('after_sale_items')->insert(array_map(fn ($lineId) => ['after_sale_id' => $id, 'order_item_id' => $lineId, 'qty' => $items[$lineId]], array_keys($items)));
            $this->orders->note($order, 'system', __(':n asked for :what: :items.', ['n' => $by->name, 'what' => $this->what((object) ['kind' => $data['kind'], 'amount' => $amount]), 'items' => $this->itemsText($id)])
                .(($data['note'] ?? null) ? ' · '.$data['note'] : ''), $by);

            return $id;
        });

        if ($by->can('orders.approve')) {
            $this->decide($id, true, $by);
        } else {
            $case = DB::table('after_sales')->find($id);
            $this->notifications->send('after_sale', __(':no: :what asked by :n', ['no' => $order->order_no, 'what' => $this->what($case), 'n' => $by->name]),
                $this->itemsText($id), ['link' => route('after-sales.index'), 'subject' => ['after_sale', $id], 'user_ids' => app(DeskService::class)->managerIds()]);
        }

        return $id;
    }

    public function decide(int $id, bool $approve, User $by): ?Order
    {
        $exchange = DB::transaction(function () use ($id, $approve, $by) {
            $case = DB::table('after_sales')->where('id', $id)->lockForUpdate()->first();
            if (! $case || $case->status !== 'pending') {
                throw ValidationException::withMessages(['case' => __('This was already answered.')]);
            }
            DB::table('after_sales')->where('id', $id)->update(['status' => $approve ? 'approved' : 'rejected', 'decided_by' => $by->id, 'decided_at' => now(), 'updated_at' => now()]);
            $order = Order::whereKey($case->order_id)->lockForUpdate()->firstOrFail();
            if (! $approve) {
                $this->orders->note($order, 'system', __(':what not approved by :n.', ['what' => ucfirst($this->what($case)), 'n' => $by->name]), $by);

                return null;
            }
            if ($case->kind === 'refund') {
                $this->calculator->applyPayments($order);
                $this->orders->note($order, 'payment', __('Refund of ৳:a approved by :n: give it back or keep it as credit (Payments, Refunds).', ['a' => number_format((float) $case->amount), 'n' => $by->name]), $by);

                return null;
            }

            return $this->makeExchangeOrder($order, $case, $by);
        });

        $case = DB::table('after_sales')->find($id);
        $order = Order::find($case->order_id);
        if ($case->requested_by && (int) $case->requested_by !== $by->id) {
            $this->notifications->send('after_sale', $approve
                ? ($exchange ? (OrderStatus::map()[$exchange->status_id]['key'] === 'record_verified'
                    ? __(':no: exchange approved, new order :x waits for you to confirm', ['no' => $order->order_no, 'x' => $exchange->order_no])
                    : __(':no: exchange approved, new order :x is confirmed', ['no' => $order->order_no, 'x' => $exchange->order_no])) : __(':no: refund of ৳:a approved', ['no' => $order->order_no, 'a' => number_format((float) $case->amount)]))
                : __(':no: :what not approved', ['no' => $order->order_no, 'what' => $this->what($case)]),
                null, ['link' => route('orders.show', $exchange ?? $order), 'subject' => ['order', $order->id], 'only' => true, 'user_ids' => [(int) $case->requested_by]]);
        }
        $this->notifications->markActed('after_sale', $id);

        return $exchange;
    }

    /** The old pieces came back: good ones go on the shelf. @param array<int, array{good: float, damaged: float}> $lines after_sale_items.id => counts */
    public function receive(int $id, array $lines, User $by): void
    {
        DB::transaction(function () use ($id, $lines, $by) {
            $case = DB::table('after_sales')->where('id', $id)->lockForUpdate()->first();
            if (! $case || $case->status !== 'approved' || $case->item_back !== 'back' || $case->received_at) {
                throw ValidationException::withMessages(['case' => __('Nothing is waiting to come back on this one.')]);
            }
            $order = Order::findOrFail($case->order_id);
            $rows = DB::table('after_sale_items as a')->join('order_items as i', 'i.id', '=', 'a.order_item_id')->where('a.after_sale_id', $id)->get(['a.id', 'a.qty', 'a.order_item_id', 'i.variant_id', 'i.name_snapshot']);
            // The new parcel never reached the customer, so this exchange did not happen and its pieces were open again.
            // If they still came back, the exchange stands after all, unless they were given once more since then.
            $wasUndone = $this->undone($order->id)->contains('id', $id);
            if ($wasUndone && ($again = $this->givenAgain($order, $rows))) {
                throw ValidationException::withMessages(['case' => __('These pieces were asked again after this exchange parcel did not reach the customer (:i). Mark them on that newer one instead.', ['i' => $again])]);
            }
            $good = [];
            $words = [];
            foreach ($rows as $r) {
                $g = round((float) ($lines[$r->id]['good'] ?? 0), 3);
                $d = round((float) ($lines[$r->id]['damaged'] ?? 0), 3);
                if ($g < 0 || $d < 0 || $g + $d > (float) $r->qty) {
                    throw ValidationException::withMessages(['lines' => __(':i: at most :n came back.', ['i' => $r->name_snapshot, 'n' => (float) $r->qty + 0])]);
                }
                DB::table('after_sale_items')->where('id', $r->id)->update(['good_qty' => $g, 'damaged_qty' => $d]);
                if ($g > 0 && $r->variant_id) {
                    $good[$r->variant_id] = ($good[$r->variant_id] ?? 0) + $g;
                }
                $words[] = $r->name_snapshot.': '.__(':g good, :d damaged', ['g' => $g + 0, 'd' => $d + 0]);
            }
            if ($good) {
                $this->stock->returnGood($order, $good, $by);
            }
            DB::table('after_sales')->where('id', $id)->update(['received_at' => now(), 'received_by' => $by->id, 'updated_at' => now()]);
            $this->orders->note($order, 'system', __('Pieces back from the customer, marked by :n: :w.', ['n' => $by->name, 'w' => implode('; ', $words)]), $by);
            if ($wasUndone && ($x = Order::find($case->exchange_order_id))) {
                // The customer gave the old pieces and got nothing: their price is owed (or the parcel is sent again).
                $this->calculator->applyPayments($x);
                $owed = number_format((float) $x->fresh()->refund_due);
                $this->orders->note($x, 'payment', __('The old pieces of :no came back although this parcel did not reach the customer: ৳:a is owed to the customer (Payments, Refunds).', ['no' => $order->order_no, 'a' => $owed]), $by);
                $this->orders->note($order, 'system', __('The old pieces came back although exchange order :x did not reach the customer: ৳:a is owed on :x (Payments, Refunds), and these pieces cannot be asked again.', ['x' => $x->order_no, 'a' => $owed]), $by);
            }
        });
    }

    private function makeExchangeOrder(Order $order, object $case, User $by): Order
    {
        $lines = DB::table('after_sale_items as a')->join('order_items as i', 'i.id', '=', 'a.order_item_id')->where('a.after_sale_id', $case->id)
            ->get(['a.qty', 'a.order_item_id', 'i.variant_id']);
        // The price the customer paid for a piece (after the first order's discount), so a different item costs the true difference.
        $paid = $this->openQty($order);
        $asker = User::find($case->requested_by) ?? $by;
        // From before T5 CRM: the one stand-in line goes on as 1 piece at the price asked for, until the real products replace it.
        $oldParcel = $lines->count() === 1 && self::hasStandInItem($order->id);
        // The price kept from the ask (none on an ask from before 2026-12-22: today's price).
        $extra = array_map(fn ($e) => ['variant_id' => (int) $e['variant_id'], 'qty' => (float) $e['qty'], 'unit_price' => $e['unit_price'] ?? null], json_decode((string) ($case->extra_items ?? ''), true) ?: []);
        // A different item picked in the popup: it goes on the new order at today's price, and the pieces' worth pays for it.
        $instead = array_map(fn ($e) => ['variant_id' => (int) $e['variant_id'], 'qty' => (float) $e['qty'], 'unit_price' => $e['unit_price'] ?? null], json_decode((string) ($case->instead_items ?? ''), true) ?: []);
        $new = $this->orders->create([
            'channel' => $order->channel, 'chat_channel_id' => $order->chat_channel_id, 'phone' => $order->ship_phone, 'alt_phone' => $order->ship_alt_phone,
            'name' => $order->ship_name, 'address_line' => $order->ship_address, 'district' => $order->ship_district, 'thana' => $order->ship_thana,
            'zone_id' => $order->zone_id, 'keep_prices' => true, 'exchange_of_id' => $order->id, 'ad_source' => $order->ad_source,
            'items' => $instead ?: [...$lines->map(fn ($l) => $oldParcel
                ? ['variant_id' => $l->variant_id, 'qty' => 1, 'unit_price' => (float) $case->amount]
                : ['variant_id' => $l->variant_id, 'qty' => (float) $l->qty, 'unit_price' => $paid[$l->order_item_id]['unit'] ?? 0])->all(),
                // More items bought with it: their price today, paid by the customer (not by the exchange).
                ...$extra],
            'delivery_charge' => $case->we_pay_delivery ? 0.0 : null,
            'customer_note' => __('Exchange for :no', ['no' => $order->order_no]).($case->item_back === 'back' ? ' · '.__('take back the old piece') : ''),
        ], $asker);

        // The credit is exactly the new order's exchanged pieces (a paisa of rounding on a discounted order may differ from
        // what was asked); the extra items after them are the customer's to pay.
        $extraTotal = $extra ? (float) DB::table('order_items')->where('order_id', $new->id)->orderByDesc('id')->limit(count($extra))->get(['line_total'])->sum('line_total') : 0.0;
        $credit = $instead ? round((float) $case->amount, 2) : round(max(0, (float) $new->grand_total - (float) $new->delivery_charge - $extraTotal), 2);
        DB::table('after_sales')->where('id', $case->id)->update(['amount' => $credit]);
        $case->amount = $credit;
        DB::table('order_payments')->insert([
            'order_id' => $new->id, 'payment_type' => 'adjustment', 'method_id' => $this->exchangeMethodId(), 'amount' => $credit,
            'status' => 'verified', 'verified_by' => $by->id, 'verified_at' => now(), 'received_at' => now(),
            'note' => __('Exchange for :no', ['no' => $order->order_no]), 'created_by' => $by->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $new->forceFill(['exchange_of_id' => $order->id, 'moderator_id' => $asker->id, 'assigned_at' => now(), 'queue_since' => null])->save();
        $this->calculator->applyPayments($new->refresh());
        // Known customer, delivered before, and they asked for it: no verification and no call.
        $this->machine->transition($new, 'record_verified', $asker, 'system', null, __('Exchange for :no, approved by :n.', ['no' => $order->order_no, 'n' => $by->name]));
        if ($case->change_items) {
            $this->orders->note($new, 'system', self::hasStandInItem($new->id)
                ? __('The first order is from before T5 CRM, so its line (:i) is not a product: put the real products on this order with Edit order, remove that line, then confirm. ৳:a of the old parcel pays for it.', [
                    'i' => DB::table('order_items')->where('order_id', $order->id)->value('name_snapshot'), 'a' => number_format((float) $case->amount)])
                : __('The customer wants a different item or size: change the order, then confirm it.'), $by);
        } else {
            // Confirmed by itself: booking and packaging follow as on any order (an item out of stock puts it on hold).
            try {
                $this->machine->transition($new->refresh(), 'confirmed', $asker, 'system', null, __('Exchange: confirmed on approval, no call needed.'));
            } catch (ValidationException $e) {
                $this->orders->note($new->refresh(), 'system', __('Not confirmed by itself: :why Confirm it from the Call tab.', ['why' => collect($e->errors())->flatten()->join(' ')]), $by);
            }
        }
        DB::table('after_sales')->where('id', $case->id)->update(['exchange_order_id' => $new->id]);
        $this->orders->note($order, 'system', __('Exchange approved by :n: new order :x (pieces worth ৳:a paid by the exchange; delivery :d).', [
            'n' => $by->name, 'x' => $new->order_no, 'a' => number_format((float) $case->amount),
            'd' => $case->we_pay_delivery ? __('free for the customer') : __('paid by the customer'),
        ]).($extra ? ' '.__('More items the customer pays for: ৳:e.', ['e' => number_format($extraTotal)]) : '')
            .($instead ? ' '.__('A different item was taken: the new order is ৳:t; the difference is collected or given back.', ['t' => number_format((float) $new->refresh()->grand_total)]) : ''), $by);

        return $new->refresh();
    }

    /**
     * More items bought with an exchange: real products, not out of stock, each once, at today's price.
     *
     * @param  array<int, array{variant_id: mixed, qty: mixed}>  $rows
     * @return list<array{variant_id: int, qty: float, unit_price: float}>
     */
    private function extraItems(array $rows): array
    {
        $want = [];
        foreach ($rows as $r) {
            $qty = round((float) ($r['qty'] ?? 0), 3);
            if ($qty > 0) {
                $want[(int) $r['variant_id']] = ($want[(int) $r['variant_id']] ?? 0) + $qty;
            }
        }
        if (! $want) {
            return [];
        }
        $variants = DB::table('product_variants as v')->join('products as p', 'p.id', '=', 'v.product_id')->whereIn('v.id', array_keys($want))
            ->get(['v.id', 'v.availability_status', 'p.status', 'p.name', 'v.name as variant'])->keyBy('id');
        // Today's price, kept with the ask: a manager approving later puts the same price on the new order (owner 2026-12-22).
        $online = DB::table('price_lists')->where('system_key', 'online')->value('id');
        $prices = \App\Models\VariantPrice::where('price_list_id', $online)->whereIn('variant_id', array_keys($want))->get()->keyBy('variant_id');
        foreach (array_keys($want) as $id) {
            $v = $variants[$id] ?? null;
            if (! $v || $v->status !== 'active') {
                throw ValidationException::withMessages(['items' => __('A product added to the exchange no longer exists.')]);
            }
            if ($v->availability_status === 'out_of_stock') {
                throw ValidationException::withMessages(['items' => __(':p is out of stock.', ['p' => Units::itemName($v->name, $v->variant)])]);
            }
        }

        return array_map(fn ($id) => ['variant_id' => $id, 'qty' => $want[$id], 'unit_price' => (float) ($prices[$id]?->effective() ?? 0)], array_keys($want));
    }

    public function exchangeMethodId(): int
    {
        return (int) DB::table('payment_methods')->where('system_key', 'exchange')->value('id');
    }

    /** "exchange" / "refund of ৳500" */
    public function what(object $case): string
    {
        return $case->kind === 'exchange' ? __('an exchange') : __('a refund of ৳:a', ['a' => number_format((float) $case->amount)]);
    }

    public function itemsText(int $id): string
    {
        $case = DB::table('after_sales')->find($id);
        $parts = DB::table('after_sale_items as a')->join('order_items as i', 'i.id', '=', 'a.order_item_id')->where('a.after_sale_id', $id)
            ->get(['i.name_snapshot', 'a.qty'])->map(fn ($r) => $r->name_snapshot.' × '.((float) $r->qty + 0))->all();
        if ($case->refund_delivery) {
            $parts[] = __('delivery charge');
        }
        if ($instead = json_decode((string) ($case->instead_items ?? ''), true)) {
            $names = DB::table('product_variants as v')->join('products as p', 'p.id', '=', 'v.product_id')->whereIn('v.id', array_column($instead, 'variant_id'))
                ->get(['v.id', 'p.name', 'v.name as variant'])->keyBy('id');
            $parts[] = __('for: :i', ['i' => collect($instead)->map(fn ($e) => ($n = $names[$e['variant_id']] ?? null)
                ? Units::itemName($n->name, $n->variant).' × '.((float) $e['qty'] + 0) : '?')->join(', ')]);
        }
        if ($extra = json_decode((string) ($case->extra_items ?? ''), true)) {
            $names = DB::table('product_variants as v')->join('products as p', 'p.id', '=', 'v.product_id')->whereIn('v.id', array_column($extra, 'variant_id'))
                ->get(['v.id', 'p.name', 'v.name as variant'])->keyBy('id');
            $parts[] = __('plus, paid by the customer: :i', ['i' => collect($extra)->map(fn ($e) => ($n = $names[$e['variant_id']] ?? null)
                ? Units::itemName($n->name, $n->variant).' × '.((float) $e['qty'] + 0) : '?')->join(', ')]);
        }

        return implode(', ', $parts) ?: '-';
    }
}
