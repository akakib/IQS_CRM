<?php

namespace App\Http\Controllers;

use App\Models\ProductVariant;
use App\Services\Catalog\ProductService;
use App\Services\Catalog\StockService;
use App\Services\Packaging\StockIssueService;
use App\Support\Lists\ListState;
use App\Support\ProductSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Models\OrderStatus;
use App\Services\Orders\DeskService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * "Stock status" tab: In stock / Pre-order / Out of stock per variant.
 * Only roles with products.availability (Owner/Admin by default) change it.
 */
class AvailabilityController extends Controller
{
    public function index(Request $request): View
    {
        $list = ListState::from($request, ['oos_marked_at', 'expected_restock_date'], [
            'status' => ['out_of_stock', 'backorder', 'in_stock', 'review'],
        ], 'desc');
        $status = $list->filter('status') ?? 'out_of_stock';
        $q = mb_strtolower($list->search);

        $active = fn ($w) => $w->whereHas('product', fn ($p) => $p->where('status', 'active')); // archived products are not stock to watch
        $variants = ProductVariant::query()->tap($active)
            ->select(['id', 'product_id', 'sku', 'name', 'availability_status', 'expected_restock_date', 'preorder_days', 'oos_marked_by', 'oos_marked_at', 'oos_review_at'])
            ->with(['product:id,name,image_url', 'markedBy:id,name'])
            ->when($status === 'review', fn ($w) => $w->where('availability_status', '!=', 'in_stock')->where('oos_review_at', '<=', now()))
            ->when($status !== 'review', fn ($w) => $w->where('availability_status', $status))
            ->when($q !== '', fn ($w) => ProductSearch::apply($w, $q))
            ->tap(fn ($w) => $list->applySort($w))
            ->paginate($list->perPage)
            ->withQueryString();

        $counts = ProductVariant::query()->tap($active)->selectRaw('availability_status, COUNT(*) as n')->groupBy('availability_status')->pluck('n', 'availability_status');
        $reviewDue = ProductVariant::query()->tap($active)->where('availability_status', '!=', 'in_stock')->where('oos_review_at', '<=', now())->count();

        $last = app(StockService::class)->lastChanges($variants->pluck('id')->all());

        return view('products.availability', compact('variants', 'list', 'status', 'counts', 'reviewDue', 'last'));
    }

    public function update(Request $request, ProductService $products): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'max:500'],
            'ids.*' => ['integer'],
            'status' => ['required', Rule::in(array_keys(ProductVariant::AVAILABILITY))],
            'expected_restock_date' => ['nullable', 'date', 'after_or_equal:today'],
            'note' => ['nullable', 'string', 'max:255'],
            'preorder_days' => ['nullable', 'string', 'max:10', ProductVariant::preorderDaysRule()],
        ]);

        $user = $request->user();
        $date = $data['expected_restock_date'] ?? null;

        if ($data['status'] === 'out_of_stock') {
            // Two people (owner 2026-12-06): a packer or moderator only asks; an Owner or Manager gives one yes of two.
            $issues = app(StockIssueService::class);
            $results = array_count_values(array_map(fn ($id) => $issues->askOut((int) $id, $user, $data['note'] ?? null, $date), $data['ids']));
            $message = $this->outMessage($results);
        } else {
            // Pre-orders wait for it (also when its limit filled and it shows Out of stock): In stock here would let them
            // all go at once, more than may have come. The stock goes to them through Stock arrived, which asks how much
            // came (owner 2026-12-20). An item only stock-out orders wait for stays one tap back In stock (packers, owner
            // 2026-12-06): those orders go first come.
            if ($data['status'] === 'in_stock') {
                $waiting = DB::table('orders as o')->join('order_items as i', 'i.order_id', '=', 'o.id')->join('product_variants as v', 'v.id', '=', 'i.variant_id')
                    ->where('o.status_id', OrderStatus::idFor('hold'))->where('o.hold_reason_id', app(DeskService::class)->preorderReasonId())
                    ->whereIn('v.id', $data['ids'])->whereNull('i.stock_arrived_at')->whereIn('v.availability_status', ['backorder', 'out_of_stock'])->distinct()->count('o.id');
                if ($waiting) {
                    throw ValidationException::withMessages(['status' => trans_choice(':count order waits for this item. Use Stock arrived (Order management > Pre-order > pick the item), so the stock goes to the right customers.|:count orders wait for this item. Use Stock arrived (Order management > Pre-order > pick the item), so the stock goes to the right customers.', $waiting, ['count' => $waiting])]);
                }
            }
            $changed = $products->setAvailability($data['ids'], $data['status'], $user->id, $date, $data['note'] ?? null);
            if ($data['status'] === 'in_stock') {
                app(StockIssueService::class)->cancelAsks($data['ids'], $user);
            }
            $message = trans_choice(':count variant updated.|:count variants updated.', $changed, ['count' => $changed]);
            if ($data['status'] === 'backorder') {
                // Delivery days for the website (owner 2026-12-21): set on every picked size, empty = the default (ProductVariant::DEFAULT_PREORDER_DAYS).
                $days = ProductVariant::cleanPreorderDays($data['preorder_days'] ?? null);
                $ids = ProductVariant::whereIn('id', $data['ids'])->where(fn ($w) => $days === null ? $w->whereNotNull('preorder_days') : $w->whereNull('preorder_days')->orWhere('preorder_days', '!=', $days))->pluck('id');
                ProductVariant::whereIn('id', $ids)->update(['preorder_days' => $days]);
                $ids->each(fn ($id) => app(\App\Services\Catalog\ChannelSync::class)->queue($id, ['stock_status']));
                if ($ids->isNotEmpty()) {
                    $message .= ' '.trans_choice('Delivery days set for :count size.|Delivery days set for :count sizes.', $ids->count(), ['count' => $ids->count()]);
                }
            }
        }

        if ($request->expectsJson()) { // the Products quick edit, the product form, the packer's Stock page
            if ($request->boolean('flash')) { // the page reloads: the message waits for it
                session()->flash('success', $message);
            }

            return response()->json(['message' => $message,
                'statuses' => ProductVariant::whereIn('id', $data['ids'])->pluck('availability_status', 'id')]);
        }

        return back()->with('success', $message);
    }

    /** What happened to an Out of stock tap, in words: gone out, one yes of two, or only asked. */
    private function outMessage(array $results): string
    {
        $lines = array_filter([
            ($n = $results['out'] ?? 0) ? trans_choice(':count item is out of stock now, here and on the website.|:count items are out of stock now, here and on the website.', $n, ['count' => $n]) : null,
            ($n = $results['first'] ?? 0) ? trans_choice('Your yes is saved for :count item. One more manager must approve before it goes out of stock; until then it still sells.|Your yes is saved for :count items. One more manager must approve before they go out of stock; until then they still sell.', $n, ['count' => $n]) : null,
            ($n = $results['same'] ?? 0) ? __('You already approved: another manager must approve.') : null,
            ($n = $results['asked'] ?? 0) ? trans_choice('Stock out request sent for :count item. It stays in stock and still sells until two managers approve.|Stock out request sent for :count items. They stay in stock and still sell until two managers approve.', $n, ['count' => $n]) : null,
            ($n = $results['already'] ?? 0) ? trans_choice(':count item was already out of stock.|:count items were already out of stock.', $n, ['count' => $n]) : null,
        ]);

        return implode(' ', $lines);
    }
}
