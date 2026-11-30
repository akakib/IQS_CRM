<?php

namespace App\Console\Commands;

use App\Services\Orders\HistoryOrderImport;
use Illuminate\Console\Command;

/** Orders from before T5 CRM, from files read once from the website and Steadfast. See HistoryOrderImport. */
class ImportHistoryOrders extends Command
{
    protected $signature = 'orders:import-history {dir : folder with page_*.json and parcels.json} {--dry : count only, change nothing} {--limit= : stop after this many orders}';

    protected $description = 'Bring in website orders from before T5 CRM that match a finished Steadfast parcel';

    public function handle(HistoryOrderImport $import): int
    {
        $r = $import->run($this->argument('dir'), (bool) $this->option('dry'), $this->option('limit') !== null ? (int) $this->option('limit') : null);
        foreach ($r as $k => $n) {
            $this->line(str_pad($k, 22).$n);
        }

        return self::SUCCESS;
    }
}
