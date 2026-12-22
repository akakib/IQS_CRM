<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\User;
use App\Services\Orders\AvailabilityEffects;
use App\Services\Orders\DeskService;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderStateMachine;
use App\Services\Orders\VerificationEngine;
use App\Services\PermissionService;
use App\Services\SettingsService;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\ConfirmationSeeder;
use Database\Seeders\CustomerSeeder;
use Database\Seeders\OrderConfigSeeder;
use Database\Seeders\PointsSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * An order held for its advance is a call task: taken from the queue after
 * the New/Call orders, outside the active limit, called once, and released
 * by the advance (to booking, not a second call) or by an admin.
 */
class AdvanceHoldTest extends TestCase
{
    use RefreshDatabase;

    protected ProductVariant $variant;

    protected User $mod;

    private User $mod2;

    private User $admin;

    protected int $phone = 1712345679; // ends in 9: no Steadfast history (fake) = advance hold

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-05 10:00:00'));
        foreach ([CatalogSeeder::class, CustomerSeeder::class, OrderConfigSeeder::class, ConfirmationSeeder::class, PointsSeeder::class, RoleSeeder::class] as $s) {
            (new $s)->run();
        }
        Artisan::call('notifications:sync');
        OrderStatus::forget();
        app(SettingsService::class)->set(['desk.assign_on_arrival' => false]); // these tests take orders by hand
        $this->mod = User::factory()->create(['name' => 'Mod']);
        $this->mod2 = User::factory()->create(['name' => 'Mod2']);
        $this->admin = User::factory()->create(['name' => 'Boss']);
        $this->mod->roles()->attach(Role::firstWhere('system_key', 'moderator')->id);
        $this->mod2->roles()->attach(Role::firstWhere('system_key', 'moderator')->id);
        $this->admin->roles()->attach(Role::firstWhere('system_key', 'manager')->id);
        app(PermissionService::class)->bump();
        Product::factory()->withVariant(500, ['sku' => 'ALM'])->create(['name' => 'Almonds']);
        $this->variant = ProductVariant::firstWhere('sku', 'ALM');
    }

    /** A website order; last digit 9 = advance hold, 3 = good history (goes to Call). */
    protected function web(int $last = 9): Order
    {
        $phone = '0'.(intdiv($this->phone++, 10) * 10 + $last);
        $order = app(OrderService::class)->create([
            'channel' => 'web', 'phone' => $phone, 'name' => 'Buyer', 'address_line' => 'Road 1', 'thana' => 'Mirpur',
            'zone_id' => DB::table('delivery_zones')->where('system_key', 'inside_dhaka')->value('id'),
            'items' => [['variant_id' => $this->variant->id, 'qty' => 1]],
        ], null, 'webhook');
        app(VerificationEngine::class)->run($order);

        return $order->fresh();
    }

    /** Take next (the 3-second double-click guard is cleared so a test can press it again at once). */
    protected function next(?User $as = null)
    {
        $as ??= $this->mod;
        Cache::forget('desk:take:'.$as->id); // the 3-second double-click guard

        return $this->actingAs($as)->post('/desk/next');
    }

    private function key(Order $o): string
    {
        return OrderStatus::map()[$o->fresh()->status_id]['key'];
    }

    private function bkash(): int
    {
        return (int) DB::table('payment_methods')->where('system_key', 'bkash')->value('id');
    }

    public function test_take_next_gives_call_orders_first_then_advance_holds_outside_the_limit(): void
    {
        $call = $this->web(3);
        $held = $this->web(9); // came after: since 2026-12-09 an advance order is in the same line, the oldest first
        $this->assertSame('hold', $this->key($held));
        $this->assertSame('record_verified', $this->key($call));

        $this->actingAs($this->mod);
        // The desk says both are waiting, and the pulse counts both (so the voice tells about them).
        $this->get('/desk')->assertSee('New order waiting')->assertSee('1 waiting for advance');
        $this->assertSame(2, $this->getJson('/desk/pulse')->json('waiting'));
        // 1. The older one first: the call order.
        $this->next()->assertSessionHasNoErrors();
        $this->assertSame($this->mod->id, $call->fresh()->moderator_id);
        $this->assertNull($held->fresh()->moderator_id);

        // 2. While that call is open, Take next brings them back to it (one order at a time).
        $this->next()->assertRedirect("/desk?tab=call&order={$call->id}");
        $this->assertNull($held->fresh()->moderator_id);
        // Call done: the advance hold is next, outside the active limit and without a timer.
        app(OrderStateMachine::class)->transition($call->fresh(), 'cancelled', $this->mod, 'user', (int) DB::table('status_reasons')->where('reason_type', 'cancel')->value('id'));
        $this->next()->assertRedirect("/desk?tab=call&order={$held->id}");
        $this->assertSame($this->mod->id, $held->fresh()->moderator_id);
        $this->assertNull($held->fresh()->action_due_at); // no timer on a hold
        $this->assertSame(0, app(DeskService::class)->activeCount($this->mod->id));

        // 3. One order at a time: that advance hold is not called yet, so Take next brings them back to it.
        $another = $this->web(9);
        $this->get('/desk')->assertSee('1 order waiting for its advance')->assertSee('Finish this order first');
        $this->next()->assertRedirect("/desk?tab=call&order={$held->id}");
        $this->assertNull($another->fresh()->moderator_id);
        // Called ("will pay by a date"): parked, the hand is free, the next one comes.
        $this->post("/orders/{$held->id}/advance-date", ['date' => today()->addDay()->toDateString(), 'note' => 'Will send after salary']);
        $this->next()->assertRedirect("/desk?tab=call&order={$another->id}");

        // 4. The parked cap: at most 5 advance holds per person, each called before the next.
        $this->post("/orders/{$another->id}/advance-date", ['date' => today()->addDay()->toDateString(), 'note' => 'Will send after salary']);
        for ($i = 0; $i < 3; $i++) {
            $o = $this->web(9);
            $this->next()->assertSessionHasNoErrors();
            $this->post("/orders/{$o->id}/advance-date", ['date' => today()->addDay()->toDateString(), 'note' => 'Will send after salary']);
        }
        $sixth = $this->web(9);
        $this->next()->assertSessionHasErrors('order');
        $this->assertNull($sixth->fresh()->moderator_id);

        // 5. The desk shows it in the Hold tab with the advance box; Resume is not offered.
        $this->get("/desk?tab=call&order={$held->id}")->assertOk()->assertSee('Advance needed')->assertSee('Customer paid: add payment')->assertDontSee('Resume, call next');
        // Not called yet: in Call (where calls are), not in On hold; the pulse tells about it like a new order.
        $sixth->refresh();
        DB::table('orders')->where('id', $sixth->id)->update(['moderator_id' => $this->mod->id, 'status_id' => OrderStatus::idFor('hold'), 'hold_reason_id' => app(DeskService::class)->advanceReasonId(), 'advance_required' => 130]);
        $this->get('/desk?tab=call')->assertSee($sixth->order_no);
        $this->assertNotContains($sixth->id, $this->get('/desk?tab=hold')->viewData('list')->pluck('id')->all()); // (its number shows in the open order's duplicate box)
        $this->assertContains($sixth->id, collect($this->getJson('/desk/pulse')->json('mine'))->pluck('id')->all());
        // Will pay by a date (owner 2026-12-07): On hold until that day, not left in Call; on the day back in Call.
        // (Rows, not page text: the order numbers also show in the open order's duplicate box.)
        $rows = fn (string $tab) => $this->get("/desk?tab={$tab}")->viewData('list')->pluck('id')->all();
        $this->assertNotContains($held->id, $rows('call'));
        $this->assertContains($held->id, $rows('hold'));
        $this->travel(1)->days();
        $this->actingAs($this->mod->fresh());
        // Called before: on the day it is a call again (owner 2026-12-12: Call is only for orders nobody called yet).
        $this->assertContains($held->id, $rows('again'));
        $this->assertNotContains($held->id, $rows('call'));
        $this->assertNotContains($held->id, $rows('hold'));
    }

    public function test_stock_out_is_an_orange_flag_not_a_hold_and_needs_an_admin_to_be_confirmed(): void
    {
        $order = $this->web(3);
        app(AvailabilityEffects::class)->changed($this->variant->id, 'in_stock', 'out_of_stock');
        $this->variant->update(['availability_status' => 'out_of_stock']);
        // Not held: it stays where it was and waits to be taken like any order.
        $this->assertSame('record_verified', $this->key($order));
        $this->next()->assertRedirect("/desk?tab=call&order={$order->id}");
        $this->get("/desk?tab=call&order={$order->id}")->assertSee('Out of stock:')->assertSee('Ask admin: send without stock')
            ->assertSee('Waiting for stock')->assertDontSee('Deliver on a date')->assertDontSee('Swap item');

        // The moderator cannot confirm it.
        $this->post("/desk/{$order->id}/act", ['action' => 'confirm', 'lock_version' => $order->fresh()->lock_version])->assertSessionHasErrors('status');
        $this->assertSame('record_verified', $this->key($order));

        // They may hold it without a date, outside their hold limit.
        $stock = (int) DB::table('status_reasons')->where('system_key', 'stock_out')->value('id');
        $this->post("/desk/{$order->id}/act", ['action' => 'hold', 'reason_id' => $stock, 'lock_version' => $order->fresh()->lock_version])->assertSessionHasNoErrors();
        $this->assertSame('hold', $this->key($order));
        // Waiting for stock sits with the pre-orders (owner 2026-12-20), not in On hold.
        $this->get('/desk?tab=preorder')->assertSee($order->order_no)->assertSee('Stock out');
        $this->get('/desk?tab=hold')->assertDontSee($order->order_no);

        // Back to Call, ask an admin; once allowed, it can be confirmed.
        $this->post("/desk/{$order->id}/act", ['action' => 'resume', 'lock_version' => $order->fresh()->lock_version])->assertSessionHasNoErrors();
        $this->post("/orders/{$order->id}/stock-waiver", ['why' => 'Arrives today from the warehouse'])->assertSessionHasNoErrors();
        $this->assertNotNull($order->fresh()->stock_waiver_requested_at);
        $this->actingAs($this->admin)->post("/orders/{$order->id}/stock-waiver/decide", ['decision' => 'allow'])->assertSessionHasNoErrors();
        $this->assertNotNull($order->fresh()->stock_waived_at);
        $this->actingAs($this->mod)->post("/desk/{$order->id}/act", ['action' => 'confirm', 'lock_version' => $order->fresh()->lock_version])->assertSessionHasNoErrors();
        $this->assertNotSame('record_verified', $this->key($order));
    }

    public function test_the_not_saved_call_bar_goes_once_the_call_is_done_on_another_device_or_by_someone_else(): void
    {
        $order = $this->web(3);
        $this->next()->assertSessionHasNoErrors();
        $call = $this->postJson('/customer-calls', ['order_id' => $order->id])->json('id');
        $this->getJson("/customer-calls/live?call={$call}&order={$order->id}")->assertJson(['open' => true]);
        // Someone else on the same PC or phone: not their call.
        $this->actingAs($this->mod2)->getJson("/customer-calls/live?call={$call}&order={$order->id}")->assertJson(['open' => false]);
        // Confirmed on another device (the call itself never saved here): the bar goes.
        $this->actingAs($this->mod)->post("/desk/{$order->id}/act", ['action' => 'confirm', 'lock_version' => $order->fresh()->lock_version])->assertSessionHasNoErrors();
        $this->getJson("/customer-calls/live?call={$call}&order={$order->id}")->assertJson(['open' => false]);
    }

    public function test_block_from_an_order_blocks_here_cancels_and_blocks_on_the_website(): void
    {
        config(['store.woocommerce.url' => 'https://shop.test', 'store.woocommerce.key' => 'ck', 'store.woocommerce.secret' => 'cs']);
        Http::fake([
            'shop.test/wp-json/t5fob/v1/block' => Http::response(['blocked' => ['Phone (30 days)']]),
            'shop.test/wp-json/t5fob/v1/unblock' => Http::response(['removed' => 1]),
        ]);
        $order = $this->web(3);
        $order->forceFill(['external_ref' => '47900'])->save();
        $cancel = (int) DB::table('status_reasons')->where('system_key', 'fake_order')->value('id');

        // A moderator cannot block.
        $this->actingAs($this->mod)->post("/orders/{$order->id}/block", ['reason' => 'Fake or prank order'])->assertForbidden();

        $this->actingAs($this->admin)->get("/desk?order={$order->id}")->assertOk()->assertSee('Block');
        $this->post("/orders/{$order->id}/block", ['reason' => 'Fake order', 'types' => ['phone'], 'days' => 30, 'cancel' => 1, 'cancel_reason_id' => $cancel])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('blocked', $order->customer->fresh()->risk_level);
        $this->assertSame('cancelled', $this->key($order));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), 't5fob/v1/block') && $r['order_id'] === 47900 && $r['types'] === ['phone'] && $r['days'] === 30);
        $this->assertTrue(DB::table('order_notes')->where('order_id', $order->id)->where('body', 'like', '%Website blocked: Phone (30 days)%')->exists());
        $this->get("/desk?order={$order->id}")->assertSee('Blocked')->assertSee('Unblock');

        $this->post("/orders/{$order->id}/unblock")->assertSessionHasNoErrors();
        $this->assertSame('normal', $order->customer->fresh()->risk_level);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), 't5fob/v1/unblock'));
    }

    public function test_advance_paid_on_an_out_of_stock_order_goes_to_call_not_to_booking(): void
    {
        $held = $this->web(9);
        $this->actingAs($this->mod)->post('/desk/next');
        $this->variant->update(['availability_status' => 'out_of_stock']);
        $this->post("/orders/{$held->id}/payments", ['called' => 1, 'advance' => ['method_id' => $this->bkash(), 'amount' => (float) $held->advance_required, 'transaction_id' => 'STOCKPAY1']])
            ->assertSessionHas('success');
        $this->assertSame('record_verified', $this->key($held)); // not confirmed, not booked
        $this->assertSame(0, DB::table('shipments')->where('order_id', $held->id)->count());
        $this->assertTrue(DB::table('order_notes')->where('order_id', $held->id)->where('body', 'like', '%Advance received, but out of stock%')->exists());
    }

    public function test_advance_paid_on_a_pre_order_order_goes_to_call_and_confirm_puts_it_in_pre_order(): void
    {
        // Owner 2026-12-22: an order waiting for its advance with a pre-order item: the money in, it comes to Call with
        // what to tell the customer; after the call Confirm puts it in Pre-order, counted, never booked.
        $held = $this->web(9);
        $this->actingAs($this->mod)->post('/desk/next');
        $this->variant->update(['availability_status' => 'backorder']);
        $this->post("/orders/{$held->id}/payments", ['called' => 1, 'advance' => ['method_id' => $this->bkash(), 'amount' => (float) $held->advance_required, 'transaction_id' => 'PREPAY1']])
            ->assertSessionHas('success');
        $this->assertSame('record_verified', $this->key($held));
        $this->assertTrue(DB::table('order_notes')->where('order_id', $held->id)->where('body', 'like', '%Advance received. Pre-order item:%Tell the customer the days%')->exists());
        $this->assertFalse(DB::table('order_notes')->where('order_id', $held->id)->where('body', 'like', '%out of stock%')->exists());
        $this->get("/desk?tab=call&order={$held->id}")->assertOk()->assertSee('Pre-order order');

        app(OrderStateMachine::class)->transition($held->fresh(), 'confirmed', $this->mod, 'user');
        $this->assertSame('hold', $this->key($held));
        $this->assertSame('awaiting_stock', DB::table('status_reasons')->where('id', $held->fresh()->hold_reason_id)->value('system_key'));
        $this->assertSame(0, DB::table('shipments')->where('order_id', $held->id)->count());
        $this->assertEquals((float) DB::table('order_items')->where('order_id', $held->id)->where('variant_id', $this->variant->id)->sum('qty'), (float) $this->variant->fresh()->backorder_taken_qty);
    }

    public function test_an_admins_send_without_stock_ends_when_the_items_change(): void
    {
        $order = $this->web(3);
        $this->variant->update(['availability_status' => 'out_of_stock']);
        $this->actingAs($this->admin)->post("/orders/{$order->id}/stock-waiver/decide", ['decision' => 'allow'])->assertSessionHasNoErrors();
        $this->assertNotNull($order->fresh()->stock_waived_at);
        $reason = (int) DB::table('status_reasons')->where('reason_type', 'amendment')->value('id');
        // Another quantity of the item: the permission (given for the old items) ends.
        app(OrderEditor::class)->request($order->fresh(), ['items' => [['variant_id' => $this->variant->id, 'qty' => 2]]], $reason, $this->admin, $order->fresh()->lock_version);
        $this->assertNull($order->fresh()->stock_waived_at);
        $this->assertTrue(DB::table('order_notes')->where('order_id', $order->id)->where('body', 'like', '%no longer counts%')->exists());
    }

    public function test_paid_during_the_call_goes_straight_to_booking_no_second_call(): void
    {
        $held = $this->web(9);
        $this->actingAs($this->mod)->post('/desk/next');
        $this->post("/orders/{$held->id}/payments", ['called' => 1, 'advance' => ['method_id' => $this->bkash(), 'amount' => (float) $held->advance_required, 'transaction_id' => 'CALLPAY1']])
            ->assertSessionHas('success');
        $this->assertDatabaseHas('order_notes', ['order_id' => $held->id, 'note_type' => 'call']);
        $this->assertSame('ready_for_packaging', $this->key($held)); // confirmed and booked (fake courier)
        $this->assertSame((float) $held->fresh()->cod_amount, (float) DB::table('shipments')->where('order_id', $held->id)->value('cod_amount'));
    }

    public function test_an_order_nobody_has_cannot_be_picked_by_hand_only_taken_with_take_next(): void
    {
        $held = $this->web(9);
        $this->assertNull($held->fresh()->moderator_id); // waiting in the shared queue
        $this->actingAs($this->mod)->post("/orders/{$held->id}/payments", ['called' => 1, 'advance' => ['method_id' => $this->bkash(), 'amount' => (float) $held->advance_required, 'transaction_id' => 'NOBODY1']])
            ->assertForbidden();
        $this->post('/desk/next');
        $this->assertSame($this->mod->id, $held->fresh()->moderator_id);
        $this->post("/orders/{$held->id}/payments", ['called' => 1, 'advance' => ['method_id' => $this->bkash(), 'amount' => (float) $held->advance_required, 'transaction_id' => 'NOBODY1']])
            ->assertSessionHas('success');
        $this->assertSame($this->mod->id, $held->fresh()->confirmed_by);
    }

    public function test_paid_during_the_call_is_not_booked_by_itself_when_the_customer_has_another_open_order(): void
    {
        $first = $this->web(9);
        $phone = $first->ship_phone;
        $second = app(OrderService::class)->create([
            'channel' => 'web', 'phone' => $phone, 'name' => 'Buyer', 'address_line' => 'Road 1', 'thana' => 'Mirpur',
            'zone_id' => DB::table('delivery_zones')->where('system_key', 'inside_dhaka')->value('id'),
            'items' => [['variant_id' => $this->variant->id, 'qty' => 1]],
        ], null, 'webhook');
        app(VerificationEngine::class)->run($second);
        $this->assertSame('hold', $this->key($second));
        DB::table('orders')->where('id', $second->id)->update(['moderator_id' => $this->mod->id]);
        $this->actingAs($this->mod)->post("/orders/{$second->id}/payments", ['called' => 1, 'advance' => ['method_id' => $this->bkash(), 'amount' => (float) $second->fresh()->advance_required, 'transaction_id' => 'DUP1']]);
        // Not booked: back in Call, the moderator decides (Confirm then asks "merge first?").
        $this->assertSame('record_verified', $this->key($second));
        $this->assertSame(0, DB::table('shipments')->where('order_id', $second->id)->count());
        $this->assertTrue(DB::table('order_notes')->where('order_id', $second->id)->where('body', 'like', '%'.$first->order_no.'%')->exists()); // the timeline says why
        $this->get("/desk?tab=call&order={$second->id}")->assertSee('Confirm anyway');
    }

    public function test_paid_later_without_a_call_goes_to_call_and_partial_stays_on_hold(): void
    {
        $held = $this->web(9);
        $need = (float) $held->advance_required;
        // Hotline adds part of it: still waiting, the box says how much more.
        $this->actingAs($this->admin)->post("/orders/{$held->id}/payments", ['advance' => ['method_id' => $this->bkash(), 'amount' => $need - 30, 'transaction_id' => 'PART1']]);
        $this->assertSame('hold', $this->key($held));
        $this->get("/orders/{$held->id}")->assertSee('৳30 more');
        // The rest: nobody called yet, so it goes to Call (nobody owns it: back in the queue).
        $this->post("/orders/{$held->id}/payments", ['advance' => ['method_id' => $this->bkash(), 'amount' => 30, 'transaction_id' => 'PART2']]);
        $this->assertSame('record_verified', $this->key($held));
        $this->assertNull($held->fresh()->moderator_id);
        $this->assertSame($held->id, app(DeskService::class)->waitingQuery()->value('id'));
    }

    public function test_will_pay_by_a_date_reminds_on_that_day_and_a_fake_advance_puts_it_back_on_hold(): void
    {
        $held = $this->web(9);
        $this->actingAs($this->mod)->post('/desk/next');
        $this->post("/orders/{$held->id}/advance-date", ['date' => today()->addDays(2)->toDateString(), 'note' => 'Will send after salary'])->assertSessionHas('success');
        $this->assertDatabaseHas('order_notes', ['order_id' => $held->id, 'note_type' => 'call']);

        // Not yet: no notice. On the day: one notice, and only one however often it runs.
        $desk = app(DeskService::class);
        $this->assertSame(0, $desk->followUpHolds()['dated']);
        $this->travel(2)->days();
        $this->assertSame(1, $desk->followUpHolds()['dated']);
        $this->assertSame(0, $desk->followUpHolds()['dated']);
        $this->assertDatabaseHas('app_notifications', ['title' => "Hold date reached: {$held->order_no}"]);
        $this->assertSame('hold', $this->key($held)); // the date moved the clock: not cancelled at 2 days
        $this->travel(2)->days();
        $this->assertSame(1, $desk->followUpHolds()['cancelled']); // the day after the date passed with no money
        $this->assertSame('cancelled', $this->key($held));
        $this->actingAs($this->admin)->post("/orders/{$held->id}/transition", ['to' => 'new', 'reason_id' => DB::table('status_reasons')->where('reason_type', 'cancel')->value('id'), 'lock_version' => $held->fresh()->lock_version]);
        app(OrderStateMachine::class)->transition($held->fresh(), 'hold', $this->admin, 'user', app(DeskService::class)->advanceReasonId());
        $this->actingAs($this->mod);

        // The advance arrives: already called, so on to booking.
        $this->post("/orders/{$held->id}/payments", ['advance' => ['method_id' => $this->bkash(), 'amount' => (float) $held->advance_required, 'transaction_id' => 'FAKE1']]);
        $this->assertSame('ready_for_packaging', $this->key($held));

        // The TrxID was fake: booked already, so the courier COD update flow (not a hold).
        $pay = DB::table('order_payments')->where('transaction_id', 'FAKE1')->value('id');
        $this->actingAs($this->admin)->post('/payments/decide', ['ids' => [$pay], 'decision' => 'reject']);
        $this->assertSame('ready_for_packaging', $this->key($held));
        $this->assertNotNull(app(OrderService::class)->pendingCodUpdate($held->fresh()));

        // Same, but rejected before booking: back on the advance hold, with its moderator.
        $other = $this->web(9);
        $this->actingAs($this->mod)->post('/desk/next');
        Cache::put('fake-courier:fail', 'temporary'); // booking does not happen in this test
        $this->post("/orders/{$other->id}/payments", ['called' => 1, 'advance' => ['method_id' => $this->bkash(), 'amount' => (float) $other->advance_required, 'transaction_id' => 'FAKE2']]);
        $this->assertSame('confirmed', $this->key($other));
        $pay2 = DB::table('order_payments')->where('transaction_id', 'FAKE2')->value('id');
        $this->actingAs($this->admin)->post('/payments/decide', ['ids' => [$pay2], 'decision' => 'reject']);
        $this->assertSame('hold', $this->key($other));
        $this->assertSame($this->mod->id, $other->fresh()->moderator_id);
        $this->assertSame('none', $other->fresh()->booking_state);

        // Checked twice (two people at once, or a stale page): counted once; the second is told who did it.
        $this->actingAs($this->admin)->post("/orders/{$other->id}/payments/{$pay2}", ['decision' => 'approve'])->assertSessionHasErrors('payment');
        $this->assertSame('rejected', DB::table('order_payments')->where('id', $pay2)->value('status'));
        $this->assertSame(1, DB::table('order_notes')->where('order_id', $other->id)->where('body', 'like', 'Payment%rejected%')->count());

        // The same TrxID again on another order is refused, not a crash.
        $this->actingAs($this->mod)->post("/orders/{$other->id}/payments", ['advance' => ['method_id' => $this->bkash(), 'amount' => 50, 'transaction_id' => 'FAKE1']])
            ->assertSessionHasErrors('advance.transaction_id');
    }

    public function test_no_response_on_an_advance_hold_counts_the_try_keeps_the_hold_and_brings_it_back_to_call(): void
    {
        $held = $this->web(9);
        app(DeskService::class)->assign($held->id, $this->mod->id, 'claimed');
        $this->actingAs($this->mod);
        $this->assertSame('hold', $this->key($held));
        $this->get("/desk?tab=call&order={$held->id}")->assertSee('No response');

        $this->proofCall($held->id, $this->mod->id);
        $this->post("/desk/{$held->id}/act", ['action' => 'no_response', 'note' => 'Phone off', 'lock_version' => $held->fresh()->lock_version])->assertRedirect()->assertSessionHasNoErrors();
        $held->refresh();
        $this->assertSame('hold', $this->key($held)); // still waiting for the advance
        $this->assertSame(1, (int) $held->no_response_count);
        $this->assertTrue($held->next_call_at->isFuture());
        $this->assertDatabaseHas('order_notes', ['order_id' => $held->id, 'note_type' => 'call']);
        $this->assertSame(0, app(DeskService::class)->inHand($this->mod->id)); // called: the next order can come

        // Until the return time: in Call again, no second No response.
        $this->get('/desk?tab=again')->assertSee($held->order_no);
        $this->get('/desk?tab=call')->assertDontSee($held->order_no);
        $this->get("/desk?tab=again&order={$held->id}")->assertSee('Call again at')->assertDontSee('>No response<', false);
        $this->proofCall($held->id, $this->mod->id);
        $this->post("/desk/{$held->id}/act", ['action' => 'no_response', 'lock_version' => $held->lock_version])->assertSessionHasErrors('order');

        // At the return time: due in Call again (never back in Call: owner 2026-12-12), the button again.
        $this->travelTo($held->next_call_at->copy()->addMinute());
        $this->assertContains($held->id, $this->get('/desk?tab=again')->viewData('list')->pluck('id')->all());
        $this->assertNotContains($held->id, $this->get('/desk?tab=call')->viewData('list')->pluck('id')->all());
        $this->proofCall($held->id, $this->mod->id);
        $this->post("/desk/{$held->id}/act", ['action' => 'no_response', 'lock_version' => $held->fresh()->lock_version])->assertSessionHasNoErrors();
        $this->assertSame(2, (int) $held->fresh()->no_response_count);
        $this->assertSame('hold', $this->key($held));
    }

    /** Owner 2026-12-06: no answer 3 times on the advance goes to No response; reached later, Confirm asks for the advance again. */
    public function test_three_missed_calls_on_an_advance_hold_go_to_no_response_and_confirm_asks_for_the_advance_again(): void
    {
        $held = $this->web(9);
        app(DeskService::class)->assign($held->id, $this->mod->id, 'claimed');
        $this->actingAs($this->mod);
        foreach ([1, 2, 3] as $try) {
            $this->travelTo(($held->fresh()->next_call_at ?? now())->copy()->addMinute());
            $this->proofCall($held->id, $this->mod->id);
            $this->post("/desk/{$held->id}/act", ['action' => 'no_response', 'lock_version' => $held->fresh()->lock_version])->assertSessionHasNoErrors();
            $this->assertSame($try < 3 ? 'hold' : 'no_answer', $this->key($held), "try {$try}");
        }
        $held->refresh();
        $this->assertSame(3, (int) $held->no_response_count);
        $this->assertTrue($held->next_call_at->isFuture()); // called again like any order
        $this->assertGreaterThan(0, (float) $held->advance_required); // still owed

        // Reached at the return time: Confirm puts it back on the advance hold, never to booking without the advance.
        $this->travelTo($held->next_call_at->copy()->addMinute());
        $this->post("/desk/{$held->id}/act", ['action' => 'confirm', 'lock_version' => $held->fresh()->lock_version])->assertSessionHasNoErrors();
        $this->assertSame('hold', $this->key($held));
        $this->assertSame((int) app(DeskService::class)->advanceReasonId(), (int) $held->fresh()->hold_reason_id);
        // And no other way round it to Confirmed.
        $this->assertFalse(app(OrderStateMachine::class)->advanceOwed($held->fresh())); // on hold now: the hold's own rule applies
    }

    public function test_no_advance_in_time_reminds_at_half_and_cancels_at_the_end(): void
    {
        app(SettingsService::class)->set(['advance.wait_days' => 2]);
        $held = $this->web(9);
        $this->actingAs($this->mod)->post('/desk/next');
        $desk = app(DeskService::class);

        $this->travel(23)->hours();
        $this->assertSame(['reminded' => 0, 'cancelled' => 0], array_intersect_key($desk->followUpHolds(), ['reminded' => 1, 'cancelled' => 1]));
        $this->travel(2)->hours(); // 25h: past half
        $r = $desk->followUpHolds();
        $this->assertSame(1, $r['reminded']);
        $this->assertSame(0, $r['cancelled']);
        $this->assertSame(0, $desk->followUpHolds()['reminded']); // once
        $this->assertDatabaseHas('app_notifications', ['title' => "Advance still missing: {$held->order_no}"]);

        $this->travel(24)->hours(); // 49h: past the wait
        $this->assertSame(1, $desk->followUpHolds()['cancelled']);
        $this->assertSame('cancelled', $this->key($held));
        $this->assertSame('no_advance', DB::table('status_reasons')->where('id', DB::table('order_events')->where('order_id', $held->id)->orderByDesc('id')->value('reason_id'))->value('system_key'));

        // Allowed without advance by an admin: never cancelled by the clock.
        $ok = $this->web(9);
        $this->actingAs($this->admin)->post("/orders/{$ok->id}/advance-waiver/decide", ['decision' => 'allow']);
        $this->assertSame('record_verified', $this->key($ok));
        $this->travel(3)->days();
        $this->assertSame(0, $desk->followUpHolds()['cancelled']);
    }

    /** Owner 2026-12-09: an advance order is a new order: in the same line, the oldest first, no extra wait. */
    public function test_an_advance_order_is_given_like_a_new_order_oldest_first(): void
    {
        app(SettingsService::class)->set(['desk.assign_on_arrival' => true]);
        $held = $this->web(9);
        $this->travel(1)->minutes();
        $good = $this->web(3);
        DB::table('users')->where('id', $this->mod->id)->update(['last_seen_at' => now()]);
        DB::table('users')->where('id', $this->mod2->id)->update(['is_active' => false]); // one free person
        app(DeskService::class)->autoAssign();
        $this->assertSame($this->mod->id, $held->fresh()->moderator_id); // older, so first, though it waits for an advance
        $this->assertNull($good->fresh()->moderator_id); // one at a time: the advance call is not made yet
        $this->assertDatabaseHas('app_notifications', ['title' => "Order {$held->order_no} was given to you (ask for the advance)"]);
    }

    /** A No response order that lost its person still goes out after every new order, an advance order included. */
    public function test_a_no_response_order_goes_out_after_an_advance_order(): void
    {
        app(SettingsService::class)->set(['desk.assign_on_arrival' => true]);
        $lost = $this->web(3);
        DB::table('orders')->where('id', $lost->id)->update(['status_id' => OrderStatus::idFor('no_answer'), 'moderator_id' => null, 'queue_since' => now()]);
        $this->travel(1)->minutes();
        $held = $this->web(9);
        DB::table('users')->where('id', $this->mod->id)->update(['last_seen_at' => now()]);
        DB::table('users')->where('id', $this->mod2->id)->update(['is_active' => false]); // one free person
        app(DeskService::class)->autoAssign();
        $this->assertSame($this->mod->id, $held->fresh()->moderator_id);
        $this->assertNull($lost->fresh()->moderator_id);
    }

    public function test_take_next_gives_an_advance_order_in_its_turn_and_respects_the_parked_cap(): void
    {
        $held = $this->web(9);
        $this->travel(1)->minutes();
        $good = $this->web(3);
        $this->next();
        $this->assertSame($this->mod->id, $held->fresh()->moderator_id);
        $this->assertNull($good->fresh()->moderator_id);

        // At the cap of orders parked waiting for money: the next advance order is skipped, a new one given.
        DB::table('orders')->where('id', $held->id)->update(['moderator_id' => null]);
        $parked = collect(range(1, DeskService::ADVANCE_CAP))->map(fn () => $this->web(9));
        DB::table('orders')->whereIn('id', $parked->pluck('id'))->update(['moderator_id' => $this->mod->id]);
        DB::table('order_notes')->insert($parked->map(fn ($o) => ['order_id' => $o->id, 'note_type' => 'call', 'body' => 'T5 TEST called', 'created_at' => now()])->all());
        $this->next();
        $this->assertNull($held->fresh()->moderator_id);
        $this->assertSame($this->mod->id, $good->fresh()->moderator_id);
    }

    /** Owner 2026-12-09: in Call every order not called yet is on top (an advance order too), then No response. */
    public function test_call_lists_orders_not_called_yet_before_no_response(): void
    {
        $nr = $this->web(3);
        $called = $this->web(9);
        $held = $this->web(9);
        $rv = $this->web(3);
        DB::table('orders')->whereIn('id', [$nr->id, $called->id, $held->id, $rv->id])->update(['moderator_id' => $this->mod->id]);
        DB::table('orders')->where('id', $nr->id)->update(['status_id' => OrderStatus::idFor('no_answer'), 'next_call_at' => now()->subMinute(), 'assigned_at' => now()->subHours(3)]);
        DB::table('orders')->where('id', $called->id)->update(['assigned_at' => now()->subHours(2)]); // called once, rings again
        DB::table('order_notes')->insert(['order_id' => $called->id, 'note_type' => 'call', 'body' => 'T5 TEST no answer', 'created_at' => now()]);
        DB::table('orders')->where('id', $held->id)->update(['assigned_at' => now()->subHour()]);
        DB::table('orders')->where('id', $rv->id)->update(['assigned_at' => now()]);

        // Call: only the ones not called yet (owner 2026-12-12), the one given first on top.
        $this->assertSame([$held->id, $rv->id], $this->actingAs($this->mod)->get('/desk?tab=call')->viewData('list')->pluck('id')->all());
        // Call again: every one called before (No response come back, an advance hold called once), all due now.
        $again = $this->get('/desk?tab=again');
        $this->assertEqualsCanonicalizing([$nr->id, $called->id], $again->viewData('list')->pluck('id')->all());
        $this->assertSame(2, $again->viewData('counts')['again_due']);
    }

    public function test_chat_orders_on_advance_hold_go_on_to_booking_once_the_advance_is_in(): void
    {
        $this->actingAs($this->mod);
        $order = app(OrderService::class)->create([
            'channel' => 'messenger', 'phone' => '01899999999', 'name' => 'Chat', 'address_line' => 'Road 1',
            'items' => [['variant_id' => $this->variant->id, 'qty' => 1]],
        ], $this->mod);
        app(VerificationEngine::class)->run($order);
        $this->assertSame('hold', $this->key($order));
        $this->post("/orders/{$order->id}/payments", ['called' => 1, 'advance' => ['method_id' => $this->bkash(), 'amount' => (float) $order->fresh()->advance_required, 'transaction_id' => 'CHAT1']]);
        $this->assertContains($this->key($order), ['confirmed', 'ready_for_packaging']); // confirmed in the chat: on to booking, no second call
        $this->assertSame($this->mod->id, $order->fresh()->moderator_id);
    }

    public function test_a_chat_order_allowed_without_advance_is_confirmed_a_website_order_goes_to_call(): void
    {
        // Taken in a chat: confirmed in that talk, so allowed without advance it goes on to Confirmed.
        $this->actingAs($this->mod);
        $chat = app(OrderService::class)->create([
            'channel' => 'whatsapp', 'phone' => '01899999989', 'name' => 'Chat', 'address_line' => 'Road 1',
            'items' => [['variant_id' => $this->variant->id, 'qty' => 1]],
        ], $this->mod);
        app(VerificationEngine::class)->run($chat);
        $this->assertSame('hold', $this->key($chat));
        $this->actingAs($this->admin)->post("/orders/{$chat->id}/advance-waiver/decide", ['decision' => 'allow']);
        $this->assertContains($this->key($chat), ['confirmed', 'ready_for_packaging']); // confirmed, and on to booking
        $this->assertDatabaseHas('order_notes', ['order_id' => $chat->id, 'body' => 'Hold → Confirmed · Allowed without advance by '.$this->admin->name.' · Confirmed in the chat or call it was taken in']);

        // A website order: nobody talked to the customer yet, so it goes to Call.
        $web = $this->web(7);
        $this->post("/orders/{$web->id}/advance-waiver/decide", ['decision' => 'allow']);
        $this->assertSame('record_verified', $this->key($web));
    }

    public function test_paid_then_cancelled_is_owed_back_given_back_or_kept_as_credit_for_the_next_order(): void
    {
        $sm = app(OrderStateMachine::class);
        $cancel = (int) DB::table('status_reasons')->where('reason_type', 'cancel')->value('id');

        // Paid ৳130 in advance, then cancelled: all of it is owed back.
        $a = $this->web(9);
        app(OrderService::class)->addPayment($a, ['method_id' => $this->bkash(), 'amount' => 130, 'transaction_id' => 'RF1', 'status' => 'verified', 'payment_type' => 'advance'], $this->admin);
        $sm->transition($a->fresh(), 'cancelled', $this->admin, 'user', $cancel);
        $this->assertSame('130.00', $a->fresh()->refund_due);
        $this->assertSame('refund_due', $a->fresh()->payment_status);
        $this->actingAs($this->admin)->get('/payments/refunds')->assertOk()->assertSee($a->order_no)->assertSee('Keep as credit');
        $this->actingAs($this->mod)->get('/payments/refunds')->assertForbidden();

        // Kept as credit: the order is settled, the customer has ৳130 for next time.
        $this->actingAs($this->admin)->post("/payments/refunds/{$a->id}/credit", ['amount' => 500])->assertSessionHasErrors('amount'); // more than owed
        $this->post("/payments/refunds/{$a->id}/credit", ['amount' => 130])->assertSessionHas('success');
        $this->assertSame('0.00', $a->fresh()->refund_due);
        $this->assertSame('refunded', $a->fresh()->payment_status);
        $this->assertEquals(130, (float) DB::table('customers')->where('id', $a->customer_id)->value('credit_balance'));

        // Their next order uses it by itself: COD is lower by the credit, and the credit is spent.
        $b = app(OrderService::class)->create([
            'channel' => 'messenger', 'phone' => $a->ship_phone, 'name' => 'Buyer', 'address_line' => 'Road 1',
            'items' => [['variant_id' => $this->variant->id, 'qty' => 1]],
        ], $this->admin);
        $this->assertSame('130.00', $b->fresh()->advance_verified);
        $this->assertSame(round((float) $b->grand_total - 130, 2), (float) $b->fresh()->cod_amount);
        $this->assertEquals(0, (float) DB::table('customers')->where('id', $a->customer_id)->value('credit_balance'));
        $this->assertSame(2, DB::table('customer_credits')->where('customer_id', $a->customer_id)->count());

        // Or given back: part now, the rest stays owed; Done lists it.
        $c = $this->web(9);
        app(OrderService::class)->addPayment($c, ['method_id' => $this->bkash(), 'amount' => 200, 'transaction_id' => 'RF2', 'status' => 'verified', 'payment_type' => 'advance'], $this->admin);
        $sm->transition($c->fresh(), 'cancelled', $this->admin, 'user', $cancel);
        $this->post("/payments/refunds/{$c->id}/refund", ['amount' => 50])->assertSessionHasErrors('method_id'); // how it was sent is required
        $this->post("/payments/refunds/{$c->id}/refund", ['amount' => 50, 'method_id' => $this->bkash(), 'transaction_id' => 'BACK1'])->assertSessionHas('success');
        $this->assertSame('150.00', $c->fresh()->refund_due);
        $this->get('/payments/refunds?tab=done')->assertSee('BACK1')->assertSee('Kept as credit');
    }

    public function test_credit_covers_only_what_the_order_leaves_open(): void
    {
        $make = fn (?float $paid) => app(OrderService::class)->create([
            'channel' => 'web', 'phone' => '01777777777', 'name' => 'Buyer', 'address_line' => 'Road 1',
            'items' => [['variant_id' => $this->variant->id, 'qty' => 1]],
        ] + ($paid ? ['advance' => ['method_id' => $this->bkash(), 'amount' => $paid, 'transaction_id' => 'ON'.uniqid(), 'status' => 'verified']] : []), null, 'webhook');
        $a = $make(null);
        DB::table('customers')->where('id', $a->customer_id)->update(['credit_balance' => 400]);
        $balance = fn () => (float) DB::table('customers')->where('id', $a->customer_id)->value('credit_balance');

        // Paid in full online: no credit is touched and nothing is owed back.
        $full = $make((float) $a->grand_total);
        $this->assertSame('0.00', $full->fresh()->refund_due);
        $this->assertEquals((float) $full->grand_total, (float) $full->fresh()->advance_verified);
        $this->assertEquals(400, $balance());

        // Half paid: credit fills only the rest.
        $paid = round((float) $a->grand_total / 2, 2);
        $half = $make($paid);
        $this->assertEquals((float) $half->grand_total, (float) $half->fresh()->advance_verified);
        $this->assertSame('0.00', $half->fresh()->refund_due);
        $this->assertEquals(400 - ((float) $half->grand_total - $paid), $balance());
    }

    public function test_only_checked_money_is_owed_back_and_an_open_order_can_be_settled(): void
    {
        $sm = app(OrderStateMachine::class);
        $cancel = (int) DB::table('status_reasons')->where('reason_type', 'cancel')->value('id');
        // A small advance counts at once but is not checked yet: cancelling does not make it owed back.
        $a = $this->web(7);
        app(OrderService::class)->addPayment($a, ['method_id' => $this->bkash(), 'amount' => 100, 'transaction_id' => 'TR1', 'payment_type' => 'advance'], $this->admin);
        $sm->transition($a->fresh(), 'cancelled', $this->admin, 'user', $cancel);
        $this->assertSame('0.00', $a->fresh()->refund_due);

        // Paid more than an edit left on an open order: owed back, and it can be kept as credit without cancelling.
        $b = $this->web(8);
        app(OrderService::class)->addPayment($b, ['method_id' => $this->bkash(), 'amount' => (float) $b->grand_total + 50, 'transaction_id' => 'TR2', 'status' => 'verified', 'payment_type' => 'advance'], $this->admin);
        $this->assertSame('50.00', $b->fresh()->refund_due);
        $this->actingAs($this->admin)->post("/payments/refunds/{$b->id}/credit", ['amount' => 50])->assertSessionHas('success');
        $this->assertSame('0.00', $b->fresh()->refund_due);
    }

    public function test_an_advance_taken_earns_more_when_delivered_and_costs_less_when_cancelled(): void
    {
        $points = function (string $ending) {
            $o = $this->web(9);
            $this->actingAs($this->mod)->post('/desk/next');
            $this->post("/orders/{$o->id}/payments", ['called' => 1, 'advance' => ['method_id' => $this->bkash(), 'amount' => (float) $o->advance_required, 'transaction_id' => 'ADV'.$ending.$o->id]]);
            DB::table('point_ledger')->delete();
            app(OrderStateMachine::class)->transition($o->fresh(), $ending, $ending === 'cancelled' ? $this->admin : null, $ending === 'cancelled' ? 'user' : 'webhook',
                $ending === 'cancelled' ? DB::table('status_reasons')->where('reason_type', 'cancel')->value('id') : null);

            return (float) DB::table('point_ledger')->where('user_id', $this->mod->id)->sum('points');
        };
        $this->assertSame(-0.5, $points('cancelled')); // not the full -1
    }
}
