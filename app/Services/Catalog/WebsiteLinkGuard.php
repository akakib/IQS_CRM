<?php

namespace App\Services\Catalog;

use App\Services\Catalog\Store\WooApi;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A variant linked to a website product or variation may not be deleted here while it is still on the website
 * (owner 2026-12-06): a website order for it would no longer reach IQS (website order #48288 was lost this way).
 * The website is asked, one call per linked variant, only when someone deletes; a link whose product or variation
 * the website no longer has may go. No website keys or no answer: kept, and the reason is said in words.
 */
class WebsiteLinkGuard
{
    public function __construct(private WooApi $api) {}

    /**
     * Variant id => website label, for the variants linked to the website (the product page's badge).
     *
     * @param  iterable<int>  $variantIds
     * @return array<int, string>
     */
    public static function labels(iterable $variantIds): array
    {
        $ids = collect($variantIds)->filter()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return DB::table('channel_product_links')->where('channel', 'woocommerce')->whereIn('variant_id', $ids)
            ->get(['variant_id', 'external_product_id', 'external_variant_id'])
            ->mapWithKeys(fn ($l) => [(int) $l->variant_id => self::label($l)])->all();
    }

    /**
     * Why each of these variants may not be deleted (empty: all may go).
     *
     * @param  iterable<int>  $variantIds
     * @return list<string>
     */
    public function blockers(iterable $variantIds): array
    {
        $ids = collect($variantIds)->filter()->values();
        if ($ids->isEmpty()) {
            return [];
        }
        $links = DB::table('channel_product_links as l')->join('product_variants as v', 'v.id', '=', 'l.variant_id')
            ->where('l.channel', 'woocommerce')->whereIn('l.variant_id', $ids)
            ->get(['l.variant_id', 'l.external_product_id', 'l.external_variant_id', 'v.name']);

        $reasons = [];
        foreach ($links as $l) {
            $live = $this->live($l);
            if ($live === false) {
                continue; // gone from the website: nothing to break
            }
            $reasons[] = $live === true
                ? __(':v is on the website (:w). Make it inactive or out of stock instead; delete it only after it is removed from the website.', ['v' => $l->name, 'w' => self::label($l)])
                : __(':v is linked to the website (:w) and the website could not be checked (:m). Not deleted.', ['v' => $l->name, 'w' => self::label($l), 'm' => $live]);
        }

        return $reasons;
    }

    /** true: on the website; false: gone from it; string: could not tell, and why. */
    private function live(object $link): bool|string
    {
        if (! $this->api->configured()) {
            return __('no website keys');
        }
        $variation = (string) $link->external_variant_id;
        $path = 'products/'.$link->external_product_id.($variation !== '' && $variation !== '0' ? '/variations/'.$variation : '');
        try {
            $status = strtolower((string) ($this->api->get($path)->json('status') ?? ''));

            return $status !== 'trash';
        } catch (Throwable $e) {
            // The website answers 404 (or 400 for a variation of another product) when it no longer has it.
            if (preg_match('/HTTP (404|400)\b/', $e->getMessage())) {
                return false;
            }

            return mb_substr($e->getMessage(), 0, 80);
        }
    }

    private static function label(object $link): string
    {
        $variation = (string) $link->external_variant_id;

        return $variation !== '' && $variation !== '0' ? __('variation #:id', ['id' => $variation]) : __('product #:id', ['id' => $link->external_product_id]);
    }
}
