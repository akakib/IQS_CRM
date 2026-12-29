<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Orders\DeskService;
use App\Services\Packaging\PackingQueue;
use App\Services\Packaging\ReturnService;
use App\Services\Reports\HomeMoney;
use App\Services\Reports\KpiScorecard;
use App\Services\Reports\OrderProfit;
use App\Services\Reports\SalesReport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** Dashboard tiles, KPI scorecard and order P&L. */
class ReportController extends Controller
{
    /** About 8 small counted queries, each skipped without its permission. */
    public function dashboard(Request $request): View
    {
        $user = $request->user();
        $today = today()->toDateString();
        // Who sees the whole shop: managers and owners (all orders). Everyone else sees their own numbers,
        // so each tile counts what its link opens. Waiting to be taken is the shared queue for everyone.
        $shop = $user->permissionScope('orders.view') === 'all';
        // Each order once per step, as the Sales report counts it (a re-confirm after a hold or a repack is not two).
        $sales = app(SalesReport::class);
        $todayCount = fn (string $stage, ?int $userId = null) => $sales->count($stage, $today, $today, $userId);
        $tiles = [];
        // Owner and Manager: the dated home (sales, profit, money). Their tiles become the live "Needs action now" list,
        // so a tile counting today (the fifth item true) moves into the dated part instead.
        $boss = $user->can('analysis.view') && $user->canSeeField('profit');

        if ($user->can('orders.view')) {
            $tiles[] = $shop
                ? [__('Orders today'), DB::table('orders')->where('created_at', '>=', $today)->whereNull('exchange_of_id')->whereNull('split_of_id')->count(), route($user->can('orders.reassign') ? 'orders.activity' : 'desk.index'), null, true]
                : [__('My orders today'), DB::table('orders')->where('created_at', '>=', $today)->whereNull('exchange_of_id')->whereNull('split_of_id')->where('moderator_id', $user->id)->count(), route('desk.index'), null];
            $tiles[] = [__('Waiting to be taken (nobody has it)'), app(DeskService::class)->whereWaiting(DB::table('orders'))->count(), route('desk.index'), null];
            if ($boss) {
                // The On hold tab's own rule (pre-orders and dated holds have their tabs).
                $hold = \App\Services\Orders\OrderStages::moving()['hold'];
                $tiles[] = [__('On hold'), DB::table('orders as o')->whereRaw($hold['sql'], $hold['bind'])->count(), route('desk.index', ['tab' => 'hold']), null];
            }
            if (! $shop && $user->can('orders.take')) {
                // Their own orders parked for someone else: an advance to check, or an admin's yes (not in the line above: they are theirs).
                $parked = DB::table('orders')->where('moderator_id', $user->id)->where('status_id', OrderStatus::idFor('hold'))
                    ->where(fn ($w) => $w->whereNotNull('advance_waiver_requested_at')->orWhereExists(fn ($e) => $e->selectRaw('1')->from('order_payments as pc')
                        ->whereColumn('pc.order_id', 'orders.id')->where('pc.payment_type', 'advance')->where('pc.status', 'pending_verification')->where('pc.counts_now', false)))->count();
                $tiles[] = [__('My orders waiting for a check or admin'), $parked, route('desk.index', ['tab' => 'hold']), null];
            }
            $tiles[] = $shop
                ? [__('Confirmed today'), $todayCount('confirmed'), null, null, true]
                : [__('I confirmed today'), $todayCount('confirmed', $user->id), null, null];
            // The same issues as the list it opens: all of them for those who see all, else their own.
            $tiles[] = $user->can('orders.approve')
                ? [__('Open delivery issues'), DB::table('delivery_issues')->whereNull('resolved_at')->count(), route('issues.index'), null]
                : [__('My delivery issues'), DB::table('delivery_issues')->whereNull('resolved_at')->where('assigned_to', $user->id)->count(), route('issues.index', ['show' => 'mine']), null];
        }
        if ($user->can('packaging.view')) {
            // The packer's day: what is left to pack, what waits for the rider, returns to take in, items not found.
            $queue = app(PackingQueue::class)->counts($user);
            if (! $shop || $boss) {
                // The same number as "All" on the packaging page (repacks and new labels included, paused orders out).
                $tiles[] = [__('To pack'), $queue['all'], route('packaging.index'), null];
            }
            // Edited after packing: red until it is packed again (handover refuses it meanwhile).
            $tiles[] = [__('Repack needed'), $queue['red'], route('packaging.index', ['show' => 'red']), $queue['red'] ? 'down' : null];
            $tiles[] = [__('Packed today'), $todayCount('packed'), route('packaging.index'), null, true];
            if (! $shop) {
                $tiles[] = [__('I packed today'), $todayCount('packed', $user->id), route('packaging.index'), null];
            }
            if (! $shop || $boss) {
                $tiles[] = [__('Waiting for the rider'), DB::table('orders')->whereIn('status_id', OrderStatus::idsFor(['packed', 'ready_for_pickup']))->count(), route('handover.index'), null];
                $tiles[] = [__('Returns to receive'), DB::table('orders')->whereIn('status_id', OrderStatus::idsFor(ReturnService::STATES))->whereNull('return_received_at')->count(), route('returns.index'), null]; // as the Returns page counts it
                $notFound = DB::table('stock_issue_reports')->where('status', 'open')->count();
                $tiles[] = [__('Stock out requests'), $notFound, route('packaging.issues'), $notFound ? 'down' : null]; // the page's name (owner 2026-12-29)
            }
        }
        if ($user->can('orders.view')) {
            $tiles[] = $shop
                ? [__('Delivered today'), $todayCount('delivered'), null, null, true]
                : [__('My orders delivered today'), $todayCount('delivered', $user->id), null, null];
        }
        if ($user->can('points.manage')) {
            $open = DB::table('integrity_flags')->where('status', 'open')->count() + DB::table('point_ledger')->where('dispute_status', 'open')->count();
            $tiles[] = [__('Points to review'), $open, route('points.review'), $open ? 'down' : null];
        }
        $myPoints = (float) DB::table('point_ledger')->where('user_id', $user->id)->where('status', 'final')->where('created_at', '>=', now()->startOfMonth())->sum('points');

        // Out of stock, first thing, for the person who puts items back in stock (the packer: newest first; search;
        // pages). Managers and the owner get one tile with the count instead; the list is on Stock status.
        $outOfStock = null;
        if ($user->can('products.availability') && $shop) {
            $oos = ProductVariant::where('availability_status', 'out_of_stock')->whereHas('product', fn ($p) => $p->where('status', 'active'))->count();
            $tiles[] = [__('Out of stock'), $oos, route('products.availability'), $oos ? 'down' : null];
        } elseif ($user->can('products.availability')) {
            $sq = trim((string) $request->query('oos'));
            $outOfStock = ProductVariant::with('product:id,name,image_url')->where('availability_status', 'out_of_stock')
                ->whereHas('product', fn ($p) => $p->where('status', 'active'))
                ->when($sq !== '', fn ($w) => $w->where(fn ($s) => $s->where('sku', 'like', $sq.'%')->orWhere('name', 'like', '%'.$sq.'%')
                    ->orWhereHas('product', fn ($p) => $p->where('name', 'like', '%'.$sq.'%'))))
                ->orderByDesc('oos_marked_at')->orderByDesc('id')
                ->paginate(20, ['id', 'product_id', 'name', 'sku', 'oos_marked_at'], 'oos_page')->withQueryString()->fragment('out-of-stock');
        }

        // Money and when orders come in: Owner and Manager (whoever may open Analysis and see profit).
        // The dates stay as last picked until Clear; the first time it is today.
        $money = null;
        if ($boss) {
            if ($request->boolean('clear')) {
                $request->session()->forget('dashboard.range');
            } elseif ($request->hasAny(['from', 'to'])) {
                $request->session()->put('dashboard.range', $this->range($request));
            }
            [$from, $to] = $request->session()->get('dashboard.range', [$today, $today]);
            $money = app(HomeMoney::class)->build($from, $to) + ['from' => $from, 'to' => $to,
                'picked' => $request->session()->has('dashboard.range'), 'seeCost' => $user->canSeeField('cost_price'),
                'greeting' => now()->hour < 12 ? __('Good morning') : (now()->hour < 17 ? __('Good afternoon') : __('Good evening'))];
        }

        return view('dashboard', ['tiles' => $tiles, 'myPoints' => $myPoints, 'outOfStock' => $outOfStock, 'money' => $money, 'myWorking' => DB::table('orders')->where('moderator_id', $user->id)
            ->whereIn('status_id', OrderStatus::idsFor(['new', 'record_verified']))->get(['id', 'order_no', 'ship_name'])]);
    }

    public function kpi(Request $request, KpiScorecard $kpi): View
    {
        [$from, $to] = $this->range($request);
        $mode = $request->query('view') === 'cohort' ? 'cohort' : 'day';
        $user = $request->user();
        $seeAll = $user->can('kpi.view');
        $canSetTargets = $seeAll && $user->can('settings.edit');
        $data = $kpi->build($from, $to, $mode);

        return view('reports.kpi', [
            // Without kpi.view a person sees only their own row next to the team average.
            'rows' => $seeAll ? $data['rows'] : array_values(array_filter($data['rows'], fn ($r) => $r['user_id'] === $user->id)),
            'team' => $data['team'],
            'from' => $from, 'to' => $to, 'mode' => $mode, 'seeAll' => $seeAll,
            'showAmount' => (bool) settings('kpi.show_delivered_amount'),
            'canSetTargets' => $canSetTargets,
            'targets' => $canSetTargets ? $kpi->targets() : [],
            // Targets are for staff, never an owner (owner 2026-12-10).
            'staff' => $canSetTargets ? User::where('is_active', true)->orderBy('name')->get(['id', 'name'])->reject(fn ($u) => $u->isOwner())->pluck('name', 'id')->all() : [],
        ]);
    }

    public function analysis(Request $request, OrderProfit $profit): View
    {
        [$from, $to] = $this->range($request);
        $group = in_array($request->query('group'), OrderProfit::GROUPS, true) ? $request->query('group') : 'day';
        $channel = array_key_exists((string) $request->query('channel'), Order::CHANNELS) ? $request->query('channel') : null;
        $perPage = in_array((int) $request->query('per_page'), [25, 50, 100], true) ? (int) $request->query('per_page') : 25;
        $rows = $profit->grouped($group, $from, $to, $channel, $perPage);

        return view('reports.analysis', [
            'totals' => $profit->totals($from, $to, $channel),
            'missingCost' => config('app.dashboard_profit') ? $profit->missingCost($from, $to, $channel) : 0, // only the profit note reads it
            'rows' => $rows,
            'moderators' => $group === 'moderator' ? DB::table('users')->whereIn('id', collect($rows->items())->pluck('g')->filter())->pluck('name', 'id') : collect(),
            'group' => $group, 'channel' => $channel, 'from' => $from, 'to' => $to, 'perPage' => $perPage,
            // Off for everyone until the owner turns it on (config app.dashboard_profit).
            'seeProfit' => config('app.dashboard_profit') && $request->user()->canSeeField('profit'),
            'seeCost' => $request->user()->canSeeField('cost_price'),
        ]);
    }

    /** @return array{0: string, 1: string} default: this month */
    private function range(Request $request): array
    {
        $valid = fn ($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
        $from = $valid($request->query('from')) ? $request->query('from') : now()->startOfMonth()->toDateString();
        $to = $valid($request->query('to')) ? $request->query('to') : today()->toDateString();

        return $from > $to ? [$to, $from] : [$from, $to];
    }
}
