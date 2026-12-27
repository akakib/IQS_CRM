<?php

namespace App\Http\Middleware;

use App\Services\Work\WorkCalendar;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Two small jobs for every signed-in request:
 *  1. Presence: at most once a minute, note that the person is here
 *     (users.last_seen_at + today's work_days row). The bell's background
 *     poll and the voice-alert poll do not count, so an idle open tab is not "active".
 *  2. Break lock: while on a break nothing can be changed except ending it.
 */
class TrackPresence
{
    private const BACKGROUND = ['notifications.count', 'notifications.feed', 'desk.pulse', 'orders.presence'];

    private const ALLOWED_ON_BREAK = ['breaks.end', 'logout'];

    /** A view-only account signs in and out, nothing else is sent. */
    private const ALLOWED_VIEW_ONLY = ['logout', 'two-factor.confirm', 'two-factor.verify'];

    /**
     * Pages a view-only account does not open even to look: the keys of the courier, the website and the ad
     * accounts (Settings), whole lists taken out as a file (Excel, print), and pages that call the courier.
     */
    private const CLOSED_TO_VIEW_ONLY = ['settings', 'settings.*', '*.excel', '*.print', 'orders.export.*', '*.labels',
        'packaging.print-station', 'sales-report.daily-sheet', 'customers.steadfast', 'customers.history.sample'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return $next($request);
        }
        if ($user->is_active === false) {
            // Deactivated: also when a "remember me" cookie logged them in again.
            auth()->guard('web')->logout();
            $request->session()->invalidate();

            return $request->expectsJson() ? response()->json(['message' => __('Your account is not active.')], 401) : redirect()->route('login');
        }
        $route = $request->route()?->getName();

        // A view-only account (owner 2026-12-27) looks and changes nothing: every save is refused here, whatever the
        // page shows, and it leaves no trace of being at work (no presence, no work day).
        if ($user->view_only) {
            if (! $request->isMethodSafe() && ! in_array($route, self::ALLOWED_VIEW_ONLY, true)) {
                $message = __('This is a view-only account. Nothing can be changed from it.');

                return $request->expectsJson() ? response()->json(['message' => $message], 403) : back()->with('error', $message);
            }
            abort_if($request->routeIs(...self::CLOSED_TO_VIEW_ONLY), 403, __('This page is closed to a view-only account.'));

            return $next($request);
        }

        if ($user->current_break_id && ! $request->isMethodSafe() && ! in_array($route, self::ALLOWED_ON_BREAK, true)) {
            return $request->expectsJson()
                ? response()->json(['message' => __('You are on a break. Press Start work first.')], 423)
                : back()->with('error', __('You are on a break. Press Start work first.'));
        }

        if (! in_array($route, self::BACKGROUND, true) && ! $request->hasHeader('X-Board') && (! $user->last_seen_at || $user->last_seen_at->lt(now()->subMinute()))) {
            $now = now();
            DB::table('users')->where('id', $user->id)->update(['last_seen_at' => $now]);
            $user->last_seen_at = $now;

            // The work day is the day the shift began: a night shift (8 PM to 9 AM, and a little after) stays one day.
            $calendar = app(WorkCalendar::class);
            $night = $calendar->shift($user->id, $now->copy()->subDay()->startOfDay());
            $workDay = $night && $night[1]->isAfter($now->copy()->startOfDay()) && $now->lte($night[1]->copy()->addHours(2))
                ? $now->copy()->subDay() : $now->copy();
            $today = $workDay->toDateString();
            if (! DB::table('work_days')->where('user_id', $user->id)->where('work_date', $today)->update(['last_seen_at' => $now])) {
                DB::table('work_days')->insertOrIgnore([
                    'user_id' => $user->id, 'work_date' => $today, 'first_seen_at' => $now, 'last_seen_at' => $now,
                    'is_extra' => $calendar->isOffDay($user->id, $workDay),
                ]);
            }
        }

        return $next($request);
    }
}
