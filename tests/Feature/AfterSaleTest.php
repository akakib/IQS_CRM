<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Orders\OrderService;
use App\Services\PermissionService;
use App\Services\Reports\OrderProfit;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\CustomerSeeder;
use Database\Seeders\OrderConfigSeeder;
use Database\Seeders\PointsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Exchange and refund after delivery (owner 2026-12-05): asked on a delivered order, a manager approves. */
class AfterSaleTest extends TestCase
{
    use RefreshDatabase;

    private User $agent;

    private User $manager;

    private ProductVariant $dates;

    private ProductVariant $honey;

    protected function setUp(): void
    {
        parent::setUp();
        (new CatalogSeeder)->run();
        (new CustomerSeeder)->run();
        (new OrderConfigSeeder)->run();
        (new PointsSeeder)->run();
        Artisan::call('notifications:sync');
        OrderStatus::forget();

        $this->agent = User::factory()->create(['name' => 'Mahim']);
        $this->agent->roles()->attach($this->role(['orders.view' => 'own', 'orders.create', 'orders.edit'], [], 'Moderator')->id);
        $role = $this->role(['orders.view', 'orders.edit', 'orders.approve', 'payments.verify'], [], 'Manager');
        $role->forceFill(['system_key' => 'manager'])->save();
        $this->manager = User::factory()->create(['name' => 'Boss']);
        $this->manager->roles()->attach($role->id);
        app(PermissionService::class)->bump();

        Product::factory()->withVariant(600, ['sku' => 'DATE-500', 'stock_qty' => 10])->create(['name' => 'Dates']);
        Product::factory()->withVariant(400, ['sku' => 'HONEY-250', 'stock_qty' => 10])->create(['name' => 'Honey']);
        $this->dates = ProductVariant::firstWhere('sku', 'DATE-500');
        $this->honey = ProductVariant::firstWhere('sku', 'HONEY-250');
    }

    /** Delivered: 3 dates (1800) + 1 honey (400) + delivery, all collected. */
    private function delivered(): Order
    {
        $order = app(OrderService::class)->create([
            'channel' => 'messenger', 'phone' => '01712345678', 'name' => 'T5 TEST', 'address_line' => 'House 1, Dhanmondi',
            'zone_id' => (int) DB::table('delivery_zones')->where('system_key', 'inside_dhaka')->value('id'),
            'items' => [['variant_id' => $this->dates->id, 'qty' => 3], ['variant_id' => $this->honey->id, 'qty' => 1]],
        ], $this->agent);
        $order->forceFill(['moderator_id' => $this->agent->id, 'status_id' => OrderStatus::idFor('delivered')])->save();

        return $order->fresh();
    }

    private function line(Order $order, ProductVariant $v): int
    {
        return (int) DB::table('order_items')->where('order_id', $order->id)->where('variant_id', $v->id)->value('id');
    }

    public function test_a_moderator_asks_for_an_exchange_and_the_manager_approves_it(): void
    {
        $order = $this->delivered();
        $line = $this->line($order, $this->dates);

        $this->actingAs($this->agent)->post(route('after-sales.ask', $order), [
            'kind' => 'exchange', 'reason' => 'problem', 'item_back' => 'back', 'we_pay_delivery' => 1, 'note' => 'T5 TEST: 2 packets broken', 'items' => [$line => 2],
        ])->assertSessionHas('success');
        $case = DB::table('after_sales')->first();
        $this->assertSame('pending', $case->status);
        $this->assertEquals(1200, (float) $case->amount);
        $this->assertDatabaseHas('app_notifications', ['user_id' => $this->manager->id, 'subject_type' => 'after_sale']);
        // Only 1 more piece of that line can be asked for.
        $this->post(route('after-sales.ask', $order), ['kind' => 'exchange', 'reason' => 'problem', 'item_back' => 'back', 'note' => 'again', 'items' => [$line => 2]])
            ->assertSessionHasErrors('items');

        $this->actingAs($this->manager)->get(route('after-sales.index'))->assertOk()->assertSee($order->order_no)->assertSee('2 packets broken');
        $this->post(route('after-sales.decide', $case->id), ['approve' => 1])->assertSessionHas('success');

        $new = Order::where('exchange_of_id', $order->id)->firstOrFail();
        $this->assertSame('Approved: new order '.$new->order_no.' is confirmed and goes to booking and packaging. No call needed.', session('success'));
        // The customer asked for it: no verification, no call. Approved = confirmed, booked and on its way to packaging.
        $this->assertSame('ready_for_packaging', OrderStatus::map()[$new->status_id]['key']);
        $this->assertSame(1, DB::table('order_events')->where('order_id', $new->id)->where('to_status_id', OrderStatus::idFor('confirmed'))->count());
        $this->assertSame($this->agent->id, $new->moderator_id);
        $this->assertEquals(0, (float) $new->delivery_charge);
        $this->assertEquals(1200, (float) $new->grand_total);
        $this->assertEquals(0, (float) $new->cod_amount); // paid by the exchange, delivery free
        $this->assertEquals(0, (float) $new->refund_due);
        $this->assertSame(0, DB::table('point_ledger')->where('order_id', $new->id)->count());

        // The old pieces come back: 1 good on the shelf, 1 damaged.
        DB::table('product_variants')->where('id', $this->dates->id)->update(['stock_qty' => 5]);
        $before = 5.0;
        $item = DB::table('after_sale_items')->where('after_sale_id', $case->id)->value('id');
        $this->post(route('after-sales.receive', $case->id), ['lines' => [$item => ['good' => 1, 'damaged' => 1]]])->assertSessionHas('success');
        $this->assertEquals($before + 1, (float) $this->dates->fresh()->stock_qty);
        $this->post(route('after-sales.receive', $case->id), ['lines' => [$item => ['good' => 1]]])->assertSessionHasErrors('case');
    }

    public function test_customer_pays_delivery_on_an_exchange_when_chosen(): void
    {
        $order = $this->delivered();
        $this->actingAs($this->manager)->post(route('after-sales.ask', $order), [
            'kind' => 'exchange', 'reason' => 'not_liked', 'item_back' => 'back', 'we_pay_delivery' => 0, 'change_items' => 1, 'note' => 'T5 TEST: wants another', 'items' => [$this->line($order, $this->honey) => 1],
        ])->assertSessionHas('success');

        // A manager's own request is approved at once.
        $new = Order::where('exchange_of_id', $order->id)->firstOrFail();
        $this->assertGreaterThan(0, (float) $new->delivery_charge);
        $this->assertEquals((float) $new->delivery_charge, (float) $new->cod_amount);
        // A different item or size is wanted: it waits for the moderator to change it, then confirm.
        $this->assertSame('record_verified', OrderStatus::map()[$new->status_id]['key']);
        $this->assertStringContainsString('waits in the Call tab', session('success'));
        $this->get(route('orders.show', $order))->assertSee('Customer wants a different item or size');
    }

    public function test_refund_keeping_the_item_waits_on_refunds_and_comes_off_revenue(): void
    {
        $order = $this->delivered();
        $paid = (float) $order->grand_total;
        $this->actingAs($this->agent)->post(route('after-sales.ask', $order), [
            'kind' => 'refund', 'reason' => 'problem', 'item_back' => 'kept', 'refund_delivery' => 1, 'amount' => 450, 'note' => 'T5 TEST: keep it, money back', 'items' => [$this->line($order, $this->honey) => 1],
        ])->assertSessionHas('success');
        $this->assertEquals(0, (float) $order->fresh()->refund_due); // not before a manager approves

        // More than was paid is refused in words.
        $this->post(route('after-sales.ask', $order), ['kind' => 'refund', 'reason' => 'other', 'item_back' => 'kept', 'amount' => $paid, 'note' => 'too much', 'items' => [$this->line($order, $this->dates) => 3]])
            ->assertSessionHasErrors('amount');

        $case = DB::table('after_sales')->first();
        $this->actingAs($this->manager)->post(route('after-sales.decide', $case->id), ['approve' => 1])->assertSessionHas('success');
        $this->assertEquals(450, (float) $order->fresh()->refund_due);
        $this->get(route('refunds.index'))->assertOk()->assertSee($order->order_no);

        $method = (int) DB::table('payment_methods')->where('system_key', 'bkash')->value('id');
        $this->post(route('refunds.refund', $order), ['amount' => 450, 'method_id' => $method, 'transaction_id' => 'T5TEST01'])->assertSessionHas('success');
        $this->assertEquals(0, (float) $order->fresh()->refund_due);

        DB::table('order_events')->insert(['order_id' => $order->id, 'from_status_id' => null, 'to_status_id' => $order->status_id, 'source' => 'system', 'created_at' => now()]);
        $row = app(OrderProfit::class)->orders(now()->toDateString(), now()->toDateString())->get()->firstWhere('id', $order->id);
        $this->assertEquals($paid - 450, (float) $row->revenue);
    }

    public function test_only_delivered_orders_and_not_approved_frees_the_pieces(): void
    {
        $order = $this->delivered();
        $line = $this->line($order, $this->dates);
        $this->actingAs($this->agent)->post(route('after-sales.ask', $order), ['kind' => 'exchange', 'reason' => 'problem', 'item_back' => 'back', 'note' => 'T5 TEST', 'items' => [$line => 3]]);
        $id = DB::table('after_sales')->value('id');
        $this->actingAs($this->manager)->post(route('after-sales.decide', $id), ['approve' => 0])->assertSessionHas('success');
        $this->assertSame(0, Order::where('exchange_of_id', $order->id)->count());
        $this->post(route('after-sales.decide', $id), ['approve' => 1])->assertSessionHasErrors('case');
        // Not approved: the 3 pieces can be asked for again.
        $this->actingAs($this->agent)->post(route('after-sales.ask', $order), ['kind' => 'exchange', 'reason' => 'problem', 'item_back' => 'back', 'note' => 'T5 TEST again', 'items' => [$line => 3]])
            ->assertSessionHas('success');

        $open = $this->delivered();
        $open->forceFill(['status_id' => OrderStatus::idFor('in_transit')])->save();
        $this->post(route('after-sales.ask', $open), ['kind' => 'exchange', 'reason' => 'problem', 'item_back' => 'back', 'note' => 'T5 TEST', 'items' => [$this->line($open, $this->dates) => 1]])
            ->assertSessionHasErrors('order');
        // A moderator cannot open the managers' page.
        $this->get(route('after-sales.index'))->assertForbidden();
    }
}
