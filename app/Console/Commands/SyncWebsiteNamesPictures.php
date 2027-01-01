<?php

namespace App\Console\Commands;

use App\Services\Catalog\WooNamePictureSweep;
use Illuminate\Console\Command;

class SyncWebsiteNamesPictures extends Command
{
    protected $signature = 'website:names-pictures {--all : every product, not only those changed lately} {--hours=2} {--dry : count only, change nothing}';

    protected $description = 'Take product names and pictures changed on the website (never price or stock), and finish products that came in as unfinished drafts, and keep every category the website shows a product in';

    public function handle(WooNamePictureSweep $sweep): int
    {
        $r = $sweep->sync($this->option('all') ? null : max(1, (int) $this->option('hours')), (bool) $this->option('dry'));
        foreach (array_slice($sweep->renames, 0, 40) as $line) {
            $this->line($line);
        }
        $this->info($r['error'] ? 'Error: '.$r['error'] : ($r['busy'] ? 'Already running.' : "Checked {$r['checked']}, renamed {$r['renamed']}, pictures {$r['pictures']}, finished {$r['finished']}, categories {$r['categories']}."));

        return $r['error'] ? self::FAILURE : self::SUCCESS;
    }
}
