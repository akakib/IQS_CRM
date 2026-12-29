<?php

namespace App\Console\Commands;

use App\Services\Packaging\StockIssueService;
use Illuminate\Console\Command;

/** Once a day: the managers who have not said yes yet hear about the stock out requests still waiting. */
class StockOutReminders extends Command
{
    protected $signature = 'stock-out:remind';

    protected $description = 'Remind the managers about stock out requests still waiting for their yes';

    public function handle(StockIssueService $issues): int
    {
        $this->info($issues->remind().' reminder(s).');

        return self::SUCCESS;
    }
}
