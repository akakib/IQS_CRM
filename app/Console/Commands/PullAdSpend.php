<?php

namespace App\Console\Commands;

use App\Services\Marketing\AdCostService;
use App\Services\Marketing\Drivers\AdsDriver;
use App\Services\Marketing\Drivers\FakeAdsDriver;
use App\Services\Marketing\Drivers\MetaAdsDriver;
use App\Services\Marketing\MetaToken;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Pull daily ad spend, re-pulling the last few days (platforms correct them late), then re-cost FIFO. */
class PullAdSpend extends Command
{
    protected $signature = 'ads:pull-spend {--days=3}';

    protected $description = 'Pull daily ad spend for every active ad account';

    public function handle(AdCostService $costs): int
    {
        $failed = 0;
        foreach (DB::table('ad_accounts')->where('is_active', true)->get() as $account) {
            $driver = $this->driver($account);
            if (! $driver) {
                $this->line("{$account->name}: not connected, nothing pulled (type the spend on Marketing)");

                continue;
            }
            $today = now($account->timezone)->toDateString();
            $from = now($account->timezone)->subDays(max(1, (int) $this->option('days')) - 1)->toDateString();
            try {
                // A day somebody typed or imported is theirs: a pull never writes over it.
                $typed = DB::table('ad_spend_daily')->where('ad_account_id', $account->id)->whereBetween('spend_date', [$from, $today])
                    ->whereIn('source', ['manual', 'import'])->pluck('spend_date')->map(fn ($d) => substr((string) $d, 0, 10))->all();
                foreach ($driver->daily($account, $from, $today) as $date => $m) {
                    in_array($date, $typed, true) || $costs->saveSpend($account->id, $date, $m, $driver->source());
                }
                $this->line("{$account->name}: {$from} to {$today} ({$driver->source()})");
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("{$account->name}: {$e->getMessage()}");
            }
        }
        $costs->rebuild();

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Meta when its token and the account id are set. Without them nothing is pulled on the live server: made-up spend
     * there showed on the dashboard and ate the real dollar purchases (owner 2026-12-06). Google spend comes by CSV
     * import until API access is approved. Only a test, local or staging server makes numbers up.
     */
    private function driver(object $account): ?AdsDriver
    {
        $token = MetaToken::get();
        if ($account->platform === 'meta' && $token && $account->external_id) {
            return new MetaAdsDriver($token);
        }

        return app()->environment('testing', 'local', 'staging') ? new FakeAdsDriver : null;
    }
}
