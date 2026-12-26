<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\User;
use App\Services\Courier\CourierUpdateProcessor;
use App\Services\Courier\Data\BookingRequest;
use App\Services\Courier\Data\CourierUpdate;
use App\Services\Courier\FakeCourierDriver;
use App\Services\Orders\DeskService;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderPresence;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderStateMachine;
use App\Services\Packaging\ScanService;
use App\Services\PermissionService;
use App\Services\Points\PointHooks;
use App\Services\SettingsService;
use App\Services\Work\BreakService;
use App\Services\Work\DeskRules;
use App\Services\Work\WorkCalendar;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\CustomerSeeder;
use Database\Seeders\OrderConfigSeeder;
use Database\Seeders\PointsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DeskTest extends TestCase
{
    use RefreshDatabase;

    private User $mahim;

    private User $rima;

    private ProductVariant $variant;

    private int $phone = 1712345000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-05 10:00:00')); // a Monday inside office hours
        (new CatalogSeeder)->run();
        (new CustomerSeeder)->run();
        (new OrderConfigSeeder)->run();
        (new PointsSeeder)->run();
        Artisan::call('notifications:sync');
        OrderStatus::forget();
        // A batch of one: each Take next gives exactly the oldest order. The countdown is off by default; most tests here cover it switched on.
        app(SettingsService::class)->set(['desk.active_limit' => 1, 'desk.timer_enabled' => true, 'desk.assign_on_arrival' => false]);

        $role = $this->role(['orders.view' => 'own', 'orders.create', 'orders.edit', 'orders.take'], [], 'Moderator');
        $this->mahim = User::factory()->create(['name' => 'Mahim']);
        $this->rima = User::factory()->create(['name' => 'Rima']);
        $this->mahim->roles()->attach($role->id);
        $this->rima->roles()->attach($role->id);
        app(PermissionService::class)->bump();

        Product::factory()->withVariant(600, ['sku' => 'DATE-500'])->create(['name' => 'Dates']);
        $this->variant = ProductVariant::firstWhere('sku', 'DATE-500');
    }

    private function web(): Order
    {
        return app(OrderService::class)->create([
            'channel' => 'web', 'phone' => '0'.($this->phone++), 'name' => 'Customer', 'address_line' => 'Road 1',
            'items' => [['variant_id' => $this->variant->id, 'qty' => 1]],
        ], null, 'webhook');
    }

    private function key(Order $o): string
    {
        return OrderStatus::map()[$o->fresh()->status_id]['key'];
    }

    private function desk(): DeskService
    {
        return app(DeskService::class);
    }

    private function act(Order $o, string $action, array $extra = [])
    {
        if ($action === 'no_response' && auth()->id()) {
            $this->proofCall($o->id, auth()->id()); // each try has its call proof
        }

        return $this->post("/desk/{$o->id}/act", ['action' => $action, 'lock_version' => $o->fresh()->lock_version] + $extra);
    }

    public function test_a_held_order_goes_back_to_where_it_was_held_never_to_an_earlier_step(): void
    {
        $machine = app(OrderStateMachine::class);
        $hold = DB::table('status_reasons')->where('reason_type', 'hold')->value('id');
        $this->actingAs($this->mahim);

        // Held during the call: the call comes back.
        $calling = $this->web();
        $this->desk()->assign($calling->id, $this->mahim->id, 'claimed');
        $machine->transition($calling, 'record_verified', $this->mahim);
        $machine->transition($calling->fresh(), 'hold', $this->mahim, 'user', $hold);
        $this->get("/desk?tab=hold&order={$calling->id}")->assertSee('Resume, call next');
        $this->assertEqualsCanonicalizing(['record_verified', 'confirmed', 'cancelled'], collect($machine->allowedTargets($calling->fresh(), $this->mahim))->pluck('key')->all());

        // Held after Confirmed: straight to booking, no second call.
        $confirmed = $this->web();
        $this->desk()->assign($confirmed->id, $this->mahim->id, 'claimed');
        $machine->transition($confirmed, 'record_verified', $this->mahim);
        $machine->transition($confirmed->fresh(), 'confirmed', $this->mahim);
        $machine->transition($confirmed->fresh(), 'hold', $this->mahim, 'user', $hold);
        $this->get("/desk?tab=hold&order={$confirmed->id}")->assertSee('Send to packaging')->assertDontSee('Resume, call next');
        $this->assertNotContains('record_verified', collect($machine->allowedTargets($confirmed->fresh(), $this->mahim))->pluck('key'));
        $this->act($confirmed, 'resume')->assertSessionHasErrors('status');
        $this->assertSame('hold', $this->key($confirmed));
        $this->act($confirmed, 'back_to_send')->assertSessionHas('success');
        $this->assertSame('ready_for_packaging', $this->key($confirmed)); // booked right away
    }

    public function test_clicking_a_new_order_notice_takes_the_next_order_or_says_who_has_it(): void
    {
        app(SettingsService::class)->set(['desk.active_limit' => 1]); // the shop default: one at a time
        $older = $this->web();
        $newer = $this->web();
        // Mahim clicks the notice of the newer one: he gets the oldest (no jumping the queue).
        $this->actingAs($this->mahim)->get("/desk/notice/{$newer->id}")->assertRedirect("/desk?tab=verify&order={$older->id}");
        $this->assertSame($this->mahim->id, $older->fresh()->moderator_id);
        // Clicking again while that one runs (its 10-minute timer started on Take next): back to it, nothing taken.
        $this->get("/desk/notice/{$newer->id}")->assertRedirect("/desk?tab=verify&order={$older->id}")
            ->assertSessionHas('success', "Your timer is running on {$older->order_no}. Finish it first, then press Take next.");
        $this->assertNull($newer->fresh()->moderator_id);
        // Rima clicks the same notice: she gets the newer one; Mahim clicking his own opens it.
        $this->actingAs($this->rima)->get("/desk/notice/{$newer->id}")->assertRedirect("/desk?tab=verify&order={$newer->id}");
        $this->actingAs($this->mahim)->get("/desk/notice/{$older->id}")->assertRedirect("/desk?tab=verify&order={$older->id}");
        $this->get("/desk/notice/{$newer->id}")->assertSessionHas('success', "{$newer->order_no} is already with Rima.");

        // Room for more (limit 3) but a 10-minute timer runs: the click goes back to that order, nothing is taken.
        app(SettingsService::class)->set(['desk.active_limit' => 3]);
        $third = $this->web();
        $this->assertNotNull($older->fresh()->action_due_at); // still running from Take next
        $this->get("/desk/notice/{$third->id}")->assertRedirect("/desk?tab=verify&order={$older->id}")
            ->assertSessionHas('success', "Your timer is running on {$older->order_no}. Finish it first, then press Take next.");
        $this->assertNull($third->fresh()->moderator_id);
    }

    /** The admin's number on a points rule (0 = off, - takes away, + adds). */
    private function points(string $trigger, float $points): void
    {
        DB::table('point_rules')->where('trigger_key', $trigger)->whereNotExists(fn ($q) => $q->selectRaw('1')->from('point_rule_conditions')->whereColumn('rule_id', 'point_rules.id'))
            ->update(['points' => $points]);
    }

    public function test_owner_sees_everyones_orders_with_search_and_filters_and_a_moderator_only_their_own(): void
    {
        [$a, $b, $c] = [$this->web(), $this->web(), $this->web()];
        $a->forceFill(['ship_name' => 'Anika Rahman'])->save();
        $b->forceFill(['ship_name' => 'Babul Mia'])->save();
        $c->forceFill(['ship_name' => 'Chandni Akter'])->save();
        $this->actingAs($this->mahim)->post('/desk/next'); // Mahim holds a
        $this->actingAs($this->rima)->post('/desk/next');  // Rima holds b; c is nobody's

        // A moderator: the same page, their own orders only, also when searching; no owner controls.
        $this->actingAs($this->mahim)->get('/desk?tab=verify')->assertOk()->assertSee('Anika Rahman')->assertDontSee('Babul Mia')->assertDontSee('Chandni Akter')
            ->assertDontSee('Everyone')->assertSee('With courier')->assertSee('Delivered');
        // What they finished shows in the ended stages, today's, and only their own.
        $a2 = $this->web();
        $b2 = $this->web();
        $a2->forceFill(['ship_name' => 'Done By Mahim', 'moderator_id' => $this->mahim->id, 'status_id' => OrderStatus::idFor('delivered')])->save();
        $b2->forceFill(['ship_name' => 'Done By Rima', 'moderator_id' => $this->rima->id, 'status_id' => OrderStatus::idFor('delivered')])->save();
        $this->get('/desk?tab=delivered')->assertOk()->assertSee('Done By Mahim')->assertDontSee('Done By Rima');
        $this->get('/desk?tab=verify&q=Babul')->assertOk()->assertDontSee('Babul Mia');
        $this->get('/desk?tab=verify&who=all&moderator='.$this->rima->id)->assertOk()->assertDontSee('Babul Mia'); // the address cannot widen it

        // A moderator picks dates for their own orders: today's are there, a custom day before they came has none.
        $this->get('/desk?tab=verify&range=today')->assertOk()->assertSee('Anika Rahman')->assertSee('All open');
        $this->get('/desk?tab=verify&range=custom&from=2026-10-01&to=2026-10-02')->assertOk()->assertDontSee('Anika Rahman');

        // The owner: everyone's, with who has each one, the ended stages, search and the person filter.
        $this->actingAs($this->owner())->get('/desk?tab=verify')->assertOk()->assertSee('Anika Rahman')->assertSee('Babul Mia')->assertSee('Chandni Akter')
            ->assertSee('Mahim')->assertSee('Rima')->assertSee('Nobody yet')->assertSee('Everyone')->assertSee('With courier')->assertSee('Cancelled');
        $this->get('/desk?tab=verify&q=babul')->assertOk()->assertSee('Babul Mia')->assertDontSee('Anika Rahman');
        // A search with no stage picked finds an order wherever it is, says its stage, and is not held to today.
        $b->forceFill(['status_id' => OrderStatus::idFor('delivered'), 'updated_at' => now()->subDays(5)])->save();
        $this->get('/desk?q=babul')->assertOk()->assertSee('Babul Mia')->assertSee('1 order found')->assertSee('Delivered');
        $this->get('/desk?q=0000000')->assertOk()->assertSee('Nothing here.');
        $b->forceFill(['status_id' => OrderStatus::idFor('new'), 'updated_at' => now()])->save();
        $this->get('/desk?tab=verify&q='.$a->order_no)->assertOk()->assertSee('Anika Rahman')->assertDontSee('Babul Mia');
        $this->get('/desk?tab=verify&moderator='.$this->rima->id)->assertOk()->assertSee('Babul Mia')->assertDontSee('Anika Rahman')->assertDontSee('Chandni Akter');
        $this->get('/desk?tab=verify&who=mine')->assertOk()->assertDontSee('Anika Rahman')->assertDontSee('Babul Mia');
        // The owner opens anyone's order with its details; it stays with its moderator.
        $this->get('/desk?tab=verify&order='.$b->id)->assertOk()->assertSee($b->order_no);
        $this->assertSame($this->rima->id, $b->fresh()->moderator_id);
        // A range hides older open work from the list; "All open" never does.
        $this->travelTo(now()->addDay());
        $this->get('/desk?tab=verify&range=yesterday')->assertOk()->assertSee('Anika Rahman');
        $this->travelTo(now()->addDays(2));
        $this->get('/desk?tab=verify&range=today')->assertOk()->assertDontSee('Anika Rahman');
        $this->get('/desk?tab=verify&range=yesterday')->assertOk()->assertDontSee('Anika Rahman');
        $this->get('/desk?tab=verify')->assertOk()->assertSee('Anika Rahman');
    }

    public function test_take_next_gives_a_batch_and_the_next_batch_only_when_all_are_done(): void
    {
        app(SettingsService::class)->set(['desk.active_limit' => 2]);
        [$a, $b, $c] = [$this->web(), $this->web(), $this->web()];

        $this->actingAs($this->mahim)->get('/desk')->assertSee('Take next 2');
        $this->post('/desk/next')->assertRedirect(route('desk.index', ['tab' => 'verify', 'order' => $a->id]));
        $this->assertSame($this->mahim->id, $a->fresh()->moderator_id); // oldest first, not picked
        $this->assertSame($this->mahim->id, $b->fresh()->moderator_id);
        $this->assertNull($c->fresh()->moderator_id);
        $this->assertNotNull($a->fresh()->action_due_at); // the clock runs on one of them only
        $this->assertNull($b->fresh()->action_due_at);

        // One of the two done is not enough: the next batch waits for both.
        $this->act($a, 'verify');
        $this->assertSame('record_verified', $this->key($a));
        $this->travel(4)->seconds();
        $this->post('/desk/next');
        $this->assertNull($c->fresh()->moderator_id);
        $this->get('/desk')->assertOk()->assertSee('Finish your 2 orders first');

        DB::table('orders')->whereIn('id', [$a->id, $b->id])->update(['status_id' => OrderStatus::idFor('confirmed'), 'action_due_at' => null]);
        $this->travel(4)->seconds();
        $this->post('/desk/next');
        $this->assertSame($this->mahim->id, $c->fresh()->moderator_id);

        // The admin's own number for one person: Rima gets one at a time, and 0 means no website orders at all.
        [$d, $e] = [$this->web(), $this->web()];
        $this->rima->update(['desk_limit' => 1]);
        $this->assertSame($d->id, $this->desk()->takeNext($this->rima->fresh())->id);
        $this->assertNull($e->fresh()->moderator_id);
        $other = User::factory()->create(['name' => 'Jesi', 'desk_limit' => 0]);
        $other->roles()->attach($this->mahim->roles()->first()->id);
        $this->expectExceptionMessage('You do not take website orders.');
        $this->desk()->takeNext($other);
    }

    public function test_going_over_the_time_limit_is_logged_and_scored_and_the_order_stays(): void
    {
        $this->points('timer_missed', -1);
        $this->points('timer_beaten', 1);
        $this->mahim->update(['desk_limit' => 2, 'desk_timer_minutes' => 8]);
        [$a, $b] = [$this->web(), $this->web()];
        $this->desk()->takeNext($this->mahim);

        $this->assertNotNull($a->fresh()->action_due_at); // the oldest has the clock: his own 8 minutes
        $this->assertNull($b->fresh()->action_due_at);
        $this->assertDatabaseHas('order_work_logs', ['order_id' => $a->id, 'user_id' => $this->mahim->id, 'limit_minutes' => 8, 'done_at' => null]);

        $this->travel(9)->minutes();
        Artisan::call('desk:tick');

        // Over time: still his (he may be on the call), logged and scored once.
        $this->assertSame($this->mahim->id, $a->fresh()->moderator_id);
        $this->assertNotNull($a->fresh()->timer_overran_at);
        $this->assertDatabaseHas('order_work_logs', ['order_id' => $a->id, 'overran' => true, 'done_at' => null]);
        Artisan::call('desk:tick');
        $this->assertSame(-1.0, (float) DB::table('point_ledger')->where('user_id', $this->mahim->id)->sum('points'));

        // His next order gets the clock when it is open in front of him; the late one can still be worked.
        $this->assertNull($b->fresh()->action_due_at);
        $this->actingAs($this->mahim)->get('/desk?tab=verify&order='.$b->id)->assertOk();
        $this->assertNotNull($b->fresh()->action_due_at);
        $this->act($a, 'verify');
        $this->assertSame('record_verified', $this->key($a));
        $this->assertNull($a->fresh()->timer_overran_at);
        $log = DB::table('order_work_logs')->where('order_id', $a->id)->first();
        $this->assertSame('record_verified', $log->outcome);
        $this->assertGreaterThanOrEqual(540, $log->seconds);

        // In time: the + rule pays.
        $this->travel(2)->minutes();
        $this->act($b, 'verify');
        $this->assertSame(0.0, (float) DB::table('point_ledger')->where('user_id', $this->mahim->id)->sum('points'));
        $this->assertDatabaseHas('order_work_logs', ['order_id' => $b->id, 'overran' => false, 'outcome' => 'record_verified']);
    }

    public function test_an_order_left_untouched_long_after_its_time_limit_goes_back_to_new(): void
    {
        [$a, $b] = [$this->web(), $this->web()];
        $this->actingAs($this->mahim)->post('/desk/next');
        $this->travel(11)->minutes();

        // Opening the desk after the time is up says so; the order stays.
        $this->get('/desk')->assertOk()->assertSee('Time limit passed on '.$a->order_no);
        $this->assertSame($this->mahim->id, $a->fresh()->moderator_id);

        // An hour later with nothing done: back to New for anyone, without a second penalty; the managers are told who left it.
        $boss = $this->manager();
        DB::table('roles')->where('id', $boss->roles()->value('roles.id'))->update(['system_key' => 'manager']);
        $this->travel(61)->minutes();
        Artisan::call('desk:tick');
        $this->assertNull($a->fresh()->moderator_id);
        $this->assertNull($a->fresh()->timer_overran_at);
        $this->assertDatabaseHas('order_work_logs', ['order_id' => $a->id, 'outcome' => 'idle', 'overran' => true]);
        $this->assertSame($a->id, $this->desk()->takeNext($this->rima)->id);
        $this->assertDatabaseHas('app_notifications', ['user_id' => $boss->id, 'title' => 'Mahim left '.$a->order_no.' untouched for 60 minutes']);
    }

    public function test_extra_time_once_per_order_with_a_daily_limit_and_a_small_cost(): void
    {
        app(SettingsService::class)->set(['desk.extend_daily_limit' => 1]);
        [$a, $b] = [$this->web(), $this->web()];
        $this->actingAs($this->mahim)->post('/desk/next');
        $due = $a->fresh()->action_due_at;

        $this->travel(8)->minutes();
        $this->get('/desk')->assertOk()->assertSee('+5 min');
        $this->post("/desk/{$a->id}/extend")->assertSessionHas('success');
        $this->assertTrue($a->fresh()->action_due_at->equalTo($due->copy()->addMinutes(5)));
        $this->assertSame(-0.5, (float) DB::table('point_ledger')->where('user_id', $this->mahim->id)->sum('points'));

        $this->post("/desk/{$a->id}/extend")->assertSessionHasErrors('order'); // once per order

        // 12 minutes after taking it: still mine thanks to the extra time.
        $this->travel(4)->minutes();
        $this->act($a, 'verify')->assertSessionHas('success');
        $this->assertSame($this->mahim->id, $a->fresh()->moderator_id);

        // Daily limit of 1 is used up.
        $this->act($a, 'confirm');
        $this->travel(4)->seconds();
        $this->post('/desk/next');
        $this->post("/desk/{$b->id}/extend")->assertSessionHasErrors('order');
    }

    public function test_acting_in_time_stops_the_timer(): void
    {
        $a = $this->web();
        $this->actingAs($this->mahim)->post('/desk/next');
        $this->act($a, 'verify')->assertSessionHas('success');

        $this->assertSame('record_verified', $this->key($a));
        $this->assertNull($a->fresh()->action_due_at); // the action stopped the clock
        $this->get('/desk?tab=call')->assertOk();
        $this->assertNotNull($a->fresh()->action_due_at); // open again to call: a fresh 10 minutes
        $this->travel(5)->minutes();
        $this->act($a, 'confirm', ['note' => 'will take it'])->assertSessionHas('success');

        $this->assertSame('ready_for_packaging', $this->key($a)); // confirm books the courier right away
        $this->assertNull($a->fresh()->action_due_at);
        $this->assertDatabaseHas('order_notes', ['order_id' => $a->id, 'note_type' => 'call']);
        $this->travel(30)->minutes();
        Artisan::call('desk:tick');
        $this->assertSame($this->mahim->id, $a->fresh()->moderator_id);
    }

    public function test_a_due_call_back_goes_to_a_free_colleague_while_its_person_is_away_and_stays_theirs(): void
    {
        app(SettingsService::class)->set(['desk.cover_after_minutes' => 30]); // the hand-over itself; the 2-hour limit has its own test
        $o = $this->web();
        $this->desk()->assign($o->id, $this->mahim->id, 'claimed');
        app(OrderStateMachine::class)->transition($o->fresh(), 'record_verified', $this->mahim);
        app(OrderStateMachine::class)->transition($o->fresh(), 'no_answer', $this->mahim);
        DB::table('orders')->where('id', $o->id)->update(['next_call_at' => now()->subMinute()]);

        // Mahim is away (not seen), Rima is at work: Rima gets it to call; it stays Mahim's order.
        DB::table('users')->where('id', $this->rima->id)->update(['last_seen_at' => now()]);
        DB::table('users')->where('id', $this->mahim->id)->update(['last_seen_at' => now()->subHour()]);
        $this->assertSame(1, $this->desk()->coverAway());
        $o->refresh();
        $this->assertSame([$this->rima->id, $this->mahim->id], [$o->moderator_id, $o->covered_for_id]);
        $this->actingAs($this->rima)->get(route('desk.index', ['order' => $o->id]))->assertSee("Mahim's order");
        // Mahim is told where it went, to see when back (owner 2026-12-12).
        $this->assertDatabaseHas('app_notifications', ['user_id' => $this->mahim->id, 'title' => "{$o->order_no} went to Rima to call while you are away", 'body' => 'It is still your order.']);

        // Rima confirms: +3 for helping; the delivery points stay Mahim's.
        app(OrderStateMachine::class)->transition($o->fresh(), 'confirmed', $this->rima);
        $this->assertEquals(3, DB::table('point_ledger')->where('user_id', $this->rima->id)->where('trigger_key', 'order_helped')->sum('points'));
        app(PointHooks::class)->transition($o->fresh(), ['key' => 'handed_over', 'final' => false], ['key' => 'delivered', 'final' => true], null);
        $this->assertSame(1, DB::table('point_ledger')->where('user_id', $this->mahim->id)->where('trigger_key', 'order_delivered')->count());
        $this->assertSame(0, DB::table('point_ledger')->where('user_id', $this->rima->id)->where('trigger_key', 'order_delivered')->count());
    }

    public function test_an_order_waiting_for_its_advance_goes_to_a_colleague_when_its_person_is_off_work_not_on_a_break(): void
    {
        app(SettingsService::class)->set(['desk.cover_after_minutes' => 30]); // the hand-over itself; the 2-hour limit has its own test
        $o = $this->web();
        $this->desk()->assign($o->id, $this->mahim->id, 'claimed');
        $advance = (int) $this->desk()->advanceReasonId();
        DB::table('orders')->where('id', $o->id)->update(['status_id' => OrderStatus::idFor('hold'), 'hold_reason_id' => $advance, 'advance_required' => 100]);
        DB::table('users')->where('id', $this->rima->id)->update(['last_seen_at' => now()]);
        DB::table('users')->where('id', $this->mahim->id)->update(['last_seen_at' => now()->subHour()]);

        // On a break: it waits for them.
        $break = DB::table('staff_breaks')->insertGetId(['user_id' => $this->mahim->id, 'started_at' => now(), 'counts_as_break' => true]);
        DB::table('users')->where('id', $this->mahim->id)->update(['current_break_id' => $break]);
        $this->assertSame(0, $this->desk()->coverAway());

        // Off work: Rima holds it now; it stays Mahim's order.
        DB::table('users')->where('id', $this->mahim->id)->update(['current_break_id' => null]);
        $this->assertSame(1, $this->desk()->coverAway());
        $this->assertSame([$this->rima->id, $this->mahim->id], [$o->fresh()->moderator_id, $o->fresh()->covered_for_id]);
    }

    public function test_no_response_returns_after_each_delay_then_cancels(): void
    {
        app(SettingsService::class)->set(['desk.no_response_returns' => '30,300,1440']); // the mechanism, with a short list
        $a = $this->web();
        app(OrderStateMachine::class)->transition($a, 'record_verified', null, 'rule');
        $this->actingAs($this->mahim)->post('/desk/next');

        $this->act($a, 'no_response');
        $this->assertSame('no_answer', $this->key($a));
        $this->assertTrue($a->fresh()->next_call_at->equalTo(now()->addMinutes(30)));
        $this->assertSame($this->mahim->id, $a->fresh()->moderator_id); // stays with the same moderator
        $this->assertFalse($a->fresh()->had_setback); // counted only once it waited 10 minutes or more and moves on
        $this->get('/desk?tab=again')->assertSee($a->order_no);

        // Pressing again before the return time does nothing: the tries are not burned.
        $this->act($a, 'no_response')->assertSessionHasErrors('order');
        $this->assertSame(1, $a->fresh()->no_response_count);
        $this->assertSame('no_answer', $this->key($a));

        // 30 minutes later it is due in Call again (never back in Call: owner 2026-12-12); opening it starts the timer.
        $this->travel(31)->minutes();
        Artisan::call('desk:tick');
        $this->assertNull($a->fresh()->action_due_at);
        $this->assertNotContains($a->id, $this->get('/desk?tab=call')->viewData('list')->pluck('id')->all());
        $this->get('/desk?tab=again')->assertSee($a->order_no)->assertSee('Call now');
        $this->assertNotNull($a->fresh()->action_due_at);

        $this->act($a, 'no_response');
        $this->assertTrue($a->fresh()->next_call_at->equalTo(now()->addMinutes(300)));

        $this->travelTo($a->fresh()->next_call_at->copy()->addMinute());
        $this->act($a, 'no_response'); // third: comes back after 24 hours
        $this->assertSame('no_answer', $this->key($a));

        $this->travelTo($a->fresh()->next_call_at->copy()->addMinute());
        $this->act($a, 'no_response'); // no delay left: cancelled as unreachable
        $this->assertSame('cancelled', $this->key($a));
        $this->assertSame('unreachable', DB::table('status_reasons')->where('id', DB::table('order_events')->where('order_id', $a->id)->orderByDesc('id')->value('reason_id'))->value('system_key'));
    }

    public function test_a_return_time_outside_office_hours_waits_for_the_next_shift(): void
    {
        $this->travelTo(Carbon::parse('2026-10-05 21:50:00')); // office closes at 22:00
        $a = $this->web();
        app(OrderStateMachine::class)->transition($a, 'record_verified', null, 'rule');
        $this->actingAs($this->mahim)->post('/desk/next');
        $this->act($a, 'no_response');

        $this->assertSame('2026-10-06 09:00:00', $a->fresh()->next_call_at->toDateTimeString());
    }

    public function test_a_hold_needs_a_follow_up_date_and_a_moderator_may_keep_only_so_many(): void
    {
        app(SettingsService::class)->set(['desk.hold_limit' => 2, 'desk.timer_enabled' => false]);
        $reason = DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'customer_wait')->value('id');
        $orders = collect(range(1, 3))->map(function () {
            $o = $this->web();
            $this->desk()->assign($o->id, $this->mahim->id, 'claimed');
            if ($this->key($o) === 'new') {
                app(OrderStateMachine::class)->transition($o->fresh(), 'record_verified', $this->mahim);
            }

            return $o->fresh();
        });
        $this->actingAs($this->mahim);

        // No date: refused. With a date: held, the date kept.
        $this->act($orders[0], 'hold', ['note' => 'Customer travelling', 'reason_id' => $reason])->assertSessionHasErrors('hold_expected_date');
        $this->assertSame('record_verified', $this->key($orders[0]));
        // The customer's own story (asked to wait) needs words; a stock hold does not.
        $wait = DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'customer_wait')->value('id');
        $this->act($orders[0], 'hold', ['reason_id' => $wait, 'hold_expected_date' => today()->addDays(2)->toDateString()])->assertSessionHasErrors('note');
        $this->get('/desk?tab=call&order='.$orders[0]->id)->assertSee('Salary pele nibe');
        $this->act($orders[0], 'hold', ['note' => 'Customer travelling', 'reason_id' => $reason, 'hold_expected_date' => today()->addDays(2)->toDateString()])->assertSessionHasNoErrors();
        $this->assertSame(today()->addDays(2)->toDateString(), $orders[0]->fresh()->hold_expected_date->toDateString());
        $this->assertSame('Customer travelling', $orders[0]->fresh()->hold_note);
        $this->get(route('orders.show', $orders[0]))->assertSee('Customer travelling');
        $this->act($orders[1], 'hold', ['note' => 'Customer travelling', 'reason_id' => $reason, 'hold_expected_date' => today()->addDay()->toDateString()]);

        // The limit (2): the third is refused, so Hold cannot empty the hands for the next batch.
        $this->act($orders[2], 'hold', ['note' => 'Customer travelling', 'reason_id' => $reason, 'hold_expected_date' => today()->addDay()->toDateString()])
            ->assertSessionHasErrors(['hold_limit' => 'You already hold 2 orders on hold. Settle one of them first (call, confirm or cancel), or ask your manager for more.']);
        $this->assertSame('record_verified', $this->key($orders[2]));

        // A manager is not limited (the order page), but still gives a date.
        $boss = $this->manager();
        $this->actingAs($boss)->post("/orders/{$orders[2]->id}/transition", ['to' => 'hold', 'reason_id' => $reason, 'lock_version' => $orders[2]->fresh()->lock_version])
            ->assertSessionHasErrors('hold_expected_date');
        $this->post("/orders/{$orders[2]->id}/transition", ['to' => 'hold', 'reason_id' => $reason, 'lock_version' => $orders[2]->fresh()->lock_version, 'hold_expected_date' => today()->addDay()->toDateString()]);
        $this->assertSame('hold', $this->key($orders[2]));

        // A shop manager (the Manager role, who approves).
        $chief = User::factory()->create(['name' => 'Chief']);
        $role = $this->role(['orders.view' => 'all', 'orders.edit', 'orders.approve'], [], 'Shop manager');
        DB::table('roles')->where('id', $role->id)->update(['system_key' => 'manager']);
        $chief->roles()->attach($role->id);
        app(PermissionService::class)->bump();
        $boss = $chief;
        // At the limit, Mahim asks the manager with a reason; a second ask waits; the manager gives 4, so a third hold goes through.
        $orders[2]->forceFill(['moderator_id' => null])->save();
        $fourth = $this->web();
        $this->desk()->assign($fourth->id, $this->mahim->id, 'claimed');
        if ($this->key($fourth) === 'new') {
            app(OrderStateMachine::class)->transition($fourth->fresh(), 'record_verified', $this->mahim);
        }
        $this->actingAs($this->mahim);
        $this->act($fourth->fresh(), 'hold', ['note' => 'Customer travelling', 'reason_id' => $reason, 'hold_expected_date' => today()->addDay()->toDateString()])->assertSessionHasErrors('hold_limit');
        $this->get(route('desk.index', ['order' => $fourth->id]))->assertSee('Ask your manager');
        $this->post(route('hold-limits.ask'), ['reason' => 'Eid week, many customers ask to wait'])->assertSessionHas('success');
        $this->post(route('hold-limits.ask'), ['reason' => 'again'])->assertSessionHas('error');
        $req = DB::table('hold_limit_requests')->first();
        $this->assertSame([2, 'pending'], [(int) $req->current_limit, $req->status]);
        $this->assertDatabaseHas('app_notifications', ['user_id' => $boss->id]);
        $this->post(route('hold-limits.decide', $req->id), ['approve' => 1, 'new_limit' => 4])->assertForbidden();
        $this->actingAs($boss)->get(route('hold-limits.index'))->assertOk()->assertSee('Eid week');
        $this->post(route('hold-limits.decide', $req->id), ['approve' => 1, 'new_limit' => 4])->assertSessionHas('success');
        $this->assertSame(4, (int) $this->mahim->fresh()->desk_hold_limit);
        // A manager's own request is decided by someone else.
        DB::table('hold_limit_requests')->insert(['user_id' => $boss->id, 'current_limit' => 2, 'reason' => 'mine', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $this->post(route('hold-limits.decide', DB::table('hold_limit_requests')->where('user_id', $boss->id)->value('id')), ['approve' => 1, 'new_limit' => 9])->assertForbidden();
        $this->assertDatabaseHas('app_notifications', ['user_id' => $this->mahim->id]);
        app()->forgetInstance(DeskRules::class);
        app()->forgetInstance(DeskService::class);
        $this->actingAs($this->mahim);
        $this->act($fourth->fresh(), 'hold', ['note' => 'Customer travelling', 'reason_id' => $reason, 'hold_expected_date' => today()->addDay()->toDateString()])->assertSessionHasNoErrors();
        $this->assertSame('hold', $this->key($fourth));
    }

    public function test_on_arrival_an_order_goes_to_whoever_was_free_longest_with_chat_and_shift_rules(): void
    {
        app(SettingsService::class)->set(['desk.assign_on_arrival' => true, 'desk.assign_to_chat' => false, 'desk.chat_fallback_minutes' => 5]);
        DB::table('users')->whereIn('id', [$this->mahim->id, $this->rima->id])->update(['last_seen_at' => now()]);
        // Mahim had an order a while ago; Rima none today: Rima has been free longer.
        DB::table('order_assignments')->insert(['order_id' => $this->web()->id, 'user_id' => $this->mahim->id, 'role' => 'moderator', 'how' => 'claimed', 'started_at' => now()->subHour(), 'ended_at' => now()->subMinutes(50), 'ended_reason' => 'finished']);
        DB::table('orders')->update(['status_id' => OrderStatus::idFor('cancelled')]);

        $a = $this->web();
        $this->desk()->autoAssign();
        $this->assertSame($this->rima->id, $a->fresh()->moderator_id); // right away, no 15 minutes
        $b = $this->web();
        $this->desk()->autoAssign();
        $this->assertSame($this->mahim->id, $b->fresh()->moderator_id); // Rima's hands are full

        // Both busy, Rima in Chat mode after finishing hers: chat people do not get orders (setting)...
        DB::table('orders')->whereIn('id', [$a->id, $b->id])->update(['status_id' => OrderStatus::idFor('confirmed')]);
        DB::table('chat_sessions')->insert(['user_id' => $this->rima->id, 'started_at' => now()]);
        DB::table('orders')->where('id', $b->id)->update(['status_id' => OrderStatus::idFor('new')]); // Mahim still holds b
        $c = $this->web();
        $this->desk()->autoAssign();
        $this->assertNull($c->fresh()->moderator_id);
        // ...until the order has waited the fallback minutes with nobody else free.
        $this->travel(6)->minutes();
        DB::table('users')->whereIn('id', [$this->mahim->id, $this->rima->id])->update(['last_seen_at' => now()]);
        $this->desk()->autoAssign();
        $this->assertSame($this->rima->id, $c->fresh()->moderator_id);

        // Shifts (9:00 to 22:00): nobody new in the last 10 minutes or after; switched off, anyone online gets them (overtime).
        DB::table('orders')->update(['status_id' => OrderStatus::idFor('confirmed')]);
        DB::table('chat_sessions')->update(['ended_at' => now()]);
        $this->travelTo(Carbon::parse('2026-10-05 21:55:00'));
        DB::table('users')->whereIn('id', [$this->mahim->id, $this->rima->id])->update(['last_seen_at' => now()]);
        $d = $this->web();
        $this->desk()->autoAssign();
        $this->assertNull($d->fresh()->moderator_id);
        app(SettingsService::class)->set(['desk.respect_shifts' => false]);
        $this->desk()->autoAssign();
        $this->assertNotNull($d->fresh()->moderator_id);
    }

    public function test_orders_nobody_took_are_given_to_the_least_busy_active_moderator(): void
    {
        $a = $this->web();
        $this->desk()->takeNext($this->mahim); // Mahim now holds one; Rima none
        $b = $this->web();

        Artisan::call('desk:tick');
        $this->assertNull($b->fresh()->moderator_id); // not 15 minutes yet

        $this->travel(16)->minutes();
        // Both were "seen" 16 minutes ago: nobody active, so it waits and managers are told.
        $manager = $this->owner();
        Artisan::call('desk:tick');
        $this->assertNull($b->fresh()->moderator_id);
        $this->assertDatabaseHas('app_notifications', ['user_id' => $manager->id]);

        DB::table('users')->whereIn('id', [$this->mahim->id, $this->rima->id])->update(['last_seen_at' => now()]);
        $this->assertSame($this->mahim->id, $a->fresh()->moderator_id); // over his time limit, but still his
        $c = $this->web(); // too new to auto-assign
        Artisan::call('desk:tick');

        $this->assertSame($this->rima->id, $b->fresh()->moderator_id); // a batch at a time: only Rima's hands are empty
        $this->assertDatabaseHas('order_assignments', ['order_id' => $b->id, 'how' => 'auto']);
        $this->assertNull($c->fresh()->moderator_id);
        $this->assertDatabaseHas('app_notifications', ['user_id' => $this->rima->id, 'subject_id' => $b->id]);
    }

    public function test_send_to_packaging_books_the_courier_and_only_then_reaches_the_packers(): void
    {
        $a = $this->web();
        app(OrderStateMachine::class)->transition($a, 'record_verified', null, 'rule');
        $this->actingAs($this->mahim)->post('/desk/next');
        // Confirm books the courier right away. Here the courier is down for the first try.
        Cache::put('fake-courier:fail', 'temporary');
        $this->act($a, 'confirm')->assertSessionHas('success');
        $a->refresh();
        $this->assertSame('confirmed', $this->key($a));
        $this->assertSame('queued', $a->booking_state);
        $this->assertSame(1, $a->booking_attempts);
        $this->assertNull($a->booking_claim);
        $this->assertTrue(Carbon::parse($a->book_after)->between(now()->addSeconds(50), now()->addSeconds(70))); // next try in 1 minute

        // Not in the packaging queue before a consignment exists.
        try {
            app(OrderStateMachine::class)->transition($a->fresh(), 'ready_for_packaging', null, 'system');
            $this->fail('No consignment yet');
        } catch (ValidationException) {
        }
        $this->get('/desk')->assertDontSee('Booking failed'); // still trying: the tab shows only for a real failure

        // Not yet due: the pulse does not book. Due: the next pulse books it (no cron needed).
        $this->getJson('/desk/pulse')->assertOk();
        $this->assertSame(0, DB::table('shipments')->where('order_id', $a->id)->count());
        $this->travel(61)->seconds();
        $this->getJson('/desk/pulse')->assertOk();
        $this->assertSame(1, DB::table('shipments')->where('order_id', $a->id)->count());

        $a->refresh();
        $this->assertSame('ready_for_packaging', $this->key($a));
        $this->assertNotNull($a->active_shipment_id);
        $this->assertNotNull($a->packaging_sent_at);
        $this->assertSame('none', $a->booking_state);
        $this->get('/desk?tab=packaging')->assertSee($a->order_no)->assertSee('Waiting for a packer')->assertSee('No packer yet');
    }

    public function test_one_order_is_never_sent_twice_and_each_kind_of_failure_is_handled(): void
    {
        $desk = $this->desk();
        $machine = app(OrderStateMachine::class);
        $confirmed = function () use ($machine) {
            $o = $this->web();
            $machine->transition($o, 'record_verified', null, 'rule');
            $machine->transition($o->fresh(), 'confirmed', null, 'rule'); // its own booking runs only when the app terminates: the test drives it instead

            return $o->fresh();
        };

        // 1. Another request holds it: this one skips it, nothing is sent twice.
        $a = $confirmed();
        DB::table('orders')->where('id', $a->id)->update(['booking_claim' => 'other-request', 'booking_claimed_at' => now()]);
        $desk->runBookings([$a->id]);
        $this->assertSame(0, DB::table('shipments')->where('order_id', $a->id)->count());

        // 2. Its edit waits while the courier is being booked.
        $this->actingAs($this->mahim);
        try {
            app(OrderEditor::class)->request($a->fresh(), ['items' => [['variant_id' => $this->variant->id, 'qty' => 2]]],
                (int) DB::table('status_reasons')->where('reason_type', 'amendment')->value('id'), $this->mahim, $a->fresh()->lock_version);
            $this->fail('Edit during booking');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('being booked right now', collect($e->errors())->flatten()->first());
        }

        // 3. That request died half way. The courier does not have it: released and booked normally.
        $this->travel(6)->minutes();
        $desk->recoverStale();
        $this->assertNull($a->fresh()->booking_claim);
        $desk->runBookings([$a->id]);
        $this->assertSame(1, DB::table('shipments')->where('order_id', $a->id)->count());

        // 4. Died half way and the courier already has it: never booked again, a person checks.
        $b = $confirmed();
        app(FakeCourierDriver::class)->bookBulk([new BookingRequest(invoice: $b->order_no, recipientName: 'x', recipientPhone: '01700000000', recipientAddress: 'x', codAmount: 1, note: null)]);
        DB::table('orders')->where('id', $b->id)->update(['booking_claim' => 'dead-request', 'booking_claimed_at' => now()->subMinutes(10)]);
        $desk->recoverStale();
        $this->assertSame('failed', $b->fresh()->booking_state);
        $this->assertStringContainsString('may already be at the courier', $b->fresh()->booking_error);
        $this->assertSame(0, DB::table('shipments')->where('order_id', $b->id)->count());

        // 5. The courier refused the parcel's data: Booking failed at once, no pointless retries.
        $c = $confirmed();
        Cache::put('fake-courier:fail', 'rejected');
        $desk->runBookings([$c->id]);
        $this->assertSame('failed', $c->fresh()->booking_state);
        $this->assertSame(1, $c->fresh()->booking_attempts);

        // 6. Keys refused: the order waits (not blamed), one alert however many orders.
        $boss = User::factory()->create();
        $boss->roles()->attach(Role::firstWhere('system_key', 'owner')?->id ?? $this->role([], [], 'Owner')->id);
        DB::table('roles')->where('id', DB::table('user_roles')->where('user_id', $boss->id)->value('role_id'))->update(['system_key' => 'owner']);
        $d = $confirmed();
        $e = $confirmed();
        foreach ([$d, $e] as $o) {
            Cache::put('fake-courier:fail', 'auth');
            $desk->runBookings([$o->id]);
            $this->assertSame('queued', $o->fresh()->booking_state);
            $this->assertSame(0, $o->fresh()->booking_attempts);
        }
        $this->assertSame(1, DB::table('app_notifications')->where('title', 'The courier refused the API keys')->count());

        // 7. Temporary failures: 1 minute, 5 minutes, then Booking failed.
        $f = $confirmed();
        foreach ([1 => 'queued', 2 => 'queued', 3 => 'failed'] as $try => $state) {
            Cache::put('fake-courier:fail', 'temporary');
            DB::table('orders')->where('id', $f->id)->update(['book_after' => null]);
            $desk->runBookings([$f->id]);
            $this->assertSame($state, $f->fresh()->booking_state, "try $try");
        }

        // 8. Held before the courier was booked: no longer waiting to be booked.
        $g = $confirmed();
        $machine->transition($g->fresh(), 'hold', $this->mahim, 'user', (int) DB::table('status_reasons')->where('reason_type', 'hold')->value('id'));
        $this->assertSame('none', $g->fresh()->booking_state);

        // 9. An address the courier cannot take (IQ13400, 2026-12-16: 520 bytes, Steadfast said only "Server Error"):
        // not sent, Booking failed at once with what to do; Send to packaging says it at the click and nothing is queued.
        Cache::forget('fake-courier:fail');
        $h = $confirmed();
        DB::table('orders')->where('id', $h->id)->update(['ship_address' => str_repeat('ক', 170), 'ship_thana' => null, 'ship_district' => null, 'booking_state' => 'queued']);
        $desk->runBookings([$h->id]);
        $this->assertSame('failed', $h->fresh()->booking_state);
        $this->assertSame(1, $h->fresh()->booking_attempts);
        $this->assertStringContainsString('The address is too long for the courier. Make it at least 4 letters shorter', $h->fresh()->booking_error);
        $this->assertSame(0, DB::table('shipments')->where('order_id', $h->id)->count());
        try {
            $desk->sendToPackaging($h->fresh(), $this->mahim);
            $this->fail('Too long an address is refused at the click');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('too long for the courier', $e->getMessage());
        }
        $this->assertSame('failed', $h->fresh()->booking_state);
        // Shortened: it goes, and the note no longer says it is in packaging before the booking is done.
        DB::table('orders')->where('id', $h->id)->update(['ship_address' => str_repeat('ক', 166)]);
        $desk->sendToPackaging($h->fresh(), $this->mahim);
        $this->assertDatabaseHas('order_notes', ['order_id' => $h->id, 'body' => 'Booking the courier ('.$this->mahim->name.'). It goes to packaging when the booking is done.']);
        $desk->runBookings([$h->id]);
        $this->assertSame(1, DB::table('shipments')->where('order_id', $h->id)->count());
        $this->assertSame('ready_for_packaging', $this->key($h->fresh()));
    }

    public function test_booked_by_mistake_goes_back_to_call_and_never_gets_a_second_parcel(): void
    {
        $machine = app(OrderStateMachine::class);
        $booked = function () use ($machine) {
            $o = $this->web();
            $machine->transition($o, 'record_verified', null, 'rule');
            $this->desk()->assign($o->id, $this->mahim->id, 'claimed');
            $this->actingAs($this->mahim);
            $this->act($o, 'confirm');
            $this->assertSame('ready_for_packaging', $this->key($o));

            return $o->fresh();
        };

        // 1. Waiting for a packer: its own moderator takes it back.
        $a = $booked();
        $label = DB::table('shipment_labels')->where('order_id', $a->id)->whereNull('voided_at')->value('barcode');
        $this->get("/orders/{$a->id}")->assertSee('Booked by mistake');
        $cn = DB::table('shipments')->where('order_id', $a->id)->value('consignment_id');
        $this->post("/orders/{$a->id}/take-back", ['why' => 'Customer had not confirmed'])->assertSessionHas('success');
        $a->refresh();
        $this->assertSame('record_verified', $this->key($a));
        $this->assertNotNull($a->taken_back_at);
        $this->assertNull($a->unpack_needed_at);
        $this->assertSame(0, DB::table('shipment_labels')->where('order_id', $a->id)->whereNull('voided_at')->count());
        $this->assertDatabaseHas('app_notifications', ['title' => "Delete {$a->order_no} at the courier"]);
        $this->get("/orders/{$a->id}")->assertSee('Taken back (booked by mistake)');

        // The old label never scans.
        $packer = User::factory()->create();
        $scan = app(ScanService::class)->open($label, $packer);
        $this->assertStringContainsString('Do not pack', json_encode($scan));

        // No second parcel until the first is deleted at the courier.
        $this->act($a, 'confirm')->assertSessionHasErrors('status');
        $this->assertSame(1, DB::table('shipments')->where('order_id', $a->id)->count());
        $this->post("/orders/{$a->id}/courier-cancelled")->assertSessionHas('success');
        $this->assertNull($a->fresh()->taken_back_at);
        $this->act($a, 'confirm')->assertSessionHas('success');
        $this->assertSame('ready_for_packaging', $this->key($a));
        $this->assertSame(1, DB::table('shipments')->where('order_id', $a->id)->where('is_active', true)->count()); // the new one; the deleted one is inactive

        // 2. A packer started it: the moderator cannot, a manager can, and the packer must unpack.
        $b = $booked();
        $bLabel = DB::table('shipment_labels')->where('order_id', $b->id)->whereNull('voided_at')->value('barcode');
        app(ScanService::class)->open($bLabel, $packer);
        $this->assertSame($packer->id, (int) $b->fresh()->packer_id);
        $this->post("/orders/{$b->id}/take-back", ['why' => 'Customer had not confirmed'])->assertSessionHasErrors('order');
        $manager = User::factory()->create();
        $manager->roles()->attach($this->role(['orders.view' => 'all', 'orders.edit', 'orders.approve', 'orders.reassign'], [], 'Manager')->id);
        app(PermissionService::class)->bump();
        $this->actingAs($manager)->post("/orders/{$b->id}/take-back", ['why' => 'Wrong customer confirmed'])->assertSessionHas('success');
        $b->refresh();
        $this->assertSame('record_verified', $this->key($b));
        $this->assertNotNull($b->unpack_needed_at);
        $this->assertSame($packer->id, (int) $b->unpack_packer_id);
        $this->assertNull($b->packer_id);
        $this->assertDatabaseHas('app_notifications', ['title' => "Stop: {$b->order_no} was taken back"]);
        app(DeskService::class)->markUnpacked($b, $packer);
        $this->assertNull($b->fresh()->unpack_needed_at);

        // 3. With the courier already: no taking back, only Cancel.
        $c = $booked();
        $machine->transition($c->fresh(), 'packed', null, 'system');
        $machine->transition($c->fresh(), 'ready_for_pickup', null, 'system');
        $machine->transition($c->fresh(), 'handed_over', null, 'system');
        try {
            app(DeskService::class)->takeBack($c->fresh(), $manager, 'Too late test');
            $this->fail('Handed over');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('courier already has this parcel', collect($e->errors())->flatten()->first());
        }

        // All orders finds an order by its CN (even a deleted older parcel), and only that order.
        $this->actingAs($manager)->get('/orders')->assertSee($b->order_no);
        $this->get('/orders?q='.$cn)->assertSee($a->order_no)->assertDontSee($b->order_no);
    }

    public function test_a_customer_cancel_after_handover_asks_the_managers_to_get_the_parcel_back(): void
    {
        $machine = app(OrderStateMachine::class);
        $o = $this->web();
        $machine->transition($o, 'record_verified', null, 'rule');
        $this->desk()->assign($o->id, $this->mahim->id, 'claimed');
        $this->actingAs($this->mahim);
        $this->act($o, 'confirm');
        $cn = DB::table('shipments')->where('order_id', $o->id)->value('consignment_id');
        $manager = User::factory()->create(['name' => 'Boss']);
        $role = $this->role(['orders.view' => 'all', 'orders.edit', 'orders.approve'], [], 'Manager');
        $role->forceFill(['system_key' => 'manager'])->save();
        $manager->roles()->attach($role->id);
        app(PermissionService::class)->bump();

        // Not with the courier yet: no button, and the service refuses.
        $this->get("/orders/{$o->id}")->assertDontSee('Customer cancelled: ask courier to return');
        $this->post("/orders/{$o->id}/return-ask", ['why' => 'Customer changed mind'])->assertSessionHasErrors('why');

        foreach (['packed', 'ready_for_pickup', 'handed_over'] as $to) {
            $machine->transition($o->fresh(), $to, null, 'system');
        }
        $this->get("/orders/{$o->id}")->assertSee('Customer cancelled: ask courier to return');
        $this->post("/orders/{$o->id}/return-ask", ['why' => 'no'])->assertSessionHasErrors('why'); // too short
        $this->post("/orders/{$o->id}/return-ask", ['why' => 'Customer changed mind'])->assertSessionHas('success');
        $o->refresh();
        $this->assertNotNull($o->return_asked_at);
        $this->assertSame($this->mahim->id, (int) $o->return_asked_by);
        $this->assertSame('handed_over', $this->key($o)); // the courier still has it: only Steadfast can cancel
        $title = "Tell Steadfast to return {$o->order_no} (CN {$cn})";
        $this->assertDatabaseHas('app_notifications', ['title' => $title, 'user_id' => $manager->id]);
        $this->assertDatabaseMissing('app_notifications', ['title' => $title, 'user_id' => $this->mahim->id]);
        $this->post("/orders/{$o->id}/return-ask", ['why' => 'Customer changed mind'])->assertSessionHasErrors('why'); // asked once

        // The moderator sees the banner but cannot press Told courier; the manager can, once.
        $this->get("/orders/{$o->id}")->assertSee('Return asked: the customer cancelled')->assertDontSee('Told courier</button>', false);
        $this->post("/orders/{$o->id}/courier-told")->assertForbidden();
        $this->actingAs($manager)->get("/orders/{$o->id}")->assertSee('Told courier');
        $this->post("/orders/{$o->id}/courier-told")->assertSessionHas('success');
        $this->assertSame($manager->id, (int) $o->fresh()->courier_told_by);
        $this->post("/orders/{$o->id}/courier-told")->assertSessionHasErrors('order');
        $this->get("/orders/{$o->id}")->assertSee('Steadfast told by Boss');

        // Delivered anyway: the managers hear at once.
        $machine->transition($o->fresh(), 'in_transit', null, 'system');
        $id = DB::table('courier_events')->insertGetId(['courier' => 'fake', 'consignment_id' => $cn, 'notification_type' => 'resync', 'payload' => '{}', 'created_at' => now()]);
        app(CourierUpdateProcessor::class)->apply(new CourierUpdate('delivery_status', $cn, $o->order_no, 'delivered'), $id);
        $this->assertSame('delivered', $this->key($o));
        $this->assertDatabaseHas('app_notifications', ['title' => "Return was asked but {$o->order_no} was delivered", 'user_id' => $manager->id]);
        $this->get("/orders/{$o->id}")->assertDontSee('Return asked: the customer cancelled');
    }

    public function test_payments_page_checks_advances_and_a_cod_change_after_booking_goes_to_the_courier(): void
    {
        $machine = app(OrderStateMachine::class);
        $bkash = DB::table('payment_methods')->where('system_key', 'bkash')->value('id');
        $manager = User::factory()->create();
        $manager->roles()->attach($this->role(['orders.view' => 'all', 'orders.edit', 'payments.verify'], [], 'Accounts')->id);
        app(PermissionService::class)->bump();

        // A big advance (over ৳500): Confirm parks the order in On hold until it is checked; the hand is free.
        $a = $this->web();
        $machine->transition($a, 'record_verified', null, 'rule');
        $this->desk()->assign($a->id, $this->mahim->id, 'claimed');
        $this->actingAs($this->mahim)->post("/orders/{$a->id}/payments", ['advance' => ['method_id' => $bkash, 'amount' => 550, 'transaction_id' => 'BIG1']])->assertSessionHas('success');
        $this->act($a, 'confirm')->assertSessionHasNoErrors();
        $this->assertSame('hold', $this->key($a));
        $this->assertSame(0, $this->desk()->inHand($this->mahim->id));
        $this->get('/desk?tab=hold')->assertSee($a->order_no)->assertSee('Waiting for payment check');
        // The person calling sees what was paid and the TrxID on the order itself, still waiting for the check.
        $this->get("/desk?tab=hold&order={$a->id}")->assertSee('BIG1')->assertSee('waiting for check');
        $this->get('/dashboard')->assertSee('My orders waiting for a check or admin');

        // The check releases it and it is booked with the lower COD; its person is told.
        $this->get('/payments')->assertForbidden(); // moderators do not check money
        $this->actingAs($manager)->get('/payments')->assertOk()->assertSee('BIG1')->assertSee($a->order_no);
        $pay = DB::table('order_payments')->where('transaction_id', 'BIG1')->value('id');
        $this->post('/payments/decide', ['ids' => [$pay], 'decision' => 'approve'])->assertSessionHas('success');
        $this->assertSame('ready_for_packaging', $this->key($a)); // the call was logged already: straight to booking, no second call
        $this->assertDatabaseHas('app_notifications', ['user_id' => $this->mahim->id, 'title' => 'Payment checked: '.$a->order_no]);
        $this->assertSame((float) $a->fresh()->cod_amount, (float) DB::table('shipments')->where('order_id', $a->id)->value('cod_amount'));

        // A small advance after booking lowers the COD at once: update it at the courier, new label.
        $this->actingAs($this->mahim)->post("/orders/{$a->id}/payments", ['advance' => ['method_id' => $bkash, 'amount' => 30, 'transaction_id' => 'SMALL1']]);
        $this->assertNotNull(app(OrderService::class)->pendingCodUpdate($a->fresh()));
        $this->assertDatabaseHas('app_notifications', ['title' => "Update the COD of {$a->order_no} at the courier"]);

        // Rejected (did not match the statement): COD goes back up, the courier must be told again.
        $before = (float) $a->fresh()->cod_amount;
        $small = DB::table('order_payments')->where('transaction_id', 'SMALL1')->value('id');
        $this->actingAs($manager)->post('/payments/decide', ['ids' => [$small], 'decision' => 'reject']);
        $this->assertSame('rejected', DB::table('order_payments')->where('id', $small)->value('status'));
        $this->assertSame($before + 30, (float) $a->fresh()->cod_amount);
        $this->get('/payments?status=rejected')->assertSee('SMALL1');
    }

    public function test_confirm_warns_when_the_same_customer_has_another_open_order(): void
    {
        $first = $this->web();
        $second = app(OrderService::class)->create([
            'channel' => 'web', 'phone' => '0'.($this->phone - 1), 'name' => 'Customer', 'address_line' => 'Road 1',
            'items' => [['variant_id' => $this->variant->id, 'qty' => 1]],
        ], null, 'webhook');
        $this->assertSame($first->customer_id, $second->customer_id);
        app(OrderStateMachine::class)->transition($second, 'record_verified', null, 'rule');
        $this->desk()->assign($second->id, $this->mahim->id, 'claimed');

        $this->actingAs($this->mahim)->get("/desk?tab=call&order={$second->id}")
            ->assertSee('Confirm anyway')->assertSee($first->order_no);
    }

    public function test_by_default_the_next_order_cannot_be_taken_before_the_current_one_is_finished(): void
    {
        $this->assertSame(1, config('settings')['desk.active_limit'][1]);
        app(SettingsService::class)->set(['desk.active_limit' => 1]);
        [$a, $b] = [$this->web(), $this->web()];

        $this->actingAs($this->mahim)->post('/desk/next');
        $this->travel(4)->seconds();
        $this->post('/desk/next')->assertRedirect(route('desk.index', ['tab' => 'verify', 'order' => $a->id]))
            ->assertSessionHas('success', 'You already have '.$a->order_no.': opened it. Finish it, then take the next.');
        $this->assertNull($b->fresh()->moderator_id);
        $this->get('/desk')->assertOk()->assertSee('Finish this order first');

        // Verified but not called yet: still the same unfinished order.
        $this->act($a, 'verify');
        $this->travel(4)->seconds();
        $this->post('/desk/next')->assertRedirect(route('desk.index', ['tab' => 'call', 'order' => $a->id]));

        // Called and confirmed: the next one can be taken.
        $this->act($a->fresh(), 'confirm');
        $this->travel(4)->seconds();
        $this->post('/desk/next');
        $this->assertSame($this->mahim->id, $b->fresh()->moderator_id);
    }

    public function test_while_one_timer_runs_other_waiting_orders_cannot_be_worked_on(): void
    {
        [$a, $b] = [$this->web(), $this->web()];
        app(SettingsService::class)->set(['desk.active_limit' => 2]);
        $this->actingAs($this->mahim)->post('/desk/next'); // a and b taken; the clock runs on a only (one at a time)
        $this->assertNotNull($a->fresh()->action_due_at);
        $this->assertNull($b->fresh()->action_due_at);

        // Looking at b does not move the clock, and b cannot be acted on.
        $this->get('/desk?tab=verify&order='.$b->id)->assertOk()->assertSee('Finish that one first');
        $this->assertNull($b->fresh()->action_due_at);
        $this->act($b, 'verify')->assertSessionHasErrors('order');
        $this->assertSame('new', $this->key($b));

        // Arriving at the desk with no tab chosen lands on the order whose clock is running.
        $this->get('/desk')->assertOk()->assertSee('+'.settings('desk.extend_minutes').' min', false);

        // Finishing a frees b: opening it starts its clock.
        $this->act($a, 'verify')->assertSessionHas('success');
        $this->act($a->fresh(), 'hold', ['note' => 'Customer travelling', 'reason_id' => DB::table('status_reasons')->where('reason_type', 'hold')->value('id')]);
        $this->get('/desk?tab=verify&order='.$b->id)->assertOk();
        $this->assertNotNull($b->fresh()->action_due_at);
    }

    public function test_an_order_never_opened_starts_its_timer_after_the_untouched_limit(): void
    {
        $a = $this->web();
        $this->desk()->assign($a->id, $this->mahim->id, 'auto'); // handed over automatically: nobody is looking at it
        $this->assertNull($a->fresh()->action_due_at);

        $this->travel(10)->minutes();
        Artisan::call('desk:tick');
        $this->assertNull($a->fresh()->action_due_at);

        $this->travel(6)->minutes(); // 16 minutes untouched (limit 15)
        Artisan::call('desk:tick');
        $this->assertNotNull($a->fresh()->action_due_at);
    }

    public function test_voice_pulse_reports_what_the_moderator_has_and_does_not_count_as_presence(): void
    {
        // The bell's counts ride along, so a page with the pulse makes one background request, not two.
        $this->actingAs($this->mahim)->getJson('/desk/pulse')->assertOk()->assertJsonStructure(['notifications' => ['unread', 'urgent']]);

        [$a, $b] = [$this->web(), $this->web()];
        $this->actingAs($this->mahim)->post('/desk/next');
        $this->mahim->forceFill(['last_seen_at' => now()->subMinutes(30)])->save();

        $this->getJson('/desk/pulse')->assertOk()
            ->assertJsonPath('on_break', false)
            ->assertJsonPath('mine.0.no', $a->order_no)
            ->assertJsonPath('timed.id', $a->id)
            ->assertJsonPath('waiting', 1)
            ->assertJsonPath('can_take', false); // a batch at a time: a is not done yet
        $this->assertTrue($this->mahim->fresh()->last_seen_at->lt(now()->subMinutes(29))); // an open tab is not "active"

        // Without cron, the pulse hands out an order nobody took (at most once a minute) to empty hands.
        DB::table('orders')->where('id', $a->id)->update(['status_id' => OrderStatus::idFor('confirmed'), 'action_due_at' => null]);
        $this->getJson('/desk/pulse')->assertJsonPath('can_take', true);
        $this->travel(16)->minutes();
        $this->get('/desk'); // seen at work
        Cache::forget('desk:auto-assign');
        $this->getJson('/desk/pulse')->assertOk();
        $this->assertNotNull($b->fresh()->moderator_id);
    }

    public function test_busy_people_and_the_owner_are_not_told_about_new_orders_and_the_owner_cannot_take(): void
    {
        app(SettingsService::class)->set(['desk.active_limit' => 1]);
        $a = $this->web();
        $this->desk()->takeNext($this->mahim); // Mahim's hands are full
        $owner = User::factory()->create(['name' => 'Boss']);
        $owner->roles()->attach(Role::create(['name' => 'Owner', 'system_key' => 'owner'])->id);
        app(PermissionService::class)->bump();

        $busy = $this->desk()->notFreeForNewOrders();
        $this->assertContains($this->mahim->id, $busy);
        $this->assertNotContains($this->rima->id, $busy);

        $this->assertTrue($owner->fresh()->isOwner());
        $this->assertContains($owner->id, $busy);
        $this->web();
        $this->expectException(ValidationException::class);
        $this->desk()->takeNext($owner->fresh());
    }

    private function manager(): User
    {
        $boss = User::factory()->create(['name' => 'Boss']);
        $boss->roles()->attach($this->role(['orders.view' => 'all', 'orders.edit', 'orders.reassign'], [], 'Manager')->id);
        app(PermissionService::class)->bump();

        return $boss;
    }

    public function test_order_activity_board_shows_each_stage_with_who_holds_it_and_loads_more(): void
    {
        [$a, $b] = [$this->web(), $this->web()];
        $this->desk()->takeNext($this->mahim); // a: Mahim is checking it
        $this->actingAs($this->manager());

        $this->get('/orders/activity')->assertOk()
            ->assertSee('New, nobody took')->assertSee('Verify')
            ->assertSee($b->order_no)->assertSee($a->order_no)->assertSee('Mahim')
            ->assertSee('Waiting for someone to take it')
            ->assertDontSee('Call again') // no order there: the column is not shown
            // A card opens the order on the Order management page itself, not in a popup.
            ->assertSee(route('desk.index', ['order' => $a->id]), false)->assertDontSee('embed=1', false);
        $this->get('/orders/activity', ['X-Board' => '1'])->assertOk()->assertDontSee('<html', false)->assertSee($a->order_no);
        $this->get('/orders/activity?staff='.$this->mahim->id)->assertOk()->assertSee($a->order_no)->assertDontSee($b->order_no);
        // New, nobody took does not follow the dates: other stages do.
        $this->get('/orders/activity?from=2020-01-01&to=2020-01-02')->assertOk()
            ->assertSee($b->order_no)->assertDontSee($a->order_no)->assertSee('The dates above do not change this list.');
        $this->get('/orders/activity?column=waiting&page=2')->assertOk()->assertDontSee($b->order_no); // only 2 orders: page 2 is empty

        // New, nobody took: the order that came in last is on top; the other columns stay oldest first.
        [$c, $d] = [$this->web(), $this->web()];
        DB::table('orders')->where('id', $c->id)->update(['queue_since' => now()->subMinutes(20)]);
        DB::table('orders')->where('id', $d->id)->update(['queue_since' => now()->subMinutes(5)]);
        DB::table('orders')->where('id', $b->id)->update(['queue_since' => now()->subMinutes(40)]);
        $this->get('/orders/activity', ['X-Board' => '1'])->assertOk()->assertSeeInOrder([$d->order_no, $c->order_no, $b->order_no]);

        // Staff cannot open the board.
        $this->actingAs($this->mahim)->get('/orders/activity')->assertForbidden();
    }

    public function test_an_order_opened_from_order_activity_comes_back_to_that_board_after_an_action(): void
    {
        [$a, $b, $c, $d] = [$this->web(), $this->web(), $this->web(), $this->web()];
        $boss = $this->manager();
        $this->actingAs($boss);
        $cancel = DB::table('status_reasons')->where('reason_type', 'cancel')->where('system_key', 'duplicate')->value('id');

        // The board remembers its filter; a card carries back=activity; the open order says where it goes back to.
        $this->get('/orders/activity?staff=none')->assertOk()->assertSee('back=activity', false);
        $page = $this->get(route('desk.index', ['order' => $a->id, 'back' => 'activity']))->assertOk()
            ->assertSee('name="back" value="activity"', false)->assertSee('Order activity');
        // The buttons and both reason popups (hold, cancel) carry it; no link on the page does, so another order
        // picked from the list beside it is an Order management order again.
        $this->assertSame(3, substr_count($page->getContent(), 'name="back" value="activity"'));
        $this->assertDoesNotMatchRegularExpression('/href="[^"]*back=activity/', $page->getContent());
        $this->post(route('desk.act', $a), ['action' => 'cancel', 'reason_id' => $cancel, 'lock_version' => $a->fresh()->lock_version, 'back' => 'activity'])
            ->assertRedirect(route('orders.activity', ['staff' => 'none']))->assertSessionHas('success', $a->order_no.' cancelled.');
        $this->assertSame('cancelled', OrderStatus::map()[$a->fresh()->status_id]['key']);

        // Verify keeps the order open, so it stays on the order (and still knows the way back).
        $this->post(route('desk.act', $b), ['action' => 'verify', 'lock_version' => $b->fresh()->lock_version, 'back' => 'activity'])
            ->assertRedirect(route('desk.index', ['tab' => 'call', 'order' => $b->id, 'back' => 'activity']));

        // Opened on Order management itself: nothing changes, the action stays there.
        $this->get(route('desk.index', ['order' => $c->id]))->assertOk()->assertDontSee('name="back"', false);
        $this->post(route('desk.act', $c), ['action' => 'cancel', 'reason_id' => $cancel, 'lock_version' => $c->fresh()->lock_version])
            ->assertRedirect(route('desk.index'));

        // A stored address that is not the board is never followed; any other value of back is refused.
        session(['orders.activity.url' => 'https://example.com/x']);
        $this->post(route('desk.act', $d), ['action' => 'cancel', 'reason_id' => $cancel, 'lock_version' => $d->fresh()->lock_version, 'back' => 'activity'])
            ->assertRedirect(route('orders.activity'));
        $this->post(route('desk.act', $d), ['action' => 'cancel', 'reason_id' => $cancel, 'lock_version' => $d->fresh()->lock_version, 'back' => 'https://example.com'])
            ->assertSessionHasErrors('back');

        // Staff without the board: back=activity does nothing for them.
        $e = $this->web();
        DB::table('orders')->where('id', $e->id)->update(['moderator_id' => $this->mahim->id]);
        $this->actingAs($this->mahim)->get(route('desk.index', ['order' => $e->id, 'back' => 'activity']))->assertOk()->assertDontSee('name="back"', false);
    }

    public function test_the_board_popup_shows_the_order_lets_the_admin_act_and_hand_it_over(): void
    {
        $a = $this->web();
        $this->desk()->takeNext($this->mahim);
        $boss = $this->manager();
        $this->actingAs($boss);

        $this->get("/desk?embed=1&order={$a->id}")->assertOk()->assertSee($a->order_no)->assertSee('Give to someone else')->assertSee('Rima')
            ->assertDontSee('Take next')
            ->assertSee('antialiased" x-data>', false); // the popup page has an Alpine root, so its Edit popup can open

        // An action from the popup comes back to the same order in the popup.
        $this->post("/desk/{$a->id}/act", ['action' => 'verify', 'lock_version' => $a->fresh()->lock_version, 'embed' => 1])
            ->assertRedirect(route('desk.index', ['embed' => 1, 'order' => $a->id]));
        $this->assertSame('record_verified', $this->key($a));

        // Hand it to Rima: written to the history with the admin's name.
        $reason = DB::table('status_reasons')->where('reason_type', 'reassign')->value('id');
        $this->from("/desk?embed=1&order={$a->id}")->post("/orders/{$a->id}/reassign", ['user_id' => $this->rima->id, 'reason_id' => $reason])->assertRedirect();
        $this->assertSame($this->rima->id, $a->fresh()->moderator_id);
        $this->assertDatabaseHas('order_notes', ['order_id' => $a->id, 'note_type' => 'assignment', 'user_id' => $boss->id]);
    }

    public function test_one_person_edits_at_a_time_others_wait_and_the_moderators_timer_is_held(): void
    {
        $a = $this->web();
        $this->desk()->takeNext($this->mahim); // Mahim's 10-minute timer runs
        $boss = $this->manager();
        $presence = app(OrderPresence::class);

        // Both have it open: each sees the other.
        $presence->checkIn($a->fresh(), $this->mahim, 'view');
        $seen = $presence->checkIn($a->fresh(), $boss, 'view');
        $this->assertSame('Mahim', $seen['others'][0]['name']);

        // The boss opens the edit form: Mahim sees who, and his actions are refused.
        $this->assertTrue($presence->checkIn($a->fresh(), $boss, 'edit')['editing']);
        $this->assertSame('Boss', $presence->checkIn($a->fresh(), $this->mahim, 'edit')['editor']['name']);
        $this->actingAs($this->mahim)->post("/desk/{$a->id}/act", ['action' => 'verify', 'lock_version' => $a->fresh()->lock_version])->assertSessionHasErrors('order');
        $this->assertSame('new', $this->key($a));

        // While the boss edits, Mahim's timer does not run down.
        $due = $a->fresh()->action_due_at;
        $this->travel(10)->seconds();
        $presence->checkIn($a->fresh(), $boss, 'edit');
        $this->assertTrue($a->fresh()->action_due_at->greaterThan($due));

        // The boss leaves: Mahim can work again.
        $presence->checkIn($a->fresh(), $boss, 'leave');
        $this->assertNull($presence->editorOtherThan($a->id, $this->mahim->id));
        $this->post("/desk/{$a->id}/act", ['action' => 'verify', 'lock_version' => $a->fresh()->lock_version])->assertSessionHas('success');

        // A screen that stops checking in (tab closed) stops counting after a short while.
        $presence->checkIn($a->fresh(), $boss, 'edit');
        $this->travel(OrderPresence::STALE + 1)->seconds();
        $this->assertNull($presence->editorOtherThan($a->id, $this->mahim->id));

        // A manager can take over from someone who is editing.
        $presence->checkIn($a->fresh(), $this->mahim, 'edit');
        $this->assertSame('Mahim', $presence->checkIn($a->fresh(), $boss, 'edit')['editor']['name']);
        $this->assertTrue($presence->checkIn($a->fresh(), $boss, 'edit', true)['editing']);
        $this->assertSame('Boss', $presence->editorOtherThan($a->id, $this->mahim->id)['name']);
    }

    public function test_control_room_numbers_open_exactly_those_orders_page_by_page(): void
    {
        $orders = collect(range(1, 17))->map(fn () => $this->web());
        $this->desk()->takeNext($this->mahim); // the oldest is now Mahim's
        $this->actingAs($this->manager());

        // 16 waiting, nobody took: page 1 has 15, page 2 has the last one.
        $first = $this->get('/desk/control/list?box=waiting')->assertOk()->assertSee('16 orders')->assertSee($orders[1]->order_no)
            ->assertDontSee($orders[0]->order_no);
        $this->get('/desk/control/list?box=waiting&page=2')->assertOk()->assertSee($orders[16]->order_no)->assertDontSee($orders[1]->order_no);

        // A person's number: what that person holds.
        $this->get('/desk/control/list?box=holding&user='.$this->mahim->id)->assertOk()->assertSee('1 order')->assertSee($orders[0]->order_no);

        // A stage: same as its count.
        $this->get('/desk/control/list?box=stage&status='.OrderStatus::idFor('new'))->assertOk()->assertSee('17 orders');
        $this->get('/desk/control/list?box=breaks&user='.$this->mahim->id)->assertOk()->assertSee('No break today.');
    }

    public function test_opening_an_order_that_is_no_longer_yours_says_so(): void
    {
        $a = $this->web();
        $this->desk()->assign($a->id, $this->rima->id, 'auto');
        $this->actingAs($this->mahim)->get('/desk?order='.$a->id)->assertOk()->assertSee($a->order_no.' is no longer yours', false);
    }

    public function test_chat_orders_belong_to_their_creator_without_timer_or_limit(): void
    {
        app(SettingsService::class)->set(['desk.active_limit' => 1]);
        $chat = app(OrderService::class)->create([
            'channel' => 'messenger', 'phone' => '01712000001', 'name' => 'Chat', 'address_line' => 'Road 2',
            'items' => [['variant_id' => $this->variant->id, 'qty' => 1]],
        ], $this->mahim);
        $this->desk()->armTimer($this->mahim->id, $chat->id);

        $this->assertSame($this->mahim->id, $chat->moderator_id);
        $this->assertNull($chat->fresh()->action_due_at);

        $web = $this->web();
        $this->assertSame($web->id, $this->desk()->takeNext($this->mahim)->id); // the chat order did not use up the limit
    }

    public function test_no_break_with_an_order_in_hand_and_a_break_locks_the_screen_and_is_recorded(): void
    {
        $a = $this->web();
        $b = $this->web();
        $this->actingAs($this->mahim)->post('/desk/next');
        $lunch = DB::table('status_reasons')->where('reason_type', 'break')->where('system_key', 'lunch')->value('id');

        // An order in hand: no break until it is done (or marked No answer), so no customer is left halfway.
        $this->post('/breaks', ['reason_id' => $lunch])->assertSessionHasErrors(['reason_id' => 'Finish '.$a->order_no.' first, then take the break.']);
        $this->assertNull($this->mahim->fresh()->current_break_id);
        if ($this->key($a) === 'new') {
            app(OrderStateMachine::class)->transition($a->fresh(), 'record_verified', $this->mahim);
        }
        $this->desk()->noResponse($a->fresh(), $this->mahim);

        $this->post('/breaks', ['reason_id' => $lunch]);
        $this->assertNotNull($this->mahim->fresh()->current_break_id);
        $this->assertSame(0, DB::table('point_ledger')->count());

        // Every page shows the break screen; nothing can be done until Start work.
        $this->get('/dashboard')->assertOk()->assertSee('On a break')->assertSee('Start work')->assertSee('ID #'.$this->mahim->id);
        $this->post('/desk/next')->assertSessionHas('error');
        $this->assertNull($b->fresh()->moderator_id);

        $this->travel(25)->minutes();
        $this->post('/breaks/end')->assertSessionHas('success');
        $this->assertNull($this->mahim->fresh()->current_break_id);
        $this->assertDatabaseHas('staff_breaks', ['user_id' => $this->mahim->id, 'minutes' => 25, 'auto_closed' => false]);
        $this->assertSame(25, app(BreakService::class)->countedMinutesToday($this->mahim->id));

        // Work away from the desk is recorded but not counted as break time.
        $shop = DB::table('status_reasons')->where('reason_type', 'break')->where('system_key', 'shop_visit')->value('id');
        $this->post('/breaks', ['reason_id' => $shop]);
        $this->travel(40)->minutes();
        $this->post('/breaks/end');
        $this->assertSame(25, app(BreakService::class)->countedMinutesToday($this->mahim->id));
    }

    public function test_break_left_open_is_closed_at_shift_end_and_flagged(): void
    {
        $manager = $this->owner();
        $prayer = DB::table('status_reasons')->where('reason_type', 'break')->where('system_key', 'prayer')->value('id');
        $this->travelTo(Carbon::parse('2026-10-05 16:10:00'));
        app(BreakService::class)->start($this->mahim, $prayer);

        $this->travelTo(Carbon::parse('2026-10-05 22:05:00')); // office closed at 22:00
        Artisan::call('desk:tick');

        $break = DB::table('staff_breaks')->first();
        $this->assertTrue((bool) $break->auto_closed);
        $this->assertSame('2026-10-05 22:00:00', $break->ended_at);
        $this->assertNull($this->mahim->fresh()->current_break_id);
        $this->assertDatabaseHas('app_notifications', ['user_id' => $manager->id]);

        // Admin corrects it with a note; the day view shows it.
        $this->actingAs($manager)->post("/attendance/breaks/{$break->id}", ['ended_at' => '16:30', 'note' => 'Was at the bank for us'])->assertSessionHas('success');
        $this->assertSame(20, (int) DB::table('staff_breaks')->value('minutes'));
        $this->get('/attendance?date=2026-10-05')->assertOk()->assertSee('Mahim')->assertSee('Did not come back');
        $this->get('/attendance?month=2026-10')->assertOk()->assertSee('Mahim');
    }

    public function test_own_office_days_mark_a_friday_as_an_extra_day(): void
    {
        $manager = $this->owner();
        // Mahim works Monday only, 10:00 to 18:00.
        $this->actingAs($manager)->post("/users/{$this->mahim->id}/schedule", ['days' => [1 => ['on' => 1, 'start' => '10:00', 'end' => '18:00']]])->assertSessionHas('success');

        $this->travelTo(Carbon::parse('2026-10-09 11:00:00')); // Friday
        DB::table('users')->where('id', $this->mahim->id)->update(['last_seen_at' => null]);
        $this->actingAs($this->mahim->fresh())->get('/dashboard')->assertOk();

        $day = DB::table('work_days')->where('user_id', $this->mahim->id)->first();
        $this->assertSame('2026-10-09', substr($day->work_date, 0, 10));
        $this->assertTrue((bool) $day->is_extra);

        $this->actingAs($manager)->post("/attendance/days/{$day->id}/extra")->assertSessionHas('success');
        $this->assertNotNull(DB::table('work_days')->where('id', $day->id)->value('extra_approved_at'));
    }

    public function test_desk_page_stays_within_the_query_budget_and_admin_pages_render(): void
    {
        foreach (range(1, 4) as $i) {
            $this->web();
        }
        app(SettingsService::class)->set(['desk.active_limit' => 3]);
        $this->actingAs($this->mahim);
        $this->post('/desk/next'); // a batch of 3
        $this->travel(4)->seconds();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get('/desk')->assertOk()->assertSee('Finish your 3 orders first')->assertSee('Record OK, call next');
        // user + permissions (2), counts, list, waiting, reasons, order, customer, items, notes, duplicates
        // + expired-timer check (2), extra-time count (1), the due-booking check (1), the Steadfast snapshot (1)
        // the advance-hold reason id (1: advance holds are counted in the Call tab), the advance holds waiting (1)
        // and the orders in hand (2: active + uncalled advance holds), the first-open mark (1), the Chat button (1: has a channel?)
        // + the stock hold reasons (1: Hold needs no date for stock) and the open order's stock check (1: orange box)
        // + what the customer already paid, with the TrxID (1)
        $this->assertLessThanOrEqual(30, count(DB::getQueryLog())); // 26 + the order page's parts now shown here: payments, payment methods, changes waiting for a yes; + the parts of an order sent in parts (1)
        DB::disableQueryLog();

        $this->get('/desk/control')->assertForbidden();
        $this->get('/kpi')->assertOk();

        $this->actingAs($this->owner());
        $this->get('/desk/control')->assertOk()->assertSee('Mahim')->assertSee('Waiting, nobody took');
        // Moderators today: who holds orders, and those seen today who work orders (moderators, managers). A Super Admin or
        // a packer who only opened the app is not listed; a Super Admin holding an order is.
        $seen = ['last_seen_at' => now()];
        $boss = $this->owner(['name' => 'T5 TEST Boss'] + $seen);
        $packer = User::factory()->create(['name' => 'T5 TEST Packer'] + $seen);
        $packer->roles()->attach($this->role(['packaging.view' => 'all'], [], 'T5 TEST Packing')->id);
        $lead = User::factory()->create(['name' => 'T5 TEST Lead'] + $seen);
        $lead->roles()->attach($this->role(['orders.edit' => 'all'], [], 'T5 TEST Lead role')->id);
        app(PermissionService::class)->bump();
        $this->get('/desk/control')->assertSee('T5 TEST Lead')->assertDontSee('T5 TEST Boss')->assertDontSee('T5 TEST Packer');
        Order::whereKey(Order::value('id'))->update(['moderator_id' => $boss->id, 'status_id' => OrderStatus::idFor('record_verified')]);
        $this->get('/desk/control')->assertSee('T5 TEST Boss');
        $this->get('/kpi?view=cohort')->assertOk()->assertSee('Mahim');
        $this->post('/kpi/targets', ['user_id' => $this->mahim->id, 'delivered_count' => 300, 'delivery_rate' => 85])->assertSessionHas('success');
        $this->get('/kpi?view=cohort')->assertSee('target 300 / month');
        $this->get('/packaging')->assertOk()->assertSee('On duty');
        $this->post('/packaging/shift', ['user_ids' => [$this->rima->id]])->assertSessionHas('success');
        $this->assertDatabaseHas('packer_shifts', ['user_id' => $this->rima->id]);
    }

    public function test_audit_closes_easy_ways_around_the_numbers(): void
    {
        $owner = $this->owner(['name' => 'Boss']);
        // A manager cannot set their own bonus, target or shift.
        $manager = User::factory()->create(['name' => 'Mgr']);
        $manager->roles()->attach($this->role(['staff.view', 'staff.edit', 'settings.edit', 'orders.reassign'], [], 'Mgr')->id);
        $this->actingAs($manager)->post(route('kpi.targets'), ['user_id' => $manager->id, 'delivered_count' => 1])->assertForbidden();
        $this->post(route('users.schedule', $manager), ['days' => []])->assertForbidden();

        // A deactivated account is signed out on its next request, remember-me or not.
        $manager->forceFill(['is_active' => false])->save();
        $this->get('/dashboard')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_a_new_order_notice_is_cleared_once_someone_has_the_order(): void
    {
        $a = $this->web();
        DB::table('app_notifications')->insert(['user_id' => $this->mahim->id, 'type_id' => DB::table('notification_types')->where('system_key', 'new_order')->value('id'),
            'priority' => 'normal', 'title' => 'New order '.$a->order_no, 'subject_type' => 'order', 'subject_id' => $a->id, 'created_at' => now(), 'updated_at' => now()]);
        app(DeskService::class)->assign($a->id, $this->mahim->id, 'auto');
        $this->assertSame(0, DB::table('app_notifications')->where('subject_id', $a->id)->where('title', 'New order '.$a->order_no)->count()); // gone: one order, one notice
    }

    public function test_a_website_order_given_out_on_arrival_tells_only_its_person_and_everyone_only_when_nobody_is_free(): void
    {
        app(SettingsService::class)->set(['desk.assign_on_arrival' => true, 'desk.active_limit' => 1]);
        DB::table('users')->whereIn('id', [$this->mahim->id, $this->rima->id])->update(['last_seen_at' => now()]);
        $newOrder = DB::table('notification_types')->where('system_key', 'new_order')->value('id');

        // Someone is free: the order goes to one person, only they are told, nobody gets "New order".
        $a = $this->web();
        $this->desk()->autoAssign();
        $this->assertNotNull($who = $a->fresh()->moderator_id);
        $this->assertSame(0, DB::table('app_notifications')->where('type_id', $newOrder)->count());
        $this->assertSame([$who], DB::table('app_notifications')->where('subject_id', $a->id)->pluck('user_id')->all());

        // Both busy now (one order each): the next one waits, everyone free would hear of it; nobody is, so nobody is told.
        $b = $this->web();
        $this->desk()->autoAssign();
        $c = $this->web();
        $this->desk()->autoAssign();
        $this->assertNull($c->fresh()->moderator_id);
        $this->desk()->autoAssign();
        $this->assertSame(0, DB::table('app_notifications')->where('type_id', $newOrder)->count()); // nobody free: it waits, nobody is told
    }

    public function test_with_two_orders_in_hand_only_the_first_opens_the_second_waits_its_turn(): void
    {
        app(SettingsService::class)->set(['desk.active_limit' => 2, 'desk.timer_enabled' => false]); // countdown off: the queue keeps one at a time
        $a = $this->web();
        $b = $this->web();
        $this->actingAs($this->mahim)->post('/desk/next');
        $this->assertSame([$this->mahim->id, $this->mahim->id], [$a->fresh()->moderator_id, $b->fresh()->moderator_id]);

        // The second is shown but locked behind the first, and cannot be worked on by any door.
        $this->get('/desk?tab=verify&order='.$b->id)->assertOk()->assertSee('Opens after '.$a->order_no);
        $this->act($b->fresh(), 'cancel', ['reason_id' => DB::table('status_reasons')->where('reason_type', 'cancel')->value('id')])->assertSessionHasErrors('order');
        $this->get('/orders/'.$b->id.'/edit')->assertStatus(409);

        // Busy on the first for longer than the idle limit: the locked second is not taken back from them.
        app(SettingsService::class)->set(['desk.idle_return_minutes' => 20]);
        $this->travel(15)->minutes();
        app(OrderStateMachine::class)->transition($a->fresh(), 'record_verified', $this->mahim);
        $this->travel(10)->minutes();
        $this->desk()->returnIdle();
        $this->assertSame($this->mahim->id, $b->fresh()->moderator_id);

        // The first is done: the second opens.
        $this->act($a->fresh(), 'cancel', ['reason_id' => DB::table('status_reasons')->where('reason_type', 'cancel')->value('id')])->assertSessionHasNoErrors();
        $this->get('/desk?tab=verify')->assertOk()->assertDontSee('Opens after');
        $this->act($b->fresh(), 'verify')->assertSessionHasNoErrors();
    }

    public function test_an_order_notice_reaches_one_person_only_even_when_a_role_rule_covers_everyone(): void
    {
        // The worst case: the admin set "Order given to you" and "New order" for the whole moderator role.
        foreach (['order_assigned', 'new_order'] as $key) {
            DB::table('notification_rules')->insert(['type_id' => DB::table('notification_types')->where('system_key', $key)->value('id'), 'target' => 'role',
                'role_id' => DB::table('user_roles')->where('user_id', $this->rima->id)->value('role_id'), 'channel_in_app' => true, 'channel_telegram' => true,
                'channel_sms' => false, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        app(SettingsService::class)->set(['desk.assign_on_arrival' => true, 'desk.active_limit' => 1]);
        DB::table('users')->whereIn('id', [$this->mahim->id, $this->rima->id])->update(['last_seen_at' => now()]);

        $orders = [$this->web(), $this->web(), $this->web()]; // two people free, three orders: the third waits
        $this->desk()->autoAssign();
        foreach ($orders as $o) {
            $people = DB::table('app_notifications')->where('subject_type', 'order')->where('subject_id', $o->id)->pluck('user_id')->unique();
            $this->assertLessThanOrEqual(1, $people->count(), $o->order_no.' reached '.$people->count().' people');
            $this->assertSame($o->fresh()->moderator_id ? [$o->fresh()->moderator_id] : [], $people->values()->all());
        }
        $this->assertNull($orders[2]->fresh()->moderator_id);
        $this->assertSame(2, DB::table('app_notifications')->where('subject_type', 'order')->count()); // two orders given, two notices, nothing else
    }

    public function test_a_hold_with_no_reason_still_shows_on_the_desk(): void
    {
        $o = $this->web();
        DB::table('orders')->where('id', $o->id)->update(['status_id' => OrderStatus::idFor('hold'), 'hold_reason_id' => null, 'moderator_id' => $this->mahim->id]);

        $this->actingAs($this->mahim)->get('/desk?tab=hold')->assertOk()->assertSee($o->order_no);
    }

    public function test_one_failing_step_does_not_stop_the_rest_of_the_tick(): void
    {
        $this->partialMock(DeskService::class, function ($m) {
            $m->shouldReceive('sweepExpired')->andThrow(new \RuntimeException('bad order'));
            $m->shouldReceive('autoAssign')->andThrow(new \RuntimeException('bad order'));
            $m->shouldReceive('runBookings')->once();
        });

        $this->assertSame(0, Artisan::call('desk:tick'));
    }

    /** Owner 2026-12-06: No response needs the call's recording or screenshot, a new one for each try. */
    public function test_no_response_needs_the_proof_of_the_call_and_each_try_its_own(): void
    {
        $a = $this->web();
        app(OrderStateMachine::class)->transition($a, 'record_verified', null, 'rule');
        $this->actingAs($this->mahim)->post('/desk/next');
        $post = fn () => $this->post("/desk/{$a->id}/act", ['action' => 'no_response', 'lock_version' => $a->fresh()->lock_version]);

        // Nothing saved with the call: refused in words, the order stays where it is.
        $post()->assertSessionHasErrors(['order' => 'No response needs the proof of the call. Press No response, pick No answer, add the call recording or a screenshot of the call log, then Save.']);
        $this->assertSame('record_verified', $this->key($a));
        // A call with no file, a Talked call with a file, a colleague's call: none of them is the proof.
        DB::table('customer_calls')->insert(['order_id' => $a->id, 'phone' => '01700000000', 'direction' => 'out', 'user_id' => $this->mahim->id, 'started_at' => now(), 'outcome' => 'no_answer']);
        $this->proofCall($a->id, $this->mahim->id, 'answered');
        $this->proofCall($a->id, $this->rima->id);
        $post()->assertSessionHasErrors('order');
        $this->assertSame(0, (int) $a->fresh()->no_response_count);

        // The button opens the call panel (No answer and the file) instead of marking at once.
        $this->get(route('desk.index', ['tab' => 'call', 'order' => $a->id]))->assertOk()
            ->assertSee('data-desk-action="no_response"', false)->assertSee('call-then-no-response', false)->assertSee('No response needs it');

        $first = $this->proofCall($a->id, $this->mahim->id);
        $post()->assertSessionHasNoErrors();
        $this->assertSame('no_answer', $this->key($a));
        $this->assertSame([$first], $this->desk()->proofTries($a->id));

        // The next try: the first proof does not count again.
        $this->travelTo($a->fresh()->next_call_at->copy()->addMinute());
        $post()->assertSessionHasErrors('order');
        $this->assertSame(1, (int) $a->fresh()->no_response_count);
        $this->proofCall($a->id, $this->mahim->id, 'busy');
        $post()->assertSessionHasNoErrors();
        $this->assertSame(2, (int) $a->fresh()->no_response_count);

        // Switched off in Settings: the plain button again, marked at once as before.
        app(SettingsService::class)->set(['desk.no_response_proof' => false]);
        $this->travelTo($a->fresh()->next_call_at->copy()->addMinute());
        $this->get(route('desk.index', ['tab' => 'call', 'order' => $a->id]))->assertOk()->assertDontSee('data-desk-action="no_response"', false)->assertSee('value="no_response"', false);
        $post()->assertSessionHasNoErrors();
        $this->assertSame(3, (int) $a->fresh()->no_response_count);
    }

    /** Owner 2026-12-06: a due call stays with its person through a short break or quiet minutes; it moves only when they are really away. */
    public function test_a_due_call_stays_with_its_person_unless_they_are_really_away_and_comes_home_again(): void
    {
        $this->travelTo(Carbon::parse('2026-10-05 13:00:00')); // four hours into the shift
        $o = $this->web();
        $this->desk()->assign($o->id, $this->mahim->id, 'claimed');
        app(OrderStateMachine::class)->transition($o->fresh(), 'record_verified', $this->mahim);
        app(OrderStateMachine::class)->transition($o->fresh(), 'no_answer', $this->mahim);
        DB::table('orders')->where('id', $o->id)->update(['next_call_at' => now()->subMinute()]);
        $seen = fn (User $u, int $minutesAgo) => DB::table('users')->where('id', $u->id)->update(['last_seen_at' => now()->subMinutes($minutesAgo)]);
        $home = fn () => DB::table('orders')->where('id', $o->id)->update(['moderator_id' => $this->mahim->id, 'covered_for_id' => null]);
        $holder = fn () => [(int) $o->fresh()->moderator_id, $o->fresh()->covered_for_id];
        $seen($this->rima, 0);

        // Quiet for 15 minutes (not "active" any more): it stays.
        $seen($this->mahim, 15);
        $this->assertSame(0, $this->desk()->coverAway());
        // On a break for 10 minutes: it stays.
        $break = DB::table('staff_breaks')->insertGetId(['user_id' => $this->mahim->id, 'started_at' => now()->subMinutes(10), 'counts_as_break' => true]);
        DB::table('users')->where('id', $this->mahim->id)->update(['current_break_id' => $break]);
        $this->assertSame(0, $this->desk()->coverAway());
        $this->assertSame([$this->mahim->id, null], $holder());

        // A break of an hour and a half is still not a long one (2 hours since owner 2026-12-06, it was 30 minutes): it stays.
        DB::table('staff_breaks')->where('id', $break)->update(['started_at' => now()->subMinutes(90)]);
        $this->assertSame(0, $this->desk()->coverAway());
        // A long break (the cover minutes, 2 hours): Rima calls it; it stays Mahim's order.
        DB::table('staff_breaks')->where('id', $break)->update(['started_at' => now()->subMinutes(121)]);
        $this->assertSame(1, $this->desk()->coverAway());
        $this->assertSame([$this->rima->id, $this->mahim->id], $holder());

        // In the shift but gone from the system for that long: the same.
        $home();
        DB::table('users')->where('id', $this->mahim->id)->update(['current_break_id' => null]);
        $seen($this->mahim, 90);
        $this->assertSame(0, $this->desk()->coverAway()); // an hour and a half: not yet
        $seen($this->mahim, 121);
        $this->assertSame(1, $this->desk()->coverAway());
        $this->assertSame([$this->rima->id, $this->mahim->id], $holder());

        // Rima goes away while Mahim is at work again: it comes home, nobody's cover any more.
        $seen($this->mahim, 0);
        $seen($this->rima, 125);
        $this->assertSame(1, $this->desk()->coverAway());
        $this->assertSame([$this->mahim->id, null], $holder());
        $this->assertDatabaseHas('order_notes', ['order_id' => $o->id, 'body' => 'Rima is away: back with Mahim, whose order it is.']);
        $this->assertDatabaseHas('app_notifications', ['user_id' => $this->rima->id, 'title' => "{$o->order_no} went back to Mahim"]);
        // Both at work: nothing moves, however often the minute job runs.
        $seen($this->rima, 0);
        $this->assertSame(0, $this->desk()->coverAway());
        $this->assertSame(0, $this->desk()->coverAway());

        // No shift today (an off day): away at once, even seen a minute ago.
        DB::table('work_schedules')->insert(['user_id' => $this->mahim->id, 'weekday' => 2, 'start_time' => '09:00', 'end_time' => '22:00', 'effective_from' => '2026-10-01']);
        $this->app->forgetInstance(WorkCalendar::class);
        $this->app->forgetInstance(DeskService::class);
        $this->assertSame(1, $this->desk()->coverAway());
        $this->assertSame([$this->rima->id, $this->mahim->id], $holder());
        DB::table('work_schedules')->where('user_id', $this->mahim->id)->delete();
        $this->app->forgetInstance(WorkCalendar::class);
        $this->app->forgetInstance(DeskService::class);

        // The office just opened (09:10) and Mahim was last here yesterday: not away yet; two hours in, away.
        $home();
        $this->travelTo(Carbon::parse('2026-10-05 09:10:00'));
        DB::table('orders')->where('id', $o->id)->update(['next_call_at' => now()->subMinute()]);
        DB::table('users')->where('id', $this->mahim->id)->update(['last_seen_at' => '2026-10-04 21:00:00']);
        $seen($this->rima, 0);
        $this->assertSame(0, $this->desk()->coverAway());
        $this->travelTo(Carbon::parse('2026-10-05 09:31:00'));
        $seen($this->rima, 0);
        $this->assertSame(0, $this->desk()->coverAway());
        $this->travelTo(Carbon::parse('2026-10-05 11:01:00'));
        $seen($this->rima, 0);
        $this->assertSame(1, $this->desk()->coverAway());
    }

    /** Owner 2026-12-06: three calls the first day, two the next, one the day after; six calls with their proof: Could not reach customer cuts no point. */
    public function test_three_calls_the_first_day_two_the_next_then_one_and_six_proven_calls_may_cancel_without_a_point_cut(): void
    {
        $unreachable = DB::table('status_reasons')->where('reason_type', 'cancel')->where('system_key', 'unreachable')->value('id');
        $run = function (int $tryWithoutProof) {
            $a = $this->web();
            app(OrderStateMachine::class)->transition($a, 'record_verified', null, 'rule');
            $this->desk()->assign($a->id, $this->mahim->id, 'claimed');
            $this->actingAs($this->mahim);
            $days = [];
            foreach ([1, 2, 3, 4, 5, 6] as $try) {
                $this->travelTo(($a->fresh()->next_call_at ?? now())->copy()->addMinute());
                $days[] = now()->toDateString();
                if ($try === $tryWithoutProof) {
                    $this->desk()->noResponse($a->fresh(), $this->mahim); // a try from before the rule: no proof with it
                } else {
                    $this->act($a, 'no_response')->assertSessionHasNoErrors();
                }
            }
            // Six calls and still not cancelled by itself: it comes back the next day, and No response may be pressed again.
            $this->assertSame('no_answer', $this->key($a));
            $this->assertTrue($a->fresh()->next_call_at->isSameDay(now()->addDay()));

            return [$a, $days];
        };

        $this->travelTo(Carbon::parse('2026-10-05 10:00:00'));
        [$a, $days] = $run(0);
        // Monday three calls, Tuesday two, Wednesday one.
        $this->assertSame(['2026-10-05' => 3, '2026-10-06' => 2, '2026-10-07' => 1], array_count_values($days));
        $this->get('/desk?tab=again&order='.$a->id)->assertOk()->assertSee('6 calls with proof: cancelling as Could not reach customer cuts no point');
        $this->act($a->fresh(), 'cancel', ['reason_id' => $unreachable])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $this->key($a));
        $this->assertSame(0, DB::table('point_ledger')->where('order_id', $a->id)->where('trigger_key', 'order_cancelled')->count());
        $this->assertDatabaseHas('order_notes', ['order_id' => $a->id, 'body' => 'No point cut: the customer could not be reached in 6 calls, each with its proof.']);

        // Only 5 of the 6 tries have a proof: the open order says so and the cancel point is cut as before.
        $this->travelTo(Carbon::parse('2026-10-12 10:00:00'));
        [$b] = $run(2);
        $this->get('/desk?tab=again&order='.$b->id)->assertOk()->assertSee('Call proof 5 of 6')->assertDontSee('cuts no point');
        $this->act($b->fresh(), 'cancel', ['reason_id' => $unreachable])->assertSessionHasNoErrors();
        $this->assertSame(-1.0, (float) DB::table('point_ledger')->where('order_id', $b->id)->where('trigger_key', 'order_cancelled')->sum('points'));

        // Any other cancel reason cuts the point, however many calls were made.
        $this->travelTo(Carbon::parse('2026-10-19 10:00:00'));
        [$c] = $run(0);
        $other = DB::table('status_reasons')->where('reason_type', 'cancel')->where('system_key', '!=', 'unreachable')->where('is_active', true)->value('id');
        $this->act($c->fresh(), 'cancel', ['reason_id' => $other])->assertSessionHasNoErrors();
        $this->assertSame(-1.0, (float) DB::table('point_ledger')->where('order_id', $c->id)->where('trigger_key', 'order_cancelled')->sum('points'));
    }

    /** Owner 2026-12-06: a due call nobody makes: managers hear after 2 hours when someone is free, after 4 hours anyway. */
    public function test_managers_hear_of_a_due_call_not_made_after_two_hours_if_someone_is_free_and_after_four_anyway(): void
    {
        $boss = $this->manager();
        DB::table('roles')->where('id', $boss->roles()->value('roles.id'))->update(['system_key' => 'manager']);
        $seen = fn () => DB::table('users')->whereIn('id', [$this->mahim->id, $this->rima->id])->update(['last_seen_at' => now()]);
        $titles = fn (Order $o) => DB::table('app_notifications')->where('user_id', $boss->id)->where('subject_id', $o->id)->orderBy('id')->pluck('title')->all();
        $noResponse = function () {
            $o = $this->web();
            app(OrderStateMachine::class)->transition($o, 'record_verified', null, 'rule');
            $this->desk()->assign($o->id, $this->mahim->id, 'claimed');
            $this->actingAs($this->mahim);
            $this->act($o, 'no_response')->assertSessionHasNoErrors();

            return $o;
        };

        $a = $noResponse(); // Monday 10:00: back at 11:00
        $this->assertTrue($a->fresh()->next_call_at->equalTo(Carbon::parse('2026-10-05 11:00:00')));
        $busy = $this->web(); // Rima's hands are full
        $this->desk()->assign($busy->id, $this->rima->id, 'claimed');

        // Not yet two hours: nothing.
        $this->travelTo(Carbon::parse('2026-10-05 12:55:00'));
        $seen();
        $this->assertSame(0, $this->desk()->overdueCalls());
        // Two hours, but everybody is busy: still nothing.
        $this->travelTo(Carbon::parse('2026-10-05 13:05:00'));
        $seen();
        $this->assertSame(0, $this->desk()->overdueCalls());
        // Rima's hands are empty now: the managers hear, once.
        DB::table('orders')->where('id', $busy->id)->update(['moderator_id' => null]);
        $this->assertSame(1, $this->desk()->overdueCalls());
        $this->assertSame(0, $this->desk()->overdueCalls());
        $this->assertSame(['Call not made for 2 hours: '.$a->order_no], $titles($a));
        $this->assertDatabaseHas('app_notifications', ['user_id' => $boss->id, 'subject_id' => $a->id, 'body' => 'Mahim has it. It was due at 11:00 AM. Somebody else is free now.']);
        // Four hours: told again, whoever is busy; then no more.
        $this->travelTo(Carbon::parse('2026-10-05 15:01:00'));
        $seen();
        $this->assertSame(1, $this->desk()->overdueCalls());
        $this->assertSame(0, $this->desk()->overdueCalls());
        $this->assertSame(['Call not made for 2 hours: '.$a->order_no, 'Call not made for 4 hours: '.$a->order_no], $titles($a));

        // The call is made (No response again): the wait starts over with the new return time.
        $this->act($a, 'no_response')->assertSessionHasNoErrors();
        $this->travel(30)->minutes();
        $this->assertSame(0, $this->desk()->overdueCalls());

        // Everybody busy the whole time: one notice, at four hours.
        DB::table('orders')->where('id', $a->id)->update(['moderator_id' => null]); // out of the way for the next case
        $this->travelTo(Carbon::parse('2026-10-12 10:00:00'));
        $b = $noResponse();
        DB::table('orders')->where('id', $busy->id)->update(['moderator_id' => $this->rima->id]);
        $this->travelTo(Carbon::parse('2026-10-12 14:59:00'));
        $seen();
        $this->assertSame(0, $this->desk()->overdueCalls());
        $this->travelTo(Carbon::parse('2026-10-12 15:01:00'));
        $seen();
        $this->assertSame(1, $this->desk()->overdueCalls());
        DB::table('orders')->where('id', $busy->id)->update(['moderator_id' => null]);
        $this->assertSame(0, $this->desk()->overdueCalls()); // the 4-hour notice said it all
        $this->assertSame(['Call not made for 4 hours: '.$b->order_no], $titles($b));

        // The night does not count: a call due at the end of the day is not late when the office opens.
        DB::table('orders')->where('id', $b->id)->update(['moderator_id' => null]);
        $this->travelTo(Carbon::parse('2026-10-19 20:30:00'));
        $c = $noResponse(); // back at 21:30
        $this->travelTo(Carbon::parse('2026-10-20 09:30:00'));
        $seen();
        $this->assertSame(0, $this->desk()->overdueCalls());
        $this->assertSame([], $titles($c));
        $this->travelTo(Carbon::parse('2026-10-20 11:01:00'));
        $seen();
        $this->assertSame(1, $this->desk()->overdueCalls());
        $this->assertSame(['Call not made for 2 hours: '.$c->order_no], $titles($c));
    }

    /** Owner 2026-12-06: a new order comes first, when orders are given out and on the moderator's own list. */
    public function test_new_orders_come_before_returned_no_response_calls(): void
    {
        // An old No response order that lost its person waits with two newer orders: the new ones go out first.
        $old = $this->web();
        app(OrderStateMachine::class)->transition($old, 'record_verified', null, 'rule');
        app(OrderStateMachine::class)->transition($old->fresh(), 'no_answer', null, 'rule');
        $new = $this->web();
        $newer = $this->web();
        $this->assertSame($new->id, $this->desk()->takeNext($this->mahim)->id);
        DB::table('users')->where('id', $this->rima->id)->update(['last_seen_at' => now()]);
        app(SettingsService::class)->set(['desk.assign_on_arrival' => true]);
        $this->assertSame(1, $this->desk()->autoAssign());
        $this->assertSame($this->rima->id, $newer->fresh()->moderator_id);
        $this->assertNull($old->fresh()->moderator_id); // still waiting: it goes out once nothing new waits

        // Mahim's Call tab: the order not called yet is listed above his No response call that is due, though that one is older in his hand.
        app(SettingsService::class)->set(['desk.timer_enabled' => false]);
        $this->travel(5)->minutes();
        $this->desk()->assign($old->id, $this->mahim->id, 'claimed');
        DB::table('orders')->where('id', $old->id)->update(['assigned_at' => now()->subHours(3), 'next_call_at' => now()->subMinute()]);
        app(OrderStateMachine::class)->transition($new->fresh(), 'record_verified', $this->mahim);
        // Call holds only the order not called yet; the No response call that is due waits in Call again (owner 2026-12-12).
        $this->assertSame([$new->id], $this->actingAs($this->mahim)->get('/desk?tab=call')->viewData('list')->pluck('id')->all());
        $this->assertSame([$old->id], $this->get('/desk?tab=again')->viewData('list')->pluck('id')->all());
        // Order activity says it is due, in the Call again column (not "Not opened yet").
        $this->actingAs($this->manager())->get('/orders/activity')->assertOk()->assertSee('Call again')->assertSee('Due since')->assertSee('try 1');
        $this->actingAs($this->mahim);

        // Done with a Call again order while a new one waits: Call opens next, not the next call again.
        $this->act($old, 'no_response', ['tab' => 'again'])->assertSessionHasNoErrors()->assertRedirect(route('desk.index', ['tab' => 'call']));
        // Nothing new waiting: it stays in Call again.
        DB::table('orders')->where('id', $new->id)->update(['status_id' => OrderStatus::idFor('cancelled')]);
        $this->travelTo($old->fresh()->next_call_at->copy()->addMinute());
        $this->act($old, 'no_response', ['tab' => 'again'])->assertSessionHasNoErrors()->assertRedirect(route('desk.index', ['tab' => 'again']));
    }

    /** Owner 2026-12-12: a hold whose date came (the customer's wait, the stock) is a call again, due now; new orders still come first. */
    public function test_a_hold_whose_date_came_is_due_in_call_again_and_new_orders_stay_first(): void
    {
        $advance = (int) app(DeskService::class)->advanceReasonId();
        $reason = (int) DB::table('status_reasons')->where('reason_type', 'hold')->where('id', '!=', $advance)->value('id');
        $past = $this->web();
        $future = $this->web();
        $new = $this->web();
        app(OrderStateMachine::class)->transition($new, 'record_verified', null, 'rule');
        foreach ([[$past, today()->subDays(2)], [$future, today()->addDays(2)]] as [$o, $date]) {
            DB::table('orders')->where('id', $o->id)->update(['status_id' => OrderStatus::idFor('hold'), 'hold_reason_id' => $reason, 'hold_expected_date' => $date->toDateString()]);
        }
        DB::table('orders')->whereIn('id', [$past->id, $future->id, $new->id])->update(['moderator_id' => $this->mahim->id, 'assigned_at' => now()]);

        $this->actingAs($this->mahim);
        $ids = fn (string $tab) => $this->get("/desk?tab={$tab}")->viewData('list')->pluck('id')->all();
        $this->assertSame([$new->id], $ids('call'));
        $this->assertSame([$past->id], $ids('again'));
        $this->assertSame([$future->id], $ids('hold'));
        $this->get('/desk?tab=again')->assertSee('Wait ended')->assertSee('Call now');
        $this->assertSame(1, $this->get('/desk?tab=again')->viewData('counts')['again_due']);
        // Not in anyone's hand: the next new order is not held back, nor a break.
        $this->assertSame(1, app(DeskService::class)->inHand($this->mahim->id)); // the new one only
        // Its own link opens it in Call again.
        config(['app.all_orders_page' => false]);
        $this->get("/orders/{$past->id}")->assertRedirect(route('desk.index', ['tab' => 'again', 'order' => $past->id]));
        // On the day of the future date it comes too.
        $this->travelTo(today()->addDays(2)->setTime(10, 0));
        $this->assertEqualsCanonicalizing([$past->id, $future->id], $ids('again'));
        $this->assertSame([], $ids('hold'));
    }

    /** Owner 2026-12-12: an advance order in On hold (admin asked, a later pay-by date, payment check) is not work in hand. */
    public function test_an_advance_order_waiting_in_on_hold_is_not_work_in_hand(): void
    {
        $advance = (int) app(DeskService::class)->advanceReasonId();
        [$asked, $dated, $toCall] = [$this->web(), $this->web(), $this->web()];
        DB::table('orders')->whereIn('id', [$asked->id, $dated->id, $toCall->id])->update(['status_id' => OrderStatus::idFor('hold'), 'hold_reason_id' => $advance,
            'advance_required' => 130, 'moderator_id' => $this->mahim->id, 'assigned_at' => now()]);
        DB::table('orders')->where('id', $asked->id)->update(['advance_waiver_requested_at' => now()]);
        DB::table('orders')->where('id', $dated->id)->update(['hold_expected_date' => today()->addDays(2)->toDateString()]);

        $this->assertSame(1, app(DeskService::class)->inHand($this->mahim->id)); // only the one to call now
        [$working] = app(DeskService::class)->workQueue($this->mahim->id);
        $this->assertSame($toCall->id, $working->id);
        DB::table('orders')->where('id', $toCall->id)->update(['advance_waiver_requested_at' => now()]);
        $this->assertSame(0, app(DeskService::class)->inHand($this->mahim->id));
    }

    /** Owner 2026-12-12: an order taken back for doing nothing tells its person; a break does not (they chose it). */
    public function test_the_person_an_order_is_taken_back_from_is_told(): void
    {
        [$a, $b] = [$this->web(), $this->web()];
        $this->desk()->assign($a->id, $this->mahim->id, 'claimed');
        $this->desk()->assign($b->id, $this->mahim->id, 'claimed');
        $this->desk()->release($a->id, 'idle');
        $this->desk()->release($b->id, 'break');
        $this->assertSame(1, DB::table('app_notifications')->where('user_id', $this->mahim->id)->where('title', "{$a->order_no} was taken back from you")->count());
        $this->assertSame(0, DB::table('app_notifications')->where('user_id', $this->mahim->id)->where('title', "{$b->order_no} was taken back from you")->count());
    }

    /** Owner 2026-12-12: a refused save hands its messages to the page, which brings the first into view. */
    public function test_a_refused_save_gives_the_page_its_messages_to_show(): void
    {
        $bag = (new ViewErrorBag)->put('default', new MessageBag(['name' => ['T5 TEST: the name is missing.']]));
        $this->actingAs($this->mahim)->withSession(['errors' => $bag])->get('/desk')->assertOk()
            ->assertSee('window.__formErrors = ', false)->assertSee('T5 TEST: the name is missing.', false);
        $this->flushSession();
        $this->get('/desk')->assertOk()->assertDontSee('window.__formErrors', false);
    }
}
