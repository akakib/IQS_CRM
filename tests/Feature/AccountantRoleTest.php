<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\PermissionService;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\ConfirmationSeeder;
use Database\Seeders\CustomerSeeder;
use Database\Seeders\OrderConfigSeeder;
use Database\Seeders\PointsSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/** Owner 2026-12-09: the Accountant sees the money to match the accounts, fixes payments, adds no ad dollars. */
class AccountantRoleTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_accountant_sees_the_money_pages_and_nothing_else(): void
    {
        foreach ([CatalogSeeder::class, CustomerSeeder::class, OrderConfigSeeder::class, ConfirmationSeeder::class, PointsSeeder::class, RoleSeeder::class] as $s) {
            (new $s)->run();
        }
        Artisan::call('notifications:sync');
        $user = User::factory()->create(['name' => 'T5 TEST Accountant']);
        $user->roles()->attach(Role::firstWhere('system_key', 'accountant')->id);
        app(PermissionService::class)->bump();
        $this->actingAs($user);

        foreach (['/sales-report', '/analysis', '/payments', '/payments/cod', '/payments/refunds', '/marketing', '/usd-lots', '/campaigns', '/products/stock', '/order-search'] as $url) {
            $this->get($url)->assertOk();
        }
        foreach (['/desk', '/orders/create', '/settings', '/users', '/roles', '/shipping', '/packaging'] as $url) {
            $this->get($url)->assertForbidden();
        }
        $this->post('/marketing/spend', [])->assertForbidden(); // no ad dollars
        $this->post('/usd-lots/payments', [])->assertForbidden();
        $this->assertTrue($user->can('payments.verify')); // fixes payments
        $this->assertFalse($user->canSeeField('customer_contact'));
        $this->assertTrue($user->canSeeField('profit'));
    }
}
