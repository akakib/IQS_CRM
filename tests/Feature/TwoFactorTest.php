<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Auth\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Google Authenticator at sign-in for everyone, a device remembered 7 days (owner 2026-12-02). */
class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['auth.two_factor_in_tests' => true]);
    }

    private function now(string $secret): string
    {
        return app(TwoFactorService::class)->code($secret, intdiv(time(), 30));
    }

    public function test_the_first_sign_in_sets_it_up_and_nothing_opens_before(): void
    {
        $u = $this->owner(['password' => 'secret-pass']);
        $this->post('/login', ['email' => $u->email, 'password' => 'secret-pass'])->assertRedirect();
        $this->get('/dashboard')->assertRedirect(route('two-factor.setup'));
        $this->get('/orders')->assertRedirect(route('two-factor.setup'));
        $this->getJson('/dashboard')->assertStatus(423);

        $this->get(route('two-factor.setup'))->assertOk()->assertSee('otpauth:', false)->assertSee('Set up Google Authenticator');
        $secret = session('two_factor_new_secret');
        $this->assertSame(32, strlen($secret));
        // The same secret on a reload (a slow scan must still work).
        $this->get(route('two-factor.setup'));
        $this->assertSame($secret, session('two_factor_new_secret'));

        $this->post(route('two-factor.confirm'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertNull($u->fresh()->two_factor_confirmed_at);
        $this->post(route('two-factor.confirm'), ['code' => $this->now($secret)])->assertOk()->assertSee('Backup codes', false)->assertSee('I saved them, continue');
        $this->assertNotNull($u->fresh()->two_factor_confirmed_at);
        $this->assertSame($secret, decrypt($u->fresh()->two_factor_secret));
        $this->get('/profile')->assertOk();
    }

    public function test_a_known_device_is_not_asked_for_7_days_a_new_one_is(): void
    {
        $secret = app(TwoFactorService::class)->newSecret();
        $u = $this->owner(['password' => 'secret-pass']);
        $u->forceFill(['two_factor_secret' => encrypt($secret), 'two_factor_confirmed_at' => now()])->save();

        $this->post('/login', ['email' => $u->email, 'password' => 'secret-pass']);
        $this->get('/dashboard')->assertRedirect(route('two-factor.challenge'));
        $this->post(route('two-factor.verify'), ['code' => '123'])->assertSessionHasErrors('code');
        $r = $this->post(route('two-factor.verify'), ['code' => $this->now($secret)]);
        $r->assertRedirect();
        $cookie = collect($r->headers->getCookies())->first(fn ($c) => $c->getName() === TwoFactorService::COOKIE);
        $this->assertNotNull($cookie);
        $this->assertEqualsWithDelta(now()->addDays(7)->timestamp, $cookie->getExpiresTime(), 120);

        // A new session on the same device (the cookie sent): straight in.
        $trust = app(TwoFactorService::class);
        $req = \Illuminate\Http\Request::create('/dashboard', 'GET', [], [TwoFactorService::COOKIE => $this->plainCookie($u)]);
        $this->assertTrue($trust->trusted($req, $u->fresh()));
        // After 7 days, or for someone else, or after a reset: asked again.
        $old = \Illuminate\Http\Request::create('/', 'GET', [], [TwoFactorService::COOKIE => $this->plainCookie($u, -1)]);
        $this->assertFalse($trust->trusted($old, $u->fresh()));
        $other = $this->owner();
        $other->forceFill(['two_factor_secret' => encrypt($secret), 'two_factor_confirmed_at' => now()])->save();
        $this->assertFalse($trust->trusted($req, $other->fresh()));
        $u->forceFill(['two_factor_secret' => encrypt(app(TwoFactorService::class)->newSecret())])->save();
        $this->assertFalse($trust->trusted($req, $u->fresh()));
        $this->assertFalse($trust->trusted(\Illuminate\Http\Request::create('/', 'GET', [], [TwoFactorService::COOKIE => 'rubbish|x|y']), $u->fresh()));
    }

    /** A cookie as pass() makes it (the stamp worked out the same way). */
    private function plainCookie(User $u, int $days = 7): string
    {
        $until = now()->addDays($days)->timestamp;

        return $u->id.'|'.$until.'|'.hash_hmac('sha256', $u->id.'|'.$until.'|'.(string) $u->fresh()->two_factor_secret, (string) config('app.key'));
    }

    public function test_a_backup_code_works_once_and_too_many_tries_wait(): void
    {
        $secret = app(TwoFactorService::class)->newSecret();
        $u = $this->owner();
        $u->forceFill(['two_factor_secret' => encrypt($secret), 'two_factor_confirmed_at' => now()])->save();
        $codes = app(TwoFactorService::class)->newRecoveryCodes($u);

        $this->actingAs($u)->post(route('two-factor.verify'), ['code' => strtolower($codes[0])])->assertRedirect();
        $this->get('/profile')->assertOk();
        $this->flushSession();
        $this->actingAs($u)->post(route('two-factor.verify'), ['code' => $codes[0]])->assertSessionHasErrors('code');
        $this->post(route('two-factor.verify'), ['code' => $codes[1]])->assertRedirect()->assertSessionHasNoErrors();

        $this->flushSession();
        foreach (range(1, 5) as $i) {
            $this->actingAs($u)->post(route('two-factor.verify'), ['code' => '000000']);
        }
        $this->post(route('two-factor.verify'), ['code' => $this->now($secret)])->assertSessionHasErrors('code');
        $this->get('/dashboard')->assertRedirect(route('two-factor.challenge'));
    }

    public function test_a_manager_resets_a_lost_phone_and_the_person_sets_it_up_again(): void
    {
        $owner = $this->owner();
        $staff = User::factory()->create();
        $staff->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
        DB::table('sessions')->insert(['id' => 'lostphone', 'user_id' => $staff->id, 'payload' => '', 'last_activity' => time()]);

        $this->actingAs($owner)->withSession(['two_factor_passed' => $owner->id])->get(route('users.edit', $staff))->assertOk()->assertSee('Reset authenticator');
        $this->post(route('users.reset-two-factor', $staff))->assertRedirect();
        $this->assertNull($staff->fresh()->two_factor_confirmed_at);
        $this->assertNull($staff->fresh()->two_factor_secret);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $staff->id)->count());

        // Someone without staff.edit cannot reset anyone.
        $other = User::factory()->create();
        $this->actingAs($staff)->withSession(['two_factor_passed' => $staff->id])->post(route('users.reset-two-factor', $other))->assertForbidden();
        $this->flushSession();
        $this->actingAs($staff->fresh())->get('/dashboard')->assertRedirect(route('two-factor.setup'));
    }

    public function test_staging_asks_no_code_production_does(): void
    {
        $u = $this->owner();
        $this->app['env'] = 'staging';
        $this->actingAs($u)->get('/profile')->assertOk();
        $this->app['env'] = 'production';
        $this->flushSession();
        $this->actingAs($u)->get('/profile')->assertRedirect(route('two-factor.setup'));
    }

    public function test_sign_in_pages_and_webhooks_are_not_held_back(): void
    {
        $this->get('/login')->assertOk();
        $this->get('/forgot-password')->assertOk();
        $s = $this->postJson('/webhooks/steadfast', [])->status();
        $this->assertNotContains($s, [302, 423]);
    }
}
