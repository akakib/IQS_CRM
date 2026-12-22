<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Orders\DeskService;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderStages;
use App\Services\Orders\StockArrival;
use App\Services\Orders\OrderStateMachine;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\ConfirmationSeeder;
use Database\Seeders\CustomerSeeder;
use Database\Seeders\OrderConfigSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PreorderTabTest extends TestCase
{
    use RefreshDatabase;

    private ProductVariant $dates;

    protected function setUp(): void
    {
        parent::setUp();
        (new CatalogSeeder)->run();
        (new CustomerSeeder)->run();
        (new OrderConfigSeeder)->run();
        (new ConfirmationSeeder)->run();
        Artisan::call('notifications:sync');
        OrderStatus::forget();
        Product::factory()->withVariant(800, ['sku' => 'T5TEST-DATE', 'weight_g' => 1000, 'cost_price' => 600])->create(['name' => 'T5 TEST Dates']);
        $this->dates = ProductVariant::firstWhere('sku', 'T5TEST-DATE');
        $this->dates->update(['availability_status' => 'backorder', 'backorder_limit_qty' => 100, 'expected_restock_date' => today()->addDays(5)]);
    }

    private function preorder(string $phone, float $qty): Order
    {
        $order = app(OrderService::class)->create([
            'channel' => 'messenger', 'phone' => $phone, 'name' => 'T5 TEST Buyer', 'address_line' => 'Road 1', 'thana' => 'Mirpur',
            'zone_id' => DB::table('delivery_zones')->where('system_key', 'inside_dhaka')->value('id'),
            'items' => [['variant_id' => $this->dates->id, 'qty' => $qty]],
        ], $this->owner());
        app(OrderStateMachine::class)->transition($order->fresh(), 'record_verified', null, 'system');
        app(OrderStateMachine::class)->transition($order->fresh(), 'confirmed', null, 'system');

        return $order->fresh();
    }

    public function test_a_pre_order_has_its_own_tab_and_is_not_on_hold(): void
    {
        $small = $this->preorder('01712345671', 2);
        $big = $this->preorder('01712345672', 5);

        $this->actingAs($this->owner());
        $page = $this->get('/desk?tab=preorder')->assertOk()->assertSee('Pre-order')->assertSee('T5 TEST Dates')->assertSee('7 kg');
        $this->assertSame([$small->id, $big->id], $page->viewData('list')->pluck('id')->all()); // first come, first served
        $this->assertSame([$big->id, $small->id], $this->get('/desk?tab=preorder&psort=most')->viewData('list')->pluck('id')->all());
        $this->assertSame(0, $this->get('/desk?tab=hold')->viewData('list')->count());
        $this->assertSame('preorder', OrderStages::holdTab($small->id));
        // A search says Pre-order, not Hold.
        $this->get('/desk?q='.$small->order_no)->assertSee('Pre-order');
    }

    public function test_a_passed_date_stays_in_pre_order_on_top_and_the_managers_are_told_once(): void
    {
        $first = $this->preorder('01712345671', 2);
        $late = $this->preorder('01712345672', 3);
        DB::table('orders')->where('id', $late->id)->update(['hold_expected_date' => today()->subDays(2)]);

        $this->actingAs($this->owner());
        $this->assertSame([$late->id, $first->id], $this->get('/desk?tab=preorder')->viewData('list')->pluck('id')->all());
        $this->assertSame(0, $this->get('/desk?tab=again')->viewData('list')->count()); // not a call

        app(DeskService::class)->followUpHolds();
        app(DeskService::class)->followUpHolds();
        $this->assertSame(1, DB::table('app_notifications')->where('title', 'like', 'Pre-order date passed%')->distinct()->count('title'));
        $this->assertFalse(DB::table('app_notifications')->where('title', 'like', 'Hold date reached%')->exists());
    }

    public function test_a_stock_out_hold_waits_in_pre_order_too(): void
    {
        $order = $this->preorder('01712345671', 2);
        $this->dates->update(['availability_status' => 'out_of_stock']);
        DB::table('orders')->where('id', $order->id)->update(['hold_reason_id' => DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'stock_out')->value('id')]);

        $this->actingAs($this->owner());
        $this->get('/desk?tab=preorder')->assertSee($order->order_no)->assertSee('2 kg stock out');
        $this->assertSame(0, $this->get('/desk?tab=hold')->viewData('list')->count());
        $this->assertSame('preorder', OrderStages::holdTab($order->id));
    }

    public function test_stock_arrived_goes_to_the_ticked_orders_and_the_rest_keep_waiting(): void
    {
        $a = $this->preorder('01712345671', 3);
        $b = $this->preorder('01712345672', 4);
        $c = $this->preorder('01712345673', 2);
        DB::table('orders')->where('id', $a->id)->update(['created_at' => now()->subDays(9)]); // waited long: call first
        $this->assertSame('9.000', $this->dates->fresh()->backorder_taken_qty);

        $this->actingAs($this->owner());
        $waiting = app(StockArrival::class)->waiting($this->dates->product_id);
        $this->assertSame('kg', $waiting['unit']);
        $this->assertCount(3, $waiting['rows']);
        $page = $this->get('/desk?tab=preorder&product='.$this->dates->product_id)->assertSee('Stock arrived');
        $this->assertTrue(strpos($page->content(), $a->order_no.' ·') < strpos($page->content(), $b->order_no.' ·')); // first come on top

        // 5 kg came: a (3) and c (2) fit, b (4) waits.
        $this->post('/desk/stock-arrived/'.$this->dates->product_id, ['came' => [$this->dates->id => 5], 'orders' => [$a->id, $c->id]])->assertSessionHasNoErrors();
        $this->assertSame('record_verified', OrderStatus::map()[$a->fresh()->status_id]['key']); // over 7 days: call first
        $this->assertContains(OrderStatus::map()[$c->fresh()->status_id]['key'], ['confirmed', 'ready_for_packaging']); // on to booking
        $this->assertSame('hold', OrderStatus::map()[$b->fresh()->status_id]['key']);
        $this->assertSame('4.000', $this->dates->fresh()->backorder_taken_qty); // given back for a and c
        $this->assertSame('backorder', $this->dates->fresh()->availability_status); // b still waits

        // The one called first can be confirmed by a moderator without the stock guard, and is not held again.
        app(OrderStateMachine::class)->transition($a->fresh(), 'confirmed', $this->owner(), 'user');
        $this->assertContains(OrderStatus::map()[$a->fresh()->status_id]['key'], ['confirmed', 'ready_for_packaging']); // on to booking

        // More ticked than came: refused, nothing moves.
        $this->post('/desk/stock-arrived/'.$this->dates->product_id, ['came' => [$this->dates->id => 3], 'orders' => [$b->id]])->assertSessionHasErrors('came');
        $this->assertSame('hold', OrderStatus::map()[$b->fresh()->status_id]['key']);

        // A bare In stock is refused while someone waits.
        $this->post('/products/availability', ['ids' => [$this->dates->id], 'status' => 'in_stock'])->assertSessionHasErrors('status');

        // Enough for the last one, some left, In stock not ticked: it stays Pre-order (owner 2026-12-21: only by the tick).
        $this->post('/desk/stock-arrived/'.$this->dates->product_id, ['came' => [$this->dates->id => 10], 'orders' => [$b->id]])->assertSessionHasNoErrors();
        $this->assertSame('backorder', $this->dates->fresh()->availability_status);
        $this->post('/desk/stock-arrived/'.$this->dates->product_id, ['came' => [$this->dates->id => 1], 'in_stock' => [$this->dates->id]])->assertSessionHasNoErrors();
        $this->assertContains(OrderStatus::map()[$b->fresh()->status_id]['key'], ['confirmed', 'ready_for_packaging']); // on to booking
        $this->assertSame('in_stock', $this->dates->fresh()->availability_status);
    }

    public function test_an_order_waiting_for_two_items_keeps_what_came_and_goes_when_the_other_comes(): void
    {
        Product::factory()->withVariant(900, ['sku' => 'T5TEST-FIG', 'weight_g' => 1000, 'cost_price' => 700])->create(['name' => 'T5 TEST Fig']);
        $fig = ProductVariant::firstWhere('sku', 'T5TEST-FIG');
        $fig->update(['availability_status' => 'backorder', 'backorder_limit_qty' => 100]);
        $order = app(OrderService::class)->create([
            'channel' => 'messenger', 'phone' => '01712345679', 'name' => 'T5 TEST Buyer', 'address_line' => 'Road 1', 'thana' => 'Mirpur',
            'zone_id' => DB::table('delivery_zones')->where('system_key', 'inside_dhaka')->value('id'),
            'items' => [['variant_id' => $this->dates->id, 'qty' => 2], ['variant_id' => $fig->id, 'qty' => 1]],
        ], $this->owner());
        app(OrderStateMachine::class)->transition($order->fresh(), 'record_verified', null, 'system');
        app(OrderStateMachine::class)->transition($order->fresh(), 'confirmed', null, 'system');
        $this->actingAs($this->owner());

        // Dates came: kept for it, it still waits for the fig, in Pre-order, and the dates card no longer counts it.
        $this->post('/desk/stock-arrived/'.$this->dates->product_id, ['came' => [$this->dates->id => 2], 'orders' => [$order->id]])->assertSessionHasNoErrors();
        $this->assertSame('hold', OrderStatus::map()[$order->fresh()->status_id]['key']);
        $this->assertSame(['T5 TEST Fig'], collect($this->get('/desk?tab=preorder')->viewData('preCards'))->pluck('name')->all());
        $this->assertSame('0.000', $this->dates->fresh()->backorder_taken_qty);
        $this->assertTrue(app(StockArrival::class)->waiting($this->dates->product_id)['rows']->isEmpty());

        // The fig came: nothing else waits, it goes.
        $this->post('/desk/stock-arrived/'.$fig->product_id, ['came' => [$fig->id => 1], 'orders' => [$order->id]])->assertSessionHasNoErrors();
        $this->assertContains(OrderStatus::map()[$order->fresh()->status_id]['key'], ['confirmed', 'ready_for_packaging']);

        // Dates going out of stock later does not hold it again: its dates are here.
        app(\App\Services\Catalog\ProductService::class)->setAvailability([$this->dates->id], 'out_of_stock', $this->owner()->id);
        $this->assertNotSame('hold', OrderStatus::map()[$order->fresh()->status_id]['key']);
    }

    public function test_two_of_three_sizes_came_the_third_keeps_its_orders_waiting(): void
    {
        $product = Product::factory()->withVariant(300, ['sku' => 'T5TEST-CH100', 'name' => '100 g'])->create(['name' => 'T5 TEST Choco']);
        $small = ProductVariant::firstWhere('sku', 'T5TEST-CH100');
        $online = DB::table('price_lists')->where('system_key', 'online')->value('id');
        [$mid, $big] = collect(['250 g' => 'T5TEST-CH250', '500 g' => 'T5TEST-CH500'])->map(function ($sku, $name) use ($product, $online) {
            $v = ProductVariant::create(['product_id' => $product->id, 'sku' => $sku, 'name' => $name, 'unit' => 'pcs', 'pack_qty' => 1,
                'search_text' => ProductVariant::searchTextFor($product->name, $name, $sku)]);
            DB::table('variant_prices')->insert(['variant_id' => $v->id, 'price_list_id' => $online, 'regular_price' => 500]);

            return $v;
        })->values()->all();
        foreach ([$small, $mid, $big] as $v) {
            $v->update(['availability_status' => 'backorder', 'backorder_limit_qty' => 100]);
        }
        $make = function (string $phone, array $items) {
            $order = app(OrderService::class)->create([
                'channel' => 'messenger', 'phone' => $phone, 'name' => 'T5 TEST Buyer', 'address_line' => 'Road 1', 'thana' => 'Mirpur',
                'zone_id' => DB::table('delivery_zones')->where('system_key', 'inside_dhaka')->value('id'),
                'items' => collect($items)->map(fn ($q, $v) => ['variant_id' => $v, 'qty' => $q])->values()->all(),
            ], $this->owner());
            app(OrderStateMachine::class)->transition($order->fresh(), 'record_verified', null, 'system');
            app(OrderStateMachine::class)->transition($order->fresh(), 'confirmed', null, 'system');

            return $order->fresh();
        };
        $a = $make('01712345681', [$mid->id => 2]);
        $b = $make('01712345682', [$small->id => 1]);               // only the size that did not come
        $c = $make('01712345683', [$mid->id => 1, $small->id => 1]); // one size came, one did not
        $d = $make('01712345684', [$big->id => 1]);                 // not ticked, its size made In stock
        $this->assertSame('hold', OrderStatus::map()[$b->status_id]['key']);
        $this->actingAs($this->owner());

        $waiting = app(StockArrival::class)->waiting($product->id);
        $this->assertSame('pcs', $waiting['unit']);
        $this->assertSame(['100 g', '250 g', '500 g'], $waiting['sizes']->pluck('name')->all());
        $this->get('/desk?tab=preorder&product='.$product->id)->assertOk()->assertSee('Which sizes came')->assertSee('250 g')->assertSee('In stock on the website too?');

        // An order waiting only for the size that did not come cannot be given it.
        $this->post('/desk/stock-arrived/'.$product->id, ['came' => [$mid->id => 5], 'orders' => [$b->id]])->assertSessionHasErrors('orders');
        $this->assertSame('hold', OrderStatus::map()[$b->fresh()->status_id]['key']);

        // 250 g and 500 g came. a goes, c keeps its 250 g and waits for the 100 g, d goes because 500 g is In stock.
        $this->post('/desk/stock-arrived/'.$product->id, ['came' => [$mid->id => 5, $big->id => 4], 'orders' => [$a->id, $c->id], 'in_stock' => [$big->id]])->assertSessionHasNoErrors();
        $key = fn ($o) => OrderStatus::map()[$o->fresh()->status_id]['key'];
        $this->assertContains($key($a), ['confirmed', 'ready_for_packaging']);
        $this->assertSame('hold', $key($b));
        $this->assertSame('hold', $key($c));
        $this->assertContains($key($d), ['confirmed', 'ready_for_packaging']);
        $line = fn ($o, $v) => DB::table('order_items')->where('order_id', $o->id)->where('variant_id', $v->id)->value('stock_arrived_at');
        $this->assertNotNull($line($c, $mid));
        $this->assertNull($line($c, $small));
        $this->assertSame('in_stock', $big->fresh()->availability_status);
        $this->assertSame('backorder', $mid->fresh()->availability_status); // came but not ticked In stock
        $this->assertSame('backorder', $small->fresh()->availability_status);
        $this->assertSame([$b->id, $c->id], app(StockArrival::class)->waiting($product->id)['rows']->pluck('id')->sort()->values()->all());

        // The 100 g comes: b and c go.
        $this->post('/desk/stock-arrived/'.$product->id, ['came' => [$small->id => 2], 'orders' => [$b->id, $c->id]])->assertSessionHasNoErrors();
        $this->assertContains($key($b), ['confirmed', 'ready_for_packaging']);
        $this->assertContains($key($c), ['confirmed', 'ready_for_packaging']);
    }

    /** @return array{0: Product, 1: ProductVariant, 2: ProductVariant, 3: ProductVariant} a product in pieces with sizes 100 g, 250 g, 500 g, all Pre-order */
    private function threeSizes(): array
    {
        $product = Product::factory()->withVariant(300, ['sku' => 'T5TEST-CH100', 'name' => '100 g'])->create(['name' => 'T5 TEST Choco']);
        $small = ProductVariant::firstWhere('sku', 'T5TEST-CH100');
        $online = DB::table('price_lists')->where('system_key', 'online')->value('id');
        [$mid, $big] = collect(['250 g' => 'T5TEST-CH250', '500 g' => 'T5TEST-CH500'])->map(function ($sku, $name) use ($product, $online) {
            $v = ProductVariant::create(['product_id' => $product->id, 'sku' => $sku, 'name' => $name, 'unit' => 'pcs', 'pack_qty' => 1,
                'search_text' => ProductVariant::searchTextFor($product->name, $name, $sku)]);
            DB::table('variant_prices')->insert(['variant_id' => $v->id, 'price_list_id' => $online, 'regular_price' => 500]);

            return $v;
        })->values()->all();
        foreach ([$small, $mid, $big] as $v) {
            $v->update(['availability_status' => 'backorder', 'backorder_limit_qty' => 100]);
        }

        return [$product, $small, $mid, $big];
    }

    /** @param array<int, float> $items variant => qty */
    private function sizeOrder(string $phone, array $items): Order
    {
        $order = app(OrderService::class)->create([
            'channel' => 'messenger', 'phone' => $phone, 'name' => 'T5 TEST Buyer', 'address_line' => 'Road 1', 'thana' => 'Mirpur',
            'zone_id' => DB::table('delivery_zones')->where('system_key', 'inside_dhaka')->value('id'),
            'items' => collect($items)->map(fn ($q, $v) => ['variant_id' => $v, 'qty' => $q])->values()->all(),
        ], $this->owner());
        app(OrderStateMachine::class)->transition($order->fresh(), 'record_verified', null, 'system');
        app(OrderStateMachine::class)->transition($order->fresh(), 'confirmed', null, 'system');

        return $order->fresh();
    }

    private function statusOf(Order $o): string
    {
        return OrderStatus::map()[$o->fresh()->status_id]['key'];
    }

    public function test_part_of_what_waits_came_and_packing_never_lets_the_others_go(): void
    {
        // Review 2026-12-22: a size sold out by packing (stock source) gets 2 of the 3 waiting; packing the first of
        // the two must not put it back In stock by itself, which would let the third order go with no stock.
        [$product, $small] = $this->threeSizes();
        $a = $this->sizeOrder('01712345681', [$small->id => 1]);
        $b = $this->sizeOrder('01712345682', [$small->id => 1]);
        $c = $this->sizeOrder('01712345683', [$small->id => 1]);
        $small->forceFill(['availability_status' => 'out_of_stock', 'availability_source' => 'stock'])->save();
        foreach ([$a, $b, $c] as $o) {
            $this->assertSame('hold', $this->statusOf($o));
        }
        $this->actingAs($this->owner())->post('/desk/stock-arrived/'.$product->id, ['came' => [$small->id => 2], 'orders' => [$a->id, $b->id]])->assertSessionHasNoErrors();
        $this->assertEquals(2, (float) $small->fresh()->stock_qty);
        $stock = app(\App\Services\Catalog\StockService::class);
        $stock->settleOrder($a->fresh(), $stock->itemsOf($a->fresh()), 'unpacked', $this->owner());
        $this->assertEquals(1, (float) $small->fresh()->stock_qty);
        $this->assertSame('out_of_stock', $small->fresh()->availability_status);
        $this->assertSame('hold', $this->statusOf($c));
    }

    public function test_an_order_that_goes_with_a_size_made_in_stock_takes_no_other_size_nobody_counted_for_it(): void
    {
        // Review 2026-12-22: 250 g came 2 and covers both waiting, so it is made In stock; 100 g came 1 for the ticked
        // order A. X waits for 250 g and 100 g, is not ticked: it gets its 250 g but not the 100 g, and keeps waiting.
        [$product, $small, $mid] = $this->threeSizes();
        $a = $this->sizeOrder('01712345684', [$small->id => 1]);
        $x = $this->sizeOrder('01712345685', [$mid->id => 1, $small->id => 1]);
        $y = $this->sizeOrder('01712345686', [$mid->id => 1]);
        $this->actingAs($this->owner())->post('/desk/stock-arrived/'.$product->id, ['came' => [$small->id => 1, $mid->id => 2], 'orders' => [$a->id], 'in_stock' => [$mid->id]])->assertSessionHasNoErrors();
        $this->assertNotSame('hold', $this->statusOf($a));
        $this->assertNotSame('hold', $this->statusOf($y)); // waited only for 250 g
        $this->assertSame('hold', $this->statusOf($x));
        $lines = DB::table('order_items')->where('order_id', $x->id)->pluck('stock_arrived_at', 'variant_id');
        $this->assertNotNull($lines[$mid->id]);
        $this->assertNull($lines[$small->id]);
        // 100 g: one came, one went (A).
        $this->assertSame(1, DB::table('order_items')->where('variant_id', $small->id)->whereNotNull('stock_arrived_at')->count());
    }

    public function test_stock_arrived_by_size_refuses_every_wrong_ask_and_moves_nothing(): void
    {
        [$product, $small, $mid, $big] = $this->threeSizes();
        $a = $this->sizeOrder('01712345691', [$mid->id => 2]);
        $b = $this->sizeOrder('01712345692', [$big->id => 3]);
        $this->actingAs($this->owner());
        $url = '/desk/stock-arrived/'.$product->id;
        $taken = $mid->fresh()->backorder_taken_qty;

        $this->post($url, ['orders' => [$a->id]])->assertSessionHasErrors('came');                                     // no size ticked
        $this->post($url, ['came' => [$mid->id => 0], 'orders' => [$a->id]])->assertSessionHasErrors('came.'.$mid->id); // nothing came
        $this->post($url, ['came' => [$mid->id => 5, $big->id => 2], 'orders' => [$a->id, $b->id]])->assertSessionHasErrors('came'); // 500 g short, 250 g fine
        $this->post($url, ['came' => [$mid->id => 5], 'orders' => [$a->id], 'in_stock' => [$big->id]])->assertSessionHasErrors('in_stock'); // In stock of a size that did not come
        $this->post($url, ['came' => [$mid->id => 1], 'in_stock' => [$mid->id]])->assertSessionHasErrors('in_stock'); // 2 wait, 1 came: stays Pre-order
        $this->post($url, ['came' => [$mid->id => 5]])->assertSessionHasErrors('orders');                               // nobody ticked, nothing made In stock
        $this->post($url, ['came' => [9999999 => 5], 'orders' => [$a->id]])->assertSessionHasErrors('came');            // not a size of it
        $other = ProductVariant::firstWhere('sku', 'T5TEST-DATE');
        $this->post($url, ['came' => [$other->id => 5], 'orders' => [$a->id]])->assertSessionHasErrors('came');         // another product's size
        // Someone made the size In stock meanwhile: the old popup is refused.
        $big->update(['availability_status' => 'in_stock']);
        $this->post($url, ['came' => [$big->id => 3], 'orders' => [$b->id]])->assertSessionHasErrors('came');
        $big->update(['availability_status' => 'backorder']);

        foreach ([$a, $b] as $o) {
            $this->assertSame('hold', $this->statusOf($o));
        }
        $this->assertSame($taken, $mid->fresh()->backorder_taken_qty);
        $this->assertSame(0, DB::table('order_items')->whereNotNull('stock_arrived_at')->count());
        $this->assertSame(0, DB::table('restock_releases')->count());
        $this->assertSame('backorder', $mid->fresh()->availability_status);
    }

    public function test_what_came_starts_the_size_count_and_packing_takes_it_out_of_stock(): void
    {
        [$product, $small, $mid, $big] = $this->threeSizes();
        $a = $this->sizeOrder('01712345691', [$mid->id => 2]);
        $b = $this->sizeOrder('01712345692', [$mid->id => 1, $small->id => 1]); // still waits for 100 g
        $c = $this->sizeOrder('01712345693', [$mid->id => 1]);                 // not ticked, goes by In stock
        $this->actingAs($this->owner());

        // 5 came (no count before), a and b ticked, In stock: the size is counted from now on with the 5.
        $this->assertNull($mid->fresh()->stock_qty);
        $this->post('/desk/stock-arrived/'.$product->id, ['came' => [$mid->id => 5], 'orders' => [$a->id, $b->id], 'in_stock' => [$mid->id]])
            ->assertSessionHasNoErrors()->assertSessionHas('success', fn ($m) => str_contains($m, 'In stock again: 250 g') && str_contains($m, '1 more order waiting for it went too'));
        $this->assertEquals(5.000, $mid->fresh()->stock_qty);
        $this->assertSame('in_stock', $mid->fresh()->availability_status);
        $this->assertSame('backorder', $small->fresh()->availability_status);
        $this->assertSame('hold', $this->statusOf($b));
        $this->assertContains($this->statusOf($c), ['confirmed', 'ready_for_packaging']);

        // Packing a and c takes 3; 2 left (b's one and the spare), still In stock.
        $stock = app(\App\Services\Catalog\StockService::class);
        foreach ([$a, $c] as $o) {
            $stock->settleOrder($o->fresh(), $stock->itemsOf($o->fresh()), 'unpacked', $this->owner());
        }
        $this->assertEquals(2.000, $mid->fresh()->stock_qty);
        $this->assertSame('in_stock', $mid->fresh()->availability_status);

        // A new order takes the spare, then b is packed when its 100 g comes: 0 left, Out of stock by itself.
        $d = $this->sizeOrder('01712345694', [$mid->id => 1]);
        $stock->settleOrder($d->fresh(), $stock->itemsOf($d->fresh()), 'unpacked', $this->owner());
        $this->post('/desk/stock-arrived/'.$product->id, ['came' => [$small->id => 1], 'orders' => [$b->id]])->assertSessionHasNoErrors();
        $stock->settleOrder($b->fresh(), $stock->itemsOf($b->fresh()), 'unpacked', $this->owner());
        $this->assertEquals(0.000, $mid->fresh()->stock_qty);
        $this->assertSame('out_of_stock', $mid->fresh()->availability_status);

        // A size that takes its stock from another size (a box of 10 singles).
        [$p2] = [Product::factory()->withVariant(100, ['sku' => 'T5TEST-BOX', 'name' => 'Box of 10'])->create(['name' => 'T5 TEST Box'])];
        $box = ProductVariant::firstWhere('sku', 'T5TEST-BOX');
        $one = ProductVariant::create(['product_id' => $p2->id, 'sku' => 'T5TEST-ONE', 'name' => 'Single', 'unit' => 'pcs', 'pack_qty' => 1,
            'stock_of_variant_id' => $box->id, 'stock_units' => 0.1, 'search_text' => 'single']);
        DB::table('variant_prices')->insert(['variant_id' => $one->id, 'price_list_id' => DB::table('price_lists')->where('system_key', 'online')->value('id'), 'regular_price' => 12]);
        $one->update(['availability_status' => 'backorder', 'backorder_limit_qty' => 100]);
        $e = $this->sizeOrder('01712345695', [$one->id => 2]);
        // A size that takes its stock from an uncounted box starts no count (its boxes may be on the shelf uncounted).
        $this->post('/desk/stock-arrived/'.$p2->id, ['came' => [$one->id => 1], 'orders' => []])->assertSessionHasErrors('orders');
        $f = $this->sizeOrder('01712345696', [$one->id => 1]);
        $this->post('/desk/stock-arrived/'.$p2->id, ['came' => [$one->id => 1], 'orders' => [$f->id]])->assertSessionHasNoErrors();
        $this->assertNull($box->fresh()->stock_qty);
        // A counted box gets what came (5 singles = half a box).
        DB::table('product_variants')->where('id', $box->id)->update(['stock_qty' => 1]);
        $this->post('/desk/stock-arrived/'.$p2->id, ['came' => [$one->id => 5], 'orders' => [$e->id]])->assertSessionHasNoErrors();
        $this->assertEquals(1.500, $box->fresh()->stock_qty);
    }

    public function test_a_size_nobody_waits_for_can_be_made_in_stock_and_a_booked_parcel_goes_back_to_packing(): void
    {
        [$product, $small, $mid, $big] = $this->threeSizes();
        $a = $this->sizeOrder('01712345691', [$mid->id => 1]);
        $this->actingAs($this->owner());
        $page = $this->get('/desk?tab=preorder&product='.$product->id)->assertOk()->assertSee('nobody waits');

        // 500 g came, nobody waits for it, ticked In stock: done, a keeps waiting for 250 g.
        $this->post('/desk/stock-arrived/'.$product->id, ['came' => [$big->id => 6], 'in_stock' => [$big->id]])->assertSessionHasNoErrors();
        $this->assertSame('in_stock', $big->fresh()->availability_status);
        $this->assertEquals(6.000, $big->fresh()->stock_qty);
        $this->assertSame('hold', $this->statusOf($a));

        // A booked parcel a packer set aside for 250 g goes back to packing; one that waited 9 days is called first.
        $ship = DB::table('shipments')->insertGetId(['order_id' => $a->id, 'courier' => 'steadfast', 'consignment_id' => 'T5TEST9', 'cod_amount' => 0, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('orders')->where('id', $a->id)->update(['active_shipment_id' => $ship, 'packaging_sent_at' => now()]);
        $old = $this->sizeOrder('01712345692', [$mid->id => 1]);
        DB::table('orders')->where('id', $old->id)->update(['created_at' => now()->subDays(9)]);
        $this->post('/desk/stock-arrived/'.$product->id, ['came' => [$mid->id => 2], 'orders' => [$a->id, $old->id]])->assertSessionHasNoErrors();
        $this->assertSame('ready_for_packaging', $this->statusOf($a));
        $this->assertSame('record_verified', $this->statusOf($old));
        $this->assertSame('backorder', $mid->fresh()->availability_status); // not ticked In stock
        $this->assertSame('0.000', $mid->fresh()->backorder_taken_qty);      // their pre-order limit given back
    }

    public function test_a_new_item_date_moves_the_waiting_orders_and_tells_their_moderator_once(): void
    {
        $order = $this->preorder('01712345671', 2);
        $mod = \App\Models\User::factory()->create(['name' => 'T5 TEST Mod']);
        DB::table('orders')->where('id', $order->id)->update(['moderator_id' => $mod->id, 'hold_expected_date' => today()->subDay(), 'hold_date_notified_at' => now()]);

        $date = today()->addDays(9)->toDateString();
        app(\App\Services\Catalog\ProductService::class)->setAvailability([$this->dates->id], 'backorder', $this->owner()->id, $date);

        $order->refresh();
        $this->assertSame($date, $order->hold_expected_date->toDateString());
        $this->assertNull($order->hold_date_notified_at); // a passed new date is told again
        $this->assertSame(1, DB::table('app_notifications')->where('user_id', $mod->id)->where('title', 'like', 'New expected date%')->count());
    }

    public function test_the_parts_of_an_order_sent_in_parts_are_no_duplicates(): void
    {
        $order = $this->preorder('01712345671', 2);
        $rest = app(OrderService::class)->create([
            'channel' => 'messenger', 'phone' => '01712345671', 'name' => 'T5 TEST Buyer', 'address_line' => 'Road 1', 'thana' => 'Mirpur',
            'zone_id' => DB::table('delivery_zones')->where('system_key', 'inside_dhaka')->value('id'),
            'items' => [['variant_id' => $this->dates->id, 'qty' => 1]], 'split_of_id' => $order->id,
        ], $this->owner());
        $this->assertNull(app(OrderService::class)->openDuplicate($order->fresh()));
        $this->assertNull(app(OrderService::class)->openDuplicate($rest->fresh()));
    }

    public function test_review_findings_hold(): void
    {
        $this->actingAs($this->owner());
        $product = $this->dates->product_id;

        // A pre-order whose limit filled shows Out of stock: still no one-tap In stock while pre-orders wait.
        $a = $this->preorder('01712345671', 2);
        $this->dates->update(['availability_status' => 'out_of_stock', 'availability_source' => 'auto']);
        $this->post('/products/availability', ['ids' => [$this->dates->id], 'status' => 'in_stock'])->assertSessionHasErrors('status');

        // Released with room under a limit-filled item: it is a pre-order again.
        $this->post('/desk/stock-arrived/'.$product, ['came' => [$this->dates->id => 2], 'orders' => [$a->id]])->assertSessionHasNoErrors();
        $this->assertSame('backorder', $this->dates->fresh()->availability_status);

        // A website order a moderator held from Call for stock (never confirmed with the customer): called first.
        $web = app(OrderService::class)->create([
            'channel' => 'web', 'phone' => '01712345675', 'name' => 'T5 TEST Web', 'address_line' => 'Road 1', 'thana' => 'Mirpur',
            'zone_id' => DB::table('delivery_zones')->where('system_key', 'inside_dhaka')->value('id'),
            'items' => [['variant_id' => $this->dates->id, 'qty' => 1]],
        ], null, 'webhook');
        app(OrderStateMachine::class)->transition($web->fresh(), 'record_verified', null, 'system');
        $pre = app(DeskService::class)->preorderReasonId();
        app(OrderStateMachine::class)->transition($web->fresh(), 'hold', $this->owner(), 'user', $pre);
        $this->post('/desk/stock-arrived/'.$product, ['came' => [$this->dates->id => 1], 'orders' => [$web->id]])->assertSessionHasNoErrors();
        $this->assertSame('record_verified', OrderStatus::map()[$web->fresh()->status_id]['key']);

        // A booked parcel a packer held for stock out goes back to packing, not booked again.
        $booked = $this->preorder('01712345676', 1);
        $ship = DB::table('shipments')->insertGetId(['order_id' => $booked->id, 'courier' => 'steadfast', 'consignment_id' => 'T5TEST1', 'cod_amount' => 0, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('orders')->where('id', $booked->id)->update(['active_shipment_id' => $ship, 'packaging_sent_at' => now()]);
        $row = app(StockArrival::class)->waiting($product)['rows']->firstWhere('id', $booked->id);
        $this->assertSame('booked', $row->kind);
    }

    /** A moderator's order: Dates (pre-order) and Oil (in stock), in Call. */
    private function moderatorOrder(\App\Models\User $mod, string $phone): Order
    {
        $oil = ProductVariant::firstWhere('sku', 'T5TEST-OIL') ?? (function () {
            Product::factory()->withVariant(300, ['sku' => 'T5TEST-OIL', 'stock_qty' => 50])->create(['name' => 'T5 TEST Oil']);

            return ProductVariant::firstWhere('sku', 'T5TEST-OIL');
        })();
        $order = app(OrderService::class)->create([
            'channel' => 'messenger', 'phone' => $phone, 'name' => 'T5 TEST Buyer', 'address_line' => 'Road 1', 'thana' => 'Mirpur',
            'zone_id' => DB::table('delivery_zones')->where('system_key', 'inside_dhaka')->value('id'),
            'items' => [['variant_id' => $this->dates->id, 'qty' => 1], ['variant_id' => $oil->id, 'qty' => 1]],
        ], $this->owner());
        app(OrderStateMachine::class)->transition($order->fresh(), 'record_verified', null, 'system');
        $order->forceFill(['moderator_id' => $mod->id])->save();

        return $order->fresh();
    }

    public function test_a_moderator_sees_a_pre_order_apart_confirms_it_after_the_call_and_who_was_not_told_shows(): void
    {
        // Owner 2026-12-22: every pre-order order comes to Call, the moderator sees it is one and what to tell the customer.
        $mod = \App\Models\User::factory()->create(['name' => 'T5 TEST Mod']);
        $mod->roles()->attach($this->role(['orders.view' => 'own', 'orders.create', 'orders.edit'], [], 'Moderator')->id);
        $o = $this->moderatorOrder($mod, '01712345701');
        $this->actingAs($mod);
        $page = $this->get('/desk?tab=call&order='.$o->id)->assertOk();
        $page->assertSee('Pre-order item')->assertSee('Pre-order order')->assertSee('pre-order, 8-10 days')
            ->assertSee('Tell the customer this item comes in about 8-10 days')->assertSee('Send available items now')
            ->assertSee('Ask admin: send without stock'); // every button it had stays

        // The robot never confirms it (it waits for the call); the moderator does after the call, and it waits in Pre-order.
        try {
            app(OrderStateMachine::class)->transition($o->fresh(), 'confirmed', null, 'rule');
            $this->fail('A rule confirmed a pre-order order.');
        } catch (\Illuminate\Validation\ValidationException) {
        }
        app(OrderStateMachine::class)->transition($o->fresh(), 'confirmed', $mod, 'user');
        $this->assertSame('hold', $this->statusOf($o));
        $this->assertSame(app(DeskService::class)->preorderReasonId(), (int) $o->fresh()->hold_reason_id);
        $this->assertEquals(1, (float) $this->dates->fresh()->backorder_taken_qty);

        // An item really out of stock still stops the moderator.
        $o2 = $this->moderatorOrder($mod, '01712345702');
        $this->dates->update(['availability_status' => 'out_of_stock']);
        try {
            app(OrderStateMachine::class)->transition($o2->fresh(), 'confirmed', $mod, 'user');
            $this->fail('An out of stock order was confirmed by a moderator.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('Out of stock', collect($e->errors())->flatten()->join(' '));
        }
        $this->get('/desk?tab=call&order='.$o2->id)->assertSee('Stock out')->assertDontSee('Pre-order item');
        $this->dates->update(['availability_status' => 'backorder']);

        // Not told yet: nobody talked to the customer since the item became pre-order. A call nobody answered is not telling.
        $this->dates->update(['availability_status' => 'in_stock']);
        $this->travel(1)->minutes();
        app(\App\Services\Catalog\ProductService::class)->setAvailability([$this->dates->id], 'backorder', $this->owner()->id);
        $this->travel(1)->minutes();
        $this->actingAs($this->owner());
        $card = fn () => $this->get('/desk?tab=preorder')->viewData('preCards')->firstWhere('name', 'T5 TEST Dates');
        $this->assertSame(1, (int) $card()->not_told);
        $this->get('/desk?tab=preorder')->assertSee('1 customer not told yet');
        $this->assertSame(1, (int) $this->get('/desk?tab=preorder')->viewData('list')->firstWhere('id', $o->id)->not_told);
        app(OrderService::class)->note($o->fresh(), 'call', 'Called: no response (try 1)', $mod);
        $this->assertSame(1, (int) $card()->not_told);
        app(OrderService::class)->note($o->fresh(), 'call', 'Called: customer confirmed · waits 8-10 days', $mod);
        $this->assertSame(0, (int) $card()->not_told);
        $this->assertSame(0, (int) $this->get('/desk?tab=preorder')->viewData('list')->firstWhere('id', $o->id)->not_told); // the row's mark is gone
    }

    public function test_an_order_a_person_made_while_the_item_already_waited_is_told_and_a_website_order_is_not(): void
    {
        // Owner 2026-12-22: the mark said "not told" for the rest of a split and for an order taken in a chat, both
        // made with the customer on the line while the item was pre-order already. Only a real gap shows now.
        $this->dates->update(['availability_status' => 'in_stock']);
        app(\App\Services\Catalog\ProductService::class)->setAvailability([$this->dates->id], 'backorder', $this->owner()->id);
        $this->travel(1)->minutes();
        Product::factory()->withVariant(300, ['sku' => 'T5TEST-OIL', 'stock_qty' => 50])->create(['name' => 'T5 TEST Oil']);
        $oil = ProductVariant::firstWhere('sku', 'T5TEST-OIL');
        $make = fn (string $channel, string $phone, ?\App\Models\User $by) => app(OrderService::class)->create([
            'channel' => $channel, 'phone' => $phone, 'name' => 'T5 TEST Buyer', 'address_line' => 'Road 1', 'thana' => 'Mirpur',
            'zone_id' => DB::table('delivery_zones')->where('system_key', 'inside_dhaka')->value('id'),
            'items' => [['variant_id' => $this->dates->id, 'qty' => 1], ['variant_id' => $oil->id, 'qty' => 1]],
        ], $by);
        $hold = function (Order $o) {
            app(OrderStateMachine::class)->transition($o->fresh(), 'record_verified', null, 'system');
            app(OrderStateMachine::class)->transition($o->fresh(), 'confirmed', $this->owner(), 'user');
            $this->assertSame('hold', $this->statusOf($o));
        };

        $site = $make('web', '01712345711', null); // from the website: nobody talked to this customer
        $hold($site);
        $chat = $make('messenger', '01712345712', $this->owner()); // taken in a chat while it was pre-order
        $hold($chat);
        $first = $make('web', '01712345713', null); // from the website, then split on the call
        app(OrderStateMachine::class)->transition($first->fresh(), 'record_verified', null, 'system');
        $rest = app(\App\Services\Orders\SplitDelivery::class)->split($first->fresh(), $this->owner());
        $this->assertSame('hold', $this->statusOf($rest));

        $this->actingAs($this->owner());
        $card = fn () => (int) $this->get('/desk?tab=preorder')->viewData('preCards')->firstWhere('name', 'T5 TEST Dates')->not_told;
        $rows = fn () => $this->get('/desk?tab=preorder')->viewData('list')->pluck('not_told', 'id')->map(fn ($n) => (int) $n)->all();
        $this->assertSame(1, $card());
        $this->assertEquals([$site->id => 1, $chat->id => 0, $rest->id => 0], array_intersect_key($rows(), [$site->id => 0, $chat->id => 0, $rest->id => 0]));

        // The item changes again later (pre-order to out of stock): what they were told is old, all three show.
        $this->travel(1)->minutes();
        app(\App\Services\Catalog\ProductService::class)->setAvailability([$this->dates->id], 'out_of_stock', $this->owner()->id);
        $this->assertSame(3, $card());
        // A talk after that clears one.
        $this->travel(1)->minutes();
        app(OrderService::class)->note($rest->fresh(), 'call', 'Called (0:40): Talked', $this->owner());
        $this->assertSame(2, $card());
    }

    public function test_a_booked_order_held_for_stock_can_give_its_booking_back_and_send_the_other_items_now(): void
    {
        $mod = \App\Models\User::factory()->create(['name' => 'T5 TEST Mod']);
        $mod->roles()->attach($this->role(['orders.view' => 'own', 'orders.create', 'orders.edit'], [], 'Moderator')->id);
        $other = \App\Models\User::factory()->create(['name' => 'T5 TEST Other']);
        $other->roles()->attach($mod->roles()->first()->id);
        $o = $this->moderatorOrder($mod, '01712345711');
        app(OrderStateMachine::class)->transition($o->fresh(), 'confirmed', $mod, 'user');
        $ship = DB::table('shipments')->insertGetId(['order_id' => $o->id, 'courier' => 'steadfast', 'consignment_id' => 'T5TEST77', 'cod_amount' => 0, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('orders')->where('id', $o->id)->update(['active_shipment_id' => $ship]);
        $split = app(\App\Services\Orders\SplitDelivery::class);
        $this->assertNotNull($split->refusal($o->fresh())); // booked: cannot be split yet

        $desk = app(DeskService::class);
        $this->assertFalse($desk->canTakeBack($o->fresh(), $other)); // not their order
        $this->assertTrue($desk->canTakeBack($o->fresh(), $mod));
        $this->actingAs($mod)->get('/desk?tab=preorder&order='.$o->id)->assertSee('Take back booking');
        $this->post(route('orders.take-back', $o), ['why' => 'T5 TEST customer wants the oil now'])->assertSessionHasNoErrors();
        $this->assertSame('record_verified', $this->statusOf($o));
        $this->assertTrue(DB::table('order_notes')->where('order_id', $o->id)->where('body', 'like', '%Booking taken back while it waited for stock%')->exists());
        $this->assertNotNull($split->refusal($o->fresh())); // the parcel still stands at the courier

        app(OrderService::class)->markCourierCancelled($o->fresh(), $mod);
        $this->assertNull($o->fresh()->active_shipment_id);
        $this->assertNull($split->refusal($o->fresh())); // now the oil can go and the dates wait
        $this->assertFalse($desk->canTakeBack($o->fresh(), $mod));
    }
    public function test_pre_order_confirm_and_take_back_corner_cases(): void
    {
        $machine = app(OrderStateMachine::class);
        $mod = \App\Models\User::factory()->create(['name' => 'T5 TEST Mod']);
        $mod->roles()->attach($this->role(['orders.view' => 'own', 'orders.create', 'orders.edit'], [], 'Moderator')->id);
        $refused = function (callable $do): ?string {
            try {
                $do();
            } catch (\Illuminate\Validation\ValidationException $e) {
                return collect($e->errors())->flatten()->join(' ');
            }

            return null;
        };
        $pre = app(DeskService::class)->preorderReasonId();

        // 1. The website (webhook) and a rule never confirm a pre-order order: only a person, after the call.
        $o = $this->moderatorOrder($mod, '01712345721');
        $this->assertNotNull($refused(fn () => $machine->transition($o->fresh(), 'confirmed', null, 'webhook')));
        $this->assertNotNull($refused(fn () => $machine->transition($o->fresh(), 'confirmed', null, 'rule')));
        $this->assertSame('record_verified', $this->statusOf($o));

        // 2. Confirmed by the moderator, then pressed again from Pre-order: it stays waiting and counts once.
        $machine->transition($o->fresh(), 'confirmed', $mod, 'user');
        $this->assertSame(['hold', $pre], [$this->statusOf($o), (int) $o->fresh()->hold_reason_id]);
        $machine->transition($o->fresh(), 'confirmed', $mod, 'user');
        $this->assertSame(['hold', $pre], [$this->statusOf($o), (int) $o->fresh()->hold_reason_id]);
        $this->assertEquals(1, (float) $this->dates->fresh()->backorder_taken_qty);
        $this->assertNull($o->fresh()->active_shipment_id); // never booked while it waits

        // 3. Cancelled: its place on the pre-order count is given back.
        $machine->transition($o->fresh(), 'cancelled', $this->owner(), 'user', (int) DB::table('status_reasons')->where('reason_type', 'cancel')->value('id'), 'T5 TEST');
        $this->assertEquals(0, (float) $this->dates->fresh()->backorder_taken_qty);

        // 4. One item pre-order and another out of stock: the moderator is still stopped, in words.
        $o = $this->moderatorOrder($mod, '01712345722');
        ProductVariant::firstWhere('sku', 'T5TEST-OIL')->update(['availability_status' => 'out_of_stock']);
        $this->assertStringContainsString('Out of stock', (string) $refused(fn () => $machine->transition($o->fresh(), 'confirmed', $mod, 'user')));
        ProductVariant::firstWhere('sku', 'T5TEST-OIL')->update(['availability_status' => 'in_stock']);

        // 5. Take back: only a booking held for stock. Held for another reason, or not booked, there is nothing to take back.
        $desk = app(DeskService::class);
        $machine->transition($o->fresh(), 'confirmed', $mod, 'user');
        $this->assertFalse($desk->canTakeBack($o->fresh(), $mod)); // waits in Pre-order, never booked
        $this->assertNotNull($refused(fn () => $desk->takeBack($o->fresh(), $mod, 'T5 TEST no booking')));
        $ship = DB::table('shipments')->insertGetId(['order_id' => $o->id, 'courier' => 'steadfast', 'consignment_id' => 'T5TEST88', 'cod_amount' => 0, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $o->fresh()->forceFill(['active_shipment_id' => $ship, 'hold_reason_id' => (int) DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'fake_check')->value('id')])->save();
        $this->assertFalse($desk->canTakeBack($o->fresh(), $mod)); // held as a fake check: not this step
        $o->fresh()->forceFill(['hold_reason_id' => $pre])->save();
        $this->assertTrue($desk->canTakeBack($o->fresh(), $mod));

        // 6. Its label was printed: the packers are told to stop, the label never scans again, and it cannot be confirmed
        //    again until the parcel is deleted at the courier.
        DB::table('shipment_labels')->insert(['order_id' => $o->id, 'shipment_id' => $ship, 'order_version' => 1, 'barcode' => 'T5TESTLBL', 'cod_on_label' => 0, 'printed_at' => now(), 'printed_by' => $this->owner()->id, 'created_at' => now(), 'updated_at' => now()]);
        $desk->takeBack($o->fresh(), $mod, 'T5 TEST customer wants the oil now');
        $this->assertSame('record_verified', $this->statusOf($o));
        $this->assertNotNull($o->fresh()->unpack_needed_at);
        $this->assertSame(0, DB::table('shipment_labels')->where('order_id', $o->id)->whereNull('voided_at')->count());
        $this->assertNotNull($refused(fn () => $machine->transition($o->fresh(), 'confirmed', $mod, 'user')));
        $this->assertFalse($desk->canTakeBack($o->fresh(), $mod)); // not twice

        // 7. Stock arrived while it sits in Call after the take back: it is not on the waiting list, nothing is sent by itself.
        $rows = app(StockArrival::class)->waiting((int) $this->dates->product_id)['rows'];
        $this->assertFalse(collect($rows)->contains(fn ($r) => (int) $r->id === $o->id));
    }
    public function test_an_order_an_admin_allowed_without_stock_is_not_held_again_on_confirm(): void
    {
        $order = app(OrderService::class)->create([
            'channel' => 'messenger', 'phone' => '01712345677', 'name' => 'T5 TEST Waiver', 'address_line' => 'Road 1', 'thana' => 'Mirpur',
            'zone_id' => DB::table('delivery_zones')->where('system_key', 'inside_dhaka')->value('id'),
            'items' => [['variant_id' => $this->dates->id, 'qty' => 2]],
        ], $this->owner());
        app(OrderStateMachine::class)->transition($order->fresh(), 'record_verified', null, 'system');
        $taken = $this->dates->fresh()->backorder_taken_qty;

        app(OrderService::class)->decideStockWaiver($order->fresh(), $this->owner(), true);
        app(OrderStateMachine::class)->transition($order->fresh(), 'confirmed', $this->owner(), 'user');

        $this->assertContains(OrderStatus::map()[$order->fresh()->status_id]['key'], ['confirmed', 'ready_for_packaging']);
        $this->assertSame($taken, $this->dates->fresh()->backorder_taken_qty); // waits for nothing: no limit taken

        // The item going out of stock later does not hold it either.
        app(\App\Services\Catalog\ProductService::class)->setAvailability([$this->dates->id], 'out_of_stock', $this->owner()->id);
        $this->assertNotSame('hold', OrderStatus::map()[$order->fresh()->status_id]['key']);
    }

    public function test_a_pack_with_a_size_in_grams_and_no_weight_waits_in_kg_and_what_came_is_counted_in_packs(): void
    {
        // Owner 2026-12-22: the fig packs (100 g, 250 g) have no weight typed, so the Pre-order card said pieces.
        [$product, $small, $mid, $big] = $this->threeSizes();
        foreach ([[$small, 100], [$mid, 250], [$big, 500]] as [$v, $g]) {
            DB::table('product_variants')->where('id', $v->id)->update(['size_qty' => $g, 'size_unit' => 'g']);
        }
        $a = $this->sizeOrder('01712345711', [$mid->id => 2]);   // 0.5 kg
        $b = $this->sizeOrder('01712345712', [$small->id => 5]); // 0.5 kg
        $this->assertSame(0, (int) DB::table('order_items')->where('order_id', $a->id)->sum('weight_g')); // the delivery weight is not touched
        $this->actingAs($this->owner());
        $page = $this->get('/desk?tab=preorder')->assertOk()->assertSee('1 kg');
        $card = $page->viewData('preCards')->firstWhere('id', $product->id);
        $this->assertEquals(1000, (float) $card->grams);
        $this->assertSame(0, (int) $card->unweighed);
        $this->assertEquals(500, (float) $page->viewData('list')->firstWhere('id', $a->id)->waiting_g);
        $wait = app(StockArrival::class)->waiting($product->id);
        $this->assertSame('kg', $wait['unit']);
        $this->assertEquals(0.5, $wait['rows']->firstWhere('id', $a->id)->need);

        // 1 kg of the 250 g size came: 4 packs on its count, and a goes.
        $this->post('/desk/stock-arrived/'.$product->id, ['came' => [$mid->id => 1], 'orders' => [$a->id]])->assertSessionHasNoErrors();
        $this->assertEquals(4.000, $mid->fresh()->stock_qty);
        $this->assertNotSame('hold', $this->statusOf($a));
        $this->assertSame('hold', $this->statusOf($b));

        // A size with no weight and no size keeps the product in pieces, as before.
        DB::table('product_variants')->where('id', $big->id)->update(['size_qty' => null, 'size_unit' => null]);
        $this->sizeOrder('01712345713', [$big->id => 1]);
        $this->assertSame('pcs', app(StockArrival::class)->waiting($product->id)['unit']);
    }

    public function test_orders_already_confirmed_go_on_the_count_when_their_item_becomes_pre_order(): void
    {
        // Owner 2026-12-22: the fig became Pre-order with confirmed orders open; they were held but not counted.
        $this->dates->update(['availability_status' => 'in_stock', 'backorder_limit_qty' => null, 'backorder_taken_qty' => 0, 'expected_restock_date' => null]);
        $confirmed = $this->preorder('01712345721', 3); // confirmed while in stock: nothing on the count
        $inCall = app(OrderService::class)->create([
            'channel' => 'messenger', 'phone' => '01712345722', 'name' => 'T5 TEST Buyer', 'address_line' => 'Road 1', 'thana' => 'Mirpur',
            'zone_id' => DB::table('delivery_zones')->where('system_key', 'inside_dhaka')->value('id'),
            'items' => [['variant_id' => $this->dates->id, 'qty' => 2]],
        ], $this->owner());
        app(OrderStateMachine::class)->transition($inCall->fresh(), 'record_verified', null, 'system');
        $this->assertNotSame('hold', $this->statusOf($confirmed));
        $this->assertEquals(0, (float) $this->dates->fresh()->backorder_taken_qty);

        $taken = fn () => (float) $this->dates->fresh()->backorder_taken_qty;
        $onLine = fn (Order $o) => (float) DB::table('order_items')->where('order_id', $o->id)->value('backorder_qty');
        app(\App\Services\Catalog\ProductService::class)->setAvailability([$this->dates->id], 'backorder', $this->owner()->id);
        $this->assertSame('hold', $this->statusOf($confirmed));
        $this->assertSame(app(DeskService::class)->preorderReasonId(), (int) $confirmed->fresh()->hold_reason_id);
        $this->assertEquals(3, $onLine($confirmed));
        $this->assertEquals(3, $taken()); // the order still in Call is not counted yet
        $this->assertSame('record_verified', $this->statusOf($inCall));
        $this->assertEquals(0, $onLine($inCall));

        // Confirmed after the call: counted then, and never twice.
        app(OrderStateMachine::class)->transition($inCall->fresh(), 'confirmed', $this->owner(), 'user');
        $this->assertEquals(5, $taken());
        app(\App\Services\Catalog\PreorderLimit::class)->take($confirmed->id);
        app(\App\Services\Catalog\PreorderLimit::class)->take($inCall->id);
        $this->assertEquals(5, $taken());

        // Cancelled: its 3 come back.
        app(OrderStateMachine::class)->transition($confirmed->fresh(), 'cancelled', $this->owner(), 'user', (int) DB::table('status_reasons')->where('reason_type', 'cancel')->value('id'), 'T5 TEST');
        $this->assertEquals(2, $taken());

        // With a limit the open orders already fill: counted, and the item is sold out for new pre-orders.
        DB::table('product_variants')->where('id', $this->dates->id)->update(['availability_status' => 'in_stock', 'backorder_taken_qty' => 0, 'backorder_limit_qty' => 4]);
        app(\App\Services\Catalog\PreorderLimit::class)->forget($this->dates->id);
        $big = $this->preorder('01712345723', 4);
        app(\App\Services\Catalog\ProductService::class)->setAvailability([$this->dates->id], 'backorder', $this->owner()->id);
        $this->assertSame('hold', $this->statusOf($big));
        $this->assertEquals(4, $onLine($big));
        $this->assertSame('out_of_stock', $this->dates->fresh()->availability_status);
    }

    public function test_the_tab_counts_read_only_the_ended_orders_of_the_day_and_stay_right(): void
    {
        $wait = $this->preorder('01712345731', 1);
        $old = $this->preorder('01712345732', 1);
        $new = $this->preorder('01712345733', 1);
        DB::table('orders')->where('id', $old->id)->update(['status_id' => OrderStatus::idFor('delivered'), 'updated_at' => now()->subDays(3)]);
        DB::table('orders')->where('id', $new->id)->update(['status_id' => OrderStatus::idFor('delivered'), 'updated_at' => now()]);
        $this->actingAs($this->owner());
        $counts = fn (string $q) => $this->get('/desk?'.$q)->assertOk()->viewData('counts');
        // Open view: what waits whatever its day, and today's ended orders only.
        $this->assertSame(1, $counts('tab=preorder')['preorder']);
        $this->assertSame(1, $counts('tab=preorder')['delivered']);
        $this->assertSame([$new->id], $this->get('/desk?tab=delivered')->viewData('list')->pluck('id')->all());
        // A search finds the old one too; picked dates count by those days.
        $this->assertSame(1, $counts('q='.$old->order_no)['delivered']);
        $this->assertSame(1, $counts('q='.$old->order_no)['found']);
        $this->assertSame(2, $counts('range=30&tab=delivered')['delivered']);
        $this->assertSame(0, $counts('range=yesterday&tab=delivered')['delivered']);
    }
}
