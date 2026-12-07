<?php

namespace App\Services\Courier;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Records the payments Steadfast made to us, read from Steadfast itself (owner 2026-12-07), so nobody has to upload
 * a statement and "We will get from Steadfast" drops as soon as the money is sent. Read only at Steadfast. A payment already
 * recorded (same SFC id, by hand or here) is skipped; one still processing waits for a later run.
 */
class SteadfastPayoutPull
{
    public const PAGE_KEY = 'steadfast-payments-page';

    private const MAX_PAGES = 30;

    public function __construct(private PayoutImporter $importer) {}

    /** @return array{recorded: list<array{reference: string, paid_on: string, parcels: int, unknown: int, net: float}>, pages: int} */
    public function run(SteadfastDriver $steadfast): array
    {
        // From the newest Steadfast payment already here (a week back when there is none); older ones were settled
        // before (by hand, or with the old orders brought in on 1 Dec).
        $from = DB::table('courier_payouts')->where('reference', 'like', 'SFC-%')->max('paid_on') ?? now()->subDays(7)->toDateString();
        $known = DB::table('courier_payouts')->whereNotNull('reference')->pluck('reference')->flip();

        // Steadfast lists the oldest first, ten a page: start near the last page seen.
        $page = max(1, (int) Cache::get(self::PAGE_KEY, 1) - 1);
        $recorded = [];
        $pages = 0;
        $lastFull = $page;
        while ($pages < self::MAX_PAGES) {
            $rows = $steadfast->payments($page);
            $pages++;
            if (! $rows) {
                break;
            }
            $lastFull = $page;
            foreach ($rows as $p) {
                $id = (string) ($p['payment_id'] ?? '');
                $paidOn = substr((string) ($p['paid_at'] ?? ''), 0, 10);
                if ($id === '' || ($p['status_label'] ?? '') !== 'paid' || $paidOn === '' || $paidOn < $from || $known->has($id)) {
                    continue;
                }
                $recorded[] = $this->record($steadfast->payment($id), $paidOn);
                $known[$id] = true;
            }
            if (count($rows) < 10) {
                break;
            }
            $page++;
        }
        Cache::forever(self::PAGE_KEY, $lastFull);

        return ['recorded' => $recorded, 'pages' => $pages];
    }

    private function record(array $payment, string $paidOn): array
    {
        $rows = [];
        foreach ((array) ($payment['consignments'] ?? []) as $c) {
            $cn = trim((string) ($c['consignment_id'] ?? ''));
            $invoice = trim((string) ($c['invoice'] ?? ''));
            if ($cn === '' && $invoice === '') {
                continue;
            }
            // A returned parcel is in the payment only for its return charge; its cod_amount is what was asked, not
            // collected. Only a delivered (or partly delivered) parcel brought money.
            $brought = in_array($c['status'] ?? '', ['delivered', 'partial_delivered'], true);
            $rows[] = ['cn' => $cn ?: null, 'tracking' => null, 'invoice' => $invoice ?: null, 'key' => $cn ?: $invoice,
                'collected' => $brought ? round((float) ($c['cod_amount'] ?? 0), 2) : 0.0, 'charge' => null];
        }
        // The payment's own figures: amount is the COD in it, total what reached the bank (after delivery and COD charges).
        $amount = round((float) ($payment['amount'] ?? 0), 2);
        $net = round((float) ($payment['total'] ?? $amount), 2);
        $ref = (string) $payment['payment_id'];
        $out = $this->importer->record($rows, 'Steadfast (automatic)', $paidOn, $ref, null, sha1('steadfast-api:'.$ref),
            ['collected' => $amount, 'charge' => round($amount - $net, 2)]);

        return ['reference' => $ref, 'paid_on' => $paidOn, 'parcels' => count($rows), 'unknown' => $out['unknown'], 'net' => $net];
    }
}
