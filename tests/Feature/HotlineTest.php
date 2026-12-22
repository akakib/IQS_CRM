<?php

namespace Tests\Feature;

use App\Console\Commands\PullCourierPayouts;
use App\Http\Controllers\ShippingController;
use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Courier\BookingService;
use App\Services\Courier\SteadfastDriver;
use App\Services\Marketing\AdCostService;
use App\Services\Orders\DeliveryIssueService;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderStateMachine;
use App\Services\PermissionService;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\CustomerSeeder;
use Database\Seeders\NotificationSeeder;
use Database\Seeders\OrderConfigSeeder;
use Database\Seeders\PointsSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HotlineTest extends TestCase
{
    use RefreshDatabase;

    private User $agent;

    private Order $order;

    private string $cn;

    protected function setUp(): void
    {
        parent::setUp();
        // Issues go to the moderator only inside their shift: run at a working hour, not whenever the suite runs.
        $this->travelTo(now()->next('Sunday')->setTime(12, 0));
        (new CatalogSeeder)->run();
        (new CustomerSeeder)->run();
        (new OrderConfigSeeder)->run();
        (new RoleSeeder)->run();
        (new NotificationSeeder)->run();
        OrderStatus::forget();
        Product::factory()->withVariant(900)->create(['name' => 'Figs']);

        $this->agent = User::factory()->create(['name' => 'Mahim']);
        $this->agent->roles()->attach(DB::table('roles')->where('system_key', 'moderator')->value('id'));
        app(PermissionService::class)->bump();

        $order = app(OrderService::class)->create([
            'channel' => 'messenger', 'phone' => '01712345678', 'name' => 'Karim', 'address_line' => 'Road 1',
            'items' => [['variant_id' => ProductVariant::first()->id, 'qty' => 1]],
        ], $this->agent);
        $sm = app(OrderStateMachine::class);
        $sm->transition($order, 'record_verified', null, 'rule');
        $sm->transition($order, 'confirmed', $this->agent);
        app(BookingService::class)->book([$order->id], $this->owner(['name' => 'Desk']));
        $this->order = $order->fresh();
        $this->cn = DB::table('shipments')->where('order_id', $order->id)->value('consignment_id');
    }

    public function test_hotline_finds_by_cn_and_phone_and_shows_cod_moderator_items(): void
    {
        $this->actingAs($this->owner());

        $this->get('/hotline?q='.$this->cn)->assertOk()->assertSee($this->order->order_no)->assertSee('Figs')->assertSee('Mahim')->assertSee('Road 1')->assertSee('CN '.$this->cn);
        $this->get('/hotline?q=+8801712345678')->assertSee($this->order->order_no);
    }

    public function test_parcel_steps_and_the_tracking_link_on_parcel_status_and_the_order(): void
    {
        $link = 'https://steadfast.com.bd/tl/CEi5c8K1aseluYom0ucBa643dJ_oHZHj';
        DB::table('shipments')->where('order_id', $this->order->id)->update(['tracking_link' => $link, 'courier_status' => 'hold']);
        $this->actingAs($this->owner());

        $this->get('/hotline?q='.$this->cn)->assertOk()->assertSee('Parcel status')->assertSee('Copy tracking link')->assertSee($link, false)
            ->assertSee('Fake: Hold')->assertSee('On hold at the courier. A delivery issue is open for it.')->assertSee('Re-sync courier status');
        $this->get(route('orders.show', $this->order))->assertOk()->assertSee('Copy tracking link')->assertSee($link, false);
        // What the courier says, beside IQS's own status: All orders, Order activity, Order management.
        $this->get(route('orders.index', ['tab' => 'all']))->assertSee('Fake: Hold');
        $this->get(route('orders.activity'))->assertSee('Fake: Hold');
        $this->get(route('desk.index', ['order' => $this->order->id]))->assertSee('Fake: Hold')->assertDontSee('Copy tracking link'); // Order management itself: the word only
        $this->get(route('desk.index', ['order' => $this->order->id, 'embed' => 1]))->assertSee('Copy tracking link'); // the Order activity popup: the parcel too

        // Returned: the last step says so; a link that is not https is never shown.
        DB::table('shipments')->where('order_id', $this->order->id)->update(['tracking_link' => 'javascript:alert(1)', 'courier_status' => 'cancelled']);
        $this->get(route('orders.show', $this->order))->assertSee('Fake: Cancelled')->assertSee('Cancelled: coming back to us.')->assertDontSee('Copy tracking link')->assertDontSee('javascript:alert', false);
    }

    public function test_re_sync_is_for_booking_and_parcel_status_people_once_a_minute(): void
    {
        $nobody = User::factory()->create();
        $this->actingAs($nobody)->post(route('shipping.resync'))->assertForbidden();

        $this->actingAs($this->owner());
        $this->from('/issues')->post(route('shipping.resync'))->assertRedirect('/issues')->assertSessionHas('success');
        $this->assertNotNull(Cache::get(ShippingController::RESYNC_AT));
        $this->from('/issues')->post(route('shipping.resync'))->assertSessionHas('success', 'Checked less than a minute ago. Try again in a minute.');
        $this->get('/issues')->assertSee('Last checked');
    }

    public function test_bigger_issue_goes_to_the_moderator_with_a_timer_and_escalates_when_late(): void
    {
        $this->actingAs($this->owner());
        $this->post("/hotline/{$this->order->id}/issue", ['verdict' => 'true', 'issue_type' => 'partial', 'rider_phone' => '01811111111', 'note' => 'Wants only one item'])
            ->assertSessionHas('success');

        $issue = DB::table('delivery_issues')->first();
        $this->assertSame($this->agent->id, $issue->assigned_to);
        $this->assertSame('01811111111', $issue->rider_phone);
        $this->assertDatabaseHas('app_notifications', ['user_id' => $this->agent->id, 'priority' => 'urgent']);

        $this->actingAs($this->agent)->get('/issues')->assertOk()->assertSee('Wants only one item');
        // Search and filters: by order number, and Overdue (not yet).
        $no = DB::table('orders')->where('id', $issue->order_id)->value('order_no');
        $this->get('/issues?q='.$no)->assertOk()->assertSee('Wants only one item');
        $this->get('/issues?q='.$this->cn)->assertOk()->assertSee('Wants only one item'); // by the CN too
        DB::table('shipments')->where('consignment_id', $this->cn)->update(['consignment_id' => '171234567']); // a CN that starts like a phone
        $this->get('/issues?q=171234567')->assertOk()->assertSee('Wants only one item');
        DB::table('shipments')->where('consignment_id', '171234567')->update(['consignment_id' => $this->cn]);
        $this->get('/issues?q=999999999')->assertOk()->assertDontSee('Wants only one item');
        $this->get('/issues?q=IQ99999')->assertOk()->assertDontSee('Wants only one item')->assertSee('No issue matches these filters.');
        $this->get('/issues?show=overdue')->assertOk()->assertDontSee('Wants only one item');

        $this->travel(2)->hours();
        Artisan::call('issues:escalate');
        $this->assertNotNull(DB::table('delivery_issues')->value('escalated_at'));
        Artisan::call('issues:escalate');
        $this->assertSame(1, DB::table('order_notes')->where('body', 'like', '%sent to managers%')->count()); // once
    }

    public function test_owner_closes_the_issue_and_urgent_highlight_ends(): void
    {
        $this->actingAs($this->owner())->post("/hotline/{$this->order->id}/issue", ['issue_type' => 'no_answer', 'verdict' => 'true']);
        $issue = DB::table('delivery_issues')->value('id');

        $this->actingAs($this->agent)->post("/issues/{$issue}/resolve", ['resolution' => 'delivered', 'note' => 'Called, received'])->assertSessionHas('success');

        $this->assertSame('delivered', DB::table('delivery_issues')->value('resolution'));
        $this->assertSame(0, DB::table('app_notifications')->where('subject_id', $this->order->id)->where('priority', 'urgent')->whereNull('acted_at')->count());

        $other = User::factory()->create();
        $other->roles()->attach(DB::table('roles')->where('system_key', 'moderator')->value('id'));
        app(PermissionService::class)->bump();
        $this->actingAs($this->owner())->post("/hotline/{$this->order->id}/issue", ['issue_type' => 'address', 'verdict' => 'true']);
        $second = DB::table('delivery_issues')->whereNull('resolved_at')->value('id');
        // One courier number: any colleague may solve it, sees both people on the list, and earns the points for helping.
        (new PointsSeeder)->run();
        $this->actingAs($other)->get('/issues')->assertOk()->assertSee($this->order->order_no);
        $this->post("/issues/{$second}/resolve", ['resolution' => 'solved'])->assertSessionHas('success');
        $this->assertSame($other->id, (int) DB::table('delivery_issues')->where('id', $second)->value('resolved_by'));
        $this->assertEquals(4, DB::table('point_ledger')->where('user_id', $other->id)->where('trigger_key', 'issue_solved')->sum('points'));
    }

    public function test_an_issue_goes_to_a_free_colleague_and_moves_on_when_its_person_takes_a_break(): void
    {
        // The order's person is away (no shift): the issue goes to the colleague at work, not only to managers.
        $helper = User::factory()->create(['last_seen_at' => now()]);
        $helper->roles()->attach(DB::table('roles')->where('system_key', 'moderator')->value('id'));
        app(PermissionService::class)->bump();
        $service = app(DeliveryIssueService::class);
        DB::table('users')->where('id', $this->order->moderator_id)->update(['is_active' => false]);
        $id = $service->open($this->order->fresh(), 'address', null, null, null);
        $this->assertSame($helper->id, (int) DB::table('delivery_issues')->where('id', $id)->value('assigned_to'));

        // The helper goes on a break: nobody else is at work, so it moves to the managers.
        $this->assertSame(1, $service->reroute($helper->id));
        $this->assertNull(DB::table('delivery_issues')->where('id', $id)->value('assigned_to'));
    }

    public function test_small_issue_is_saved_on_the_timeline(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner)->post("/hotline/{$this->order->id}/solved", ['note' => 'Customer coming down in 5 minutes', 'rider_phone' => '01811111111'])->assertSessionHasErrors('verdict'); // what the customer said is asked here too
        $this->post("/hotline/{$this->order->id}/solved", ['note' => 'Customer coming down in 5 minutes', 'rider_phone' => '01811111111', 'verdict' => 'true'])->assertSessionHas('success');

        $this->assertDatabaseHas('order_notes', ['order_id' => $this->order->id, 'note_type' => 'rider']);
        // The same rider call as from Communication: counted in the Riders report and as work.
        $this->assertDatabaseHas('rider_calls', ['order_id' => $this->order->id, 'consignment_id' => $this->cn, 'claim' => 'other', 'verdict' => 'true',
            'action' => 'solved', 'note' => 'Customer coming down in 5 minutes', 'rider_phone' => '01811111111', 'handled_by' => $owner->id]);

        // Bigger issue: a rider call sent on, with its delivery issue.
        $this->post("/hotline/{$this->order->id}/issue", ['issue_type' => 'address', 'note' => 'Lane closed', 'verdict' => 'false'])->assertSessionHas('success');
        $call = DB::table('rider_calls')->where('action', 'moderator')->first();
        $this->assertSame(['address', 'address'], [$call->claim, DB::table('delivery_issues')->where('id', $call->delivery_issue_id)->value('issue_type')]);
        $this->get(route('riders-report.index'))->assertOk()->assertSee('Address wrong or not found');
    }

    public function test_the_dashboard_counts_a_moderators_own_numbers_and_the_shop_for_managers(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner)->post("/hotline/{$this->order->id}/issue", ['issue_type' => 'address', 'verdict' => 'true']); // the agent's order: their issue
        DB::table('delivery_issues')->insert(['order_id' => $this->order->id, 'issue_type' => 'other', 'note' => 'Someone else', 'assigned_to' => null, 'created_at' => now(), 'updated_at' => now()]);

        // The moderator: their own numbers, each the same as the list it opens.
        $this->actingAs($this->agent)->get('/dashboard')->assertOk()
            ->assertSeeInOrder(['My orders today', '1'])->assertSeeInOrder(['I confirmed today', '1'])->assertSeeInOrder(['My delivery issues', '1'])
            ->assertDontSee('Open delivery issues')->assertSee('Waiting to be taken');
        // The owner: the whole shop, live counts under Needs action now (today's counts are in the dated cards instead).
        $this->actingAs($owner)->get('/dashboard')->assertSeeInOrder(['Needs action now', 'Open delivery issues', '2'])->assertDontSee('Confirmed today')->assertDontSee('My orders today');
    }

    public function test_the_dashboard_money_is_for_owner_and_manager_and_keeps_the_dates_until_clear(): void
    {
        // The moderator: no money on their home.
        $this->actingAs($this->agent)->get('/dashboard')->assertOk()->assertDontSee('Profit after ads')->assertDontSee('Orders by hour');

        $owner = $this->owner();
        $this->actingAs($owner)->get('/dashboard')->assertOk()
            // The Profit card is off until costs, stock and accounting are in (config app.dashboard_profit).
            ->assertSeeInOrder(['Needs action now', 'How the business is doing', 'Products and stock', 'Steadfast balance'])->assertSee('Orders by hour')->assertDontSee('Profit after ads');
        // Steadfast balance = Steadfast's own balance (read every 30 minutes), said plainly when not read yet.
        $this->get('/dashboard')->assertSee('Not read from Steadfast yet');
        Cache::forever(PullCourierPayouts::BALANCE_KEY, ['amount' => 95099.0, 'at' => now()->toIso8601String()]);
        $this->get('/dashboard')->assertSeeInOrder(['Steadfast balance', '৳95,099', 'Checked ']);
        // Beside it, our own count and what a rider still holds (delivered, Steadfast has not approved it yet).
        $this->get('/dashboard')->assertSeeInOrder(['Steadfast will pay', 'parcels delivered, not paid yet', 'Delivered, rider has not paid in', '0 parcels waiting for Steadfast approval']);
        DB::table('shipments')->update(['courier_status' => 'delivered_approval_pending', 'collected_amount' => null, 'payout_id' => null]);
        $rider = $this->get('/dashboard')->viewData('money')['riderHas'];
        $this->assertSame([1, (float) DB::table('shipments')->value('cod_amount')], [(int) $rider->n, (float) $rider->money]);
        // The whole Money we get card is the Owner's only: a manager (other money on the home) does not see it.
        $manager = User::factory()->create();
        $manager->roles()->attach($this->role(['analysis.view'], [], 'Manager')->id);
        $this->actingAs($manager)->get('/dashboard')->assertOk()->assertSee('Products and stock')->assertDontSee('Money we get')
            ->assertDontSee('Steadfast balance')->assertDontSee('৳95,099')->assertDontSee('Steadfast paid us')->assertDontSee('Advance received');
        $this->actingAs($owner);
        // The balance read itself: Steadfast's get_balance, read only.
        Http::fake(['*/get_balance' => Http::response(['status' => 200, 'current_balance' => 1234.5])]);
        $this->assertSame(1234.5, (new SteadfastDriver(['api_key' => 'k', 'secret_key' => 's']))->balance());
        config(['app.dashboard_profit' => true]);
        $this->get('/dashboard')->assertOk()->assertSeeInOrder(['How the business is doing', 'Profit after ads', 'Products and stock']);
        config(['app.dashboard_profit' => false]);
        $this->assertSame(1, array_sum($this->get('/dashboard')->viewData('money')['hours'])); // the order made in setUp, today

        // Cost per order is in dollars: the dollars spent over the orders confirmed (the rate changes per purchase).
        $acc = DB::table('ad_accounts')->insertGetId(['platform' => 'meta', 'name' => 'T5 TEST', 'timezone' => 'Asia/Dhaka', 'is_active' => true]);
        DB::table('ad_spend_daily')->insert(['ad_account_id' => $acc, 'spend_date' => today()->toDateString(), 'spend_usd' => 50, 'bdt_cost' => 6350, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('ad_cost_days')->insert(['day' => today()->toDateString(), 'bdt_cost' => 6350, 'orders' => 1, 'per_order' => 6350, 'updated_at' => now()]);
        $res = $this->get('/dashboard');
        $this->assertSame(50.0, $res->viewData('money')['adUsd']);
        $this->assertSame(1, (int) $res->viewData('money')['confirmed']->n); // the order made in setUp, confirmed today
        $res->assertSee('$50.00')->assertSee('Ad dollars per confirmed order');
        // Under Confirmed: the count per channel, and a channel with none is not shown.
        DB::table('orders')->where('id', $this->order->id)->update(['channel' => 'messenger']);
        $res = $this->get('/dashboard');
        $this->assertSame(['messenger' => 1], $res->viewData('money')['confirmedBy']);
        $res->assertSee('title="Messenger"', false)->assertDontSee('title="Website"', false)->assertDontSee('title="Phone call"', false);
        // Under Confirmed: how many of them wait for their stock now; nothing is written when there are none.
        $res->assertDontSee('Pre-order: ');
        $was = DB::table('orders')->where('id', $this->order->id)->first(['status_id', 'hold_reason_id']);
        DB::table('orders')->where('id', $this->order->id)->update(['status_id' => \App\Models\OrderStatus::idFor('hold'), 'hold_reason_id' => DB::table('status_reasons')->where('system_key', 'awaiting_stock')->value('id')]);
        $res = $this->get('/dashboard');
        $this->assertSame([1, 1], [(int) $res->viewData('money')['confirmed']->n, (int) $res->viewData('money')['confirmed']->preorder]);
        $res->assertSee('Pre-order: 1');
        DB::table('orders')->where('id', $this->order->id)->update((array) $was);
        // The P&L shares the same day's cost over the same confirmed orders, so the two never disagree.
        app(AdCostService::class)->refreshCostDays();
        $this->assertEquals([1, 6350.0], [(int) DB::table('ad_cost_days')->value('orders'), (float) DB::table('ad_cost_days')->value('per_order')]);

        // The date chips switch in place: the chips are marked and only #dash-money is swapped (a plain link without JS).
        $this->get('/dashboard')->assertSee('id="dash-money"', false)->assertSee('data-dash-pick', false)->assertSee('data-dash-form', false)->assertSee('data-dash-cards', false);
        $this->actingAs($this->agent)->get('/dashboard')->assertDontSee('id="dash-money"', false);
        // Every page: a tap that opens another page dims it at once (the login page too).
        $this->get('/dashboard')->assertSee('id="page-loading"', false);
        $this->actingAs($owner);
        // Dates picked stay until Clear.
        $this->get('/dashboard?from=2026-01-01&to=2026-01-31')->assertOk();
        $money = $this->get('/dashboard')->viewData('money');
        $this->assertSame(['2026-01-01', '2026-01-31'], [$money['from'], $money['to']]);
        $this->assertCount(31, $money['days']);
        $this->get('/dashboard?clear=1')->assertDontSee('2026-01-31');
        $this->assertSame(today()->toDateString(), $this->get('/dashboard')->viewData('money')['from']);
    }

    public function test_parcel_status_and_rider_calls_find_the_parcel_the_same_way(): void
    {
        $this->actingAs($this->owner());
        foreach ([$this->cn, $this->order->order_no, '+8801712345678'] as $q) {
            $this->get('/hotline?q='.urlencode($q))->assertSee($this->order->order_no);
            $this->getJson('/rider-calls/find?q='.urlencode($q))->assertJson(['found' => true, 'order_no' => $this->order->order_no]);
        }
    }

    public function test_an_issue_waits_for_no_one_who_is_off_work_and_costs_them_nothing(): void
    {
        (new PointsSeeder)->run();
        // 3 AM: outside every shift. The issue goes to the managers by name, not to the person at home.
        $this->travelTo(today()->setTime(3, 0));
        $this->actingAs($this->owner())->post("/hotline/{$this->order->id}/issue", ['verdict' => 'true', 'issue_type' => 'partial', 'note' => 'Night call']);
        $this->assertNull(DB::table('delivery_issues')->value('assigned_to'));

        // An issue given while at work whose shift then ended: handed to managers, no minus point.
        DB::table('delivery_issues')->update(['assigned_to' => $this->agent->id, 'sla_due_at' => now()->subMinute()]);
        Artisan::call('issues:escalate');
        $this->assertNotNull(DB::table('delivery_issues')->value('escalated_at'));
        $this->assertSame(0.0, (float) DB::table('point_ledger')->where('user_id', $this->agent->id)->where('points', '<', 0)->sum('points'));
        $this->assertSame(1, DB::table('order_notes')->where('body', 'Issue still open and its person is off work: sent to managers.')->count());
    }
}
