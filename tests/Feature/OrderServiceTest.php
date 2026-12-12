<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Customers\CustomerService;
use App\Services\Customers\CustomerStats;
use App\Services\Orders\DeliveryCharges;
use App\Services\Orders\OrderMerger;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderStateMachine;
use App\Services\PermissionService;
use App\Services\SettingsService;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\CustomerSeeder;
use Database\Seeders\OrderConfigSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OrderServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $agent;

    private ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();
        (new CatalogSeeder)->run();
        (new CustomerSeeder)->run();
        (new OrderConfigSeeder)->run();
        Artisan::call('notifications:sync');
        OrderStatus::forget();

        $this->agent = User::factory()->create(['name' => 'Mahim']);
        $this->agent->roles()->attach($this->role(['orders.view' => 'own', 'orders.create', 'orders.edit'], [], 'Moderator')->id);
        app(PermissionService::class)->bump();

        Product::factory()->withVariant(600, ['sku' => 'DATE-500', 'weight_g' => 550])->create(['name' => 'Dates']);
        $this->variant = ProductVariant::firstWhere('sku', 'DATE-500');
    }

    private function zone(string $key): int
    {
        return (int) DB::table('delivery_zones')->where('system_key', $key)->value('id');
    }

    private function make(array $override = [], ?User $by = null, string $channel = 'messenger'): Order
    {
        return app(OrderService::class)->create($override + [
            'channel' => $channel, 'phone' => '01712345678', 'name' => 'Karim',
            'address_line' => 'House 1, Dhanmondi', 'zone_id' => $this->zone('inside_dhaka'),
            'items' => [['variant_id' => $this->variant->id, 'qty' => 2]],
        ], $by ?? $this->agent);
    }

    public function test_chat_order_is_created_with_totals_snapshot_and_moderator(): void
    {
        $order = $this->make();

        $this->assertSame('IQ'.(10000 + $order->id), $order->order_no);
        $this->assertSame('new', OrderStatus::map()[$order->status_id]['key']);
        $this->assertSame($this->agent->id, $order->moderator_id);
        $this->assertSame('1200.00', $order->subtotal);
        $this->assertSame('90.00', $order->delivery_charge); // 1100 g inside Dhaka
        $this->assertSame('1290.00', $order->grand_total);
        $this->assertSame('1290.00', $order->cod_amount);
        $this->assertSame(1100, $order->total_weight_g);
        $this->assertSame('Dates', $order->items->first()->name_snapshot);
        $this->assertDatabaseHas('order_versions', ['order_id' => $order->id, 'version_no' => 1]);
        $this->assertDatabaseHas('order_events', ['order_id' => $order->id, 'from_status_id' => null]);
        $this->assertDatabaseHas('order_assignments', ['order_id' => $order->id, 'user_id' => $this->agent->id, 'how' => 'created']);
        $this->assertSame(1, (int) DB::table('customers')->where('primary_phone', '01712345678')->value('orders_count'));
    }

    public function test_agent_cannot_change_the_list_price_or_sell_out_of_stock(): void
    {
        $order = $this->make(['items' => [['variant_id' => $this->variant->id, 'qty' => 1, 'unit_price' => 1]]]);
        $this->assertSame('600.00', $order->items->first()->unit_price);

        $this->variant->update(['availability_status' => 'out_of_stock']);
        $this->expectException(ValidationException::class);
        $this->make(['phone' => '01812345678']);
    }

    public function test_discount_above_limit_needs_a_manager(): void
    {
        try {
            $this->make(['order_discount' => 500]);
            $this->fail('Expected validation error');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('order_discount', $e->errors());
        }

        $order = $this->make(['order_discount' => 500], $this->owner());
        $this->assertSame('500.00', $order->discount_total);
    }

    public function test_state_machine_rules_reasons_and_events(): void
    {
        $order = $this->make();
        $sm = app(OrderStateMachine::class);

        $sm->transition($order, 'record_verified', $this->owner(), 'rule');
        $this->assertNotNull($order->fresh()->verified_at);

        try {
            $sm->transition($order, 'cancelled', $this->agent);
            $this->fail('Cancel needs a reason');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason_id', $e->errors());
        }

        try {
            $sm->transition($order, 'packed', $this->agent);
            $this->fail('No jump to packed');
        } catch (ValidationException) {
        }

        $reason = DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'scheduled')->value('id');
        $sm->transition($order, 'hold', $this->agent, 'user', $reason);
        $this->assertSame($reason, $order->fresh()->hold_reason_id);

        $events = DB::table('order_events')->where('order_id', $order->id)->count();
        $this->assertSame(3, $events); // created, verified, hold
        $this->assertDatabaseHas('order_notes', ['order_id' => $order->id, 'note_type' => 'status']);
    }

    public function test_fulfilment_gate_needs_a_consignment_and_system_only_steps_refuse_users(): void
    {
        $order = $this->make();
        $sm = app(OrderStateMachine::class);
        $owner = $this->owner();
        $sm->transition($order, 'record_verified', $owner, 'rule');
        $sm->transition($order, 'confirmed', $this->agent);

        try {
            $sm->transition($order, 'ready_for_packaging', $owner, 'user');
            $this->fail('System only');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('set by the system', $e->getMessage());
        }

        try {
            $sm->transition($order, 'ready_for_packaging', null, 'system');
            $this->fail('No consignment');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('consignment', $e->getMessage());
        }
    }

    public function test_stale_lock_version_is_refused(): void
    {
        $order = $this->make();
        $stale = $order->lock_version;
        app(OrderStateMachine::class)->transition($order, 'record_verified', $this->owner(), 'rule');

        $this->expectException(ValidationException::class);
        app(OrderStateMachine::class)->transition($order, 'confirmed', $this->agent, 'user', null, null, $stale);
    }

    public function test_reassign_closes_previous_assignment_with_reason(): void
    {
        $order = $this->make();
        $other = User::factory()->create(['name' => 'Pranto']);
        $reason = DB::table('status_reasons')->where('reason_type', 'reassign')->where('system_key', 'moderator_error')->value('id');

        app(OrderService::class)->reassign($order, $this->owner(), $other, $reason);

        $this->assertSame($other->id, $order->fresh()->moderator_id);
        $this->assertNotNull(DB::table('order_assignments')->where('order_id', $order->id)->where('user_id', $this->agent->id)->value('ended_at'));
        $this->assertDatabaseHas('order_assignments', ['order_id' => $order->id, 'user_id' => $other->id, 'how' => 'reassigned', 'reason_id' => $reason]);
        // Both are told (owner 2026-12-12): the one it left and the one it came to.
        $this->assertSame(1, DB::table('app_notifications')->where('user_id', $this->agent->id)->where('title', "{$order->order_no} went to Pranto")->count());
        $this->assertSame(1, DB::table('app_notifications')->where('user_id', $other->id)->where('title', 'like', "{$order->order_no} was given to you by %")->count());

        // Never to an owner (owner 2026-12-10), and the order stays where it was.
        try {
            app(OrderService::class)->reassign($order->fresh(), $this->owner(), $this->owner(), $reason);
            $this->fail('An order was given to an owner.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('user_id', $e->errors());
        }
        $this->assertSame($other->id, $order->fresh()->moderator_id);
    }

    public function test_a_small_advance_lowers_cod_at_once_a_big_one_after_its_check_and_trx_id_is_unique(): void
    {
        $bkash = DB::table('payment_methods')->where('system_key', 'bkash')->value('id');
        // Bigger than payments.trust_up_to (500): the COD waits for the check, and so does Confirm.
        $big = $this->make(['phone' => '01912345678', 'advance' => ['method_id' => $bkash, 'amount' => 700, 'transaction_id' => 'TRX900']]);
        $this->assertSame('1290.00', $big->cod_amount);
        $this->assertTrue(app(OrderService::class)->hasUncheckedAdvance($big));
        app(OrderService::class)->verifyPayment($big, DB::table('order_payments')->where('order_id', $big->id)->value('id'), true, $this->owner());
        $this->assertSame('590.00', $big->fresh()->cod_amount);
        $this->assertFalse(app(OrderService::class)->hasUncheckedAdvance($big));

        // Small: lowers the COD at once and is still checked later.
        $order = $this->make(['advance' => ['method_id' => $bkash, 'amount' => 290, 'transaction_id' => 'TRX123']]);
        $this->assertSame('1000.00', $order->cod_amount);
        $this->assertSame('pending_verification', DB::table('order_payments')->where('order_id', $order->id)->value('status'));

        $payment = DB::table('order_payments')->where('order_id', $order->id)->value('id');
        app(OrderService::class)->verifyPayment($order, $payment, true, $this->owner());
        $order->refresh();
        $this->assertSame('1000.00', $order->cod_amount);
        $this->assertSame('partial_advance', $order->payment_status);

        $this->expectException(ValidationException::class);
        $this->make(['phone' => '01812345678', 'advance' => ['method_id' => $bkash, 'amount' => 100, 'transaction_id' => 'TRX123']]);
    }

    public function test_delivery_charge_rules_and_free_shipping_threshold(): void
    {
        $charges = app(DeliveryCharges::class);
        $outside = $this->zone('outside_dhaka');

        $this->assertSame(130.0, $charges->for($outside, 900, 1000));
        $this->assertSame(180.0, $charges->for($outside, 2500, 1000));

        DB::table('delivery_charge_rules')->insert(['zone_id' => null, 'min_weight_g' => 0, 'max_weight_g' => null, 'min_order_total' => 3000, 'charge' => 0, 'priority' => 100, 'is_active' => true]);
        DeliveryCharges::forget();
        $this->assertSame(0.0, $charges->for($outside, 900, 3500));
        $this->assertSame(130.0, $charges->for($outside, 900, 2999));
    }

    public function test_repeat_order_within_window_is_flagged_as_possible_duplicate(): void
    {
        $first = $this->make();
        $second = $this->make();

        $this->assertTrue($second->is_duplicate_flag);
        // It says which order and how it compares: same items, same address = most likely a real duplicate.
        $this->assertSame([$first->order_no, 'same', 'same'], [$second->duplicate_of_no, $second->duplicate_items, $second->duplicate_address]);
        $this->assertDatabaseHas('order_notes', ['order_id' => $second->id, 'body' => 'Possible duplicate of '.$first->order_no.' (same items, same address). Same customer, open order in the last 24 hours.']);

        // A different product to another address: still flagged, but it says so.
        $other = Product::factory()->withVariant(300, ['sku' => 'OTHER-1'])->create(['name' => 'Nuts']);
        $third = $this->make(['address_line' => 'Road 9, Mirpur', 'items' => [['variant_id' => $other->variants()->first()->id, 'qty' => 1]]]);
        $this->assertSame([$second->order_no, 'other', 'other'], [$third->duplicate_of_no, $third->duplicate_items, $third->duplicate_address]);
        // Some of the same items (one product the same, one more added).
        $fourth = $this->make(['items' => [['variant_id' => $this->variant->id, 'qty' => 2], ['variant_id' => $other->variants()->first()->id, 'qty' => 1]]]);
        $this->assertSame('some', $fourth->duplicate_items);

        $this->actingAs($this->owner())->get('/orders?tab=all')->assertOk()->assertSee('of '.$first->order_no.': same items, same address')->assertSee('different items, different address');
    }

    public function test_own_scope_sees_own_and_claimable_orders_only(): void
    {
        $mine = $this->make();
        $claimable = $this->make(['phone' => '01812345678'], null, 'web');
        $others = $this->make(['phone' => '01912345678'], $this->owner());

        $ids = Order::visibleTo($this->agent)->pluck('id')->all();
        $this->assertContains($mine->id, $ids);
        $this->assertContains($claimable->id, $ids);
        $this->assertNotContains($others->id, $ids);
    }

    public function test_a_repeat_order_is_merged_into_the_first_as_one_parcel(): void
    {
        $first = $this->make();
        $nuts = Product::factory()->withVariant(300, ['sku' => 'NUT-9'])->create(['name' => 'Nuts'])->variants()->first();
        $second = $this->make(['items' => [['variant_id' => $this->variant->id, 'qty' => 1], ['variant_id' => $nuts->id, 'qty' => 2]]]);
        $merger = app(OrderMerger::class);
        $this->assertNull($merger->refusal($second, $first));

        $this->actingAs($this->agent)->post("/orders/{$second->id}/merge", ['into' => $first->id])->assertRedirect(route('orders.show', $first));
        $first->refresh();
        $qty = DB::table('order_items')->where('order_id', $first->id)->pluck('qty', 'variant_id')->map(fn ($q) => (float) $q)->all();
        $this->assertSame([$this->variant->id => 3.0, $nuts->id => 2.0], $qty);
        $this->assertSame('cancelled', OrderStatus::map()[$second->fresh()->status_id]['key']);
        $this->assertDatabaseHas('order_notes', ['order_id' => $first->id, 'body' => $second->order_no.' merged into this order by Mahim: its items were added.']);

        // Not twice, and never an order with money of its own.
        $this->post("/orders/{$second->id}/merge", ['into' => $first->id])->assertSessionHasErrors('merge');
        $third = $this->make();
        DB::table('order_payments')->insert(['order_id' => $third->id, 'payment_type' => 'advance', 'method_id' => DB::table('payment_methods')->value('id'), 'amount' => 100, 'status' => 'pending_verification', 'transaction_id' => 'MRG1', 'received_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertStringContainsString('has a payment', (string) $merger->refusal($third->fresh(), $first->fresh()));
    }

    public function test_one_phone_lookup_finds_a_primary_number_and_follows_a_merge(): void
    {
        $svc = app(CustomerService::class);
        $keep = Customer::create(['name' => 'Kept', 'primary_phone' => '01711111111']);
        $dup = Customer::create(['name' => 'Old', 'primary_phone' => '01722222222']); // no customer_phones row
        $this->assertSame($dup->id, $svc->findByPhone('01722222222')->id);

        $dup->update(['merged_into_id' => $keep->id]);
        $dup->delete();
        $this->assertSame($keep->id, $svc->findByPhone('+880 1722-222222')->id);
        // A new order with that number goes to the kept customer, never a new duplicate.
        $this->assertSame($keep->id, $this->make(['phone' => '01722222222'])->customer_id);
    }

    public function test_repeat_customer_means_a_delivered_order_before_with_iqs_or_in_a_file(): void
    {
        $web = fn (string $phone) => app(OrderService::class)->create([
            'channel' => 'web', 'phone' => $phone, 'name' => 'Web', 'address_line' => 'Road 1', 'zone_id' => $this->zone('inside_dhaka'),
            'items' => [['variant_id' => $this->variant->id, 'qty' => 1]],
        ], null, 'webhook');

        // Only a cancelled order before: still not repeat.
        $first = $web('01733333333');
        DB::table('orders')->where('id', $first->id)->update(['status_id' => OrderStatus::idFor('cancelled')]);
        CustomerStats::refresh([$first->customer_id]);
        $this->assertSame('organic', $web('01733333333')->ad_source);

        // A delivery from an imported file counts.
        DB::table('customer_past_orders')->insert(['customer_id' => $first->customer_id, 'source' => 'old', 'external_no' => 'F1', 'ordered_at' => now()->subYear(), 'status' => 'delivered', 'created_at' => now(), 'updated_at' => now()]);
        CustomerStats::refresh([$first->customer_id]);
        $third = $web('01733333333');
        $this->assertSame('repeat', $third->ad_source);
        // Reports and points read the same rule.
        $this->assertTrue(DB::table('orders as o')->where('o.id', $third->id)->whereRaw(CustomerStats::repeatBeforeSql('o'))->exists());
    }

    public function test_the_duplicate_window_from_settings_is_the_one_rule_everywhere(): void
    {
        app(SettingsService::class)->set(['orders.duplicate_window_hours' => 24]);
        $old = $this->make();
        DB::table('orders')->where('id', $old->id)->update(['created_at' => now()->subDays(3)]);
        $new = $this->make();
        $this->assertFalse((bool) $new->is_duplicate_flag);
        $this->assertNull(app(OrderService::class)->openDuplicate($new)); // booking does not stop on it either

        $twin = $this->make();
        $this->assertTrue((bool) $twin->is_duplicate_flag);
        $this->assertSame($new->order_no, app(OrderService::class)->openDuplicate($twin));
    }
}
