<?php

namespace App\Http\Controllers;

use App\Models\OrderStatus;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderStages;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Order activity: the admin's board. Every order still moving, one column
 * per stage, a card per order with who holds it and what they are doing now.
 * Staff do the work in Order management; here the admin watches, opens any
 * order and can hand it to someone else.
 *
 * Queries: one for all column counts, one for New, nobody took (no dates), one per column for its first cards
 * (users joined, no lazy loading), one for the staff filter.
 */
class OrderActivityController extends Controller
{
    private const PER_COLUMN = 20;

    public function index(Request $request): View|Response
    {
        $filters = $this->filters($request);
        $columns = $this->columns();
        $dated = $this->base($filters);
        // New, nobody took: every order still waiting for someone, whatever the dates picked.
        $open = $this->base(['from' => null, 'to' => null] + $filters);
        $base = fn (string $key) => $key === 'waiting' ? $open : $dated;

        // Load more in one column: just its next cards.
        if ($request->filled('column') && isset($columns[$request->query('column')])) {
            $key = $request->query('column');
            $page = max(2, (int) $request->query('page', 2));

            return response()->view('orders.activity._cards', [
                'cards' => $this->cards($base($key), $columns[$key], $page), 'column' => $key, 'statuses' => OrderStatus::map(),
                'more' => $this->countIn($base($key), $columns[$key]) > $page * self::PER_COLUMN, 'page' => $page,
            ]);
        }

        $select = [];
        $bindings = [];
        foreach ($columns as $key => $col) {
            $select[] = "SUM(CASE WHEN {$col['sql']} THEN 1 ELSE 0 END) as n_{$key}";
            $bindings = [...$bindings, ...$col['bind']];
        }
        $counts = collect((array) (clone $dated)->selectRaw(implode(', ', $select), $bindings)->first())
            ->mapWithKeys(fn ($n, $k) => [substr($k, 2) => (int) $n])->all();
        $counts['waiting'] = $this->countIn($open, $columns['waiting']);

        $data = [
            'filters' => $filters,
            'columns' => $columns,
            'counts' => $counts,
            'cards' => collect($columns)->map(fn ($col, $key) => $counts[$key] ? $this->cards($base($key), $col, 1) : collect())->all(),
            'statuses' => OrderStatus::map(),
            'perColumn' => self::PER_COLUMN,
            'staff' => DB::table('users')->where('is_active', true)
                ->whereIn('id', DB::table('order_assignments')->select('user_id')->where('started_at', '>=', now()->subDays(60)))
                ->orderBy('name')->get(['id', 'name', 'photo_path']),
            'refreshedAt' => now(),
        ];

        // An order opened from here comes back here after Cancel, Hold and the like, with the same dates and staff.
        $request->session()->put('orders.activity.url', route('orders.activity', $request->only(['from', 'to', 'staff'])));

        // The 30-second refresh and the Refresh button swap only the board.
        return $request->header('X-Board') ? response()->view('orders.activity._board', $data) : view('orders.activity.index', $data);
    }

    /** @return array{from: ?string, to: ?string, staff: ?string} */
    private function filters(Request $request): array
    {
        $data = $request->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'],
            'staff' => ['nullable', 'regex:/^(none|\d+)$/'],
        ]);
        $hasRange = $request->has('from') || $request->has('to');

        return [
            // Default: the last 30 days (the board is for orders still moving).
            'from' => $hasRange ? ($data['from'] ?? null) : today()->subDays(29)->toDateString(),
            'to' => $hasRange ? ($data['to'] ?? null) : today()->toDateString(),
            'staff' => $data['staff'] ?? null,
        ];
    }

    private function base(array $f)
    {
        return DB::table('orders as o')
            // Only orders still moving appear in a column: a positive list of those statuses lets the
            // (status_id, id) index do the work instead of reading a month of delivered orders.
            ->whereIn('o.status_id', array_values(array_diff(array_keys(OrderStatus::map()), OrderStatus::idsFor(['delivered', 'partial_delivered', 'returned']))))
            ->when($f['from'], fn ($q, $d) => $q->where('o.created_at', '>=', Carbon::parse($d)->startOfDay()))
            ->when($f['to'], fn ($q, $d) => $q->where('o.created_at', '<=', Carbon::parse($d)->endOfDay()))
            ->when($f['staff'] === 'none', fn ($q) => $q->whereNull('o.moderator_id'))
            ->when($f['staff'] && $f['staff'] !== 'none', fn ($q) => $q->where('o.moderator_id', (int) $f['staff']));
    }

    /** Stage columns, left to right (the same rules the export uses). */
    private function columns(): array
    {
        return OrderStages::moving();
    }

    private function countIn($base, array $col): int
    {
        return (clone $base)->whereRaw($col['sql'], $col['bind'])->count();
    }

    private function cards($base, array $col, int $page)
    {
        return (clone $base)->whereRaw($col['sql'], $col['bind'])
            ->leftJoin('users as m', 'm.id', '=', 'o.moderator_id')
            ->leftJoin('users as p', 'p.id', '=', 'o.packer_id')
            ->leftJoin('status_reasons as hr', 'hr.id', '=', 'o.hold_reason_id')
            ->leftJoin('shipments as cs', 'cs.id', '=', 'o.active_shipment_id')
            // Oldest first: what has waited longest is what needs a look. New, nobody took is the other way round
            // (owner 2026-12-06): the order that just came in is on top. Only this board: orders are still given oldest first.
            ->orderByRaw('COALESCE(o.queue_since, o.assigned_at, o.created_at)'.(empty($col['newest_first']) ? '' : ' DESC'))->orderBy('o.id', empty($col['newest_first']) ? 'asc' : 'desc')
            ->forPage($page, self::PER_COLUMN)
            ->get(['o.id', 'o.order_no', 'o.external_ref', 'o.ship_name', 'o.ship_phone', 'o.grand_total', 'o.channel', 'o.status_id', 'o.created_at', 'o.queue_since',
                'o.assigned_at', 'o.action_due_at', 'o.next_call_at', 'o.no_response_count', 'o.booking_state', 'o.booking_error',
                'o.hold_expected_date', 'o.hold_reason_id', 'o.packed_at', 'o.packaging_started_at', 'o.edited_after_pack', 'o.packed_version', 'o.current_version',
                'o.moderator_id', 'm.name as moderator', 'm.photo_path as moderator_photo', 'm.current_break_id as moderator_on_break',
                'p.name as packer', 'p.photo_path as packer_photo', 'hr.label_en as hold_reason', 'cs.courier', 'cs.courier_status',
                DB::raw("EXISTS (SELECT 1 FROM order_amendments ca WHERE ca.order_id = o.id AND ca.courier_action = 'update_cod' AND ca.courier_action_done_at IS NULL) as cod_pending"),
                DB::raw(OrderService::stockIssueSql('o').' AND o.stock_waived_at IS NULL as stock_issue')]);
    }
}
