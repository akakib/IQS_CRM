<?php

namespace App\Services\Orders;

use App\Models\OrderStatus;
use Illuminate\Support\Facades\DB;

/**
 * The stages an order passes through, as the admin sees them: the Order
 * activity columns plus the finished ones. One place for the rule behind
 * each stage, so the board and the export always agree.
 */
class OrderStages
{
    /** Stages still moving: the Order activity columns, left to right. Each is a condition on the order row ("o"). */
    public static function moving(): array
    {
        $s = fn (string $key) => OrderStatus::idFor($key);
        $tomorrow = today()->addDay()->toDateString(); // will pay by a date: On hold until that day, as on the Desk
        $advance = (int) app(DeskService::class)->advanceReasonId(); // an advance hold is a call to make, as on the Desk
        $advanceCall = "(o.status_id = ? AND o.hold_reason_id = ? AND o.advance_waived_at IS NULL AND o.advance_waiver_requested_at IS NULL AND (o.hold_expected_date IS NULL OR o.hold_expected_date < ?) AND NOT EXISTS (SELECT 1 FROM order_payments pc WHERE pc.order_id = o.id AND pc.payment_type = 'advance' AND pc.status = 'pending_verification' AND pc.counts_now = 0))";
        $called = "EXISTS (SELECT 1 FROM order_notes cn WHERE cn.order_id = o.id AND cn.note_type = 'call')";
        // Any other hold whose date came (the customer's wait, the stock): a call again, as on the Desk (owner 2026-12-12).
        // A pre-order is not a call when its date passes: it stays in Pre-order, marked, and a manager sets a new date.
        $pre = app(DeskService::class)->stockWaitReasonIds(); // pre-order + stock out
        $datedHold = '(o.status_id = ? AND o.hold_expected_date IS NOT NULL AND o.hold_expected_date < ? AND COALESCE(o.hold_reason_id, 0) NOT IN (?, ?, ?))';

        return [
            // Cancelled after booking, still to delete at the courier (by hand): first, it costs money if a rider takes it.
            'courier_cancel' => ['label' => __('Delete at courier'), 'sql' => 'o.status_id = ? AND EXISTS (SELECT 1 FROM shipments sc WHERE sc.id = o.active_shipment_id AND sc.cancelled_at IS NULL AND sc.final_at IS NULL)', 'bind' => [$s('cancelled')], 'tone' => 'red'],
            // Anything waiting with nobody on it (also an order taken back after a missed timer) is "nobody took", like the Control room counts it.
            'waiting' => ['label' => __('New, nobody took'), 'sql' => 'o.moderator_id IS NULL AND (o.status_id IN (?, ?, ?) OR (o.status_id = ? AND o.hold_reason_id = ? AND o.advance_waived_at IS NULL AND o.advance_required IS NOT NULL))', 'bind' => [$s('new'), $s('record_verified'), $s('no_answer'), $s('hold'), $advance], 'tone' => 'gray', 'newest_first' => true],
            'verify' => ['label' => __('Verify'), 'sql' => 'o.status_id = ? AND o.moderator_id IS NOT NULL', 'bind' => [$s('new')], 'tone' => 'blue'],
            // As on the Desk (owner 2026-12-12): Call is only orders nobody has called yet; every later call is Call again.
            'call' => ['label' => __('Call'), 'sql' => 'o.moderator_id IS NOT NULL AND (o.status_id = ? OR ('.$advanceCall.' AND NOT '.$called.'))', 'bind' => [$s('record_verified'), $s('hold'), $advance, $tomorrow], 'tone' => 'amber'],
            'again' => ['label' => __('Call again'), 'sql' => 'o.moderator_id IS NOT NULL AND (o.status_id = ? OR ('.$advanceCall.' AND '.$called.') OR '.$datedHold.')', 'bind' => [$s('no_answer'), $s('hold'), $advance, $tomorrow, $s('hold'), $tomorrow, $advance, ...$pre], 'tone' => 'orange'],
            'hold' => ['label' => __('On hold'), 'sql' => 'o.status_id = ? AND COALESCE(o.hold_reason_id, 0) NOT IN (?, ?) AND (NOT (COALESCE(o.hold_reason_id, 0) = ? AND o.advance_waived_at IS NULL) OR o.advance_waiver_requested_at IS NOT NULL OR o.hold_expected_date >= ? OR EXISTS (SELECT 1 FROM order_payments pc WHERE pc.order_id = o.id AND pc.payment_type = \'advance\' AND pc.status = \'pending_verification\' AND pc.counts_now = 0)) AND NOT (o.moderator_id IS NOT NULL AND '.$datedHold.')', 'bind' => [$s('hold'), ...$pre, $advance, $tomorrow, $s('hold'), $tomorrow, $advance, ...$pre], 'tone' => 'red'],
            // Waiting for a pre-order item (owner 2026-12-19): its own tab, first come first served when the stock comes.
            'preorder' => ['label' => __('Pre-order'), 'sql' => 'o.status_id = ? AND o.hold_reason_id IN (?, ?)', 'bind' => [$s('hold'), ...$pre], 'tone' => 'amber'],
            'send' => ['label' => __('Booking failed'), 'sql' => "o.status_id = ? AND o.booking_state IN ('none', 'failed')", 'bind' => [$s('confirmed')], 'tone' => 'green'],
            'packaging' => ['label' => __('Packaging'), 'sql' => "((o.status_id = ? AND o.booking_state = 'queued') OR o.status_id = ?)", 'bind' => [$s('confirmed'), $s('ready_for_packaging')], 'tone' => 'purple'],
            'packed' => ['label' => __('Packed'), 'sql' => 'o.status_id IN (?, ?)', 'bind' => [$s('packed'), $s('ready_for_pickup')], 'tone' => 'purple'],
            'shipped' => ['label' => __('With the courier'), 'sql' => 'o.status_id IN (?, ?)', 'bind' => [$s('handed_over'), $s('in_transit')], 'tone' => 'teal'],
        ];
    }

    /**
     * Which Order management tab an order on hold sits in (Call, Call again or On hold), by the same rules as the
     * tabs and the board, so a link always opens it where it is listed. One small query per tab tried.
     */
    public static function holdTab(int $orderId): string
    {
        if (in_array((int) DB::table('orders')->where('id', $orderId)->value('hold_reason_id'), app(DeskService::class)->stockWaitReasonIds(), true)) {
            return 'preorder';
        }
        $stages = self::moving();
        foreach (['again', 'call'] as $key) {
            if (DB::table('orders as o')->where('o.id', $orderId)->whereRaw('('.$stages[$key]['sql'].')', $stages[$key]['bind'])->exists()) {
                return $key;
            }
        }

        return 'hold';
    }

    /** Every stage, moving and finished (for the export). */
    public static function all(): array
    {
        $ids = fn (array $keys) => OrderStatus::idsFor($keys);
        $in = fn (array $keys) => ['sql' => 'o.status_id IN ('.implode(', ', array_fill(0, count($ids($keys)), '?')).')', 'bind' => $ids($keys)];

        return self::moving() + [
            'delivered' => ['label' => __('Delivered')] + $in(['delivered', 'partial_delivered']),
            'returned' => ['label' => __('Returned')] + $in(['returned']),
            'cancelled' => ['label' => __('Cancelled')] + $in(['cancelled']),
        ];
    }
}
