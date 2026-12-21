<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\User;
use App\Services\Customers\CustomerStats;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * The ONLY way an order changes status. Every transition is checked against
 * order_status_transitions (permission, reason, system-only), core gates
 * that cannot be bypassed, and writes an order_events row (KPI source) plus
 * a status note so the timeline reads as one story.
 */
class OrderStateMachine
{
    public const SOURCES = ['user', 'rule', 'webhook', 'scan', 'system'];

    /** @var list<callable(Order, array, array, ?User): void> */
    private static array $listeners = [];

    /** Modules (notifications, points, CAPI) react to transitions here. */
    public static function listen(callable $listener): void
    {
        self::$listeners[] = $listener;
    }

    /** Called before registering, so a re-booted app never runs a listener twice. */
    public static function resetListeners(): void
    {
        self::$listeners = [];
    }

    /**
     * @param  string  $source  user | rule | webhook | scan | system
     */
    public function transition(Order $order, string $toKey, ?User $user, string $source = 'user', ?int $reasonId = null, ?string $note = null, ?int $expectedLock = null): Order
    {
        $map = OrderStatus::map();
        $to = $map[OrderStatus::idFor($toKey)];

        return DB::transaction(function () use ($order, $to, $user, $source, $reasonId, $note, $expectedLock, $map) {
            // Re-read under lock: two people acting on one order at once.
            $fresh = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($expectedLock !== null && $fresh->lock_version !== $expectedLock) {
                throw ValidationException::withMessages(['order' => __('This order was changed by someone else. Reload and try again.')]);
            }
            $from = $map[$fresh->status_id];
            // A booking run holds it this very moment: a cancel or hold now would leave a parcel at the courier
            // that the order knows nothing about. Seconds normally; a stuck claim is released after 5 minutes.
            if ($source === 'user' && $fresh->booking_claim && $fresh->booking_claimed_at
                && Carbon::parse($fresh->booking_claimed_at)->gt(now()->subMinutes(5))) {
                throw ValidationException::withMessages(['status' => __('The courier is being booked right now. Try again in a few seconds.')]);
            }

            $rule = DB::table('order_status_transitions')
                ->where('from_status_id', $from['id'])->where('to_status_id', $to['id'])->where('is_active', true)->first();
            if (! $rule) {
                throw ValidationException::withMessages(['status' => __('An order cannot go from :from to :to.', ['from' => $from['name'], 'to' => $to['name']])]);
            }
            if ($rule->system_only && $source === 'user') {
                throw ValidationException::withMessages(['status' => __(':to is set by the system (scan, booking or courier), not by hand.', ['to' => $to['name']])]);
            }
            if ($source === 'user' && $rule->permission_key && ! $user?->can($rule->permission_key)) {
                throw ValidationException::withMessages(['status' => __('You are not allowed to move orders to :to.', ['to' => $to['name']])]);
            }
            if ($source === 'user' && $from['key'] === 'hold' && in_array($to['key'], ['record_verified', 'confirmed'], true) && ! $this->advanceSettled($fresh) && ! $user?->can('orders.approve')) {
                throw ValidationException::withMessages(['status' => __('This order needs ৳:a in advance (the delivery charge). Add the payment, or ask an admin to allow it without advance.', ['a' => number_format((float) $fresh->advance_required)])]);
            }
            // Out of stock or pre-order here: not to packaging unless an admin allowed it (or an admin confirms it).
            if (in_array($source, ['user', 'webhook', 'rule'], true) && $to['key'] === 'confirmed' && ! $fresh->stock_waived_at && ! $user?->can('orders.approve')
                && ($short = app(OrderService::class)->stockIssues($fresh))
                // Only pre-order items and a person confirms after the call: allowed, it waits in Pre-order (ConfirmationEffects).
                && ! ($source === 'user' && ! in_array('out_of_stock', $short, true))) {
                throw ValidationException::withMessages(['status' => __('Out of stock: :i. Swap it with Edit order, hold the order, or ask an admin to send it without stock.', ['i' => implode(', ', array_keys($short))])]);
            }
            if ($to['key'] === 'confirmed' && $from['key'] === 'no_answer' && $this->advanceOwed($fresh)) {
                throw ValidationException::withMessages(['status' => __('This order still needs ৳:a in advance (the delivery charge). Add the payment first.', ['a' => number_format((float) $fresh->advance_required)])]);
            }
            if ($to['key'] === 'confirmed' && app(OrderService::class)->hasUncheckedAdvance($fresh)) {
                throw ValidationException::withMessages(['status' => __('An advance is waiting for its check: check the TrxID and amount first (Payments to check), so the courier gets the right COD.')]);
            }
            if ($from['key'] === 'cancelled' && $to['key'] === 'new' && app(OrderService::class)->pendingCourierCancel($fresh)) {
                throw ValidationException::withMessages(['status' => __('The parcel still stands at the courier: delete it there and press "Deleted" first, then reopen.')]);
            }
            if ($from['key'] === 'cancelled' && $fresh->exchange_of_id && ($why = app(AfterSaleService::class)->reopenRefusal($fresh))) {
                throw ValidationException::withMessages(['status' => $why]);
            }
            // An exchange of an order from before T5 CRM starts with that order's stand-in line: nobody can pack it.
            if ($to['key'] === 'confirmed' && $fresh->exchange_of_id && AfterSaleService::hasStandInItem($fresh->id)) {
                throw ValidationException::withMessages(['status' => __('This exchange still has the old order\'s line, which is not a product. Put the real products on it with Edit order (add them, then remove that line), then confirm.')]);
            }
            if ($to['key'] === 'confirmed' && $fresh->taken_back_at) {
                throw ValidationException::withMessages(['status' => __('The old parcel still stands at the courier: delete it there and press "Deleted" first, so this order never has two parcels.')]);
            }
            if ($source === 'user' && $from['key'] === 'hold' && ! in_array($to['key'], $this->holdExits($fresh), true)) {
                throw ValidationException::withMessages(['status' => __('This order was held after :to. It goes back to where it was, not an earlier step.', ['to' => $to['name']])]);
            }
            // Fake orders (owner 2026-12-04): a moderator uses Report as fake; only a manager or owner cancels as fake.
            if ($source === 'user' && $to['key'] === 'cancelled' && $reasonId && ! $user?->can('orders.approve')
                && DB::table('status_reasons')->where('id', $reasonId)->value('system_key') === 'fake_order') {
                throw ValidationException::withMessages(['reason_id' => __('A fake order goes to a manager: use Report as fake (no points are cut).')]);
            }
            if (($rule->requires_reason || $to['requires_reason']) && ! $reasonId) {
                throw ValidationException::withMessages(['reason_id' => __('Choose a reason.')]);
            }

            // Core gate: nothing enters fulfilment without an active consignment.
            if ($to['group'] === 'fulfillment' && $from['group'] !== 'fulfillment' && ! $this->hasConsignment($fresh)) {
                throw ValidationException::withMessages(['status' => __('Book the courier first: no consignment ID yet.')]);
            }

            $previousAt = DB::table('order_events')->where('order_id', $fresh->id)->max('created_at');

            $fresh->status_id = $to['id'];
            $fresh->lock_version++;
            match ($to['key']) {
                'record_verified' => $fresh->verified_at ??= now(),
                'confirmed' => [$fresh->confirmed_at ??= now(), $fresh->confirmed_by ??= ($fresh->moderator_id ?? $user?->id)],
                default => null,
            };
            $fresh->hold_reason_id = $to['key'] === 'hold' ? $reasonId : null;
            if ($to['key'] !== 'hold') {
                $fresh->hold_expected_date = null;
            }
            $fresh->save();

            DB::table('order_events')->insert([
                'order_id' => $fresh->id,
                'from_status_id' => $from['id'],
                'to_status_id' => $to['id'],
                'source' => $source,
                'user_id' => $user?->id,
                'reason_id' => $reasonId,
                'seconds_since_previous' => $previousAt ? max(0, now()->diffInSeconds($previousAt, true)) : max(0, now()->diffInSeconds($fresh->created_at, true)),
                'created_at' => now(),
            ]);

            $reasonLabel = $reasonId ? DB::table('status_reasons')->where('id', $reasonId)->value('label_en') : null;
            DB::table('order_notes')->insert([
                'order_id' => $fresh->id,
                'note_type' => 'status',
                'body' => trim($from['name'].' → '.$to['name'].($reasonLabel ? ' · '.$reasonLabel : '').($note ? ' · '.$note : '')),
                'meta' => json_encode(['from' => $from['key'], 'to' => $to['key'], 'source' => $source, 'reason_id' => $reasonId]),
                'status_at_time_id' => $to['id'],
                'user_id' => $user?->id,
                'created_at' => now(),
            ]);

            foreach (self::$listeners as $listener) {
                $listener($fresh, $from, $to, $user);
            }

            // Delivered or returned changes what the customer's counts say, everywhere.
            CustomerStats::refresh([$fresh->customer_id]);

            $order->setRawAttributes($fresh->getAttributes(), true);

            return $order;
        });
    }

    /** @return list<array{key: ?string, name: string, color: string, requires_reason: bool, reason_type: string}> statuses this user may move the order to */
    public function allowedTargets(Order $order, User $user): array
    {
        $map = OrderStatus::map();
        $exits = $map[$order->status_id]['key'] === 'hold' ? $this->holdExits($order) : null;

        return DB::table('order_status_transitions')
            ->where('from_status_id', $order->status_id)->where('is_active', true)->where('system_only', false)
            ->get()
            ->filter(fn ($t) => ! $t->permission_key || $user->can($t->permission_key))
            ->filter(fn ($t) => $map[$t->to_status_id]['active'])
            ->filter(fn ($t) => $exits === null || in_array($map[$t->to_status_id]['key'], $exits, true))
            ->map(fn ($t) => [
                'key' => $map[$t->to_status_id]['key'],
                'name' => $map[$t->to_status_id]['name'],
                'color' => $map[$t->to_status_id]['color'],
                'requires_reason' => (bool) $t->requires_reason || $map[$t->to_status_id]['requires_reason'],
                'reason_type' => match ($map[$t->to_status_id]['key']) {
                    'cancelled' => 'cancel', 'hold' => 'hold', 'returned' => 'return', default => 'status',
                },
            ])->values()->all();
    }

    /**
     * Where a held order may go: back to the step it was held from, never an
     * earlier one. CN booked: packaging. Held after Confirmed: Confirmed (books the courier).
     * Held before or during the call: the call again, or Confirmed.
     */
    public function holdExits(Order $order, ?string $heldFrom = null): array
    {
        if ($this->hasConsignment($order) && ! $order->taken_back_at) {
            return ['ready_for_packaging', 'cancelled'];
        }
        $heldFrom ??= $this->heldFrom($order);

        return $heldFrom === 'confirmed' ? ['confirmed', 'cancelled'] : ['record_verified', 'confirmed', 'cancelled'];
    }

    /** Not an advance hold, or the advance is in (counted), or an admin allowed it without. */
    public function advanceSettled(Order $order): bool
    {
        $advanceHold = DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'advance_wait')->value('id');

        return (int) $order->hold_reason_id !== (int) $advanceHold || ! $order->advance_required || $order->advance_waived_at
            || (float) $order->advance_verified + 0.001 >= (float) $order->advance_required;
    }

    /**
     * Moved from its advance hold to No response by the system (3 missed calls) and the advance is still not in:
     * Confirm must ask for it again (DeskController puts it back on the advance hold).
     */
    public function advanceOwed(Order $order): bool
    {
        if (OrderStatus::map()[$order->status_id]['key'] !== 'no_answer' || ! (float) $order->advance_required || $order->advance_waived_at
            || (float) $order->advance_verified + 0.001 >= (float) $order->advance_required) {
            return false;
        }
        $left = DB::table('order_events')->where('order_id', $order->id)->where('from_status_id', OrderStatus::idFor('hold'))->orderByDesc('id')->first(['to_status_id', 'source']);

        return $left && (int) $left->to_status_id === OrderStatus::idFor('no_answer') && $left->source === 'system';
    }

    /** The status the order was in when it was last put on hold. */
    public function heldFrom(Order $order): ?string
    {
        $from = DB::table('order_events')->where('order_id', $order->id)->where('to_status_id', OrderStatus::idFor('hold'))->orderByDesc('id')->value('from_status_id');

        return $from ? (OrderStatus::map()[$from]['key'] ?? null) : null;
    }

    private function hasConsignment(Order $order): bool
    {
        return Schema::hasTable('shipments')
            && DB::table('shipments')->where('order_id', $order->id)->where('is_active', true)->whereNotNull('consignment_id')->exists();
    }
}
