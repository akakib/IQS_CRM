<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\OrderStatus;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\WebsiteAccount;
use App\Services\Catalog\WooNamePictureSweep;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\OrderConfigSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Website API keys in Settings, a connection check, pulling products through the API, and product webhooks. */
class WebsiteApiTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-secret';

    protected function setUp(): void
    {
        parent::setUp();
        (new CatalogSeeder)->run();
        (new OrderConfigSeeder)->run(); // stock changes release waiting orders: statuses must exist
        OrderStatus::forget();
        config(['store.woocommerce.webhook_secret' => self::SECRET]);
    }

    /** The website's answers: 2 products (a simple one and a variable one with 2 variations), the category tree, the weight unit. */
    private function fakeWebsite(array $overrides = []): void
    {
        $products = [
            ['id' => 101, 'type' => 'simple', 'sku' => 'DATE-500', 'name' => 'Ajwa Dates 500g', 'status' => 'publish', 'regular_price' => '900', 'sale_price' => '850',
                'categories' => [['id' => 5, 'name' => 'Dates']], 'images' => [['src' => 'https://x/img1.jpg'], ['src' => 'https://x/img2.jpg']], 'tags' => [['name' => 'premium']],
                'weight' => '500', 'stock_status' => 'instock', 'short_description' => 'Short', 'description' => 'Long',
                'meta_data' => [['key' => 'rank_math_title', 'value' => 'Ajwa Dates | Shop']]],
            ['id' => 102, 'type' => 'variable', 'sku' => 'NUT', 'name' => 'Mixed Nuts', 'status' => 'publish', 'categories' => [['id' => 7, 'name' => 'Nuts']],
                'images' => [['src' => 'https://x/nuts.jpg']], 'weight' => '', 'stock_status' => 'instock', 'meta_data' => []],
        ];
        $variations = [
            ['id' => 201, 'sku' => 'NUT-250', 'status' => 'publish', 'regular_price' => '450', 'sale_price' => '', 'weight' => '250', 'stock_status' => 'instock', 'menu_order' => 1, 'attributes' => [['name' => 'Size', 'option' => '250g']], 'image' => ['src' => 'https://x/n250.jpg']],
            ['id' => 202, 'sku' => 'NUT-500', 'status' => 'publish', 'regular_price' => '850', 'sale_price' => '', 'weight' => '500', 'stock_status' => 'outofstock', 'menu_order' => 2, 'attributes' => [['name' => 'Size', 'option' => '500g']]],
        ];
        Http::fake(array_merge([
            'shop.test/wp-json/wc/v3/products/102/variations*' => Http::response($variations),
            'shop.test/wp-json/wc/v3/products/categories*' => Http::response([['id' => 1, 'name' => 'Dry Fruits', 'parent' => 0], ['id' => 5, 'name' => 'Dates', 'parent' => 1], ['id' => 7, 'name' => 'Nuts', 'parent' => 1]]),
            'shop.test/wp-json/wc/v3/settings/products/woocommerce_weight_unit' => Http::response(['value' => 'g']),
            'shop.test/wp-json/wc/v3/products*' => Http::response($products, 200, ['X-WP-Total' => '2']),
        ], $overrides));
    }

    public function test_keys_are_saved_encrypted_checked_and_products_are_pulled_and_pulled_again_without_doubles(): void
    {
        $this->actingAs($this->owner());
        $this->post('/settings/website-api', ['name' => 'Shop', 'url' => 'https://shop.test/', 'consumer_key' => 'ck_1234567890abcdef', 'consumer_secret' => 'cs_abcdef1234567890'])->assertSessionHas('success');
        $account = WebsiteAccount::firstOrFail();
        $this->assertSame('https://shop.test', $account->url);
        $this->assertSame('ck_1234567890abcdef', $account->consumer_key);
        $this->assertNotSame('ck_1234567890abcdef', DB::table('website_accounts')->value('consumer_key'));
        $this->get('/settings/integrations')->assertOk()->assertSee('ck_1…cdef')->assertDontSee('ck_1234567890abcdef')->assertDontSee('cs_abcdef');

        $this->fakeWebsite();
        $this->post("/settings/website-api/{$account->id}/check")->assertSessionHas('success', 'Connected. 2 products on the website.');
        Http::assertSent(fn ($r) => str_contains($r->url(), 'shop.test/wp-json/wc/v3/products') && $r->hasHeader('Authorization'));

        // Pull: the import page steps through the pages.
        $this->post('/settings/website-api/pull')->assertRedirect();
        $import = DB::table('product_imports')->where('source', 'api')->first();
        $this->assertSame(2, (int) $import->rows_total);
        $this->post("/products/import/{$import->id}/step")->assertOk()->assertJson(['status' => 'done', 'rows_done' => 2, 'created' => 4, 'skipped' => 0]);

        $dates = Product::where('external_id', '101')->firstOrFail();
        $this->assertSame('Ajwa Dates 500g', $dates->name);
        $this->assertSame('Ajwa Dates | Shop', $dates->seo_title);
        $this->assertSame('https://x/img1.jpg', $dates->image_url);
        $this->assertSame('Dates', $dates->category->name);
        $this->assertSame('Dry Fruits', $dates->category->parent->name); // the tree came from the website
        $v = ProductVariant::where('sku', 'DATE-500')->firstOrFail();
        $this->assertSame(500, $v->weight_g); // website weight unit g

        // The website has another name and picture than here (renamed there, a new photo): the name and pictures follow, and the
        // search finds it by the new name; the price stays as it is here.
        DB::table('variant_prices')->where('variant_id', $v->id)->update(['regular_price' => 999]);
        DB::table('products')->where('id', $dates->id)->update(['name' => 'Old name', 'image_url' => 'https://x/old.jpg', 'gallery' => null]);
        $this->assertSame(['checked' => 2, 'renamed' => 1, 'pictures' => 1, 'finished' => 0, 'categories' => 0, 'busy' => false, 'error' => null], app(WooNamePictureSweep::class)->sync());
        $this->assertSame(['Ajwa Dates 500g', 'https://x/img1.jpg', ['https://x/img2.jpg']], [$dates->fresh()->name, $dates->fresh()->image_url, $dates->fresh()->gallery]);
        $this->assertStringContainsString('ajwa', mb_strtolower($v->fresh()->search_text));
        $this->assertEquals(999, DB::table('variant_prices')->where('variant_id', $v->id)->value('regular_price'));
        $this->assertSame(['checked' => 2, 'renamed' => 0, 'pictures' => 0, 'finished' => 0, 'categories' => 0, 'busy' => false, 'error' => null], app(WooNamePictureSweep::class)->sync()); // nothing new: nothing written
        $this->assertSame('in_stock', $v->availability_status);
        $this->assertSame('850.00', (string) $v->prices()->first()->sale_price);

        $nuts = Product::where('external_id', '102')->firstOrFail();
        $this->assertSame(2, $nuts->variants()->count());
        $this->assertSame('out_of_stock', ProductVariant::where('sku', 'NUT-500')->value('availability_status'));
        $this->assertSame('250g', ProductVariant::where('sku', 'NUT-250')->value('name'));
        $this->assertDatabaseHas('channel_product_links', ['channel' => 'woocommerce', 'external_product_id' => '102', 'external_variant_id' => '201']);

        // Pulled again: updated, not doubled. Unit set in IQS is kept.
        $v->update(['unit' => 'g', 'pack_qty' => 500]);
        $this->post('/settings/website-api/pull');
        $again = DB::table('product_imports')->where('source', 'api')->orderByDesc('id')->first();
        $this->post("/products/import/{$again->id}/step")->assertJson(['status' => 'done', 'created' => 0, 'updated' => 4]);
        $this->assertSame(2, Product::count());
        $this->assertSame('g', $v->fresh()->unit);
    }

    public function test_product_webhooks_update_and_trash_products_here(): void
    {
        $this->fakeWebsite();
        $this->actingAs($this->owner())->post('/settings/website-api', ['name' => 'Shop', 'url' => 'https://shop.test', 'consumer_key' => 'ck_x', 'consumer_secret' => 'cs_x']);
        $send = function (array $payload, string $topic) {
            $body = json_encode($payload);

            return $this->call('POST', '/webhooks/woocommerce', [], [], [], [
                'CONTENT_TYPE' => 'application/json', 'HTTP_X_WC_WEBHOOK_TOPIC' => $topic,
                'HTTP_X_WC_WEBHOOK_SIGNATURE' => base64_encode(hash_hmac('sha256', $body, self::SECRET, true)),
            ], $body);
        };

        // Created on the website: here too, with its variations fetched through the API.
        $send(['id' => 102, 'type' => 'variable', 'sku' => 'NUT', 'name' => 'Mixed Nuts', 'status' => 'publish', 'categories' => [['id' => 7, 'name' => 'Nuts']], 'images' => [], 'stock_status' => 'instock'], 'product.created')->assertOk();
        $this->assertSame(2, Product::where('external_id', '102')->firstOrFail()->variants()->count());

        // Price and stock changed on the website: changed here (the website is the master).
        $send(['id' => 101, 'type' => 'simple', 'sku' => 'DATE-500', 'name' => 'Ajwa Dates 500g', 'status' => 'publish', 'regular_price' => '999', 'sale_price' => '', 'stock_status' => 'outofstock', 'categories' => [], 'images' => []], 'product.created')->assertOk();
        $send(['id' => 101, 'type' => 'simple', 'sku' => 'DATE-500', 'name' => 'Ajwa Dates 500g (new)', 'status' => 'publish', 'regular_price' => '1050', 'sale_price' => '', 'stock_status' => 'instock', 'categories' => [], 'images' => []], 'product.updated')->assertOk();
        $v = ProductVariant::where('sku', 'DATE-500')->firstOrFail();
        $this->assertSame('Ajwa Dates 500g (new)', $v->product->name);
        $this->assertSame('1050.00', (string) $v->prices()->first()->regular_price);
        $this->assertSame('in_stock', $v->availability_status);
        $this->assertSame(1, Product::where('external_id', '101')->count());

        // Name and pictures only (the live setting): saved on the website with a new name, a new picture and another price,
        // the name and picture follow here at once, the price and stock stay; trashed there, it stays here.
        config(['store.pull_fields' => 'name,pictures']);
        $send(['id' => 101, 'type' => 'simple', 'sku' => 'DATE-500', 'name' => 'Ajwa Dates Premium', 'status' => 'publish', 'regular_price' => '5', 'sale_price' => '', 'stock_status' => 'outofstock', 'categories' => [], 'images' => [['src' => 'https://x/new.jpg']]], 'product.updated')->assertOk();
        $this->assertSame(['Ajwa Dates Premium', 'https://x/new.jpg'], [$v->product->fresh()->name, $v->product->fresh()->image_url]);
        $this->assertSame('1050.00', (string) $v->prices()->first()->regular_price);
        $this->assertSame('in_stock', $v->fresh()->availability_status);
        // A size of a product saved on the website sends its own webhook: nothing is taken from it (its price stays as here).
        $nut = ProductVariant::where('sku', 'NUT-250')->firstOrFail();
        $send(['id' => 201, 'type' => 'variation', 'parent_id' => 102, 'sku' => 'NUT-250', 'regular_price' => '1', 'stock_status' => 'outofstock'], 'product.updated')->assertOk();
        $this->assertSame('450.00', (string) $nut->prices()->first()->regular_price);
        $this->assertSame('processed', DB::table('integration_inbox')->where('external_id', 'like', 'product:201:%')->value('status'));
        // A new size added on the website to a product already here comes in, with its price.
        $send(['id' => 203, 'type' => 'variation', 'parent_id' => 102, 'sku' => 'NUT-1KG', 'status' => 'publish', 'regular_price' => '1600', 'sale_price' => '', 'stock_status' => 'instock', 'menu_order' => 3, 'attributes' => [['name' => 'Weight', 'option' => '1kg']]], 'product.updated')->assertOk();
        $new = ProductVariant::where('sku', 'NUT-1KG')->firstOrFail();
        $this->assertSame([Product::where('external_id', '102')->value('id'), '1600.00'], [$new->product_id, (string) $new->prices()->first()->regular_price]);
        $this->assertSame(3, Product::where('external_id', '102')->firstOrFail()->variants()->count());
        $send(['id' => 101, 'note' => 'kept'], 'product.deleted')->assertOk();
        $this->assertNotNull(Product::where('external_id', '101')->first());
        config(['store.pull_fields' => 'all']);

        // Deleted on the website: in the trash here, variants off; the same product sent again comes back.
        $send(['id' => 101], 'product.deleted')->assertOk();
        $this->assertNull(Product::where('external_id', '101')->first());
        $this->assertNotNull(Product::withTrashed()->where('external_id', '101')->first());
        $this->assertFalse((bool) $v->fresh()->is_active);
        $send(['id' => 101, 'type' => 'simple', 'sku' => 'DATE-500', 'name' => 'Ajwa Dates 500g', 'status' => 'publish', 'regular_price' => '1050', 'stock_status' => 'instock', 'categories' => [], 'images' => []], 'product.updated')->assertOk();
        $this->assertNotNull(Product::where('external_id', '101')->first());
        $this->assertSame(1, Product::withTrashed()->where('external_id', '101')->count());
        $this->assertSame(6, DB::table('integration_inbox')->where('external_id', 'like', 'product:101:%')->where('status', 'processed')->count()); // 4 + the two sent with name and pictures only
    }

    public function test_sizes_made_on_the_website_get_their_name_and_price_and_the_old_ones_go_off(): void
    {
        $this->fakeWebsite();
        $this->actingAs($this->owner())->post('/settings/website-api', ['name' => 'Shop', 'url' => 'https://shop.test', 'consumer_key' => 'ck_x', 'consumer_secret' => 'cs_x']);
        $n = 0;
        $send = function (array $payload, string $topic) use (&$n) {
            $body = json_encode($payload + ['date_modified' => '2026-12-06T14:00:'.str_pad((string) $n++, 2, '0', STR_PAD_LEFT)]);

            return $this->call('POST', '/webhooks/woocommerce', [], [], [], [
                'CONTENT_TYPE' => 'application/json', 'HTTP_X_WC_WEBHOOK_TOPIC' => $topic,
                'HTTP_X_WC_WEBHOOK_SIGNATURE' => base64_encode(hash_hmac('sha256', $body, self::SECRET, true)),
            ], $body);
        };
        $parent = ['id' => 301, 'sku' => '', 'name' => 'Dry Pink Lemon', 'status' => 'publish', 'categories' => [], 'images' => [], 'stock_status' => 'instock'];
        $send($parent + ['type' => 'simple', 'regular_price' => '250', 'sale_price' => ''], 'product.created')->assertOk();
        $old = ProductVariant::where('sku', 'WC-301')->firstOrFail();
        config(['store.pull_fields' => 'name,pictures']);

        // Today on the live site: a size is made empty first (no weight, no price) and filled in a moment later.
        $send(['id' => 401, 'type' => 'variation', 'parent_id' => 301, 'sku' => '', 'name' => 'Dry Pink Lemon', 'status' => 'publish', 'regular_price' => '', 'stock_status' => 'instock', 'attributes' => []], 'product.created')->assertOk();
        $size = ProductVariant::where('sku', 'WC-401')->firstOrFail();
        $this->assertSame(0, $size->prices()->count());
        $send(['id' => 401, 'type' => 'variation', 'parent_id' => 301, 'sku' => '', 'name' => 'Dry Pink Lemon - 100g', 'status' => 'publish', 'regular_price' => '250', 'sale_price' => '', 'stock_status' => 'instock', 'attributes' => [['name' => 'Weight', 'option' => '100g']]], 'product.updated')->assertOk();
        $size->refresh();
        $this->assertSame(['100g', '250.00'], [$size->name, (string) $size->prices()->first()->regular_price]);
        $this->assertStringContainsString('100g', $size->search_text);
        // A price set here stays: the website's later price is not taken (prices go from here to the website).
        $send(['id' => 401, 'type' => 'variation', 'parent_id' => 301, 'sku' => '', 'name' => 'Dry Pink Lemon - 100g', 'status' => 'publish', 'regular_price' => '999', 'sale_price' => '', 'stock_status' => 'outofstock', 'attributes' => [['name' => 'Weight', 'option' => '100g']]], 'product.updated')->assertOk();
        $this->assertSame(['250.00', 'in_stock'], [(string) $size->prices()->first()->regular_price, $size->fresh()->availability_status]);

        // Half made (variable, no sizes listed yet): nothing goes off.
        $send($parent + ['type' => 'variable', 'variations' => []], 'product.updated')->assertOk();
        $this->assertTrue($old->fresh()->is_active);
        // Saved with its sizes: the old one-size item the website no longer has goes off (kept, not deleted); the new size stays.
        $send($parent + ['type' => 'variable', 'variations' => [401]], 'product.updated')->assertOk();
        $this->assertFalse($old->fresh()->is_active);
        $this->assertNotNull($old->fresh());
        $this->assertTrue($size->fresh()->is_active);
        // A size removed on the website goes off here the next time the product is saved there.
        $send(['id' => 402, 'type' => 'variation', 'parent_id' => 301, 'sku' => '', 'name' => 'Dry Pink Lemon - 1kg', 'status' => 'publish', 'regular_price' => '2500', 'sale_price' => '', 'stock_status' => 'instock', 'attributes' => [['name' => 'Weight', 'option' => '1kg']]], 'product.created')->assertOk();
        $kg = ProductVariant::where('sku', 'WC-402')->firstOrFail();
        $this->assertSame(['1kg', '2500.00'], [$kg->name, (string) $kg->prices()->first()->regular_price]);
        $send($parent + ['type' => 'variable', 'variations' => [402]], 'product.updated')->assertOk();
        $this->assertSame([false, true], [$size->fresh()->is_active, $kg->fresh()->is_active]);
        // While a size is being made the website still sends the product as simple: nothing goes off.
        $send($parent + ['type' => 'simple', 'variations' => []], 'product.updated')->assertOk();
        $this->assertTrue($kg->fresh()->is_active);
    }

    public function test_a_product_that_came_in_as_the_websites_unfinished_draft_gets_its_category_and_is_active_once_published(): void
    {
        $this->fakeWebsite();
        $this->actingAs($this->owner())->post('/settings/website-api', ['name' => 'Shop', 'url' => 'https://shop.test', 'consumer_key' => 'ck_x', 'consumer_secret' => 'cs_x']);
        config(['store.pull_fields' => 'name,pictures']); // the live setting
        $n = 0;
        $send = function (array $payload, string $topic = 'product.updated') use (&$n) {
            $body = json_encode($payload + ['date_modified' => '2026-12-28T20:03:'.str_pad((string) $n++, 2, '0', STR_PAD_LEFT)]);

            return $this->call('POST', '/webhooks/woocommerce', [], [], [], [
                'CONTENT_TYPE' => 'application/json', 'HTTP_X_WC_WEBHOOK_TOPIC' => $topic,
                'HTTP_X_WC_WEBHOOK_SIGNATURE' => base64_encode(hash_hmac('sha256', $body, self::SECRET, true)),
            ], $body);
        };
        $chips = ['id' => 501, 'type' => 'simple', 'sku' => 'CHIPS-158', 'name' => 'T5 TEST Chips 158g', 'images' => [], 'stock_status' => 'instock', 'regular_price' => '', 'sale_price' => ''];

        // As on the live site (28 Dec): the website saves the new product as a draft with no category, 17 seconds before it is published.
        $send($chips + ['status' => 'draft', 'categories' => []])->assertOk();
        $product = Product::where('external_id', '501')->firstOrFail();
        $this->assertSame(['draft', null], [$product->status, $product->category_id]);
        // Saved again, still a draft: nothing to finish yet.
        $send($chips + ['status' => 'draft', 'categories' => [['id' => 5, 'name' => 'Dates']]])->assertOk();
        $this->assertSame(['draft', null], [$product->fresh()->status, $product->fresh()->category_id]);

        // Published with its category: it is Active here, in that category (under its parent, as on the website).
        $send($chips + ['status' => 'publish', 'categories' => [['id' => 5, 'name' => 'Dates'], ['id' => 7, 'name' => 'Nuts']], 'regular_price' => '480'])->assertOk();
        $product->refresh();
        $dates = Category::where('name', 'Dates')->firstOrFail();
        $this->assertSame(['active', $dates->id, 'Dry Fruits'], [$product->status, $product->category_id, $dates->parent?->name]);
        $this->assertSame(1, Product::where('external_id', '501')->count());

        // Set by hand here afterwards (another category, or a draft again): the website's later saves change neither.
        $other = Category::create(['name' => 'T5 TEST Snacks', 'slug' => 't5-test-snacks']);
        $product->forceFill(['category_id' => $other->id, 'status' => 'draft'])->save();
        $send(['name' => 'T5 TEST Chips 158g (new)', 'status' => 'publish', 'categories' => [['id' => 7, 'name' => 'Nuts']]] + $chips)->assertOk();
        $product->refresh();
        $this->assertSame(['draft', $other->id, 'T5 TEST Chips 158g (new)'], [$product->status, $product->category_id, $product->name]);

        // The by-hand catch-up finishes the ones that came in before this rule: counted with --dry, done without it.
        $send(['id' => 101, 'type' => 'simple', 'sku' => 'DATE-500', 'name' => 'Ajwa Dates 500g', 'status' => 'publish', 'regular_price' => '900', 'sale_price' => '', 'stock_status' => 'instock', 'categories' => [['id' => 5, 'name' => 'Dates']], 'images' => []], 'product.created')->assertOk();
        $old = Product::where('external_id', '101')->firstOrFail();
        $old->forceFill(['status' => 'draft', 'category_id' => null])->save();
        $this->artisan('website:names-pictures', ['--all' => true, '--dry' => true])->expectsOutputToContain('finished 1')->assertSuccessful();
        $this->assertSame('draft', $old->fresh()->status);
        $this->artisan('website:names-pictures', ['--all' => true])->expectsOutputToContain('finished 1')->assertSuccessful();
        $this->assertSame(['active', $dates->id], [$old->fresh()->status, $old->fresh()->category_id]);
    }

    public function test_every_category_the_website_shows_a_product_in_is_kept_and_the_stock_list_of_each_has_it(): void
    {
        $this->fakeWebsite();
        $this->actingAs($this->owner())->post('/settings/website-api', ['name' => 'Shop', 'url' => 'https://shop.test', 'consumer_key' => 'ck_x', 'consumer_secret' => 'cs_x']);
        config(['store.pull_fields' => 'name,pictures']); // the live setting
        $n = 0;
        $send = function (array $payload, string $topic = 'product.updated') use (&$n) {
            $body = json_encode($payload + ['date_modified' => '2027-01-01T10:00:'.str_pad((string) $n++, 2, '0', STR_PAD_LEFT)]);

            return $this->call('POST', '/webhooks/woocommerce', [], [], [], [
                'CONTENT_TYPE' => 'application/json', 'HTTP_X_WC_WEBHOOK_TOPIC' => $topic,
                'HTTP_X_WC_WEBHOOK_SIGNATURE' => base64_encode(hash_hmac('sha256', $body, self::SECRET, true)),
            ], $body);
        };
        $kept = fn (Product $p) => DB::table('product_categories')->join('categories', 'categories.id', '=', 'product_categories.category_id')
            ->where('product_id', $p->id)->orderBy('categories.name')->pluck('categories.name')->all();
        $chips = ['id' => 601, 'type' => 'simple', 'sku' => 'T5-CHIPS-42', 'name' => 'T5 TEST Chips 42g', 'images' => [], 'stock_status' => 'instock', 'regular_price' => '120', 'sale_price' => '', 'status' => 'publish'];

        // A new product in two of the website's categories: the first is its main category here (made as always). The
        // other one is not a category here: no category is made for it, its parent that is here stands for it.
        $send($chips + ['categories' => [['id' => 5, 'name' => 'Dates'], ['id' => 7, 'name' => 'Nuts']]], 'product.created')->assertOk();
        $product = Product::where('external_id', '601')->firstOrFail();
        $this->assertSame('Dates', $product->category->name);
        $this->assertSame(['Dates', 'Dry Fruits'], $kept($product));
        $this->assertFalse(Category::where('name', 'Nuts')->exists());
        // Once the category is here, the next save links it. One with no parent here is left out, and none is made.
        Category::create(['name' => 'Nuts', 'slug' => 'nuts', 'is_active' => true, 'parent_id' => Category::where('name', 'Dry Fruits')->value('id')]);
        $send($chips + ['categories' => [['id' => 5, 'name' => 'Dates'], ['id' => 7, 'name' => 'Nuts'], ['id' => 99, 'name' => 'T5 TEST Not here']]])->assertOk();
        $this->assertSame(['Dates', 'Nuts'], $kept($product));
        $this->assertFalse(Category::where('name', 'T5 TEST Not here')->exists());
        $trees = collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'products/categories'))->count();

        // The website adds it to one more category and takes it out of another: the list here follows, its main category stays.
        $send($chips + ['categories' => [['id' => 5, 'name' => 'Dates'], ['id' => 1, 'name' => 'Dry Fruits']]])->assertOk();
        $this->assertSame(['Dates', 'Dry Fruits'], $kept($product));
        $this->assertSame('Dates', $product->fresh()->category->name);
        // A save with no category listed (the website's unfinished draft) empties nothing.
        $send(['categories' => []] + $chips)->assertOk();
        $this->assertSame(['Dates', 'Dry Fruits'], $kept($product));
        // The category tree was read once and kept: the later saves asked the website nothing.
        $this->assertSame($trees, collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'products/categories'))->count());

        // The packer's Stock page: each category's list has the product, whichever one is its main category here.
        $snacks = Category::create(['name' => 'T5 TEST Snacks', 'slug' => 't5-test-snacks', 'is_active' => true]);
        $other = Category::create(['name' => 'T5 TEST Other', 'slug' => 't5-test-other', 'is_active' => true]);
        $send($chips + ['categories' => [['id' => 5, 'name' => 'Dates'], ['id' => 9, 'name' => 'T5 TEST Snacks']]])->assertOk();
        $this->assertSame(['Dates', 'T5 TEST Snacks'], $kept($product));
        $packer = \App\Models\User::factory()->create();
        $packer->roles()->attach($this->role(['products.view', 'packaging.view'])->id);
        app(\App\Services\PermissionService::class)->bump();
        $this->actingAs($packer);
        $this->get("/products/stock?show=in&category={$snacks->id}")->assertOk()->assertSee('T5 TEST Chips 42g');
        $this->get('/products/stock?show=in&category='.Category::where('name', 'Dry Fruits')->value('id'))->assertOk()->assertSee('T5 TEST Chips 42g'); // its main one, under Dry Fruits
        $this->get("/products/stock?show=in&category={$other->id}")->assertOk()->assertDontSee('T5 TEST Chips 42g');
        // Its main category changed here by hand: it shows there too, and still in the website's.
        $product->forceFill(['category_id' => $other->id])->save();
        $this->get("/products/stock?show=in&category={$other->id}")->assertOk()->assertSee('T5 TEST Chips 42g');
        $this->get("/products/stock?show=in&category={$snacks->id}")->assertOk()->assertSee('T5 TEST Chips 42g');

        // The catch-up for the products already here: --dry counts and writes nothing (no category made either), the run fills them.
        $this->actingAs($this->owner());
        DB::table('product_categories')->delete();
        $send(['id' => 101, 'type' => 'simple', 'sku' => 'DATE-500', 'name' => 'Ajwa Dates 500g', 'status' => 'publish', 'regular_price' => '900', 'sale_price' => '', 'stock_status' => 'instock', 'categories' => [['id' => 5, 'name' => 'Dates']], 'images' => []], 'product.created')->assertOk();
        DB::table('product_categories')->delete();
        $before = Category::count();
        $this->artisan('website:names-pictures', ['--all' => true, '--dry' => true])->expectsOutputToContain('categories 1')->assertSuccessful();
        $this->assertSame([0, $before], [DB::table('product_categories')->count(), Category::count()]);
        $this->artisan('website:names-pictures', ['--all' => true])->expectsOutputToContain('categories 1')->assertSuccessful();
        $this->assertSame(['Dates'], $kept(Product::where('external_id', '101')->firstOrFail()));
        $this->artisan('website:names-pictures', ['--all' => true])->expectsOutputToContain('categories 0')->assertSuccessful(); // nothing differs: nothing written
    }
}
