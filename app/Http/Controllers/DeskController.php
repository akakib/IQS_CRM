<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\StatusReason;
use App\Models\User;
use App\Services\Orders\DeskService;
use App\Services\Orders\DuplicateCheck;
use App\Services\Orders\OrderMerger;
use App\Services\Orders\OrderPresence;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderStages;
use App\Services\Orders\OrderStateMachine;
use App\Services\Orders\WooOrderSweep;
use App\Services\Work\DeskRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Order management: the moderator's one screen. Left: my orders by stage.
 * Middle: one order with everything needed to decide. Bottom: the actions
 * for its stage. New orders are never picked from a list, only "Take next".
 *
 * Page load: tab counts (1), list (1), waiting (1), reasons (1) and the open
 * order: order + customer (2), items (1), notes (1), duplicates (1).
 */
class DeskController extends Controller
{
    public const TABS = ['verify', 'call', 'again', 'hold', 'preorder', 'send', 'packaging'];

    private const PER_PAGE = 10; // a short list, then Prev / Next

    /** An advance hold that is a call to make (not allowed without, no admin asked, no date ahead, no payment to check). Binds: hold, advance reason, tomorrow. */
    private const ADVANCE_CALL = "(status_id = ? AND hold_reason_id = ? AND advance_waived_at IS NULL AND advance_waiver_requested_at IS NULL AND (hold_expected_date IS NULL OR hold_expected_date < ?) AND NOT EXISTS (SELECT 1 FROM order_payments pc WHERE pc.order_id = orders.id AND pc.payment_type = 'advance' AND pc.status = 'pending_verification' AND pc.counts_now = 0))";

    /** The customer was called on this order before. */
    private const CALLED = "EXISTS (SELECT 1 FROM order_notes cn WHERE cn.order_id = orders.id AND cn.note_type = 'call')";

    /** In Call again: its time to call has come. */
    private const DUE = '(next_call_at IS NULL OR next_call_at <= ?)';

    /** Call: nobody has called yet. Binds: record verified, hold, advance reason, tomorrow. */
    private const CALL_TAB = '(status_id = ? OR ('.self::ADVANCE_CALL.' AND NOT '.self::CALLED.'))';

    /** Any other hold with a date that has come (the customer's wait, the stock): time to call (owner 2026-12-12). Binds: hold, tomorrow, advance reason. */
    /** A pre-order whose date passed is not a call either: it stays in Pre-order, marked, and a manager sets a new date. Binds: hold, tomorrow, advance reason, pre-order reason. */
    private const DATED_HOLD = '(status_id = ? AND hold_expected_date IS NOT NULL AND hold_expected_date < ? AND COALESCE(hold_reason_id, 0) NOT IN (?, ?, ?))';

    /** Call again: called before (No response, a called advance hold) or a hold whose date came. Binds: no answer, hold, advance reason, tomorrow, then DATED_HOLD's. */
    private const AGAIN_TAB = '(status_id = ? OR ('.self::ADVANCE_CALL.' AND '.self::CALLED.') OR '.self::DATED_HOLD.')';

    /** What left the desk: with the courier and the ended orders (a moderator: their own). */
    public const WIDE_TABS = ['courier', 'delivered', 'returned', 'cancelled'];

    public function __construct(private DeskService $desk, private OrderStateMachine $machine, private OrderService $orders) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $s = fn (string $key) => OrderStatus::idFor($key);

        // Time that ran out is enforced here, on every visit, not only by the cron.
        $lost = $this->desk->sweepFor($user->id);
        $now = now()->toDateTimeString();
        $packaging = [$s('ready_for_packaging'), $s('packed'), $s('ready_for_pickup')];

        $advanceReason = (int) $this->desk->advanceReasonId();
        // An advance hold the customer said they will pay by a date (owner 2026-12-07): On hold until that day, then
        // back in Call to ring them. It was left in Call, looking like work not done.
        $tomorrow = today()->addDay()->toDateString();
        $preReason = $this->desk->preorderReasonId();
        $waitReasons = $this->desk->stockWaitReasonIds(); // pre-order + stock out: the Pre-order tab
        // tab => [SQL condition, bindings]. Written once, used for the counts and for the list.
        $where = [
            'verify' => ['status_id = ?', [$s('new')]],
            // Asking for the advance is a call too: an advance hold (not yet allowed without) sits in Call, not On hold.
            // (Asked an admin to go without the advance: nothing to call now, it waits in On hold until the answer.)
            // Call (owner 2026-12-12): only orders nobody has called yet: record checked, and the first call asking for an
            // advance. Every later call (No response come back, a called advance hold) is in Call again, so the
            // returning ones never bury a new order.
            'call' => [self::CALL_TAB, [$s('record_verified'), $s('hold'), $advanceReason, $tomorrow]],
            'again' => [self::AGAIN_TAB, [$s('no_answer'), $s('hold'), $advanceReason, $tomorrow, $s('hold'), $tomorrow, $advanceReason, ...$waitReasons]],
            'hold' => ['(status_id = ? AND COALESCE(hold_reason_id, 0) NOT IN (?, ?) AND (NOT (COALESCE(hold_reason_id, 0) = ? AND advance_waived_at IS NULL) OR advance_waiver_requested_at IS NOT NULL OR hold_expected_date >= ? OR EXISTS (SELECT 1 FROM order_payments pc WHERE pc.order_id = orders.id AND pc.payment_type = \'advance\' AND pc.status = \'pending_verification\' AND pc.counts_now = 0)) AND NOT '.self::DATED_HOLD.')', [$s('hold'), ...$waitReasons, $advanceReason, $tomorrow, $s('hold'), $tomorrow, $advanceReason, ...$waitReasons]],
            // Waiting for a pre-order item (owner 2026-12-19): its own tab, out of On hold, so each order is in one tab.
            'preorder' => ['(status_id = ? AND hold_reason_id IN (?, ?))', [$s('hold'), ...$waitReasons]],
            'send' => ["(status_id = ? AND booking_state IN ('none', 'failed'))", [$s('confirmed')]], // Booking failed (shown only when there is one)
            'packaging' => ["((status_id = ? AND booking_state = 'queued') OR status_id IN (?, ?, ?))", [$s('confirmed'), ...$packaging]],
        ];

        // Owner and managers (orders.reassign) see everyone's orders here, search, filter and export them; a moderator
        // sees the same page with their own orders only. Mine brings an owner back to their own.
        $wide = $user->can('orders.reassign');
        $everyone = $wide && $request->query('who') !== 'mine';
        // What left the desk, as on the Hisab desk: with the courier, and the ended orders (today's unless dates are
        // picked). A moderator sees their own there, the owner and managers everyone's.
        $where += [
            'courier' => ['status_id IN (?, ?)', [$s('handed_over'), $s('in_transit')]],
            'delivered' => ['status_id IN (?, ?)', [$s('delivered'), $s('partial_delivered')]],
            'returned' => ['status_id = ?', [$s('returned')]],
            'cancelled' => ['status_id = ?', [$s('cancelled')]],
        ];
        // Dates: nothing picked ("open") shows every order still to be worked whatever day it came, and today's in the
        // ended stages; a picked range (today, yesterday, 7 days, 30 days, custom) filters every stage. Open work goes by the day
        // the order came, an ended order by its last change.
        // (A moderator picks dates too, for their own orders.)
        $range = in_array($request->query('range'), ['today', 'yesterday', '7', '30', 'custom'], true) ? $request->query('range') : 'open';
        [$from, $to] = [today(), today()];
        if ($range === 'yesterday') {
            $from = $to = today()->subDay();
        } elseif ($range === '7' || $range === '30') {
            $from = today()->subDays((int) $range - 1);
        } elseif ($range === 'custom') {
            try {
                $from = Carbon::parse((string) $request->query('from'))->startOfDay();
                $to = Carbon::parse((string) $request->query('to', $request->query('from')))->startOfDay();
            } catch (\Throwable) {
                $range = 'open';
            }
            if ($to->lt($from)) {
                [$from, $to] = [$to, $from];
            }
        }
        $ended = ['delivered', 'returned', 'cancelled'];
        // A search looks in every stage and every day (unless dates are picked): an order found is shown wherever it is.
        $term = trim(mb_substr((string) $request->query('q'), 0, 60));
        foreach ($where as $t => [$sql, $b]) {
            if ($range !== 'open' || (in_array($t, $ended, true) && $term === '')) {
                $col = in_array($t, $ended, true) ? 'orders.updated_at' : 'orders.created_at';
                $where[$t] = ["({$sql} AND {$col} BETWEEN ? AND ?)", [...$b, $from->toDateTimeString(), $to->copy()->endOfDay()->toDateTimeString()]];
            }
        }
        // Search (name, phone, order number, CN or tracking code) and the owner's filters narrow every stage and its count.
        $digits = preg_replace('/\D/', '', $term);
        $byCn = $term !== '' ? DB::table('shipments')->where('consignment_id', $term)->orWhere('tracking_code', strtoupper($term))->limit(20)->pluck('order_id')->all() : [];
        $staffId = $wide && ctype_digit((string) $request->query('moderator')) ? (int) $request->query('moderator') : null;
        $channel = $wide && isset(Order::CHANNELS[$request->query('channel')]) ? (string) $request->query('channel') : null;
        // How the customer found us, as two filters: Source is the platform (Facebook, Google...), Type is Ads or Organic.
        $source = $wide && preg_match('/^[a-z0-9]{1,17}$/', (string) $request->query('source')) ? (string) $request->query('source') : null;
        $type = $wide && in_array($request->query('type'), ['ads', 'organic'], true) ? (string) $request->query('type') : null;
        // Biggest first: owner and managers only (a moderator works the oldest first and cannot pick the big ones).
        $biggest = $wide && $request->query('sort') === 'biggest';
        $scope = function ($q) use ($everyone, $user, $term, $digits, $byCn, $staffId, $channel, $source, $type) {
            return $q->when(! $everyone, fn ($w) => $w->where('orders.moderator_id', $user->id))
                ->when($staffId, fn ($w, $id) => $w->where('orders.moderator_id', $id))
                ->when($channel, fn ($w, $c) => $w->where('orders.channel', $c))
                // One Source list: a platform (how the customer found us) or a place the order was taken (Website, Messenger...).
                ->when($source, fn ($w, $p) => $w->where(fn ($x) => $x->whereIn('orders.ad_source', Order::platformKeys($p))
                    ->when(isset(Order::CHANNELS[$p]), fn ($y) => $y->orWhere('orders.channel', $p))))
                ->when($type === 'ads', fn ($w) => $w->whereRaw(Order::IS_AD_SQL))
                ->when($type === 'organic', fn ($w) => $w->whereNotNull('orders.ad_source')->whereRaw('NOT '.Order::IS_AD_SQL))
                ->when($term !== '', fn ($w) => $w->where(fn ($x) => $x
                    ->where('orders.order_no', strtoupper($term))
                    ->when(strlen($digits) >= 4, fn ($x) => $x->orWhere('orders.ship_phone', 'like', '%'.substr($digits, -10).'%')->orWhere('orders.order_no', 'IQ'.$digits)->orWhere('orders.external_ref', $digits))
                    ->orWhere('orders.ship_name', 'like', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%')
                    ->when($byCn, fn ($x) => $x->orWhereIn('orders.id', $byCn))));
        };
        $keep = array_filter(['q' => $term, 'who' => $wide && ! $everyone ? 'mine' : null, 'range' => $range === 'open' ? null : $range,
            'from' => $range === 'custom' ? $from->toDateString() : null, 'to' => $range === 'custom' ? $to->toDateString() : null,
            'moderator' => $staffId, 'channel' => $channel, 'source' => $source, 'type' => $type, 'sort' => $biggest ? 'biggest' : null], fn ($v) => $v !== null && $v !== '');

        $select = [];
        $bindings = [];
        foreach ($where as $tab => [$sql, $b]) {
            $select[] = "SUM(CASE WHEN {$sql} THEN 1 ELSE 0 END) as n_{$tab}"; // prefixed: "call" is a reserved word in MariaDB
            $bindings = array_merge($bindings, $b);
        }
        // Call again: how many of them are due now (the tab shows these; the rest wait for their time).
        $select[] = 'SUM(CASE WHEN '.$where['again'][0].' AND '.self::DUE.' THEN 1 ELSE 0 END) as n_again_due';
        $bindings = array_merge($bindings, $where['again'][1], [$now]);
        // Their own work in hand and their own running timer, whoever's orders the list shows.
        $select[] = "SUM(CASE WHEN moderator_id = ? AND channel = 'web' AND status_id IN (?, ?) THEN 1 ELSE 0 END) as n_active";
        $select[] = 'SUM(CASE WHEN moderator_id = ? AND action_due_at IS NOT NULL THEN 1 ELSE 0 END) as n_timed';
        $bindings = array_merge($bindings, [$user->id, $s('new'), $s('record_verified'), $user->id]);
        // Speed (owner 2026-12-22): the ended stages count only their dates (today's unless dates or a search are given),
        // so the old ended orders are not read at all: the open ones, plus the ended ones of those days, through the
        // (status_id, updated_at) index. The counts are the same as reading every order.
        $endedIds = [$s('delivered'), $s('partial_delivered'), $s('returned'), $s('cancelled')];
        $endedDated = $range !== 'open' || $term === '';
        $counts = (array) DB::table('orders')->tap($scope)
            ->where(fn ($w) => $w->whereIn('orders.status_id', [$s('new'), $s('record_verified'), $s('no_answer'), $s('hold'), $s('confirmed'), ...$packaging, $s('handed_over'), $s('in_transit')])
                ->orWhere(fn ($e) => $e->whereIn('orders.status_id', $endedIds)
                    ->when($endedDated, fn ($d) => $d->whereBetween('orders.updated_at', [$from->toDateTimeString(), $to->copy()->endOfDay()->toDateTimeString()]))))
            ->selectRaw(implode(', ', $select), $bindings)->first();
        $counts = collect($counts)->mapWithKeys(fn ($n, $k) => [substr($k, 2) => (int) $n])->all();

        // One timer at a time. Arriving without choosing a tab or an order lands on the order whose clock is running.
        $timed = $counts['timed'] ? $this->desk->timedOrder($user->id) : null;
        $toTimed = $timed && ! $request->has('tab') && ! $request->has('order');

        // Default tab: the running order's tab, else the first one with work in it.
        // Searching without a stage picked: one list of everything found, each row saying its stage ("found").
        $found = $term !== '' && ! isset($where[$request->query('tab')]);
        $tab = $found ? 'found' : (isset($where[$request->query('tab')]) ? $request->query('tab')
            : ($toTimed ? ($timed->status_id === $s('new') ? 'verify' : 'call') : (collect(self::TABS)->first(fn ($t) => ($t === 'again' ? $counts['again_due'] : $counts[$t]) > 0) ?? 'call')));
        $counts['found'] = array_sum(array_intersect_key($counts, $where));

        // Pre-order (owner 2026-12-19): first come, first served by default; sorted by the kg waiting or the money when
        // the stock that came does not cover everyone; a date that passed is always on top. A product card filters the list.
        $pre = $tab === 'preorder' && ! $found;
        $psort = $pre && in_array($request->query('psort'), ['most', 'least', 'money'], true) ? (string) $request->query('psort') : 'oldest';
        $preProduct = $pre && ctype_digit((string) $request->query('product')) ? (int) $request->query('product') : null;
        if ($pre) {
            $keep += array_filter(['psort' => $psort === 'oldest' ? null : $psort, 'product' => $preProduct]);
        }
        $waitingSql = 'SELECT COALESCE(SUM('.\App\Support\Units::lineGramsSql('wi', 'wv').'), 0) FROM order_items wi JOIN product_variants wv ON wv.id = wi.variant_id WHERE wi.order_id = orders.id AND wi.stock_arrived_at IS NULL AND wv.availability_status IN (\'backorder\', \'out_of_stock\')';
        $productOf = fn ($q) => $q->whereExists(fn ($e) => $e->from('order_items as fi')->join('product_variants as fv', 'fv.id', '=', 'fi.variant_id')
            ->whereColumn('fi.order_id', 'orders.id')->whereNull('fi.stock_arrived_at')->where('fv.product_id', $preProduct)->whereIn('fv.availability_status', ['backorder', 'out_of_stock']));
        $preCards = $pre ? $this->desk->preorderCards($scope) : collect();
        // Stock arrived (manager): who waits for the product picked on a card, only when one is picked.
        $arrival = $pre && $preProduct && $user->can('orders.approve') ? app(\App\Services\Orders\StockArrival::class)->waiting($preProduct) : null;

        $this->desk->bookDue(); // a booking whose own request died, or a retry that is due, is sent after this page
        $page = max(1, (int) $request->query('page', 1));
        $rows = DB::table('orders')->leftJoin('users as pk', 'pk.id', '=', 'orders.packer_id')->leftJoin('users as md', 'md.id', '=', 'orders.moderator_id')
            ->tap($scope)
            ->when($found, fn ($q) => $q->where(fn ($w) => collect($where)->each(fn ($c) => $w->orWhereRaw($c[0], $c[1]))), fn ($q) => $q->whereRaw($where[$tab][0], $where[$tab][1]))
            ->when($preProduct, $productOf)
            ->when($pre, fn ($q) => $q->orderByRaw('CASE WHEN hold_expected_date IS NOT NULL AND hold_expected_date < ? THEN 0 ELSE 1 END', [today()->toDateString()])
                ->when($psort === 'most', fn ($q) => $q->orderByRaw("($waitingSql) DESC"))
                ->when($psort === 'least', fn ($q) => $q->orderByRaw("($waitingSql) ASC"))
                ->when($psort === 'money', fn ($q) => $q->orderByDesc('orders.grand_total'))
                ->orderBy('orders.created_at'))
            // Open work: the running timer, then new orders before returned No response calls and advance calls
            // (owner 2026-12-06: a new order comes first), the oldest first inside each. Ended orders: the newest change first.
            ->when($biggest, fn ($q) => $q->orderByDesc('orders.grand_total')->orderByDesc('orders.id'),
                fn ($q) => $q->when($found || in_array($tab, $ended, true), fn ($q) => $q->orderByDesc('orders.updated_at')->orderByDesc('orders.id'),
                    fn ($q) => $q->orderByRaw('action_due_at IS NULL')->orderBy('action_due_at')
                        // Call again: the ones due now first, each by its time; then the ones still waiting for theirs.
                        ->when($tab === 'again', fn ($q) => $q->orderByRaw('CASE WHEN '.self::DUE.' THEN 0 ELSE 1 END', [$now])->orderByRaw('next_call_at IS NULL')->orderBy('next_call_at'))
                        // Call: all not called yet, the one given first on top. Elsewhere a checked order before a No response one.
                        ->when(! in_array($tab, ['again', 'call'], true), fn ($q) => $q->orderByRaw('CASE orders.status_id WHEN ? THEN 0 WHEN ? THEN 1 ELSE 2 END', [$s('record_verified'), $s('no_answer')]))
                        ->orderBy('assigned_at')->orderBy('orders.id')))
            ->forPage($page, self::PER_PAGE)
            ->get(['orders.id', 'order_no', 'external_ref', 'ship_name', 'ship_thana', 'ship_district', 'grand_total', 'channel', 'status_id', 'orders.created_at', 'assigned_at',
                'action_due_at', 'next_call_at', 'hold_expected_date', 'no_response_count', 'booking_state', 'advance_waiver_requested_at', DB::raw('EXISTS (SELECT 1 FROM order_payments pc WHERE pc.order_id = orders.id AND pc.payment_type = \'advance\' AND pc.status = \'pending_verification\' AND pc.counts_now = 0) as waiting_check'), DB::raw(OrderService::stockIssueSql('orders').' as stock_issue'), DB::raw(OrderService::stockOutSql('orders').' as stock_out'), DB::raw(OrderService::notToldSql('orders').' as not_told'), 'is_duplicate_flag', 'duplicate_of_no', 'duplicate_items', 'duplicate_address', 'website_unpaid_at', 'packer_id', 'packed_at',
                'pk.name as packer_name', 'pk.photo_path as packer_photo', 'orders.moderator_id', 'md.name as moderator_name', 'orders.updated_at', 'orders.imported_at', 'orders.hold_reason_id',
                DB::raw(($pre ? "($waitingSql)" : '0').' as waiting_g')]);
        $total = $preProduct ? DB::table('orders')->tap($scope)->whereRaw($where[$tab][0], $where[$tab][1])->tap($productOf)->count() : $counts[$tab];
        $list = new LengthAwarePaginator($rows, $total, self::PER_PAGE, $page, ['path' => route('desk.index'), 'query' => ($found ? [] : ['tab' => $tab]) + $keep]);

        // One at a time: with more than one order in hand, only the one to work now opens; the rest wait their turn.
        // (With the countdown on, the running timer already keeps one order at a time.)
        [$working, $locked] = ! $everyone && ! settings('desk.timer_enabled') && $counts['verify'] + $counts['call'] >= 2 ? $this->desk->workQueue($user->id) : [null, collect()];

        // The open order: the one asked for (if it is mine and not waiting its turn), else the first in the list.
        // (An order just taken back is not reopened, even if the address still names it.)
        $openId = ($lost ? 0 : (int) $request->query('order')) ?: ($toTimed ? $timed->id : ($rows->first()->id ?? 0));
        if ($locked->has($openId)) {
            $openId = $working->id;
        }
        $order = $openId ? Order::with(['customer:id,name,orders_count,delivered_count,returned_count,risk_level', 'holdReason:id,label_en', 'packer:id,name,photo_path', 'moderator:id,name,photo_path'])->find($openId) : null;
        $notYours = null;
        if ($order && $order->moderator_id !== $user->id && $user->permissionScope('orders.view') !== 'all') {
            $notYours = $order->order_no; // e.g. a notification opened after the order moved on
            $order = null;
        }

        if ($order && $order->moderator_id === $user->id) {
            $this->desk->markOpened($order->id, $user->id);
        }
        // No timer running: it starts on the order now open in front of them (never on one they cannot see),
        // or, as a safety net, on an order that has sat untouched too long.
        if (! $timed) {
            if ($order && $order->moderator_id === $user->id && $this->desk->armTimer($user->id, $order->id)) {
                $order->refresh();
                if ($row = $rows->firstWhere('id', $order->id)) {
                    $row->action_due_at = $order->action_due_at;
                }
                $counts['timed'] = 1;
            } elseif ($this->desk->armUntouched($user->id)) {
                $counts['timed'] = 1;
            }
            $timed = $counts['timed'] ? $this->desk->timedOrder($user->id) : null;
        }
        // The open order needs the clock but it is running on another one: finish that one first.
        $openNeedsTimer = $order && $order->moderator_id === $user->id && $order->channel === 'web' && ! $order->action_due_at && ! $order->timer_overran_at
            && (in_array($order->status_id, [$s('new'), $s('record_verified')], true) || ($order->status_id === $s('no_answer') && (! $order->next_call_at || $order->next_call_at->isPast())));

        $waiting = $this->desk->waitingQuery()->selectRaw('COUNT(*) as n, MIN(created_at) as oldest')->first();
        $advanceWaiting = (int) $this->desk->waitingAdvanceQuery()->count(); // nobody's yet: a call to ask for the advance
        // Packer-only hold reasons (item not found on the shelf) are not offered to moderators.
        $reasons = DB::table('status_reasons')->whereIn('reason_type', ['hold', 'cancel'])->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('system_key')->orWhereNotIn('system_key', StatusReason::NOT_PICKED_BY_STAFF))
            // Fake orders (owner 2026-12-04): a moderator uses Report as fake; managers and owners keep the reason.
            ->when(! $user->can('orders.approve'), fn ($q) => $q->where(fn ($w) => $w->whereNull('system_key')->orWhere('system_key', '!=', 'fake_order')))
            ->orderBy('sort_order')->get(['id', 'reason_type', 'label_en', 'system_key'])->groupBy('reason_type');

        $rules = app(DeskRules::class)->for($user->id);

        return view('desk.index', [
            'wide' => $wide, 'everyone' => $everyone, 'keep' => $keep, 'range' => $range, 'from' => $from, 'to' => $to, 'term' => $term,
            'staffId' => $staffId, 'channel' => $channel, 'source' => $source, 'type' => $type,
            'staffOptions' => $wide ? User::where('is_active', true)->orderBy('name')->pluck('name', 'id')->all() : [],
            'tab' => $tab,
            'counts' => $counts,
            'list' => $list,
            'order' => $order,
            'locked' => $locked, 'working' => $working,
            'detail' => $order ? $this->detail($order) : null,
            // Could not reach customer cuts no point after this many No response tries with their proof: the open order says how far it is.
            'proofNeed' => $proofNeed = settings('desk.no_response_proof') ? (int) settings('points.unreachable_proof_calls') : 0,
            'proofDone' => $order && $proofNeed && $order->no_response_count ? count($this->desk->proofTries($order->id)) : 0,
            // The timer runs on one order at a time. If the open order is not that one, point to it.
            'timed' => $timed && (! $order || $order->id !== $timed->id) ? $timed : null,
            'blocked' => $timed && $openNeedsTimer && $order->id !== $timed->id,
            'lost' => $lost,
            'notYours' => $notYours,
            'extendMinutes' => $rules['extend'],
            'extendsLeft' => $counts['timed'] ? max(0, $rules['extend_daily'] - $this->desk->extensionsToday($user->id)) : 0,
            'statuses' => OrderStatus::map(),
            'waiting' => (int) $waiting->n,
            'advanceWaiting' => $advanceWaiting,
            'inHand' => $this->desk->inHand($user->id),
            'oldestWaiting' => $waiting->oldest,
            'limit' => $rules['limit'],
            'canTake' => $user->can('orders.take') && ! $user->isOwner(), // owners watch, staff take
            // Order activity popup: the admin can hand the order to someone else.
            'reassign' => $order && $user->can('orders.reassign') && ! OrderStatus::map()[$order->status_id]['final'] ? [
                'staff' => User::where('is_active', true)->orderBy('name')->get(['id', 'name', 'photo_path'])
                    ->filter(fn ($u) => $u->id !== $order->moderator_id && $u->can('orders.take') && ! $u->isOwner())->values(),
                'reasons' => StatusReason::options('reassign'),
                'holder' => $order->moderator_id ? DB::table('users')->where('id', $order->moderator_id)->first(['id', 'name', 'photo_path']) : null,
            ] : null,
            'preCards' => $preCards, 'psort' => $psort, 'preProduct' => $preProduct, 'preReason' => $preReason, 'waitReasons' => $waitReasons, 'arrival' => $arrival,
            'stockOutReasonId' => ($reasons['hold'] ?? collect())->firstWhere('system_key', 'stock_out')?->id,
            'reasons' => ['hold' => ($reasons['hold'] ?? collect())->pluck('label_en', 'id')->all(), 'cancel' => ($reasons['cancel'] ?? collect())->pluck('label_en', 'id')->all()],
            // Hold reasons that are the customer's own story need a written note (same list as the server check).
            'holdNeedsNote' => ($reasons['hold'] ?? collect())->whereIn('system_key', DeskService::HOLD_NOTE_REASONS)->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            'returns' => array_values(array_filter(array_map('intval', explode(',', (string) settings('desk.no_response_returns'))))),
        ]);
    }

    /**
     * Voice alerts ask this every 30 seconds: what this moderator has now.
     * Also a cron stand-in while someone is at work: the untouched-order timer
     * for them, and (at most once a minute for everyone) handing out orders
     * nobody took. Not counted as presence (see TrackPresence).
     */
    public function pulse(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->desk->bookDue(); // every few seconds while anyone works: no booking waits for cron
        if (Cache::add('desk:hold-followup', 1, now()->addMinutes(10))) {
            $this->desk->followUpHolds();
        }
        // No cron yet: the pulse also runs the website order sweep, every 10 minutes, after the response.
        if (Cache::add('woo:sweep', 1, now()->addMinutes(10))) {
            app()->terminating(fn () => app(WooOrderSweep::class)->run());
        }
        if (! $user->current_break_id) {
            if (Cache::add('desk:auto-assign', 1, 60)) {
                $this->desk->returnIdle(); // no cron yet: orders left untouched go back to New from here too
                $this->desk->autoAssign();
            }
            if (! DB::table('orders')->where('moderator_id', $user->id)->where('channel', 'web')->whereNotNull('action_due_at')->exists()) {
                $this->desk->armUntouched($user->id);
            }
        }

        $bell = (array) DB::table('app_notifications')->where('user_id', $user->id)->whereNull('read_at')
            ->selectRaw("COUNT(*) as unread, COALESCE(SUM(CASE WHEN priority = 'urgent' AND acted_at IS NULL THEN 1 ELSE 0 END), 0) as urgent")->first();
        $bell = ['unread' => (int) $bell['unread'], 'urgent' => (int) $bell['urgent']];

        $s = fn (string $key) => OrderStatus::idFor($key);
        $rows = DB::table('orders')->where('moderator_id', $user->id)->where('channel', 'web')
            ->whereIn('status_id', [$s('new'), $s('record_verified'), $s('no_answer')])
            ->get(['id', 'order_no', 'status_id', 'next_call_at', 'action_due_at']);
        // Advance holds given to them (a call to ask for the advance): told and opened like a new order, outside the limit.
        $advance = DB::table('orders')->where('moderator_id', $user->id)->where('status_id', $s('hold'))
            ->where('hold_reason_id', $this->desk->advanceReasonId())->whereNull('advance_waived_at')->get(['id', 'order_no']);
        $timed = $rows->whereNotNull('action_due_at')->sortBy('action_due_at')->first();
        $active = $rows->whereIn('status_id', [$s('new'), $s('record_verified')]);

        return response()->json([
            'on_break' => (bool) $user->current_break_id,
            'mine' => $active->map(fn ($o) => ['id' => $o->id, 'no' => $o->order_no, 'tab' => $o->status_id === $s('new') ? 'verify' : 'call'])
                ->concat($advance->map(fn ($o) => ['id' => $o->id, 'no' => $o->order_no, 'tab' => 'call']))->values(),
            'returned' => $rows->where('status_id', $s('no_answer'))->filter(fn ($o) => $o->next_call_at && $o->next_call_at <= now()->toDateTimeString())
                ->map(fn ($o) => ['id' => $o->id, 'no' => $o->order_no, 'tab' => 'again'])->values(),
            'timed' => $timed ? ['id' => $timed->id, 'no' => $timed->order_no, 'due' => $timed->action_due_at,
                'left' => (int) max(0, now()->diffInSeconds(Carbon::parse($timed->action_due_at), false))] : null,
            'waiting' => (int) $this->desk->waitingQuery()->count() + ($advanceWaiting = (int) $this->desk->waitingAdvanceQuery()->count()),
            'advance_waiting' => $advanceWaiting,
            'can_take' => app(DeskRules::class)->limit($user->id) > 0 && $this->desk->inHand($user->id) === 0,
            // The bell reads its counts from here on pages that have the pulse (one request instead of two).
            'notifications' => $bell,
        ]);
    }

    /**
     * A "new order" notification was clicked. Theirs already: open it. Someone else's: say who.
     * Still waiting: the click is a Take next (oldest first, one at a time), so a click never
     * jumps the queue. Owners and managers just see the order.
     */
    public function fromNotice(Order $order, Request $request): RedirectResponse
    {
        $user = $request->user();
        $tabFor = fn (Order $o) => $this->tabOf($o);
        if ($order->moderator_id === $user->id) {
            return redirect()->route('desk.index', ['tab' => $tabFor($order), 'order' => $order->id]);
        }
        if (! $user->can('orders.take') || $user->isOwner()) {
            return redirect()->route('orders.show', $order);
        }
        if ($order->moderator_id) {
            return redirect()->route('desk.index')->with('success', __(':no is already with :n.', ['no' => $order->order_no, 'n' => DB::table('users')->where('id', $order->moderator_id)->value('name')]));
        }
        if (OrderStatus::map()[$order->status_id]['final']) {
            return redirect()->route('desk.index')->with('success', __(':no is already closed.', ['no' => $order->order_no]));
        }
        // A 10-minute timer is running on another order: back to that one, nothing is taken.
        if ($timed = $this->desk->timedOrder($user->id)) {
            return redirect()->route('desk.index', ['tab' => $tabFor(Order::find($timed->id)), 'order' => $timed->id])
                ->with('success', __('Your timer is running on :no. Finish it first, then press Take next.', ['no' => $timed->order_no]));
        }
        if ($this->desk->inHand($user->id) > 0) {
            return redirect()->route('desk.index')->with('success', __('Finish the orders you have first, then press Take next.'));
        }
        try {
            $taken = $this->desk->takeNext($user);
        } catch (ValidationException $e) {
            return redirect()->route('desk.index')->with('success', collect($e->errors())->flatten()->first());
        }

        return redirect()->route('desk.index', ['tab' => $tabFor($taken), 'order' => $taken->id])->with('success', $taken->id === $order->id
            ? __(':no is yours.', ['no' => $taken->order_no])
            : __(':no is yours (the oldest waiting order goes first).', ['no' => $taken->order_no]));
    }

    public function takeNext(Request $request): RedirectResponse
    {
        // A double click must not hand out two orders: one Take next per person every 3 seconds.
        if (! Cache::add('desk:take:'.$request->user()->id, 1, 3)) {
            return redirect()->route('desk.index');
        }
        $user = $request->user();
        // Take next = "my next piece of work". Hands full (an order was given to them meanwhile): open what they hold.
        if (! $user->isOwner() && $this->desk->inHand($user->id) > 0) {
            $held = $this->desk->timedOrder($user->id)
                ?? DB::table('orders')->where('moderator_id', $user->id)->where('channel', 'web')
                    ->whereIn('status_id', OrderStatus::idsFor(['new', 'record_verified']))->orderBy('assigned_at')->orderBy('id')->first(['id', 'order_no', 'status_id'])
                ?? $this->desk->whereAdvanceToCall(DB::table('orders as o')->where('o.moderator_id', $user->id))
                    ->orderBy('o.assigned_at')->orderBy('o.id')->first(['o.id', 'o.order_no', 'o.status_id']);
            if ($held) {
                return redirect()->route('desk.index', ['tab' => $held->status_id === OrderStatus::idFor('new') ? 'verify' : 'call', 'order' => $held->id])
                    ->with('success', __('You already have :no: opened it. Finish it, then take the next.', ['no' => $held->order_no]));
            }
        }
        $order = $this->desk->takeNext($user);
        $tab = OrderStatus::map()[$order->status_id]['key'] === 'new' ? 'verify' : 'call'; // an advance hold is a call too

        return redirect()->route('desk.index', ['tab' => $tab, 'order' => $order->id])->with('success', __(':no is yours.', ['no' => $order->order_no]));
    }

    /** Stock arrived (manager): what came of a product goes to the ticked waiting orders (StockArrival). */
    public function stockArrived(int $product, Request $request): RedirectResponse
    {
        $data = $request->validate([
            'came' => ['required', 'array', 'max:50'], 'came.*' => ['required', 'numeric', 'min:0.001', 'max:1000000'],
            'orders' => ['nullable', 'array', 'max:2000'], 'orders.*' => ['integer'],
            'in_stock' => ['nullable', 'array', 'max:50'], 'in_stock.*' => ['integer'],
        ], ['came.required' => __('Tick the sizes that came and write how much of each.')]);
        $out = app(\App\Services\Orders\StockArrival::class)->release($product, $data['came'], $data['orders'] ?? [], $request->user(), $data['in_stock'] ?? []);
        $parts = array_filter([
            $out['released'] ? __(':n to booking', ['n' => count($out['released'])]) : null,
            $out['called'] ? __(':n to Call first (waited 7 days or more)', ['n' => count($out['called'])]) : null,
            $out['kept'] ? __(':n stay on hold (see their notes): :o', ['n' => count($out['kept']), 'o' => implode(', ', $out['kept'])]) : null,
            $out['waits'] ? __(':n kept, still waiting for another item or size: :o', ['n' => count($out['waits']), 'o' => implode(', ', $out['waits'])]) : null,
        ]);

        return redirect()->route('desk.index', ['tab' => 'preorder', 'product' => $product])->with('success', __('Stock arrived: :p. :l', [
            'p' => implode(', ', $parts),
            'l' => __(':l :u left over.', ['l' => max(0, $out['left']) + 0, 'u' => $out['unit']]).($out['in_stock'] ? ' '.__('In stock again: :s.', ['s' => implode(', ', $out['in_stock'])]) : '')
                .($out['also_went'] ? ' '.trans_choice(':count more order waiting for it went too.|:count more orders waiting for it went too.', $out['also_went']) : ''),
        ]));
    }

    public function act(Order $order, Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_if($order->moderator_id !== $user->id && $user->permissionScope('orders.view') !== 'all', 403);

        if ($order->moderator_id === $user->id && ($first = $this->desk->lockedBehind($order))) {
            throw ValidationException::withMessages(['order' => __('One order at a time: finish :no first.', ['no' => $first])]);
        }
        $data = $request->validate([
            'action' => ['required', Rule::in(['verify', 'confirm', 'no_response', 'hold', 'cancel', 'resume', 'send', 'back_to_packaging', 'back_to_send'])],
            'reason_id' => ['nullable', 'integer'],
            // A hold whose reason is the customer's own story (wait, a date, the advance) says it in words, for whoever opens it next.
            'note' => [Rule::requiredIf(fn () => $request->input('action') === 'hold' && in_array((int) $request->input('reason_id'), $this->desk->holdNoteReasonIds(), true)), 'nullable', 'string', 'min:3', 'max:500'],
            'hold_expected_date' => ['nullable', 'date', 'after_or_equal:today'],
            'lock_version' => ['required', 'integer'],
            'tab' => ['nullable', Rule::in(self::TABS)],
            'embed' => ['nullable', 'boolean'],
            'back' => ['nullable', Rule::in(['activity'])],
        ]);
        // Opened from Order activity: stay on this order in the popup.
        $embedded = $request->boolean('embed') ? ['embed' => 1, 'order' => $order->id] : null;
        // Time already up: the overrun is recorded first; the action still counts (the order stays theirs).
        if ($order->moderator_id === $user->id && $order->action_due_at && $order->action_due_at->isPast()) {
            $this->desk->sweepExpired();
            $order->refresh();
        }
        if ($order->lock_version !== (int) $data['lock_version']) {
            throw ValidationException::withMessages(['order' => __('This order just changed. Look again before acting.')]);
        }
        if ($other = app(OrderPresence::class)->editorOtherThan($order->id, $user->id)) {
            throw ValidationException::withMessages(['order' => __(':n is editing this order. Wait until they finish.', ['n' => $other['name']])]);
        }
        // One order at a time: while the clock runs on another order, a waiting order cannot be worked on.
        $other = $order->moderator_id === $user->id && $order->channel === 'web' && ! $order->action_due_at && ! $order->timer_overran_at
            && in_array(OrderStatus::map()[$order->status_id]['key'], ['new', 'record_verified', 'no_answer'], true)
            ? $this->desk->timedOrder($user->id) : null;
        if ($other) {
            throw ValidationException::withMessages(['order' => __('Your timer is running on :no. Finish that one first.', ['no' => $other->order_no])]);
        }
        $note = $data['note'] ?? null;
        $reason = $data['reason_id'] ?? null;
        $next = ['tab' => $data['tab'] ?? null];

        switch ($data['action']) {
            case 'verify':
                $this->machine->transition($order, 'record_verified', $user, 'user', null, $note);
                $next = ['tab' => 'call', 'order' => $order->id];
                $message = __('Record checked. Call the customer.');
                break;
            case 'confirm':
                if ($this->orders->hasUncheckedAdvance($order)) {
                    $this->orders->parkForPaymentCheck($order, $user, $note);
                    $next = ['tab' => 'call'];
                    $message = __(':no waits in On hold for the payment check, then goes to booking by itself. Your next order can come.', ['no' => $order->order_no]);
                    break;
                }
                // Came to No response from its advance hold and the advance is still not in: back on the advance hold.
                if ($this->machine->advanceOwed($order)) {
                    $this->machine->transition($order, 'hold', $user, 'user', $this->desk->advanceReasonId(), trim(__('Customer reached: waiting for the advance').($note ? ' · '.$note : '')));
                    $order->forceFill(['advance_hold_since' => now(), 'next_call_at' => null])->save();
                    $next = ['tab' => 'call'];
                    $message = __(':no needs ৳:a in advance first: it waits in On hold for the payment.', ['no' => $order->order_no, 'a' => number_format((float) $order->advance_required)]);
                    break;
                }
                if ($order->channel === 'web') {
                    $this->orders->note($order, 'call', trim(__('Called: customer confirmed').($note ? ' · '.$note : '')), $user, ['outcome' => 'confirmed']);
                }
                $this->machine->transition($order, 'confirmed', $user);
                $next = ['tab' => 'call'];
                $message = __(':no confirmed. Booking the courier.', ['no' => $order->order_no]);
                break;
            case 'no_response':
                $message = $this->desk->noResponse($order, $user, $note, true) === 'cancelled'
                    ? __(':no cancelled: customer could not be reached.', ['no' => $order->order_no])
                    : (($back = $order->fresh()->next_call_at) ? __('No response saved. It is in Call again for :t.', ['t' => $back->isToday() ? $back->format('g:i A') : $back->format('d M, g:i A')]) : __('No response saved. It is in Call again.'));
                break;
            case 'hold':
                $this->desk->checkHold($user, $order, $data['hold_expected_date'] ?? null, isset($data['reason_id']) ? (int) $data['reason_id'] : null);
                $this->machine->transition($order, 'hold', $user, 'user', $reason, $note);
                $order->forceFill(['hold_expected_date' => $data['hold_expected_date'], 'hold_note' => $note, 'hold_note_by' => $user->id, 'hold_note_at' => now()])->save();
                $message = __(':no is on hold.', ['no' => $order->order_no]);
                break;
            case 'cancel':
                $this->machine->transition($order, 'cancelled', $user, 'user', $reason, $note);
                $message = __(':no cancelled.', ['no' => $order->order_no]);
                break;
            case 'resume':
                $this->machine->transition($order, 'record_verified', $user, 'user', null, $note);
                $next = ['tab' => 'call', 'order' => $order->id];
                $message = __('Back in your Call tab.');
                break;
            case 'back_to_send': // held after Confirmed: no second call needed, straight to booking
                $this->machine->transition($order, 'confirmed', $user, 'user', null, $note);
                $next = ['tab' => 'hold'];
                $message = __(':no confirmed. Booking the courier.', ['no' => $order->order_no]);
                break;
            case 'back_to_packaging':
                $this->machine->transition($order, 'ready_for_packaging', $user, 'user', null, $note);
                $message = __(':no is back in the packaging queue.', ['no' => $order->order_no]);
                break;
            default: // send
                $this->desk->sendToPackaging($order, $user);
                $message = __(':no: booking the courier. It goes to packaging when the booking is done.', ['no' => $order->order_no]);
        }

        // New orders first (owner 2026-12-12): done with a Call again order while a new one waits in Call, Call opens next.
        if (! $embedded && ($next['tab'] ?? null) === 'again' && empty($next['order']) && $this->hasCallWork($user->id)) {
            $next = ['tab' => 'call'];
        }

        // Opened from the Order activity board (owner 2026-12-25): the action goes back to that board, as it was
        // filtered. An action that keeps the order open (Verify, Resume) stays on it and remembers the way back.
        if (! $embedded && ($data['back'] ?? null) === 'activity' && $user->can('orders.reassign')) {
            if (empty($next['order'])) {
                return redirect()->to($this->activityUrl($request))->with('success', $message);
            }
            $next['back'] = 'activity';
        }

        return redirect()->route('desk.index', $embedded ?? array_filter($next))->with('success', $message);
    }

    /** The Order activity board as this person last saw it (its dates and staff filter); only our own address. */
    private function activityUrl(Request $request): string
    {
        $url = (string) $request->session()->get('orders.activity.url', '');

        return str_starts_with($url, route('orders.activity')) ? $url : route('orders.activity');
    }

    /** This person has an order in Call (nobody has called the customer yet). */
    private function hasCallWork(int $userId): bool
    {
        return DB::table('orders')->where('moderator_id', $userId)->whereRaw(self::CALL_TAB,
            [OrderStatus::idFor('record_verified'), OrderStatus::idFor('hold'), (int) $this->desk->advanceReasonId(), today()->addDay()->toDateString()])->exists();
    }

    /** The desk tab an order of this person is in. */
    private function tabOf(Order $o): string
    {
        return match (OrderStatus::map()[$o->status_id]['key']) {
            'new' => 'verify',
            'record_verified' => 'call',
            'no_answer' => 'again',
            'hold' => OrderStages::holdTab($o->id),
            'confirmed' => in_array($o->booking_state, ['none', 'failed'], true) ? 'send' : 'packaging',
            default => 'packaging',
        };
    }

    /** "+5 min" on the running timer. */
    public function extend(Order $order, Request $request): RedirectResponse
    {
        $this->desk->extend($order, $request->user());

        return back()->with('success', __(':m more minutes on :no.', ['m' => settings('desk.extend_minutes'), 'no' => $order->order_no]));
    }

    /** @return array<string, mixed> everything the detail pane shows beyond the order row */
    private function detail(Order $order): array
    {
        $items = DB::table('order_items as i')->join('product_variants as v', 'v.id', '=', 'i.variant_id')->leftJoin('products as p', 'p.id', '=', 'v.product_id')
            ->leftJoin('users as cu', 'cu.id', '=', 'i.custom_by')
            ->where('i.order_id', $order->id)->orderBy('i.id')
            ->get(['i.name_snapshot', 'i.qty', 'i.unit', 'i.line_total', 'i.custom_unit', 'cu.name as custom_by_name', 'v.availability_status', 'v.expected_restock_date', 'p.image_url']);

        $notes = DB::table('order_notes as n')->leftJoin('users as u', 'u.id', '=', 'n.user_id')
            ->where('n.order_id', $order->id)->orderByDesc('n.id')->limit(30)
            ->get(['n.note_type', 'n.body', 'n.created_at', 'n.meta', 'u.name as user']);

        // Same customer, another order still open or placed in the last 7 days.
        // (Open ones get a warning on Confirm: the courier is booked right away.)
        $duplicates = DB::table('orders')->where('customer_id', $order->customer_id)->where('id', '!=', $order->id)
            // An exchange and the order it replaces are one sale: neither is the other's duplicate.
            ->when($order->exchange_of_id, fn ($q, $first) => $q->where('id', '!=', $first))->where(fn ($q) => $q->whereNull('exchange_of_id')->orWhere('exchange_of_id', '!=', $order->id))
            // The parts of a split order (SplitDelivery) are one sale too.
            ->where('id', '!=', $order->split_of_id ?: $order->id)->where(fn ($q) => $q->whereNull('split_of_id')->orWhere('split_of_id', '!=', $order->split_of_id ?: $order->id))
            ->where('created_at', '>=', now()->subHours(max(7 * 24, (int) settings('orders.duplicate_window_hours'))))->orderByDesc('id')->limit(5)->get(['id', 'order_no', 'status_id', 'grand_total', 'created_at']);
        if ($duplicates->isNotEmpty()) {
            $match = app(DuplicateCheck::class)->compare(
                $items->whereNotNull('variant_id')->groupBy('variant_id')->map(fn ($r) => $r->sum('qty'))->all(),
                $order->ship_address.' '.$order->ship_thana, $duplicates->pluck('id')->all());
            $merger = app(OrderMerger::class);
            $twins = Order::whereIn('id', $duplicates->pluck('id'))->get()->keyBy('id');
            $duplicates->each(function ($d) use ($match, $merger, $twins, $order) {
                $d->match = $match[$d->id] ?? null;
                $d->mergeable = isset($twins[$d->id]) && $merger->refusal($order, $twins[$d->id]) === null; // this order can go into that one
            });
        }

        $key = OrderStatus::map()[$order->status_id]['key'];
        $heldBy = null;
        if ($key === 'hold') {
            $e = DB::table('order_events as e')->leftJoin('users as u', 'u.id', '=', 'e.user_id')
                ->where('e.order_id', $order->id)->where('e.to_status_id', $order->status_id)->orderByDesc('e.id')->first(['e.source', 'e.from_status_id', 'u.name']);
            $heldFrom = $e?->from_status_id ? (OrderStatus::map()[$e->from_status_id]['key'] ?? null) : null;
            $heldBy = $e ? ($e->name ? $e->name.($e->source === 'scan' ? ' ('.__('packer').')' : '') : __('System')) : null;
        }

        return [
            'items' => $items,
            'notes' => $notes,
            // The rest of the old order page, now here (owner 2026-11-30): payments, changes waiting for a yes, and the
            // next steps for a stage this page has no buttons for (packaging, with the courier, ended).
            'payments' => DB::table('order_payments as p')->join('payment_methods as m', 'm.id', '=', 'p.method_id')->where('p.order_id', $order->id)->orderBy('p.id')
                ->get(['p.id', 'p.payment_type', 'p.amount', 'p.transaction_id', 'p.status', 'p.counts_now', 'p.received_at', 'm.name as method']),
            'paymentMethods' => DB::table('payment_methods')->where('is_active', true)->orderBy('id')->pluck('name', 'id')->all(),
            'amendments' => DB::table('order_amendments as a')->join('users as u', 'u.id', '=', 'a.requested_by')->join('status_reasons as r', 'r.id', '=', 'a.reason_id')
                ->where('a.order_id', $order->id)->where('a.approval_status', 'pending')->get(['a.id', 'a.changes', 'a.amount_diff', 'a.created_at', 'u.name as by', 'r.label_en as reason']),
            // Read only for a stage without buttons of its own, so the working stages cost no more queries for it.
            'targets' => ($noButtons = ! (in_array($stage = OrderStatus::map()[$order->status_id]['key'], ['new', 'record_verified', 'no_answer', 'hold'], true) || ($stage === 'confirmed' && in_array($order->booking_state, ['none', 'failed'], true))))
                ? $this->machine->allowedTargets($order, request()->user()) : [],
            'stepReasons' => $noButtons ? ['cancel' => StatusReason::staffOptions('cancel'), 'hold' => StatusReason::staffOptions('hold'), 'status' => StatusReason::options('status'), 'return' => StatusReason::options('return')] : [],
            // A Talked call saved on this order today (from the history above): Call verified confirms without the call panel.
            'talked' => $notes->contains(fn ($n) => $n->note_type === 'call' && (json_decode((string) $n->meta, true)['call_outcome'] ?? null) === 'answered' && $n->created_at >= today()->toDateTimeString()),
            'duplicates' => $duplicates,
            // Steadfast history as read when the checks ran (one row, no call to Steadfast here).
            'steadfast' => $steadfast = collect($providers = json_decode((string) DB::table('verification_runs')->where('order_id', $order->id)->latest('id')->value('inputs_snapshot'), true)['providers'] ?? null)->firstWhere('key', 'steadfast'),
            // The checks ran but Steadfast did not answer (busy, HTTP 429, down): say so, with Check again.
            'steadfastMissed' => $providers !== null && ! $steadfast,
            'heldBy' => $heldBy,
            'heldFrom' => $heldFrom ?? null,
            // Ending this hold goes to Confirmed (Send to packaging) or to Call (Resume): the one rule in OrderService.
            'resumeTo' => $key === 'hold' ? $this->orders->resumeTarget($order) : null,
            // The one duplicate rule (OrderService::openDuplicateOf), read from the list already loaded: open, inside the Settings window.
            'openDuplicates' => $duplicates->filter(fn ($d) => ! (OrderStatus::map()[$d->status_id]['final'] ?? false) && OrderStatus::map()[$d->status_id]['key'] !== 'cancelled'
                && $d->created_at >= now()->subHours((int) settings('orders.duplicate_window_hours'))->toDateTimeString())->take(1)->values(),
            'parcel' => $parcel = $order->active_shipment_id ? DB::table('shipments')->where('id', $order->active_shipment_id)->first(['consignment_id', 'courier', 'courier_status', 'collected_amount', 'final_at', 'created_at']) : null,
            'consignment' => $parcel?->consignment_id,
        ];
    }
}
