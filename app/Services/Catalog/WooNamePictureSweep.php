<?php

namespace App\Services\Catalog;

use App\Models\ProductVariant;
use App\Services\Catalog\Store\WooApi;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Website -> here, for the name and the pictures only (owner 2026-11-30): while products are still kept on the
 * website, a product renamed there or given a new picture shows the same here; price and stock are never taken
 * (those go from here to the website). The website's "Product updated" webhook uses applyOne() the moment a product
 * is saved there; sync() is the by-hand catch-up (website:names-pictures), reading only (GET).
 * A product not linked to the website (no external_id) is never touched.
 * One more thing follows, once: a product that came in as the website's unfinished draft gets its category and
 * becomes Active when the website publishes it (WooApiImporter::finishArrival).
 * And every category the website shows the product in is kept (WooApiImporter::keepCategories, owner 2027-01-01),
 * so each category's list here has what the website's has.
 */
class WooNamePictureSweep
{
    /** 100 a page, at most this many pages a run. */
    private const MAX_PAGES = 30;

    /** --dry: count only, write nothing. */
    private bool $dry = false;

    /** @var list<string> the renames of the last run, old => new, for the command to show */
    public array $renames = [];

    public function __construct(private WooApi $api, private WooApiImporter $importer) {}

    /**
     * @param  ?int  $hours  changed in the last hours; null = every product (the first catch-up)
     * @param  bool  $dry  count what would change, write nothing
     * @return array{checked: int, renamed: int, pictures: int, finished: int, categories: int, busy: bool, error: ?string}
     */
    public function sync(?int $hours = 2, bool $dry = false): array
    {
        $this->dry = $dry;
        $this->renames = [];
        $result = ['checked' => 0, 'renamed' => 0, 'pictures' => 0, 'finished' => 0, 'categories' => 0, 'busy' => false, 'error' => null];
        if (! $this->api->configured()) {
            return ['error' => 'Website API keys are not set.'] + $result;
        }
        $lock = Cache::lock('woo:name-picture:running', 300);
        if (! $lock->get()) {
            return ['busy' => true] + $result;
        }
        try {
            $query = ['per_page' => 100, 'status' => 'any', 'orderby' => 'id', 'order' => 'asc', '_fields' => 'id,name,images,status,categories']
                + ($hours ? ['modified_after' => now()->subHours($hours)->utc()->format('Y-m-d\TH:i:s')] : []);
            for ($page = 1; $page <= self::MAX_PAGES; $page++) {
                $rows = $this->api->get('products', $query + ['page' => $page])->json() ?: [];
                $this->apply($rows, $result);
                if (count($rows) < 100) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            $result['error'] = $e->getMessage();
        } finally {
            $lock->release();
        }

        return $result;
    }

    /** One product as the website sent it (its webhook): the name and pictures only. @return bool it is a product known here */
    public function applyOne(array $product): bool
    {
        $result = ['checked' => 0, 'renamed' => 0, 'pictures' => 0, 'finished' => 0, 'categories' => 0];
        $this->dry = false;
        $this->apply([$product], $result);

        return $result['checked'] > 0;
    }

    /** One page: the linked products in one query, a write only for what differs. */
    private function apply(array $rows, array &$result): void
    {
        $rows = collect($rows)->filter(fn ($r) => isset($r['id']))->keyBy(fn ($r) => (string) $r['id']);
        if ($rows->isEmpty()) {
            return;
        }
        $linked = DB::table('products')->whereIn('external_id', $rows->keys())->whereNull('deleted_at')->get(['id', 'external_id', 'name', 'image_url', 'gallery', 'status', 'category_id']);
        $have = DB::table('product_categories')->whereIn('product_id', $linked->pluck('id'))->get()->groupBy('product_id')->map(fn ($g) => $g->pluck('category_id')->all());
        foreach ($linked as $p) {
            $result['checked']++;
            $web = $rows[(string) $p->external_id];
            // Came in as the website's unfinished draft and is published there now: its category comes, it is Active here.
            if ($p->status === 'draft' && $p->category_id === null && ($web['status'] ?? '') === 'publish') {
                $result['finished'] += $this->dry || $this->importer->finishArrival((int) $p->id, $web) ? 1 : 0;
            }
            // Every category the website shows it in: a write only when the list differs.
            if (! empty($web['categories']) && is_array($web['categories']) && $this->importer->keepCategories((int) $p->id, $web['categories'], $have[$p->id] ?? [], $this->dry)) {
                $result['categories']++;
            }
            $name = trim(html_entity_decode((string) ($web['name'] ?? ''), ENT_QUOTES | ENT_HTML5));
            $images = array_values(array_filter(array_map(fn ($i) => $i['src'] ?? null, $web['images'] ?? [])));
            $set = [];
            if ($name !== '' && $name !== $p->name) {
                $set['name'] = mb_substr($name, 0, 255);
                $result['renamed']++;
                $this->renames[] = $p->name.' => '.$set['name'];
            }
            // No picture on the website: the one here is kept.
            if ($images && ($images[0] !== $p->image_url || array_slice($images, 1) !== (json_decode((string) $p->gallery, true) ?: []))) {
                $set['image_url'] = $images[0];
                $set['gallery'] = array_slice($images, 1) ? json_encode(array_slice($images, 1)) : null;
                $result['pictures']++;
            }
            if (! $set || $this->dry) {
                continue;
            }
            DB::table('products')->where('id', $p->id)->update($set + ['updated_at' => now()]);
            if (isset($set['name'])) { // the search finds a product by its name: each size's search text follows
                foreach (ProductVariant::where('product_id', $p->id)->get(['id', 'name', 'sku', 'barcode']) as $v) {
                    DB::table('product_variants')->where('id', $v->id)->update(['search_text' => ProductVariant::searchTextFor($set['name'], $v->name, $v->sku, $v->barcode)]);
                }
            }
        }
    }
}
