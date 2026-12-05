<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProductRequest;
use App\Models\Category;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Catalog\ProductService;
use App\Support\Lists\ListState;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class ProductController extends Controller
{
    public function __construct(private ProductService $products) {}

    public function index(Request $request): View
    {
        $list = ListState::from($request, ['name', 'updated_at'], [
            'category' => 'int',
            'status' => ['active', 'draft', 'archived'],
            'availability' => array_keys(ProductVariant::AVAILABILITY),
        ]);
        $onlineId = $this->onlineListId();
        $q = mb_strtolower($list->search);

        // COUNT + SELECT + variants + their online price = 4 queries.
        $products = Product::query()
            ->select(['id', 'category_id', 'name', 'status', 'image_url', 'updated_at'])
            ->with([
                'category:id,name',
                'variants' => fn ($v) => $v->select(['id', 'product_id', 'name', 'sku', 'availability_status', 'is_active']),
                'variants.prices' => fn ($p) => $p->where('price_list_id', $onlineId)->select(['variant_id', 'price_list_id', 'regular_price', 'sale_price', 'sale_starts_at', 'sale_ends_at']),
            ])
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w->whereIn('id', \App\Support\ProductSearch::apply(ProductVariant::query()->select('product_id'), $q)))) // names, descriptions, words that mean the same
            ->when($list->filter('category'), fn ($query, $id) => $query->where('category_id', $id))
            ->when($list->filter('status'), fn ($query, $s) => $query->where('status', $s))
            ->when($list->filter('availability'), fn ($query, $a) => $query->whereIn('id', ProductVariant::query()->select('product_id')->where('availability_status', $a)))
            // Searching with the default order: best match first (ProductSearch::rank), then by name.
            ->when($q !== '' && $list->sort === 'name' && $list->dir === 'asc', fn ($query) => $query->orderByRaw(...\App\Support\ProductSearch::rank($q, 'products.name')))
            ->tap(fn ($query) => $list->applySort($query))
            ->paginate($list->perPage)
            ->withQueryString();

        // Quick edit (tap a product): how many open orders hold each variant, one query for the page; only for who can change stock.
        $openOrders = $request->user()->can('products.availability') && $products->isNotEmpty()
            ? DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->whereIn('order_items.variant_id', $products->getCollection()->flatMap(fn ($p) => $p->variants)->pluck('id'))
                ->join('order_statuses', 'order_statuses.id', '=', 'orders.status_id')->whereIn('order_statuses.system_key', \App\Services\Orders\AvailabilityEffects::OPEN)
                ->groupBy('order_items.variant_id')->selectRaw('order_items.variant_id, COUNT(DISTINCT orders.id) as n')->pluck('n', 'variant_id')
            : collect();

        return view('products.index', [
            'products' => $products,
            'openOrders' => $openOrders,
            'list' => $list,
            'categoryOptions' => Category::orderBy('name')->pluck('name', 'id')->all(),
        ]);
    }

    public function create(): View
    {
        return view('products.create', $this->formData(new Product(['status' => 'active', 'base_unit' => 'pcs'])));
    }

    public function store(ProductRequest $request): RedirectResponse
    {
        $product = $this->products->save(new Product, $request->validated(), $request->validated('variants'), $request->user()->id);

        return redirect()->route('products.edit', $product)->with('success', __('Product ":name" created.', ['name' => $product->name]));
    }

    public function edit(Product $product, Request $request): View
    {
        $history = DB::table('price_history as h')
            ->join('product_variants as v', 'v.id', '=', 'h.variant_id')
            ->leftJoin('price_lists as l', 'l.id', '=', 'h.price_list_id')
            ->leftJoin('users as u', 'u.id', '=', 'h.user_id')
            ->where('v.product_id', $product->id)
            ->when(! $request->user()->canSeeField('cost_price'), fn ($q) => $q->where('h.field', '!=', 'cost'))
            ->orderByDesc('h.id')->limit(30)
            ->get(['h.field', 'h.old_value', 'h.new_value', 'h.source', 'h.created_at', 'v.name as variant', 'l.name as list', 'u.name as user']);

        return view('products.edit', $this->formData($product) + ['history' => $history]);
    }

    public function update(ProductRequest $request, Product $product): RedirectResponse
    {
        // A variant removed in the form that is still on the website is refused, with the reason (WebsiteLinkGuard).
        $kept = collect($request->validated('variants'))->pluck('id')->filter()->map(fn ($id) => (int) $id);
        $removed = $product->variants()->pluck('id')->diff($kept);
        if ($reasons = app(\App\Services\Catalog\WebsiteLinkGuard::class)->blockers($removed)) {
            return back()->withInput()->withErrors(['variants' => $reasons]);
        }
        $this->products->save($product, $request->validated(), $request->validated('variants'), $request->user()->id);

        return back()->with('success', __('Product ":name" saved.', ['name' => $product->name]));
    }

    public function destroy(Product $product): RedirectResponse
    {
        if ($reasons = app(\App\Services\Catalog\WebsiteLinkGuard::class)->blockers($product->variants()->pluck('id'))) {
            return back()->withErrors(['variants' => $reasons]);
        }
        DB::transaction(function () use ($product) {
            $product->variants()->get()->each->delete();
            $product->delete();
        });

        return redirect()->route('products.index')->with('success', __('Product ":name" deleted.', ['name' => $product->name]));
    }

    /**
     * Quick search for order entry: at most 20 variants, one query.
     * Matches product name, variant name, SKU or barcode.
     */
    public function search(Request $request): JsonResponse
    {
        $q = mb_strtolower(trim((string) $request->query('q', '')));
        $onlineId = $this->onlineListId();

        $rows = DB::table('product_variants as v')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->leftJoin('variant_prices as vp', fn ($j) => $j->on('vp.variant_id', '=', 'v.id')->where('vp.price_list_id', $onlineId))
            ->whereNull('v.deleted_at')->whereNull('p.deleted_at')->where('v.is_active', true)->where('p.status', '!=', 'archived')
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => \App\Support\ProductSearch::apply($w, $q, 'v.search_text', 'v.product_id')->orWhere('v.barcode', $q)))
            // What was typed, in the name, first; a match found only through a word that means the same, or in the description, after.
            ->orderByRaw('CASE WHEN v.sku = ? OR v.barcode = ? THEN 0 ELSE 1 END', [$q, $q])
            ->when($q !== '', fn ($query) => $query->orderByRaw(...\App\Support\ProductSearch::rank($q, 'p.name')))
            ->orderBy('p.name')
            ->limit(20)
            ->get(['v.id', 'v.sku', 'v.name as variant', 'v.unit', 'v.weight_g', 'v.size_qty', 'v.size_unit', 'p.packs', 'v.availability_status', 'p.name as product', 'p.image_url', 'vp.regular_price', 'vp.sale_price', 'vp.sale_starts_at', 'vp.sale_ends_at']);

        return response()->json($rows->map(fn ($r) => [
            'value' => $r->id,
            'label' => $r->product.($r->variant !== 'Default' ? ' · '.$r->variant : ''),
            'image' => $r->image_url ?: null,
            'sub' => collect([
                $r->sku,
                $r->sale_price !== null ? '৳'.number_format((float) $r->sale_price, 2) : ($r->regular_price !== null ? '৳'.number_format((float) $r->regular_price, 2) : null),
                $r->availability_status !== 'in_stock' ? strtoupper(__(ProductVariant::AVAILABILITY[$r->availability_status])) : null,
            ])->filter()->join(' · '),
            'sellable' => $r->availability_status !== 'out_of_stock',
            'availability' => $r->availability_status,
            'price' => $r->regular_price === null ? null : (float) (new \App\Models\VariantPrice((array) $r))->effective(),
            'unit' => $r->unit,
            'weight_g' => (int) $r->weight_g,
            // For a custom size on the order form: the item's size and what a box, bag... of the product holds.
            'size_qty' => $r->size_qty !== null ? (float) $r->size_qty : null,
            'size_unit' => $r->size_unit,
            'packs' => (object) (json_decode((string) $r->packs, true) ?: []),
        ]));
    }

    private function formData(Product $product): array
    {
        $lists = PriceList::where('is_active', true)->orderBy('sort_order')->get(['id', 'system_key', 'name']);
        $variants = $product->exists
            ? $product->variants()->with('prices')->get()->map(fn (ProductVariant $v) => [
                'id' => $v->id, 'name' => $v->name, 'sku' => $v->sku, 'barcode' => $v->barcode, 'shelf_code' => $v->shelf_code, 'unit' => $v->unit,
                'pack_qty' => (float) $v->pack_qty, 'weight_g' => $v->weight_g, 'cost_price' => $v->cost_price,
                'stock_of_id' => $v->stock_of_variant_id, 'stock_units' => $v->stock_units !== null ? (float) $v->stock_units : '',
                'size_qty' => $v->size_qty !== null ? (float) $v->size_qty : '', 'size_unit' => $v->size_unit === 'pc' ? 'none' : ($v->size_unit ?? ''),
                'is_active' => $v->is_active, 'availability' => $v->availabilityLabel(), 'status' => $v->availability_status,
                'prices' => $lists->mapWithKeys(fn ($l) => [$l->system_key => [
                    'regular' => optional($v->prices->firstWhere('price_list_id', $l->id))->regular_price,
                    'sale' => optional($v->prices->firstWhere('price_list_id', $l->id))->sale_price,
                ]])->all(),
            ])->all()
            : [];

        return [
            'product' => $product,
            'variants' => $variants,
            'websiteLinks' => \App\Services\Catalog\WebsiteLinkGuard::labels(collect($variants)->pluck('id')),
            'priceLists' => $lists,
            'categoryOptions' => Category::where('is_active', true)->orderBy('name')->pluck('name', 'id')->all(),
        ];
    }

    private function onlineListId(): ?int
    {
        return DB::table('price_lists')->where('system_key', PriceList::ONLINE)->value('id');
    }
}
