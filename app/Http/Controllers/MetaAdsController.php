<?php

namespace App\Http\Controllers;

use App\Services\ActivityLogger;
use App\Services\Marketing\Drivers\MetaAdsDriver;
use App\Services\Marketing\MetaToken;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Throwable;

/**
 * Settings > Connections > Meta ads: the token the ad spend pull uses (pasted by the owner, kept encrypted, never
 * shown again) and a check that reads each Meta ad account with it, so a wrong token or a missing account is said
 * in words at once instead of the next pull failing quietly.
 */
class MetaAdsController extends Controller
{
    private const STATUS = [1 => 'Active', 2 => 'Disabled', 3 => 'Unsettled', 7 => 'Pending review', 8 => 'Pending settlement', 9 => 'Grace period', 100 => 'Pending closure', 101 => 'Closed'];

    public function index(): View
    {
        return view('settings.meta-ads', [
            'saved' => MetaToken::saved(),
            'fromServer' => ! MetaToken::saved() && config('services.meta.ads_token'),
            'accounts' => DB::table('ad_accounts')->where('platform', 'meta')->orderByDesc('is_active')->orderBy('name')->get(['id', 'name', 'external_id', 'is_active']),
            'status' => self::STATUS,
        ]);
    }

    public function save(Request $request, ActivityLogger $logger): RedirectResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'min:30', 'max:1000', 'regex:/^\S+$/']],
            ['token.regex' => __('The token is one long word: take out spaces or line breaks.'), 'token.min' => __('This is too short for a Meta token. Copy the whole token.')]);
        $token = trim($data['token']);
        $rows = $this->reach($token);
        $tried = collect($rows)->filter(fn ($r) => $r['id']);
        $back = to_route('settings.meta-ads')->with('metaCheck', ['at' => now()->format('d M, h:i A'), 'rows' => $rows]);
        // A token Meta refuses for every account is not kept (the one before stays): a "saved" that pulls nothing
        // would fail quietly every 30 minutes.
        if ($tried->isNotEmpty() && $tried->where('ok', true)->isEmpty()) {
            return $back->with('error', __('Token not saved: Meta did not accept it for any ad account (:e). Copy the whole token again.', ['e' => $tried->first()['text']]));
        }
        MetaToken::put($token, $request->user()->id);
        $logger->log('meta_ads.token_saved', null, null, ['by' => $request->user()->name]);

        return $back->with('success', __('Token saved.'));
    }

    /** Reads every active Meta ad account that has its id with the token. One small call per account. */
    public function check(): RedirectResponse
    {
        $token = MetaToken::get();
        if (! $token) {
            return to_route('settings.meta-ads')->with('error', __('No token yet. Paste it first.'));
        }

        return to_route('settings.meta-ads')->with('metaCheck', ['at' => now()->format('d M, h:i A'), 'rows' => $this->reach($token)]);
    }

    /** @return array<int, array{ok: bool, id: bool, text: string}> by ad account */
    private function reach(string $token): array
    {
        $driver = new MetaAdsDriver($token);
        $results = [];
        foreach (DB::table('ad_accounts')->where('platform', 'meta')->where('is_active', true)->orderBy('name')->get() as $a) {
            if (! $a->external_id) {
                $results[$a->id] = ['ok' => false, 'id' => false, 'text' => __('No account ID. Add it on Marketing (Edit beside the account).')];

                continue;
            }
            try {
                $m = $driver->account($a);
                $results[$a->id] = ['ok' => true, 'id' => true, 'text' => trim($m['name'].' · '.$m['currency'].' · '.__(self::STATUS[$m['status']] ?? 'Status '.$m['status']))];
            } catch (Throwable $e) {
                $results[$a->id] = ['ok' => false, 'id' => true, 'text' => $e->getMessage()];
            }
        }

        return $results;
    }

    public function forget(Request $request, ActivityLogger $logger): RedirectResponse
    {
        MetaToken::forget();
        $logger->log('meta_ads.token_removed', null, null, ['by' => $request->user()->name]);

        return to_route('settings.meta-ads')->with('success', __('Token removed. Ad spend is no longer pulled from Meta.'));
    }
}
