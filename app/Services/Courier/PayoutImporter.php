<?php

namespace App\Services\Courier;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reads a courier payment statement (CSV saved from the Steadfast panel) and
 * puts on each parcel what was paid for it. Columns are found by their
 * header: a consignment id, tracking code or invoice (= our order no), the
 * collected COD and, if present, the courier's charge.
 */
class PayoutImporter
{
    /** @return array{payout_id: int, matched: int, mismatched: int, unknown: int, unknown_ids: list<string>} */
    public function import(string $path, string $fileName, string $paidOn, ?string $reference, User $by): array
    {
        $fh = fopen($path, 'r');
        $header = fgetcsv($fh) ?: [];
        $col = $this->columns($header);

        $rows = [];
        while (($row = fgetcsv($fh)) !== false) {
            $id = fn (?int $i) => $i === null ? null : trim((string) ($row[$i] ?? ''));
            $key = $id($col['cn']) ?: $id($col['tracking']) ?: $id($col['invoice']);
            if (! $key) {
                continue; // blank or total line
            }
            $rows[] = ['cn' => $id($col['cn']), 'tracking' => $id($col['tracking']), 'invoice' => $id($col['invoice']), 'key' => $key,
                'collected' => $this->money($row[$col['collected']] ?? null), 'charge' => $col['charge'] === null ? null : $this->money($row[$col['charge']] ?? null)];
        }
        fclose($fh);
        if (! $rows) {
            throw ValidationException::withMessages(['file' => __('No parcel rows were found in the file.')]);
        }

        if ($reference && DB::table('courier_payouts')->where('reference', $reference)->exists()) {
            throw ValidationException::withMessages(['file' => __('A statement with this reference was uploaded already.')]);
        }
        // The same file again (no reference typed) would count every parcel twice.
        $hash = sha1_file($path);
        if (DB::table('courier_payouts')->where('file_hash', $hash)->exists()) {
            throw ValidationException::withMessages(['file' => __('This statement file was uploaded already.')]);
        }

        return $this->record($rows, $fileName, $paidOn, $reference, $by->id, $hash);
    }

    /**
     * Puts one payment on its parcels. Also used by the Steadfast payment pull (no file, no user); that one passes
     * the payment's own totals, so the statement shows what reached the bank.
     *
     * @param  list<array{cn: ?string, tracking: ?string, invoice: ?string, key: string, collected: float, charge: ?float}>  $rows
     * @param  array{collected: float, charge: float}|null  $totals
     * @return array{payout_id: int, matched: int, mismatched: int, unknown: int, unknown_ids: list<string>}
     */
    public function record(array $rows, string $fileName, string $paidOn, ?string $reference, ?int $byId, ?string $hash, ?array $totals = null): array
    {
        return DB::transaction(function () use ($rows, $fileName, $paidOn, $reference, $byId, $hash, $totals) {
            $payoutId = DB::table('courier_payouts')->insertGetId(['paid_on' => $paidOn, 'reference' => $reference, 'file_name' => mb_substr($fileName, 0, 190), 'file_hash' => $hash,
                'uploaded_by' => $byId, 'created_at' => now(), 'updated_at' => now()]);
            $out = ['matched' => 0, 'mismatched' => 0, 'unknown' => 0, 'unknown_ids' => []];
            $sum = ['collected' => 0.0, 'charge' => 0.0];
            foreach ($rows as $r) {
                $shipment = $this->find($r);
                if (! $shipment) {
                    $out['unknown']++;
                    $out['unknown_ids'][] = $r['key'];

                    continue;
                }
                DB::table('shipments')->where('id', $shipment->id)->update(['payout_id' => $payoutId, 'payout_collected' => $r['collected'], 'payout_charge' => $r['charge'], 'updated_at' => now()]);
                abs((float) $r['collected'] - (float) $shipment->collected_amount) < 1 ? $out['matched']++ : $out['mismatched']++;
                $sum['collected'] += $r['collected'];
                $sum['charge'] += (float) $r['charge'];
            }
            $sum = $totals ?? $sum;
            DB::table('courier_payouts')->where('id', $payoutId)->update(['matched' => $out['matched'], 'mismatched' => $out['mismatched'], 'unknown' => $out['unknown'],
                'total_collected' => $sum['collected'], 'total_charge' => $sum['charge']]);

            return ['payout_id' => $payoutId] + $out;
        });
    }

    /** @return array{cn: ?int, tracking: ?int, invoice: ?int, collected: int, charge: ?int} */
    private function columns(array $header): array
    {
        $find = function (callable $test) use ($header): ?int {
            foreach ($header as $i => $h) {
                if ($test(strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))))) {
                    return $i;
                }
            }

            return null;
        };
        $col = [
            'cn' => $find(fn ($h) => str_contains($h, 'consignment') || $h === 'cid' || $h === 'cn'),
            'tracking' => $find(fn ($h) => str_contains($h, 'tracking')),
            'invoice' => $find(fn ($h) => str_contains($h, 'invoice')),
            'collected' => $find(fn ($h) => str_contains($h, 'collect') || (str_contains($h, 'cod') && ! str_contains($h, 'charge') && ! str_contains($h, 'fee'))),
            'charge' => $find(fn ($h) => str_contains($h, 'delivery') && (str_contains($h, 'charge') || str_contains($h, 'fee')))
                ?? $find(fn ($h) => (str_contains($h, 'charge') || str_contains($h, 'fee')) && ! str_contains($h, 'cod')),
        ];
        if (($col['cn'] ?? $col['tracking'] ?? $col['invoice']) === null || $col['collected'] === null) {
            throw ValidationException::withMessages(['file' => __('The file needs a consignment id (or tracking code or invoice) column and a collected amount column. Columns found: :c', ['c' => implode(', ', array_filter($header))])]);
        }

        return $col;
    }

    private function find(array $r): ?object
    {
        $q = DB::table('shipments as s')->orderByDesc('s.id');
        if ($r['cn']) {
            return (clone $q)->where('s.consignment_id', $r['cn'])->first(['s.id', 's.collected_amount']);
        }
        if ($r['tracking']) {
            return (clone $q)->where('s.tracking_code', $r['tracking'])->first(['s.id', 's.collected_amount']);
        }

        return (clone $q)->join('orders as o', 'o.id', '=', 's.order_id')->where('o.order_no', strtoupper($r['invoice']))->first(['s.id', 's.collected_amount']);
    }

    private function money(mixed $v): float
    {
        return round((float) preg_replace('/[^\d.\-]/', '', (string) $v), 2);
    }
}
