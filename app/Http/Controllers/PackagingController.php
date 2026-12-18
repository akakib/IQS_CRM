<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\StatusReason;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Courier\BookingService;
use App\Services\NotificationService;
use App\Services\Orders\DeskService;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderStateMachine;
use App\Services\Packaging\BatchService;
use App\Services\Packaging\LabelPrinter;
use App\Services\Packaging\PackagingPause;
use App\Services\Packaging\PackingQueue;
use App\Services\Packaging\PackMarks;
use App\Services\Packaging\ScanService;
use App\Services\Packaging\StockIssueService;
use App\Support\Barcode\Code128;
use App\Support\BdDistricts;
use App\Support\LabelAddress;
use App\Support\Lists\ListState;
use App\Support\Units;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Packer portal: one shared queue for today's on-duty packers. Scanning a
 * label makes the order yours; tick every item, then Packed. Packers see
 * items and shelves only: no phone, no full address, no prices.
 *
 * Page load: shift (1), counts (1), queue (1), my day (2), new labels (1), hold reasons (1).
 */
class PackagingController extends Controller
{
    private const PER_PAGE = 25;

    /** A hold for one of these says which item of the order it is about (ticked on the Hold form). */
    private const HOLDS_NAMING_AN_ITEM = ['item_not_found', 'stock_out', 'in_godown', 'item_damaged'];

    /**
     * Orders already packed (Today's packed / Packed by date): who packed, when, the items with their photos,
     * and whether the rider has it. The customer's phone only for people who may see orders (never the shop).
     * Counts: 2 queries; the list (Today's packed / Packed): 1 page query + 1 for the items.
     *
     * @return array{today: int, total: int, rows: ?LengthAwarePaginator, items: Collection, list: ?ListState, phone: bool, packers: array}
     */
    private function packedList(Request $request, User $user, bool $canManage, string $filter): array
    {
        $own = fn ($q) => $q->whereNotNull('o.packed_at')->when(! $canManage, fn ($w) => $w->where('o.packer_id', $user->id));
        $out = [
            'today' => DB::table('orders as o')->tap($own)->where('o.packed_at', '>=', today())->count(),
            'total' => DB::table('orders as o')->tap($own)->count(),
            'rows' => null, 'items' => collect(), 'list' => null, 'phone' => $user->can('orders.view'), 'packers' => [],
        ];
        if (! in_array($filter, ['today', 'packed'], true)) {
            return $out;
        }
        $list = ListState::from($request, ['packed_at'], ['from' => 'date', 'to' => 'date', 'packer' => 'int', 'rider' => ['waiting', 'handed']], 'desc');
        $q = $list->search;
        $digits = preg_replace('/\D/', '', $q);
        $handover = 'SELECT l.created_at FROM scan_logs l WHERE l.order_id = o.id AND l.station = \'handover\' AND l.result = \'ok\' ORDER BY l.id DESC LIMIT 1';
        $rider = 'SELECT s.rider_name FROM scan_logs l JOIN handover_sessions s ON s.id = l.handover_session_id WHERE l.order_id = o.id AND l.station = \'handover\' AND l.result = \'ok\' ORDER BY l.id DESC LIMIT 1';
        $out['rows'] = DB::table('orders as o')->tap($own)
            ->leftJoin('users as p', 'p.id', '=', 'o.packer_id')->leftJoin('shipments as sh', 'sh.id', '=', 'o.active_shipment_id')
            ->when($filter === 'today', fn ($w) => $w->where('o.packed_at', '>=', today()))
            ->when($filter === 'packed' && $list->filter('from'), fn ($w, $d) => $w->where('o.packed_at', '>=', $list->filter('from').' 00:00:00'))
            ->when($filter === 'packed' && $list->filter('to'), fn ($w) => $w->where('o.packed_at', '<=', $list->filter('to').' 23:59:59'))
            ->when($canManage && $list->filter('packer'), fn ($w, $id) => $w->where('o.packer_id', $list->filter('packer')))
            ->when($list->filter('rider') === 'waiting', fn ($w) => $w->whereRaw("NOT EXISTS ({$handover})"))
            ->when($list->filter('rider') === 'handed', fn ($w) => $w->whereRaw("EXISTS ({$handover})"))
            // Order no, CN or name; a phone only for people who may see it (the shop goes by the order no).
            ->when($q !== '', fn ($w) => $w->where(fn ($s) => $s->where('o.order_no', strtoupper($q))->orWhere('sh.consignment_id', $q)->orWhere('o.ship_name', 'like', '%'.$q.'%')
                ->when($out['phone'] && strlen($digits) >= 6, fn ($x) => $x->orWhere('o.ship_phone', 'like', '%'.$digits.'%'))))
            ->orderBy('o.created_at')->orderBy('o.id')
            ->selectRaw('o.id, o.order_no, o.status_id, o.ship_name, o.ship_district, o.ship_thana, o.packed_at, o.packer_id, p.name as packer, sh.consignment_id,
                '.($out['phone'] ? 'o.ship_phone' : 'NULL as ship_phone').", ({$handover}) as handed_at, ({$rider}) as rider")
            ->paginate(self::PER_PAGE)->withQueryString();
        $ids = $out['rows']->pluck('id');
        $out['items'] = $ids->isEmpty() ? collect() : DB::table('order_items as i')->leftJoin('product_variants as v', 'v.id', '=', 'i.variant_id')->leftJoin('products as pr', 'pr.id', '=', 'v.product_id')
            ->whereIn('i.order_id', $ids)->orderBy('i.id')->get(['i.order_id', 'i.name_snapshot', 'i.qty', 'i.unit', 'pr.image_url'])->groupBy('order_id');
        $out['list'] = $list;
        $out['packers'] = $canManage ? User::whereIn('id', DB::table('orders')->whereNotNull('packed_at')->where('packed_at', '>=', now()->subDays(60))->distinct()->pluck('packer_id')->filter())
            ->orderBy('name')->pluck('name', 'id')->all() : [];

        return $out;
    }

    /**
     * The Today sheet: today's batches (and orders packed today outside a batch), each order with its label, items
     * and the two ticks. Queries: batches 1, orders 1, items 1, labels 1, open undo requests 1.
     *
     * @return array{groups: Collection, items: Collection, labels: Collection, asks: Collection, totals: array}
     */
    private function todaySheet(): array
    {
        $batches = DB::table('batches as b')->leftJoin('users as u', 'u.id', '=', 'b.released_by')->where('b.created_at', '>=', today())
            ->orderByDesc('b.id')->get(['b.id', 'b.batch_no', 'b.released_at', 'u.name as by']);
        $orders = DB::table('orders as o')->leftJoin('users as p', 'p.id', '=', 'o.packer_id')
            ->where(fn ($w) => $w->whereIn('o.batch_id', $batches->pluck('id'))->orWhere(fn ($x) => $x->whereNull('o.batch_id')->where('o.packed_at', '>=', today())))
            ->orderBy('o.created_at')->orderBy('o.id')
            ->get(['o.id', 'o.order_no', 'o.batch_id', 'o.status_id', 'o.ship_district', 'o.ship_thana', 'o.cod_amount', 'o.packed_at', 'o.packed_version', 'o.current_version', 'o.label_version', 'p.name as packer']);
        $ids = $orders->pluck('id');
        $items = $ids->isEmpty() ? collect() : DB::table('order_items as i')->leftJoin('product_variants as v', 'v.id', '=', 'i.variant_id')->leftJoin('products as pr', 'pr.id', '=', 'v.product_id')
            ->whereIn('i.order_id', $ids)->orderBy('i.id')->get(['i.order_id', 'i.name_snapshot', 'i.qty', 'i.unit', 'v.size_qty', 'v.size_unit', 'v.name as variant_name', 'pr.image_url'])->groupBy('order_id');
        $labels = $ids->isEmpty() ? collect() : DB::table('shipment_labels as l')->leftJoin('users as u', 'u.id', '=', 'l.applied_by')->whereIn('l.order_id', $ids)->whereNull('l.voided_at')
            ->orderBy('l.id')->get(['l.order_id', 'l.barcode', 'l.applied_at', 'u.name as by'])->keyBy('order_id');
        $asks = $ids->isEmpty() ? collect() : DB::table('packing_undo_requests as r')->leftJoin('users as u', 'u.id', '=', 'r.requested_by')->whereIn('r.order_id', $ids)->where('r.status', 'open')
            ->get(['r.id', 'r.order_id', 'r.mark', 'r.reason', 'r.created_at', 'u.name as by'])->groupBy('order_id');
        $repack = fn ($o) => $o->packed_version !== null && (int) $o->packed_version < (int) $o->current_version;
        $groups = $batches->map(fn ($b) => ['batch' => $b, 'orders' => $orders->where('batch_id', $b->id)->values()])
            ->push(['batch' => null, 'orders' => $orders->whereNull('batch_id')->values()])->filter(fn ($g) => $g['orders']->isNotEmpty())->values();

        return ['groups' => $groups, 'items' => $items, 'labels' => $labels, 'asks' => $asks, 'repack' => $repack, 'totals' => [
            'orders' => $orders->count(),
            'packed' => $orders->filter(fn ($o) => $o->packed_at && ! $repack($o))->count(),
            'label' => $orders->filter(fn ($o) => $labels->get($o->id)?->applied_at)->count(),
        ]];
    }

    public function index(Request $request): View
    {
        $user = $request->user();
        $today = today()->toDateString();
        $onDuty = DB::table('packer_shifts as s')->join('users as u', 'u.id', '=', 's.user_id')->where('s.work_date', $today)->orderBy('u.name')->pluck('u.name', 'u.id');
        $canManage = $user->can('packaging.manage');
        app(DeskService::class)->bookDue();
        // No list set today = everyone with packaging access works (so a forgotten list never stops the shop).
        $working = $onDuty->isEmpty() || $onDuty->has($user->id) || $canManage;

        // The list and its counts (the dashboard's To pack tile reads the same): paused orders stay out for the packers.
        $queue = app(PackingQueue::class);
        ['sql' => $inQueue, 'red' => $red, 'orange' => $orange, 'rfp' => $rfp] = $queue->sql($user);
        $counts = $queue->counts($user);
        $pause = app(PackagingPause::class);
        $controls = $pause->canControl($user);

        // The packer's page: Ongoing = printed or started (in a batch, a label printed, a packer on it, changed after packing);
        // To pack = the rest, waiting for Print next batch. Opening the page: Ongoing first while it has work.
        $simple = $this->isSimple($user);
        // Changed after its label was printed and not packed yet (owner 2026-11-30): the sticker is with the packers and
        // the box may be filled with the old items, so the packer's page shows it red until it is packed.
        $stale = '(o.packed_version IS NULL AND EXISTS (SELECT 1 FROM shipment_labels sx WHERE sx.order_id = o.id AND sx.printed_at IS NOT NULL AND sx.voided_at IS NOT NULL AND sx.order_version < o.current_version))';
        $ongoing = "(o.batch_id IS NOT NULL OR o.packer_id IS NOT NULL OR {$red} OR {$orange} OR {$stale} OR EXISTS (SELECT 1 FROM shipment_labels sl WHERE sl.order_id = o.id AND sl.voided_at IS NULL AND sl.printed_at IS NOT NULL))";
        $onGoingCount = $simple ? DB::table('orders as o')->whereRaw($inQueue)->whereRaw($ongoing)->count() : 0;
        $filter = in_array($request->query('show'), ['red', 'waiting', 'mine', 'hold', 'today', 'packed', 'ongoing', 'unpack'], true) ? $request->query('show')
            : ($simple && $onGoingCount > 0 && ! $request->has('show') ? 'ongoing' : 'all');
        // The packer's search (owner 2026-11-29): order no (or a scanned label), CN or name; it opens the tab the order is in.
        $search = $simple ? mb_substr(trim((string) $request->query('q')), 0, 60) : '';
        $find = function ($q) use ($search) {
            $base = preg_replace('/-\d+$/', '', strtoupper($search));
            $q->where(fn ($w) => $w->where('o.order_no', 'like', '%'.$base.'%')->orWhere('o.ship_name', 'like', '%'.$search.'%')
                ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('shipments as sh')->whereColumn('sh.order_id', 'o.id')->where('sh.consignment_id', 'like', '%'.$search.'%')));
        };
        if ($search !== '') {
            $filter = DB::table('orders as o')->whereRaw($inQueue)->whereRaw($ongoing)->tap($find)->exists() ? 'ongoing' : 'all';
        }
        // Packed already: today's, or any day by date. A packer sees their own; a manager everyone's (by packer).
        $packed = $this->packedList($request, $user, $canManage, $filter);
        $counts['today'] = $packed['today'];
        $counts['packed'] = $packed['total'];
        // Reached the packers, then put on hold: the parcel is set aside (its label stays with it) until it goes on.
        $heldQuery = DB::table('orders as o')->where('o.status_id', OrderStatus::idFor('hold'))->whereNotNull('o.packaging_sent_at')->whereNotNull('o.active_shipment_id');
        $counts['hold'] = (clone $heldQuery)->count();
        $held = $filter !== 'hold' ? collect() : (clone $heldQuery)->leftJoin('status_reasons as r', 'r.id', '=', 'o.hold_reason_id')->leftJoin('users as m', 'm.id', '=', 'o.moderator_id')
            // In godown or shop first (owner 2026-12-04): the ones the packer can bring and pack.
            ->orderByRaw("CASE WHEN r.system_key = 'in_godown' THEN 0 ELSE 1 END")
            ->orderBy('o.created_at')->orderBy('o.id')->limit(100)
            ->get(['o.id', 'o.order_no', 'o.ship_name', 'o.ship_thana', 'o.grand_total', 'o.cod_amount', 'o.ship_district', 'o.hold_note', 'o.hold_expected_date', 'o.updated_at', 'r.label_en as reason', 'r.system_key as reason_key', 'm.name as moderator',
                DB::raw('(SELECT barcode FROM shipment_labels l WHERE l.order_id = o.id AND l.voided_at IS NULL ORDER BY l.id DESC LIMIT 1) as label'),
                // Since when (owner 2026-12-04): shown on the card, red after 3 days.
                DB::raw('(SELECT MAX(e.created_at) FROM order_events e WHERE e.order_id = o.id AND e.to_status_id = '.(int) OrderStatus::idFor('hold').') as hold_since')]);
        // On hold: the items the packer said are missing (owner 2026-12-03), and whether a manager has decided yet.
        $missingOf = $held->isEmpty() ? collect() : DB::table('stock_issue_reports as r')->join('product_variants as v', 'v.id', '=', 'r.variant_id')->join('products as p', 'p.id', '=', 'v.product_id')
            ->leftJoin('order_items as i', fn ($j) => $j->on('i.order_id', '=', 'r.order_id')->on('i.variant_id', '=', 'r.variant_id'))
            ->whereIn('r.order_id', $held->pluck('id'))->where('r.status', '!=', 'brought')->orderBy('r.id')->get(['r.id', 'r.order_id', 'r.status', 'p.name as product', 'v.name as variant', 'i.name_snapshot as line', 'i.custom_unit', 'i.line_total'])
            ->unique('id')->groupBy('order_id');
        // The whole order on the card (owner 2026-12-06): every item, one query for the cards shown.
        $itemsOf = $held->isEmpty() ? collect() : DB::table('order_items')->whereIn('order_id', $held->pluck('id'))->orderBy('id')
            ->get(['order_id', 'name_snapshot', 'qty', 'line_total'])->groupBy('order_id');
        $queue = DB::table('orders as o')
            ->leftJoin('users as m', 'm.id', '=', 'o.moderator_id')->leftJoin('users as p', 'p.id', '=', 'o.packer_id')
            ->whereRaw($inQueue)->when(in_array($filter, ['today', 'packed'], true), fn ($q) => $q->whereRaw('0 = 1'))
            ->when($filter === 'red', fn ($q) => $q->whereRaw($red))
            ->when($filter === 'waiting', fn ($q) => $q->where('o.status_id', $rfp)->whereNull('o.packer_id'))
            ->when($filter === 'mine', fn ($q) => $q->where('o.packer_id', $user->id))
            ->when($filter === 'ongoing', fn ($q) => $q->whereRaw($ongoing))
            ->when($simple && $filter === 'all', fn ($q) => $q->whereRaw("NOT {$ongoing}"))
            ->when($search !== '', $find)
            ->orderBy('o.created_at')->orderBy('o.id') // always oldest first (owner 2026-11-29): placed first on top, a new order joins at the end
            ->selectRaw("o.id, o.order_no, o.status_id, o.created_at, o.packaging_sent_at, o.packaging_started_at, o.packer_id, o.ship_district, o.ship_thana, o.edited_after_pack, o.customer_note, o.packer_note,
                m.name as moderator, p.name as packer, {$red} as is_red, {$orange} as is_orange, {$stale} as is_stale,
                (SELECT COUNT(*) FROM order_items i WHERE i.order_id = o.id) as items")
            ->paginate(self::PER_PAGE)->withQueryString();

        $since = now()->startOfDay();
        $mine = DB::table('orders')->where('packer_id', $user->id)->where('packed_at', '>=', $since)->get(['packaging_started_at', 'packed_at']);

        // A packer (no orders, no packaging management): the simple page, two tabs, one button per order.
        if ($simple && in_array($filter, ['all', 'ongoing', 'packed', 'hold', 'unpack'], true)) {
            $ids = $queue->pluck('id');
            $counts['ongoing'] = $onGoingCount;
            $counts['to_pack'] = max(0, $counts['all'] - $onGoingCount);

            return view('packaging.simple', [
                'filter' => $filter, 'search' => $search, 'queue' => $queue, 'packed' => $packed, 'counts' => $counts, 'heldInShop' => $held,
                'nextBatch' => $user->can('packaging.create') ? app(BatchService::class)->nextUp($user) : null,
                'toUnpack' => DB::table('orders as o')->leftJoin('users as p', 'p.id', '=', 'o.unpack_packer_id')->whereNotNull('o.unpack_needed_at')
                    ->orderBy('o.unpack_needed_at')->limit(50)->get(['o.id', 'o.order_no', 'o.unpack_needed_at', 'o.unpack_packer_id', 'o.taken_back_at', 'p.name as packer']),
                // What changed last, for orders whose label is out of date (one query for the orders on the page; the card shows it only then).
                'changed' => $ids->isEmpty() ? collect() : DB::table('order_notes')->whereIn('order_id', $ids)->where('note_type', 'amendment')
                    ->orderBy('id')->pluck('body', 'order_id'),
                'items' => $ids->isEmpty() ? collect() : DB::table('order_items as i')->leftJoin('product_variants as v', 'v.id', '=', 'i.variant_id')->leftJoin('products as pr', 'pr.id', '=', 'v.product_id')
                    ->whereIn('i.order_id', $ids)->orderBy('i.id')->get(['i.order_id', 'i.variant_id', 'i.name_snapshot', 'i.qty', 'i.unit', 'i.unit_price', 'i.line_total', 'i.custom_qty', 'i.custom_unit', 'v.size_qty', 'v.size_unit', 'v.name as variant_name', 'pr.image_url'])->groupBy('order_id'),
                'labels' => $ids->isEmpty() ? collect() : DB::table('shipment_labels')->whereIn('order_id', $ids)->whereNull('voided_at')->orderBy('id')->get(['order_id', 'barcode', 'printed_at', 'order_version'])->keyBy('order_id'),
                'versions' => $ids->isEmpty() ? collect() : DB::table('orders')->whereIn('id', $ids)->get(['id', 'label_version', 'current_version', 'cod_amount'])->keyBy('id'),
                // A packer's reasons only (not the moderator's: advance, a date, the customer waits).
                'cns' => $ids->isEmpty() ? collect() : DB::table('orders as o')->join('shipments as s', 's.id', '=', 'o.active_shipment_id')->whereIn('o.id', $ids)->pluck('s.consignment_id', 'o.id'),
                // The packer's three (owner 2026-12-04): Stock out (not anywhere), In godown or shop (there, to be brought),
                // Damaged or wrong item. "Item not found" is gone: an item is in stock or it is not.
                'holdReasons' => collect(['stock_out' => __('Stock out'), 'in_godown' => null, 'item_damaged' => null])
                    ->map(fn ($label, $key) => [$this->packerReason($key), $label])->filter(fn ($r) => $r[0])
                    ->mapWithKeys(fn ($r) => [$r[0]->id => $r[1] ?? $r[0]->label_en])->all() ?: StatusReason::options('hold'),
                // Both ask which item: Stock out goes to the managers to approve; In godown or shop only tells them.
                'missingReasons' => array_values(array_filter([$this->packerReason('stock_out')?->id])),
                'godownReasons' => array_values(array_filter([$this->packerReason('in_godown')?->id])),
                'damagedReasons' => array_values(array_filter([$this->packerReason('item_damaged')?->id])),
                'missingOf' => $missingOf, 'itemsOf' => $itemsOf,
            ]);
        }

        return view('packaging.index', [
            'working' => $working,
            'onDuty' => $onDuty,
            'helpersToday' => DB::table('packer_shifts')->where('work_date', $today)->pluck('helpers', 'user_id'),
            'canManage' => $canManage,
            // Today's packers: staff only; the owner and managers (who approve orders) do not pack.
            'staff' => $canManage ? User::where('is_active', true)->orderBy('name')->get()->reject(fn ($u) => $u->isOwner() || $u->can('orders.approve'))->pluck('name', 'id')->all() : [],
            'counts' => $counts,
            'filter' => $filter,
            'queue' => $queue,
            'packed' => $packed,
            'sheet' => $filter === 'today' ? $this->todaySheet() : null,
            'canUndo' => $this->canUndo($user),
            'heldInShop' => $held,
            'missingOf' => $missingOf, 'itemsOf' => $itemsOf,
            'myDay' => [
                'packed' => $mine->count(),
                'avg' => $mine->count() ? (int) round($mine->avg(fn ($o) => $o->packaging_started_at ? max(0, strtotime($o->packed_at) - strtotime($o->packaging_started_at)) : 0) / 60) : null,
                'errors' => DB::table('scan_logs')->where('user_id', $user->id)->where('created_at', '>=', $since)->whereIn('result', ['blocked', 'unknown'])->count(),
            ],
            // Print by batch: what the next one would take (by lines of paper), and today's batches with how far each got.
            'nextBatch' => $user->can('packaging.create') ? app(BatchService::class)->nextUp($user) : null,
            'batchesToday' => DB::table('batches as b')->leftJoin('users as u', 'u.id', '=', 'b.released_by')->where('b.created_at', '>=', today())
                ->orderByDesc('b.id')->limit(40)
                ->get(['b.id', 'b.batch_no', 'b.released_at', 'u.name as by',
                    DB::raw('(SELECT COUNT(*) FROM orders o WHERE o.batch_id = b.id) as orders'),
                    DB::raw('(SELECT COUNT(*) FROM orders o WHERE o.batch_id = b.id AND o.packed_at IS NOT NULL) as packed')]),
            // A label not printed yet on an order already in a batch: it changed after printing (new orders go by batch).
            'newLabels' => DB::table('shipment_labels as l')->join('orders as o', 'o.id', '=', 'l.order_id')
                ->whereNull('l.voided_at')->whereNull('l.printed_at')->whereNotNull('o.batch_id')->whereRaw($inQueue)->count(),
            'holdReasons' => StatusReason::options('hold'),
            // The reasons that ask which item: the Hold form shows the order's items to tick.
            'itemReasons' => DB::table('status_reasons')->where('reason_type', 'hold')->whereIn('system_key', self::HOLDS_NAMING_AN_ITEM)->pluck('id')->map(fn ($id) => (int) $id)->all(),
            // Boxes to open: taken back or cancelled after a packer started them.
            'toUnpack' => DB::table('orders as o')->leftJoin('users as p', 'p.id', '=', 'o.unpack_packer_id')->whereNotNull('o.unpack_needed_at')
                ->orderBy('o.unpack_needed_at')->limit(50)->get(['o.id', 'o.order_no', 'o.unpack_needed_at', 'o.unpack_packer_id', 'p.name as packer']),
            'openIssues' => DB::table('stock_issue_reports')->where('status', 'open')->count(),
            'pause' => $controls ? $pause->active() : null,
            'held' => $controls ? $pause->heldCount() : 0,
            'controlsPause' => $controls,
        ]);
    }

    /** Pause packaging / Resume (managers): see PackagingPause. */
    public function pause(Request $request, PackagingPause $pause, ActivityLogger $logger): RedirectResponse
    {
        abort_unless($pause->canControl($request->user()), 403);
        if ($pause->active()) {
            $n = $pause->resume($request->user());
            $logger->log('packaging.resumed', null, null, ['released' => $n]);

            return back()->with('success', __('Packaging resumed: :n orders sent to the packers.', ['n' => $n]));
        }
        $pause->pause($request->user());
        $logger->log('packaging.paused');

        return back()->with('success', __('Packaging paused. Orders are still booked; packers get them when you resume.'));
    }

    /** The packer opened a taken-back or cancelled box and put the items back. */
    /** Undo pack history: the boxes opened and put back, the newest first. */
    public function unpackedHistory(Request $request): View
    {
        return view('packaging.undo-history', ['rows' => DB::table('orders as o')->leftJoin('users as u', 'u.id', '=', 'o.unpacked_by')->whereNotNull('o.unpacked_at')
            ->orderByDesc('o.unpacked_at')->orderByDesc('o.id')->select(['o.id', 'o.order_no', 'o.status_id', 'o.unpacked_at', 'u.name as by'])->paginate(30)]);
    }

    public function unpacked(Order $order, Request $request): RedirectResponse
    {
        abort_unless((int) $order->unpack_packer_id === $request->user()->id || $request->user()->can('packaging.manage') || ! $order->unpack_packer_id, 403);
        app(DeskService::class)->markUnpacked($order, $request->user());

        return back()->with('success', __(':no: items are back on the shelf.', ['no' => $order->order_no]));
    }

    /** What the packing list holds now, for the page to notice a change (one query for the counts, one for boxes to open). */
    public function pulse(Request $request): JsonResponse
    {
        $counts = app(PackingQueue::class)->counts($request->user());

        return response()->json(['sig' => implode('-', [$counts['all'], $counts['red'], $counts['waiting'], $counts['mine'], DB::table('orders')->whereNotNull('unpack_needed_at')->count()]),
            'unpack' => self::boxesToOpenFor($request->user()->id)]);
    }

    /**
     * The boxes this packer must open now (theirs, or nobody's): the packer page pops them up at once (owner 2026-12-07).
     *
     * @return list<array{id: int, no: string, taken_back: bool, url: string}>
     */
    public static function boxesToOpenFor(int $userId): array
    {
        return DB::table('orders')->whereNotNull('unpack_needed_at')->where(fn ($q) => $q->whereNull('unpack_packer_id')->orWhere('unpack_packer_id', $userId))
            ->orderBy('unpack_needed_at')->limit(20)->get(['id', 'order_no', 'taken_back_at'])
            ->map(fn ($o) => ['id' => (int) $o->id, 'no' => $o->order_no, 'taken_back' => (bool) $o->taken_back_at, 'url' => route('packaging.unpacked', $o->id)])->all();
    }

    /** Today's on-duty packers (replaces the list). */
    public function shift(Request $request, ActivityLogger $logger): RedirectResponse
    {
        $data = $request->validate([
            'user_ids' => ['array', 'max:50'], 'user_ids.*' => ['integer', Rule::exists('users', 'id')->where('is_active', true)],
            'helpers' => ['array'], 'helpers.*' => ['nullable', 'string', 'max:255'],
        ]);
        $ids = array_values(array_unique(array_map('intval', $data['user_ids'] ?? [])));
        $today = today()->toDateString();
        // Helpers: names, comma separated, per packer (no login). The count is what the report uses.
        $helpers = collect($data['helpers'] ?? [])->map(fn ($v) => collect(explode(',', (string) $v))->map(fn ($n) => trim($n))->filter()->unique()->take(20)->values());

        DB::transaction(function () use ($ids, $today, $request, $helpers) {
            DB::table('packer_shifts')->where('work_date', $today)->whereNotIn('user_id', $ids ?: [0])->delete();
            foreach ($ids as $id) {
                $names = $helpers->get($id, collect());
                DB::table('packer_shifts')->updateOrInsert(['work_date' => $today, 'user_id' => $id],
                    ['helpers' => $names->join(', ') ?: null, 'helper_count' => $names->count(), 'set_by' => $request->user()->id, 'created_at' => now()]);
            }
        });
        $logger->log('packer_shift.set', ['packer_shift', 0], null, ['date' => $today, 'user_ids' => $ids, 'helpers' => $helpers->map->all()->all()]);

        return back()->with('success', __('On-duty packers saved for today.'));
    }

    /** Scan = this order is mine; returns the checklist. */
    public function scan(Request $request, ScanService $scans): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:80'], 'via' => ['nullable', 'in:camera,scanner,typed']]);

        return response()->json($scans->open($data['code'], $request->user(), ($data['via'] ?? null) === 'typed'));
    }

    /**
     * Tap a card in the queue: what is in the order (items and shelves) and
     * which label to scan. Looking does not claim it; scanning the label does.
     */
    public function preview(Order $order, Request $request, ScanService $scans, PackagingPause $pause): JsonResponse
    {
        abort_unless(in_array($order->status_id, LabelPrinter::queueStatuses(), true), 404);
        abort_if(! $pause->canControl($request->user()) && $pause->hidden($order), 404);
        $label = DB::table('shipment_labels')->where('order_id', $order->id)->whereNull('voided_at')->first(['barcode', 'printed_at', 'order_version']);
        $repack = $order->packMark() === 'repack';

        return response()->json($scans->checklist($order, $repack) + [
            'label' => $label->barcode ?? null,
            'label_printed' => (bool) ($label->printed_at ?? false),
            'label_current' => $label && (int) $label->order_version === (int) $order->current_version,
        ]);
    }

    /** Every item ticked: Packed. */
    public function pack(Order $order, Request $request, ScanService $scans): JsonResponse
    {
        $data = $request->validate(['items' => ['required', 'array', 'max:200'], 'items.*' => ['integer']]);

        return response()->json(['ok' => true, 'message' => $scans->finish($order, $data['items'], $request->user())]);
    }

    private function packerReason(string $key): ?object
    {
        return DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', $key)->where('is_active', true)->first(['id', 'label_en']);
    }

    /** The packer cannot finish it: Hold with a reason. */
    public function hold(Order $order, Request $request, ScanService $scans): RedirectResponse
    {
        $key = DB::table('status_reasons')->where('id', $request->input('reason_id'))->value('system_key');
        $data = $request->validate([
            'reason_id' => ['required', Rule::exists('status_reasons', 'id')->where('reason_type', 'hold')],
            'note' => ['nullable', 'string', 'max:255'],
            // Stock out / in godown or shop: which item (owner 2026-12-03, 2026-12-04), at least one, from this order.
            // Damaged or wrong item (owner 2026-12-06): which item too, so On hold and the Daily packaging sheet name it.
            'variant_ids' => [Rule::requiredIf(in_array($key, self::HOLDS_NAMING_AN_ITEM, true)), 'array', 'max:50'],
            'variant_ids.*' => ['integer', Rule::in($order->items()->pluck('variant_id')->filter()->all())],
        ], ['variant_ids.required' => ['in_godown' => __('Tick the item to bring.'), 'item_damaged' => __('Tick the item that is damaged or wrong.')][$key] ?? __('Tick the item that is missing.'), 'variant_ids.*.in' => __('That item is not in this order.')]);
        $ids = array_values(array_unique(array_map('intval', $data['variant_ids'] ?? [])));
        $names = $order->items()->whereIn('variant_id', $ids)->pluck('name_snapshot')->unique()->join(', ');
        DB::transaction(function () use ($order, $data, $request, $scans, $key, $ids, $names) {
            $scans->hold($order, (int) $data['reason_id'], $data['note'] ?? null, $request->user(), $names ?: null);
            foreach ($ids as $variantId) {
                if ($key === 'in_godown' || $key === 'item_damaged') {
                    // In stock, not at hand (elsewhere), or the piece on the shelf is damaged or wrong (damaged): kept on the
                    // order so On hold says which item. Not a stock issue: no flag, nothing for the managers to decide,
                    // stock and website untouched.
                    DB::table('stock_issue_reports')->insert(['order_id' => $order->id, 'variant_id' => $variantId, 'reported_by' => $request->user()->id,
                        'note' => $data['note'] ?? null, 'status' => $key === 'in_godown' ? 'elsewhere' : 'damaged', 'created_at' => now()]);
                } else {
                    app(StockIssueService::class)->report($variantId, $order->id, null, $request->user(), $data['note'] ?? null);
                }
            }
        });

        return back()->with('success', match (true) {
            $key === 'in_godown' => __(':no is on hold. Bring the item, then press Item brought in On hold.', ['no' => $order->order_no]),
            $key === 'item_damaged' => __(':no is on hold. The moderator and admin were told which item.', ['no' => $order->order_no]),
            $ids !== [] => __(':no is on hold. The managers were asked to mark the missing item out of stock.', ['no' => $order->order_no]),
            default => __(':no is on hold. The moderator and admin were told.', ['no' => $order->order_no]),
        });
    }

    /** In godown or shop, brought now (owner 2026-12-04): the packer sends it back to Ongoing; the moderator and managers are told. */
    public function brought(Order $order, Request $request, OrderStateMachine $machine): RedirectResponse
    {
        $godown = $this->packerReason('in_godown')?->id;
        if (! $godown || (int) $order->hold_reason_id !== (int) $godown || $order->status_id !== OrderStatus::idFor('hold')) {
            return back()->with('error', __(':no is not waiting for an item from the godown or shop.', ['no' => $order->order_no]));
        }
        DB::transaction(function () use ($order, $request, $machine) {
            $machine->transition($order, 'ready_for_packaging', $request->user(), 'scan', null, __('Item brought from the godown or shop'));
            DB::table('stock_issue_reports')->where('order_id', $order->id)->where('status', 'elsewhere')->update(['status' => 'brought', 'resolved_by' => $request->user()->id, 'resolved_at' => now()]);
            app(OrderService::class)->note($order, 'system', __('Item brought from the godown or shop by :n. Back to packing.', ['n' => $request->user()->name]), $request->user());
            app(NotificationService::class)->send('order_held_by_packer', __(':no: item brought, back to packing', ['no' => $order->order_no]), __('By :n', ['n' => $request->user()->name]), [
                'link' => route('orders.show', $order), 'subject' => ['order', $order->id],
                'user_ids' => array_filter(array_merge([$order->moderator_id], app(DeskService::class)->managerIds())),
            ]);
        });

        return redirect()->route('packaging.index', ['show' => 'ongoing'])->with('success', __(':no is back in Ongoing. Pack it.', ['no' => $order->order_no]));
    }

    /**
     * A manager sends a held parcel back to packing (owner 2026-12-06), whatever the reason (godown, stock out): the
     * item is there now. Missing-item reports still open are closed as in stock; the moderator is told.
     */
    public function resumeHeld(Order $order, Request $request, OrderStateMachine $machine): RedirectResponse
    {
        if ($order->status_id !== OrderStatus::idFor('hold') || ! $order->packaging_sent_at || ! $order->active_shipment_id) {
            return back()->with('error', __(':no is not a parcel on hold at packaging.', ['no' => $order->order_no]));
        }
        DB::transaction(function () use ($order, $request, $machine) {
            $machine->transition($order, 'ready_for_packaging', $request->user(), 'user', null, __('Back to packing by a manager'));
            DB::table('stock_issue_reports')->where('order_id', $order->id)->whereIn('status', ['elsewhere', 'damaged'])->update(['status' => 'brought', 'resolved_by' => $request->user()->id, 'resolved_at' => now()]);
            DB::table('stock_issue_reports')->where('order_id', $order->id)->where('status', 'open')->update(['status' => 'dismissed', 'resolved_by' => $request->user()->id, 'resolved_at' => now()]);
            app(OrderService::class)->note($order, 'system', __(':n sent it back to packing.', ['n' => $request->user()->name]), $request->user());
            if ($order->moderator_id && $order->moderator_id !== $request->user()->id) {
                app(NotificationService::class)->send('order_held_by_packer', __(':no: back to packing', ['no' => $order->order_no]), __('By :n', ['n' => $request->user()->name]), [
                    'link' => route('orders.show', $order), 'subject' => ['order', $order->id], 'user_ids' => [$order->moderator_id],
                ]);
            }
        });

        return back()->with('success', __(':no is back in the packing list.', ['no' => $order->order_no]));
    }

    /** Print every label in the queue that has not been printed yet. */
    /**
     * Print labels: the orders picked in the list (?orders=1,2,3, one or many, printed before or not), or every
     * label not printed yet. A picked order that changed since its label gets the new label first.
     */
    public function labels(Request $request, LabelPrinter $printer): View|RedirectResponse
    {
        $picked = collect(explode(',', (string) $request->query('orders')))->filter();
        $print = $picked->isNotEmpty() ? $printer->picked($picked, $request->user()) : $printer->fresh($request->user());
        if (! $print) {
            return redirect()->route('packaging.index')->with('error', $picked->isNotEmpty() ? __('These orders have no label to print.') : __('No new label to print.'));
        }

        return view('shipping.labels', $print);
    }

    /**
     * The A4 packing sheet: the orders of one label print (?run=), or, without one, everything now in the
     * packers' list. Same order as the stickers; a label replaced since (the order changed) is flagged.
     */
    public function sheet(Request $request): View
    {
        $run = preg_match('/^\d{10,20}$/', (string) $request->query('run')) ? $request->query('run') : null;
        $pause = app(PackagingPause::class);
        $hide = $pause->canControl($request->user()) ? '' : $pause->visibleSql('o');
        $summary = null;
        if ($request->boolean('today')) {
            // Today's sheet: everything that reached packaging today, plus what still waits from before, oldest first,
            // with today's totals on top. Each order with its items; the ones already packed say so.
            $inShop = OrderStatus::groupIds('packaging');
            $printed = DB::table('shipment_labels as l')->join('orders as o', 'o.id', '=', 'l.order_id')->whereNull('l.voided_at')
                ->where(fn ($w) => $w->where('o.packaging_sent_at', '>=', today())->orWhere('o.status_id', OrderStatus::idFor('ready_for_packaging')))
                ->whereNotIn('o.status_id', OrderStatus::idsFor(['cancelled']))->when($hide !== '', fn ($q) => $q->whereRaw($hide))
                ->orderBy('o.created_at')->orderBy('o.id')->limit(500)->get(['l.order_id', 'l.barcode', 'l.voided_at']);
            $today = DB::table('orders as o')->whereIn('o.id', $printed->pluck('order_id'))->selectRaw(
                'COUNT(*) as total, SUM(CASE WHEN o.packed_at IS NOT NULL THEN 1 ELSE 0 END) as packed, SUM(CASE WHEN o.status_id = ? THEN 1 ELSE 0 END) as to_pack,
                 SUM(CASE WHEN o.status_id IN ('.implode(',', array_map('intval', array_slice($inShop, 1))).') THEN 1 ELSE 0 END) as rider',
                [OrderStatus::idFor('ready_for_packaging')])->first();
            $summary = array_map('intval', (array) $today);
        } elseif ($run) {
            $printed = DB::table('shipment_labels as l')->join('orders as o', 'o.id', '=', 'l.order_id')->where('l.print_run', $run)
                ->when($hide !== '', fn ($q) => $q->whereRaw($hide))->orderBy('l.printed_at')->orderBy('l.id')->get(['l.order_id', 'l.barcode', 'l.voided_at']);
        } else {
            $printed = DB::table('shipment_labels as l')->join('orders as o', 'o.id', '=', 'l.order_id')->whereNull('l.voided_at')
                ->where('o.status_id', OrderStatus::idFor('ready_for_packaging'))->when($hide !== '', fn ($q) => $q->whereRaw($hide))
                ->orderBy('o.created_at')->orderBy('o.id')->limit(200)->get(['l.order_id', 'l.barcode', 'l.voided_at']);
        }
        $orders = Order::whereIn('id', $printed->pluck('order_id'))->with('items:id,order_id,variant_id,name_snapshot,qty,unit', 'items.variant:id,size_qty,size_unit')->get()->keyBy('id');
        $current = DB::table('shipment_labels')->whereIn('order_id', $printed->pluck('order_id'))->whereNull('voided_at')->pluck('barcode', 'order_id');
        $rows = $printed->filter(fn ($l) => isset($orders[$l->order_id]))->map(fn ($l) => (object) [
            'label' => $l->barcode, 'order' => $orders[$l->order_id], 'changed' => $l->voided_at !== null, 'current' => $current[$l->order_id] ?? null,
        ])->values();

        return view('packaging.sheet', ['rows' => $rows, 'summary' => $summary]);
    }

    /** The Today sheet: Packed or Label on, after the yes in its popup. Locked once given. */
    public function mark(Request $request, Order $order, string $mark, PackMarks $marks): RedirectResponse
    {
        $message = $mark === 'packed' ? $marks->packed($order, $request->user()) : $marks->labelOn($order, $request->user());

        return redirect()->to(route('packaging.index', ['show' => 'today']).'#o'.$order->id)->with('success', $message);
    }

    /** A packer asks the owner or a manager to take a tick back. */
    public function undoAsk(Request $request, Order $order, PackMarks $marks): RedirectResponse
    {
        $data = $request->validate(['mark' => ['required', Rule::in(['packed', 'label'])], 'reason' => ['required', 'string', 'min:3', 'max:300']]);
        $marks->ask($order, $data['mark'], $data['reason'], $request->user());

        return redirect()->to(route('packaging.index', ['show' => 'today']).'#o'.$order->id)->with('success', __('Asked. The tick stays until the owner or a manager answers.'));
    }

    /** The owner or a manager answers an undo request. */
    public function undoDecide(Request $request, int $undo, PackMarks $marks): RedirectResponse
    {
        abort_unless($this->canUndo($request->user()), 403);
        $message = $marks->decide($undo, $request->input('decision') === 'approve', $request->user());

        return redirect()->route('packaging.index', ['show' => 'today'])->with('success', $message);
    }

    /** The owner or a manager takes a tick back themselves, with a reason. */
    public function undoNow(Request $request, Order $order, PackMarks $marks): RedirectResponse
    {
        abort_unless($this->canUndo($request->user()), 403);
        $data = $request->validate(['mark' => ['required', Rule::in(['packed', 'label'])], 'reason' => ['required', 'string', 'min:3', 'max:300']]);
        DB::transaction(fn () => $marks->undo($order, $data['mark'], $request->user(), $data['reason']));

        return redirect()->to(route('packaging.index', ['show' => 'today']).'#o'.$order->id)->with('success', __('Taken back on :no.', ['no' => $order->order_no]));
    }

    /** The packer's simple page: packaging work only (Owners and managers keep the full page). */
    private function isSimple(User $user): bool
    {
        return ! $user->isOwner() && ! $user->can('packaging.manage') && ! $user->can('orders.edit') && $user->can('packaging.view');
    }

    /** Done (the simple page): everything in the box and the label on it, one yes. */
    public function markDone(Request $request, Order $order, PackMarks $marks): RedirectResponse
    {
        // A packer's Done needs the label on the box scanned (or typed): it must be this order's label.
        if ($this->isSimple($request->user())) {
            $code = strtoupper(trim((string) $request->input('code')));
            $barcode = DB::table('shipment_labels')->where('order_id', $order->id)->whereNull('voided_at')->orderByDesc('id')->value('barcode');
            if ($code === '' || ! $barcode || $code !== strtoupper($barcode)) {
                throw ValidationException::withMessages(['code' => __('Scan the label on the box: it must be :l.', ['l' => $barcode ?: '-'])]);
            }
        }
        DB::transaction(function () use ($order, $request, $marks) {
            $marks->packed($order, $request->user());
            $marks->labelOn($order->refresh(), $request->user());
        });

        return redirect()->route('packaging.index')->with('success', __(':no done: packed, label on.', ['no' => $order->order_no]));
    }

    private function canUndo(User $user): bool
    {
        return $user->isOwner() || $user->can('packaging.manage');
    }

    /** Print next batch: the oldest orders that fit the batch list (BatchService::nextUp), then its print page. */
    public function nextBatch(Request $request, BatchService $batches): RedirectResponse
    {
        $id = $batches->makeNext($request->user());

        return $id ? redirect()->route('packaging.batch-list', $id) : back()->with('error', __('No new order to print.'));
    }

    /**
     * One batch on the 80 mm receipt printer: what to take from the shelves (by item), then each order with its
     * items to tick. No customer name or phone: the shop goes by the order no. Prints again the same (lost or torn).
     */
    /**
     * One batch, ready to print: its orders, and what the phone draws for the sticker printer (each sticker's parts)
     * and the receipt printer (the list, order by order). Used by the batch page and the print station.
     */
    private function batchPrintData(int $batch): array
    {
        $b = DB::table('batches as b')->leftJoin('users as u', 'u.id', '=', 'b.released_by')->where('b.id', $batch)->first(['b.*', 'u.name as by']);
        abort_unless($b, 404);
        $orders = Order::where('batch_id', $batch)->orderBy('created_at')->orderBy('id')
            ->with('items:id,order_id,variant_id,name_snapshot,qty,unit', 'items.variant:id,shelf_code,size_qty,size_unit')
            ->get(['id', 'order_no', 'ship_thana', 'ship_district', 'active_shipment_id', 'packed_at', 'status_id', 'label_version', 'current_version', 'cod_amount']);
        // An order edited since its label was made never gets the old label again (owner 2026-12-02): the new one is
        // issued here first, the same rule as LabelPrinter::picked, so a reprint, One label or the list all carry it.
        $queue = LabelPrinter::queueStatuses();
        foreach ($orders->filter(fn ($o) => $o->active_shipment_id && in_array($o->status_id, $queue, true) && (int) $o->label_version !== (int) $o->current_version) as $o) {
            app(BookingService::class)->issueLabel($o, $o->active_shipment_id, null, __('Order edited (version :v)', ['v' => $o->current_version]));
        }
        $cn = DB::table('shipments')->whereIn('id', $orders->pluck('active_shipment_id')->filter())->pluck('consignment_id', 'id');
        $day = Carbon::parse($b->created_at)->toDateString();
        $dayNo = DB::table('batches')->whereDate('created_at', $day)->where('id', '<=', $b->id)->count();
        $todayTotal = DB::table('orders')->whereIn('batch_id', DB::table('batches')->whereDate('created_at', $day)->where('id', '<=', $b->id)->pluck('id'))->count();

        $full = DB::table('orders')->whereIn('id', $orders->pluck('id'))->get(['id', 'ship_name', 'ship_address', 'ship_thana', 'ship_district', 'cod_amount'])->keyBy('id');
        $labels = DB::table('shipment_labels')->whereIn('order_id', $orders->pluck('id'))->whereNull('voided_at')->orderBy('id')->get(['order_id', 'barcode', 'cod_on_label', 'order_version'])->keyBy('order_id');
        // Orders whose label was replaced because the order was edited: the reprint list tags them "New label" (owner 2026-12-02).
        $renewed = DB::table('shipment_labels')->whereIn('order_id', $orders->pluck('id'))->whereNotNull('voided_at')->pluck('order_version', 'order_id');
        // No sticker for an order without a live label (taken back or cancelled after the batch was made): its barcode
        // would be the bare order number, which never scans (owner 2026-11-30).
        $stickers = $orders->filter(fn ($o) => isset($labels[$o->id]))->values()->map(function ($o) use ($full, $labels, $cn, $b, $renewed) {
            $f = $full[$o->id];
            $l = $labels[$o->id] ?? null;

            return ['order_no' => $o->order_no, 'barcode' => $l->barcode ?? $o->order_no, 'cn' => $cn[$o->active_shipment_id] ?? '', 'cod' => number_format((float) ($l->cod_on_label ?? $f->cod_amount)),
                'name' => $f->ship_name, 'address' => LabelAddress::of($f), 'batch' => $b->batch_no,
                'bars' => Code128::widths($l->barcode ?? $o->order_no),
                'renewed' => isset($renewed[$o->id]) && (int) $renewed[$o->id] < (int) $l->order_version];
        })->values();

        $at = Carbon::parse($b->released_at ?? $b->created_at);
        $pieces = $orders->sum(fn ($o) => $o->items->count());
        $sizeOf = fn ($it) => ($s = Units::itemSize($it)) && ! str_contains(mb_strtolower(str_replace(' ', '', $it->name_snapshot)), mb_strtolower(str_replace(' ', '', $s))) ? ' '.$s : '';
        $receipt = [
            'batch' => $b->batch_no, 'lines' => $pieces + $orders->count(),
            'head' => [$at->format('d M Y · g:i A').' · '.($b->by ?? '-'),
                trans_choice(':count order|:count orders', $orders->count(), ['count' => $orders->count()]).' · '.trans_choice(':count item|:count items', $pieces, ['count' => $pieces]).' · '.__('Batch :n of the day', ['n' => $dayNo]),
                __('Today so far: :n orders', ['n' => $todayTotal])],
            'orders' => $orders->map(fn ($o) => ['no' => $o->order_no, 'area' => collect([$o->ship_thana, BdDistricts::name($o->ship_district)])->filter()->unique()->join(', ') ?: '-',
                'cn' => $cn[$o->active_shipment_id] ?? '', 'items' => $o->items->map(fn ($it) => ['name' => $it->name_snapshot.$sizeOf($it), 'qty' => Units::qty($it->qty, $it->unit)])->values()])->values(),
            'foot' => $b->batch_no.' · '.__('printed :t', ['t' => now()->format('d M, g:i A')]),
        ];

        return compact('b', 'orders', 'cn', 'dayNo', 'todayTotal', 'stickers', 'receipt');
    }

    public function batchList(int $batch): View
    {
        $d = $this->batchPrintData($batch);

        return view('packaging.batch-list', [
            'stickers' => $d['stickers'], 'receipt' => $d['receipt'], 'store' => (string) settings('store.label_name'),
            'batch' => $d['b'], 'orders' => $d['orders'], 'cn' => $d['cn'], 'dayNo' => $d['dayNo'], 'todayTotal' => $d['todayTotal'],
        ]);
    }

    /**
     * The print station: one page open all day on the shop's Android phone, printers connected once.
     * Print next batch makes the batch and prints it here, without leaving the page (a new page drops the printers).
     */
    /**
     * Which day's batches the print station lists (owner 2026-12-01): Today or Yesterday for everyone, any other day
     * only for the packaging managers (and the owner). A packer asking for another day gets today.
     */
    private function stationDay(Request $request): Carbon
    {
        $user = $request->user();
        $asked = (string) $request->query('day', '');
        $day = match (true) {
            $asked === 'yesterday' => today()->subDay(),
            (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $asked) && strtotime($asked) !== false => Carbon::parse($asked)->startOfDay(),
            default => today(),
        };
        $mayLookBack = $user->isOwner() || $user->can('packaging.manage');

        return ($day->gt(today()) || (! $mayLookBack && $day->lt(today()->subDay()))) ? today() : $day;
    }

    /** The print station is for the packers (who print) and the packaging managers (who look back and reprint). */
    private function stationAccess(Request $request): bool
    {
        $u = $request->user();
        abort_unless($u->isOwner() || $u->can('packaging.create') || $u->can('packaging.manage'), 403);

        // May make a new batch: the packers, and the managers too, who can do on this page all the owner can (owner 2026-12-01).
        return $u->isOwner() || $u->can('packaging.create') || $u->can('packaging.manage');
    }

    /** May this person reprint from this batch? Packers: today's and yesterday's; managers: any. */
    private function mayReprintBatch(Request $request, int $batchId): bool
    {
        $user = $request->user();

        return $user->isOwner() || $user->can('packaging.manage')
            || DB::table('batches')->where('id', $batchId)->where('created_at', '>=', today()->subDay())->exists();
    }

    public function printStation(Request $request): View
    {
        $mayMake = $this->stationAccess($request);
        $user = $request->user();
        $day = $this->stationDay($request);

        return view('packaging.print-station', [
            // Ticked on the packer page: printed as one batch with one tap here.
            'selected' => DB::table('orders')->whereIn('id', array_slice(array_filter(array_map('intval', explode(',', (string) $request->query('orders')))), 0, 300) ?: [0])
                ->whereNull('batch_id')->orderBy('id')->pluck('order_no', 'id'),
            'store' => (string) settings('store.label_name'),
            'next' => app(BatchService::class)->nextUp($user),
            'day' => $day, 'mayLookBack' => $user->isOwner() || $user->can('packaging.manage'), 'mayMake' => $mayMake,
            'recent' => DB::table('batches')->whereBetween('created_at', [$day->copy()->startOfDay(), $day->copy()->endOfDay()])->orderByDesc('id')->limit(60)->get(['id', 'batch_no', 'released_at',
                DB::raw('(SELECT COUNT(*) FROM orders o WHERE o.batch_id = batches.id) as orders'),
                // Still to hand over (packing or packed): 0 = the whole batch went to the rider, shown grey.
                DB::raw('(SELECT COUNT(*) FROM orders o WHERE o.batch_id = batches.id AND o.status_id IN ('.(implode(',', array_map('intval', OrderStatus::idsFor(['ready_for_packaging', 'packed', 'ready_for_pickup']))) ?: '0').')) as left_n')]),
        ]);
    }

    /** The print station's Print next batch (or Print again): the batch's print data as JSON. */
    public function stationBatch(Request $request, BatchService $batches): JsonResponse
    {
        // A batch to print again, the orders ticked on the packer page (Print selected), or the next batch in turn.
        $mayMake = $this->stationAccess($request);
        // A new batch is the packers' work; a manager only prints one again.
        abort_unless($mayMake || $request->filled('batch'), 403);
        $only = $request->filled('orders') ? array_values(array_filter(array_map('intval', (array) $request->input('orders')))) : null;
        $id = $request->filled('batch') ? (int) $request->input('batch') : $batches->makeNext($request->user(), $only);
        if ($request->filled('batch') && ! $this->mayReprintBatch($request, $id)) {
            return response()->json(['ok' => false, 'message' => __('Only a manager can print a batch older than yesterday.')], 403);
        }
        if (! $id) {
            return response()->json(['ok' => false, 'message' => __('No new order to print.')]);
        }
        $d = $this->batchPrintData($id);

        return response()->json(['ok' => true, 'batch' => $d['b']->batch_no, 'id' => $id, 'stickers' => $d['stickers'], 'receipt' => $d['receipt'],
            'printed' => route('packaging.batch-printed', $id), 'next' => count($batches->nextUp($request->user())['ids'])]);
    }

    /**
     * Reprint one label (torn while putting it on): by its label no, its order no, or the order no's last digits.
     * The same label no comes out again, so Done's scan and Handover still match. Only orders printed in a batch.
     */
    public function stationLabel(Request $request): JsonResponse
    {
        $this->stationAccess($request);
        $code = strtoupper(preg_replace('/\s+/', '', (string) $request->input('code')));
        if ($code === '') {
            return response()->json(['ok' => false, 'message' => __('Type or scan the order or label no.')]);
        }
        $q = DB::table('orders as o')->join('shipment_labels as l', fn ($j) => $j->on('l.order_id', '=', 'o.id')->whereNull('l.voided_at'))
            ->whereNotNull('o.batch_id')->where('o.updated_at', '>=', now()->subDays(14));
        $digits = ltrim(preg_replace('/\D/', '', $code), '0');
        // An old label no (the order was edited since) still finds its order: what comes out is the order's current label.
        $found = (clone $q)->where(fn ($w) => $w->where('l.barcode', $code)->orWhere('o.order_no', $code)
            ->orWhereExists(fn ($x) => $x->selectRaw('1')->from('shipment_labels as ol')->whereColumn('ol.order_id', 'o.id')->where('ol.barcode', $code)))
            ->get(['o.id', 'o.order_no', 'o.batch_id']);
        if ($found->isEmpty() && $digits !== '') {
            $found = (clone $q)->where('o.order_no', 'like', '%'.$digits)->orderByDesc('o.id')->limit(6)->get(['o.id', 'o.order_no', 'o.batch_id']);
        }
        $found = $found->unique('id')->values();
        if ($found->isEmpty()) {
            return response()->json(['ok' => false, 'message' => __('No printed order found for :c.', ['c' => $code])]);
        }
        if ($found->count() > 1) {
            return response()->json(['ok' => false, 'choices' => $found->pluck('order_no'), 'message' => __('More than one: pick the order.')]);
        }
        $o = $found->first();
        $sticker = collect($this->batchPrintData((int) $o->batch_id)['stickers'])->firstWhere('order_no', $o->order_no);

        return response()->json(['ok' => true, 'sticker' => $sticker]);
    }

    /** The stickers of a batch were printed straight from the phone: their labels count as printed (Ongoing shows Done). */
    public function batchPrinted(int $batch, Request $request): JsonResponse
    {
        $ids = DB::table('orders')->where('batch_id', $batch)->pluck('id');
        $run = now()->format('ymdHis').substr((string) $request->user()->id, -4);
        $n = DB::table('shipment_labels')->whereIn('order_id', $ids)->whereNull('voided_at')->whereNull('printed_at')
            ->update(['printed_at' => now(), 'printed_by' => $request->user()->id, 'print_run' => $run, 'updated_at' => now()]);

        return response()->json(['ok' => true, 'marked' => $n]);
    }

    // ── Batches (older flow, kept for bulk pick lists; not in the menu) ──

    public function release(Request $request, BatchService $batches): RedirectResponse
    {
        $id = $batches->release(null, $request->user());

        return $id ? redirect()->route('packaging.batch', $id)->with('success', __('Batch released and sent to the shop.')) : back()->with('error', __('No booked order is waiting.'));
    }

    public function batch(int $batch, BatchService $batches): View
    {
        $row = DB::table('batches')->find($batch);
        abort_unless($row, 404);

        return view('packaging.batch', [
            'batch' => $row,
            'lines' => $batches->pickList($batch),
            'orders' => Order::where('batch_id', $batch)->orderBy('created_at')->orderBy('id')->with('items:id,order_id,variant_id,name_snapshot,qty,unit', 'items.variant:id,product_id,size_qty,size_unit', 'items.variant.product:id,image_url')
                ->get(['id', 'order_no', 'status_id', 'stock_issue_flag', 'packed_version', 'current_version', 'edited_after_pack', 'is_duplicate_flag', 'duplicate_of_no', 'duplicate_items', 'duplicate_address']),
            'statuses' => OrderStatus::map(),
        ]);
    }

    public function picked(int $batch, Request $request, BatchService $batches): RedirectResponse
    {
        $batches->markPicked($batch, $request->user());

        return back()->with('success', __('Marked as picked.'));
    }

    public function done(int $batch, Request $request, BatchService $batches): RedirectResponse
    {
        $n = $batches->done($batch, $request->user());

        return back()->with('success', trans_choice(':count parcel moved to the pickup shelf.|:count parcels moved to the pickup shelf.', $n, ['count' => $n]));
    }

    public function report(Request $request, StockIssueService $issues): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'variant_id' => ['required', 'integer', Rule::exists('product_variants', 'id')],
            'order_id' => ['nullable', 'integer'],
            'batch_id' => ['nullable', 'integer'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $issues->report((int) $data['variant_id'], $data['order_id'] ?? null, $data['batch_id'] ?? null, $request->user(), $data['note'] ?? null);

        return $request->expectsJson() ? response()->json(['ok' => true]) : back()->with('success', __('Reported to Admin.'));
    }

    public function issues(): View
    {
        return view('packaging.issues', [
            'reports' => DB::table('stock_issue_reports as r')->join('product_variants as v', 'v.id', '=', 'r.variant_id')
                ->join('products as p', 'p.id', '=', 'v.product_id')->leftJoin('users as u', 'u.id', '=', 'r.reported_by')
                ->leftJoin('users as ap', 'ap.id', '=', 'r.approved_by')
                ->leftJoin('orders as o', 'o.id', '=', 'r.order_id')
                ->where('r.status', 'open')->orderBy('r.id')
                ->get(['r.*', 'p.name as product', 'p.image_url', 'v.name as variant', 'v.sku', 'v.shelf_code', 'u.name as reporter', 'ap.name as approver', 'o.order_no',
                    // A custom line is named by what the order asked for ("Dates · 3 kg (custom)"), never its listed size (owner 2026-12-04).
                    DB::raw('(SELECT i.custom_unit FROM order_items i WHERE i.order_id = r.order_id AND i.variant_id = r.variant_id AND i.custom_unit IS NOT NULL LIMIT 1) as custom_unit'),
                    DB::raw('(SELECT i.custom_qty FROM order_items i WHERE i.order_id = r.order_id AND i.variant_id = r.variant_id AND i.custom_unit IS NOT NULL LIMIT 1) as custom_qty')])
                ->map(function ($r) {
                    $r->ask = $r->custom_unit ? Units::customLabel($r->custom_qty, $r->custom_unit).' ('.__('custom').')' : null;

                    return $r;
                })
                // One card per item: every order it was missing from is named on it (one decision answers them all).
                ->groupBy('variant_id')->map(function ($rows) {
                    $first = clone $rows->first();
                    $asks = $rows->pluck('ask')->unique();
                    $only = $asks->count() === 1 ? $asks->first() : null;
                    $first->title = $first->product.($only ? ' · '.$only : ($asks->filter()->isEmpty() && ($size = Units::sizeToShow($first->product, $first->variant)) !== null ? ' · '.$size : ''));
                    // Orders asking different amounts: each order says its own.
                    $first->order_no = $rows->map(fn ($r) => $r->order_no ? $r->order_no.(! $only && $r->ask ? ' ('.$r->ask.')' : '') : null)->filter()->unique()->join(', ') ?: null;
                    $first->reporter = $rows->pluck('reporter')->filter()->unique()->join(', ') ?: null;
                    $first->note = $rows->pluck('note')->filter()->unique()->join(' · ') ?: null;
                    // Out of stock needs two yeses (owner 2026-12-06): the first one, if given.
                    $yes = $rows->firstWhere('approved_by', '!=', null);
                    $first->approved_by = $yes?->approved_by;
                    $first->approver = $yes?->approver;
                    $first->asked = $rows->contains(fn ($r) => ! $r->order_id && ! $r->batch_id);

                    return $first;
                })->values(),
        ]);
    }

    public function resolve(int $report, Request $request, StockIssueService $issues): RedirectResponse
    {
        abort_unless($request->user()->can('products.availability'), 403);
        $data = $request->validate(['decision' => ['required', Rule::in(['out_of_stock', 'backorder', 'dismiss'])], 'expected_restock_date' => ['nullable', 'date']]);
        // Out of stock is a yes of two, only from an Owner or Manager (owner 2026-12-06).
        if ($data['decision'] === 'out_of_stock' && ! StockIssueService::approves($request->user())) {
            return back()->with('error', __('Only an owner or manager can approve Out of stock. Two of them are needed.'));
        }
        $result = $issues->resolve($report, $data['decision'], $request->user(), $data['expected_restock_date'] ?? null);

        return back()->with($result === 'same' ? 'error' : 'success', match ($result) {
            'first' => __('Your yes is saved. One more manager must approve before it goes out of stock; until then it still sells.'),
            'same' => __('You already approved: another manager must approve.'),
            'out', 'already' => __('Out of stock now, here and on the website.'),
            default => __('Decided.'),
        });
    }
}
