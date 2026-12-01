<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\TwoFactorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;

/** Setting up Google Authenticator once, its code on a new device (or a one-time backup code), and a manager's reset. */
class TwoFactorController extends Controller
{
    public function __construct(private TwoFactorService $tfa)
    {
    }

    public function setup(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        if ($user->two_factor_confirmed_at) {
            return redirect()->route('two-factor.challenge');
        }
        // One secret per setup, kept in the session until the first code proves the phone has it.
        $secret = $request->session()->get('two_factor_new_secret');
        if (! $secret || strlen($secret) !== 32) {
            $secret = $this->tfa->newSecret();
            $request->session()->put('two_factor_new_secret', $secret);
        }

        return view('auth.two-factor-setup', ['secret' => trim(chunk_split($secret, 4, ' ')), 'uri' => $this->tfa->otpauthUri($user, $secret)]);
    }

    public function confirm(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        $secret = $request->session()->get('two_factor_new_secret');
        if (! $secret || $user->two_factor_confirmed_at) {
            return redirect()->route('two-factor.setup');
        }
        if ($fail = $this->tooMany($user)) {
            return back()->withErrors(['code' => $fail]);
        }
        if (! $this->tfa->verify($secret, (string) $request->input('code'))) {
            RateLimiter::hit('two-factor:'.$user->id, 60);

            return back()->withErrors(['code' => __('That code is not right. Type the 6 digits the app shows now.')]);
        }

        RateLimiter::clear('two-factor:'.$user->id);
        $user->forceFill(['two_factor_secret' => encrypt($secret), 'two_factor_confirmed_at' => now()])->save();
        $request->session()->forget('two_factor_new_secret');
        $this->tfa->pass($request, $user);

        return view('auth.two-factor-codes', ['codes' => $this->tfa->newRecoveryCodes($user)]);
    }

    public function challenge(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        if (! $user->two_factor_confirmed_at) {
            return redirect()->route('two-factor.setup');
        }
        if ($request->session()->get('two_factor_passed') === $user->id) {
            return redirect($user->homeUrl());
        }

        return view('auth.two-factor-challenge');
    }

    public function verify(Request $request): RedirectResponse
    {
        $user = $request->user();
        if (! $user->two_factor_confirmed_at) {
            return redirect()->route('two-factor.setup');
        }
        if ($fail = $this->tooMany($user)) {
            return back()->withErrors(['code' => $fail]);
        }
        $code = trim((string) $request->input('code'));
        // Six digits (a space allowed): the app's code; anything else: a backup code, good once.
        $ok = strlen(preg_replace('/\D/', '', $code)) === 6 && strlen($code) <= 7
            ? $this->tfa->verify(decrypt($user->two_factor_secret), $code)
            : $this->tfa->useRecoveryCode($user, $code);
        if (! $ok) {
            RateLimiter::hit('two-factor:'.$user->id, 60);

            return back()->withErrors(['code' => __('That code is not right.')]);
        }

        RateLimiter::clear('two-factor:'.$user->id);
        $this->tfa->pass($request, $user);
        $intended = (string) $request->session()->pull('url.intended', '');
        $path = rtrim((string) parse_url($intended, PHP_URL_PATH), '/');

        return redirect($intended !== '' && ! in_array($path, ['', '/dashboard'], true) ? $intended : $user->homeUrl());
    }

    /** A lost phone: a manager clears the person's authenticator; at the next sign-in they set it up again. */
    public function reset(Request $request, User $user): RedirectResponse
    {
        $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
        // Their open sessions end too, so the phone that is lost is not still signed in.
        \Illuminate\Support\Facades\DB::table('sessions')->where('user_id', $user->id)->delete();
        $user->forceFill(['remember_token' => \Illuminate\Support\Str::random(60)])->save();

        return back()->with('success', __(':n will set up Google Authenticator again at the next sign-in.', ['n' => $user->name]));
    }

    private function tooMany(User $user): ?string
    {
        return RateLimiter::tooManyAttempts('two-factor:'.$user->id, 5) ? __('Too many tries. Wait a minute and try again.') : null;
    }
}
