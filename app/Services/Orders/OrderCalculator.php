<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderStatus;
use Illuminate\Support\Facades\DB;

/** Order money is always derived: items + delivery rule + verified payments. */
class OrderCalculator
{
    public function __construct(private DeliveryCharges $charges) {}

    /**
     * @param  list<array{qty: float|string, unit_price: float|string, line_discount?: float|string, weight_g?: int}>  $items
     * @return array{subtotal: float, discount_total: float, delivery_charge: float, grand_total: float, total_weight_g: int}
     */
    public function totals(array $items, ?int $zoneId, float $orderDiscount = 0, ?float $deliveryOverride = null): array
    {
        $subtotal = 0.0;
        $lineDiscounts = 0.0;
        $weight = 0;

        foreach ($items as $item) {
            $gross = round((float) $item['qty'] * (float) $item['unit_price'], 2);
            $subtotal += $gross;
            $lineDiscounts += (float) ($item['line_discount'] ?? 0);
            $weight += (int) ($item['weight_g'] ?? 0);
        }

        $discount = round($lineDiscounts + $orderDiscount, 2);
        $afterDiscount = max(0, $subtotal - $discount);
        $delivery = $deliveryOverride ?? $this->charges->for($zoneId, $weight, $afterDiscount);

        return [
            'subtotal' => round($subtotal, 2),
            'discount_total' => $discount,
            'delivery_charge' => round($delivery, 2),
            'grand_total' => round($afterDiscount + $delivery, 2),
            'total_weight_g' => $weight,
        ];
    }

    /** COD and payment status from verified payments. Saves the order. */
    public function applyPayments(Order $order): void
    {
        // Verified money, plus a small advance that counts before its check (see payments.trust_up_to).
        $advance = (float) DB::table('order_payments')->where('order_id', $order->id)->whereIn('payment_type', ['advance', 'adjustment'])
            ->where(fn ($q) => $q->where('status', 'verified')->orWhere(fn ($q) => $q->where('status', 'pending_verification')->where('counts_now', true)))->sum('amount');
        $checked = (float) DB::table('order_payments')->where('order_id', $order->id)->whereIn('payment_type', ['advance', 'adjustment'])->where('status', 'verified')->sum('amount');
        $refunded = (float) DB::table('order_payments')->where('order_id', $order->id)
            ->where('status', 'verified')->where('payment_type', 'refund')->sum('amount');

        $grand = (float) $order->grand_total;
        // Cancelled or returned: nothing was sold, so all that was paid is owed back.
        $closed = in_array(OrderStatus::map()[$order->status_id]['key'] ?? null, ['cancelled', 'returned'], true);
        $order->advance_verified = round($advance, 2);
        $order->cod_amount = round(max(0, $grand - $advance), 2);
        // A refund a manager approved after delivery (AfterSaleService) is owed too, on top of any overpaid advance.
        $approved = (float) DB::table('after_sales')->where('order_id', $order->id)->where('kind', 'refund')->where('status', 'approved')->sum('amount');
        // An exchange order that never reached the customer: its exchange credit was never the customer's money here
        // (the pieces are open again on the first order), so only what they really paid on it is owed back.
        $kept = 0.0;
        if ($closed && $order->exchange_of_id && AfterSaleService::isUndoneExchange($order)) {
            $kept = (float) DB::table('order_payments as p')->join('payment_methods as m', 'm.id', '=', 'p.method_id')->where('p.order_id', $order->id)
                ->where('m.system_key', 'exchange')->where('p.status', 'verified')->sum('p.amount');
        }
        $order->refund_due = round(max(0, max(0, $checked - ($closed ? $kept : $grand)) + $approved - $refunded), 2);
        $order->payment_status = match (true) {
            $order->refund_due > 0 => 'refund_due',
            $closed && $refunded > 0 => 'refunded',
            $advance > 0 && $advance >= $grand => 'fully_prepaid',
            $advance > 0 => 'partial_advance',
            default => $order->payment_status === 'cod_collected' ? 'cod_collected' : 'unpaid',
        };
        $order->save();
    }
}
