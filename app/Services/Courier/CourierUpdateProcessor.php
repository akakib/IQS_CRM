<?php

namespace App\Services\Courier;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Services\Courier\Data\CourierUpdate;
use App\Services\NotificationService;
use App\Services\Orders\DeliveryIssueService;
use App\Services\Orders\DeskService;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderStateMachine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Applies one courier update (webhook or re-sync) to its order:
 * tracking messages go to the timeline; delivery statuses move the order
 * (system source) or open a delivery issue for the assigned moderator when a decision
 * is needed (hold, partial / cancel waiting for approval, unknown).
 */
class CourierUpdateProcessor
{
    /**
     * courier status => our status. null = no status change, open an issue. 'none' = Steadfast says this from the
     * moment a parcel is created until it is delivered or returned (in_review, pending): no change for us.
     */
    private const MAP = [
        'in_review' => 'none', 'pending' => 'none', 'in_transit' => 'in_transit',
        'delivered' => 'delivered', 'partial_delivered' => 'partial_delivered', 'cancelled' => 'returned',
        'hold' => null, 'delivered_approval_pending' => null, 'partial_delivered_approval_pending' => null,
        'cancelled_approval_pending' => null, 'unknown_approval_pending' => null, 'unknown' => null,
    ];

    private const ISSUE_TYPE = [
        'hold' => 'hold', 'partial_delivered_approval_pending' => 'partial', 'cancelled_approval_pending' => 'cancel',
        'delivered_approval_pending' => 'other', 'unknown_approval_pending' => 'other', 'unknown' => 'other',
    ];

    public function __construct(
        private OrderStateMachine $machine,
        private OrderService $orders,
        private NotificationService $notifications,
    ) {}

    /** Answers in a row before the admins are told (owner 2026-12-01: ask three times). */
    public const TIMES_BEFORE_TELLING = 3;

    /** @return string what happened (for logs and tests) */
    public function apply(CourierUpdate $u, ?int $eventId = null): string
    {
        $shipment = DB::table('shipments')
            ->when($u->consignmentId, fn ($q) => $q->where('consignment_id', $u->consignmentId), fn ($q) => $q->whereRaw('1 = 0'))
            ->first();
        if (! $shipment && $u->invoice) {
            $shipment = DB::table('shipments as s')->join('orders as o', 'o.id', '=', 's.order_id')
                ->where('o.order_no', preg_replace('/-\d+$/', '', $u->invoice))->where('s.is_active', true)->select('s.*')->first();
            // A different consignment with our invoice after our parcel is finished (delivered, partly delivered,
            // returned) is another parcel made at the courier outside the CRM, an exchange: its word is not ours. Told
            // on the order, nothing changed (IQ11741, 2026-12-20). Before that it is a parcel remade at the courier for
            // this order (the first one deleted there, IQ12323): it still counts, as before.
            // A remade parcel already taken as this order's (an earlier word of it was applied here) stays ours after it is
            // finished too, so its later corrections (taken back, partly delivered, new amount) still count.
            if ($shipment && $shipment->final_at && $shipment->consignment_id && $u->consignmentId && (string) $shipment->consignment_id !== (string) $u->consignmentId
                && ! DB::table('courier_events')->where('shipment_id', $shipment->id)->where('consignment_id', (string) $u->consignmentId)->exists()) {
                DB::table('courier_events')->where('id', $eventId)->update(['shipment_id' => null]);
                $this->mark($eventId, null);
                if ($u->type === 'delivery_status' && $u->status && ($order = Order::find($shipment->order_id))) {
                    $this->orders->note($order, 'courier', __('Another :c parcel with this invoice (CN :n, made at the courier, not in the CRM): :s, COD ৳:a. This order\'s own parcel is not changed.', [
                        'c' => ucfirst((string) $shipment->courier), 'n' => $u->consignmentId, 's' => str_replace('_', ' ', $u->status), 'a' => number_format((float) $u->codAmount),
                    ]).($u->message ? ' '.$u->message : ''), null);
                }

                return 'other_parcel';
            }
        }
        if (! $shipment) {
            // Maybe the booking is still being saved: left open, so the retry tries again (up to MAX_ATTEMPTS).
            $this->fail($eventId, 'No shipment for this consignment / invoice.');

            return 'unknown_shipment';
        }
        DB::table('courier_events')->where('id', $eventId)->update(['shipment_id' => $shipment->id]);

        $order = Order::find($shipment->order_id);
        if (! $shipment->is_active) {
            // Replaced by an own delivery and still to delete at the courier: its "cancelled" is the Deleted step.
            if ($order && ! empty($shipment->delete_asked_at) && ! $shipment->cancelled_at && $u->type === 'delivery_status' && $u->status === 'cancelled') {
                $this->orders->markCourierCancelled($order, null, 'courier');
                $this->mark($eventId, null);

                return 'cancel_confirmed';
            }
            $this->mark($eventId, null);

            return 'inactive_shipment'; // an old booking (rebooked); ignore its updates
        }

        $this->checkCod($order, $shipment, $u);

        if ($u->type === 'tracking_update') {
            if ($u->message) {
                $this->orders->note($order, 'courier', __('Courier: :m', ['m' => $u->message]), null);
            }
            $this->mark($eventId, null);

            return 'tracking_note';
        }

        $status = $u->status ?? 'unknown';
        DB::table('shipments')->where('id', $shipment->id)->update(array_filter([
            'courier_status' => $status,
            'delivery_charge' => $u->deliveryCharge,
            'updated_at' => now(),
            // It answered, so the "no answer" count starts again; "unknown" in a row is counted, anything else resets it.
            'failed_checks' => 0,
            'unknown_checks' => $status === 'unknown' ? DB::raw('CASE WHEN unknown_checks < 255 THEN unknown_checks + 1 ELSE 255 END') : 0,
        ], fn ($v) => $v !== null));

        $target = self::MAP[$status] ?? null;
        $current = OrderStatus::map()[$order->status_id];

        // The courier corrects itself (owner 2026-11-29): after Delivered or Partial delivered it may take the parcel back
        // (pending again), or send another outcome or another amount. Ours follows: the order is on its way again and the
        // new outcome is applied as usual, so money, points and the customer's counts are counted from what is true.
        if (in_array($current['key'], ['delivered', 'partial_delivered'], true) && $shipment->final_at && $this->isLatestWord($shipment, $eventId)) {
            $outcome = in_array($target, ['delivered', 'partial_delivered', 'returned'], true);
            if ($target === 'none' || ($outcome && $target !== $current['key'])) {
                $this->reopen($order, $shipment, $status);
                if ($target === 'none') {
                    $this->mark($eventId, null);

                    return 'taken_back';
                }
                $current = OrderStatus::map()[$order->status_id];
                $shipment->final_at = null;
            } elseif ($outcome && $u->codAmount !== null && abs($u->codAmount - (float) $shipment->collected_amount) >= 1) {
                DB::table('shipments')->where('id', $shipment->id)->update(['collected_amount' => $u->codAmount, 'updated_at' => now()]);
                $this->orders->note($order, 'courier', __('Courier corrected the collected amount: ৳:a (was ৳:b).', ['a' => number_format($u->codAmount), 'b' => number_format((float) $shipment->collected_amount)]), null);
                $this->mark($eventId, null);

                return 'amount_corrected';
            }
        }

        if ($target === 'none') {
            $this->mark($eventId, null);

            return 'no_change';
        }
        if ($target === null && $status === 'unknown' && (int) DB::table('shipments')->where('id', $shipment->id)->value('unknown_checks') < self::TIMES_BEFORE_TELLING) {
            // Not yet: asked again at the next check; the admins hear of it after the third "unknown" in a row.
            $this->mark($eventId, null);

            return 'unknown_waiting';
        }
        if ($target === null) {
            // "unknown": the courier has no such parcel. Said plainly, with what to check (owner 2026-12-01). A parcel we
            // already handed to a rider is not a test or a wrong entry (owner 2026-12-04, IQ11535): it may be lost between
            // the rider and Steadfast, so the managers are told who took it and when, as urgent.
            $handover = $status === 'unknown' ? DB::table('scan_logs as l')->leftJoin('handover_sessions as h', 'h.id', '=', 'l.handover_session_id')
                ->where('l.order_id', $order->id)->whereNotNull('l.handover_session_id')->whereIn('l.result', ['ok', 'relabel_done'])
                ->orderByDesc('l.id')->first(['l.created_at', 'h.rider_name', 'h.rider_phone']) : null;
            $this->openIssue($order, $shipment, self::ISSUE_TYPE[$status] ?? 'other', match (true) {
                $handover !== null => __('Handed to :r on :d, but Steadfast says unknown. Ask Steadfast support and the rider where the parcel is.', [
                    'r' => $handover->rider_name ? __('rider :n', ['n' => trim($handover->rider_name.' '.($handover->rider_phone ?? ''))]) : __('the rider'),
                    'd' => Carbon::parse($handover->created_at)->format('d M, g:i A')]),
                $status === 'unknown' => __('The parcel was not found at Steadfast. Check whether it was a test order or a wrong entry.'),
                default => __('Courier status: :s', ['s' => str_replace('_', ' ', $status)]),
            }, $handover !== null);
            $this->mark($eventId, null);

            return 'issue_opened';
        }

        if (($current['key'] === 'cancelled' || $order->taken_back_at) && $status === 'cancelled') {
            $this->orders->markCourierCancelled($order, null, 'courier');
            $this->mark($eventId, null);

            return 'cancel_confirmed';
        }
        if ($current['final'] && in_array($target, ['delivered', 'partial_delivered', 'returned'], true) && ! $shipment->final_at && $current['key'] !== $target) {
            DB::table('shipments')->where('id', $shipment->id)->update(['final_at' => now(), 'collected_amount' => $target === 'returned' ? 0 : $u->codAmount]);
            $this->orders->note($order, 'courier', __('Courier says :s, but the order is :o. Check what happened to this parcel.', ['s' => str_replace('_', ' ', $target), 'o' => $current['name']]), null);
            $this->notifications->send('delivery_issue', __(':no: courier says :s', ['no' => $order->order_no, 's' => str_replace('_', ' ', $target)]),
                __('The order is :o. Check the parcel (and the money) with the courier.', ['o' => $current['name']]), [
                    'link' => route('orders.show', $order), 'subject' => ['order', $order->id], 'priority' => 'urgent',
                    'user_ids' => app(DeskService::class)->managerIds(),
                ]);
            $this->mark($eventId, null);

            return 'closed_order_outcome';
        }
        if ($current['key'] === $target || $current['final']) {
            $this->mark($eventId, null);

            return 'no_change';
        }
        // kh4: cancelled by the courier before anyone picked it up (review rejected, deleted in the panel): not a customer return.
        if ($status === 'cancelled' && in_array($current['key'], ['confirmed', 'ready_for_packaging', 'packed', 'ready_for_pickup'], true)) {
            $this->openIssue($order, $shipment, 'cancel', __('The courier cancelled this parcel before pickup. Book it again or cancel the order.'));
            $this->mark($eventId, null);

            return 'cancelled_before_pickup';
        }

        try {
            $this->applyStatus($order, $current, $target, $u, $shipment);
        } catch (ValidationException $e) {
            $this->openIssue($order, $shipment, 'other', __('Courier status :s could not be applied while the order is :o.', ['s' => str_replace('_', ' ', $status), 'o' => $current['name']]));
            $this->mark($eventId, $e->getMessage());

            return 'issue_opened';
        }
        // A return was asked (the customer cancelled after handover) but the rider delivered it anyway: the managers hear at once.
        if ($order->return_asked_at && in_array($target, ['delivered', 'partial_delivered'], true)) {
            $this->notifications->send('courier_return_needed', __('Return was asked but :no was delivered', ['no' => $order->order_no]),
                __('The customer had cancelled and a return was asked, yet Steadfast says :s. Check with the customer and Steadfast.', ['s' => str_replace('_', ' ', $target)]), [
                    'link' => route('orders.show', $order), 'subject' => ['order', $order->id], 'priority' => 'urgent',
                    'user_ids' => app(DeskService::class)->managerIds(), 'only' => true,
                ]);
        }
        $this->mark($eventId, null);

        return $target;
    }

    private function applyStatus(Order $order, array $current, string $target, CourierUpdate $u, object $shipment): void
    {
        DB::transaction(function () use ($order, $current, $target, $u, $shipment) {
            if (in_array($current['key'], ['ready_for_packaging', 'packed', 'ready_for_pickup'], true)) {
                $this->machine->transition($order, 'in_transit', null, 'webhook', null, __('Courier picked up without a handover scan.'));
            }
            if ($target === 'in_transit') {
                return;
            }

            $reasonId = $target === 'returned'
                ? DB::table('status_reasons')->where('reason_type', 'return')->where('system_key', 'unclassified')->value('id')
                : null;
            $this->machine->transition($order, $target, null, 'webhook', $reasonId, $u->message);

            // Partly delivered without an amount from the courier: unknown (the payout statement fills it), never the full COD.
            $collected = match (true) {
                $target === 'returned' => 0,
                $u->codAmount !== null => $u->codAmount,
                $target === 'partial_delivered' => null,
                default => (float) $shipment->cod_amount,
            };
            DB::table('shipments')->where('id', $shipment->id)->update(['final_at' => now(), 'collected_amount' => $collected]);
            // The customer's delivered / returned counts are counted again by the status change itself.
            if ($target === 'returned') {
                // The courier's charge for a return, as set today (Settings, Returns); kept on the order for the loss.
                DB::table('orders')->where('id', $order->id)->update(['return_charge' => (float) settings('returns.courier_charge')]);
                $this->openIssue($order, $shipment, 'cancel', __('Parcel returned: set the return reason.'));
            }
            app(NotificationService::class)->markActed('order', $order->id, 'delivery_issue');
        });
    }

    /**
     * A message asked from the courier just now (no saved event) is its latest word. A saved message is, unless a later
     * status message of the same parcel is already saved: an old one tried again must never undo a newer outcome.
     */
    private function isLatestWord(object $shipment, ?int $eventId): bool
    {
        return $eventId === null || ! DB::table('courier_events')->where('shipment_id', $shipment->id)
            ->where('notification_type', 'delivery_status')->where('id', '>', $eventId)->exists();
    }

    /** Delivered or Partial delivered taken back by the courier: on its way again, nothing collected yet. */
    private function reopen(Order $order, object $shipment, string $courierStatus): void
    {
        DB::transaction(function () use ($order, $shipment, $courierStatus) {
            $this->machine->transition($order, 'in_transit', null, 'webhook', null, __('The courier took back its last word (now :s).', ['s' => str_replace('_', ' ', $courierStatus)]));
            DB::table('shipments')->where('id', $shipment->id)->update(['final_at' => null, 'collected_amount' => null, 'updated_at' => now()]);
        });
    }

    /** The courier did not answer about this parcel three checks in a row: the admins are told (once, while open). */
    public function courierSilent(int $shipmentId): void
    {
        $shipment = DB::table('shipments')->where('id', $shipmentId)->first();
        $order = $shipment ? Order::find($shipment->order_id) : null;
        if ($order) {
            $this->openIssue($order, $shipment, 'other', __('Steadfast did not answer about this parcel three times. Check it on the Steadfast panel.'));
        }
    }

    private function openIssue(Order $order, object $shipment, string $type, string $note, bool $urgentToManagers = false): void
    {
        $open = DB::table('delivery_issues')->where('order_id', $order->id)->where('issue_type', $type)->whereNull('resolved_at')->exists();
        if ($open) {
            return;
        }
        $owner = app(DeliveryIssueService::class)->whoHandles($order); // at work now, or the managers
        $id = DB::table('delivery_issues')->insertGetId([
            'order_id' => $order->id, 'shipment_id' => $shipment->id, 'issue_type' => $type, 'note' => $note,
            'opened_by' => null, 'assigned_to' => $owner,
            'sla_due_at' => now()->addMinutes((int) settings('orders.issue_sla_minutes')),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->orders->note($order, 'courier', $note, null, ['delivery_issue_id' => $id]);
        $this->notifications->send('delivery_issue', __(':no: :n', ['no' => $order->order_no, 'n' => $note]), $order->ship_name, [
            'link' => route('orders.show', $order), 'subject' => ['order', $order->id], 'order_moderator_id' => $owner,
            'group_key' => 'delivery_issue:'.$order->id,
        ] + ($urgentToManagers ? ['priority' => 'urgent', 'user_ids' => array_values(array_unique(array_filter(array_merge(app(DeskService::class)->managerIds(), [$owner]))))] : [])
          + ($owner ? [] : ['user_ids' => app(DeskService::class)->managerIds()]));
    }

    /** Before delivery the courier's COD must be ours; a different one means the parcel was changed outside IQS. */
    private function checkCod(Order $order, object $shipment, CourierUpdate $u): void
    {
        $final = in_array($u->status, ['delivered', 'partial_delivered', 'cancelled'], true) || OrderStatus::map()[$order->status_id]['final'];
        // Skip: same as ours, already flagged, or the very amount a manager already checked.
        $checked = $order->courier_mismatch_cod !== null && abs($u->codAmount - (float) $order->courier_mismatch_cod) < 1;
        if ($u->codAmount === null || $final || abs($u->codAmount - (float) $order->cod_amount) < 1 || $order->courier_mismatch_at || $checked) {
            return;
        }
        $order->forceFill(['courier_mismatch_at' => now(), 'courier_mismatch_cod' => $u->codAmount])->save();
        $this->orders->note($order, 'courier', __('Courier COD is ৳:c but the order says ৳:o: the parcel was changed outside IQS. Handover blocked until a manager checks.', [
            'c' => number_format($u->codAmount), 'o' => number_format((float) $order->cod_amount)]), null);
        $this->notifications->send('delivery_issue', __(':no: courier COD differs', ['no' => $order->order_no]),
            __('Steadfast ৳:c, order ৳:o. Check what the customer wants and fix the order.', ['c' => number_format($u->codAmount), 'o' => number_format((float) $order->cod_amount)]), [
                'link' => route('orders.show', $order), 'subject' => ['order', $order->id], 'priority' => 'urgent',
                'user_ids' => array_values(array_unique(array_filter([$order->moderator_id, ...app(DeskService::class)->managerIds()]))),
            ]);
    }

    public const MAX_ATTEMPTS = 5;

    /** Apply a saved message; anything that goes wrong is kept on the event (still open) instead of being lost. */
    public function applyEvent(CourierUpdate $u, int $eventId): string
    {
        try {
            return $this->apply($u, $eventId);
        } catch (\Throwable $e) {
            report($e);
            $this->fail($eventId, mb_substr($e->getMessage(), 0, 400));

            return 'error';
        }
    }

    /**
     * Messages that were saved but never applied (the process stopped, an error, the parcel not saved yet):
     * tried again, oldest first, up to MAX_ATTEMPTS each; then closed with the last error so it shows.
     */
    public function retryPending(int $limit = 50): int
    {
        $driver = app(CourierManager::class)->driver();
        $done = 0;
        $events = DB::table('courier_events')->whereNull('processed_at')->where('created_at', '<=', now()->subMinutes(2))
            ->where('attempts', '<', self::MAX_ATTEMPTS)->orderBy('id')->limit($limit)->get(['id', 'payload', 'attempts', 'error']);
        foreach ($events as $event) {
            DB::table('courier_events')->where('id', $event->id)->increment('attempts');
            $update = $driver->parseWebhook(json_decode((string) $event->payload, true) ?: []);
            if (! $update) {
                $this->mark($event->id, 'Unrecognised payload');

                continue;
            }
            $this->applyEvent($update, $event->id);
            $done++;
        }
        // Tried enough: closed with its last error, so the courier page can show it.
        foreach (DB::table('courier_events')->whereNull('processed_at')->where('attempts', '>=', self::MAX_ATTEMPTS)->limit(100)->get(['id', 'error']) as $e) {
            DB::table('courier_events')->where('id', $e->id)->update(['processed_at' => now(), 'error' => mb_substr('Gave up after '.self::MAX_ATTEMPTS.' tries: '.$e->error, 0, 500)]);
        }

        return $done;
    }

    /** Not applied: the error is kept and the message stays open for the retry. */
    private function fail(?int $eventId, string $error): void
    {
        if ($eventId) {
            DB::table('courier_events')->where('id', $eventId)->update(['error' => $error]);
        }
    }

    private function mark(?int $eventId, ?string $error): void
    {
        if ($eventId) {
            DB::table('courier_events')->where('id', $eventId)->update(['processed_at' => now(), 'error' => $error]);
        }
    }
}
