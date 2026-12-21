<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Orders\OrderCalculator;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderStateMachine;
use App\Services\Orders\SplitDelivery;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\ConfirmationSeeder;
use Database\Seeders\CustomerSeeder;
use Database\Seeders\OrderConfigSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SplitDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private ProductVariant $nuts;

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
        Product::factory()->withVariant(500, ['sku' => 'T5TEST-NUT', 'weight_g' => 500, 'cost_price' => 350])->create(['name' => 'T5 TEST Nuts']);
        Product::factory()->withVariant(800, ['sku' => 'T5TEST-DATE', 'weight_g' => 1000, 'cost_price' => 600])->create(['name' => 'T5 TEST Dates']);
        $this->nuts = ProductVariant::firstWhere('sku', 'T5TEST-NUT');
        $this->dates = ProductVariant::firstWhere('sku', 'T5TEST-DATE');
        $this->dates->update(['availability_status' => 'backorder', 'backorder_limit_qty' => 10]);
    }

    private function key(Order $order): string
    {
        return OrderStatus::map()[$order->fresh()->status_id]['key'];
    }

    /** 1 nuts (500) + 2 dates (1600) with ৳100 off the order, confirmed: on hold for the dates. */
    private function heldOrder(float $advance = 0): Order
    {
        $order = app(OrderService::class)->create([
            'channel' => 'messenger', 'phone' => '01712345678', 'name' => 'T5 TEST Buyer', 'address_line' => 'Road 1', 'thana' => 'Mirpur',
            'zone_id' => DB::table('delivery_zones')->where('system_key', 'inside_dhaka')->value('id'),
            'items' => [['variant_id' => $this->nuts->id, 'qty' => 1], ['variant_id' => $this->dates->id, 'qty' => 2]],
            'order_discount' => 100,
        ], $this->owner());
        if ($advance) {
            DB::table('order_payments')->insert([
                'order_id' => $order->id, 'payment_type' => 'advance', 'method_id' => DB::table('payment_methods')->value('id'), 'amount' => $advance,
                'status' => 'verified', 'verified_at' => now(), 'received_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            app(OrderCalculator::class)->applyPayments($order->refresh());
        }
        app(OrderStateMachine::class)->transition($order->fresh(), 'record_verified', $this->owner(), 'system');
        app(OrderStateMachine::class)->transition($order->fresh(), 'confirmed', $this->owner(), 'system');
        $this->assertSame('hold', $this->key($order));

        return $order->fresh();
    }

    public function test_the_items_in_stock_go_now_and_the_rest_waits_on_a_linked_free_order(): void
    {
        $order = $this->heldOrder();
        $before = (float) $order->grand_total;
        $this->assertSame('2.000', $this->dates->fresh()->backorder_taken_qty);

        $rest = app(SplitDelivery::class)->split($order, $this->owner());
        $order->refresh();

        $this->assertSame('confirmed', $this->key($order));
        $this->assertSame([$this->nuts->id], DB::table('order_items')->where('order_id', $order->id)->pluck('variant_id')->all());
        $this->assertSame($order->id, $rest->split_of_id);
        $this->assertSame('hold', $this->key($rest));
        $this->assertSame([$this->dates->id], DB::table('order_items')->where('order_id', $rest->id)->pluck('variant_id')->all());
        $this->assertEquals(0.0, (float) $rest->delivery_charge);
        $this->assertSame($order->moderator_id, $rest->moderator_id);

        // The ৳100 off is shared by price: 1600 of 2100 is the rest's.
        $this->assertEquals(76.19, (float) $rest->discount_total);
        $this->assertEquals(23.81, (float) $order->discount_total);
        // Nothing is charged twice and nothing is lost: the two parts are the first total.
        $this->assertEquals($before, round((float) $order->grand_total + (float) $rest->grand_total, 2));
        // The dates were counted on the pre-order limit once, and still are.
        $this->assertSame('2.000', $this->dates->fresh()->backorder_taken_qty);
        $this->assertFalse((bool) $rest->is_duplicate_flag);
    }

    public function test_an_advance_bigger_than_the_first_part_pays_for_the_rest(): void
    {
        $order = $this->heldOrder(1500);
        $rest = app(SplitDelivery::class)->split($order, $this->owner());
        $order->refresh();

        $extra = round(1500 - (float) $order->grand_total, 2);
        $this->assertEquals((float) $order->grand_total, (float) $order->advance_verified);
        $this->assertEquals(0.0, (float) $order->refund_due);
        $this->assertEquals($extra, (float) $rest->advance_verified);
        $this->assertEquals(round((float) $rest->grand_total - $extra, 2), (float) $rest->cod_amount);
    }

    public function test_an_order_with_nothing_waiting_or_nothing_here_is_not_split(): void
    {
        $order = $this->heldOrder();
        $this->dates->update(['availability_status' => 'in_stock']);
        // Everything here: it may be parted (owner 2026-12-22), but only with something marked Later.
        try {
            app(SplitDelivery::class)->split($order->fresh(), $this->owner());
            $this->fail('An order with every item here was split with nothing Later.');
        } catch (ValidationException $e) {
            $this->assertSame('Mark at least one item Later.', collect($e->errors())->flatten()->first());
        }
        // One paid item, everything here: nothing to part.
        $one = app(OrderService::class)->create(['channel' => 'messenger', 'phone' => '01712345670', 'name' => 'T5 TEST One', 'address_line' => 'Road 3', 'thana' => 'Mirpur',
            'zone_id' => DB::table('delivery_zones')->where('system_key', 'inside_dhaka')->value('id'), 'items' => [['variant_id' => $this->nuts->id, 'qty' => 3]]], $this->owner());
        $this->assertSame('Every item on this order is in stock.', app(SplitDelivery::class)->refusal($one));
        $this->dates->update(['availability_status' => 'backorder']);
        $this->nuts->update(['availability_status' => 'out_of_stock']);
        $this->assertSame('No item on this order is in stock yet.', app(SplitDelivery::class)->refusal($order->fresh()));
    }

    public function test_the_rest_goes_by_itself_when_its_stock_comes_and_counts_as_money_not_as_an_order(): void
    {
        $order = $this->heldOrder();
        $before = (float) $order->grand_total;
        $rest = app(SplitDelivery::class)->split($order, $this->owner());

        app(\App\Services\Catalog\ProductService::class)->setAvailability([$this->dates->id], 'in_stock', null);
        $this->assertSame('confirmed', $this->key($rest));

        $day = now()->toDateString();
        $sales = app(\App\Services\Reports\SalesReport::class)->summary($day, $day)['confirmed'];
        $this->assertSame(1, $sales['orders']);
        $this->assertEquals($before, round($sales['money'], 2));
        $this->assertSame(1, app(\App\Services\Reports\SalesReport::class)->channels('confirmed', $day, $day)->sum('orders'));
        $this->assertSame(1, (int) DB::table('customers')->where('id', $order->customer_id)->value('orders_count'));
    }

    public function test_a_split_order_has_nothing_left_to_split_and_its_note_names_the_rest(): void
    {
        $order = $this->heldOrder();
        $rest = app(SplitDelivery::class)->split($order, $this->owner());
        $this->assertNotNull(app(SplitDelivery::class)->refusal($order->fresh())); // the first part went on to booking: nothing to part
        $this->assertSame('No item on this order is in stock yet.', app(SplitDelivery::class)->refusal($rest));
        $this->assertTrue(DB::table('order_notes')->where('order_id', $order->id)->where('body', 'like', '%'.$rest->order_no.'%')->exists());
    }

    /** A website order in the Call tab (not confirmed yet): nuts, cashew and dates, as the customer ordered. */
    private function callOrder(array $more = []): Order
    {
        Product::factory()->withVariant(900, ['sku' => 'T5TEST-CASHEW', 'weight_g' => 500, 'cost_price' => 700])->create(['name' => 'T5 TEST Cashew']);
        $order = app(OrderService::class)->create([
            'channel' => 'web', 'phone' => '01712345679', 'name' => 'T5 TEST Buyer', 'address_line' => 'Road 2', 'thana' => 'Mirpur',
            'zone_id' => DB::table('delivery_zones')->where('system_key', 'inside_dhaka')->value('id'),
            'items' => array_merge([['variant_id' => $this->nuts->id, 'qty' => 1], ['variant_id' => ProductVariant::firstWhere('sku', 'T5TEST-CASHEW')->id, 'qty' => 1],
                ['variant_id' => $this->dates->id, 'qty' => 2]], $more),
        ], $this->owner());
        app(OrderStateMachine::class)->transition($order->fresh(), 'record_verified', $this->owner(), 'system');
        $this->assertSame('record_verified', $this->key($order));

        return $order->fresh();
    }

    public function test_from_the_call_the_customer_takes_some_now_and_the_rest_later_with_a_charge(): void
    {
        $order = $this->callOrder();
        $cashew = DB::table('order_items')->where('order_id', $order->id)->where('variant_id', ProductVariant::firstWhere('sku', 'T5TEST-CASHEW')->id)->value('id');

        $rest = app(SplitDelivery::class)->split($order, $this->owner(), 130, [$cashew]);

        $this->assertSame('confirmed', $this->key($order)); // Confirm and send: no second call
        $this->assertTrue(DB::table('order_notes')->where('order_id', $order->id)->where('note_type', 'call')->exists());
        $this->assertSame([$this->nuts->id], DB::table('order_items')->where('order_id', $order->id)->pluck('variant_id')->all());
        $this->assertEqualsCanonicalizing([ProductVariant::firstWhere('sku', 'T5TEST-CASHEW')->id, $this->dates->id], DB::table('order_items')->where('order_id', $rest->id)->pluck('variant_id')->all());
        $this->assertEquals(130.0, (float) $rest->delivery_charge);
        // Open assignments on the rest: only its moderator's, never a second one for the person splitting.
        $this->assertSame($order->fresh()->moderator_id ? [(int) $order->fresh()->moderator_id] : [], DB::table('order_assignments')->where('order_id', $rest->id)->whereNull('ended_at')->pluck('user_id')->map(fn ($u) => (int) $u)->all());
        $this->assertSame('hold', $this->key($rest));
        $this->assertSame('2.000', $this->dates->fresh()->backorder_taken_qty); // counted when the rest was confirmed
    }

    public function test_everything_here_the_customer_takes_some_later_on_a_day_or_when_someone_sends_it(): void
    {
        // Owner 2026-12-22: ten items ordered, five now, five later. Everything is in stock.
        $this->dates->update(['availability_status' => 'in_stock']);
        $order = $this->callOrder();
        $line = fn (Order $o, string $sku) => (int) DB::table('order_items')->where('order_id', $o->id)->where('variant_id', ProductVariant::firstWhere('sku', $sku)->id)->value('id');
        $svc = app(SplitDelivery::class);
        $reason = fn (string $k) => (int) DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', $k)->value('id');

        // A day that is not after today is refused, nothing moves.
        foreach ([today()->toDateString(), today()->subDay()->toDateString()] as $bad) {
            try {
                $svc->split($order->fresh(), $this->owner(), 0, [$line($order, 'T5TEST-DATE')], $bad);
                $this->fail('A later parcel on '.$bad.' was taken.');
            } catch (ValidationException $e) {
                $this->assertSame('The day for the later parcel must be after today.', collect($e->errors())->flatten()->first());
            }
        }
        $this->assertSame(3, DB::table('order_items')->where('order_id', $order->id)->count());
        $this->assertSame(0, Order::where('split_of_id', $order->id)->count());

        // With a day: the first parcel is confirmed, the later one waits On hold "Deliver on a date" until that day.
        $day = today()->addDays(3)->toDateString();
        $rest = $svc->split($order->fresh(), $this->owner(), 0, [$line($order, 'T5TEST-DATE')], $day);
        $this->assertSame('confirmed', $this->key($order));
        $this->assertSame('hold', $this->key($rest));
        $this->assertSame([$reason('scheduled'), $day], [(int) $rest->fresh()->hold_reason_id, $rest->fresh()->hold_expected_date->toDateString()]);
        $this->assertSame('confirmed', app(OrderStateMachine::class)->heldFrom($rest->fresh())); // sent on by hand: Send to packaging
        $this->assertEqualsCanonicalizing([$this->dates->id], DB::table('order_items')->where('order_id', $rest->id)->pluck('variant_id')->all());
        $this->assertSame(0, $svc->releaseDue());
        $this->travelTo(now()->addDays(3)->startOfDay()->addMinute());
        $this->assertSame(1, $svc->releaseDue());
        $this->assertSame('confirmed', $this->key($rest));
        $this->assertSame(0, $svc->releaseDue()); // once
        $this->travelBack();

        // No day: it waits On hold "Customer asked to wait" with no date, and nothing sends it by itself.
        $order = $this->callOrder2();
        $rest = $svc->split($order->fresh(), $this->owner(), 60, [$line($order, 'T5TEST-NUT')]);
        $this->assertSame('hold', $this->key($rest));
        $this->assertSame([$reason('customer_wait'), null, 60.0], [(int) $rest->fresh()->hold_reason_id, $rest->fresh()->hold_expected_date, (float) $rest->fresh()->delivery_charge]);
        $this->travelTo(now()->addDays(30));
        $this->assertSame(0, $svc->releaseDue());
        $this->assertSame('hold', $this->key($rest));
        $this->travelBack();

        // Something of the later parcel waits for stock: that stock lets it go, a day given is not used.
        $this->dates->update(['availability_status' => 'backorder']);
        $order = $this->callOrder2();
        $rest = $svc->split($order->fresh(), $this->owner(), 0, [], today()->addDays(5)->toDateString());
        $this->assertSame('hold', $this->key($rest));
        $this->assertNotSame($reason('scheduled'), (int) $rest->fresh()->hold_reason_id);

        // The Desk offers "Send part later" on an order with everything here.
        $order = $this->callOrder2(['in_stock' => true]);
        $this->actingAs($this->owner())->get(route('desk.index', ['tab' => 'call', 'order' => $order->id]))->assertOk()->assertSee('Send part later');
    }

    /** Nuts + dates in Call, a second customer. */
    private function callOrder2(array $o = []): Order
    {
        if (! empty($o['in_stock'])) {
            $this->dates->update(['availability_status' => 'in_stock']);
        }
        $order = app(OrderService::class)->create([
            'channel' => 'messenger', 'phone' => '0171234'.random_int(1000, 9999), 'name' => 'T5 TEST Buyer', 'address_line' => 'Road 4', 'thana' => 'Mirpur',
            'zone_id' => DB::table('delivery_zones')->where('system_key', 'inside_dhaka')->value('id'),
            'items' => [['variant_id' => $this->nuts->id, 'qty' => 1], ['variant_id' => $this->dates->id, 'qty' => 1]],
        ], $this->owner());
        app(OrderStateMachine::class)->transition($order->fresh(), 'record_verified', $this->owner(), 'system');

        return $order->fresh();
    }

    public function test_a_free_gift_is_no_parcel_and_one_paid_item_must_go_now(): void
    {
        $order = $this->callOrder();
        DB::table('order_items')->where('order_id', $order->id)->where('variant_id', '<>', $this->dates->id)->update(['unit_price' => 0, 'line_total' => 0]);
        $this->assertSame(__('No item on this order is in stock yet.'), app(SplitDelivery::class)->refusal($order->fresh()));

        $order = $this->heldOrder();
        $nutsLine = DB::table('order_items')->where('order_id', $order->id)->where('variant_id', $this->nuts->id)->value('id');
        try {
            app(SplitDelivery::class)->split($order, $this->owner(), 0, [$nutsLine]);
            $this->fail('Split with nothing paid going now');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Keep at least one item', $e->getMessage());
        }
        $this->assertNull(Order::where('split_of_id', $order->id)->first());
    }

    public function test_an_advance_not_checked_yet_stays_on_the_parcel_now_and_too_much_waits_for_the_check(): void
    {
        $pending = fn (Order $o, float $a) => DB::table('order_payments')->insert([
            'order_id' => $o->id, 'payment_type' => 'advance', 'method_id' => DB::table('payment_methods')->value('id'), 'amount' => $a,
            'status' => 'pending_verification', 'counts_now' => false, 'received_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $order = $this->callOrder();
        $pending($order, 130);
        $rest = app(SplitDelivery::class)->split($order, $this->owner());
        $order->refresh();
        $this->assertSame('hold', $this->key($order)); // waits for the check, then goes to booking by itself
        $this->assertSame(app(\App\Services\Orders\DeskService::class)->advanceReasonId(), (int) $order->hold_reason_id);
        $this->assertSame('hold', $this->key($rest));

        $big = $this->heldOrder();
        $pending($big, 2000);
        try {
            app(SplitDelivery::class)->split($big, $this->owner());
            $this->fail('Split with an unchecked advance bigger than the parcel now');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Check the advance first', $e->getMessage());
        }
        $this->assertNull(Order::where('split_of_id', $big->id)->first());
    }
}
