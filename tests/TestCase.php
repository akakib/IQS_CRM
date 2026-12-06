<?php

namespace Tests;

use App\Models\Role;
use App\Models\User;
use App\Services\PermissionService;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    /** A user holding the Owner role (full access). */
    protected function owner(array $attributes = []): User
    {
        Artisan::call('permissions:sync');
        $role = Role::firstOrCreate(['system_key' => Role::OWNER], ['name' => 'Owner']);
        $user = User::factory()->create($attributes);
        $user->roles()->attach($role->id);
        app(PermissionService::class)->bump();

        return $user;
    }

    /** A No answer call of this person to the order, saved with its proof (what No response on the desk needs). */
    protected function proofCall(int $orderId, int $userId, string $outcome = 'no_answer'): int
    {
        return DB::table('customer_calls')->insertGetId([
            'order_id' => $orderId, 'phone' => '01700000000', 'direction' => 'out', 'user_id' => $userId, 'started_at' => now(), 'outcome' => $outcome,
            'proof_path' => 'call-proofs/order/t-'.uniqid().'.jpg', 'proof_name' => 'Screenshot.jpg', 'proof_size' => 1000, 'proof_hash' => sha1(uniqid('', true)), 'proof_old' => false,
        ]);
    }

    /** A role granting the given permission keys (key => scope, or plain keys = all) and masks. */
    protected function role(array $grants = [], array $masks = [], string $name = 'Test role'): Role
    {
        Artisan::call('permissions:sync');
        $role = Role::create(['name' => $name]);
        $ids = DB::table('permissions')->pluck('id', 'key');

        foreach ($grants as $key => $scope) {
            if (is_int($key)) {
                [$key, $scope] = [$scope, 'all'];
            }
            DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission_id' => $ids[$key], 'data_scope' => $scope]);
        }
        foreach ($masks as $field) {
            DB::table('role_field_masks')->insert(['role_id' => $role->id, 'field' => $field]);
        }
        app(PermissionService::class)->bump();

        return $role;
    }
}
