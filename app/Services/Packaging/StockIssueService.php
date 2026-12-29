<?php

namespace App\Services\Packaging;

use App\Models\Order;
use App\Models\User;
use App\Services\Catalog\ProductService;
use App\Services\NotificationService;
use App\Services\Orders\AvailabilityEffects;
use App\Services\Orders\OrderService;
use App\Support\Units;
use Illuminate\Support\Facades\DB;

/**
 * Packer says "item not found on the shelf": a report to Admin only. The
 * order is flagged and skipped in packaging; Admin decides Out of stock /
 * Pre-order (orders then move to Hold automatically) or dismisses it.
 *
 * Out of stock needs two people (owner 2026-12-06): anyone else only asks (an open report with no order), and two
 * different managers (products.stock_out) must say yes before the item goes out here and on the website (askOut).
 * The owner alone is enough. The first yes waits on the item's open reports (approved_by). In stock and Pre-order
 * stay one tap.
 */
class StockIssueService
{
    public function __construct(private NotificationService $notifications, private OrderService $orders, private ProductService $products) {}

    public function report(int $variantId, ?int $orderId, ?int $batchId, ?User $by, ?string $note = null): int
    {
        // Already asked about this item and not decided yet: one ask to the managers is enough (this order still joins it).
        $asked = DB::table('stock_issue_reports')->where('variant_id', $variantId)->where('status', 'open')->exists();
        $id = DB::table('stock_issue_reports')->insertGetId([
            'order_id' => $orderId, 'batch_id' => $batchId, 'variant_id' => $variantId, 'reported_by' => $by?->id,
            'note' => $note, 'status' => 'open', 'created_at' => now(),
        ]);

        $orderIds = $orderId ? [$orderId] : ($batchId
            ? DB::table('orders as o')->join('order_items as i', 'i.order_id', '=', 'o.id')->where('o.batch_id', $batchId)->where('i.variant_id', $variantId)->pluck('o.id')->all()
            : []);
        DB::table('orders')->whereIn('id', $orderIds)->update(['stock_issue_flag' => true]);
        foreach (Order::whereIn('id', $orderIds)->get() as $order) {
            $this->orders->note($order, 'system', __('Packer could not find an item. Skipped in packaging until Admin decides.'), $by);
        }

        if ($asked) {
            return $id;
        }
        $row = DB::table('product_variants as v')->join('products as p', 'p.id', '=', 'v.product_id')->where('v.id', $variantId)
            ->first(['p.name as product', 'v.name as variant']);
        $name = $row ? Units::itemName($row->product, $row->variant) : null;
        $label = $name ?? '#'.$variantId;
        $this->notifications->send('stock_issue_reported', $orderId || $batchId ? __('Item not found: :i', ['i' => $label]) : __('Stock out request: :i', ['i' => $label]),
            trim(($by ? __('Reported by :n', ['n' => $by->name]) : '').' '.($note ?? '')), [
                'link' => route('packaging.issues'), 'subject' => ['stock_issue', $id], 'priority' => 'urgent',
            ]);

        return $id;
    }

    /** @param string $decision out_of_stock | backorder | dismiss */
    /** @return string the askOut result for Out of stock; in | pre otherwise */
    public function resolve(int $reportId, string $decision, User $by, ?string $expectedDate = null): string
    {
        $report = DB::table('stock_issue_reports')->where('id', $reportId)->where('status', 'open')->first();
        abort_unless($report, 404);

        if ($decision === 'out_of_stock') {
            return $this->approve((int) $report->variant_id, $by, $expectedDate, null);
        }

        DB::transaction(function () use ($report, $decision, $by, $expectedDate) {
            if ($decision !== 'dismiss') {
                $this->products->setAvailability([$report->variant_id], $decision, $by->id, $expectedDate, __('From packer report'));
            }
            $this->close((int) $report->variant_id, $decision === 'backorder' ? 'marked_pre_order' : 'dismissed', $by);
            // "In stock" (owner 2026-12-04): the item is there, so it is the same as stock coming in. Marked in stock if
            // anyone had it out, and the orders held for it go back on their own (packer-held ones to packing).
            if ($decision === 'dismiss') {
                $this->products->setAvailability([$report->variant_id], 'in_stock', $by->id, null, __('From packer report: it is there'));
                app(AvailabilityEffects::class)->release((int) $report->variant_id);
            }
        });

        return $decision === 'dismiss' ? 'in' : 'pre';
    }

    /** Who may say yes to Out of stock: Owner and Manager (products.stock_out); two of them are needed. */
    public static function approves(?User $user): bool
    {
        return (bool) $user?->can('products.stock_out');
    }

    /**
     * Someone wants this item out of stock. Not an approver (or the shelf count, $by null): an ask only, the item still
     * sells. An approver: the first yes, or the second (from someone else), which marks it out.
     *
     * @return string asked | first | same | out | already
     */
    public function askOut(int $variantId, ?User $by, ?string $note = null, ?string $expectedDate = null): string
    {
        if (DB::table('product_variants')->where('id', $variantId)->value('availability_status') === 'out_of_stock') {
            return 'already';
        }
        if (! self::approves($by)) {
            $this->report($variantId, null, null, $by, $note);

            return 'asked';
        }

        return $this->approve($variantId, $by, $expectedDate, $note);
    }

    /** One yes. The item's row is locked, so two people saying yes at the same moment are counted one after the other. */
    private function approve(int $variantId, User $by, ?string $expectedDate, ?string $note): string
    {
        abort_unless(self::approves($by), 403);

        [$result, $first, $name] = DB::transaction(function () use ($variantId, $by, $expectedDate, $note) {
            $status = DB::table('product_variants')->where('id', $variantId)->lockForUpdate()->value('availability_status');
            if ($status === 'out_of_stock') {
                $this->close($variantId, 'marked_out_of_stock', $by);

                return ['already', null, null];
            }
            $first = DB::table('stock_issue_reports')->where('variant_id', $variantId)->where('status', 'open')->whereNotNull('approved_by')
                ->first(['approved_by', 'approved_restock_date']);
            // The owner needs nobody's yes (owner 2026-12-06): one tap marks it out.
            if ($by->isOwner()) {
                $this->products->setAvailability([$variantId], 'out_of_stock', $by->id, $expectedDate ?: $first?->approved_restock_date, $note);
                $this->close($variantId, 'marked_out_of_stock', $by);

                return ['out', null, null];
            }
            if ($first && (int) $first->approved_by === $by->id) {
                return ['same', null, null];
            }
            if (! $first) {
                if (! DB::table('stock_issue_reports')->where('variant_id', $variantId)->where('status', 'open')->exists()) {
                    DB::table('stock_issue_reports')->insert(['variant_id' => $variantId, 'reported_by' => $by->id, 'note' => $note, 'status' => 'open', 'created_at' => now()]);
                }
                DB::table('stock_issue_reports')->where('variant_id', $variantId)->where('status', 'open')
                    ->update(['approved_by' => $by->id, 'approved_at' => now(), 'approved_restock_date' => $expectedDate]);

                return ['first', null, $this->name($variantId)];
            }
            $firstName = DB::table('users')->where('id', $first->approved_by)->value('name');
            $this->products->setAvailability([$variantId], 'out_of_stock', $by->id, $expectedDate ?: $first->approved_restock_date,
                __('Approved by :a and :b', ['a' => $firstName ?? '-', 'b' => $by->name]));
            $this->close($variantId, 'marked_out_of_stock', $by);

            return ['out', $firstName, null];
        });

        if ($result === 'first') {
            // The other approvers: one more yes is needed. Only them, whatever the alert rules say.
            $others = User::where('is_active', true)->where('id', '!=', $by->id)->get()->filter(fn ($u) => self::approves($u))->pluck('id')->all();
            $this->notifications->send('stock_issue_reported', __('Stock out: 1 of 2 approved: :i', ['i' => $name]), __('Approved by :n. One more yes is needed.', ['n' => $by->name]), [
                'user_ids' => $others, 'only' => true, 'link' => route('packaging.issues'), 'priority' => 'urgent',
                'subject' => ['stock_out_approval', $variantId],
            ]);
        }

        return $result;
    }

    /** Every open ask about this item is answered by the one decision (two packers may have told it); flags and alerts follow. */
    private function close(int $variantId, string $status, User $by): void
    {
        $ids = DB::table('stock_issue_reports')->where('variant_id', $variantId)->where('status', 'open')->pluck('id');
        if ($ids->isEmpty()) {
            return;
        }
        $askers = DB::table('stock_issue_reports')->whereIn('id', $ids)->whereNull('order_id')->whereNull('batch_id')->pluck('reported_by')->filter()->unique();
        DB::table('stock_issue_reports')->whereIn('id', $ids)->update(['status' => $status, 'resolved_by' => $by->id, 'resolved_at' => now()]);

        // Flag stays only while another open report still covers the order.
        $orderIds = DB::table('orders')->where('stock_issue_flag', true)
            ->whereIn('id', DB::table('order_items')->select('order_id')->where('variant_id', $variantId))->pluck('id');
        foreach ($orderIds as $orderId) {
            $stillOpen = DB::table('stock_issue_reports as r')->join('order_items as i', 'i.variant_id', '=', 'r.variant_id')
                ->where('i.order_id', $orderId)->where('r.status', 'open')->exists();
            if (! $stillOpen) {
                DB::table('orders')->where('id', $orderId)->update(['stock_issue_flag' => false]);
            }
        }
        foreach ($ids as $id) {
            $this->notifications->markActed('stock_issue', $id);
        }
        $this->notifications->markActed('stock_out_approval', $variantId);

        // A plain ask that was turned down (the item is there): the people who asked hear it. Out of stock tells everyone already.
        $askers = $askers->reject(fn ($id) => (int) $id === $by->id)->values()->all();
        if ($status === 'dismissed' && $askers) {
            $this->notifications->send('stock_issue_reported', __('Stock out request not approved: :i', ['i' => $this->name($variantId)]), __('Kept in stock by :n.', ['n' => $by->name]), [
                'user_ids' => $askers, 'only' => true, 'priority' => 'normal',
            ]);
        }
        $this->settleReminder();
    }

    /**
     * Stock came in, or someone set the item in stock or pre-order: its open plain asks (no order) and any first yes
     * are over. Asks about an order stay, they hold that order until a manager decides.
     */
    public function cancelAsks(array $variantIds, User|int|null $by): void
    {
        $byId = $by instanceof User ? $by->id : $by;
        $rows = DB::table('stock_issue_reports')->whereIn('variant_id', $variantIds)->where('status', 'open')->get(['id', 'variant_id', 'order_id', 'batch_id']);
        if ($rows->isEmpty()) {
            return;
        }
        $plain = $rows->filter(fn ($r) => ! $r->order_id && ! $r->batch_id)->pluck('id');
        DB::table('stock_issue_reports')->whereIn('id', $plain)->update(['status' => 'dismissed', 'resolved_by' => $byId, 'resolved_at' => now()]);
        DB::table('stock_issue_reports')->whereIn('id', $rows->pluck('id'))->where('status', 'open')->update(['approved_by' => null, 'approved_at' => null, 'approved_restock_date' => null]);
        foreach ($plain as $id) {
            $this->notifications->markActed('stock_issue', $id);
        }
        foreach ($rows->pluck('variant_id')->unique() as $variantId) {
            $this->notifications->markActed('stock_out_approval', $variantId);
        }
        $this->settleReminder();
    }

    /**
     * The asker takes the ask back (owner 2026-12-29): the item came in again, or it was asked by mistake. Only their
     * own plain asks (no order), only while still open. The item was selling all along, so nothing else changes. A yes
     * a manager already gave stays if someone else's ask is still open for the item; otherwise that manager is told.
     *
     * @return int how many items had an ask taken back
     */
    public function withdraw(array $variantIds, User $by): int
    {
        $told = [];
        $done = DB::transaction(function () use ($variantIds, $by, &$told) {
            // The item's row is locked, as for a yes: a manager's second yes and this are counted one after the other.
            $locked = DB::table('product_variants')->whereIn('id', $variantIds)->lockForUpdate()->pluck('id')->all();
            $rows = DB::table('stock_issue_reports')->whereIn('variant_id', $locked)->where('status', 'open')
                ->whereNull('order_id')->whereNull('batch_id')->where('reported_by', $by->id)
                ->get(['id', 'variant_id', 'approved_by', 'approved_at', 'approved_restock_date']);
            if ($rows->isEmpty()) {
                return 0;
            }
            DB::table('stock_issue_reports')->whereIn('id', $rows->pluck('id'))->update(['status' => 'withdrawn', 'resolved_by' => $by->id, 'resolved_at' => now()]);
            foreach ($rows as $row) {
                $this->notifications->markActed('stock_issue', (int) $row->id);
            }
            foreach ($rows->groupBy('variant_id') as $variantId => $mine) {
                $yes = $mine->firstWhere('approved_by', '!=', null);
                $left = DB::table('stock_issue_reports')->where('variant_id', $variantId)->where('status', 'open');
                if ((clone $left)->exists()) {
                    // Someone else still asks for it: the first yes stays on their ask.
                    if ($yes && ! (clone $left)->whereNotNull('approved_by')->exists()) {
                        (clone $left)->update(['approved_by' => $yes->approved_by, 'approved_at' => $yes->approved_at, 'approved_restock_date' => $yes->approved_restock_date]);
                    }

                    continue;
                }
                $this->notifications->markActed('stock_out_approval', (int) $variantId);
                if ($yes && (int) $yes->approved_by !== $by->id) {
                    $told[(int) $variantId] = (int) $yes->approved_by;
                }
            }

            return $rows->pluck('variant_id')->unique()->count();
        });
        foreach ($told as $variantId => $managerId) {
            $this->notifications->send('stock_issue_reported', __('Stock out request cancelled: :i', ['i' => $this->name($variantId)]),
                __('Cancelled by :n: it stays in stock. Your yes is no longer needed.', ['n' => $by->name]), ['user_ids' => [$managerId], 'only' => true, 'priority' => 'normal']);
        }
        $this->settleReminder();

        return $done;
    }

    /**
     * Once a day (owner 2026-12-29): everyone who can approve Out of stock hears about the requests still waiting, so
     * none sits for days with one yes. A manager whose yes is already on an item is not asked about that item again.
     * Yesterday's reminder is closed first, so one reminder is open per person, with today's list.
     *
     * @return int people reminded
     */
    public function remind(): int
    {
        $this->notifications->markActed('stock_out_waiting', 0);
        $byItem = DB::table('stock_issue_reports')->where('status', 'open')->orderBy('id')->get(['variant_id', 'approved_by'])->groupBy('variant_id');
        if ($byItem->isEmpty()) {
            return 0;
        }
        $names = [];
        $told = 0;
        foreach (User::where('is_active', true)->get()->filter(fn ($u) => self::approves($u)) as $user) {
            $waiting = $byItem->reject(fn ($rows) => $rows->contains(fn ($r) => (int) $r->approved_by === $user->id))->keys();
            if ($waiting->isEmpty()) {
                continue;
            }
            $n = $waiting->count();
            $list = $waiting->take(5)->map(fn ($id) => $names[$id] ??= $this->name((int) $id))->implode(', ');
            $told += $this->notifications->send('stock_issue_reported', trans_choice('Stock out request waiting: :count item|Stock out requests waiting: :count items', $n, ['count' => $n]),
                $list.($n > 5 ? ' '.__('and :n more', ['n' => $n - 5]) : '').'. '.__('Approve it, or mark In stock if it is on the shelf.'), [
                    'user_ids' => [$user->id], 'only' => true, 'link' => route('packaging.issues'), 'priority' => 'urgent', 'subject' => ['stock_out_waiting', 0],
                ]);
        }

        return $told;
    }

    /** Nothing waits any more: the daily reminder stops being highlighted. */
    private function settleReminder(): void
    {
        if (! DB::table('stock_issue_reports')->where('status', 'open')->exists()) {
            $this->notifications->markActed('stock_out_waiting', 0);
        }
    }

    private function name(int $variantId): string
    {
        $row = DB::table('product_variants as v')->join('products as p', 'p.id', '=', 'v.product_id')->where('v.id', $variantId)->first(['p.name as product', 'v.name as variant']);

        return $row ? Units::itemName($row->product, $row->variant) : '#'.$variantId;
    }
}
