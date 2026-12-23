<?php

namespace App\Services\Courier;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\User;
use App\Services\Courier\Data\BookingRequest;
use App\Services\Courier\Data\BookingResult;
use App\Services\NotificationService;
use App\Services\Orders\DeskService;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderStateMachine;
use Illuminate\Support\Facades\DB;

/**
 * Bulk courier booking for Confirmed orders. Invoice = our order number, so a
 * repeated booking returns the same consignment. Each booked order gets an
 * active shipment, a label (barcode = order no + version) and moves to
 * Ready for packaging; that move is only possible with a consignment ID.
 */
class BookingService
{
    public function __construct(private CourierManager $courier, private OrderStateMachine $machine, private OrderService $orders, private NotificationService $notifications) {}

    /**
     * @param  list<int>  $orderIds
     * @param  bool  $swap  who delivers was changed after booking (OwnDelivery::choose): the order is past Confirmed, it
     *                      gets its new parcel and label and stays at the step it is on
     * @return array{booked: list<string>, failed: array<string, string>}
     */
    public function book(array $orderIds, ?User $by, bool $swap = false): array
    {
        $confirmed = OrderStatus::idFor('confirmed');
        $orders = Order::whereIn('id', $orderIds)->when(! $swap, fn ($q) => $q->where('status_id', $confirmed))->get()->keyBy('order_no');
        $hotline = (string) settings('store.hotline');
        // While the CRM is being tried out, parcels carry a mark before the name (Settings > Courier; empty: none).
        $prefix = trim((string) settings('courier.name_prefix'));
        // Same trial: a fixed address instead of the customer's (empty: the real address).
        $testAddress = trim((string) settings('courier.test_address'));
        $result = ['booked' => [], 'failed' => [], 'kind' => []];
        // An address the courier cannot take is not sent at all: it fails at once with what to do (addressProblem).
        foreach ($orders as $no => $o) {
            // Own delivery: our rider reads the address on the label, so the courier's address rules do not apply.
            if ($o->delivery_by !== 'own' && ($problem = self::addressProblem($o))) {
                $result['failed'][$no] = $problem;
                $result['kind'][$no] = 'rejected';
                $orders->forget($no);
            }
        }

        // The courier takes each invoice once: after a deleted parcel the order is booked as IQ10007-2.
        $invoices = $orders->mapWithKeys(fn (Order $o) => [$o->order_no => self::invoiceFor($o)]);
        $byInvoice = $invoices->flip();
        // An exchange whose old pieces come back: the rider is told on the parcel to take them (AfterSaleService).
        $takeBack = DB::table('after_sales')->whereIn('exchange_order_id', $orders->pluck('id'))->where('item_back', 'back')->pluck('exchange_order_id')->flip();
        $requests = $orders->map(fn (Order $o) => new BookingRequest(
            invoice: $invoices[$o->order_no],
            // A mark ending in "_" joins the name (crm_Name); any other mark is followed by a space (T_CRM Name).
            recipientName: $prefix === '' ? $o->ship_name : (str_ends_with($prefix, '_') ? $prefix : $prefix.' ').$o->ship_name,
            recipientPhone: $o->ship_phone,
            recipientAddress: $testAddress !== '' ? $testAddress : self::addressFor($o),
            codAmount: (float) $o->cod_amount,
            note: trim((isset($takeBack[$o->id]) ? __('EXCHANGE: take the old item back from the customer.').' ' : '').($hotline ? __('Any problem: call :h', ['h' => $hotline]) : '')) ?: null,
        ))->values()->all();

        if ($requests === []) {
            return $result;
        }

        // Own delivery (owner 2026-12-23): our own rider takes it, so nothing is sent to the courier. The order still gets
        // a parcel of its own (courier "own", number OWN-<order no>), so its label, packaging and money work as always.
        $own = $orders->filter(fn (Order $o) => $o->delivery_by === 'own')->mapWithKeys(fn (Order $o) => [$invoices[$o->order_no] => true])->all();
        $responses = [];
        foreach (array_keys($own) as $invoice) {
            $responses[$invoice] = new BookingResult(invoice: $invoice, ok: true, consignmentId: OwnDelivery::PREFIX.$invoice, status: 'pending');
        }
        $forCourier = array_values(array_filter($requests, fn (BookingRequest $r) => ! isset($own[$r->invoice])));
        $driver = $this->courier->driver();
        try {
            $responses += $forCourier ? $driver->bookBulk($forCourier) : [];
        } catch (\Throwable $e) {
            foreach ($orders->keys() as $no) {
                if (isset($own[$invoices[$no]])) {
                    continue; // an own delivery never waits for the courier
                }
                $result['failed'][$no] = $e->getMessage();
                $result['kind'][$no] = str_contains($e->getMessage(), 'keys are missing') ? 'auth' : 'temporary';
            }
        }

        foreach ($responses as $sent => $r) {
            $invoice = $byInvoice[$sent] ?? null; // results below are keyed by our order number
            $order = $invoice ? ($orders[$invoice] ?? null) : null;
            if (! $order) {
                continue;
            }
            if (! $r->ok || ! $r->consignmentId) {
                $result['failed'][$invoice] = $r->error ?: __('Courier did not return a consignment ID.');
                $result['kind'][$invoice] = $r->ok ? 'temporary' : $r->kind;

                continue;
            }

            try {
                $courierName = isset($own[$sent]) ? OwnDelivery::COURIER : $driver->name();
                $movedTo = DB::transaction(function () use ($order, $r, $by, $courierName, $swap) {
                    $now = OrderStatus::map()[Order::whereKey($order->id)->lockForUpdate()->value('status_id')];
                    DB::table('shipments')->where('order_id', $order->id)->where('is_active', true)->update(['is_active' => false, 'updated_at' => now()]);
                    $shipmentId = DB::table('shipments')->insertGetId([
                        'order_id' => $order->id, 'courier' => $courierName, 'consignment_id' => $r->consignmentId,
                        'tracking_code' => $r->trackingCode, 'tracking_link' => is_string($r->trackingLink) && str_starts_with($r->trackingLink, 'https://') ? mb_substr($r->trackingLink, 0, 255) : null, 'cod_amount' => $order->cod_amount, 'courier_status' => $r->status,
                        'booked_by' => $by?->id, 'booked_at' => now(), 'is_active' => true, 'raw_booking' => json_encode($r->raw),
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $order->forceFill(['active_shipment_id' => $shipmentId, 'pickup_date' => $order->pickup_date ?? now()->toDateString(),
                        'booking_state' => 'none', 'booking_error' => null, 'packaging_sent_at' => $swap ? ($order->packaging_sent_at ?? now()) : now()])->save();
                    $this->issueLabel($order, $shipmentId, $by, null);
                    $this->orders->note($order, 'courier', $courierName === OwnDelivery::COURIER
                        ? __('Own delivery: nothing booked at the courier. Our rider collects ৳:cod.', ['cod' => $order->cod_amount])
                        : __('Booked with :c · CN :cn · COD ৳:cod', ['c' => ucfirst($courierName), 'cn' => $r->consignmentId, 'cod' => $order->cod_amount]), $by);
                    if ($swap && in_array($now['key'], OwnDelivery::CHANGE_AT, true)) {
                        return null; // who delivers changed: it stays at its step, with the new parcel and label
                    }
                    if ($now['key'] !== 'confirmed') {
                        return $now['name']; // moved while the courier was booking: the parcel is real, the order stays where it went
                    }
                    $this->machine->transition($order, 'ready_for_packaging', $by, 'system', null, 'CN '.$r->consignmentId);

                    return null;
                });
                $result['booked'][] = $invoice;
                if ($movedTo && $courierName === OwnDelivery::COURIER) {
                    app(OwnDelivery::class)->dropIfOwn($order, $by); // cancelled meanwhile: no courier to delete it at
                } elseif ($movedTo) {
                    $this->bookedAfterMove($order->fresh(), (string) $r->consignmentId, $movedTo);
                }
            } catch (\Throwable $e) {
                $result['failed'][$invoice] = $e->getMessage();
                $result['kind'][$invoice] = 'temporary';
            }
        }

        return $result;
    }

    /** The order was cancelled or held while the courier was creating its parcel: the people on it must delete it there or move the order on. */
    private function bookedAfterMove(Order $order, string $cn, string $status): void
    {
        $this->orders->note($order, 'courier', __('Booked (CN :cn) while the order was moved to :s. Delete it at the courier, or move the order on to packaging.', ['cn' => $cn, 's' => $status]), null);
        $this->notifications->send('courier_cancel_needed', __('Delete :no at the courier', ['no' => $order->order_no]),
            __('The courier created CN :cn while the order was moved to :s. Delete it in the courier panel and press "Deleted" on the order, or move the order on to packaging.', ['cn' => $cn, 's' => $status]), [
                'link' => route('orders.show', $order), 'subject' => ['order', $order->id], 'priority' => 'urgent',
                'user_ids' => array_values(array_unique(array_filter([$order->moderator_id, ...app(DeskService::class)->managerIds()]))),
            ]);
    }

    /** The invoice sent to the courier: the order number, plus -2, -3 after a parcel was deleted at the courier. */
    /**
     * The longest address Steadfast takes, in bytes (a Bangla letter is 3). Past about 510 it answers only
     * "HTTP 500 Server Error": IQ13400 on 2026-12-16 was refused three times at 520 and booked at once when
     * shortened; the longest ever taken was 504.
     */
    public const MAX_ADDRESS_BYTES = 500;

    /** The address as the courier gets it. */
    public static function addressFor(Order $order): string
    {
        return collect([$order->ship_address, $order->ship_thana, $order->ship_district])->filter()->join(', ');
    }

    /** Why the courier cannot take this order's address, in words the moderator can act on; null when it is fine. */
    public static function addressProblem(Order $order): ?string
    {
        if (trim((string) settings('courier.test_address')) !== '') {
            return null; // the trial address goes out instead
        }
        $over = strlen(self::addressFor($order)) - self::MAX_ADDRESS_BYTES;

        return $over > 0
            ? __('The address is too long for the courier. Make it at least :n letters shorter in Edit order (the same thing is often written twice), then send it again.', ['n' => (int) ceil($over / 3)])
            : null;
    }

    public static function invoiceFor(Order $order): string
    {
        $deleted = DB::table('shipments')->where('order_id', $order->id)->whereNotNull('cancelled_at')->count();

        return $deleted ? $order->order_no.'-'.($deleted + 1) : $order->order_no;
    }

    /**
     * A new label for the order's current version. Older labels are voided,
     * so an out-of-date parcel can never be scanned through.
     */
    public function issueLabel(Order $order, int $shipmentId, ?User $by, ?string $voidReason): string
    {
        DB::table('shipment_labels')->where('order_id', $order->id)->whereNull('voided_at')
            ->update(['voided_at' => now(), 'void_reason' => $voidReason ?? __('Replaced'), 'updated_at' => now()]);

        $barcode = $order->order_no.'-'.$order->current_version;
        $n = 1;
        while (DB::table('shipment_labels')->where('barcode', $barcode)->exists()) {
            $barcode = $order->order_no.'-'.$order->current_version.'-'.(++$n);
        }

        DB::table('shipment_labels')->insert([
            'shipment_id' => $shipmentId, 'order_id' => $order->id, 'order_version' => $order->current_version,
            'barcode' => $barcode, 'cod_on_label' => $order->cod_amount, 'printed_by' => $by?->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $order->forceFill(['label_version' => $order->current_version])->save();

        return $barcode;
    }
}
