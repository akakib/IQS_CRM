<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\User;
use App\Services\Catalog\StockService;
use App\Services\Courier\BookingService;
use App\Services\Courier\CourierManager;
use App\Services\NotificationService;
use App\Services\Points\PointHooks;
use App\Services\Work\DeskRules;
use App\Services\Work\WorkCalendar;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The order desk: who holds which order and until when.
 *
 * - Take next: the oldest waiting website order, never picked by hand.
 * - Action timer: runs on ONE order per moderator at a time (their oldest);
 *   when it passes, the order goes back to New and the next timer starts.
 * - No response: the order leaves the Call tab and returns after a delay.
 * - Send to packaging: courier booking runs in the background; the order
 *   reaches the packaging queue only once a consignment exists.
 *
 * Due times are plain columns, so "is it due?" is answered by a WHERE at
 * click time. The cron sweep (desk:tick) only catches what nobody touched.
 */
class DeskService
{
    /** Website orders waiting for a moderator's first action. */
    private const ACTIVE = ['new', 'record_verified'];

    public function __construct(
        private OrderStateMachine $machine,
        private OrderService $orders,
        private WorkCalendar $calendar,
        private NotificationService $notifications,
        private DeskRules $rules,
    ) {}

    // ── Taking and assigning ─────────────────────────────────

    /** Orders anyone may be given: unassigned, still before confirmation. */
    public function waitingQuery()
    {
        return DB::table('orders')->whereNull('moderator_id')
            ->whereIn('status_id', OrderStatus::idsFor(['new', 'record_verified', 'no_answer']));
    }

    /**
     * New orders first (owner 2026-12-06): of the orders anyone may be given, the ones not called yet (New, Record
     * verified) go out before a No response order that lost its person; the oldest first inside each.
     */
    public function newFirst($query)
    {
        return $query->orderByRaw('CASE WHEN status_id = ? THEN 1 ELSE 0 END', [OrderStatus::idFor('no_answer')])->orderBy('id');
    }

    /** One person holds at most this many orders waiting for an advance (they do not count in the active limit). */
    public const ADVANCE_CAP = 5;

    /**
     * Orders held for an advance that nobody owns yet. The call to ask for the
     * advance (and check the address, and upsell) is a call like any other, so
     * these are taken from the queue too: after the New and Call orders.
     */
    public function waitingAdvanceQuery()
    {
        return DB::table('orders')->whereNull('moderator_id')->where('status_id', OrderStatus::idFor('hold'))
            ->where('hold_reason_id', $this->advanceReasonId())->whereNull('advance_waived_at')->whereNotNull('advance_required');
    }

    /**
     * "Waiting to be taken", the one definition for every screen (Order management, Dashboard, Orders):
     * nobody holds it and it is New, Record verified, No answer, or an advance hold still to be called.
     */
    public function whereWaiting($query, string $alias = 'orders')
    {
        $advance = $this->advanceReasonId();

        return $query->whereNull("{$alias}.moderator_id")->where(fn ($w) => $w->whereIn("{$alias}.status_id", OrderStatus::idsFor(['new', 'record_verified', 'no_answer']))
            ->orWhere(fn ($h) => $h->where("{$alias}.status_id", OrderStatus::idFor('hold'))->where("{$alias}.hold_reason_id", $advance)
                ->whereNull("{$alias}.advance_waived_at")->whereNotNull("{$alias}.advance_required")));
    }

    /** @return list<int> the hold reasons for stock: out of stock, pre-order (stock arriving) */
    public function stockReasonIds(): array
    {
        $app = app();
        if (! $app->bound('desk.stock-reason-ids')) {
            $app->instance('desk.stock-reason-ids', DB::table('status_reasons')->where('reason_type', 'hold')->whereIn('system_key', ['stock_out', 'awaiting_stock'])
                ->pluck('id')->map(fn ($id) => (int) $id)->all());
        }

        return $app->make('desk.stock-reason-ids');
    }

    /** On hold for the advance (delivery charge), not allowed without it: the order still needs its call. */
    public function isAdvanceHold(object $order): bool
    {
        return OrderStatus::map()[$order->status_id]['key'] === 'hold' && ! $order->advance_waived_at
            && $order->hold_reason_id && (int) $order->hold_reason_id === (int) $this->advanceReasonId();
    }

    /** The hold reason of an order waiting for a pre-order item (its own Pre-order tab). Kept for the request. */
    public function preorderReasonId(): int
    {
        return (int) ($this->holdReasonIds()['awaiting_stock'] ?? 0);
    }

    /** The Pre-order tab holds both: a pre-order item and a stock-out item, all waiting for stock (owner 2026-12-20). */
    public function stockWaitReasonIds(): array
    {
        $ids = $this->holdReasonIds();

        return [(int) ($ids['awaiting_stock'] ?? 0), (int) ($ids['stock_out'] ?? 0)];
    }

    /**
     * The Pre-order tab's cards: one per product still waiting, how many orders, how much (kg, or pieces for an item
     * with no weight) and the expected date. $scope is the Desk's own (whose orders, search, filters). One query.
     */
    public function preorderCards(callable $scope): \Illuminate\Support\Collection
    {
        $g = \App\Support\Units::lineGramsSql('i', 'v'); // a pack with no weight typed counts by its size (250 g)

        return DB::table('order_items as i')->join('orders', 'orders.id', '=', 'i.order_id')
            ->join('product_variants as v', 'v.id', '=', 'i.variant_id')->join('products as p', 'p.id', '=', 'v.product_id')
            ->tap($scope)->where('orders.status_id', OrderStatus::idFor('hold'))->whereIn('orders.hold_reason_id', $this->stockWaitReasonIds())
            ->whereIn('v.availability_status', ['backorder', 'out_of_stock'])->whereNull('i.stock_arrived_at')
            ->groupBy('p.id', 'p.name', 'p.image_url')
            ->selectRaw('p.id, p.name, p.image_url, COUNT(DISTINCT orders.id) as orders, COALESCE(SUM('.$g.'), 0) as grams, SUM(i.qty) as qty,
                COALESCE(SUM(CASE WHEN v.availability_status = \'out_of_stock\' THEN '.$g.' END), 0) as out_grams, SUM(CASE WHEN v.availability_status = \'out_of_stock\' THEN 1 ELSE 0 END) as out_lines,
                SUM(CASE WHEN '.$g.' = 0 THEN 1 ELSE 0 END) as unweighed, MAX(v.expected_restock_date) as expected,
                MAX(v.backorder_limit_qty) as limit_qty, MAX(v.backorder_taken_qty) as taken_qty,
                COUNT(DISTINCT CASE WHEN '.OrderService::notToldSql('orders').' THEN orders.id END) as not_told')
            ->orderByRaw('MIN(orders.created_at)')->get();
    }

    public function advanceReasonId(): ?int
    {
        return (int) ($this->holdReasonIds()['advance_wait'] ?? 0);
    }

    /** The two hold reasons the Desk sorts by, read once for the request (tabs, pulse, follow-ups ask many times). */
    private function holdReasonIds(): array
    {
        $app = app();
        if (! $app->bound('desk.hold-reason-ids')) {
            $app->instance('desk.hold-reason-ids', DB::table('status_reasons')->where('reason_type', 'hold')
                ->whereIn('system_key', ['advance_wait', 'awaiting_stock', 'stock_out'])->pluck('id', 'system_key')->map(fn ($id) => (int) $id)->all());
        }

        return $app->make('desk.hold-reason-ids');
    }

    /**
     * An advance hold nobody has called yet that is a call to make now, the Call tab's rule (owner 2026-12-12): not
     * waiting for an admin (waiver asked), not before the customer's pay-by date, no payment waiting for its check.
     * Those others sit in On hold and must not count as work in hand (they stopped a break).
     */
    public function whereAdvanceToCall($q, string $a = 'o')
    {
        return $q->where("{$a}.status_id", OrderStatus::idFor('hold'))->where("{$a}.hold_reason_id", $this->advanceReasonId())
            ->whereNull("{$a}.advance_waived_at")->whereNull("{$a}.advance_waiver_requested_at")
            ->where(fn ($d) => $d->whereNull("{$a}.hold_expected_date")->orWhere("{$a}.hold_expected_date", '<', today()->addDay()->toDateString()))
            ->whereNotExists(fn ($p) => $p->selectRaw('1')->from('order_payments as pc')->whereColumn('pc.order_id', "{$a}.id")
                ->where('pc.payment_type', 'advance')->where('pc.status', 'pending_verification')->where('pc.counts_now', false))
            ->whereNotExists(fn ($n) => $n->selectRaw('1')->from('order_notes as n')->whereColumn('n.order_id', "{$a}.id")->where('n.note_type', 'call'));
    }

    private function advanceHeldCount(int $userId): int
    {
        return DB::table('orders')->where('moderator_id', $userId)->where('status_id', OrderStatus::idFor('hold'))
            ->where('hold_reason_id', $this->advanceReasonId())->whereNull('advance_waived_at')->count();
    }

    /**
     * Orders this person is working on right now: the usual ones (verify, call)
     * plus advance holds whose call has not happened yet. An advance hold that
     * was called (customer will send the money) is parked and does not count:
     * one order at a time means one call at a time, not waiting days for money.
     */
    public function inHand(int $userId): int
    {
        $uncalled = $this->whereAdvanceToCall(DB::table('orders as o')->where('o.moderator_id', $userId))->count();

        return $this->activeCount($userId) + $uncalled;
    }

    /**
     * One order at a time: of the orders in someone's hand (the batch: new and record verified website orders, and
     * advance holds not called yet), the one to work now (the one with the running timer, else the oldest given) and
     * the rest, which stay locked until it is done. One query; the rest of the page already knows the timer.
     *
     * @return array{0: ?object, 1: Collection} [working order (id, order_no), locked orders keyed by id]
     */
    public function workQueue(int $userId, ?int $timedId = null): array
    {
        $rows = DB::table('orders as o')->where('o.moderator_id', $userId)
            ->where(fn ($w) => $w->where(fn ($a) => $a->where('o.channel', 'web')->whereIn('o.status_id', OrderStatus::idsFor(self::ACTIVE)))
                ->orWhere(fn ($h) => $this->whereAdvanceToCall($h)))
            ->orderBy('o.assigned_at')->orderBy('o.id')->get(['o.id', 'o.order_no']);
        $working = ($timedId ? $rows->firstWhere('id', $timedId) : null) ?? $rows->first();

        return [$working, $rows->reject(fn ($r) => $working && $r->id === $working->id)->keyBy('id')];
    }

    /** The order this one waits behind, when it is locked for its person (null: free to work on). */
    public function lockedBehind(Order $order): ?string
    {
        if (! $order->moderator_id || settings('desk.timer_enabled')) {
            return null; // with the countdown on, the running timer keeps one order at a time
        }
        [$working, $locked] = $this->workQueue((int) $order->moderator_id);

        return $locked->has($order->id) ? $working?->order_no : null;
    }

    /** Website orders this person still has to act on (the limit counts these). */
    public function activeCount(int $userId): int
    {
        return DB::table('orders')->where('moderator_id', $userId)->where('channel', 'web')
            ->whereIn('status_id', OrderStatus::idsFor(self::ACTIVE))->count();
    }

    /**
     * People who should not be told "a new order is waiting": owners (they
     * watch, they do not work orders), anyone on a break, and anyone whose
     * hands are full (holding as many orders as the limit allows).
     *
     * @return list<int>
     */
    public function notFreeForNewOrders(): array
    {
        // A batch at a time: anyone still holding an order of their batch is busy.
        $busy = DB::table('orders')->where('channel', 'web')->whereNotNull('moderator_id')->whereIn('status_id', OrderStatus::idsFor(self::ACTIVE))
            ->distinct()->pluck('moderator_id')->all();
        $resting = DB::table('users')->where(fn ($q) => $q->whereNotNull('current_break_id')->orWhere('desk_limit', 0))->pluck('id')->all();
        $owners = User::where('is_active', true)->get()->filter(fn (User $u) => $u->isOwner())->pluck('id')->all();

        return array_values(array_unique(array_map('intval', [...$busy, ...$resting, ...$owners])));
    }

    public function takeNext(User $user): Order
    {
        if ($user->isOwner()) {
            throw ValidationException::withMessages(['order' => __('Owners watch orders from Order activity; staff take them.')]);
        }
        if ($user->current_break_id) {
            throw ValidationException::withMessages(['order' => __('You are on a break. Press Start work first.')]);
        }
        $limit = $this->rules->limit($user->id);
        if ($limit === 0) {
            throw ValidationException::withMessages(['order' => __('You do not take website orders. A manager can change this on the Staff page.')]);
        }
        // A batch at a time: anything of theirs still to be called (an advance hold too) must be done first.
        if ($this->inHand($user->id) > 0) {
            throw ValidationException::withMessages(['order' => $limit === 1 ? __('Finish the order you have before taking the next one.') : __('Finish all the orders you hold before taking the next :n.', ['n' => $limit])]);
        }
        $this->sweepExpired();

        // Up to their batch size, oldest first. Of two people pressing at once, each gets different orders.
        $first = null;
        // An order waiting for its advance is a new order too (owner 2026-12-09): in the same line, the oldest first,
        // up to the parked cap; a No response order that lost its person after all of them.
        for ($got = 0, $try = 0; $got < $limit && $try < $limit + 5; $try++) {
            $id = $this->newFirst($this->whereWaiting(DB::table('orders'))
                ->when($this->advanceHeldCount($user->id) >= self::ADVANCE_CAP, fn ($q) => $q->where('status_id', '!=', OrderStatus::idFor('hold'))))->value('id');
            if (! $id) {
                break;
            }
            if ($this->assign($id, $user->id, 'claimed')) {
                $first ??= $id;
                $got++;
            }
        }
        if (! $first) {
            throw ValidationException::withMessages(['order' => $try > 0 && $this->whereWaiting(DB::table('orders'))->exists() ? __('Busy: try again.') : __('No order is waiting.')]);
        }

        return Order::findOrFail($first);
    }

    /** @return bool false when someone else got the order first */
    public function assign(int $orderId, int $userId, string $how, ?int $by = null): bool
    {
        $won = DB::table('orders')->where('id', $orderId)->whereNull('moderator_id')->update([
            'moderator_id' => $userId, 'assigned_at' => now(), 'queue_since' => null, 'action_due_at' => null,
            'lock_version' => DB::raw('lock_version + 1'), 'updated_at' => now(),
        ]);
        if (! $won) {
            return false;
        }

        DB::table('order_assignments')->insert([
            'order_id' => $orderId, 'user_id' => $userId, 'role' => 'moderator', 'how' => $how, 'assigned_by' => $by, 'started_at' => now(),
        ]);
        // Someone has it now: the "New order" notice is no longer anyone's to act on (the taker gets "given to you").
        $this->notifications->settle('new_order', 'order', $orderId);
        $name = DB::table('users')->where('id', $userId)->value('name');
        $this->systemNote($orderId, $how === 'auto' ? __('Given to :n automatically (nobody took it).', ['n' => $name]) : __(':n took the order.', ['n' => $name]), $how === 'auto' ? null : $userId);
        if ($how !== 'auto') {
            $this->armTimer($userId, $orderId); // they took it and it opens in front of them
        }

        return true;
    }

    /**
     * Start the action timer on the order this person has in front of them.
     * One timer at a time: nothing happens while another one is running, so
     * a clock never starts on an order they are not looking at. Chat orders
     * never get a timer.
     */
    public function armTimer(int $userId, int $orderId): bool
    {
        $id = $this->timerCandidates($userId)?->where('id', $orderId)->value('id');

        return $id ? $this->startTimer($userId, (int) $id) : false;
    }

    /**
     * Safety net for orders nobody opens: when this person has no timer
     * running and their oldest waiting order has sat untouched for the
     * configured minutes, its timer starts by itself.
     */
    public function armUntouched(int $userId): bool
    {
        $since = now()->subMinutes((int) settings('desk.untouched_start_minutes'));
        $id = $this->timerCandidates($userId)
            ?->whereRaw('COALESCE(next_call_at, assigned_at) <= ?', [$since])
            ->orderBy('assigned_at')->orderBy('id')->value('id');

        return $id ? $this->startTimer($userId, (int) $id) : false;
    }

    /** Orders of this person that may get the timer now; null while on a break or while a timer is already running. */
    private function timerCandidates(int $userId): ?Builder
    {
        $user = DB::table('users')->where('id', $userId)->first(['id', 'current_break_id']);
        if (! $user || $user->current_break_id) {
            return null;
        }
        $mine = DB::table('orders')->where('moderator_id', $userId)->where('channel', 'web');
        if ((clone $mine)->whereNotNull('action_due_at')->exists()) {
            return null;
        }

        return $mine->whereNull('timer_overran_at')->where(fn ($q) => $q->whereIn('status_id', OrderStatus::idsFor(self::ACTIVE))
            ->orWhere(fn ($q) => $q->where('status_id', OrderStatus::idFor('no_answer'))->where('next_call_at', '<=', now())));
    }

    private function startTimer(int $userId, int $orderId): bool
    {
        if (! settings('desk.timer_enabled')) {
            return false; // the countdown is optional and off by default: time is measured without it (OrderTimeline)
        }
        $minutes = $this->rules->for($userId)['timer'];
        $started = (bool) DB::table('orders')->where('id', $orderId)->whereNull('action_due_at')->update([
            'action_due_at' => $this->calendar->deadline($userId, $minutes),
        ]);
        if ($started) {
            DB::table('order_work_logs')->insert(['order_id' => $orderId, 'user_id' => $userId, 'started_at' => now(), 'limit_minutes' => $minutes]);
        }

        return $started;
    }

    /** Close the open time log of an order: done, and how it ended. */
    public function closeWorkLog(int $orderId, string $outcome): ?object
    {
        $log = DB::table('order_work_logs')->where('order_id', $orderId)->whereNull('done_at')->orderByDesc('id')->first();
        if ($log) {
            DB::table('order_work_logs')->where('id', $log->id)->update([
                'done_at' => now(), 'seconds' => max(0, now()->diffInSeconds($log->started_at, true)), 'outcome' => $outcome,
            ]);
        }

        return $log;
    }

    /** The order whose timer is running for this person, if any. */
    public function timedOrder(int $userId): ?object
    {
        return DB::table('orders')->where('moderator_id', $userId)->whereNotNull('action_due_at')->orderBy('action_due_at')
            ->first(['id', 'order_no', 'action_due_at', 'status_id', 'timer_extended_at']);
    }

    /**
     * Back to the New list. "timeout" counts against the moderator (KPI and
     * points); "break" does not.
     */
    public function release(int $orderId, string $reason): void
    {
        $order = DB::table('orders')->where('id', $orderId)->first(['id', 'moderator_id', 'order_no']);
        if (! $order || ! $order->moderator_id) {
            return;
        }
        $userId = (int) $order->moderator_id;

        $freed = DB::table('orders')->where('id', $orderId)->where('moderator_id', $userId)->update([
            'moderator_id' => null, 'assigned_at' => null, 'action_due_at' => null, 'timer_overran_at' => null, 'queue_since' => now(),
            'lock_version' => DB::raw('lock_version + 1'), 'updated_at' => now(),
        ]);
        if (! $freed) {
            return;
        }
        $this->closeWorkLog($orderId, $reason);
        DB::table('order_assignments')->where('order_id', $orderId)->where('user_id', $userId)->whereNull('ended_at')
            ->update(['ended_at' => now(), 'ended_reason' => $reason]);

        $name = DB::table('users')->where('id', $userId)->value('name');
        $this->systemNote($orderId, match ($reason) {
            'idle' => __('Nothing done for :m minutes: taken back from :n, waiting in New again.', ['m' => settings('desk.idle_return_minutes'), 'n' => $name]),
            'left' => __(':n no longer works here: waiting in New again.', ['n' => $name]),
            default => __(':n went on a break: waiting in New again.', ['n' => $name]),
        }, null, ['released_from' => $userId, 'reason' => $reason]);
        if ($reason === 'idle') {
            // Accountability: the managers see who left which order untouched (also counted as Given back on KPI).
            $this->notifications->send('order_left_idle', __(':n left :no untouched for :m minutes', ['n' => $name, 'no' => $order->order_no, 'm' => settings('desk.idle_return_minutes')]),
                __('Taken back and waiting in New again.'), ['link' => route('orders.show', $orderId), 'subject' => ['order', $orderId], 'user_ids' => $this->managerIds()]);
            // And the person it was taken from (owner 2026-12-12).
            $this->notifications->send('order_moved_away', __(':no was taken back from you', ['no' => $order->order_no]),
                __('Nothing done for :m minutes: it waits in New for whoever is free.', ['m' => settings('desk.idle_return_minutes')]),
                ['subject' => ['order', $orderId], 'user_ids' => [$userId], 'only' => true]);
        }
    }

    /** How many times this person took extra time today. */
    public function extensionsToday(int $userId): int
    {
        return DB::table('orders')->where('timer_extended_by', $userId)->where('timer_extended_at', '>=', now()->startOfDay())->count();
    }

    /**
     * Extra minutes on a running timer: once per order, a limited number of
     * times a day, and only before the time is up. Recorded and scored.
     */
    public function extend(Order $order, User $user): void
    {
        $rules = $this->rules->for($user->id);
        $limit = $rules['extend_daily'];
        $used = $this->extensionsToday($user->id);
        $fail = match (true) {
            $order->moderator_id !== $user->id => __('This order is not with you.'),
            ! $order->action_due_at => __('No timer is running on this order.'),
            $order->action_due_at->isPast() => __('Time is already up on this order.'),
            $order->timer_extended_at !== null => __('Extra time was already taken on this order.'),
            $used >= $limit => __('You have used your :n extra-time requests for today.', ['n' => $limit]),
            default => null,
        };
        if ($fail) {
            throw ValidationException::withMessages(['order' => $fail]);
        }

        $minutes = $rules['extend'];
        // The WHERE repeats the checks, so two clicks cannot both add time.
        $done = DB::table('orders')->where('id', $order->id)->where('moderator_id', $user->id)->whereNull('timer_extended_at')
            ->where('action_due_at', '>', now())
            ->update(['action_due_at' => $order->action_due_at->copy()->addMinutes($minutes), 'timer_extended_at' => now(), 'timer_extended_by' => $user->id]);
        if (! $done) {
            return;
        }
        DB::table('order_work_logs')->where('order_id', $order->id)->whereNull('done_at')->increment('extended_minutes', $minutes);
        $this->systemNote($order->id, __(':n took :m more minutes.', ['n' => $user->name, 'm' => $minutes]), $user->id);
        app(PointHooks::class)->timerExtended($order, $user->id, $used + 1);
    }

    /**
     * Mark every order whose time is up and say which of them were this
     * person's (the desk shows that as a message).
     *
     * @return list<string> order numbers of this person that just went over time
     */
    public function sweepFor(int $userId): array
    {
        $mine = DB::table('orders')->where('moderator_id', $userId)->whereNotNull('action_due_at')->where('action_due_at', '<=', now())->pluck('order_no')->all();
        $this->sweepExpired();

        return $mine;
    }

    /**
     * Time limit passed: the order stays with the person (they may be on the
     * call), the overrun is logged and scored, and their next order can get a
     * timer. Only an order left with nothing done for the idle minutes after
     * that goes back to New.
     *
     * @return int orders that went over time now
     */
    public function sweepExpired(): int
    {
        $due = DB::table('orders')->whereNotNull('action_due_at')->where('action_due_at', '<=', now())
            ->whereNotNull('moderator_id')->orderBy('action_due_at')->limit(100)->get(['id', 'moderator_id']);
        $over = 0;
        foreach ($due as $row) {
            // The WHERE repeats the check, so two sweeps never count one overrun twice.
            if (! DB::table('orders')->where('id', $row->id)->whereNotNull('action_due_at')->where('action_due_at', '<=', now())
                ->update(['action_due_at' => null, 'timer_overran_at' => now()])) {
                continue;
            }
            $over++;
            $userId = (int) $row->moderator_id;
            DB::table('order_work_logs')->where('order_id', $row->id)->whereNull('done_at')->update(['overran' => true]);
            $this->systemNote($row->id, __('Went over the time limit. It stays with :n.', ['n' => DB::table('users')->where('id', $userId)->value('name')]), null, ['overran_by' => $userId]);
            $today = DB::table('order_work_logs')->where('user_id', $userId)->where('overran', true)->where('started_at', '>=', now()->startOfDay())->count();
            app(PointHooks::class)->timerMissed(Order::find($row->id), $userId, $today);
        }

        $this->returnIdle();

        return $over;
    }

    /**
     * An order in someone's hands with nothing done on it for the idle minutes
     * (no status change, no note of theirs since) goes back to New, so the
     * customer is not left waiting. Waiting on the customer (No answer, Hold)
     * is not idle: those orders are not in the list.
     *
     * @return int orders given back
     */
    public function returnIdle(): int
    {
        $cutoff = now()->subMinutes((int) settings('desk.idle_return_minutes'));
        $ids = DB::table('orders as o')->where('o.channel', 'web')->whereNotNull('o.moderator_id')
            ->whereIn('o.status_id', OrderStatus::idsFor(self::ACTIVE))->where('o.assigned_at', '<=', $cutoff)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('order_events as e')->whereColumn('e.order_id', 'o.id')->where('e.created_at', '>', $cutoff))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('customer_calls as c')->whereColumn('c.order_id', 'o.id')->whereColumn('c.user_id', 'o.moderator_id')->where('c.started_at', '>', $cutoff))
            // Busy on another of their orders (one at a time: the next ones wait locked): nothing of theirs is taken back.
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('order_events as e2')->whereColumn('e2.user_id', 'o.moderator_id')->where('e2.created_at', '>', $cutoff))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('customer_calls as c2')->whereColumn('c2.user_id', 'o.moderator_id')->where('c2.started_at', '>', $cutoff))
            ->orderBy('o.id')->limit(100)->pluck('o.id');
        foreach ($ids as $id) {
            $this->release((int) $id, 'idle');
        }

        return $ids->count();
    }

    /**
     * Before someone puts an order on hold by hand: a date is needed (when to follow up), and a moderator may
     * hold only so many at once (Settings), so Hold cannot be used to empty the hands and take the next batch.
     * Holds for an advance and holds by packers are not counted; managers have no limit.
     */
    public function checkHold(User $user, Order $order, ?string $date, ?int $reasonId = null): void
    {
        // Held for stock (out of stock, pre-order): no date needed (stock coming back releases it) and not counted.
        if ($reasonId && in_array($reasonId, $this->stockReasonIds(), true)) {
            return;
        }
        if (! $date) {
            throw ValidationException::withMessages(['hold_expected_date' => __('Choose the date to follow up: when the customer said, or when to call again.')]);
        }
        $limit = $this->rules->holdLimit($user->id);
        if ($limit < 1 || $user->can('orders.approve')) {
            return;
        }
        // A later parcel of an order sent in parts waits for the customer, not for this person: not counted.
        $held = DB::table('orders')->where('moderator_id', $user->id)->where('status_id', OrderStatus::idFor('hold'))->where('id', '!=', $order->id)->whereNull('split_of_id')
            ->where(fn ($q) => $q->whereNull('hold_reason_id')->orWhereNotIn('hold_reason_id', [(int) $this->advanceReasonId(), (int) DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'fake_check')->value('id'), ...$this->stockReasonIds()]))->count();
        if ($held >= $limit) {
            // hold_limit: the desk then offers "Ask your manager for more" (HoldLimitController).
            throw ValidationException::withMessages(['hold_limit' => __('You already hold :n orders on hold. Settle one of them first (call, confirm or cancel), or ask your manager for more.', ['n' => $held])]);
        }
    }

    /** The person holding the order opened it: the first time in this turn is kept. */
    public function markOpened(int $orderId, int $userId): void
    {
        DB::table('order_assignments')->where('order_id', $orderId)->where('user_id', $userId)->whereNull('ended_at')->whereNull('first_opened_at')
            ->update(['first_opened_at' => now()]);
    }

    /** Cron safety net: start the timer for everyone whose waiting order has sat untouched too long. */
    public function armUntouchedAll(): void
    {
        $since = now()->subMinutes((int) settings('desk.untouched_start_minutes'));
        $userIds = DB::table('orders')->where('channel', 'web')->whereNotNull('moderator_id')->whereNull('action_due_at')
            ->where(fn ($q) => $q->whereIn('status_id', OrderStatus::idsFor(self::ACTIVE))
                ->orWhere(fn ($q) => $q->where('status_id', OrderStatus::idFor('no_answer'))->where('next_call_at', '<=', now())))
            ->whereRaw('COALESCE(next_call_at, assigned_at) <= ?', [$since])
            ->distinct()->limit(200)->pluck('moderator_id');
        foreach ($userIds as $userId) {
            $this->armUntouched((int) $userId);
        }
    }

    /**
     * Orders nobody took in time go to the active moderator with the fewest
     * waiting orders. Nobody active: they stay in New and managers are told.
     *
     * @return int orders assigned
     */
    public function autoAssign(): int
    {
        // As soon as they come in (Settings), or once nobody took them for the auto-assign minutes.
        $onArrival = (bool) settings('desk.assign_on_arrival');
        // An order waiting for its advance goes out like a new order (owner 2026-12-09): in the same line, the oldest
        // first, no extra wait. It sat last and only went to an empty hand, so new orders waited unassigned for hours.
        $hold = OrderStatus::idFor('hold');
        $due = $this->newFirst($this->whereWaiting(DB::table('orders'))->where(fn ($w) => $w->where('channel', 'web')->orWhere('status_id', $hold))
            ->where('queue_since', '<=', now()->subMinutes($onArrival ? 0 : (int) settings('desk.auto_assign_minutes'))))
            ->limit(50)->get(['id', 'order_no', 'queue_since', 'status_id']);

        // A batch at a time: only people with empty hands, each up to their own batch size,
        // the one free the longest first (fair: nobody gets every order, nobody waits for none).
        $load = [];
        $limitOf = [];
        $active = $this->activeModerators();
        $chatting = DB::table('chat_sessions')->whereIn('user_id', $active)->whereNull('ended_at')->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $lastGiven = DB::table('order_assignments')->whereIn('user_id', $active)->groupBy('user_id')->selectRaw('user_id, MAX(started_at) as last')->pluck('last', 'user_id');
        usort($active, fn ($a, $b) => strcmp((string) ($lastGiven[$a] ?? ''), (string) ($lastGiven[$b] ?? '')));
        foreach ($active as $userId) {
            $limitOf[$userId] = $this->rules->limit($userId);
            if ($limitOf[$userId] > 0 && $this->inHand($userId) === 0) { // an uncalled advance hold fills a hand too
                $load[$userId] = 0;
            }
        }
        // People in Chat mode: only if the admin allows it, or once an order has waited the fallback minutes with nobody else free.
        $toChat = (bool) settings('desk.assign_to_chat');
        $fallback = now()->subMinutes((int) settings('desk.chat_fallback_minutes'));

        // Orders parked waiting for the customer's money: nobody is given more than the cap.
        $parked = [];
        foreach (array_keys($load) as $userId) {
            $parked[$userId] = $this->advanceHeldCount($userId);
        }

        $assigned = 0;
        foreach ($due as $o) {
            $advance = (int) $o->status_id === $hold;
            $userId = collect(array_keys($load))->first(fn ($id) => ($toChat || ! in_array($id, $chatting, true) || Carbon::parse($o->queue_since)->lte($fallback))
                && (! $advance || $parked[$id] < self::ADVANCE_CAP));
            if ($userId === null) {
                continue;
            }
            if ($this->assign($o->id, $userId, 'auto')) {
                $assigned++;
                $this->notifications->send('order_assigned', $advance ? __('Order :no was given to you (ask for the advance)', ['no' => $o->order_no]) : __('Order :no was given to you', ['no' => $o->order_no]), null, [
                    'link' => route('desk.index', $advance ? ['tab' => 'call', 'order' => $o->id] : ['order' => $o->id]), 'subject' => ['order', $o->id], 'user_ids' => [$userId], 'only' => true,
                ]);
                $parked[$userId] += $advance ? 1 : 0;
                if (++$load[$userId] >= $limitOf[$userId]) {
                    unset($load[$userId]);
                }
            }
        }

        // Managers are told when orders wait and nobody is free, at most once every 30 minutes (this runs every minute).
        // Counted from the auto-assign minutes, so an order given out on arrival a minute later does not alarm anyone.
        $left = $this->whereWaiting(DB::table('orders'))->where(fn ($w) => $w->where('channel', 'web')->orWhere('status_id', $hold))
            ->where('queue_since', '<=', now()->subMinutes((int) settings('desk.auto_assign_minutes')))->count();
        // One notice that keeps its place and shows the latest count (grouped), gone once nothing waits.
        $type = DB::table('notification_types')->where('system_key', 'orders_unassigned')->value('id');
        if ($left === 0 && $type) {
            DB::table('app_notifications')->where('type_id', $type)->whereNull('read_at')->delete();
            Cache::forget('desk:unassigned-alert');
        } elseif ($left > 0 && Cache::add('desk:unassigned-alert', 1, now()->addMinutes(30))) {
            $this->notifications->send('orders_unassigned', trans_choice('{1} 1 order is waiting and nobody is free to take it|[2,*] :n orders are waiting and nobody is free to take them', $left, ['n' => $left]), null, [
                'link' => route('orders.activity'), 'user_ids' => $this->managerIds(), 'group_key' => 'orders_unassigned',
            ]);
        }

        return $assigned;
    }

    /**
     * At work right now: active, not on a break and, when shifts are respected (Settings > Desk), inside their shift.
     * The one rule for "may this person be given something" (delivery issues, cover, escalation).
     */
    public function atWork(User $user): bool
    {
        return (bool) $user->is_active && ! $user->current_break_id
            && (! settings('desk.respect_shifts') || $this->calendar->isWorking($user->id));
    }

    /** @return list<int> moderators at work right now: seen recently, not on a break, inside their shift */
    public function activeModerators(): array
    {
        $users = User::where('is_active', true)->whereNull('current_break_id')
            ->where('last_seen_at', '>=', now()->subMinutes((int) settings('desk.active_window_minutes')))->get();
        $this->calendar->preload($users->pluck('id')->all());

        // Shifts can be switched off (overtime): then anyone online and not on a break can get orders.
        // With shifts on, nobody gets a new order in the last 10 minutes of theirs (it would wait while they leave).
        $shifts = (bool) settings('desk.respect_shifts');

        return $users->filter(fn (User $u) => ! $u->isOwner() && $u->can('orders.take')
            && (! $shifts || ($this->calendar->isWorking($u->id) && $this->calendar->isWorking($u->id, now()->addMinutes(10)))))
            ->pluck('id')->values()->all();
    }

    // ── Moderator actions ────────────────────────────────────

    /**
     * The customer did not pick up. The order returns to this moderator's
     * Call tab after the next delay; when no delay is left it is cancelled.
     */
    public function noResponse(Order $order, User $user, ?string $note = null, bool $withProof = false): string
    {
        $key = OrderStatus::map()[$order->status_id]['key'];
        // An advance hold is a call too (asking for the delivery charge): a missed call is counted the same way,
        // but the order stays in the hold, back in Call at the return time (Call again until then).
        $advance = $this->isAdvanceHold($order);
        if (! $advance && ! in_array($key, ['record_verified', 'no_answer'], true)) {
            throw ValidationException::withMessages(['order' => __('No response is for an order waiting for its call.')]);
        }
        // One try per wait: pressing again before the return time must not burn the remaining tries and cancel the order.
        if ($order->next_call_at && $order->next_call_at->isFuture() && ($key === 'no_answer' || $advance)) {
            throw ValidationException::withMessages(['order' => __('Already marked No response. Call again at :t.', ['t' => $order->next_call_at->format('g:i A')])]);
        }
        // From the desk: the proof of this call (the recording or a screenshot), a new one for each try.
        $proofCallId = $withProof ? $this->requireCallProof($order, $user) : null;
        $delays = array_values(array_filter(array_map('intval', explode(',', (string) settings('desk.no_response_returns')))));
        $try = (int) $order->no_response_count + 1;
        // When it comes back: kept on the call note too, so the wait until then is known to be the customer's (OrderTimeline).
        $returnAt = $try > count($delays) ? null : $this->calendar->nextWorkingMoment($user->id, now()->addMinutes($delays[$try - 1]));
        $this->orders->note($order, 'call', trim(__('Called: no response (try :n)', ['n' => $try]).($note ? ' · '.$note : '')), $user,
            ['outcome' => 'no_answer'] + ($returnAt ? ['returns_at' => $returnAt->toDateTimeString()] : []) + ($proofCallId ? ['try_proof' => $proofCallId] : []));

        if ($try > count($delays)) {
            $reason = DB::table('status_reasons')->where('reason_type', 'cancel')->where('system_key', 'unreachable')->value('id');
            DB::table('orders')->where('id', $order->id)->update(['no_response_count' => $try]);
            $this->machine->transition($order, 'cancelled', $user, 'system', $reason, __('No response :n times', ['n' => $try]));

            return 'cancelled';
        }

        // Return time first: the status change below restarts timers and must see it.
        DB::table('orders')->where('id', $order->id)->update(['no_response_count' => $try, 'next_call_at' => $returnAt]);
        if ($advance && $try < self::ADVANCE_TRIES) {
            return 'no_answer'; // stays waiting for the advance; the call note above takes it out of the hand
        }
        if ($advance) {
            // No answer 3 times on the advance (owner 2026-12-06): to No response, called again like any order, and the
            // website shows No Response instead of Processing. The advance is still owed: Confirm asks for it again.
            $this->machine->transition($order->fresh(), 'no_answer', $user, 'system', null, __('No answer :n times on the advance: moved to No response', ['n' => $try]));

            return 'no_answer';
        }
        $this->machine->transition($order, 'no_answer', $user);

        if ($try === 1 && settings('desk.sms_after_no_response')) {
            // No SMS gateway yet: the request is recorded so it can be sent once one is connected.
            $this->systemNote($order->id, __('Customer message "please call back" is waiting for an SMS gateway.'), null);
        }

        return 'no_answer';
    }

    /**
     * No response needs the proof of the call (owner 2026-12-06): the recording or a screenshot of the call log, saved
     * with a No answer or Busy call of this person to this order. Each try needs its own: a proof already used for an
     * earlier try does not count again.
     *
     * @return ?int the call whose proof this try uses (null: proof is switched off in Settings)
     */
    public function requireCallProof(Order $order, User $user): ?int
    {
        if (! settings('desk.no_response_proof')) {
            return null;
        }
        $id = DB::table('customer_calls')->where('order_id', $order->id)->where('user_id', $user->id)->where('direction', 'out')
            ->whereNotNull('proof_path')->whereIn('outcome', ['no_answer', 'busy'])->whereNotIn('id', $this->proofTries($order->id) ?: [0])
            ->orderByDesc('id')->value('id');
        if (! $id) {
            throw ValidationException::withMessages(['order' => __('No response needs the proof of the call. Press No response, pick No answer, add the call recording or a screenshot of the call log, then Save.')]);
        }

        return (int) $id;
    }

    /** @return list<int> the calls whose proof the No response tries of this order already used */
    public function proofTries(int $orderId): array
    {
        return DB::table('order_notes')->where('order_id', $orderId)->where('note_type', 'call')->whereNotNull('meta')->pluck('meta')
            ->map(fn ($m) => (int) (json_decode((string) $m, true)['try_proof'] ?? 0))->filter()->unique()->values()->all();
    }

    /** An advance hold whose customer did not answer this many times goes to No response. */
    public const ADVANCE_TRIES = 3;

    /** Minutes to the next try after a temporary failure (1st, 2nd); the 3rd failure stops. */
    private const RETRY_MINUTES = [1, 5];

    /** A booking that has not finished after this long probably died half way. */
    private const STALE_MINUTES = 5;

    /**
     * Book what is waiting, after the response: new confirms whose own request
     * died, retries whose time came, and half-finished bookings to check.
     * Called by the desk pulse, the desk and packaging pages and cron, so
     * booking never depends on one browser staying open.
     */
    public function bookDue(): void
    {
        $confirmed = OrderStatus::idFor('confirmed');
        $due = DB::table('orders')->where('booking_state', 'queued')->where('status_id', $confirmed)
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereNull('booking_claim')->where(fn ($q) => $q->whereNull('book_after')->orWhere('book_after', '<=', now())))
                ->orWhere('booking_claimed_at', '<', now()->subMinutes(self::STALE_MINUTES)))
            ->exists();
        if ($due) {
            app()->terminating(fn () => Cache::lock('desk:book-due', 120)->get(function () {
                $this->recoverStale();
                $this->runBookings();
            }));
        }
    }

    /**
     * A booking that started but never finished (the request was killed after
     * sending): it may or may not be at the courier. Ask the courier by our
     * order number. Not there: try again. There, or the courier cannot tell:
     * stop and let a person check, never book a second parcel blindly.
     */
    public function recoverStale(): void
    {
        $rows = DB::table('orders')->where('booking_state', 'queued')->where('status_id', OrderStatus::idFor('confirmed'))
            ->where('booking_claimed_at', '<', now()->subMinutes(self::STALE_MINUTES))->limit(10)->get(['id', 'order_no', 'moderator_id', 'booking_claim']);
        foreach ($rows as $row) {
            // An own delivery is never at the courier: it is simply tried again.
            $order = Order::find($row->id);
            $booked = $order->delivery_by === 'own' ? false : app(CourierManager::class)->driver()->invoiceBooked(BookingService::invoiceFor($order));
            $release = DB::table('orders')->where('id', $row->id)->where('booking_claim', $row->booking_claim);
            if ($booked === false) {
                $release->update(['booking_claim' => null, 'booking_claimed_at' => null, 'book_after' => null, 'updated_at' => now()]);

                continue;
            }
            $error = __('The booking stopped half way and :no may already be at the courier. Check it in the courier panel before booking again.', ['no' => $row->order_no]);
            $release->update(['booking_claim' => null, 'booking_claimed_at' => null, 'booking_state' => 'failed', 'booking_error' => mb_substr($error, 0, 255), 'updated_at' => now()]);
            $this->failedNotice($row, $error);
        }
    }

    /** One button: book the courier in the background, then the order shows up for the packers. */
    public function sendToPackaging(Order $order, User $user): void
    {
        if (OrderStatus::map()[$order->status_id]['key'] !== 'confirmed') {
            throw ValidationException::withMessages(['order' => __('Only a confirmed order can go to packaging.')]);
        }
        // Said at the click, not after three tries (owner 2026-12-16).
        if ($problem = BookingService::addressProblem($order)) {
            throw ValidationException::withMessages(['order' => $problem]);
        }
        // Only one click wins: the state must still be "not sent" (or "failed" for a retry) at the moment of the update.
        $queued = DB::table('orders')->where('id', $order->id)->whereIn('booking_state', ['none', 'failed'])->update([
            'booking_state' => 'queued', 'booking_attempts' => 0, 'booking_error' => null, 'book_after' => null, 'booking_claim' => null, 'booking_claimed_at' => null,
            'lock_version' => DB::raw('lock_version + 1'), 'updated_at' => now(),
        ]);
        if (! $queued) {
            return; // already on its way
        }
        $this->orders->note($order, 'courier', __('Booking the courier (:n). It goes to packaging when the booking is done.', ['n' => $user->name]), $user);

        $orderId = $order->id;
        $userId = $user->id;
        // After the response is sent: the moderator does not wait for the courier.
        app()->terminating(fn () => $this->runBookings([$orderId], $userId));
    }

    /**
     * Book queued orders. Each order is claimed first (one UPDATE that only
     * succeeds while nobody else holds it), so two requests running at the same
     * moment can never send the same order twice.
     *
     * Failures: keys refused = wait, one alert, no order is blamed; the courier
     * refused the parcel's data = Booking failed at once (retrying cannot help);
     * anything else = try again after 1 and 5 minutes, then Booking failed.
     *
     * @param  list<int>|null  $orderIds  null = every order that is due
     */
    public function runBookings(?array $orderIds = null, ?int $byUserId = null): void
    {
        $ids = DB::table('orders')->where('booking_state', 'queued')->where('status_id', OrderStatus::idFor('confirmed'))
            ->whereNull('booking_claim')
            ->where(fn ($q) => $q->whereNull('book_after')->orWhere('book_after', '<=', now()))
            ->when($orderIds !== null, fn ($q) => $q->whereIn('id', $orderIds))
            ->orderBy('id')->limit(50)->pluck('id')->all();
        if (! $ids) {
            return;
        }
        $token = (string) Str::uuid();
        DB::table('orders')->whereIn('id', $ids)->where('booking_state', 'queued')->whereNull('booking_claim')
            ->update(['booking_claim' => $token, 'booking_claimed_at' => now()]);
        $rows = DB::table('orders')->where('booking_claim', $token)->get(['id', 'order_no', 'moderator_id', 'booking_attempts']);
        if ($rows->isEmpty()) {
            return; // another request took them first
        }

        $by = $byUserId ? User::find($byUserId) : null;
        try {
            $result = app(BookingService::class)->book($rows->pluck('id')->all(), $by);
        } finally {
            // Booked or not, this request is done with them (booked ones are no longer queued).
            DB::table('orders')->where('booking_claim', $token)->update(['booking_claim' => null, 'booking_claimed_at' => null]);
        }

        foreach ($rows as $row) {
            if (! isset($result['failed'][$row->order_no])) {
                continue; // booked: BookingService cleared the state
            }
            $error = (string) $result['failed'][$row->order_no];
            $kind = $result['kind'][$row->order_no] ?? 'temporary';
            $order = DB::table('orders')->where('id', $row->id)->where('booking_state', 'queued');

            if ($kind === 'auth') {
                $order->update(['book_after' => now()->addMinutes(5), 'booking_error' => mb_substr($error, 0, 255), 'updated_at' => now()]);
                if (Cache::add('courier:auth-alert', 1, now()->addMinutes(30))) {
                    $this->notifications->send('booking_failed', __('The courier refused the API keys'),
                        __('No order can be booked until the keys are fixed in Settings > Connections > Courier. Waiting orders are booked by themselves after that.'), [
                            'link' => route('settings.couriers'), 'user_ids' => $this->managerIds(),
                        ]);
                }

                continue;
            }

            $attempts = $row->booking_attempts + 1;
            $failed = $kind === 'rejected' || $attempts > count(self::RETRY_MINUTES);
            $order->update([
                'booking_attempts' => $attempts, 'booking_state' => $failed ? 'failed' : 'queued',
                'book_after' => $failed ? null : now()->addMinutes(self::RETRY_MINUTES[$attempts - 1]),
                'booking_error' => mb_substr($error, 0, 255), 'updated_at' => now(),
            ]);
            if ($failed) {
                $this->failedNotice($row, $kind === 'rejected'
                    ? __('The courier refused this parcel: :e', ['e' => $error])
                    : __('Courier booking failed :n times: :e', ['n' => $attempts, 'e' => $error]));
            }
        }
    }

    /**
     * May this person take this booked order back? Waiting for a packer: its own
     * moderator (or a manager). Once a packer started or packed it: managers
     * only, because someone else's work is stopped. With the courier: never.
     */
    public function canTakeBack(Order $order, User $user): bool
    {
        if ($order->taken_back_at) {
            return false;
        }
        // Booked, then put on hold because an item became pre-order or went out of stock (owner 2026-12-22): its booking
        // can be taken back too, so the customer may take the other items now (Send available items now) or cancel.
        if ($this->heldWithBooking($order)) {
            return $user->can('orders.approve') || ($order->moderator_id === $user->id && $user->can('orders.edit'));
        }
        if (! in_array(OrderStatus::map()[$order->status_id]['key'], ['ready_for_packaging', 'packed', 'ready_for_pickup'], true)) {
            return false;
        }
        if ($user->can('orders.approve')) {
            return true;
        }

        return ! $order->packer_id && ! $order->packed_at && $order->moderator_id === $user->id && $user->can('orders.edit');
    }

    /**
     * Booked by mistake: back to the Call tab. The label is voided so it never
     * scans, the parcel is deleted at the courier by hand (same "Deleted" step
     * as a cancel), and a started or packed box is opened and put back. Until
     * Deleted is pressed the order cannot be confirmed again (one order, one parcel).
     */
    /** On hold for stock and still booked at the courier (not packed, not with the courier). */
    public function heldWithBooking(Order $order): bool
    {
        return $order->active_shipment_id && OrderStatus::map()[$order->status_id]['key'] === 'hold'
            && in_array((int) $order->hold_reason_id, $this->stockWaitReasonIds(), true);
    }

    public function takeBack(Order $order, User $by, string $why): void
    {
        DB::transaction(function () use ($order, $by, $why) {
            $fresh = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $key = OrderStatus::map()[$fresh->status_id]['key'];
            if (in_array(OrderStatus::map()[$fresh->status_id]['group'], ['courier', 'final'], true)) {
                throw ValidationException::withMessages(['order' => __('The courier already has this parcel: use Customer cancelled on the order to ask the courier to return it.')]);
            }
            if (! $this->canTakeBack($fresh, $by)) {
                throw ValidationException::withMessages(['order' => $key === 'ready_for_packaging' || in_array($key, ['packed', 'ready_for_pickup'], true)
                    ? __('A packer already started this order: ask a manager to take it back.')
                    : __('Only a booked order that is not with the courier yet can be taken back.')]);
            }
            // With the packers = a packer started or packed it, or its label is printed (the sticker is in their hands,
            // the box may be packed without anything pressed here): they are told and it waits in Undo pack.
            $printedBy = DB::table('shipment_labels')->where('order_id', $fresh->id)->whereNotNull('printed_at')->orderByDesc('id')->value('printed_by');
            $touched = $fresh->packer_id || $fresh->packed_at || $printedBy;
            $packerId = $fresh->packer_id ?: $printedBy;
            $cn = $fresh->active_shipment_id ? DB::table('shipments')->where('id', $fresh->active_shipment_id)->value('consignment_id') : null;

            $held = $this->heldWithBooking($fresh);
            DB::table('shipment_labels')->where('order_id', $fresh->id)->whereNull('voided_at')
                ->update(['voided_at' => now(), 'void_reason' => $held ? __('Taken back (waits for stock)') : __('Taken back (booked by mistake)'), 'updated_at' => now()]);
            $fresh->forceFill([
                'taken_back_at' => now(), 'booking_state' => 'none', 'packaging_sent_at' => null,
                'packer_id' => null, 'packaging_started_at' => null, 'packed_at' => null,
                'unpack_needed_at' => $touched ? now() : null, 'unpack_packer_id' => $touched ? $packerId : null,
            ])->save();
            app(OrderStateMachine::class)->transition($fresh, 'record_verified', $by, 'system', null, $held
                ? __('Booking taken back while it waited for stock: :w', ['w' => $why]) : __('Booked by mistake: :w', ['w' => $why]));

            // An own delivery has no parcel at a courier: nothing to delete there, the order is free to confirm again at once.
            app(\App\Services\Courier\OwnDelivery::class)->dropIfOwn($fresh, $by) ?: $this->notifications->send('courier_cancel_needed', __('Delete :no at the courier', ['no' => $fresh->order_no]),
                ($held ? __('Taken back by :n (it waits for stock, CN :cn). Delete it in the courier panel, then press "Deleted" on the order.', ['n' => $by->name, 'cn' => $cn ?? '-'])
                    : __('Taken back by :n (booked by mistake, CN :cn). Delete it in the courier panel, then press "Deleted" on the order.', ['n' => $by->name, 'cn' => $cn ?? '-'])), [
                    'link' => route('orders.show', $fresh), 'subject' => ['order', $fresh->id], 'priority' => 'urgent',
                    'user_ids' => array_values(array_unique(array_filter([$fresh->moderator_id, $by->id, ...$this->managerIds()]))),
                ]);
            if ($touched) {
                $this->tellPackersToUnpack($fresh->id, __('Stop: :no was taken back', ['no' => $fresh->order_no]), $packerId);
            }
        });
    }

    /** The packer opened the box and put the items back. */
    public function markUnpacked(Order $order, User $by): void
    {
        $done = DB::table('orders')->where('id', $order->id)->whereNotNull('unpack_needed_at')->update(['unpack_needed_at' => null, 'unpack_packer_id' => null, 'unpacked_at' => now(), 'unpacked_by' => $by->id]);
        if ($done && in_array(OrderStatus::map()[$order->fresh()->status_id]['key'], ['packed', 'ready_for_pickup', 'handed_over', 'in_transit', 'delivered', 'partial_delivered', 'returned'], true)) {
            // Packed again since (the old box went out as this parcel): nothing goes back on the shelf.
            $this->systemNote($order->id, __('Box to open cleared by :n: the order was packed again, so nothing went back on the shelf.', ['n' => $by->name]), $by->id);

            return;
        }
        if ($done) {
            $this->systemNote($order->id, __('Box opened and items put back on the shelf by :n.', ['n' => $by->name]), $by->id);
            app(StockService::class)->settleOrder($order, [], 'unpacked', $by); // back on the shelf
        }
    }

    /**
     * Follow-up on holds, from cron and (throttled) from the desk pulse:
     *  - a hold whose announced date is reached: the moderator is told once;
     *  - an advance not paid by half the wait: the moderator (or the managers) reminded once;
     *  - an advance not paid by the full wait: cancelled, "No advance payment".
     * Each step is marked on the order, so running this every minute changes nothing twice.
     *
     * @return array{dated: int, reminded: int, cancelled: int}
     */
    public function followUpHolds(): array
    {
        $hold = OrderStatus::idFor('hold');
        $out = ['dated' => 0, 'reminded' => 0, 'cancelled' => 0];

        // A pre-order whose expected date passed (owner 2026-12-20): no call, the stock is not here. The managers are
        // told once, one notice for all, to set a new date on the item; the orders stay in Pre-order, marked.
        $pre = $this->stockWaitReasonIds(); // pre-order and stock out: both wait in the Pre-order tab
        $late = DB::table('orders')->where('status_id', $hold)->whereIn('hold_reason_id', $pre)->whereNotNull('hold_expected_date')
            ->where('hold_expected_date', '<', today())->whereNull('hold_date_notified_at')->limit(500)->pluck('id');
        if ($late->isNotEmpty()) {
            DB::table('orders')->whereIn('id', $late)->update(['hold_date_notified_at' => now()]);
            $items = DB::table('order_items as i')->join('product_variants as v', 'v.id', '=', 'i.variant_id')->join('products as p', 'p.id', '=', 'v.product_id')
                ->whereIn('i.order_id', $late)->whereIn('v.availability_status', ['backorder', 'out_of_stock'])->whereNull('i.stock_arrived_at')->distinct()->orderBy('p.name')->pluck('p.name');
            $this->notifications->send('hold_date_reached', __('Pre-order date passed: :p', ['p' => $items->take(3)->join(', ').($items->count() > 3 ? ' +'.($items->count() - 3) : '')]),
                __('The stock did not come by the date the customers were told (:n orders). Set a new expected date on the item; its orders stay in Pre-order.', ['n' => $late->count()]), [
                    'link' => route('desk.index', ['tab' => 'preorder']), 'user_ids' => $this->managerIds(),
                ]);
            $out['dated'] += $late->count();
        }
        // Stock out with no date for 3 days: nobody knows when it comes. The managers are told once to set a date, or
        // to have the customer offered a substitute or a cancel, so no order sits forgotten.
        $undated = DB::table('orders')->where('status_id', $hold)->where('hold_reason_id', $pre[1])->whereNull('hold_expected_date')->whereNull('hold_date_notified_at')
            ->whereRaw('(SELECT MAX(e.created_at) FROM order_events e WHERE e.order_id = orders.id AND e.to_status_id = ?) <= ?', [$hold, now()->subDays(3)])->limit(500)->pluck('id');
        if ($undated->isNotEmpty()) {
            DB::table('orders')->whereIn('id', $undated)->update(['hold_date_notified_at' => now()]);
            $items = DB::table('order_items as i')->join('product_variants as v', 'v.id', '=', 'i.variant_id')->join('products as p', 'p.id', '=', 'v.product_id')
                ->whereIn('i.order_id', $undated)->whereIn('v.availability_status', ['backorder', 'out_of_stock'])->whereNull('i.stock_arrived_at')->distinct()->orderBy('p.name')->pluck('p.name');
            $this->notifications->send('hold_date_reached', __('Stock out, no date for 3 days: :p', ['p' => $items->take(3)->join(', ').($items->count() > 3 ? ' +'.($items->count() - 3) : '')]),
                __(':n orders wait with no date. Set an expected date on the item, or have the customers offered a substitute or a cancel.', ['n' => $undated->count()]), [
                    'link' => route('desk.index', ['tab' => 'preorder']), 'user_ids' => $this->managerIds(),
                ]);
            $out['dated'] += $undated->count();
        }

        foreach (DB::table('orders')->where('status_id', $hold)->whereNotNull('hold_expected_date')->where('hold_expected_date', '<=', today())
            ->where(fn ($q) => $q->whereNull('hold_reason_id')->orWhereNotIn('hold_reason_id', $pre))
            ->whereNull('hold_date_notified_at')->limit(100)->get(['id', 'order_no', 'moderator_id', 'hold_expected_date']) as $o) {
            DB::table('orders')->where('id', $o->id)->update(['hold_date_notified_at' => now()]);
            $this->notifications->send('hold_date_reached', __('Hold date reached: :no', ['no' => $o->order_no]),
                __('The customer said :d. Call them.', ['d' => Carbon::parse($o->hold_expected_date)->format('d M')]), [
                    'link' => route('desk.index', ['tab' => 'hold', 'order' => $o->id]), 'subject' => ['order', $o->id],
                    'user_ids' => array_filter([$o->moderator_id]) ?: $this->managerIds(),
                ]);
            $out['dated']++;
        }

        $days = max(1, (int) settings('advance.wait_days'));
        $advance = DB::table('orders')->where('status_id', $hold)->where('hold_reason_id', $this->advanceReasonId())
            ->whereNull('advance_waived_at')->whereNotNull('advance_hold_since');
        // A date the customer gave moves the clock: no reminder (the date notice covers it) and no cancel before the day after it.
        $dated = fn ($q) => $q->whereNull('hold_expected_date');
        foreach ((clone $advance)->where($dated)->whereNull('advance_reminded_at')->where('advance_hold_since', '<=', now()->subHours($days * 12))
            ->limit(100)->get(['id', 'order_no', 'moderator_id', 'advance_required', 'advance_verified']) as $o) {
            DB::table('orders')->where('id', $o->id)->update(['advance_reminded_at' => now()]);
            $this->notifications->send('hold_date_reached', __('Advance still missing: :no', ['no' => $o->order_no]),
                __('৳:a not received yet. It is cancelled by itself after :d days.', ['a' => number_format((float) $o->advance_required - (float) $o->advance_verified), 'd' => $days]), [
                    'link' => route('desk.index', ['tab' => 'call', 'order' => $o->id]), 'subject' => ['order', $o->id],
                    'user_ids' => array_filter([$o->moderator_id]) ?: $this->managerIds(),
                ]);
            $out['reminded']++;
        }
        $reason = DB::table('status_reasons')->where('reason_type', 'cancel')->where('system_key', 'no_advance')->value('id');
        foreach ((clone $advance)->where('advance_hold_since', '<=', now()->subDays($days))
            ->where(fn ($q) => $q->whereNull('hold_expected_date')->orWhere('hold_expected_date', '<', today()->subDay()))->limit(100)->pluck('id') as $id) {
            $order = Order::find($id);
            if (! $order || app(OrderStateMachine::class)->advanceSettled($order)) {
                continue;
            }
            try {
                app(OrderStateMachine::class)->transition($order, 'cancelled', null, 'system', $reason, __('No advance in :d days', ['d' => $days]));
                $out['cancelled']++;
            } catch (\Throwable $e) {
                Log::warning("No-advance cancel of order {$id} failed: {$e->getMessage()}");
            }
        }

        return $out;
    }

    /** Booking failed: a note on the order and a notice to its moderator and the managers. */
    private function failedNotice(object $row, string $message): void
    {
        $this->systemNote($row->id, $message, null);
        $this->notifications->send('booking_failed', __('Booking failed: :no', ['no' => $row->order_no]), $message, [
            'link' => route('desk.index', ['tab' => 'send', 'order' => $row->id]), 'subject' => ['order', $row->id],
            'user_ids' => array_filter(array_merge([$row->moderator_id], $this->managerIds())),
        ]);
    }

    // ── Reactions to status changes (registered in AppServiceProvider) ──

    public function onTransition(Order $order, array $from, array $to, ?User $actor): void
    {
        if ($actor) {
            // The first thing they did in this turn (the first open is kept by the desk).
            DB::table('order_assignments')->where('order_id', $order->id)->where('user_id', $actor->id)->whereNull('ended_at')->whereNull('first_action_at')
                ->update(['first_action_at' => now(), 'first_opened_at' => DB::raw("COALESCE(first_opened_at, '".now()->toDateTimeString()."')")]);
        }
        $set = [];
        if ($order->action_due_at !== null || $order->timer_overran_at !== null) {
            $set += ['action_due_at' => null, 'timer_overran_at' => null]; // an action was taken: this timer is done
            $log = $this->closeWorkLog($order->id, $to['key']);
            if ($log && ! $log->overran && $order->action_due_at !== null && $actor?->id === (int) $log->user_id) {
                app(PointHooks::class)->timerBeaten($order, (int) $log->user_id);
            }
        }
        // A setback = the order really waited in No answer or Hold (10 minutes or more), not a 10-second Hold and Resume.
        if (in_array($from['key'] ?? null, ['no_answer', 'hold'], true) && ! in_array($to['key'], ['no_answer', 'hold', 'cancelled'], true) && ! $order->had_setback) {
            $since = DB::table('order_events')->where('order_id', $order->id)->where('to_status_id', $from['id'])->max('created_at');
            if ($since && Carbon::parse($since)->lte(now()->subMinutes(10))) {
                $set['had_setback'] = true;
            }
        }
        if ($to['key'] !== 'no_answer' && $order->next_call_at !== null) {
            $set['next_call_at'] = null;
        }
        if ($to['key'] === 'packed') {
            $set['packed_at'] = now();
        }
        // Confirmed = book the courier right away, after the response (nobody waits for the courier).
        if ($to['key'] === 'confirmed') {
            $set += ['booking_state' => 'queued', 'booking_attempts' => 0, 'booking_error' => null, 'book_after' => null];
            $orderId = $order->id;
            $actorId = $actor?->id;
            app()->terminating(fn () => $this->runBookings([$orderId], $actorId));
        } elseif ($from['key'] === 'confirmed' && $to['key'] !== 'ready_for_packaging' && $order->booking_state !== 'none') {
            $set += ['booking_state' => 'none', 'book_after' => null]; // held or cancelled before the courier was booked
        }
        if ($set) {
            DB::table('orders')->where('id', $order->id)->update($set);
        }
        // Cancelled after booking: the old label must never scan again, and someone deletes the booking at the courier by hand.
        if ($to['key'] === 'cancelled' && $order->active_shipment_id
            && DB::table('shipments')->where('id', $order->active_shipment_id)->whereNull('cancelled_at')->whereNull('final_at')->exists()) {
            DB::table('shipment_labels')->where('order_id', $order->id)->whereNull('voided_at')
                ->update(['voided_at' => now(), 'void_reason' => __('Order cancelled'), 'updated_at' => now()]);
            $cn = DB::table('shipments')->where('id', $order->active_shipment_id)->value('consignment_id');
            // An own delivery has no parcel at a courier: nothing to delete there, the step is done by itself.
            app(\App\Services\Courier\OwnDelivery::class)->dropIfOwn($order, $actor) ?: $this->notifications->send('courier_cancel_needed', __('Delete :no at the courier', ['no' => $order->order_no]),
                __('Cancelled after booking (CN :cn). Delete it in the courier panel, then press "Deleted" on the order.', ['cn' => $cn ?? '-'])
                    .($order->packed_at ? ' '.__('It was packed: open the box and put the items back.') : ''), [
                        'link' => route('orders.show', $order), 'subject' => ['order', $order->id], 'priority' => 'urgent',
                        // Not the packer: their notice says what they do (open the box), below.
                        'user_ids' => array_values(array_unique(array_filter([$order->moderator_id, $actor?->id, ...$this->managerIds()]))),
                    ]);
        }
        // Cancelled with the packers (started, packed, or the label printed: the sticker is in their hands): it waits in Undo pack.
        $printedBy = $to['key'] === 'cancelled' ? DB::table('shipment_labels')->where('order_id', $order->id)->whereNotNull('printed_at')->orderByDesc('id')->value('printed_by') : null;
        if ($to['key'] === 'cancelled' && ($order->packer_id || $order->packed_at || $printedBy) && ! $order->unpack_needed_at) {
            DB::table('orders')->where('id', $order->id)->update(['unpack_needed_at' => now(), 'unpack_packer_id' => $order->packer_id ?: $printedBy, 'packer_id' => null, 'packaging_started_at' => null]);
            $this->tellPackersToUnpack($order->id, __('Stop: :no was cancelled', ['no' => $order->order_no]), $order->packer_id ?: $printedBy);
        }
        if ($to['final']) {
            DB::table('order_assignments')->where('order_id', $order->id)->whereNull('ended_at')->update(['ended_at' => now(), 'ended_reason' => 'finished']);
        }
        // The next timer is not started here: it starts when the moderator opens their next order.
    }

    /** @return list<int> */
    /**
     * Away, for handing a due call to a colleague (owner 2026-12-06): off shift (an off day too), on a break for the
     * cover minutes (Settings; 2 hours since owner 2026-12-06, it was 30 minutes), or in their shift but not seen for that long. A short break or some quiet minutes is
     * not away. Not seen counts from the start of the shift, so nobody is away the minute the office opens.
     */
    public function awayForCover(User $user): bool
    {
        if (! $user->is_active) {
            return true;
        }
        $shifts = (bool) settings('desk.respect_shifts');
        if ($shifts && ! $this->calendar->isWorking($user->id)) {
            return true;
        }
        $limit = now()->subMinutes((int) settings('desk.cover_after_minutes'));
        if ($user->current_break_id) {
            $since = DB::table('staff_breaks')->where('id', $user->current_break_id)->value('started_at');

            return $since !== null && Carbon::parse($since)->lte($limit);
        }
        $from = $user->last_seen_at;
        if ($shifts && ($start = $this->shiftStart($user->id)) && (! $from || $start->gt($from))) {
            $from = $start;
        }

        return ! $from || $from->lte($limit);
    }

    /** When the shift this person (null: the office) is in right now began; null outside a shift. */
    private function shiftStart(?int $userId): ?Carbon
    {
        foreach ([today(), today()->subDay()] as $day) {
            $shift = $this->calendar->shift($userId, $day);
            if ($shift && now()->betweenIncluded($shift[0], $shift[1])) {
                return $shift[0];
            }
        }

        return null;
    }

    /**
     * A call due now (No response time came, or a hold's date) while the order's person is away (break, off shift,
     * not seen): a free colleague gets it to call. covered_for_id keeps whose order it is; delivery points stay theirs.
     *
     * @return int orders handed over
     */
    public function coverAway(): int
    {
        $free = $this->activeModerators();
        $candidates = DB::table('orders')->whereNotNull('moderator_id')
            ->where(fn ($q) => $q->where(fn ($n) => $n->where('status_id', OrderStatus::idFor('no_answer'))->where('next_call_at', '<=', now()))
                ->orWhere(fn ($h) => $h->where('status_id', OrderStatus::idFor('hold'))->whereNotNull('hold_expected_date')->where('hold_expected_date', '<=', today())
                    ->where(fn ($r) => $r->whereNull('hold_reason_id')->orWhereNotIn('hold_reason_id', [(int) $this->advanceReasonId(), ...$this->stockWaitReasonIds()])))
                // Waiting for the advance: the customer may call or send it at any time, so someone at work holds it.
                ->orWhere(fn ($a) => $a->where('status_id', OrderStatus::idFor('hold'))->where('hold_reason_id', (int) $this->advanceReasonId())->whereNull('advance_waived_at')));
        // The order stays with its person (owner 2026-12-06): it moves only when they are really away (awayForCover),
        // not for a short break or a few quiet minutes. That was passing 50 orders round a thousand times in three days.
        $holders = User::whereIn('id', (clone $candidates)->whereNotIn('moderator_id', $free ?: [0])->distinct()->pluck('moderator_id'))->get();
        $this->calendar->preload($holders->pluck('id')->all());
        $away = $holders->filter(fn (User $u) => $this->awayForCover($u))->pluck('id')->all();
        if ($away === [] || $free === []) {
            return 0; // nobody away, or nobody at work to call: it waits (the hold-date notice goes to the managers as before)
        }
        $due = $candidates->whereIn('moderator_id', $away)->orderBy('id')->limit(50)->get(['id', 'order_no', 'moderator_id', 'covered_for_id']);
        $moved = 0;
        foreach ($due as $o) {
            $owner = (int) ($o->covered_for_id ?? $o->moderator_id);
            // Home first: the order's own person when they are at work again; otherwise the colleague with the emptiest hands.
            $helper = $owner !== (int) $o->moderator_id && in_array($owner, $free, true) ? $owner
                : collect($free)->reject(fn ($id) => $id === $o->moderator_id)->sortBy(fn ($id) => [$this->inHand($id), $id])->first();
            if (! $helper) {
                break; // nobody at work: it waits; the hold-date notice goes to the managers as before
            }
            $updated = DB::table('orders')->where('id', $o->id)->where('moderator_id', $o->moderator_id)->update([
                'moderator_id' => $helper, 'covered_for_id' => $helper === $owner ? null : $owner, 'assigned_at' => now(),
                'lock_version' => DB::raw('lock_version + 1'), 'updated_at' => now(),
            ]);
            if (! $updated) {
                continue;
            }
            DB::table('order_assignments')->where('order_id', $o->id)->where('user_id', $o->moderator_id)->whereNull('ended_at')->update(['ended_at' => now(), 'ended_reason' => 'away']);
            DB::table('order_assignments')->insert(['order_id' => $o->id, 'user_id' => $helper, 'role' => 'moderator', 'how' => 'reassigned', 'reason' => 'covering: away', 'started_at' => now()]);
            $names = DB::table('users')->whereIn('id', [$owner, $helper, $o->moderator_id])->pluck('name', 'id');
            $home = $helper === $owner; // back with its own person, who is at work again
            $this->systemNote($o->id, $home ? __(':a is away: back with :b, whose order it is.', ['a' => $names[$o->moderator_id] ?? '-', 'b' => $names[$owner] ?? '-'])
                : __(':a is away: :b calls it now. Still :c\'s order.', ['a' => $names[$o->moderator_id] ?? '-', 'b' => $names[$helper] ?? '-', 'c' => $names[$owner] ?? '-']), null, ['covered_for' => $owner]);
            $this->notifications->send('order_assigned', $home ? __(':no is back with you to call', ['no' => $o->order_no]) : __(':no to call: :n is away', ['no' => $o->order_no, 'n' => $names[$o->moderator_id] ?? '-']),
                $home ? null : __('It stays :n\'s order. Confirm it to earn the help points.', ['n' => $names[$owner] ?? '-']), [
                    'link' => route('desk.index', ['order' => $o->id]), 'subject' => ['order', $o->id], 'user_ids' => [$helper], 'only' => true,
                ]);
            // The person it left is told too (owner 2026-12-12), to see it when they are back.
            $this->notifications->send('order_moved_away', $home ? __(':no went back to :n', ['no' => $o->order_no, 'n' => $names[$owner] ?? '-'])
                : __(':no went to :b to call while you are away', ['no' => $o->order_no, 'b' => $names[$helper] ?? '-']),
                $home ? __(':n is at work again and it is their order.', ['n' => $names[$owner] ?? '-']) : ((int) $o->moderator_id === $owner ? __('It is still your order.') : null),
                ['subject' => ['order', $o->id], 'user_ids' => [(int) $o->moderator_id], 'only' => true]);
            $moved++;
        }

        return $moved;
    }

    /**
     * A call that is due and still not made (owner 2026-12-06): a No response order, or an advance call nobody
     * picked up, whose return time came. The managers hear after the first limit (2 hours) only when somebody else at
     * work has empty hands, and after the second (4 hours) even when everybody is busy. The time counts inside working
     * hours: from the return time, the start of today's shift, or the moment the order reached this person, the latest.
     * Once per order, person and return time for each limit.
     *
     * @return int notices sent
     */
    public function overdueCalls(): int
    {
        $soft = (int) settings('desk.overdue_call_minutes');
        $hard = (int) settings('desk.overdue_call_hard_minutes');
        $first = min(array_filter([$soft, $hard]) ?: [0]);
        if ($first < 1) {
            return 0;
        }
        $due = DB::table('orders as o')->whereNotNull('o.moderator_id')->where('o.next_call_at', '<=', now()->subMinutes($first))
            ->where(fn ($q) => $q->where('o.status_id', OrderStatus::idFor('no_answer'))
                ->orWhere(fn ($a) => $a->where('o.status_id', OrderStatus::idFor('hold'))->where('o.hold_reason_id', (int) $this->advanceReasonId())
                    ->whereNull('o.advance_waived_at')->whereNull('o.advance_waiver_requested_at')
                    ->whereNotExists(fn ($p) => $p->selectRaw('1')->from('order_payments as pc')->whereColumn('pc.order_id', 'o.id')
                        ->where('pc.payment_type', 'advance')->where('pc.status', 'pending_verification')->where('pc.counts_now', false))))
            ->orderBy('o.next_call_at')->limit(100)->get(['o.id', 'o.order_no', 'o.moderator_id', 'o.next_call_at', 'o.assigned_at']);
        if ($due->isEmpty()) {
            return 0;
        }
        $this->calendar->preload($due->pluck('moderator_id')->unique()->all());
        $names = DB::table('users')->whereIn('id', $due->pluck('moderator_id')->unique())->pluck('name', 'id');
        $free = null; // people at work with empty hands, looked up only when a call passed the first limit
        $sent = 0;
        foreach ($due as $o) {
            // Their own shift when they are in it; otherwise the office hours (an off day: the order waits for a free colleague).
            $start = $this->shiftStart((int) $o->moderator_id) ?? $this->shiftStart(null);
            if (! $start) {
                continue; // outside working hours nobody is expected to call
            }
            $dueAt = Carbon::parse($o->next_call_at);
            $since = collect([$dueAt, $start, $o->assigned_at ? Carbon::parse($o->assigned_at) : null])->filter()->max();
            $minutes = (int) $since->diffInMinutes(now());
            $level = match (true) {
                $hard > 0 && $minutes >= $hard => 'hard',
                $soft > 0 && $minutes >= $soft => 'soft',
                default => null,
            };
            if ($level === 'soft') {
                $free ??= array_values(array_filter($this->activeModerators(), fn ($id) => $this->inHand($id) === 0));
                if (array_diff($free, [(int) $o->moderator_id]) === []) {
                    continue; // everybody is busy: nothing to tell before the second limit
                }
            }
            $key = 'desk:overdue-call:'.$o->id.':'.$o->moderator_id.':'.$dueAt->timestamp.':';
            if (! $level || ! Cache::add($key.$level, 1, now()->addDays(3))) {
                continue;
            }
            if ($level === 'hard') {
                Cache::add($key.'soft', 1, now()->addDays(3)); // this notice says it all
            }
            $waited = $minutes >= 60 ? trans_choice('{1} 1 hour|[2,*] :n hours', intdiv($minutes, 60), ['n' => intdiv($minutes, 60)]) : trans_choice('{1} 1 minute|[2,*] :n minutes', $minutes, ['n' => $minutes]);
            $this->notifications->send('call_overdue', __('Call not made for :t: :no', ['t' => $waited, 'no' => $o->order_no]),
                __(':n has it. It was due at :d.', ['n' => $names[$o->moderator_id] ?? '-', 'd' => $dueAt->format($dueAt->isToday() ? 'g:i A' : 'd M, g:i A')])
                    .($level === 'soft' ? ' '.__('Somebody else is free now.') : ''), [
                        'link' => route('orders.show', $o->id), 'subject' => ['order', $o->id], 'user_ids' => $this->managerIds(),
                    ]);
            $sent++;
        }

        return $sent;
    }

    /** An advance that holds its order (bigger than the trust limit) and is still unchecked after 30 minutes: managers are reminded once. */
    public function remindPaymentChecks(): int
    {
        $due = DB::table('order_payments as p')->join('orders as o', 'o.id', '=', 'p.order_id')->where('p.payment_type', 'advance')
            ->where('p.status', 'pending_verification')->where('p.counts_now', false)->where('p.created_at', '<=', now()->subMinutes(30))
            ->orderBy('p.id')->limit(50)->get(['p.id', 'p.amount', 'o.id as order_id', 'o.order_no']);
        $sent = 0;
        foreach ($due as $p) {
            if (! Cache::add('pay-check-reminder:'.$p->id, 1, now()->addDays(3))) {
                continue;
            }
            $this->notifications->send('payment_to_check', __('Still to check: :no', ['no' => $p->order_no]),
                __('An advance of ৳:a has waited 30 minutes; the order goes on once it is checked.', ['a' => number_format((float) $p->amount)]), [
                    'link' => route('payments.index'), 'subject' => ['order', $p->order_id], 'user_ids' => $this->managerIds(), 'priority' => 'urgent',
                ]);
            $sent++;
        }

        return $sent;
    }

    /** Hold reasons that need a written note: the customer's own story (wait, a date, the advance). */
    public const HOLD_NOTE_REASONS = ['customer_wait', 'scheduled', 'advance_wait'];

    /** @return list<int> */
    public function holdNoteReasonIds(): array
    {
        return DB::table('status_reasons')->where('reason_type', 'hold')->whereIn('system_key', self::HOLD_NOTE_REASONS)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return list<string> */
    public static function holdQuickNotes(): array
    {
        return collect(preg_split('/\R/u', (string) settings('hold.quick_notes')))->map(fn ($l) => trim($l))->filter()->values()->all();
    }

    /**
     * An order with the packers was cancelled or taken back (owner 2026-12-07: packers were not told and boxes waited a
     * day or two): the packer who had it is told, else today's packers on duty, else everyone in Packaging. The packer
     * page also shows it at once in a popup (packaging.pulse).
     */
    private function tellPackersToUnpack(int $orderId, string $title, ?int $packerId): void
    {
        $ids = $packerId ? [$packerId] : DB::table('packer_shifts as s')->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.work_date', today()->toDateString())->where('u.is_active', true)->pluck('s.user_id')->all();
        $ids = $ids ?: DB::table('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')->join('users as u', 'u.id', '=', 'ur.user_id')
            ->where('r.system_key', 'packaging')->whereNull('r.deleted_at')->where('u.is_active', true)->distinct()->pluck('ur.user_id')->all();
        if ($ids) {
            $this->notifications->send('order_unpack_needed', $title,
                __('Do not pack or send it. Open the box, put the items back on the shelf, then press Put back done (Undo pack).'), [
                    'link' => route('packaging.index', ['show' => 'unpack']), 'subject' => ['order', $orderId], 'priority' => 'urgent', 'user_ids' => array_map('intval', $ids), 'only' => true,
                ]);
        }
    }

    /** The parcel is with the courier and nobody asked for it back yet: the Customer cancelled button shows. */
    public function canAskReturn(Order $order): bool
    {
        return ! $order->return_asked_at && in_array(OrderStatus::map()[$order->status_id]['key'] ?? null, ['handed_over', 'in_transit'], true);
    }

    /**
     * The customer cancelled after the courier took the parcel (owner 2026-12-07). It cannot be cancelled here any
     * more: the managers are asked to tell Steadfast to return it. Steadfast's own "cancelled" then turns it into a
     * return, which comes home through To Receive as before.
     */
    public function askReturn(Order $order, User $by, string $why): void
    {
        DB::transaction(function () use ($order, $by, $why) {
            $fresh = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($fresh->return_asked_at) {
                throw ValidationException::withMessages(['why' => __('A return was already asked for :no.', ['no' => $fresh->order_no])]);
            }
            if (! $this->canAskReturn($fresh)) {
                throw ValidationException::withMessages(['why' => __('Only a parcel the courier has (Handed over or In transit) can be asked back. This order is :s.', ['s' => OrderStatus::map()[$fresh->status_id]['name'] ?? '-'])]);
            }
            $fresh->update(['return_asked_at' => now(), 'return_asked_by' => $by->id, 'return_ask_reason' => $why]);
            app(OrderService::class)->note($fresh, 'courier', __('Customer cancelled after handover: ask the courier to return it. Why: :w', ['w' => $why]), $by);
        });

        $cn = DB::table('shipments')->where('order_id', $order->id)->orderByDesc('id')->value('consignment_id');
        $this->notifications->send('courier_return_needed', __('Tell Steadfast to return :no (CN :cn)', ['no' => $order->order_no, 'cn' => $cn ?: '-']),
            __(':by: the customer cancelled. Ask Steadfast to return the parcel, then press Told courier on the order. Why: :w', ['by' => $by->name, 'w' => $why]), [
                'link' => route('orders.show', $order), 'subject' => ['order', $order->id], 'priority' => 'urgent',
                'user_ids' => $this->managerIds(), 'only' => true,
            ]);
    }

    /** A manager told Steadfast to return the parcel: who and when are kept. */
    public function markCourierTold(Order $order, User $by): void
    {
        $updated = Order::whereKey($order->id)->whereNotNull('return_asked_at')->whereNull('courier_told_at')
            ->update(['courier_told_at' => now(), 'courier_told_by' => $by->id]);
        if (! $updated) {
            throw ValidationException::withMessages(['order' => __('No open return ask on :no.', ['no' => $order->order_no])]);
        }
        app(OrderService::class)->note($order->refresh(), 'courier', __('Steadfast was told to return the parcel.'), $by);
    }

    public function managerIds(): array
    {
        return DB::table('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')->join('users as u', 'u.id', '=', 'ur.user_id')
            ->whereIn('r.system_key', ['manager', 'owner'])->whereNull('r.deleted_at')->where('u.is_active', true)
            ->where('u.view_only', false) // a view-only account is told nothing and decides nothing
            ->distinct()->pluck('ur.user_id')->all();
    }

    private function systemNote(int $orderId, string $body, ?int $userId, array $meta = []): void
    {
        DB::table('order_notes')->insert([
            'order_id' => $orderId, 'note_type' => 'assignment', 'body' => $body, 'meta' => $meta ? json_encode($meta) : null,
            'status_at_time_id' => DB::table('orders')->where('id', $orderId)->value('status_id'), 'user_id' => $userId, 'created_at' => now(),
        ]);
    }
}
