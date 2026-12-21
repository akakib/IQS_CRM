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
}
