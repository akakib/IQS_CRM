<?php

namespace App\Services\Catalog;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A stored product webhook (integration_inbox row): created / updated applies
 * the product as the website sent it, deleted trashes it here. The website is
 * the master for product data, so nothing is sent back. With store.pull_fields
 * set to name,pictures only those two are taken for a product already here.
 */
class WooProductIntake
{
    public function __construct(private WooApiImporter $importer, private WooNamePictureSweep $namesPictures) {}

    public function process(int $inboxId): ?string
    {
        $inbox = DB::table('integration_inbox')->where('id', $inboxId)->first();
        if (! $inbox || $inbox->status === 'processed') {
            return null;
        }
        $p = json_decode($inbox->payload, true) ?: [];

        return Cache::lock('woo:product:'.($p['id'] ?? 0), 30)->block(15, function () use ($inboxId, $inbox, $p) {
            try {
                // Name and pictures only (store.pull_fields, owner 2026-11-30): a product known here keeps its price and
                // stock, and is not removed here when the website trashes it; one not known yet still comes in whole.
                $whole = config('store.pull_fields', 'all') === 'all';
                $result = match (true) {
                    $inbox->topic === 'product.deleted' => $whole && $this->importer->removeProduct((string) $p['id']) ? 'deleted' : 'skipped',
                    ! $whole && $this->namesPictures->applyOne($p) => 'updated',
                    // A size saved on the website (its own webhook, e.g. after a price sent from here): one already here is left
                    // alone (its price and stock are not taken); a new size comes in, so an order with it is not refused.
                    ! $whole && (($p['type'] ?? '') === 'variation' || (int) ($p['parent_id'] ?? 0) > 0) => $this->importer->applyNewVariation($p),
                    default => $this->importer->applyProduct($p),
                };
                if ($inbox->topic !== 'product.deleted' && (int) ($p['parent_id'] ?? 0) === 0 && $this->importer->hideGoneSizes($p) && $result === 'skipped') {
                    $result = 'updated'; // a size the website no longer has is off here too
                }
                DB::table('integration_inbox')->where('id', $inboxId)->update(['status' => 'processed', 'error' => null, 'processed_at' => now()]);

                return $result;
            } catch (Throwable $e) {
                DB::table('integration_inbox')->where('id', $inboxId)->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 1000), 'processed_at' => now()]);

                return null;
            }
        });
    }
}
