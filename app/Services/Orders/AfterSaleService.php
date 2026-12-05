<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\User;
use App\Services\Catalog\StockService;
use App\Services\NotificationService;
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

    /** Pieces of each line that can still be exchanged or refunded: delivered, less earlier open or approved cases. */
    public function openQty(Order $order): array
    {
        $lines = DB::table('order_items')->where('order_id', $order->id)->get(['id', 'qty', 'line_total', 'name_snapshot', 'variant_id']);
        $back = DB::table('return_items')->where('order_id', $order->id)->where('condition', '<>', 'kept')->groupBy('order_item_id')->selectRaw('order_item_id, SUM(qty) as n')->pluck('n', 'order_item_id');
        $taken = DB::table('after_sale_items as i')->join('after_sales as a', 'a.id', '=', 'i.after_sale_id')->where('a.order_id', $order->id)
            ->where('a.status', '<>', 'rejected')->groupBy('i.order_item_id')->selectRaw('i.order_item_id, SUM(i.qty) as n')->pluck('n', 'order_item_id');

        return $lines->mapWithKeys(fn ($l) => [$l->id => [
            'name' => $l->name_snapshot, 'variant_id' => $l->variant_id, 'unit' => (float) $l->qty > 0 ? round((float) $l->line_total / (float) $l->qty, 2) : 0,
            'open' => max(0, round((float) $l->qty - (float) ($back[$l->id] ?? 0) - (float) ($taken[$l->id] ?? 0), 3)),
        ]])->all();
    }

    /** What the customer paid on this order and has not had back (cash collected + advance - refunds - refunds still open). */
    public function refundable(Order $order): float
    {
        $collected = (float) (DB::table('shipments')->where('id', $order->active_shipment_id)->value('collected_amount') ?? $order->cod_amount);
        $refunded = (float) DB::table('order_payments')->where('order_id', $order->id)->where('payment_type', 'refund')->where('status', 'verified')->sum('amount');
        $open = (float) DB::table('after_sales')->where('order_id', $order->id)->where('kind', 'refund')->where('status', 'pending')->sum('amount');
        // Approved and not yet paid out is still in refund_due; once paid it is in $refunded.
        $owed = max(0, (float) $order->refund_due);

        return round(max(0, $collected + (float) $order->advance_verified - $refunded - $owed - $open), 2);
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
            $open = $this->openQty($order);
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
                $value += $open[$lineId]['unit'] * $qty;
            }
            $value = round($value, 2);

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
                $max = $this->refundable($order);
                if ($wanted > $max) {
                    throw ValidationException::withMessages(['amount' => __('At most ৳:m can go back on this order (what the customer paid, less earlier refunds).', ['m' => number_format($max, 2)])]);
                }
                $amount = $wanted;
            }

            $id = DB::table('after_sales')->insertGetId([
                'order_id' => $order->id, 'kind' => $data['kind'], 'reason' => $data['reason'],
                'item_back' => $items ? $data['item_back'] : 'kept',
                'we_pay_delivery' => $data['kind'] === 'exchange' && ! empty($data['we_pay_delivery']),
                'change_items' => $data['kind'] === 'exchange' && ! empty($data['change_items']),
                'refund_delivery' => $data['kind'] === 'refund' && ! empty($data['refund_delivery']),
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
            $rows = DB::table('after_sale_items as a')->join('order_items as i', 'i.id', '=', 'a.order_item_id')->where('a.after_sale_id', $id)->get(['a.id', 'a.qty', 'i.variant_id', 'i.name_snapshot']);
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
        });
    }

    private function makeExchangeOrder(Order $order, object $case, User $by): Order
    {
        $lines = DB::table('after_sale_items as a')->join('order_items as i', 'i.id', '=', 'a.order_item_id')->where('a.after_sale_id', $case->id)
            ->get(['a.qty', 'i.variant_id', 'i.qty as line_qty', 'i.line_total']);
        $asker = User::find($case->requested_by) ?? $by;
        $new = $this->orders->create([
            'channel' => $order->channel, 'chat_channel_id' => $order->chat_channel_id, 'phone' => $order->ship_phone, 'alt_phone' => $order->ship_alt_phone,
            'name' => $order->ship_name, 'address_line' => $order->ship_address, 'district' => $order->ship_district, 'thana' => $order->ship_thana,
            'zone_id' => $order->zone_id, 'keep_prices' => true, 'exchange_of_id' => $order->id, 'ad_source' => $order->ad_source,
            'items' => $lines->map(fn ($l) => ['variant_id' => $l->variant_id, 'qty' => (float) $l->qty,
                'unit_price' => (float) $l->line_qty > 0 ? round((float) $l->line_total / (float) $l->line_qty, 2) : 0])->all(),
            'delivery_charge' => $case->we_pay_delivery ? 0.0 : null,
            'customer_note' => __('Exchange for :no', ['no' => $order->order_no]).($case->item_back === 'back' ? ' · '.__('take back the old piece') : ''),
        ], $asker);

        DB::table('order_payments')->insert([
            'order_id' => $new->id, 'payment_type' => 'adjustment', 'method_id' => $this->exchangeMethodId(), 'amount' => $case->amount,
            'status' => 'verified', 'verified_by' => $by->id, 'verified_at' => now(), 'received_at' => now(),
            'note' => __('Exchange for :no', ['no' => $order->order_no]), 'created_by' => $by->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $new->forceFill(['exchange_of_id' => $order->id, 'moderator_id' => $asker->id, 'assigned_at' => now(), 'queue_since' => null])->save();
        $this->calculator->applyPayments($new->refresh());
        // Known customer, delivered before, and they asked for it: no verification and no call.
        $this->machine->transition($new, 'record_verified', $asker, 'system', null, __('Exchange for :no, approved by :n.', ['no' => $order->order_no, 'n' => $by->name]));
        if ($case->change_items) {
            $this->orders->note($new, 'system', __('The customer wants a different item or size: change the order, then confirm it.'), $by);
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
        ]), $by);

        return $new->refresh();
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

        return implode(', ', $parts) ?: '-';
    }
}
