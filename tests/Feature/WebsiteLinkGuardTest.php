<?php

namespace Tests\Feature;

use App\Models\Product;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** A variant still on the website cannot be deleted here (owner 2026-12-06, website order #48288 was lost). */
class WebsiteLinkGuardTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        (new CatalogSeeder)->run();
        $this->actingAs($this->owner());
        config(['store.woocommerce.url' => 'https://shop.test', 'store.woocommerce.key' => 'ck_test', 'store.woocommerce.secret' => 'cs_test']);
        $this->post('/products', [
            'name' => 'T5 TEST Dates', 'status' => 'active', 'base_unit' => 'g',
            'variants' => [
                ['name' => '500g', 'sku' => 'T5T-500', 'unit' => 'g', 'pack_qty' => 500, 'prices' => ['online' => ['regular' => 1300]]],
                ['name' => '1kg', 'sku' => 'T5T-1000', 'unit' => 'g', 'pack_qty' => 1000, 'prices' => ['online' => ['regular' => 2600]]],
            ],
        ])->assertRedirect();
        $this->product = Product::firstWhere('name', 'T5 TEST Dates');
        $v = $this->product->variants()->where('sku', 'T5T-500')->value('id');
        DB::table('channel_product_links')->insert(['variant_id' => $v, 'channel' => 'woocommerce', 'external_product_id' => '8678', 'external_variant_id' => '48173', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** The form sent back with only the 1kg row (the 500g row removed). */
    private function keepOnly1kg()
    {
        $v = $this->product->variants()->where('sku', 'T5T-1000')->first();

        return $this->from(route('products.edit', $this->product))->put(route('products.update', $this->product), [
            'name' => 'T5 TEST Dates', 'status' => 'active', 'base_unit' => 'g',
            'variants' => [['id' => $v->id, 'name' => '1kg', 'sku' => 'T5T-1000', 'unit' => 'g', 'pack_qty' => 1000, 'prices' => ['online' => ['regular' => 2600]]]],
        ]);
    }

    public function test_a_variant_live_on_the_website_is_not_deleted_and_the_reason_is_said(): void
    {
        Http::fake(['shop.test/*' => Http::response(['id' => 48173, 'status' => 'publish'], 200)]);

        $this->keepOnly1kg()->assertRedirect(route('products.edit', $this->product))->assertSessionHasErrors('variants');
        $this->assertSame(2, $this->product->variants()->count());
        $this->assertStringContainsString('is on the website (variation #48173)', session('errors')->first('variants'));

        // Deleting the whole product is refused too.
        $this->from(route('products.edit', $this->product))->delete(route('products.destroy', $this->product))->assertSessionHasErrors('variants');
        $this->assertNotNull($this->product->fresh());

        // The product page marks it.
        $this->get(route('products.edit', $this->product))->assertOk()->assertSee('variation #48173');
    }

    public function test_a_variant_gone_from_the_website_may_be_deleted(): void
    {
        Http::fake(['shop.test/*' => Http::response(['code' => 'woocommerce_rest_invalid_product_variation_id'], 404)]);

        $this->keepOnly1kg()->assertSessionHasNoErrors();
        $this->assertSame(1, $this->product->variants()->count());
    }

    public function test_no_answer_from_the_website_keeps_it(): void
    {
        Http::fake(['shop.test/*' => Http::response('down', 500)]);

        $this->keepOnly1kg()->assertSessionHasErrors('variants');
        $this->assertSame(2, $this->product->variants()->count());
    }
}
