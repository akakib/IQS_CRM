<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\Orders\DeskService;
use App\Services\Orders\OrderService;
use App\Services\PermissionService;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\CustomerSeeder;
use Database\Seeders\NotificationSeeder;
use Database\Seeders\OrderConfigSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** A view-only account (owner 2026-12-27): looks at the system as a manager would and changes nothing. */
class ViewOnlyAccountTest extends TestCase
{
    use RefreshDatabase;

    private User $demo;

    private User $manager;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        (new CatalogSeeder)->run();
        (new CustomerSeeder)->run();
        (new OrderConfigSeeder)->run();
        (new RoleSeeder)->run();
        (new NotificationSeeder)->run();
        OrderStatus::forget();
        Product::factory()->withVariant(600, ['sku' => 'DATE'])->create(['name' => 'Dates']);
        $managerRole = DB::table('roles')->where('system_key', 'manager')->value('id');
        $this->manager = User::factory()->create(['name' => 'Real Manager']);
        $this->manager->roles()->attach($managerRole);
        $this->demo = User::factory()->create(['name' => 'Demo', 'email' => 'demo@example.test']);
        $this->demo->forceFill(['view_only' => true])->save();
        $this->demo->roles()->attach($managerRole);
        // A moderator role beside it must not bring orders to a view-only account either.
        $this->demo->roles()->attach(DB::table('roles')->where('system_key', 'moderator')->value('id'));
        app(PermissionService::class)->bump();
        $this->order = app(OrderService::class)->create([
            'channel' => 'messenger', 'phone' => '01711000001', 'name' => 'T5 TEST', 'address_line' => 'Road 1',
            'items' => [['variant_id' => ProductVariant::firstWhere('sku', 'DATE')->id, 'qty' => 1]],
        ], $this->manager);
    }

    public function test_it_opens_the_pages_a_manager_opens_and_is_told_it_only_looks(): void
    {
        $this->actingAs($this->demo);

        foreach (['/dashboard', '/desk', '/orders/activity', '/desk/control', '/customers', '/products', '/users', '/orders/'.$this->order->id] as $page) {
            $this->assertSame(200, $this->get($page)->status(), $page);
        }
        $this->get('/dashboard')->assertSee('View-only account');
        $this->actingAs($this->manager)->get('/dashboard')->assertDontSee('View-only account');
    }

    public function test_every_save_is_refused_and_nothing_changes(): void
    {
        $this->actingAs($this->demo);
        $status = $this->order->status_id;
        $users = User::count();

        $this->from('/desk')->post(route('desk.act', $this->order), ['action' => 'cancel', 'lock_version' => $this->order->lock_version])
            ->assertRedirect('/desk')->assertSessionHas('error', 'This is a view-only account. Nothing can be changed from it.');
        $this->post('/users', ['name' => 'T5 TEST', 'email' => 't5test@example.test', 'password' => 'secret-secret'])->assertSessionHas('error');
        $this->postJson(route('orders.presence', $this->order))->assertStatus(403)->assertJson(['message' => 'This is a view-only account. Nothing can be changed from it.']);
        $this->patch('/profile', ['name' => 'Changed'])->assertSessionHas('error');
        $this->delete('/users/'.$this->manager->id)->assertSessionHas('error');

        $this->assertSame($status, $this->order->fresh()->status_id);
        $this->assertSame($users, User::count());
        $this->assertSame('Demo', $this->demo->fresh()->name);
        $this->assertTrue($this->manager->fresh()->is_active);

        // Signing out still works.
        $this->post('/logout')->assertRedirect();
        $this->assertGuest();
    }

    public function test_keys_files_and_customer_contacts_stay_closed(): void
    {
        $this->actingAs($this->demo);

        foreach (['/settings', '/settings/couriers', '/settings/integrations', '/settings/tracking', '/settings/meta-ads', '/orders/export/excel', '/sales-report/excel', '/sales-report/print', '/customers/steadfast?phone=01711000001'] as $page) {
            $this->get($page)->assertForbidden();
        }
        $map = app(PermissionService::class)->for($this->demo);
        foreach (config('permissions.field_masks') as $field) {
            $this->assertTrue($map->masks[$field] ?? false, $field.' is hidden');
        }
        foreach (['settings.view', 'settings.edit', 'orders.export', 'orders.take', 'calls.work', 'customers.import'] as $key) {
            $this->assertFalse($this->demo->can($key), $key);
        }
        $this->assertTrue($this->demo->can('orders.reassign'));
        $this->get('/orders/'.$this->order->id)->assertOk()->assertDontSee('01711000001');
        $this->actingAs($this->manager)->get('/orders/'.$this->order->id)->assertSee('01711000001');
    }

    public function test_it_is_given_no_work_no_notice_and_leaves_no_trace_of_being_at_work(): void
    {
        $this->demo->forceFill(['last_seen_at' => null])->save();
        $this->actingAs($this->demo)->get('/dashboard')->assertOk();

        $this->assertNull($this->demo->fresh()->last_seen_at);
        $this->assertSame(0, DB::table('work_days')->where('user_id', $this->demo->id)->count());
        $desk = app(DeskService::class);
        $this->assertNotContains($this->demo->id, array_map('intval', $desk->managerIds()));
        $this->assertContains($this->manager->id, array_map('intval', $desk->managerIds()));
        $this->assertNotContains($this->demo->id, $desk->activeModerators());

        app(NotificationService::class)->send('order_unpack_needed', 'T5 TEST notice', 'T5 TEST', ['user_ids' => [$this->demo->id, $this->manager->id]]);
        $this->assertSame(0, DB::table('app_notifications')->where('user_id', $this->demo->id)->count());
        $this->assertSame(1, DB::table('app_notifications')->where('user_id', $this->manager->id)->count());
    }

    public function test_no_password_reset_mail_goes_to_a_view_only_account(): void
    {
        Notification::fake();

        $this->post('/forgot-password', ['email' => 'demo@example.test'])->assertSessionHas('status');
        Notification::assertNothingSent();
        $this->post('/forgot-password', ['email' => $this->manager->email])->assertSessionHas('status');
        Notification::assertSentTo($this->manager, \Illuminate\Auth\Notifications\ResetPassword::class);
    }
}
