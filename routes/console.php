<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

/*
| Shared hosting has no long-running workers. One cron line runs everything:
|   * * * * * cd ~/domains/iqs.top5way.com/public_html && php artisan schedule:run >> /dev/null 2>&1
*/

// Health page shows when the scheduler last ran.
Schedule::call(fn () => Cache::forever('schedule:last_run', now()->toIso8601String()))
    ->everyMinute()->name('heartbeat');

// Drain the database queue, then exit (no daemon).
Schedule::command('queue:work --stop-when-empty --max-time=50 --tries=3')
    ->everyMinute()->withoutOverlapping(5);

// Run with proc_open allowed: the production account disables it, and a scheduled child process
// does not inherit the cron's -d flag, so mysqldump could not start (same flag as the cron line).
Schedule::exec(escapeshellarg(PHP_BINARY).' -d disable_functions= '.escapeshellarg(base_path('artisan')).' backup:database')
    ->dailyAt('03:00')->name('backup:database');
Schedule::command('data:trim-raw-payloads')->dailyAt('03:40');

// Shop team end-of-day report on Telegram.
Schedule::command('telegram:shop-summary')->dailyAt('21:00');

// Delivery issues past their SLA go to managers.
Schedule::command('issues:escalate')->everyFiveMinutes();

// Webhook fallback for parcels still on the way.
Schedule::command('courier:resync')->everyThirtyMinutes()->withoutOverlapping(20);

// Payments Steadfast made to us, recorded from Steadfast itself (read only), and Steadfast's own balance for the
// Owner's "Steadfast balance" card. Every 30 minutes (owner 2026-12-08).
Schedule::command('courier:pull-payouts')->everyThirtyMinutes()->withoutOverlapping(25);

// Product changes -> website (one-way), with retry/backoff inside.
Schedule::command('channel-sync:run')->everyMinute()->withoutOverlapping(5);

// Call recordings and screenshots: server -> Google Drive (waits on the server while Drive is not connected).
Schedule::command('calls:proofs-to-drive')->everyMinute()->withoutOverlapping(10);

// Access already stops at expires_at; this only clears the expired rows.
Schedule::command('permissions:prune-expired')->hourly();

// Owner's nightly numbers on Telegram, at the time set in Settings. A cron time (not an every-minute
// filter) so a slow earlier task cannot push it past its minute. Read safely: on a fresh install the table is not there yet.
$summaryAt = rescue(fn () => (string) settings('reports.owner_summary_time'), '22:00', false);
Schedule::command('reports:owner-summary')->dailyAt(preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $summaryAt) ? $summaryAt : '22:00');

// Ad spend (last 3 days re-pulled) and FIFO dollar cost.
// Every 30 minutes, day and night (owner 2026-12-07): Meta refreshes spend every 15 minutes; 5 reads a time.
Schedule::command('ads:pull-spend')->everyThirtyMinutes()->withoutOverlapping(25);

// Dollar vendor balances due by tomorrow.
Schedule::command('vendors:due-reminders')->dailyAt('10:00');

// Stock out requests still waiting: the managers who have not said yes are reminded once a day (owner 2026-12-29).
Schedule::command('stock-out:remind')->dailyAt('10:00');

// A handover still open at night (Finish not pressed): the manager is told.
Schedule::command('handover:left-open')->dailyAt('22:00');

// Order desk: timers, auto-assign, booking retries, breaks left open, packaging digest.
Schedule::command('desk:tick')->everyMinute()->withoutOverlapping(5);
