<?php

namespace App\Services\Points;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\User;
use App\Services\Customers\CustomerStats;
use App\Services\Orders\DeskService;
use App\Services\Orders\OrderTimeline;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Turns what happened to an order into point triggers with their context.
 * Called from the state machine listener and from claim / reassign / edit /
 * escalation, so every point comes from a recorded event, never self-report.
 */
class PointHooks
{
    public function __construct(private PointsEngine $engine) {}

    /** status system_key => point trigger */
    public const STATUS_TRIGGERS = [
        'confirmed' => 'order_confirmed', 'packed' => 'order_packed', 'delivered' => 'order_delivered',
        'partial_delivered' => 'order_partial', 'returned' => 'order_returned', 'cancelled' => 'order_cancelled',
    ];

    public function transition(Order $order, array $from, array $to, ?User $actor): void
    {
        $trigger = self::STATUS_TRIGGERS[$to['key']] ?? null;
        // Report as fake (owner 2026-12-04): a manager approved it as fake, so the cancel cuts nobody's points.
        // An exchange order (AfterSaleService) is service on a sale already made: no points for it either way.
        // The rest of a split order (SplitDelivery) is the same sale: its points were the first order's.
        if ($order->exchange_of_id || $order->split_of_id) {
            $trigger = null;
        }
        if ($trigger === 'order_cancelled' && DB::table('fake_order_reports')->where('order_id', $order->id)->where('status', 'approved')->exists()) {
            $trigger = null;
        }
        // Could not reach the customer after enough tries, each with its call proof (owner 2026-12-06): an honest
        // effort, so the cancel cuts no point and nobody needs to park the order to dodge it.
        if ($trigger === 'order_cancelled' && $this->reachedOutEnough($order)) {
            $trigger = null;
        }
        if ($trigger) {
            $this->engine->fire($trigger, $order, $this->context($trigger, $order, $actor), $this->people($trigger, $order, $actor));
            if ($trigger === 'order_confirmed') {
                $this->flagFastConfirm($order, $actor);
                // Covering for an away colleague: the one who confirmed it earns order_helped; the order stays the colleague's.
                if ($actor && $order->covered_for_id && $order->covered_for_id !== $actor->id) {
                    $this->engine->fire('order_helped', $order, [], ['actor' => $actor->id]);
                }
            }
        }

        if ($to['final']) {
            $this->engine->settle($order);
        }
    }

    /**
     * "Test on an order": the inputs each trigger would see for this order now,
     * and which rules would match. Writes nothing.
     *
     * @return array<string, array{context: array, rules: Collection}>
     */
    public function preview(Order $order): array
    {
        $out = [];
        $triggers = array_filter(['order_claimed', self::STATUS_TRIGGERS[OrderStatus::map()[$order->status_id]['key']] ?? null]);
        foreach ($triggers as $t) {
            $ctx = $this->context($t, $order, null);
            $out[$t] = ['context' => $ctx, 'rules' => $this->engine->matching($t, $ctx)];
        }

        return $out;
    }

    private function context(string $trigger, Order $order, ?User $actor): array
    {
        return match ($trigger) {
            'order_claimed' => ['minutes_waiting' => $this->minutesWaiting($order)],
            'order_confirmed' => ['minutes_since_claim' => $this->minutesSinceClaim($order), 'risky' => $this->risky($order), 'by_rule' => $actor === null && $this->confirmedByRule($order)],
            'order_packed' => ['minutes_since_release' => $this->minutesSinceRelease($order)],
            'order_delivered' => ['channel' => $order->channel, 'saved' => (bool) $order->had_setback, 'risky' => $this->risky($order), 'advance_taken' => $this->advanceTaken($order)] + $this->followUp($order),
            'order_partial' => ['channel' => $order->channel, 'risky' => $this->risky($order), 'blame' => $this->lastReasonBlame($order)],
            'order_returned' => ['channel' => $order->channel, 'risky' => $this->risky($order), 'blame' => $this->lastReasonBlame($order)],
            'order_cancelled' => ['channel' => $order->channel, 'shipped' => (bool) $order->active_shipment_id, 'risky' => $this->risky($order),
                'blame' => $this->lastReasonBlame($order), 'advance_asked' => $this->advanceAsked($order), 'advance_taken' => $this->advanceTaken($order)],
            default => [],
        };
    }

    private function people(string $trigger, Order $order, ?User $actor): array
    {
        return match ($trigger) {
            'order_packed' => ['packer' => $this->labelScanned($order) ? $actor?->id : null],
            'order_delivered', 'order_partial', 'order_returned' => ['order_moderator' => $order->covered_for_id ?? $order->confirmed_by ?? $order->moderator_id, 'packer' => $this->packer($order)],
            default => ['order_moderator' => $order->moderator_id, 'actor' => $actor?->id],
        };
    }

    /** The return reason was set after the parcel came back: the blame rules (sales, packaging) can now match. */
    public function returnReasonSet(Order $order): void
    {
        $this->engine->fire('order_returned', $order, $this->context('order_returned', $order, null), $this->people('order_returned', $order, null));
        $this->engine->settle($order);
    }

    public function claimed(Order $order, User $user): void
    {
        $this->engine->fire('order_claimed', $order, $this->context('order_claimed', $order, $user), ['order_moderator' => $user->id, 'actor' => $user->id]);
    }

    public function reassigned(Order $order, ?int $previousModerator, int $reasonId): void
    {
        $blame = DB::table('status_reasons')->where('id', $reasonId)->value('blame_stage') ?? 'none';
        $this->engine->fire('order_reassigned', $order, ['blame' => $blame], ['previous_moderator' => $previousModerator, 'order_moderator' => $order->moderator_id]);
    }

    public function amended(Order $order, int $reasonId, bool $afterPack): void
    {
        $blame = DB::table('status_reasons')->where('id', $reasonId)->value('blame_stage') ?? 'none';
        // Counted once per order and rule (the ledger is unique per order + rule + person).
        $this->engine->fire('amendment', $order, ['blame' => $blame, 'after_pack' => $afterPack], ['order_moderator' => $order->moderator_id ?? $order->created_by]);
    }

    public function escalated(Order $order, ?int $holderId = null): void
    {
        $this->engine->fire('issue_escalated', $order, [], ['order_moderator' => $holderId ?? $order->moderator_id]);
    }

    /** Someone solved a delivery issue; others_order: it was not their own order (they helped a colleague). */
    public function issueSolved(Order $order, int $userId): void
    {
        $this->engine->fire('issue_solved', $order, ['others_order' => $order->moderator_id !== $userId], ['actor' => $userId]);
    }

    /** The moderator asked for extra minutes on the action timer. */
    public function timerExtended(Order $order, int $userId, int $extensionsToday): void
    {
        $this->engine->fire('timer_extended', $order, ['extensions_today' => $extensionsToday], ['actor' => $userId]);
    }

    /** The order was finished (moved on) before its time limit. */
    public function timerBeaten(Order $order, int $userId): void
    {
        $this->engine->fire('timer_beaten', $order, [], ['actor' => $userId]);
    }

    /** The time limit passed on an order (it stays with the person). */
    public function timerMissed(?Order $order, int $userId, int $releasesToday): void
    {
        $this->engine->fire('timer_missed', $order, ['releases_today' => $releasesToday], ['actor' => $userId]);
    }

    public function fakeStatus(?Order $order, int $userId): void
    {
        $this->engine->fire('fake_status', $order, [], ['actor' => $userId, 'order_moderator' => $userId]);
    }

    /** Integrity: a web order confirmed seconds after taking it is not a real call. Manager reviews it. */
    private function flagFastConfirm(Order $order, ?User $actor): void
    {
        $minutes = $this->minutesSinceClaim($order);
        if ($actor && $minutes !== null && $order->channel === 'web' && $minutes < (float) settings('points.min_confirm_minutes')) {
            DB::table('integrity_flags')->insert([
                'order_id' => $order->id, 'user_id' => $actor->id, 'flag_type' => 'too_fast_confirm', 'detected_by' => 'system',
                'details' => __('Confirmed :s seconds after taking the order.', ['s' => (int) round($minutes * 60)]), 'status' => 'open',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function minutesWaiting(Order $order): float
    {
        $taken = DB::table('order_assignments')->where('order_id', $order->id)->orderBy('id')->value('started_at');

        return round($order->created_at->diffInSeconds($taken ? Carbon::parse($taken) : now(), true) / 60, 1);
    }

    private function minutesSinceClaim(Order $order): ?float
    {
        $claimedAt = DB::table('order_assignments')->where('order_id', $order->id)->where('user_id', $order->moderator_id)->orderByDesc('id')->value('started_at');
        $confirmedAt = DB::table('order_events')->where('order_id', $order->id)->where('to_status_id', OrderStatus::idFor('confirmed'))->orderByDesc('id')->value('created_at');

        // Net: time the customer made us wait (No answer, On hold) is not counted against the moderator.
        return $claimedAt ? round(app(OrderTimeline::class)->netSeconds($order->id, Carbon::parse($claimedAt), $confirmedAt ? Carbon::parse($confirmedAt) : now()) / 60, 1) : null;
    }

    private function confirmedByRule(Order $order): bool
    {
        return DB::table('order_events')->where('order_id', $order->id)->where('to_status_id', OrderStatus::idFor('confirmed'))->orderByDesc('id')->value('source') === 'rule';
    }

    /**
     * A follow-up sale: the customer bought (and received) before, and this
     * time the moderator brought the order in themselves (chat or phone).
     *
     * @return array{repeat_customer: bool, own_entry: bool, days_since_last_order: ?float}
     */
    private function followUp(Order $order): array
    {
        $previous = DB::table('orders')->where('customer_id', $order->customer_id)->where('id', '<', $order->id)->orderByDesc('id')
            ->get(['status_id', 'created_at']);

        return [
            'repeat_customer' => DB::table('orders as o')->where('o.id', $order->id)->whereRaw(CustomerStats::repeatBeforeSql('o'))->exists(),
            'own_entry' => $order->channel !== 'web' && $order->moderator_id && (int) $order->created_by === (int) $order->moderator_id,
            'days_since_last_order' => $previous->isNotEmpty() ? round($order->created_at->diffInHours($previous->first()->created_at, true) / 24, 1) : null,
        ];
    }

    /** Not verified by the rules = the moderator chose to send a risky order. */
    private function risky(Order $order): bool
    {
        $outcome = DB::table('verification_runs')->where('order_id', $order->id)->orderByDesc('id')->value('outcome');

        return in_array($outcome, ['manual_review', 'hold_for_advance'], true);
    }

    private function packer(Order $order): ?int
    {
        return DB::table('order_events')->where('order_id', $order->id)->where('to_status_id', OrderStatus::idFor('packed'))->orderByDesc('id')->value('user_id');
    }

    /** Minutes from reaching the packaging queue to now. */
    private function minutesSinceRelease(Order $order): ?float
    {
        return $order->packaging_sent_at ? round(now()->diffInSeconds($order->packaging_sent_at, true) / 60, 1) : null;
    }

    /** Cancelled as Could not reach customer, with the set number of No response tries that have their call proof. */
    private function reachedOutEnough(Order $order): bool
    {
        $need = (int) settings('points.unreachable_proof_calls');
        $reasonId = DB::table('order_events')->where('order_id', $order->id)->orderByDesc('id')->value('reason_id');
        if ($need < 1 || ! $reasonId || DB::table('status_reasons')->where('id', $reasonId)->value('system_key') !== 'unreachable') {
            return false;
        }
        $tries = count(app(DeskService::class)->proofTries($order->id));
        if ($tries < $need) {
            return false;
        }
        DB::table('order_notes')->insert([
            'order_id' => $order->id, 'note_type' => 'system', 'body' => __('No point cut: the customer could not be reached in :n calls, each with its proof.', ['n' => $tries]),
            'status_at_time_id' => $order->status_id, 'user_id' => null, 'created_at' => now(),
        ]);

        return true;
    }

    private function lastReasonBlame(Order $order): string
    {
        $reasonId = DB::table('order_events')->where('order_id', $order->id)->orderByDesc('id')->value('reason_id');

        return ($reasonId ? DB::table('status_reasons')->where('id', $reasonId)->value('blame_stage') : null) ?? 'none';
    }

    /** The customer paid an advance on this order (recorded, not rejected). */
    private function advanceTaken(Order $order): bool
    {
        return DB::table('order_payments')->where('order_id', $order->id)->whereIn('payment_type', ['advance', 'adjustment'])
            ->whereIn('status', ['verified', 'pending_verification'])->where('amount', '>', 0)->exists();
    }

    private function advanceAsked(Order $order): bool
    {
        $advanceHold = DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'advance_wait')->value('id');

        return DB::table('order_payments')->where('order_id', $order->id)->exists()
            || DB::table('order_events')->where('order_id', $order->id)->where('reason_id', $advanceHold)->exists()
            || DB::table('order_notes')->where('order_id', $order->id)->whereIn('note_type', ['call', 'chat'])->where('body', 'like', '%advance%')->exists();
    }

    /** The packer opened this order by scanning its label (camera or scanner), not by typing the code. */
    private function labelScanned(Order $order): bool
    {
        return ! (bool) DB::table('scan_logs')->where('order_id', $order->id)->where('station', 'packaging')->where('result', 'ok')->orderByDesc('id')->value('manual');
    }
}
