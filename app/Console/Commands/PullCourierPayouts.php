<?php

namespace App\Console\Commands;

use App\Services\Courier\CourierManager;
use App\Services\Courier\SteadfastDriver;
use App\Services\Courier\SteadfastPayoutPull;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Records the payments Steadfast made to us (read from Steadfast), so the COD page and dashboard stay true, and keeps
 * Steadfast's own balance for the Owner's dashboard (owner 2026-12-08: our own sum cannot know Steadfast's COD charge
 * or parcels booked outside the CRM, so the card shows what Steadfast itself says it will pay).
 */
class PullCourierPayouts extends Command
{
    protected $signature = 'courier:pull-payouts';

    public const BALANCE_KEY = 'steadfast:balance';

    protected $description = 'Record new Steadfast payments (read only at Steadfast)';

    public function handle(CourierManager $courier, SteadfastPayoutPull $pull): int
    {
        $driver = $courier->driver();
        if (! $driver instanceof SteadfastDriver) {
            $this->info('Not on the real Steadfast here: nothing to pull.');

            return self::SUCCESS;
        }
        // The balance first, on its own: a failed payments read must not leave the dashboard on an old balance.
        // A failed balance read keeps the last one, which the card shows with its time.
        try {
            Cache::forever(self::BALANCE_KEY, ['amount' => $driver->balance(), 'at' => now()->toIso8601String()]);
        } catch (\Throwable $e) {
            Log::warning('Steadfast balance not read: '.$e->getMessage());
            $this->error($e->getMessage());
        }
        try {
            $out = $pull->run($driver);
        } catch (\Throwable $e) {
            Log::warning('Steadfast payments not pulled: '.$e->getMessage());
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        foreach ($out['recorded'] as $r) {
            $this->line("{$r['reference']} {$r['paid_on']}: {$r['parcels']} parcels ({$r['unknown']} not in the CRM), net {$r['net']}");
        }
        $this->info(count($out['recorded']).' payment(s) recorded, '.$out['pages'].' page(s) read.');

        return self::SUCCESS;
    }
}
