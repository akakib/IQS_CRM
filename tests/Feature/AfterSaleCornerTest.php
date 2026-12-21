<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Orders\AfterSaleService;
use App\Services\Orders\HistoryOrderImport;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderStateMachine;
use App\Services\Orders\RefundService;
use App\Services\Packaging\ReturnService;
use App\Services\PermissionService;
use App\Services\Reports\HomeMoney;
use App\Services\Reports\KpiScorecard;
use App\Services\Reports\SalesReport;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\CustomerSeeder;
use Database\Seeders\OrderConfigSeeder;
use Database\Seeders\PointsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Exchange and refund, the corner cases (owner 2026-12-06): money never goes back twice. One order of four items,
 * A 500, B 400, C 300, D 200 and 70 delivery (1,470), put through every mix of exchange and refund.
 */
class AfterSaleCornerTest extends TestCase
{
    use RefreshDatabase;

    private User $agent;

    private User $manager;

    /** @var array<string, ProductVariant> */
    private array $v = [];

    private AfterSaleService $svc;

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
        foreach (['A' => 500, 'B' => 400, 'C' => 300, 'D' => 200, 'E' => 800] as $n => $p) {
            Product::factory()->withVariant($p, ['sku' => 'T5-'.$n, 'stock_qty' => 10])->create(['name' => 'Item '.$n]);
            $this->v[$n] = ProductVariant::firstWhere('sku', 'T5-'.$n);
        }
        $this->svc = app(AfterSaleService::class);
    }

    /** @param  list<array>|null  $items */
    private function delivered(array $extra = [], string $status = 'delivered', ?array $items = null): Order
    {
        $order = app(OrderService::class)->create($extra + [
            'channel' => 'messenger', 'phone' => '017'.random_int(10000000, 99999999), 'name' => 'T5 TEST', 'address_line' => 'House 1, Dhanmondi',
            'zone_id' => (int) DB::table('delivery_zones')->where('system_key', 'inside_dhaka')->value('id'),
            'items' => $items ?? collect(['A', 'B', 'C', 'D'])->map(fn ($n) => ['variant_id' => $this->v[$n]->id, 'qty' => 1])->all(),
        ], $this->manager);
        $order->forceFill(['moderator_id' => $this->agent->id, 'status_id' => OrderStatus::idFor($status)])->save();

        return $order->fresh();
    }

    private function line(Order $o, string $n): int
    {
        return (int) DB::table('order_items')->where('order_id', $o->id)->where('variant_id', $this->v[$n]->id)->value('id');
    }

    /** @param  list<string>  $names */
    private function lines(Order $o, array $names): array
    {
        return collect($names)->mapWithKeys(fn ($n) => [$this->line($o, $n) => 1])->all();
    }

    /** Asked by the manager (approved at once). Returns the refusal in words, or null when it went through. */
    private function ask(Order $o, array $data): ?string
    {
        session()->forget('errors');
        $response = $this->actingAs($this->manager)->post(route('after-sales.ask', $o), $data + ['reason' => 'problem', 'item_back' => 'back', 'note' => 'T5 TEST']);
        // A refusal in words is a validation error; anything else is a crash and fails the test.
        if ($response->exception && ! $response->exception instanceof ValidationException) {
            throw $response->exception;
        }
        $errors = session('errors');

        return $errors ? implode(' | ', $errors->all()) : null;
    }

    private function exchange(Order $o, array $names, array $extra = []): Order
    {
        $this->assertNull($this->ask($o, $extra + ['kind' => 'exchange', 'we_pay_delivery' => 1, 'items' => $this->lines($o, $names)]));

        return Order::where('exchange_of_id', $o->id)->latest('id')->firstOrFail();
    }

    private function left(Order $o): float
    {
        return $this->svc->refundable($o->fresh());
    }

    private function cancel(Order $x): void
    {
        app(OrderStateMachine::class)->transition($x->fresh(), 'cancelled', $this->manager, 'user', (int) DB::table('status_reasons')->where('reason_type', 'cancel')->value('id'), 'T5 TEST cancel');
    }

    public function test_a_delivered_parcel_the_courier_collected_less_for_says_so_in_red_until_a_payment_covers_it(): void
    {
        // IQ13388: the COD was set to 0 in the courier's panel and the rider was to send the money by bKash.
        $o = $this->delivered();
        $sid = DB::table('shipments')->insertGetId(['order_id' => $o->id, 'courier' => 'steadfast', 'consignment_id' => 'T5TEST1', 'cod_amount' => $o->cod_amount,
            'collected_amount' => 0, 'courier_status' => 'delivered', 'is_active' => true, 'final_at' => now(), 'created_at' => now()->subDay(), 'updated_at' => now()]);
        $o->forceFill(['active_shipment_id' => $sid])->save();
        $cod = number_format((float) $o->cod_amount);
        $this->actingAs($this->manager)->get('/desk?order='.$o->id)->assertOk()->assertSee('Courier collected only ৳0 of COD ৳'.$cod.'. Find where ৳'.$cod.' went.');

        // Found in bKash and put on the order, checked: no longer red.
        $method = (int) DB::table('payment_methods')->where('system_key', 'bkash')->value('id');
        DB::table('order_payments')->insert(['order_id' => $o->id, 'payment_type' => 'advance', 'method_id' => $method, 'amount' => $o->cod_amount,
            'status' => 'verified', 'counts_now' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->get('/desk?order='.$o->id)->assertOk()->assertDontSee('Find where')->assertSee('Courier collected ৳0; the rest came by payment');

        // A parcel collected in full says nothing.
        DB::table('shipments')->where('id', $sid)->update(['collected_amount' => $o->cod_amount]);
        $this->get('/desk?order='.$o->id)->assertOk()->assertDontSee('Courier collected');
    }

    public function test_the_worth_of_exchanged_pieces_cannot_also_be_refunded(): void
    {
        $o = $this->delivered();
        $this->assertEquals(1470, $this->left($o));

        // One, then two, then the last: each is its own new order, and the money left on the first order goes down with it.
        $x1 = $this->exchange($o, ['A']);
        $this->assertEquals([500, 0], [(float) $x1->grand_total, (float) $x1->cod_amount]);
        $this->assertEquals(970, $this->left($o));
        $this->exchange($o, ['B', 'C']);
        $this->assertEquals(270, $this->left($o));
        $this->assertStringContainsString('only 0 left', $this->ask($o, ['kind' => 'exchange', 'items' => $this->lines($o, ['B'])]));
        $x4 = $this->exchange($o, ['D'], ['we_pay_delivery' => 0]);
        $this->assertEquals([270, 70], [(float) $x4->grand_total, (float) $x4->cod_amount]); // the customer pays this one's delivery
        $this->assertEquals(70, $this->left($o));

        // All four were sent again: the whole price cannot go back too. Only the delivery charge is left, once.
        $this->assertStringContainsString('At most ৳70.00', $this->ask($o, ['kind' => 'refund', 'refund_delivery' => 1, 'amount' => 1470, 'item_back' => 'kept']));
        $this->assertNull($this->ask($o, ['kind' => 'refund', 'refund_delivery' => 1, 'amount' => 70, 'item_back' => 'kept']));
        $this->assertEquals(70, (float) $o->fresh()->refund_due);
        $this->assertStringContainsString('already given back', $this->ask($o, ['kind' => 'refund', 'refund_delivery' => 1, 'amount' => 1, 'item_back' => 'kept']));

        // The money of piece A now sits on its exchange order: when that parcel is bad too, it goes back there, once.
        $x1->forceFill(['status_id' => OrderStatus::idFor('delivered')])->save();
        $this->assertEquals(500, $this->left($x1));
        $xl = (int) DB::table('order_items')->where('order_id', $x1->id)->value('id');
        $this->assertStringContainsString('At most ৳500.00', $this->ask($x1, ['kind' => 'refund', 'amount' => 501, 'items' => [$xl => 1]]));
        $this->assertNull($this->ask($x1, ['kind' => 'refund', 'amount' => 500, 'items' => [$xl => 1]]));
        $this->assertEquals([0.0, 0.0], [$this->left($x1), $this->left($o)]);
    }

    public function test_a_refund_is_at_most_what_the_chosen_pieces_were_sold_for(): void
    {
        $o = $this->delivered();
        // D is 200: not 1,400 for it. With the delivery charge ticked, 270.
        $this->assertStringContainsString('At most ৳200.00 can go back for the pieces chosen', $this->ask($o, ['kind' => 'refund', 'amount' => 1400, 'items' => $this->lines($o, ['D'])]));
        $this->assertStringContainsString('At most ৳270.00', $this->ask($o, ['kind' => 'refund', 'refund_delivery' => 1, 'amount' => 271, 'items' => $this->lines($o, ['D'])]));
        $this->assertSame(0, DB::table('after_sales')->count()); // a refused ask leaves nothing behind
        // Less is fine (a part of the price back, the customer keeps it).
        $this->assertNull($this->ask($o, ['kind' => 'refund', 'amount' => 100, 'item_back' => 'kept', 'items' => $this->lines($o, ['D'])]));
        // One, two, then the rest with the delivery: the whole 1,470 and not a taka more.
        $this->assertNull($this->ask($o, ['kind' => 'refund', 'amount' => 500, 'items' => $this->lines($o, ['A'])]));
        $this->assertNull($this->ask($o, ['kind' => 'refund', 'refund_delivery' => 1, 'amount' => 770, 'items' => $this->lines($o, ['B', 'C'])]));
        $this->assertEquals([1370.0, 100.0], [(float) $o->fresh()->refund_due, $this->left($o)]);
        $this->assertStringContainsString('Choose the pieces', $this->ask($o, ['kind' => 'refund', 'amount' => 100, 'item_back' => 'kept']));

        // Exchange two, refund the other two: the rest of the money is only the delivery charge.
        $o = $this->delivered();
        $this->exchange($o, ['A', 'B']);
        $this->assertNull($this->ask($o, ['kind' => 'refund', 'amount' => 500, 'items' => $this->lines($o, ['C', 'D'])]));
        $this->assertEquals(70, $this->left($o));
        $this->assertStringContainsString('At most ৳70.00', $this->ask($o, ['kind' => 'refund', 'refund_delivery' => 1, 'amount' => 970, 'item_back' => 'kept']));
    }

    public function test_an_exchange_parcel_that_never_reached_the_customer_did_not_happen(): void
    {
        $o = $this->delivered();
        $x = $this->exchange($o, ['A']);
        $this->assertEquals(970, $this->left($o));
        $this->actingAs($this->manager)->get(route('after-sales.index', ['tab' => 'back']))->assertSee($o->order_no);

        $this->cancel($x);
        // Nothing is owed on the cancelled parcel (its credit was never cash), the piece is open again and so is its money.
        $this->assertEquals(0, (float) $x->fresh()->refund_due);
        $this->assertEquals(1, $this->svc->openQty($o->fresh())[$this->line($o, 'A')]['open']);
        $this->assertEquals(1470, $this->left($o));
        $this->assertDatabaseHas('order_notes', ['order_id' => $o->id, 'body' => 'Exchange order '.$x->order_no.' did not reach the customer (cancelled or returned): its pieces can be exchanged or refunded again here.']);
        $this->get(route('after-sales.index', ['tab' => 'back']))->assertDontSee($o->order_no);
        $this->get(route('orders.show', $o))->assertSee('new parcel did not reach the customer: can be asked again');
        $this->get(route('refunds.index'))->assertDontSee($x->order_no);

        // Asked again: a second new order, and the first order's money moves once.
        $x2 = $this->exchange($o, ['A']);
        $this->assertNotSame($x->id, $x2->id);
        $this->assertEquals(970, $this->left($o));

        // The same when the courier brings the new parcel back.
        $x2->forceFill(['status_id' => OrderStatus::idFor('returned')])->save();
        app(RefundService::class)->closed($x2->fresh());
        $this->assertEquals([0.0, 1470.0], [(float) $x2->fresh()->refund_due, $this->left($o)]);

        // But once the old piece is back with us, the exchange stands: the customer has neither piece nor money, so the credit is owed.
        $o = $this->delivered();
        $x = $this->exchange($o, ['A']);
        $case = DB::table('after_sales')->where('exchange_order_id', $x->id)->first();
        $this->post(route('after-sales.receive', $case->id), ['lines' => [DB::table('after_sale_items')->where('after_sale_id', $case->id)->value('id') => ['good' => 1]]])->assertSessionHas('success');
        $this->cancel($x);
        $this->assertEquals([500.0, 970.0], [(float) $x->fresh()->refund_due, $this->left($o)]);
        $this->assertEquals(0, $this->svc->openQty($o->fresh())[$this->line($o, 'A')]['open']);
    }

    public function test_a_different_item_costs_or_gives_back_the_true_difference(): void
    {
        $reason = (int) DB::table('status_reasons')->where('reason_type', 'amendment')->value('id');
        $swap = function (Order $x, string $to) use ($reason): Order {
            app(OrderEditor::class)->request($x->fresh(), ['items' => [['variant_id' => $this->v[$to]->id, 'qty' => 1]]], $reason, $this->agent, $x->fresh()->lock_version);

            return $x->fresh();
        };

        // Free delivery stays free when the item is changed. A (500) for D (200): 300 goes back to the customer.
        $o = $this->delivered();
        $x = $swap($this->exchange($o, ['A'], ['change_items' => 1]), 'D');
        $this->assertSame('record_verified', OrderStatus::map()[$x->status_id]['key']);
        $this->assertEquals([0, 200, 0, 300], [(float) $x->delivery_charge, (float) $x->grand_total, (float) $x->cod_amount, (float) $x->refund_due]);
        $this->assertEquals(970, $this->left($o)); // the 500 left the first order whatever it became

        // A (500) for E (800): the customer pays 300 more, nothing for the delivery.
        $o = $this->delivered();
        $x = $swap($this->exchange($o, ['A'], ['change_items' => 1]), 'E');
        $this->assertEquals([0, 800, 300, 0], [(float) $x->delivery_charge, (float) $x->grand_total, (float) $x->cod_amount, (float) $x->refund_due]);

        // The customer pays the delivery: it is charged before and after the change.
        $o = $this->delivered();
        $x = $this->exchange($o, ['A'], ['change_items' => 1, 'we_pay_delivery' => 0]);
        $this->assertEquals([70, 70], [(float) $x->delivery_charge, (float) $x->cod_amount]);
        $x = $swap($x, 'E');
        $this->assertEquals([70, 870, 370], [(float) $x->delivery_charge, (float) $x->grand_total, (float) $x->cod_amount]);

        // The 300 difference cannot go back before the parcel is delivered (owner 2026-12-22); cancelled before it left,
        // nothing was given, so the whole 500 is open again on the first order.
        $o = $this->delivered();
        $x = $swap($this->exchange($o, ['A'], ['change_items' => 1]), 'D');
        $this->actingAs($this->manager)->post(route('refunds.refund', $x), ['amount' => 300, 'method_id' => (int) DB::table('payment_methods')->where('system_key', 'bkash')->value('id'), 'transaction_id' => 'T5TEST02'])->assertSessionHasErrors('amount');
        $this->cancel($x);
        $this->assertEquals([0.0, 1470.0], [(float) $x->fresh()->refund_due, $this->left($o)]);
    }

    public function test_an_exchange_into_a_pre_order_item_waits_in_pre_order_and_goes_when_its_stock_arrives(): void
    {
        // Owner 2026-12-22: the customer gives back one item and takes a pre-order item (e.g. Anjeer) instead.
        $this->v['E']->forceFill(['availability_status' => 'backorder', 'backorder_limit_qty' => 50])->save();
        $o = $this->delivered();
        $x = $this->exchange($o, ['A'], ['change_items' => 1]);
        $reason = (int) DB::table('status_reasons')->where('reason_type', 'amendment')->value('id');
        app(OrderEditor::class)->request($x->fresh(), ['items' => [['variant_id' => $this->v['E']->id, 'qty' => 1]]], $reason, $this->agent, $x->fresh()->lock_version);
        $x = $x->fresh();
        // Dearer (800 for 500): the rider collects only the 300 more, delivery stays free.
        $this->assertEquals([0, 800, 300, 0], [(float) $x->delivery_charge, (float) $x->grand_total, (float) $x->cod_amount, (float) $x->refund_due]);

        // Confirmed: it waits in Pre-order for the item, like any order, and is not booked.
        app(OrderStateMachine::class)->transition($x, 'confirmed', $this->manager, 'user');
        $x = $x->fresh();
        $this->assertSame('hold', OrderStatus::map()[$x->status_id]['key']);
        $this->assertContains((int) $x->hold_reason_id, app(\App\Services\Orders\DeskService::class)->stockWaitReasonIds());
        $this->assertNull($x->active_shipment_id);
        // Listed in Stock arrived, one piece, and it is no new order in the counts (exchange_of_id).
        $waiting = app(\App\Services\Orders\StockArrival::class)->waiting($this->v['E']->product_id);
        $this->assertSame([$x->id], $waiting['rows']->pluck('id')->map(fn ($i) => (int) $i)->all());
        // While it waits it goes as one parcel: an exchange is never parted.
        $this->assertSame('An exchange order goes as one parcel.', app(\App\Services\Orders\SplitDelivery::class)->refusal($x));

        // Stock arrived: it goes on (confirmed, ready for booking) and keeps its money as it was.
        $this->actingAs($this->manager)->post(route('desk.stock-arrived', $this->v['E']->product_id), ['came' => [$this->v['E']->id => 1], 'orders' => [$x->id]])->assertSessionHasNoErrors();
        $x = $x->fresh();
        $this->assertNotSame('hold', OrderStatus::map()[$x->status_id]['key']);
        $this->assertEquals([800, 300], [(float) $x->grand_total, (float) $x->cod_amount]);
    }

    public function test_a_different_item_picked_in_the_popup_goes_at_once_and_the_difference_is_collected_or_given_back(): void
    {
        // Owner 2026-12-22: Anjeer 2 kg was ordered, 1 kg comes back and the customer takes Dates instead, in one step.
        $key = fn (Order $x) => OrderStatus::map()[$x->fresh()->status_id]['key'];

        // Cheaper (A 500 for D 200): confirmed at once, D on the new order, nothing to collect, 300 back to the customer.
        $o = $this->delivered();
        $x = $this->exchange($o, ['A'], ['change_items' => 1, 'instead' => [['variant_id' => $this->v['D']->id, 'qty' => 1]]]);
        $this->assertContains($key($x), ['confirmed', 'ready_for_packaging']); // confirmed, on to booking
        $this->assertSame([$this->v['D']->id], DB::table('order_items')->where('order_id', $x->id)->pluck('variant_id')->map(fn ($i) => (int) $i)->all());
        $this->assertEquals([0, 200, 0, 300], [(float) $x->delivery_charge, (float) $x->grand_total, (float) $x->cod_amount, (float) $x->refund_due]);
        $this->assertEquals(500.0, (float) DB::table('after_sales')->where('exchange_order_id', $x->id)->value('amount'));
        $this->assertEquals(970, $this->left($o)); // the 500 left the first order, as with any exchange
        $this->assertFalse((bool) DB::table('after_sales')->where('exchange_order_id', $x->id)->value('change_items'));
        $this->assertStringContainsString('for: Item D × 1', $this->svc->itemsText((int) DB::table('after_sales')->where('exchange_order_id', $x->id)->value('id')));

        // Dearer (A 500 for E 800, 2 pieces of A for 1 E + 1 D): the rider collects only the difference.
        $o = $this->delivered();
        $x = $this->exchange($o, ['A'], ['change_items' => 1, 'instead' => [['variant_id' => $this->v['E']->id, 'qty' => 1]]]);
        $this->assertEquals([0, 800, 300, 0], [(float) $x->delivery_charge, (float) $x->grand_total, (float) $x->cod_amount, (float) $x->refund_due]);

        // The customer pays the delivery: it is collected on top.
        $o = $this->delivered();
        $x = $this->exchange($o, ['A'], ['change_items' => 1, 'we_pay_delivery' => 0, 'instead' => [['variant_id' => $this->v['E']->id, 'qty' => 1]]]);
        $this->assertGreaterThan(0, (float) $x->delivery_charge);
        $this->assertEquals(300 + (float) $x->delivery_charge, (float) $x->cod_amount);

        // Items picked while 'different item' is not ticked stay extra items, paid on top, the pieces go again.
        $o = $this->delivered();
        $x = $this->exchange($o, ['A'], ['instead' => [['variant_id' => $this->v['D']->id, 'qty' => 1]]]);
        $this->assertSame([$this->v['A']->id], DB::table('order_items')->where('order_id', $x->id)->pluck('variant_id')->map(fn ($i) => (int) $i)->all());

        // Ticked with nothing picked: as before, it waits at Record verified to be changed.
        $o = $this->delivered();
        $x = $this->exchange($o, ['A'], ['change_items' => 1]);
        $this->assertSame('record_verified', $key($x));

        // An item out of stock is refused in words and nothing is asked.
        $o = $this->delivered();
        $this->v['D']->forceFill(['availability_status' => 'out_of_stock'])->save();
        $this->assertStringContainsString('is out of stock', (string) $this->ask($o, ['kind' => 'exchange', 'change_items' => 1, 'items' => $this->lines($o, ['A']), 'instead' => [['variant_id' => $this->v['D']->id, 'qty' => 1]]]));
        $this->assertSame(0, DB::table('after_sales')->where('order_id', $o->id)->count());
        $this->v['D']->forceFill(['availability_status' => 'in_stock'])->save();

        // A moderator asks: it waits for a manager, and on approval the item picked is on the new order, confirmed.
        $o = $this->delivered();
        $this->actingAs($this->agent)->post(route('after-sales.ask', $o), ['kind' => 'exchange', 'reason' => 'problem', 'item_back' => 'back', 'note' => 'T5 TEST',
            'we_pay_delivery' => 1, 'change_items' => 1, 'items' => $this->lines($o, ['A']), 'instead' => [['variant_id' => $this->v['D']->id, 'qty' => 2]]])->assertSessionHasNoErrors();
        $id = (int) DB::table('after_sales')->where('order_id', $o->id)->value('id');
        $x = $this->svc->decide($id, true, $this->manager);
        $this->assertContains($key($x), ['confirmed', 'ready_for_packaging']); // confirmed, on to booking
        $this->assertEquals([400, 0, 100], [(float) $x->fresh()->grand_total, (float) $x->fresh()->cod_amount, (float) $x->fresh()->refund_due]);
    }

    public function test_money_back_on_a_cheaper_exchange_waits_until_the_new_parcel_is_delivered(): void
    {
        // Owner 2026-12-22: A 500 given back for D 200. The 300 is owed, but only once the customer has the new parcel.
        $o = $this->delivered();
        $x = $this->exchange($o, ['A'], ['change_items' => 1, 'instead' => [['variant_id' => $this->v['D']->id, 'qty' => 1]]]);
        $this->assertEquals(300, (float) $x->refund_due);
        $this->assertTrue(RefundService::waitsForDelivery($x));

        // Refunds: listed with a note, not counted as owed, and the server refuses both ways in words.
        $page = $this->actingAs($this->manager)->get(route('refunds.index'))->assertOk();
        $page->assertSee($x->order_no)->assertSee('Exchange parcel not delivered yet');
        $this->assertSame(0, (int) $page->viewData('owedCount')->n);
        $this->actingAs($this->manager)->post(route('refunds.refund', $x), ['amount' => 300, 'method_id' => (int) DB::table('payment_methods')->value('id')])
            ->assertSessionHasErrors(['amount' => $x->order_no.' is an exchange parcel not delivered yet: give the money back once the customer has it.']);
        $this->actingAs($this->manager)->post(route('refunds.credit', $x), ['amount' => 300])->assertSessionHasErrors('amount');
        $this->assertSame(0, DB::table('order_payments')->where('order_id', $x->id)->where('payment_type', 'refund')->count());

        // Delivered: now it can go back.
        $x->forceFill(['status_id' => OrderStatus::idFor('delivered')])->save();
        $this->assertFalse(RefundService::waitsForDelivery($x->fresh()));
        $this->assertSame(1, (int) $this->actingAs($this->manager)->get(route('refunds.index'))->viewData('owedCount')->n);
        $this->actingAs($this->manager)->post(route('refunds.refund', $x), ['amount' => 300, 'method_id' => (int) DB::table('payment_methods')->value('id')])->assertSessionHasNoErrors();
        $this->assertEquals(0, (float) $x->fresh()->refund_due);

        // An ordinary order that was paid and cancelled is owed at once, as before.
        $this->assertFalse(RefundService::waitsForDelivery($o->fresh()));
    }

    public function test_a_manager_approving_later_keeps_the_price_asked_and_an_item_gone_out_of_stock_waits_instead_of_blocking(): void
    {
        $key = fn (Order $x) => OrderStatus::map()[$x->fresh()->status_id]['key'];
        $online = (int) DB::table('price_lists')->where('system_key', 'online')->value('id');
        $ask = function (Order $o, array $more = []) {
            $this->actingAs($this->agent)->post(route('after-sales.ask', $o), $more + ['kind' => 'exchange', 'reason' => 'problem', 'item_back' => 'back', 'note' => 'T5 TEST',
                'we_pay_delivery' => 1, 'change_items' => 1, 'items' => $this->lines($o, ['A']), 'instead' => [['variant_id' => $this->v['D']->id, 'qty' => 1]]])->assertSessionHasNoErrors();

            return (int) DB::table('after_sales')->where('order_id', $o->id)->latest('id')->value('id');
        };

        // The price goes up between the ask and the approval: the new order keeps the price the customer was told.
        $o = $this->delivered();
        $id = $ask($o, ['extra' => [['variant_id' => $this->v['C']->id, 'qty' => 1]]]);
        DB::table('variant_prices')->where('price_list_id', $online)->whereIn('variant_id', [$this->v['D']->id, $this->v['C']->id])->update(['regular_price' => 999, 'sale_price' => null]);
        $x = $this->svc->decide($id, true, $this->manager);
        $this->assertEquals([200.0], DB::table('order_items')->where('order_id', $x->id)->pluck('unit_price')->map(fn ($p) => (float) $p)->all());
        $this->assertEquals([200, 0, 300], [(float) $x->fresh()->grand_total, (float) $x->fresh()->cod_amount, (float) $x->fresh()->refund_due]);

        // Not ticked 'different item': the extra item keeps its asked price too.
        $o = $this->delivered();
        DB::table('variant_prices')->where('price_list_id', $online)->where('variant_id', $this->v['C']->id)->update(['regular_price' => 300]);
        $this->actingAs($this->agent)->post(route('after-sales.ask', $o), ['kind' => 'exchange', 'reason' => 'problem', 'item_back' => 'back', 'note' => 'T5 TEST',
            'we_pay_delivery' => 1, 'items' => $this->lines($o, ['A']), 'extra' => [['variant_id' => $this->v['C']->id, 'qty' => 1]]])->assertSessionHasNoErrors();
        $id = (int) DB::table('after_sales')->where('order_id', $o->id)->value('id');
        DB::table('variant_prices')->where('price_list_id', $online)->where('variant_id', $this->v['C']->id)->update(['regular_price' => 999]);
        $x = $this->svc->decide($id, true, $this->manager);
        $this->assertEquals(300.0, (float) DB::table('order_items')->where('order_id', $x->id)->where('variant_id', $this->v['C']->id)->value('unit_price'));
        $this->assertEquals(300, (float) $x->fresh()->cod_amount);

        // The item goes out of stock before the approval: the approval still makes the order, which waits for the item.
        $o = $this->delivered();
        DB::table('variant_prices')->where('price_list_id', $online)->where('variant_id', $this->v['D']->id)->update(['regular_price' => 200]);
        $id = $ask($o);
        $this->v['D']->forceFill(['availability_status' => 'out_of_stock'])->save();
        $x = $this->svc->decide($id, true, $this->manager);
        $this->assertNotNull($x);
        $this->assertContains($key($x), ['hold', 'record_verified']);
        $this->assertNotContains($key($x), ['confirmed', 'ready_for_packaging']); // never booked without the item
    }
    public function test_an_exchange_can_take_more_items_and_the_customer_pays_only_the_extra(): void
    {
        // Owner 2026-12-08 (IQ11741): pieces with a problem come back, and the customer buys one more of A while on
        // the phone. "Which pieces?" stops at what was bought; the extra is picked in the same popup, no Call tab.
        $o = $this->delivered();
        $x = $this->exchange($o, ['A', 'B'], ['we_pay_delivery' => 0, 'extra' => [['variant_id' => $this->v['A']->id, 'qty' => 1]]]);
        // Confirmed by itself, straight on to booking and packaging.
        $this->assertSame(1, DB::table('order_events')->where('order_id', $x->id)->where('to_status_id', OrderStatus::idFor('confirmed'))->count());
        $this->assertEquals([3, 900.0], [(int) DB::table('order_items')->where('order_id', $x->id)->sum('qty'), (float) DB::table('after_sales')->where('exchange_order_id', $x->id)->value('amount')]);
        // The rider collects the extra A (500) and the delivery; the two exchanged pieces stay paid by the exchange.
        $this->assertEquals([1400 + (float) $x->delivery_charge, 500 + (float) $x->delivery_charge], [(float) $x->grand_total, (float) $x->cod_amount]);
        $this->assertGreaterThan(0, (float) $x->delivery_charge);
        $this->assertStringContainsString('plus, paid by the customer: Item A × 1', $this->svc->itemsText((int) DB::table('after_sales')->where('exchange_order_id', $x->id)->value('id')));

        // Free delivery: the rider collects only the extra.
        $o = $this->delivered();
        $x = $this->exchange($o, ['C'], ['extra' => [['variant_id' => $this->v['E']->id, 'qty' => 2]]]);
        $this->assertEquals([0, 1900, 1600], [(float) $x->delivery_charge, (float) $x->grand_total, (float) $x->cod_amount]);

        // An extra item out of stock is refused in words, and nothing is asked.
        $o = $this->delivered();
        $this->v['D']->forceFill(['availability_status' => 'out_of_stock'])->save();
        $this->assertStringContainsString('is out of stock', (string) $this->ask($o, ['kind' => 'exchange', 'items' => $this->lines($o, ['A']), 'extra' => [['variant_id' => $this->v['D']->id, 'qty' => 1]]]));
        $this->assertSame(0, DB::table('after_sales')->where('order_id', $o->id)->count());
        $this->v['D']->forceFill(['availability_status' => 'in_stock'])->save();

        // A moderator asks: the extra waits with the ask and goes on the new order when a manager approves.
        $o = $this->delivered();
        $this->actingAs($this->agent)->post(route('after-sales.ask', $o), ['kind' => 'exchange', 'reason' => 'problem', 'item_back' => 'back', 'note' => 'T5 TEST', 'we_pay_delivery' => 1,
            'items' => $this->lines($o, ['A']), 'extra' => [['variant_id' => $this->v['B']->id, 'qty' => 1]]])->assertSessionHasNoErrors();
        $id = (int) DB::table('after_sales')->where('order_id', $o->id)->value('id');
        $x = $this->svc->decide($id, true, $this->manager);
        $this->assertEquals([900, 400], [(float) $x->grand_total, (float) $x->cod_amount]);
    }

    public function test_a_discounted_order_counts_each_piece_at_what_was_paid_for_it(): void
    {
        // 200 off the whole order: 1,400 of items sold for 1,200, plus 70 delivery.
        $o = $this->delivered(['order_discount' => 200]);
        $this->assertEquals(1270, (float) $o->grand_total);
        $this->assertEquals([428.57, 342.86, 257.14, 171.43], collect($this->svc->openQty($o))->pluck('unit')->all());

        // Piece A was sold for 428.57, not 500.
        $this->assertStringContainsString('At most ৳428.57', $this->ask($o, ['kind' => 'refund', 'amount' => 500, 'items' => $this->lines($o, ['A'])]));
        // All four and the delivery: exactly what was paid.
        $this->assertNull($this->ask($o, ['kind' => 'refund', 'refund_delivery' => 1, 'amount' => 1270, 'items' => $this->lines($o, ['A', 'B', 'C', 'D'])]));
        $this->assertEquals([1270.0, 0.0], [(float) $o->fresh()->refund_due, $this->left($o)]);

        // Exchanged: the new order carries the paid prices, is paid in full by the exchange, and only the delivery is left on the first.
        $o = $this->delivered(['order_discount' => 200]);
        $x = $this->exchange($o, ['A', 'B', 'C', 'D']);
        $this->assertEquals([1200, 1200, 0, 0], [(float) $x->grand_total, (float) $x->advance_verified, (float) $x->cod_amount, (float) $x->refund_due]);
        $this->assertEquals(70, $this->left($o));

        // A discount on one line only: 2 x A for 900 (450 each), B untouched.
        $o = $this->delivered(items: [['variant_id' => $this->v['A']->id, 'qty' => 2, 'line_discount' => 100], ['variant_id' => $this->v['B']->id, 'qty' => 1]]);
        $this->assertEquals([450.0, 400.0], collect($this->svc->openQty($o))->pluck('unit')->all());
        $x = $this->exchange($o, ['A']);
        $this->assertEquals([450, 0], [(float) $x->grand_total, (float) $x->cod_amount]);
        $this->assertEquals((float) $o->grand_total - 450, $this->left($o));
    }

    public function test_a_parcel_delivered_in_part_gives_only_the_kept_pieces(): void
    {
        // The customer kept A and B and paid 970; C and D came back.
        $o = $this->delivered(status: 'partial_delivered');
        $o->forceFill(['active_shipment_id' => DB::table('shipments')->insertGetId(['order_id' => $o->id, 'courier' => 'steadfast', 'consignment_id' => '900001',
            'cod_amount' => 1470, 'collected_amount' => 970, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()])])->save();

        // Until the returned pieces are received nobody knows which were kept: refused in words, and the order says why.
        $this->assertStringContainsString('Receive them on Returns first', $this->ask($o, ['kind' => 'exchange', 'items' => $this->lines($o, ['C'])]));
        $this->actingAs($this->manager)->get(route('orders.show', $o))->assertSee('receive the returned pieces on Returns first')->assertDontSee('What does the customer get?');

        app(ReturnService::class)->receive($o->fresh(), [$this->line($o, 'A') => 'kept', $this->line($o, 'B') => 'kept', $this->line($o, 'C') => 'good', $this->line($o, 'D') => 'good'], $this->manager);
        $this->assertEquals([1, 1, 0, 0], collect($this->svc->openQty($o->fresh()))->pluck('open')->all());
        $this->assertStringContainsString('only 0 left', $this->ask($o, ['kind' => 'exchange', 'items' => $this->lines($o, ['C'])]));

        // A is sent again (500 leaves the 970), B and the delivery go back as money: nothing is left.
        $this->exchange($o, ['A']);
        $this->assertEquals(470, $this->left($o));
        $this->assertNull($this->ask($o, ['kind' => 'refund', 'refund_delivery' => 1, 'amount' => 470, 'items' => $this->lines($o, ['B'])]));
        $this->assertEquals(0, $this->left($o));
    }

    public function test_an_exchange_of_an_exchange_and_two_asks_at_once(): void
    {
        // The second parcel was bad too: a third is sent, and the money moves on with it.
        $o = $this->delivered();
        $x = $this->exchange($o, ['A']);
        $x->forceFill(['status_id' => OrderStatus::idFor('delivered')])->save();
        $x2 = $this->exchange($x->fresh(), ['A']);
        $this->assertEquals([500, 0], [(float) $x2->grand_total, (float) $x2->cod_amount]);
        $this->assertEquals([970.0, 0.0], [$this->left($o), $this->left($x)]);

        // A moderator's exchange still waiting for a manager already holds its money: a refund of everything is refused meanwhile.
        $o = $this->delivered();
        $this->actingAs($this->agent)->post(route('after-sales.ask', $o), ['kind' => 'exchange', 'reason' => 'problem', 'item_back' => 'back', 'note' => 'T5 TEST', 'items' => $this->lines($o, ['A', 'B'])])->assertSessionHas('success');
        $this->assertEquals(570, $this->left($o));
        // Not approved: the pieces and the money are free again.
        $this->actingAs($this->manager)->post(route('after-sales.decide', DB::table('after_sales')->where('order_id', $o->id)->value('id')), ['approve' => 0]);
        $this->assertEquals(1470, $this->left($o));
    }

    public function test_an_order_from_before_the_crm_is_exchanged_by_putting_real_products_on_the_new_order(): void
    {
        // Brought in from the old system: one stand-in line, its words in the name, the whole 580 (delivery inside) as its price.
        Product::factory()->withVariant(0, ['sku' => HistoryOrderImport::PLACEHOLDER_SKU, 'stock_qty' => 0])->create(['name' => 'Imported from Steadfast']);
        $standIn = ProductVariant::firstWhere('sku', HistoryOrderImport::PLACEHOLDER_SKU);
        $o = $this->delivered(['keep_prices' => true, 'delivery_charge' => 0], items: [['variant_id' => $standIn->id, 'qty' => 1, 'unit_price' => 580]]);
        $o->forceFill(['imported_at' => now(), 'order_no' => 'S900001'])->save();
        DB::table('order_items')->where('order_id', $o->id)->update(['name_snapshot' => 'afgani anjir 100 gram']);
        $line = (int) DB::table('order_items')->where('order_id', $o->id)->value('id');

        // The popup says so and leaves no choice; without the tick it still waits (it is never confirmed by itself).
        $this->actingAs($this->manager)->get(route('orders.show', $o))->assertSee('This order is from before T5 CRM')->assertDontSee('Customer wants a different item or size');
        $this->assertNull($this->ask($o, ['kind' => 'exchange', 'we_pay_delivery' => 1, 'items' => [$line => 1]]));
        $x = Order::where('exchange_of_id', $o->id)->firstOrFail();
        $this->assertSame('record_verified', OrderStatus::map()[$x->status_id]['key']);
        $this->assertTrue((bool) DB::table('after_sales')->where('exchange_order_id', $x->id)->value('change_items'));
        $this->assertDatabaseHas('order_notes', ['order_id' => $x->id, 'body' => 'The first order is from before T5 CRM, so its line (afgani anjir 100 gram) is not a product: put the real products on this order with Edit order, remove that line, then confirm. ৳580 of the old parcel pays for it.']);

        // Nobody can pack a stand-in line: confirming is refused in words until the real product is on it.
        try {
            app(OrderStateMachine::class)->transition($x->fresh(), 'confirmed', $this->manager, 'user');
            $this->fail('A stand-in line was confirmed.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Put the real products on it with Edit order', $e->errors()['status'][0]);
        }
        app(OrderEditor::class)->request($x->fresh(), ['items' => [['variant_id' => $this->v['A']->id, 'qty' => 1]]], (int) DB::table('status_reasons')->where('reason_type', 'amendment')->value('id'), $this->manager, $x->fresh()->lock_version);
        app(OrderStateMachine::class)->transition($x->fresh(), 'confirmed', $this->manager, 'user');
        $x = $x->fresh();
        $this->assertNotSame('record_verified', OrderStatus::map()[$x->status_id]['key']);
        // A is 500, the old parcel was 580 with its delivery inside: 80 shows as owed, for a manager to judge.
        $this->assertEquals([500, 0, 80], [(float) $x->grand_total, (float) $x->cod_amount, (float) $x->refund_due]);

        // A refund of the old order needs none of this: at most its whole price.
        $o2 = $this->delivered(['keep_prices' => true, 'delivery_charge' => 0], items: [['variant_id' => $standIn->id, 'qty' => 1, 'unit_price' => 580]]);
        $o2->forceFill(['imported_at' => now(), 'order_no' => 'S900002'])->save();
        $l2 = (int) DB::table('order_items')->where('order_id', $o2->id)->value('id');
        $this->assertStringContainsString('At most ৳580.00', $this->ask($o2, ['kind' => 'refund', 'amount' => 600, 'items' => [$l2 => 1]]));
        $this->assertNull($this->ask($o2, ['kind' => 'refund', 'amount' => 580, 'items' => [$l2 => 1]]));
    }

    public function test_an_old_order_is_exchanged_or_refunded_in_taka_and_the_rest_stays_open(): void
    {
        Product::factory()->withVariant(0, ['sku' => HistoryOrderImport::PLACEHOLDER_SKU, 'stock_qty' => 0])->create(['name' => 'Imported from Steadfast']);
        $standIn = ProductVariant::firstWhere('sku', HistoryOrderImport::PLACEHOLDER_SKU);
        $o = $this->delivered(['keep_prices' => true, 'delivery_charge' => 0], items: [['variant_id' => $standIn->id, 'qty' => 1, 'unit_price' => 580]]);
        $o->forceFill(['imported_at' => now(), 'order_no' => 'S900003'])->save();
        $line = (int) DB::table('order_items')->where('order_id', $o->id)->value('id');
        $this->actingAs($this->manager)->get(route('orders.show', $o))->assertSee('Price of what is exchanged')->assertSee('৳580.00 left of this old parcel');

        // The 580 had the delivery charge inside: the products were 500, so 500 is typed and the new order is paid 500.
        $this->assertNull($this->ask($o, ['kind' => 'exchange', 'we_pay_delivery' => 1, 'worth' => 500, 'items' => [$line => 1]]));
        $x = Order::where('exchange_of_id', $o->id)->firstOrFail();
        $this->assertEquals([500, 500, 0], [(float) $x->grand_total, (float) $x->advance_verified, (float) $x->cod_amount]);
        app(OrderEditor::class)->request($x->fresh(), ['items' => [['variant_id' => $this->v['A']->id, 'qty' => 1]]], (int) DB::table('status_reasons')->where('reason_type', 'amendment')->value('id'), $this->manager, $x->fresh()->lock_version);
        app(OrderStateMachine::class)->transition($x->fresh(), 'confirmed', $this->manager, 'user');
        // The real product is 500 too: nothing to pay, nothing shown as owed.
        $this->assertEquals([500, 0, 0], [(float) $x->fresh()->grand_total, (float) $x->fresh()->cod_amount, (float) $x->fresh()->refund_due]);

        // 80 of the old parcel is still open, in money: not more than that, and it can go back.
        $this->assertEquals(80, $this->left($o));
        $this->get(route('orders.show', $o))->assertSee('৳80.00 left of this old parcel');
        $this->assertStringContainsString('At most ৳80.00 is left of this old parcel', $this->ask($o, ['kind' => 'exchange', 'we_pay_delivery' => 1, 'worth' => 100, 'items' => [$line => 1]]));
        $this->assertNull($this->ask($o, ['kind' => 'refund', 'amount' => 80, 'items' => [$line => 1]]));
        $this->assertEquals(0, $this->left($o));
        $this->assertEquals(0, collect($this->svc->openQty($o->fresh()))->sum('open'));
    }

    public function test_old_pieces_that_still_come_back_after_the_new_parcel_failed_make_the_exchange_stand(): void
    {
        $o = $this->delivered();
        $x = $this->exchange($o, ['A']);
        $this->cancel($x);
        $case = (int) DB::table('after_sales')->where('exchange_order_id', $x->id)->value('id');
        $item = (int) DB::table('after_sale_items')->where('after_sale_id', $case)->value('id');
        $this->actingAs($this->manager)->get(route('after-sales.index', ['tab' => 'all']))->assertSee('The new parcel did not reach the customer, so nothing is awaited.');

        // The rider brought the old piece anyway: the customer gave it and got nothing, so its price is owed.
        $this->post(route('after-sales.receive', $case), ['lines' => [$item => ['good' => 1, 'damaged' => 0]]])->assertSessionHas('success');
        $this->assertEquals(0, $this->svc->openQty($o->fresh())[$this->line($o, 'A')]['open']);
        $this->assertEquals(500, (float) $x->fresh()->refund_due);
        $this->assertEquals(970, $this->left($o));
        $this->assertDatabaseHas('order_notes', ['order_id' => $x->id, 'body' => 'The old pieces of '.$o->order_no.' came back although this parcel did not reach the customer: ৳500 is owed to the customer (Payments, Refunds).']);
        $this->assertStringContainsString('only 0 left', $this->ask($o, ['kind' => 'exchange', 'we_pay_delivery' => 1, 'items' => $this->lines($o, ['A'])]));

        // Asked again first: the old case can no longer take the piece, said in words.
        $o2 = $this->delivered();
        $y = $this->exchange($o2, ['A']);
        $this->cancel($y);
        $this->exchange($o2, ['A']);
        $case2 = (int) DB::table('after_sales')->where('exchange_order_id', $y->id)->value('id');
        $item2 = (int) DB::table('after_sale_items')->where('after_sale_id', $case2)->value('id');
        $this->post(route('after-sales.receive', $case2), ['lines' => [$item2 => ['good' => 1, 'damaged' => 0]]])->assertSessionHasErrors('case');
        $this->assertStringContainsString('were asked again', session('errors')->first('case'));
        $this->assertNull(DB::table('after_sales')->where('id', $case2)->value('received_at'));
    }

    public function test_a_cancelled_exchange_is_opened_again_only_while_its_pieces_are_still_free(): void
    {
        $o = $this->delivered();
        $x = $this->exchange($o, ['A']);
        $this->cancel($x);
        $this->assertEquals(1, $this->svc->openQty($o->fresh())[$this->line($o, 'A')]['open']);
        // Cancelled by mistake and opened again (its parcel deleted at the courier): the exchange counts again, and both orders say so.
        DB::table('shipments')->where('order_id', $x->id)->update(['cancelled_at' => now()]);
        $mistake = (int) DB::table('status_reasons')->where('system_key', 'reopen')->value('id');
        app(OrderStateMachine::class)->transition($x->fresh(), 'new', $this->manager, 'user', $mistake);
        $this->assertEquals(0, $this->svc->openQty($o->fresh())[$this->line($o, 'A')]['open']);
        $this->assertEquals(970, $this->left($o));
        $this->assertDatabaseHas('order_notes', ['order_id' => $o->id, 'body' => 'Exchange order '.$x->order_no.' is open again: its pieces count as exchanged once more and cannot be asked again here.']);

        // The piece was asked again after the cancel: opening the first parcel again would send it twice. Refused in words.
        $o2 = $this->delivered();
        $y = $this->exchange($o2, ['A']);
        $this->cancel($y);
        $this->exchange($o2, ['A']);
        DB::table('shipments')->where('order_id', $y->id)->update(['cancelled_at' => now()]);
        try {
            app(OrderStateMachine::class)->transition($y->fresh(), 'new', $this->manager, 'user', $mistake);
            $this->fail('A cancelled exchange whose piece was given again was opened.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('would send the same pieces twice', $e->errors()['status'][0]);
        }
    }

    public function test_an_exchange_parcel_is_no_new_order_in_the_numbers(): void
    {
        $o = $this->delivered();
        $today = today()->toDateString();
        $sales = app(SalesReport::class);
        $arrived = fn () => app(HomeMoney::class)->build($today, $today)['arrived'];
        $this->assertSame(1, $arrived());

        $x = $this->exchange($o, ['A']); // confirmed by itself
        $this->assertSame(1, DB::table('order_events')->where('order_id', $x->id)->where('to_status_id', OrderStatus::idFor('confirmed'))->count());
        // Not one more order that arrived, not a confirmed sale, not one more order of the customer, no duplicate.
        $this->assertSame(1, $arrived());
        $this->assertSame(0, $sales->count('confirmed', $today, $today));
        $sum = $sales->summary($today, $today)['confirmed'];
        $this->assertSame([0, 1, 0.0], [$sum['orders'], $sum['exchange'], $sum['exchange_money']]);
        $this->assertSame(1, (int) DB::table('customers')->where('id', $o->customer_id)->value('orders_count'));
        $this->assertFalse((bool) $x->is_duplicate_flag);
        $kpi = collect(app(KpiScorecard::class)->build($today, $today, 'cohort'));
        $this->assertSame(0, DB::table('orders')->whereNull('exchange_of_id')->where('moderator_id', $this->manager->id)->count()); // the exchange is the manager's only order
        $this->assertStringNotContainsString($x->order_no, json_encode($kpi));

        // A dearer item on an exchange is new money: said beside the number, never hidden.
        $y = $this->exchange($this->delivered(), ['A'], ['change_items' => 1]);
        app(OrderEditor::class)->request($y->fresh(), ['items' => [['variant_id' => $this->v['E']->id, 'qty' => 1]]], (int) DB::table('status_reasons')->where('reason_type', 'amendment')->value('id'), $this->manager, $y->fresh()->lock_version);
        app(OrderStateMachine::class)->transition($y->fresh(), 'confirmed', $this->manager, 'user');
        $sum = $sales->summary($today, $today)['confirmed'];
        $this->assertEquals([0, 2, 300], [$sum['orders'], $sum['exchange'], $sum['exchange_money']]);
    }

    public function test_an_exchange_waiting_for_its_item_says_what_to_do_and_keeps_its_free_delivery_on_the_edit_screen(): void
    {
        $x = $this->exchange($this->delivered(), ['A'], ['change_items' => 1]);
        $this->actingAs($this->manager)->get('/desk?order='.$x->id)->assertOk()
            ->assertSee('Exchange: change the item or size with Edit order, then confirm. No call needed.')->assertDontSee('Call the customer and confirm the order.');
        // The Edit screen keeps the delivery at 0 whatever is put on it; a normal order still follows the delivery rules.
        $this->get(route('orders.edit', $x))->assertOk()->assertSee('if (true) { this.delivery = 0; return }', false)->assertSee('free: an exchange sent at our cost', false);
        $n = $this->delivered(status: 'new');
        $this->get(route('orders.edit', $n))->assertOk()->assertSee('if (false) { this.delivery = 0; return }', false);
    }
}
