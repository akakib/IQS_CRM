<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ViewportLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_iphone_app_measurements_are_written_to_their_own_log(): void
    {
        $file = storage_path('logs/ios-viewport.log');
        File::delete($file);
        $user = User::factory()->create(['name' => 'T5 TEST Viewer']);

        $this->post(route('viewport.log'), ['kind' => 'off'])->assertRedirect(route('login'));

        $this->actingAs($user)->postJson(route('viewport.log'), [
            'kind' => 'off', 'path' => '/desk', 'focus' => 'BODY', 'after' => 'scroll',
            'inner' => 512, 'max' => 812, 'vvh' => 812, 'vvtop' => 300, 'scale' => 1, 'navbot' => 512, 'headtop' => -300,
        ])->assertNoContent();
        $this->assertStringContainsString('"vvtop":300', File::get($file));
        $this->assertStringContainsString('user '.$user->id, File::get($file));

        $this->actingAs($user)->postJson(route('viewport.log'), ['kind' => 'drop table'])->assertStatus(422);
        $this->actingAs($user)->postJson(route('viewport.log'), ['kind' => 'ok', 'inner' => 'abc'])->assertStatus(422);
        File::delete($file);
    }

    public function test_the_measuring_runs_only_in_the_iphone_app(): void
    {
        $this->actingAs(User::factory()->create())->get(route('dashboard'))
            ->assertSee('if (window.navigator.standalone === true)', false)
            ->assertSee("fetch('/viewport-log'", false);
    }
}
