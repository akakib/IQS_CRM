<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\PriceList;
use App\Models\ProductVariant;
use App\Services\Catalog\StockService;
use App\Services\Packaging\StockIssueService;
use App\Support\Lists\ListState;
use App\Support\ProductSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Stock count: how many of each variant are on the shelf. Type the number you
 * counted; from then on packing takes away and returns bring back. Each
 * variant's changes are listed with who, when and why.
 */
class StockController extends Controller
{
    public function index(Request $request): View
    {
        $list = ListState::from($request, ['name', 'stock_qty', 'stock_counted_at'], ['show' => ['all', 'out', 'in', 'not_counted', 'low']], 'asc');
        // A packer (packaging, no order work: the same people who get the packer's bottom bar), or anyone who may not
        // change stock: the simple page, Out of stock first, then In stock, look only.
        $u = $request->user();
        $simple = ! $u->isOwner() && (($u->can('packaging.view') && ! $u->can('orders.edit')) || ! $u->can('products.availability'));
        $show = $list->filter('show') ?? ($simple ? 'out' : 'all');
        if ($simple && ! in_array($show, ['out', 'in'], true)) {
            $show = 'out';
        }
        $q = mb_strtolower($list->search);
        // Category (owner 2026-12-07, the packer's page): the one picked stays for next time; All categories forgets it.
        $category = null;
        $categories = [];
        if ($simple) {
            if ($request->has('category')) {
                $picked = (int) $request->query('category');
                $picked > 0 ? $request->session()->put('stock.category', $picked) : $request->session()->forget('stock.category');
            }
            $category = $request->session()->get('stock.category');
            // Only the main categories, as on the website menu (owner 2026-12-21); a main one brings its sub-categories' products.
            $categories = Category::where('is_active', true)->whereNull('parent_id')->orderBy('name')->pluck('name', 'id')->all();
            if ($category && ! isset($categories[$category])) {
                $request->session()->forget('stock.category'); // stopped or gone since
                $category = null;
            }
        }
        // A category with sub-categories brings their products too.
        $catIds = [];
        if ($category) {
            $catIds = $next = [(int) $category];
            for ($depth = 0; $next && $depth < 5; $depth++) {
                $next = Category::whereIn('parent_id', $next)->whereNotIn('id', $catIds)->pluck('id')->all();
                $catIds = array_merge($catIds, $next);
            }
        }
        // Its main category, or any other category the website shows it in (owner 2027-01-01): the list matches the website's.
        $inCategory = fn ($w) => $w->when($catIds, fn ($x) => $x->whereHas('product', fn ($p) => $p->where(fn ($c) => $c->whereIn('category_id', $catIds)
            ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('product_categories')->whereColumn('product_categories.product_id', 'products.id')->whereIn('product_categories.category_id', $catIds)))));

        $variants = ProductVariant::query()
            ->select(['id', 'product_id', 'sku', 'name', 'shelf_code', 'availability_status', 'stock_qty', 'stock_counted_at', 'stock_of_variant_id', 'stock_units'])
            ->with('product:id,name,image_url')
            ->when($show === 'not_counted', fn ($w) => $w->whereNull('stock_qty'))
            ->when($show === 'low', fn ($w) => $w->where('stock_qty', '>', 0)->where('stock_qty', '<=', 5))
            // Out of stock: counted to 0 or set by hand (the Stock status page's list, here for everyone who sees stock).
            // Pre-order still takes orders (owner 2026-11-29), so it is In stock; on the packer's page it comes first there.
            ->when($show === 'out', fn ($w) => $w->where('availability_status', 'out_of_stock'))
            ->when($show === 'in', fn ($w) => $w->where('availability_status', '<>', 'out_of_stock')->when($simple, fn ($x) => $x->orderByRaw("availability_status = 'backorder' DESC")))
            ->when($q !== '', fn ($w) => ProductSearch::apply($w, $q))
            ->tap($inCategory)
            ->tap(fn ($w) => $list->applySort($w))
            ->paginate($list->perPage)
            ->withQueryString();

        $counts = ProductVariant::query()->selectRaw('COUNT(*) as all_n, SUM(CASE WHEN stock_qty IS NULL THEN 1 ELSE 0 END) as not_counted,
            SUM(CASE WHEN stock_qty > 0 AND stock_qty <= 5 THEN 1 ELSE 0 END) as low, SUM(CASE WHEN availability_status = \'out_of_stock\' THEN 1 ELSE 0 END) as out_n,
            SUM(CASE WHEN availability_status = \'backorder\' THEN 1 ELSE 0 END) as pre_n')->tap($inCategory)->first();

        // The selling price beside each row (owner 2026-11-30): the Online list's, the sale price while a sale runs.
        $onlineId = DB::table('price_lists')->where('system_key', PriceList::ONLINE)->value('id');
        $variants->load(['prices' => fn ($p) => $p->where('price_list_id', $onlineId)->select(['variant_id', 'price_list_id', 'regular_price', 'sale_price', 'sale_starts_at', 'sale_ends_at'])]);

        if ($simple) {
            // Who may change stock taps a row: In stock <-> Out of stock. The product's other sizes come along
            // (one query for the page), so the popup can offer all sizes at once.
            $canChange = $u->can('products.availability');
            $sizes = $canChange ? ProductVariant::query()->whereIn('product_id', $variants->pluck('product_id')->unique())
                ->orderBy('sort_order')->orderBy('id')->get(['id', 'product_id', 'name', 'availability_status'])->groupBy('product_id') : collect();

            // Out of stock: the owner marks it, a manager gives a yes of two, anyone else only asks.
            $approver = $u->isOwner() ? 'owner' : (StockIssueService::approves($u) ? 'manager' : null);

            // My own stock out requests the managers have not decided yet (owner 2026-12-29): shown on the row, and the
            // popup offers to cancel them in place of asking again. One query for the page and its other sizes.
            $myAsks = $canChange ? DB::table('stock_issue_reports')->where('status', 'open')->whereNull('order_id')->whereNull('batch_id')->where('reported_by', $u->id)
                ->whereIn('variant_id', $sizes->flatten(1)->pluck('id')->merge($variants->pluck('id'))->unique()->all())
                ->selectRaw('variant_id, MIN(created_at) as at')->groupBy('variant_id')->pluck('at', 'variant_id')
                ->map(fn ($at) => \Illuminate\Support\Carbon::parse($at)->format('d M, g:i A'))->all() : [];

            return view('products.stock-simple', compact('variants', 'list', 'show', 'counts', 'canChange', 'sizes', 'approver', 'category', 'categories', 'myAsks'));
        }

        $last = app(StockService::class)->lastChanges($variants->pluck('id')->all());
        // A size made of another size (a full box of 42): how many of it the other size's count makes. One query, none when the page has no such size.
        $bases = ($baseIds = $variants->pluck('stock_of_variant_id')->filter()->unique())->isEmpty() ? collect()
            : ProductVariant::whereIn('id', $baseIds)->get(['id', 'name', 'stock_qty'])->keyBy('id');

        return view('products.stock', compact('variants', 'list', 'show', 'counts', 'last', 'bases'));
    }

    /** The number counted on the shelf. */
    public function count(Request $request, int $variant, StockService $stock): JsonResponse
    {
        $data = $request->validate(['qty' => ['required', 'numeric', 'min:0', 'max:1000000'], 'note' => ['nullable', 'string', 'max:255']]);
        $stock->count($variant, (float) $data['qty'], $request->user(), $data['note'] ?? null);

        $status = DB::table('product_variants')->where('id', $variant)->value('availability_status');

        return response()->json(['qty' => round((float) $data['qty'], 3) + 0, 'counted' => now()->format('d M, g:i A'), 'status' => $status,
            // Under one left asks for Out of stock; two managers must approve it (owner 2026-12-06), so say why it still sells.
            'message' => $data['qty'] < 1 && $status !== 'out_of_stock' ? __('Stock out request sent. It stays in stock and still sells until two managers approve.') : null]);
    }

    /** The asker cancels their own stock out request before the managers decide: the item came in again, or it was a mistake. */
    public function cancelRequest(Request $request, StockIssueService $issues): JsonResponse
    {
        $data = $request->validate(['ids' => ['required', 'array', 'max:100'], 'ids.*' => ['integer']]);
        $n = $issues->withdraw($data['ids'], $request->user());
        if (! $n) {
            return response()->json(['message' => __('Nothing to cancel: the managers already decided this request, or it was not yours. Reload the page.')], 422);
        }
        $message = trans_choice('Stock out request cancelled for :count item. It stays in stock.|Stock out request cancelled for :count items. They stay in stock.', $n, ['count' => $n]);
        session()->flash('success', $message); // the page reloads: the message waits for it

        return response()->json(['message' => $message]);
    }

    /** The last changes of one variant. */
    public function history(int $variant, StockService $stock): JsonResponse
    {
        return response()->json(['rows' => array_map(fn ($r) => ['when' => $r['at']->format('d M, g:i A')] + Arr::except($r, 'at'), $stock->history($variant))]);
    }
}
