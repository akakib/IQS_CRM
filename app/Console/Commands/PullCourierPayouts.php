<?php

namespace App\Console\Commands;

use App\Services\Courier\CourierManager;
use App\Services\Courier\SteadfastDriver;
use App\Services\Courier\SteadfastPayoutPull;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/** Records the payments Steadfast made to us (read from Steadfast), so the COD page and dashboard stay true. */
class PullCourierPayouts extends Command
{
    protected $signature = 'courier:pull-payouts';

    protected $description = 'Record new Steadfast payments (read only at Steadfast)';

    public function handle(CourierManager $courier, SteadfastPayoutPull $pull): int
    {
        $driver = $courier->driver();
        if (! $driver instanceof SteadfastDriver) {
            $this->info('Not on the real Steadfast here: nothing to pull.');

            return self::SUCCESS;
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
