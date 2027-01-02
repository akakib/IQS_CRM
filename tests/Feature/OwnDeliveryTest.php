<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Courier\BookingService;
use App\Services\Courier\OwnDelivery;
use App\Services\Orders\DeskService;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderStateMachine;
use App\Services\PermissionService;
use App\Services\Reports\HomeMoney;
use App\Services\Reports\OrderProfit;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\CustomerSeeder;
use Database\Seeders\NotificationSeeder;
use Database\Seeders\OrderConfigSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Own delivery (owner 2026-12-23): our own rider takes the order; nothing is booked at the courier. */
class OwnDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private User $boss;

    private User $moderator;

    private ProductVariant $dates;

    protected function setUp(): void
    {
        parent::setUp();
        (new CatalogSeeder)->run();
        (new CustomerSeeder)->run();
        (new OrderConfigSeeder)->run();
        (new RoleSeeder)->run();
        (new NotificationSeeder)->run();
        OrderStatus::forget();
        Product::factory()->withVariant(600, ['sku' => 'DATE', 'shelf_code' => 'B2'])->create(['name' => 'Dates']);
        $this->dates = ProductVariant::firstWhere('sku', 'DATE');
        $this->boss = $this->owner(['name' => 'Boss']);
        $this->moderator = User::factory()->create(['name' => 'Mod']);
        $this->moderator->roles()->attach(DB::table('roles')->where('system_key', 'moderator')->value('id'));
        app(PermissionService::class)->bump();
    }

    private function order(string $phone, string $by = 'own'): Order
    {
        return app(OrderService::class)->create([
            'channel' => 'messenger', 'phone' => $phone, 'name' => 'T5 TEST', 'address_line' => 'Road 1', 'delivery_by' => $by,
            'items' => [['variant_id' => $this->dates->id, 'qty' => 2]],
        ], $this->boss);
    }

    private function booked(string $phone, string $by = 'own'): Order
    {
        $order = $this->order($phone, $by);
        $sm = app(OrderStateMachine::class);
        $sm->transition($order, 'record_verified', null, 'rule');
        $sm->transition($order, 'confirmed', $this->boss);
        app(BookingService::class)->book([$order->id], $this->boss);

        return $order->fresh();
    }

    private function key(Order $o): string
    {
        return OrderStatus::map()[$o->fresh()->status_id]['key'];
    }

    private function packIt(Order $o): void
    {
        $code = DB::table('shipment_labels')->where('order_id', $o->id)->whereNull('voided_at')->value('barcode');
        $this->postJson('/packaging/scan', ['code' => $code])->assertJson(['ok' => true]);
        $this->postJson("/packaging/orders/{$o->id}/pack", ['items' => DB::table('order_items')->where('order_id', $o->id)->pluck('id')->all()])->assertJson(['ok' => true]);
    }

    public function test_an_own_delivery_is_never_sent_to_the_courier_and_goes_all_the_way_to_delivered_with_its_cash(): void
    {
        $this->actingAs($this->boss);
        $own = $this->booked('01811111111');
        $courier = $this->booked('01822222222', 'courier');

        // Its own parcel: courier "own", number OWN-<order no>, a label, Ready for packaging. The other one went to the courier.
        $parcel = DB::table('shipments')->where('order_id', $own->id)->first();
        $this->assertSame(['own', OwnDelivery::PREFIX.$own->order_no, 1], [$parcel->courier, $parcel->consignment_id, (int) $parcel->is_active]);
        $this->assertSame('ready_for_packaging', $this->key($own));
        $this->assertNotSame('own', DB::table('shipments')->where('order_id', $courier->id)->value('courier'));
        $this->assertTrue(DB::table('order_notes')->where('order_id', $own->id)->where('body', 'like', 'Own delivery: nothing booked at the courier%')->exists());
        $this->get("/orders/{$own->id}")->assertOk()->assertSee('our own rider takes this order');

        // Packed as usual: the stock leaves the shelf.
        DB::table('product_variants')->where('id', $this->dates->id)->update(['stock_qty' => 50]);
        $this->packIt($own);
        $this->packIt($courier);
        $this->assertSame('packed', $this->key($own));
        $this->assertTrue(DB::table('stock_movements')->where('order_id', $own->id)->where('reason', 'packed')->exists());

        // The courier's rider never gets it: not in his Ready list, refused at his scan. The courier parcel is.
        $this->post('/handover', ['rider_name' => 'Steadfast Rider']);
        $session = DB::table('handover_sessions')->where('courier', 'steadfast')->value('id');
        $this->get("/handover/{$session}")->assertOk()->assertSee($courier->order_no)
            ->assertViewHas('missing', fn ($m) => ! $m->contains('id', $own->id))->assertViewHas('own', fn ($o) => $o->contains('id', $own->id)); // under Own delivery, never in his Ready list
        $label = DB::table('shipment_labels')->where('order_id', $own->id)->whereNull('voided_at')->value('barcode');
        $this->postJson("/handover/{$session}/scan", ['code' => $label])->assertJson(['ok' => false])->assertJsonFragment(['result' => 'blocked']);
        $this->assertSame('packed', $this->key($own));

        // Own delivery page: To give lists it; giving needs a rider; a courier parcel is refused there.
        $this->get('/own-delivery?tab=ready')->assertOk()->assertSee($own->order_no)->assertDontSee($courier->order_no);
        $this->post('/own-delivery/give', ['order_ids' => [$own->id]])->assertSessionHasErrors('rider_name');
        $this->post('/own-delivery/give', ['order_ids' => [$courier->id], 'rider_name' => 'Jamal'])->assertSessionHas('error');
        $this->assertSame('packed', $this->key($courier));
        $this->post('/own-delivery/give', ['order_ids' => [$own->id], 'rider_name' => 'Jamal', 'rider_phone' => '01700000000'])->assertSessionHas('success');
        $this->assertSame('handed_over', $this->key($own));
        $this->assertSame('Jamal', DB::table('shipments')->where('id', $parcel->id)->value('own_rider_name'));
        $this->assertTrue(DB::table('handover_sessions')->where('courier', 'own')->where('rider_name', 'Jamal')->whereNotNull('closed_at')->exists());
        $this->get('/own-delivery?tab=out')->assertOk()->assertSee($own->order_no)->assertSee('With Jamal');

        // The courier is never asked about it.
        Artisan::call('courier:resync');
        $this->assertSame('handed_over', $this->key($own));
        $this->assertSame(0, DB::table('courier_events')->where('shipment_id', $parcel->id)->count());

        // Rider is back. Another cash than the order's needs a note; the right cash is taken.
        $cod = (float) $own->fresh()->cod_amount;
        $this->post("/own-delivery/{$own->id}/finish", ['outcome' => 'delivered', 'cash' => $cod - 100])->assertSessionHasErrors('note');
        $this->post("/own-delivery/{$own->id}/finish", ['outcome' => 'returned'])->assertSessionHasErrors('reason_id');
        $this->assertSame('handed_over', $this->key($own));
        $this->post("/own-delivery/{$own->id}/finish", ['outcome' => 'delivered', 'cash' => $cod, 'rider_cost' => 80])->assertSessionHas('success');
        $this->assertSame('delivered', $this->key($own));
        $done = DB::table('shipments')->where('id', $parcel->id)->first();
        $this->assertEquals([$cod, 80.0, 'delivered', $this->boss->id], [(float) $done->collected_amount, (float) $done->delivery_charge, $done->courier_status, (int) $done->own_done_by]);
        $this->assertNotNull($done->final_at);
        $this->assertSame($this->boss->id, (int) DB::table('order_events')->where('order_id', $own->id)->where('to_status_id', OrderStatus::idFor('delivered'))->value('user_id'));

        // Money: the cash is ours at once (never "Steadfast will pay", not on COD payouts); profit counts the rider's 80 and no COD fee.
        $money = app(HomeMoney::class)->build(today()->toDateString(), today()->toDateString());
        $this->assertSame(0, (int) $money['atCourier']->n);
        $this->assertSame(0, $this->get('/payments/cod')->assertOk()->viewData('rows')->total());
        $this->assertSame(0, (int) $this->get('/payments/cod')->viewData('waiting')->n);
        $row = DB::query()->fromSub(app(OrderProfit::class)->orders(today()->toDateString(), today()->toDateString()), 'x')->where('x.id', $own->id)->first();
        $this->assertEquals([80.0, 0.0, $cod], [(float) $row->delivery, (float) $row->cod_fee, (float) $row->revenue]);
        $this->get('/own-delivery?tab=done')->assertOk()->assertSee($own->order_no)->assertSee('rider paid ৳80');

        // Pressed by mistake: undone, with the rider again, the cash off; then finished for real as partly delivered.
        $this->post("/own-delivery/{$own->id}/undo")->assertSessionHas('success');
        $this->assertSame('in_transit', $this->key($own));
        $this->assertNull(DB::table('shipments')->where('id', $parcel->id)->value('final_at'));
        $this->post("/own-delivery/{$own->id}/finish", ['outcome' => 'partial_delivered', 'cash' => $cod])->assertSessionHasErrors('cash');
        $this->post("/own-delivery/{$own->id}/finish", ['outcome' => 'partial_delivered', 'cash' => 500])->assertSessionHas('success');
        $this->assertSame('partial_delivered', $this->key($own));
        $this->assertEquals(500.0, (float) DB::table('shipments')->where('id', $parcel->id)->value('collected_amount'));
    }

    public function test_the_packer_gives_a_packed_own_delivery_to_our_rider_from_the_handover_page(): void
    {
        $this->actingAs($this->boss);
        $own = $this->booked('01811111111');
        $courier = $this->booked('01822222222', 'courier');
        $waiting = $this->booked('01833333333');
        DB::table('product_variants')->where('id', $this->dates->id)->update(['stock_qty' => 50]);
        $this->packIt($own);
        $this->packIt($courier);

        // A packer: packaging only, no Own delivery page, no orders of their own.
        $packer = User::factory()->create(['name' => 'T5 TEST Packer']);
        $packer->roles()->attach(DB::table('roles')->where('system_key', 'packaging')->value('id'));
        app(PermissionService::class)->bump();
        $this->actingAs($packer);
        $this->get('/own-delivery')->assertForbidden();

        // Handover lists the packed own parcel under Own delivery with its button; one not packed yet is not there.
        $this->get('/handover')->assertOk()->assertSee($own->order_no)->assertDontSee($waiting->order_no)
            ->assertViewHas('own', fn ($o) => $o->pluck('id')->all() === [$own->id])->assertViewHas('missing', fn ($m) => $m->pluck('id')->all() === [$courier->id]);
        // The dashboard tile and the Ready count say the same number: the courier parcel and the own one.
        $this->assertSame(2, DB::table('orders')->whereIn('status_id', OrderStatus::idsFor(['packed', 'ready_for_pickup']))->count());

        // It needs a rider; a courier parcel and a parcel not packed yet are refused in words.
        $this->post('/handover/own', ['order_id' => $own->id])->assertSessionHasErrors('rider_name');
        $this->post('/handover/own', ['order_id' => $courier->id, 'rider_name' => 'Jamal'])->assertSessionHas('error');
        $this->assertSame('packed', $this->key($courier));
        $this->post('/handover/own', ['order_id' => $waiting->id, 'rider_name' => 'Jamal'])->assertSessionHas('error');
        $this->assertSame('ready_for_packaging', $this->key($waiting));

        // Given: handed over, the rider on the parcel, and it is the managers' to finish on the Own delivery page.
        $this->post('/handover/own', ['order_id' => $own->id, 'rider_name' => 'Jamal', 'rider_phone' => '01700000000'])->assertSessionHas('success');
        $this->assertSame('handed_over', $this->key($own));
        $parcel = DB::table('shipments')->where('id', $own->fresh()->active_shipment_id)->first();
        $this->assertSame(['Jamal', true], [$parcel->own_rider_name, $parcel->own_given_at !== null]);
        $this->assertTrue(DB::table('handover_sessions')->where('courier', 'own')->where('rider_name', 'Jamal')->where('started_by', $packer->id)->whereNotNull('closed_at')->exists());
        $this->get('/handover')->assertOk()->assertViewHas('own', fn ($o) => $o->isEmpty());
        // Twice is refused: it is no longer on the shelf.
        $this->post('/handover/own', ['order_id' => $own->id, 'rider_name' => 'Jamal'])->assertSessionHas('error');

        // The courier rider's scan still refuses an own parcel, and says where to give it.
        $this->actingAs($this->boss);
        $this->packIt($waiting);
        $this->actingAs($packer);
        $this->post('/handover', ['rider_name' => 'Steadfast Rider']);
        $session = DB::table('handover_sessions')->where('courier', 'steadfast')->value('id');
        $label = DB::table('shipment_labels')->where('order_id', $waiting->id)->whereNull('voided_at')->value('barcode');
        $this->postJson("/handover/{$session}/scan", ['code' => $label])->assertJson(['ok' => false])->assertJsonFragment(['result' => 'blocked']);
        $this->get("/handover/{$session}")->assertOk()->assertViewHas('own', fn ($o) => $o->pluck('id')->all() === [$waiting->id]);
        $this->actingAs($this->boss);
        $this->get('/own-delivery?tab=out')->assertOk()->assertSee($own->order_no)->assertSee('With Jamal');
    }

    public function test_returned_needs_its_reason_and_brings_no_cash(): void
    {
        $this->actingAs($this->boss);
        $own = $this->booked('01833333333');
        $this->packIt($own);
        $this->post('/own-delivery/give', ['order_ids' => [$own->id], 'rider_name' => 'Jamal']);
        $unset = DB::table('status_reasons')->where('reason_type', 'return')->where('system_key', 'unclassified')->value('id');
        $this->post("/own-delivery/{$own->id}/finish", ['outcome' => 'returned', 'reason_id' => $unset])->assertSessionHasErrors('reason_id'); // a person says the real reason
        $reason = DB::table('status_reasons')->where('reason_type', 'return')->where('is_active', true)->where(fn ($q) => $q->whereNull('system_key')->orWhere('system_key', '!=', 'unclassified'))->value('id');
        $this->post("/own-delivery/{$own->id}/finish", ['outcome' => 'returned', 'cash' => 900, 'reason_id' => $reason])->assertSessionHas('success');
        $this->assertSame('returned', $this->key($own));
        $s = DB::table('shipments')->where('order_id', $own->id)->first();
        $this->assertEquals([0.0, 'cancelled'], [(float) $s->collected_amount, $s->courier_status]);
        $this->assertSame((int) $reason, (int) DB::table('order_events')->where('order_id', $own->id)->where('to_status_id', OrderStatus::idFor('returned'))->value('reason_id'));
        // Finished: it cannot be finished twice, and a return is not undone here.
        $this->post("/own-delivery/{$own->id}/finish", ['outcome' => 'delivered', 'cash' => 1])->assertSessionHasErrors('order');
        $this->post("/own-delivery/{$own->id}/undo")->assertSessionHasErrors('order');
        // Not given to a rider yet: it cannot be finished.
        $other = $this->booked('01844444444');
        $this->post("/own-delivery/{$other->id}/finish", ['outcome' => 'delivered', 'cash' => 1])->assertSessionHasErrors('order');
    }

    public function test_who_delivers_is_chosen_by_a_manager_before_the_parcel_exists(): void
    {
        // New order form: someone without the permission (a packer) has no choice and is refused; a moderator and the owner choose it.
        $payload = ['channel' => 'messenger', 'ad_source' => array_key_first(Order::SOURCES), 'phone' => '01855555555', 'name' => 'T5 TEST', 'address_line' => 'Road 2',
            'items' => [['variant_id' => $this->dates->id, 'qty' => 1]], 'delivery_by' => 'own'];
        $plain = User::factory()->create(['name' => 'Plain']);
        $role = \App\Models\Role::create(['name' => 'Order taker', 'system_key' => null]);
        foreach (['orders.view' => 'all', 'orders.create' => 'all'] as $key => $scope) {
            DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission_id' => DB::table('permissions')->where('key', $key)->value('id'), 'data_scope' => $scope]);
        }
        $plain->roles()->attach($role->id);
        app(PermissionService::class)->bump();
        $this->actingAs($plain)->get('/orders/create')->assertOk()->assertDontSee('Own delivery (our rider)');
        $this->post('/orders', $payload)->assertSessionHasErrors('delivery_by');
        $this->assertSame(0, Order::count());
        $this->actingAs($this->moderator)->get('/orders/create')->assertOk()->assertSee('Own delivery (our rider)');
        $this->post('/orders', $payload)->assertSessionHasNoErrors();
        $made = Order::firstOrFail();
        $this->assertSame('own', $made->delivery_by);
        $this->actingAs($this->boss)->get('/orders/create')->assertOk()->assertSee('Own delivery (our rider)');

        // On the order page: switched to the courier and back while it has no parcel; a moderator may not.
        $order = $this->order('01866666666', 'courier');
        // A moderator: only on an order they hold.
        $this->actingAs($this->moderator)->post("/orders/{$order->id}/delivery-by", ['delivery_by' => 'own'])->assertForbidden();
        $this->actingAs($plain)->post("/orders/{$order->id}/delivery-by", ['delivery_by' => 'own'])->assertForbidden();
        $this->assertSame('courier', $order->fresh()->delivery_by);
        DB::table('orders')->where('id', $order->id)->update(['moderator_id' => $this->moderator->id]);
        $this->actingAs($this->moderator)->post("/orders/{$order->id}/delivery-by", ['delivery_by' => 'own'])->assertSessionHas('success');
        $this->post("/orders/{$order->id}/delivery-by", ['delivery_by' => 'courier'])->assertSessionHas('success');
        $this->actingAs($this->boss)->get("/orders/{$order->id}")->assertOk()->assertSee('Our own rider can take it.');
        $this->post("/orders/{$order->id}/delivery-by", ['delivery_by' => 'own'])->assertSessionHas('success');
        $this->assertSame('own', $order->fresh()->delivery_by);
        $this->assertTrue(DB::table('order_notes')->where('order_id', $order->id)->where('body', 'like', 'Delivery changed to Own delivery%')->exists());

    }

    public function test_a_booked_order_changes_to_own_delivery_and_back_with_a_new_label_and_the_old_parcel_to_delete(): void
    {
        $this->actingAs($this->boss);
        $order = $this->booked('01877777777', 'courier');
        DB::table('orders')->where('id', $order->id)->update(['moderator_id' => $this->moderator->id]);
        $old = DB::table('shipments')->where('order_id', $order->id)->first();
        $oldLabel = DB::table('shipment_labels')->where('order_id', $order->id)->whereNull('voided_at')->value('barcode');
        $this->get("/orders/{$order->id}")->assertOk()->assertSee('Booked at the courier (CN '.$old->consignment_id.')');

        // The moderator who holds it, before any packer touched it: Own delivery. A new parcel and label, the same step.
        $this->actingAs($this->moderator)->post("/orders/{$order->id}/delivery-by", ['delivery_by' => 'own'])->assertSessionHas('success');
        $order = $order->fresh();
        $parcel = DB::table('shipments')->where('id', $order->active_shipment_id)->first();
        $this->assertSame(['own', 'own', OwnDelivery::PREFIX.$order->order_no, 'ready_for_packaging'], [$order->delivery_by, $parcel->courier, $parcel->consignment_id, $this->key($order)]);
        $left = DB::table('shipments')->where('id', $old->id)->first();
        $this->assertSame([0, true, true], [(int) $left->is_active, $left->delete_asked_at !== null, $left->cancelled_at === null]);
        $newLabel = DB::table('shipment_labels')->where('order_id', $order->id)->whereNull('voided_at')->value('barcode');
        $this->assertNotSame($oldLabel, $newLabel);
        $this->assertNotNull(DB::table('shipment_labels')->where('barcode', $oldLabel)->value('voided_at'));
        // In the history, with who did it; the old parcel waits to be deleted at the courier; the people are told.
        $note = DB::table('order_notes')->where('order_id', $order->id)->where('body', 'like', 'Changed to Own delivery after booking by Mod.%')->first();
        $this->assertSame($this->moderator->id, (int) $note->user_id);
        $this->assertStringContainsString('CN '.$old->consignment_id, $note->body);
        $this->assertEqualsCanonicalizing([$this->boss->id, $this->moderator->id], DB::table('app_notifications')->where('title', 'Delete '.$order->order_no.' at the courier')->pluck('user_id')->map(fn ($id) => (int) $id)->all());
        $this->actingAs($this->boss)->get("/orders/{$order->id}")->assertOk()->assertSee('changed to Own delivery after booking')->assertSee('CN '.$old->consignment_id)->assertSee('Changed to Own delivery after booking by Mod.');
        $this->get('/own-delivery?tab=waiting')->assertOk()->assertSee($order->order_no);

        // Back to the courier: not while its old parcel still stands there.
        $this->post("/orders/{$order->id}/delivery-by", ['delivery_by' => 'courier'])->assertSessionHasErrors('delivery_by');
        $this->assertSame('own', $order->fresh()->delivery_by);
        $this->post("/orders/{$order->id}/courier-cancelled")->assertSessionHas('success');
        $this->assertNotNull(DB::table('shipments')->where('id', $old->id)->value('cancelled_at'));
        $this->assertSame($order->active_shipment_id, $order->fresh()->active_shipment_id); // the own parcel is not touched by it
        $this->get("/orders/{$order->id}")->assertOk()->assertDontSee('changed to Own delivery after booking');

        // The courier refuses: nothing changes and the reason is said.
        \Illuminate\Support\Facades\Cache::put('fake-courier:fail', 'temporary');
        $this->post("/orders/{$order->id}/delivery-by", ['delivery_by' => 'courier'])->assertSessionHasErrors('delivery_by');
        $this->assertSame(['own', $order->active_shipment_id], [$order->fresh()->delivery_by, $order->fresh()->active_shipment_id]);
        $this->assertSame($newLabel, DB::table('shipment_labels')->where('order_id', $order->id)->whereNull('voided_at')->value('barcode'));

        // It answers: booked at the courier now (a new invoice, the first one was deleted there), a new label, the own parcel closed.
        $this->post("/orders/{$order->id}/delivery-by", ['delivery_by' => 'courier'])->assertSessionHas('success');
        $order = $order->fresh();
        $third = DB::table('shipments')->where('id', $order->active_shipment_id)->first();
        $this->assertSame(['courier', 'ready_for_packaging'], [$order->delivery_by, $this->key($order)]);
        $this->assertNotSame('own', $third->courier);
        $this->assertNotNull(DB::table('shipments')->where('id', $parcel->id)->value('cancelled_at'));
        $this->assertNotSame($newLabel, DB::table('shipment_labels')->where('order_id', $order->id)->whereNull('voided_at')->value('barcode'));
        $this->assertTrue(DB::table('order_notes')->where('order_id', $order->id)->where('body', 'like', 'Changed from Own delivery to the courier after booking by Boss.%')->exists());
        $this->assertNull(app(OrderService::class)->replacedCourierParcel($order));
        $this->assertSame(0, $this->get('/own-delivery?tab=waiting')->assertOk()->viewData('rows')->total());
    }

    public function test_a_packed_or_handed_over_courier_order_changes_to_own_delivery_by_a_manager_and_is_finished_by_our_rider(): void
    {
        $packer = User::factory()->create(['name' => 'Packer']);
        $packer->roles()->attach(DB::table('roles')->where('system_key', 'packaging')->value('id'));
        app(PermissionService::class)->bump();
        $this->actingAs($this->boss);
        $order = $this->booked('01833333331', 'courier');
        DB::table('orders')->where('id', $order->id)->update(['moderator_id' => $this->moderator->id]);
        $this->packIt($order);
        $stock = DB::table('stock_movements')->where('reference_id', $order->id)->count();

        // Packed: the moderator asks a manager (the rule of Booked by mistake); the manager changes it, it stays Packed.
        $this->actingAs($this->moderator)->post("/orders/{$order->id}/delivery-by", ['delivery_by' => 'own'])->assertSessionHasErrors('delivery_by');
        $this->assertSame('courier', $order->fresh()->delivery_by);
        $this->actingAs($this->boss)->post("/orders/{$order->id}/delivery-by", ['delivery_by' => 'own'])->assertSessionHas('success');
        $this->assertSame(['own', 'packed'], [$order->fresh()->delivery_by, $this->key($order)]);
        $this->assertSame($stock, DB::table('stock_movements')->where('reference_id', $order->id)->count()); // the stock is not moved again
        $this->assertTrue(DB::table('app_notifications')->where('title', $order->order_no.' now goes with Own delivery: replace the label')->where('user_id', $packer->id)->exists());
        $this->get('/own-delivery?tab=ready')->assertOk()->assertSee($order->order_no);
        $this->post('/own-delivery/give', ['order_ids' => [$order->id], 'rider_name' => 'Jamal'])->assertSessionHas('success');
        $this->post("/own-delivery/{$order->id}/finish", ['outcome' => 'delivered', 'cash' => (float) $order->fresh()->cod_amount])->assertSessionHas('success');
        $this->assertSame('delivered', $this->key($order));

        // Handed over (scanned out here, still with us): it is with our rider at once, and finished on the Own delivery page.
        $out = $this->booked('01833333332', 'courier');
        $this->packIt($out);
        $sm = app(OrderStateMachine::class);
        $sm->transition($out->fresh(), 'ready_for_pickup', $this->boss, 'scan');
        $sm->transition($out->fresh(), 'handed_over', $this->boss, 'scan');
        $cn = DB::table('shipments')->where('id', $out->fresh()->active_shipment_id)->value('consignment_id');
        $this->post("/orders/{$out->id}/delivery-by", ['delivery_by' => 'own'])->assertSessionHas('success');
        $out = $out->fresh();
        $parcel = DB::table('shipments')->where('id', $out->active_shipment_id)->first();
        $this->assertSame(['own', 'handed_over', true], [$parcel->courier, $this->key($out), $parcel->own_given_at !== null]);
        $this->get('/own-delivery?tab=out')->assertOk()->assertSee($out->order_no);
        // The courier itself says the old parcel is cancelled: that is the Deleted step, the own parcel is not touched.
        $this->assertNotNull(app(OrderService::class)->replacedCourierParcel($out));
        app(\App\Services\Courier\CourierUpdateProcessor::class)->apply(new \App\Services\Courier\Data\CourierUpdate(type: 'delivery_status', consignmentId: (string) $cn, invoice: $out->order_no, status: 'cancelled'));
        $this->assertNull(app(OrderService::class)->replacedCourierParcel($out));
        $this->assertSame('handed_over', $this->key($out));
        $this->post("/own-delivery/{$out->id}/finish", ['outcome' => 'delivered', 'cash' => (float) $out->cod_amount])->assertSessionHas('success');
        $this->assertSame('delivered', $this->key($out));
        // Our rider has it: it cannot go to the courier from here.
        $mine = $this->booked('01833333333');
        $this->packIt($mine);
        $this->post('/own-delivery/give', ['order_ids' => [$mine->id], 'rider_name' => 'Jamal'])->assertSessionHas('success');
        $this->post("/orders/{$mine->id}/delivery-by", ['delivery_by' => 'courier'])->assertSessionHasErrors('delivery_by');
        $this->assertSame('own', $mine->fresh()->delivery_by);

        // The courier already moves it: not from here.
        $moving = $this->booked('01833333334', 'courier');
        $this->packIt($moving);
        $sm->transition($moving->fresh(), 'in_transit', null, 'system');
        $this->post("/orders/{$moving->id}/delivery-by", ['delivery_by' => 'own'])->assertSessionHasErrors('delivery_by');
        $this->assertSame('courier', $moving->fresh()->delivery_by);
    }

    public function test_cancel_and_take_back_never_wait_for_a_courier_delete(): void
    {
        $this->actingAs($this->boss);
        // Taken back: the parcel is closed by itself and the order can be confirmed (and booked) again at once.
        $own = $this->booked('01888888888');
        app(DeskService::class)->takeBack($own, $this->boss, 'customer wants it tomorrow');
        $own = $own->fresh();
        $this->assertSame('record_verified', $this->key($own));
        $this->assertNull($own->active_shipment_id);
        $this->assertNull($own->taken_back_at);
        $this->assertNull(app(OrderService::class)->pendingCourierCancel($own));
        $this->assertSame(0, DB::table('app_notifications')->where('title', 'Delete '.$own->order_no.' at the courier')->count());
        app(OrderStateMachine::class)->transition($own, 'confirmed', $this->boss);
        app(BookingService::class)->book([$own->id], $this->boss);
        $this->assertSame('ready_for_packaging', $this->key($own));
        $this->assertSame(OwnDelivery::PREFIX.$own->order_no.'-2', DB::table('shipments')->where('order_id', $own->id)->where('is_active', true)->value('consignment_id'));

        // Cancelled after its parcel was made: nothing waits on "Deleted", and it can be reopened.
        $reason = DB::table('status_reasons')->where('reason_type', 'cancel')->where('is_active', true)->whereNull('system_key')->value('id')
            ?? DB::table('status_reasons')->where('reason_type', 'cancel')->where('is_active', true)->where('system_key', '!=', 'fake_order')->value('id');
        app(OrderStateMachine::class)->transition($own->fresh(), 'cancelled', $this->boss, 'user', $reason);
        $this->assertSame('cancelled', $this->key($own));
        $this->assertNull(app(OrderService::class)->pendingCourierCancel($own->fresh()));
        $this->assertNotNull(DB::table('shipments')->where('order_id', $own->id)->orderByDesc('id')->value('cancelled_at'));
    }

    public function test_a_moderator_works_only_the_own_deliveries_they_hold_and_a_manager_all(): void
    {
        $packer = User::factory()->create(['name' => 'Packer']);
        $packer->roles()->attach(DB::table('roles')->where('system_key', 'packaging')->value('id'));
        app(PermissionService::class)->bump();
        $this->actingAs($packer)->get('/own-delivery')->assertForbidden();
        $this->actingAs($this->boss)->get('/own-delivery')->assertOk()->assertSee('No parcel is out with our own rider.');

        $this->actingAs($this->boss);
        $mine = $this->booked('01911111111');
        $other = $this->booked('01922222222');
        $this->packIt($mine);
        $this->packIt($other);
        DB::table('orders')->where('id', $mine->id)->update(['moderator_id' => $this->moderator->id]);
        DB::table('orders')->where('id', $other->id)->update(['moderator_id' => $this->boss->id]);

        // The moderator sees and gives only their own; the other one is left where it was.
        $this->actingAs($this->moderator)->get('/own-delivery?tab=ready')->assertOk()->assertSee($mine->order_no)->assertDontSee($other->order_no);
        $this->post('/own-delivery/give', ['order_ids' => [$mine->id, $other->id], 'rider_name' => 'Jamal'])->assertSessionHas('success');
        $this->assertSame(['handed_over', 'packed'], [$this->key($mine), $this->key($other)]);
        // And finishes only their own.
        $this->actingAs($this->boss)->post('/own-delivery/give', ['order_ids' => [$other->id], 'rider_name' => 'Jamal']);
        $this->actingAs($this->moderator)->post("/own-delivery/{$other->id}/finish", ['outcome' => 'delivered', 'cash' => (float) $other->fresh()->cod_amount])->assertForbidden();
        $this->assertSame('handed_over', $this->key($other));
        $this->post("/own-delivery/{$mine->id}/finish", ['outcome' => 'delivered', 'cash' => (float) $mine->fresh()->cod_amount])->assertSessionHas('success');
        $this->assertSame('delivered', $this->key($mine));
        $this->post("/own-delivery/{$other->id}/undo")->assertForbidden();

        // A manager (the Manager role) sees and works every one.
        $manager = User::factory()->create(['name' => 'Manager']);
        $manager->roles()->attach(DB::table('roles')->where('system_key', 'manager')->value('id'));
        app(PermissionService::class)->bump();
        $this->actingAs($manager)->get('/own-delivery?tab=out')->assertOk()->assertSee($other->order_no);
        $this->post("/own-delivery/{$other->id}/finish", ['outcome' => 'delivered', 'cash' => (float) $other->fresh()->cod_amount])->assertSessionHas('success');
        $this->assertSame('delivered', $this->key($other));
    }
}
