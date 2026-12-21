<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Catalog\ChannelSync;
use App\Services\Catalog\ProductService;
use App\Services\Catalog\Store\FakeStoreDriver;
use App\Services\Catalog\Store\WooCommerceDriver;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Pre-order sizes show on the website as pre-order with their delivery days (owner 2026-12-21). */
class PreorderDaysTest extends TestCase
{
    use RefreshDatabase;

    private ProductVariant $v;

    protected function setUp(): void
    {
        parent::setUp();
        (new CatalogSeeder)->run();
        (new \Database\Seeders\OrderConfigSeeder)->run();
        $this->actingAs($this->owner());
        FakeStoreDriver::$sent = [];
        Product::factory()->withVariant(500, ['sku' => 'T5TEST-PRE1'])->create(['name' => 'T5 TEST Pre-order']);
        $this->v = ProductVariant::firstWhere('sku', 'T5TEST-PRE1');
        DB::table('channel_product_links')->insert(['variant_id' => $this->v->id, 'channel' => 'woocommerce', 'external_product_id' => '901',
            'external_variant_id' => '902', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** What the website got last for this size (the sync runs at the end of each request, no schedule). */
    private function last(): array
    {
        $this->assertNotEmpty(FakeStoreDriver::$sent, 'nothing was sent');

        return end(FakeStoreDriver::$sent);
    }

    private function apply(string $status, ?string $days = null)
    {
        return $this->post('/products/availability', ['ids' => [$this->v->id], 'status' => $status] + ($days === null ? [] : ['preorder_days' => $days]));
    }

    public function test_wrong_days_are_refused_with_the_reason_and_nothing_changes(): void
    {
        foreach (['abc' => 'write a number', '10-7' => 'first number must be smaller', '7-7' => 'first number must be smaller', '0' => 'from 1 to 90', '200' => 'from 1 to 90', '5-95' => 'from 1 to 90'] as $bad => $why) {
            $this->apply('backorder', $bad)->assertSessionHasErrors('preorder_days');
            $this->assertStringContainsString($why, session('errors')->first('preorder_days'), $bad);
        }
        $this->assertSame('in_stock', $this->v->fresh()->availability_status);
        $this->assertNull($this->v->fresh()->preorder_days);
        $this->assertSame([], FakeStoreDriver::$sent);
        // The typed value comes back in the box after a refusal.
        $this->get('/products/availability?status=in_stock')->assertOk();
    }

    public function test_pre_order_days_go_to_the_website_and_in_stock_clears_them_at_once(): void
    {
        // Pre-order with 15-20: sent as onbackorder with the days, right when the request ends.
        $this->apply('backorder', ' 15 - 20 ')->assertSessionHasNoErrors();
        $this->assertSame('15-20', $this->v->fresh()->preorder_days);
        $this->assertSame(['onbackorder', '15-20'], [$this->last()['stock_status'], $this->last()['pre_days']]);
        $this->assertSame('902', $this->last()['external_variant_id']);
        $this->get('/products/availability?status=backorder')->assertSee('Delivery days (website)')->assertSee('15-20');

        // Days changed while it stays Pre-order: the new days go.
        $this->apply('backorder', '7')->assertSessionHasNoErrors()->assertSessionHas('success', fn ($m) => str_contains($m, 'Delivery days set for 1 size'));
        $this->assertSame(['onbackorder', '7'], [$this->last()['stock_status'], $this->last()['pre_days']]);

        // Emptied: still pre-order, days empty (the website shows its own default, 8-10).
        $this->apply('backorder', '')->assertSessionHasNoErrors();
        $this->assertNull($this->v->fresh()->preorder_days);
        $this->assertSame(['onbackorder', ''], [$this->last()['stock_status'], $this->last()['pre_days']]);
        $this->get('/products/availability?status=backorder')->assertSee('8-10 (default)');

        // In stock: instock and the days cleared there at once; the days kept here do not go.
        $this->apply('backorder', '9-12');
        $this->apply('in_stock')->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(['instock', ''], [$this->last()['stock_status'], $this->last()['pre_days']]);
        $this->assertSame(0, DB::table('channel_sync_jobs')->where('status', 'queued')->count());
    }

    public function test_out_of_stock_and_inactive_sizes_go_as_out_of_stock_without_days(): void
    {
        ProductVariant::whereKey($this->v->id)->update(['availability_status' => 'backorder', 'preorder_days' => '15']);
        $sync = app(ChannelSync::class);

        ProductVariant::whereKey($this->v->id)->update(['is_active' => false]);
        $sync->queue($this->v->id, ['stock_status']);
        $sync->run();
        $this->assertSame(['outofstock', ''], [$this->last()['stock_status'], $this->last()['pre_days']]);

        // The pre-order limit filled: Out of stock as before, no days.
        ProductVariant::whereKey($this->v->id)->update(['is_active' => true, 'availability_status' => 'out_of_stock', 'availability_source' => 'auto']);
        $sync->queue($this->v->id, ['stock_status']);
        $sync->run();
        $this->assertSame(['outofstock', ''], [$this->last()['stock_status'], $this->last()['pre_days']]);
    }

    public function test_the_website_gets_the_days_on_the_size_itself_with_the_stock_status(): void
    {
        Http::fake(['*' => Http::response(['id' => 1])]);
        $driver = new WooCommerceDriver(['url' => 'https://shop.test', 'key' => 'k', 'secret' => 's']);
        $driver->pushVariant((object) ['external_product_id' => '901', 'external_variant_id' => '902'], ['sku' => 'X', 'stock_status' => 'onbackorder', 'pre_days' => '7-10']);
        $driver->pushVariant((object) ['external_product_id' => '903', 'external_variant_id' => null], ['sku' => 'Y', 'stock_status' => 'instock', 'pre_days' => '']);

        $sent = Http::recorded()->map(fn ($p) => [$p[0]->url(), $p[0]->data()])->all();
        $this->assertStringContainsString('/products/901/variations/902', $sent[0][0]);
        $this->assertSame('onbackorder', $sent[0][1]['stock_status']);
        $this->assertSame([['key' => '_t5_pre_days', 'value' => '7-10']], $sent[0][1]['meta_data']);
        $this->assertStringContainsString('/products/903', $sent[1][0]);
        $this->assertSame([['key' => '_t5_pre_days', 'value' => '']], $sent[1][1]['meta_data']);
    }

    public function test_a_website_pre_order_still_comes_in_and_reads_back_as_pre_order(): void
    {
        // The website's onbackorder is read as Pre-order by the product import, never as Out of stock.
        $this->assertStringContainsString("'onbackorder' => 'backorder'", file_get_contents(app_path('Services/Catalog/WooApiImporter.php')));
        app(ProductService::class)->setAvailability([$this->v->id], 'backorder', null);
        $this->assertSame('backorder', $this->v->fresh()->availability_status);
    }
}
