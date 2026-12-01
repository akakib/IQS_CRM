<?php

namespace App\Http\Middleware;

use App\Services\Auth\TwoFactorService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Everyone signs in with a Google Authenticator code (owner 2026-12-02). Not set up yet: sent to set it up.
 * Set up: a code once per device every 7 days. Webhooks, the Telegram app and the sign-in pages carry no
 * session user and pass straight through.
 */
class EnsureTwoFactor
{
    private const OPEN = ['two-factor.*', 'logout', 'login', 'password.*', 'legal.*'];

    public function __construct(private TwoFactorService $tfa)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        // Staging (iqs.top5way.com, APP_ENV=staging) signs in with the password alone (owner 2026-12-02). Production always asks.
        if (! $user || $request->routeIs(...self::OPEN) || ! $request->hasSession() || app()->environment('staging')
            || (app()->runningUnitTests() && ! config('auth.two_factor_in_tests'))) {
            return $next($request);
        }
        if ($request->session()->get('two_factor_passed') === $user->id) {
            return $next($request);
        }
        if ($user->two_factor_confirmed_at && $this->tfa->trusted($request, $user)) {
            $request->session()->put('two_factor_passed', $user->id);

            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => __('Enter your authenticator code first.')], 423);
        }

        return redirect()->guest(route($user->two_factor_confirmed_at ? 'two-factor.challenge' : 'two-factor.setup'));
    }
}
