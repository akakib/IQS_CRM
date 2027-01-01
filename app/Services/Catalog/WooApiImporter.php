<?php

namespace App\Services\Catalog;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Catalog\Store\WooApi;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Pulls products straight from the website through its REST API, page by
 * page, and hands each one to the same import as the CSV (so a product
 * looks the same whichever way it came). Also applies a single product from
 * a product webhook. The website is the master: what it says replaces what
 * is here (names, prices, stock status, images, SEO); unit, pack size,
 * barcode and cost price stay as set in IQS.
 */
class WooApiImporter
{
    private const PER_PAGE = 50;

    private const MAX_ERRORS = 200;

    private ?array $categoryPaths = null;

    /** The website's category tree was read in this request (not taken from the 12 hour copy). */
    private bool $treeRead = false;

    /** @var array<string, ?int> website category path => the category here that stands for it (per request) */
    private array $keptPaths = [];

    private ?string $weightUnit = null;

    public function __construct(private WooApi $api, private WooCsvImporter $importer, private ProductService $products) {}

    /** A new pull: one import row that step() fills. @return int import id */
    public function start(?int $userId): int
    {
        return DB::table('product_imports')->insertGetId([
            'user_id' => $userId, 'source' => 'api', 'file_name' => __('Website API'), 'path' => '', 'status' => 'pending',
            'rows_total' => $this->api->productCount(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Fetch and import the next page of products (and the variations of each variable one). */
    public function step(int $importId): object
    {
        $import = DB::table('product_imports')->where('id', $importId)->first();
        if (! $import || in_array($import->status, ['done', 'failed'], true)) {
            return $import;
        }
        $counts = ['created' => 0, 'updated' => 0, 'skipped' => 0];
        $errors = $import->errors ? json_decode($import->errors, true) : [];
        $page = (int) $import->cursor + 1;

        try {
            $products = $this->api->get('products', ['per_page' => self::PER_PAGE, 'page' => $page, 'status' => 'any', 'orderby' => 'id', 'order' => 'asc'])->json() ?: [];
        } catch (Throwable $e) {
            DB::table('product_imports')->where('id', $importId)->update(['status' => 'failed', 'errors' => json_encode(array_merge($errors, [$e->getMessage()])), 'updated_at' => now()]);

            return DB::table('product_imports')->where('id', $importId)->first();
        }

        foreach ($products as $p) {
            foreach ($this->rowsFor($p) as $row) {
                try {
                    $counts[DB::transaction(fn () => $this->importer->importRow($row, $import->user_id))]++;
                } catch (Throwable $e) {
                    $counts['skipped']++;
                    if (count($errors) < self::MAX_ERRORS) {
                        $errors[] = ($row['SKU'] ?: $row['Name'] ?? '?').': '.$e->getMessage();
                    }
                }
            }
            if (! empty($p['id']) && ! empty($p['categories']) && ($id = Product::where('external_id', (string) $p['id'])->value('id'))) {
                $this->keepCategories((int) $id, $p['categories']);
            }
        }

        $finished = count($products) < self::PER_PAGE;
        DB::table('product_imports')->where('id', $importId)->update([
            'status' => $finished ? 'done' : 'running', 'cursor' => $page,
            'rows_done' => $import->rows_done + count($products),
            'created_count' => $import->created_count + $counts['created'],
            'updated_count' => $import->updated_count + $counts['updated'],
            'skipped_count' => $import->skipped_count + $counts['skipped'],
            'errors' => json_encode($errors), 'finished_at' => $finished ? now() : null, 'updated_at' => now(),
        ]);

        return DB::table('product_imports')->where('id', $importId)->first();
    }

    /**
     * One product as the website sent it in a webhook (created / updated).
     * Variable: its variations are fetched through the API when keys are saved.
     */
    public function applyProduct(array $p, ?int $userId = null): string
    {
        $result = 'skipped';
        foreach ($this->rowsFor($p) as $row) {
            $r = DB::transaction(fn () => $this->importer->importRow($row, $userId));
            $result = $result === 'skipped' ? $r : $result;
        }
        if (! empty($p['id']) && ! empty($p['categories']) && ($id = Product::where('external_id', (string) $p['id'])->value('id'))) {
            $this->keepCategories((int) $id, $p['categories']);
        }

        return $result;
    }

    /**
     * Every category the website shows a product in (owner 2027-01-01): a product is in several there, and the one
     * category kept here hid it from the other categories' lists (Special Dry Fruits showed 15 of its 28).
     * `products.category_id` stays the main one, so reports count a product once; these rows are the website's own
     * list, replaced whenever the website sends the product again. Nothing listed by the website: what is here stays.
     * No category is made for this list: a website category that is not here counts as its nearest parent that is
     * ("Oil > Olive Oil" as "Oil"), and one with no parent here is left out, so no list nobody asked for appears.
     *
     * @param  ?list<int>  $have  the rows here now, when the caller read them for a whole page
     * @return bool the list changed (on a dry count: would change)
     */
    public function keepCategories(int $productId, array $categories, ?array $have = null, bool $dry = false): bool
    {
        $ids = [];
        foreach ($categories as $c) {
            $path = is_array($c) ? $this->pathOf($c) : '';
            if ($path === '') {
                continue;
            }
            if (! array_key_exists($path, $this->keptPaths)) {
                $this->keptPaths[$path] = $this->importer->category($path, false);
            }
            if ($this->keptPaths[$path]) {
                $ids[] = (int) $this->keptPaths[$path];
            }
        }
        $ids = array_values(array_unique($ids));
        sort($ids);
        $have = array_map('intval', $have ?? DB::table('product_categories')->where('product_id', $productId)->pluck('category_id')->all());
        sort($have);
        if (! $ids || $ids === $have) {
            return false;
        }
        if (! $dry) {
            DB::transaction(function () use ($productId, $ids) {
                DB::table('product_categories')->where('product_id', $productId)->delete();
                DB::table('product_categories')->insert(array_map(fn ($id) => ['product_id' => $productId, 'category_id' => $id], $ids));
            });
        }

        return true;
    }

    /**
     * A size (variation) the website sent on its own. One already here is left alone (its price and stock are kept
     * here); a new size of a product known here comes in, so an order with it is not refused; a size of a product
     * not here yet brings the whole product.
     */
    public function applyNewVariation(array $v, ?int $userId = null): string
    {
        $parentId = (string) ($v['parent_id'] ?? '');
        if ($parentId === '' || $parentId === '0' || empty($v['id'])) {
            return 'skipped';
        }
        $known = DB::table('channel_product_links')->where('channel', 'woocommerce')->where('external_variant_id', (string) $v['id'])->value('variant_id');
        if ($known) {
            return $this->fillKnownSize((int) $known, $v, $userId);
        }
        if (Product::where('external_id', $parentId)->exists()) {
            return DB::transaction(fn () => $this->importer->importRow($this->row($v, 'variation', $parentId, (int) ($v['menu_order'] ?? 0)), $userId));
        }
        if (! $this->api->configured()) {
            return 'skipped';
        }

        return $this->applyProduct($this->api->get("products/{$parentId}")->json() ?: [], $userId);
    }

    /**
     * A size already here, saved again on the website (owner 2026-12-06): the website makes a new size empty first
     * and fills in its weight and price a moment later, so the size came in named after the product and with no
     * price. Its name follows the website's size words ("500g"); a price is taken only while none is set here
     * (a price set here stays, it goes from here to the website). Stock is never taken.
     */
    private function fillKnownSize(int $variantId, array $v, ?int $userId): string
    {
        $variant = ProductVariant::with('product')->find($variantId);
        if (! $variant || ! $variant->product) {
            return 'skipped';
        }
        $name = collect($v['attributes'] ?? [])->map(fn ($a) => trim((string) ($a['option'] ?? '')))->filter()->take(5)->join(' / ');
        $online = DB::table('price_lists')->where('system_key', 'online')->value('id');
        $noPrice = $online && ! DB::table('variant_prices')->where('variant_id', $variant->id)->where('price_list_id', $online)->exists();
        $price = (string) ($v['regular_price'] ?? '');
        $rename = $name !== '' && $name !== $variant->name;
        $addPrice = $noPrice && is_numeric($price) && (float) $price > 0;
        if (! $rename && ! $addPrice) {
            return 'skipped';
        }

        DB::transaction(fn () => $this->products->saveVariant($variant->product, $variant, [
            'sku' => $variant->sku, 'barcode' => $variant->barcode, 'name' => $rename ? $name : $variant->name,
            'unit' => $variant->unit, 'pack_qty' => $variant->pack_qty, 'weight_g' => $variant->weight_g,
            'is_active' => $variant->is_active, 'sort_order' => $variant->sort_order,
            'prices' => $addPrice ? ['online' => ['regular' => $price, 'sale' => (string) ($v['sale_price'] ?? '')]] : [],
        ], $userId, 'import', queueSync: false));

        return 'updated';
    }

    /**
     * A product saved on the website lists the sizes it has now (owner 2026-12-06): a size here linked to it that the
     * website no longer has is turned off (not deleted: its orders and reports stay). Only a variable product with its
     * sizes listed counts: while a size is being made the website still sends the product as simple, or as variable
     * with no sizes, so those change nothing. @return int sizes turned off
     */
    public function hideGoneSizes(array $p): int
    {
        if (empty($p['id']) || ($p['type'] ?? '') !== 'variable' || empty($p['variations']) || ! is_array($p['variations'])) {
            return 0;
        }
        $keep = array_map('strval', (array) $p['variations']);
        $gone = DB::table('channel_product_links')->where('channel', 'woocommerce')->where('external_product_id', (string) $p['id'])
            ->get(['variant_id', 'external_variant_id'])
            ->filter(fn ($l) => $l->external_variant_id === null || ! in_array((string) $l->external_variant_id, $keep, true))
            ->pluck('variant_id');

        return $gone->isEmpty() ? 0 : ProductVariant::whereIn('id', $gone)->where('is_active', true)->update(['is_active' => false]);
    }

    /** Deleted on the website: put in the trash here (it comes back by itself if the website sends it again). */
    public function removeProduct(string $externalId): bool
    {
        $product = Product::where('external_id', $externalId)->first();
        if (! $product) {
            return false;
        }
        $product->variants()->update(['is_active' => false]);
        $product->delete();

        return true;
    }

    /**
     * The product (and its variations) as rows with the CSV export's column
     * names, so the one importer serves both ways in.
     *
     * @return list<array<string, string>>
     */
    private function rowsFor(array $p): array
    {
        $type = (string) ($p['type'] ?? 'simple');
        $rows = [$this->row($p, $type, null)];
        if ($type === 'variable' && ! empty($p['id'])) {
            $variations = [];
            if ($this->api->configured()) {
                try {
                    $variations = $this->api->get("products/{$p['id']}/variations", ['per_page' => 100, 'status' => 'any'])->json() ?: [];
                } catch (Throwable) {
                    $variations = [];
                }
            }
            foreach ($variations as $i => $v) {
                $rows[] = $this->row($v, 'variation', (string) $p['id'], $i);
            }
        }

        return $rows;
    }

    private function row(array $p, string $type, ?string $parentId, int $position = 0): array
    {
        $status = (string) ($p['status'] ?? 'publish');
        $images = array_values(array_filter(array_map(fn ($i) => $i['src'] ?? null, $p['images'] ?? (isset($p['image']['src']) ? [$p['image']] : []))));
        $row = [
            'ID' => (string) ($p['id'] ?? ''),
            'Type' => $type,
            'SKU' => (string) ($p['sku'] ?? ''),
            'Name' => (string) ($p['name'] ?? ''),
            'Published' => $status === 'publish' ? '1' : ($status === 'trash' ? '-1' : '0'),
            'Regular price' => (string) ($p['regular_price'] ?? ''),
            'Sale price' => (string) ($p['sale_price'] ?? ''),
            'Categories' => $this->categoryPath($p['categories'] ?? []),
            'Images' => implode(',', $images),
            'Short description' => (string) ($p['short_description'] ?? ''),
            'Description' => (string) ($p['description'] ?? ''),
            'Tags' => implode(',', array_map(fn ($t) => $t['name'] ?? '', $p['tags'] ?? [])),
            'Weight (kg)' => $this->weightKg($p['weight'] ?? ''),
            'In stock?' => match ((string) ($p['stock_status'] ?? 'instock')) {
                'outofstock' => '0', 'onbackorder' => 'backorder', default => '1'
            },
            'Parent' => $parentId ? 'id:'.$parentId : '',
            'Position' => (string) ($p['menu_order'] ?? $position),
        ];
        foreach (($p['attributes'] ?? []) as $i => $a) {
            if ($i < 5) {
                $row['Attribute '.($i + 1).' value(s)'] = (string) ($a['option'] ?? implode(', ', $a['options'] ?? []));
            }
        }
        foreach (($p['meta_data'] ?? []) as $m) {
            if (isset($m['key']) && is_scalar($m['value'] ?? null)) {
                $row['Meta: '.$m['key']] = (string) $m['value'];
            }
        }

        return $row;
    }

    /**
     * A product that came in while the website was still writing it (owner 2026-12-31): the website saves a new product
     * as a draft with no category a moment before it is published, that first save made it here, and what followed
     * brought only its name and pictures. Now that the website shows it, its category comes and it is Active here.
     * Only one still a draft with no category: a category or a status set here by hand is never changed.
     */
    public function finishArrival(int $productId, array $p): bool
    {
        $product = Product::where('id', $productId)->where('status', 'draft')->whereNull('category_id')->first();
        if (! $product || ($p['status'] ?? '') !== 'publish') {
            return false;
        }
        $product->forceFill(['status' => 'active', 'category_id' => $this->importer->category($this->categoryPath($p['categories'] ?? []))])->save();

        return true;
    }

    /** "Dry Fruits > Dates" for the product's first category (its main one here). */
    private function categoryPath(array $categories): string
    {
        return is_array($categories[0] ?? null) ? $this->pathOf($categories[0]) : '';
    }

    /** "Dry Fruits > Dates" for one of the website's categories; with no tree, the category name alone. */
    private function pathOf(array $category): string
    {
        $id = (int) ($category['id'] ?? 0);
        $this->categoryPaths ??= $this->treePaths();
        if ($id && ! isset($this->categoryPaths[$id]) && ! $this->treeRead) { // made on the website since the tree was read
            $this->categoryPaths = $this->treePaths(true);
        }

        return $this->categoryPaths[$id] ?? html_entity_decode((string) ($category['name'] ?? ''));
    }

    /**
     * The website's category tree as id => "Dry Fruits > Dates". Kept 12 hours: the website sends a product webhook
     * for every save (a stock or price change from here too), and none of those should ask the website for its tree.
     *
     * @return array<int, string>
     */
    private function treePaths(bool $again = false): array
    {
        $kept = $again ? null : Cache::get('woo:category-paths');
        if (is_array($kept)) {
            return $kept;
        }
        $this->treeRead = true;
        if (! $this->api->configured()) {
            return [];
        }
        try {
            $all = collect();
            for ($page = 1; $page <= 5; $page++) {
                $rows = $this->api->get('products/categories', ['per_page' => 100, 'page' => $page])->json() ?: [];
                $all = $all->concat($rows);
                if (count($rows) < 100) {
                    break;
                }
            }
            $all = $all->keyBy('id');
            $paths = [];
            foreach ($all as $id => $c) {
                $path = [];
                for ($cur = $c, $guard = 0; $cur && $guard < 6; $cur = $all[$cur['parent'] ?? 0] ?? null, $guard++) {
                    array_unshift($path, html_entity_decode((string) $cur['name']));
                }
                $paths[(int) $id] = implode(' > ', $path);
            }
            Cache::put('woo:category-paths', $paths, now()->addHours(12));

            return $paths;
        } catch (Throwable) {
            return []; // no tree: the category name alone
        }
    }

    private function weightKg(string|int|float $weight): string
    {
        if ($weight === '' || ! is_numeric($weight)) {
            return '';
        }
        if ($this->weightUnit === null) {
            try {
                $this->weightUnit = $this->api->configured() ? (string) ($this->api->get('settings/products/woocommerce_weight_unit')->json('value') ?? 'kg') : 'kg';
            } catch (Throwable) {
                $this->weightUnit = 'kg';
            }
        }

        return (string) match ($this->weightUnit) {
            'g' => $weight / 1000, 'lbs' => $weight * 0.4536, 'oz' => $weight * 0.02835, default => $weight
        };
    }
}
