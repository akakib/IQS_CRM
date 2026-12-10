<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Owner 2026-12-10: managers make call lists and give them to staff. */
class ManagerCallListTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_manager_sees_call_lists_and_can_open_a_new_one(): void
    {
        (new RoleSeeder)->run();
        $user = User::factory()->create(['name' => 'T5 TEST Manager']);
        $user->roles()->attach(Role::firstWhere('system_key', 'manager')->id);

        $this->assertTrue($user->fresh()->can('calls.manage'));
        $this->actingAs($user)->get('/call-lists')->assertOk();
        $this->actingAs($user)->get('/call-lists/create')->assertOk();
    }
}
