<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Orders\OrderService;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\CustomerSeeder;
use Database\Seeders\OrderConfigSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrderHttpTest extends TestCase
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
        $this->agent->roles()->attach($this->role(['orders.view' => 'own', 'orders.create', 'orders.edit', 'orders.take', 'products.view', 'customers.view'], [], 'Moderator')->id);
        app(\App\Services\PermissionService::class)->bump();
        Product::factory()->withVariant(600, ['sku' => 'DATE-500', 'weight_g' => 550])->create(['name' => 'Dates']);
        $this->variant = ProductVariant::firstWhere('sku', 'DATE-500');
    }

    private function webOrder(string $phone = '01712345678'): Order
    {
        return app(OrderService::class)->create([
            'channel' => 'web', 'phone' => $phone, 'name' => 'Web Buyer', 'address_line' => 'Road 1',
            'zone_id' => DB::table('delivery_zones')->where('system_key', 'inside_dhaka')->value('id'),
            'items' => [['variant_id' => $this->variant->id, 'qty' => 1]],
        ], null, 'webhook');
    }

    public function test_quick_order_form_creates_an_owned_order(): void
    {
        $this->actingAs($this->agent)->get('/orders/create')->assertOk()->assertSee('New order');

        $this->post('/orders', [
            'channel' => 'whatsapp', 'ad_source' => 'organic', 'phone' => '01812345678', 'name' => 'Rahim', 'address_line' => 'House 9',
            'zone_id' => DB::table('delivery_zones')->where('system_key', 'outside_dhaka')->value('id'),
            'items' => [['variant_id' => $this->variant->id, 'qty' => 1]],
        ])->assertRedirect();

        $order = Order::first();
        $this->assertSame($this->agent->id, $order->moderator_id);
        $this->assertSame('whatsapp', $order->channel);
        $this->assertSame('130.00', $order->delivery_charge);
        // Taken in a chat or call = confirmed in that talk: straight to Confirmed, booked, and on to packaging.
        $this->assertSame('ready_for_packaging', \App\Models\OrderStatus::map()[$order->status_id]['key']);
        $this->assertTrue(DB::table('order_notes')->where('order_id', $order->id)->where('body', 'like', '%Confirmed in the chat or call it was taken in%')->exists());

        // From somewhere that is none of the listed channels: Other. No channel at all is refused.
        $line = ['ad_source' => 'organic', 'phone' => '01812345670', 'name' => 'Karim', 'address_line' => 'House 2', 'items' => [['variant_id' => $this->variant->id, 'qty' => 1]]];
        $this->post('/orders', $line)->assertSessionHasErrors('channel');
        $this->post('/orders', $line + ['channel' => 'other'])->assertRedirect();
        $this->assertSame('other', Order::latest('id')->first()->channel);
    }

    public function test_a_number_in_bangla_digits_or_with_880_becomes_one_shape_and_shows_its_steadfast_record(): void
    {
        $this->assertSame('01822005133', \App\Support\Phone::normalize('০১৮২২০০৫১৩৩'));
        $this->assertSame('01822005133', \App\Support\Phone::normalize('+880 1822-005133'));
        $this->assertSame('01822005133', \App\Support\Phone::normalize('৮৮০১৮২২০০৫১৩৩'));
        $this->assertNull(\App\Support\Phone::normalize('০১৮২২'));

        // Steadfast record for a number nobody has ordered with yet (the test courier: last digit 3 = 7 of 8 delivered).
        $this->actingAs($this->agent)->getJson('/customers/steadfast?phone='.urlencode('০১৮১২৩৪৫৬৭৩'))->assertOk()
            ->assertJson(['found' => true, 'has_history' => true, 'delivered' => 87.5, 'parcels' => 8]);
        $this->getJson('/customers/steadfast?phone=01812345679')->assertJson(['found' => true, 'has_history' => false]); // new to couriers
        $this->getJson('/customers/steadfast?phone=12')->assertJson(['found' => false]);

        // An order typed with Bangla digits is saved with the normal number, and the next lookup finds that customer.
        $this->get('/orders/create')->assertSee('Steadfast:');
        $this->post('/orders', [
            'channel' => 'whatsapp', 'ad_source' => 'organic', 'phone' => '০১৮১২৩৪৫৬৭৩', 'name' => 'Rahim', 'address_line' => 'House 9',
            'zone_id' => DB::table('delivery_zones')->where('system_key', 'inside_dhaka')->value('id'),
            'items' => [['variant_id' => $this->variant->id, 'qty' => 1]],
        ])->assertRedirect();
        $this->assertSame('01812345673', Order::first()->ship_phone);
        $this->getJson('/customers/lookup?phone='.urlencode('+880 1812-345673'))->assertJson(['found' => true, 'name' => 'Rahim'])->assertJsonPath('addresses.0.line', fn ($l) => str_contains($l, 'House 9'));
    }

    public function test_new_website_order_tells_nobody_even_with_a_role_rule_and_is_given_by_take_next(): void
    {
        DB::table('notification_rules')->insert([
            'type_id' => DB::table('notification_types')->where('system_key', 'new_order')->value('id'),
            'target' => 'role', 'role_id' => DB::table('user_roles')->where('user_id', $this->agent->id)->value('role_id'),
            'channel_in_app' => true, 'channel_telegram' => false, 'channel_sms' => false, 'is_active' => true,
        ]);
        app(\App\Services\SettingsService::class)->set(['desk.assign_on_arrival' => false]); // orders are taken by hand here
        $order = $this->webOrder();

        $this->assertSame(0, DB::table('app_notifications')->where('subject_id', $order->id)->count()); // no "New order" to everyone

        // A moderator has no All orders (owner and managers only): the address takes them to Order management.
        $this->actingAs($this->agent)->get('/orders?tab=take')->assertRedirect(route('desk.index'));
        // All orders switched off (the live setting): the owner lands on Order activity, a moderator on Order management, and the menu has no All orders.
        config(['app.all_orders_page' => false]);
        $this->actingAs($this->owner())->get('/orders')->assertRedirect(route('orders.activity'));
        $this->get('/dashboard')->assertOk()->assertDontSee('All orders');
        $this->actingAs($this->agent)->get('/orders')->assertRedirect(route('desk.index'));
        // A link to an order opens it in Order management (the owner: any order), with the payments and Add payment there; the popup keeps its own page.
        $this->actingAs($this->owner())->get("/orders/{$order->id}")->assertRedirect();
        $this->followingRedirects()->get("/orders/{$order->id}")->assertOk()->assertSee('Order management')->assertSee($order->order_no)->assertSee('Payments');
        $this->get("/orders/{$order->id}?embed=1")->assertOk();
        config(['app.all_orders_page' => true]);
        $this->actingAs($this->agent);
        $this->get("/orders/{$order->id}")->assertOk()->assertDontSee('Assign to me');
        $this->post('/desk/next')->assertSessionHas('success');
        $this->assertSame($this->agent->id, $order->fresh()->moderator_id);
        $this->get('/desk')->assertSee($order->order_no); // theirs, on Order management

        // Cancelled: found by the status filter with why, by whom and when.
        $reason = DB::table('status_reasons')->where('reason_type', 'cancel')->where('system_key', 'unreachable')->value('id');
        app(\App\Services\Orders\OrderStateMachine::class)->transition($order->fresh(), 'cancelled', $this->agent, 'user', $reason);
        $this->actingAs($this->owner())->get('/orders?tab=all&status=cancelled')->assertOk()->assertSee($order->order_no)->assertSee('Could not reach customer · by '.$this->agent->name, false);
    }

    public function test_owner_moves_status_from_the_order_page_with_reason(): void
    {
        $order = $this->webOrder();
        app(\App\Services\Orders\DeskService::class)->assign($order->id, $this->agent->id, 'claimed');
        app(\App\Services\Orders\OrderStateMachine::class)->transition($order, 'record_verified', null, 'rule');
        $order->refresh();

        $this->actingAs($this->agent);
        $this->get("/orders/{$order->id}")->assertSee('Confirmed')->assertSee('No answer');

        // (Fake or prank order is a manager's reason since 2026-12-04: FakeReportTest.)
        $reason = DB::table('status_reasons')->where('reason_type', 'cancel')->where('system_key', 'customer_cancelled')->value('id');
        $this->post("/orders/{$order->id}/transition", ['to' => 'cancelled', 'reason_id' => $reason, 'lock_version' => $order->lock_version])
            ->assertSessionHas('success');
        $this->assertSame('cancelled', OrderStatus::map()[$order->fresh()->status_id]['key']);
    }

    public function test_agent_cannot_open_or_act_on_another_agents_order(): void
    {
        $other = User::factory()->create();
        $other->roles()->attach(DB::table('user_roles')->where('user_id', $this->agent->id)->value('role_id'));
        app(\App\Services\PermissionService::class)->bump();
        $order = $this->webOrder();
        app(\App\Services\Orders\DeskService::class)->assign($order->id, $other->id, 'claimed');

        $this->actingAs($this->agent)->get("/orders/{$order->id}")->assertForbidden();
        $this->post("/orders/{$order->id}/transition", ['to' => 'hold', 'lock_version' => 0])->assertForbidden();
        $this->get('/orders')->assertDontSee($order->order_no);
    }

    public function test_notes_timeline_and_list_query_budget(): void
    {
        $order = $this->webOrder();
        $this->actingAs($this->owner());
        $this->post("/orders/{$order->id}/notes", ['type' => 'call', 'body' => 'Called'])->assertSessionHasErrors('type'); // calls go through the call panel
        $this->post("/orders/{$order->id}/notes", ['type' => 'chat', 'body' => 'Called, will confirm tonight'])->assertSessionHas('success');
        $this->get("/orders/{$order->id}")->assertSee('Called, will confirm tonight');

        foreach (range(1, 30) as $i) {
            $this->webOrder('0171'.str_pad((string) $i, 7, '0', STR_PAD_LEFT));
        }
        DB::enableQueryLog();
        $this->get('/orders?per_page=25')->assertOk();
        $this->assertLessThanOrEqual(10, count(DB::getQueryLog()));
    }

    public function test_search_by_order_number_and_phone(): void
    {
        $a = $this->webOrder('01712345678');
        $b = $this->webOrder('01812345678');
        $this->actingAs($this->owner());

        $this->get('/orders?q='.$a->order_no)->assertSee($a->order_no)->assertDontSee($b->order_no);
        $this->get('/orders?q=01812')->assertSee($b->order_no)->assertDontSee($a->order_no)->assertSeeInOrder(['1</span>', 'order'], false);

        // How many match, under the filters; the page range only when there is more than one page.
        $this->get('/orders?tab=all')->assertSeeInOrder(['2</span>', 'orders'], false)->assertDontSee('showing 1');
        $this->assertSame(2, $this->get('/orders?tab=all')->viewData('total'));
    }

    public function test_an_order_made_by_hand_needs_its_source_and_keeps_the_ad_code(): void
    {
        $line = ['channel' => 'whatsapp', 'phone' => '01812345674', 'name' => 'Karim', 'address_line' => 'House 2', 'items' => [['variant_id' => $this->variant->id, 'qty' => 1]]];
        $this->actingAs($this->agent)->get('/orders/create')->assertOk()->assertSee('Source')->assertSee('Organic')->assertSee('Paid ad')->assertDontSee('WhatsApp Ad');
        $this->post('/orders', $line)->assertSessionHasErrors('ad_source');
        $this->post('/orders', $line + ['ad_source' => 'tv'])->assertSessionHasErrors('ad_source');
        $this->post('/orders', $line + ['ad_source' => 'wa_ad', 'ad_code' => ' AD12 '])->assertRedirect();
        $order = Order::latest('id')->first();
        $this->assertSame(['wa_ad', 'AD12'], [$order->ad_source, $order->ad_code]);
    }

    public function test_a_website_order_gets_its_source_from_the_attribution(): void
    {
        $this->assertSame('fb_ad', Order::sourceFromUtm(['source' => 'facebook', 'medium' => 'paid', 'source_type' => 'utm'], false));
        $this->assertSame('ig_ad', Order::sourceFromUtm(['source' => 'ig', 'medium' => 'paid'], true));
        $this->assertSame('google_ad', Order::sourceFromUtm(['source' => 'google', 'medium' => 'cpc'], true));
        $this->assertSame('google_ad', Order::sourceFromUtm(['source' => '(direct)', 'source_type' => 'typein', 'entry' => 'https://x.test/?gclid=abc'], false));
        $this->assertSame('fb_ad', Order::sourceFromUtm(['source' => '120244846712950307', 'medium' => '120244846712960307'], false));
        $this->assertSame('fb_ad', Order::sourceFromUtm(['source' => '{{site_source_name}}', 'medium' => 'paid'], false));
        $this->assertSame('tiktok_ad', Order::sourceFromUtm(['source' => 'TikTok', 'medium' => 'paid'], false));
        $this->assertSame('other', Order::sourceFromUtm(['source' => '', 'medium' => 'cpc'], false));
        $this->assertSame('google', Order::sourceFromUtm(['source' => 'google', 'medium' => 'organic', 'source_type' => 'organic'], false));
        $this->assertSame('direct', Order::sourceFromUtm(['source' => '(direct)', 'source_type' => 'typein'], false));
        $this->assertSame('Tiktok Ad', Order::adSourceLabel('tiktok_ad'));
        $this->assertSame('facebook', Order::sourceFromUtm(['source' => 'facebook.com', 'medium' => 'referral', 'source_type' => 'referral'], false));
        $this->assertSame('instagram', Order::sourceFromUtm(['source' => 'l.instagram.com', 'medium' => 'referral'], false));
        $this->assertSame(['facebook', 'tiktok', 'google', 'other'], array_map([Order::class, 'platformOf'], ['fb_ad', 'tiktok_ad', 'google', 'organic']));
        $this->assertSame(['facebook', 'facebook_ad', 'fb_ad'], Order::platformKeys('facebook'));
        $this->assertSame(['other', 'other_ad', 'organic', 'repeat'], Order::platformKeys('other'));
        $this->assertSame('organic', Order::sourceFromUtm(null, false));
        $this->assertSame('repeat', Order::sourceFromUtm(['source' => 'google', 'medium' => 'organic'], true));
    }
}
