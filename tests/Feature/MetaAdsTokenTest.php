<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Marketing\MetaToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Settings > Connections > Meta ads: the pasted token is kept encrypted, checked with each account, and used by the pull. */
class MetaAdsTokenTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'EAAT5TESTtoken0123456789abcdefghijklmnop';

    public function test_token_is_saved_encrypted_checked_used_by_the_pull_and_removed(): void
    {
        $owner = $this->owner();
        $one = DB::table('ad_accounts')->insertGetId(['platform' => 'meta', 'name' => 'T5 TEST One', 'external_id' => 'act_111', 'timezone' => 'Asia/Dhaka', 'is_active' => true]);
        $two = DB::table('ad_accounts')->insertGetId(['platform' => 'meta', 'name' => 'T5 TEST Two', 'external_id' => '222', 'timezone' => 'Asia/Dhaka', 'is_active' => true]);
        $none = DB::table('ad_accounts')->insertGetId(['platform' => 'meta', 'name' => 'T5 TEST No id', 'timezone' => 'Asia/Dhaka', 'is_active' => true]);
        // A token Meta refuses for every account is not kept, and the reason is said.
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Malformed access token']], 400)]);
        $this->actingAs($owner)->post('/settings/meta-ads', ['token' => 'EAAT5TESTwrong0123456789abcdefghijklmnop'])
            ->assertSessionHas('error', 'Token not saved: Meta did not accept it for any ad account (Malformed access token). Copy the whole token again.');
        $this->assertNull(MetaToken::get());
        Http::swap(new Factory);
        Http::fake([
            'graph.facebook.com/*/act_111/insights*' => Http::response(['data' => [['date_start' => today()->toDateString(), 'spend' => '12.50', 'impressions' => '1000', 'clicks' => '20']]]),
            'graph.facebook.com/*/act_111*' => Http::response(['name' => 'IQS-One', 'currency' => 'USD', 'account_status' => 1]),
            'graph.facebook.com/*/act_222/insights*' => Http::response(['data' => []]),
            'graph.facebook.com/*/act_222*' => Http::response(['error' => ['message' => 'Unsupported get request.']], 400),
        ]);

        $this->actingAs($owner)->get('/settings/meta-ads')->assertOk()->assertSee('No token yet');
        $this->post('/settings/meta-ads', ['token' => 'short'])->assertSessionHasErrors('token');
        $this->post('/settings/meta-ads', ['token' => 'EAA has spaces in it and is long enough to pass'])->assertSessionHasErrors('token');

        $this->post('/settings/meta-ads', ['token' => self::TOKEN])->assertRedirect('/settings/meta-ads')->assertSessionHas('success', 'Token saved.');
        $this->assertStringNotContainsString(self::TOKEN, (string) DB::table('settings')->where('key', MetaToken::KEY)->value('value')); // encrypted at rest
        $this->assertSame(self::TOKEN, MetaToken::get());
        $rows = session('metaCheck')['rows'];
        $this->assertTrue($rows[$one]['ok']);
        $this->assertSame('IQS-One · USD · Active', $rows[$one]['text']);
        $this->assertFalse($rows[$two]['ok']); // said in words, not quietly
        $this->assertSame('Unsupported get request.', $rows[$two]['text']);
        $this->assertStringContainsString('No account ID', $rows[$none]['text']);
        $this->get('/settings/meta-ads')->assertSee('Token saved')->assertDontSee(self::TOKEN)->assertSee('Reached: IQS-One');

        // The pull uses the pasted token: real spend for the account Meta answers.
        Artisan::call('ads:pull-spend');
        $this->assertEquals(12.5, DB::table('ad_spend_daily')->where('ad_account_id', $one)->value('spend_usd'));
        $this->assertSame('api', DB::table('ad_spend_daily')->where('ad_account_id', $one)->value('source'));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'act_111/insights') && $r['access_token'] === self::TOKEN);

        $this->delete('/settings/meta-ads')->assertSessionHas('success');
        $this->assertNull(MetaToken::get());
        $this->post('/settings/meta-ads/check')->assertSessionHas('error', 'No token yet. Paste it first.');
    }

    public function test_only_who_manages_access_sees_it(): void
    {
        $this->owner(); // the permissions exist
        $this->actingAs(User::factory()->create())->get('/settings/meta-ads')->assertForbidden();
        $this->post('/settings/meta-ads', ['token' => self::TOKEN])->assertForbidden();
        $this->assertNull(MetaToken::get());
    }
}
