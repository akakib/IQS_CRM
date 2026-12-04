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
use Database\Seeders\PointsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Report as fake (owner 2026-12-04): moderator reports from Cancel, a manager decides, a fake cancel cuts no points. */
class FakeReportTest extends TestCase
{
    use RefreshDatabase;

    private User $agent;

    private User $manager;

    private ProductVariant $variant;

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
        $role = $this->role(['orders.view', 'orders.edit', 'orders.approve'], [], 'Manager');
        $role->forceFill(['system_key' => 'manager'])->save();
        $this->manager = User::factory()->create(['name' => 'Boss']);
        $this->manager->roles()->attach($role->id);
        app(\App\Services\PermissionService::class)->bump();

        Product::factory()->withVariant(600, ['sku' => 'DATE-500'])->create(['name' => 'Dates']);
        $this->variant = ProductVariant::firstWhere('sku', 'DATE-500');
    }

    private function order(): Order
    {
        $order = app(OrderService::class)->create([
            'channel' => 'messenger', 'phone' => '01712345678', 'name' => 'T5 TEST', 'address_line' => 'House 1, Dhanmondi',
            'zone_id' => (int) DB::table('delivery_zones')->where('system_key', 'inside_dhaka')->value('id'),
            'items' => [['variant_id' => $this->variant->id, 'qty' => 1]],
        ], $this->agent);
        $order->forceFill(['moderator_id' => $this->agent->id, 'status_id' => OrderStatus::idFor('record_verified')])->save();

        return $order->fresh();
    }

    private function report(Order $order): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->agent)->post(route('fake-reports.ask', $order), ['note' => 'T5 TEST: phone switched off, 3 lakh order', 'lock_version' => $order->lock_version]);
    }

    private function key(Order $order): string
    {
        return OrderStatus::map()[$order->fresh()->status_id]['key'];
    }

    public function test_reported_order_waits_on_hold_and_the_managers_are_told(): void
    {
        $order = $this->order();
        $this->report($order)->assertRedirect()->assertSessionHas('success');

        $this->assertSame('hold', $this->key($order));
        $this->assertSame('fake_check', DB::table('status_reasons')->where('id', $order->fresh()->hold_reason_id)->value('system_key'));
        $this->assertDatabaseHas('fake_order_reports', ['order_id' => $order->id, 'status' => 'pending', 'reported_by' => $this->agent->id]);
        $this->assertDatabaseHas('app_notifications', ['user_id' => $this->manager->id, 'subject_type' => 'fake_report', 'priority' => 'urgent']);

        $this->actingAs($this->manager)->get(route('fake-reports.index'))->assertOk()->assertSee($order->order_no)->assertSee('phone switched off');
        // A moderator cannot open the list.
        $this->actingAs($this->agent)->get(route('fake-reports.index'))->assertForbidden();
        // Asked twice: refused in words.
        $this->report($order->fresh())->assertSessionHasErrors(['order' => __('This order is already reported as fake. A manager will answer.')]);
    }

    public function test_approved_fake_is_cancelled_with_no_point_cut(): void
    {
        $order = $this->order();
        $this->report($order);
        $id = DB::table('fake_order_reports')->where('order_id', $order->id)->value('id');

        $this->actingAs($this->manager)->post(route('fake-reports.decide', $id), ['approve' => 1])->assertSessionHas('success');

        $this->assertSame('cancelled', $this->key($order));
        $this->assertSame('fake_order', DB::table('status_reasons')->where('id', DB::table('order_events')->where('order_id', $order->id)->orderByDesc('id')->value('reason_id'))->value('system_key'));
        $this->assertSame(0, DB::table('point_ledger')->where('order_id', $order->id)->where('points', '<', 0)->count());

        // An ordinary cancel still costs the point.
        $other = $this->order();
        $this->actingAs($this->agent)->post(route('desk.act', $other), ['action' => 'cancel', 'lock_version' => $other->lock_version,
            'reason_id' => DB::table('status_reasons')->where('system_key', 'customer_cancelled')->value('id')]);
        $this->assertSame('cancelled', $this->key($other));
        $this->assertLessThan(0, (float) DB::table('point_ledger')->where('order_id', $other->id)->sum('points'));
    }

    public function test_not_fake_goes_back_to_the_moderator(): void
    {
        $order = $this->order();
        $this->report($order);
        $id = DB::table('fake_order_reports')->where('order_id', $order->id)->value('id');

        $this->actingAs($this->manager)->post(route('fake-reports.decide', $id), ['approve' => 0])->assertSessionHas('success');

        $this->assertSame('record_verified', $this->key($order));
        $this->assertDatabaseHas('fake_order_reports', ['id' => $id, 'status' => 'rejected', 'decided_by' => $this->manager->id]);
        // Answered once: a second answer is refused in words.
        $this->actingAs($this->manager)->post(route('fake-reports.decide', $id), ['approve' => 1])->assertSessionHasErrors(['report' => __('This report was already answered.')]);
        $this->assertSame('record_verified', $this->key($order));
    }

    public function test_a_booked_order_cannot_be_reported(): void
    {
        $order = $this->order();
        $order->forceFill(['status_id' => OrderStatus::idFor('ready_for_packaging')])->save();
        $this->report($order->fresh())->assertSessionHasErrors('order');
        $this->assertSame(0, DB::table('fake_order_reports')->count());
    }


    public function test_a_moderator_cannot_cancel_as_fake_but_a_manager_can(): void
    {
        $fake = (int) DB::table('status_reasons')->where('reason_type', 'cancel')->where('system_key', 'fake_order')->value('id');
        $order = $this->order();
        $this->actingAs($this->agent);
        $this->assertArrayNotHasKey($fake, \App\Models\StatusReason::staffOptions('cancel'));
        $this->get(route('desk.index', ['order' => $order->id]))->assertOk()->assertDontSee('Fake or prank order')->assertSee('Report as fake');
        $this->post(route('desk.act', $order), ['action' => 'cancel', 'lock_version' => $order->lock_version, 'reason_id' => $fake])
            ->assertSessionHasErrors(['reason_id' => __('A fake order goes to a manager: use Report as fake (no points are cut).')]);
        $this->assertSame('record_verified', $this->key($order));

        $this->actingAs($this->manager);
        $this->assertArrayHasKey($fake, \App\Models\StatusReason::staffOptions('cancel'));
    }
}
