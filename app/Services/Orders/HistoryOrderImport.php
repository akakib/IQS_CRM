<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Services\Customers\CustomerStats;
use App\Support\Phone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Orders from before T5 CRM (owner 2026-12-01): a website order that matches a Steadfast parcel becomes an order here
 * with its real times: delivered, partly delivered or returned as it ended, and one still on the way as With the
 * courier with its parcel left open, so Steadfast's next word moves it the way it moves any parcel, so Order management, search and the reports
 * know the past. Nothing else moves: no person gets it, nobody is told, no stock changes, nothing is sent to the
 * website or the courier. Each one is marked Imported from previous data and its history says System.
 *
 * Read from files, so the website and the courier are asked once: page_*.json (the website's orders, oldest first)
 * and parcels.json (cn, phones, booked_at, amount, status, and what a Steadfast payment says: s, at, cod, inv).
 *
 * A finished Steadfast parcel that no website order matches comes in too, as a Messenger / WhatsApp order (channel
 * chat, number S + its CN), with what the courier knows about it.
 *
 * Matching: the same phone, the parcel booked from an hour before to ten days after the order, the same amount
 * first, then the nearest. A parcel is used once. Safe to run again: an order already here is skipped.
 */
class HistoryOrderImport
{
    public const NOTE = 'Imported from previous data';

    private const PLACEHOLDER_SKU = 'SF-IMPORT';

    private const FINAL = ['delivered' => 'delivered', 'partial_delivered' => 'partial_delivered', 'cancelled' => 'returned', 'returned' => 'returned'];

    /** @return array<string, int> what happened, counted */
    public function run(string $dir, bool $dry = false, ?int $limit = null): array
    {
        $pages = glob(rtrim($dir, '/').'/page_*.json');
        if (! $pages || ! is_file($dir.'/parcels.json')) {
            throw new RuntimeException("No page_*.json or parcels.json in {$dir}");
        }
        sort($pages);
        $parcels = json_decode(file_get_contents($dir.'/parcels.json'), true);
        $byPhone = [];
        foreach ($parcels as $i => $p) {
            $parcels[$i]['t'] = strtotime($p['booked_at']);
            foreach ($p['phones'] as $ph) {
                $byPhone[$ph][] = $i;
            }
        }
        $status = array_map('intval', DB::table('order_statuses')->pluck('id', 'system_key')->all());
        $here = DB::table('orders')->where('channel', 'web')->whereNotNull('external_ref')->pluck('external_ref')->flip()->all();
        $cnsHere = DB::table('shipments')->whereNotNull('consignment_id')->pluck('consignment_id')->flip()->all();
        $customerOf = DB::table('customer_phones')->pluck('customer_id', 'phone')->all();
        $boughtBefore = DB::table('customers')->where('delivered_count', '>', 0)->pluck('id')->flip()->all();
        $variants = DB::table('product_variants')->whereNull('deleted_at')->get(['id', 'sku', 'unit', 'weight_g'])->keyBy('sku');
        $payoutId = null;
        $out = ['read' => 0, 'already_here' => 0, 'no_parcel' => 0, 'imported' => 0, 'delivered' => 0, 'partial_delivered' => 0, 'returned' => 0, 'in_transit' => 0, 'new_customers' => 0, 'items_not_in_catalog' => 0,
            'parcel_of_an_order_here' => 0, 'chat_orders' => 0, 'chat_delivered' => 0, 'chat_partial_delivered' => 0, 'chat_returned' => 0, 'chat_in_transit' => 0];
        $touched = [];
        $cns = [];
        $now = now();

        foreach ($pages as $file) {
            foreach (json_decode(file_get_contents($file), true) as $w) {
                $out['read']++;
                if (isset($here[(string) $w['id']])) {
                    $out['already_here']++;

                    continue;
                }
                $phone = Phone::normalize($w['billing']['phone'] ?? '');
                $total = (float) $w['total'];
                $made = Carbon::parse($w['date_created']);
                $pick = null;
                foreach ($phone ? ($byPhone[$phone] ?? []) : [] as $i) {
                    $p = $parcels[$i];
                    if (! empty($p['used']) || isset($cnsHere[$p['cn']]) || $p['t'] < $made->timestamp - 3600 || $p['t'] > $made->timestamp + 10 * 86400) {
                        continue;
                    }
                    $exact = abs($p['amount'] - $total) < 1;
                    if ($pick === null || ($exact && ! $pick[1]) || ($exact === $pick[1] && $p['t'] < $parcels[$pick[0]]['t'])) {
                        $pick = [$i, $exact];
                    }
                }
                if ($pick === null) {
                    $out['no_parcel']++;

                    continue;
                }
                $p = $parcels[$pick[0]];
                // Not finished yet: it comes in as With the courier, and Steadfast's later word moves it like any parcel.
                $end = self::FINAL[$p['paid']['s'] ?? $p['status']] ?? 'in_transit';
                $parcels[$pick[0]]['used'] = true;
                $out['imported']++;
                $out[$end]++;
                if ($dry) {
                    continue;
                }
                if ($limit !== null && $out['imported'] > $limit) {
                    $out['imported']--;
                    $out[$end]--;
                    $parcels[$pick[0]]['used'] = false;
                    break 2;
                }

                $booked = Carbon::parse($p['booked_at']);
                // Steadfast's own time of the last word on the parcel (UTC in its answer); a parcel in no payment has none.
                $ended = ! empty($p['paid']['at']) ? Carbon::parse($p['paid']['at'])->setTimezone(config('app.timezone')) : $booked->copy();
                $ended = $ended->lt($booked) ? $booked->copy() : $ended;
                $cod = (float) ($p['paid']['cod'] ?? $p['amount']);
                $name = trim(($w['billing']['first_name'] ?? '').' '.($w['billing']['last_name'] ?? '')) ?: 'Customer';
                $address = trim(implode(', ', array_filter([$w['billing']['address_1'] ?? '', $w['billing']['address_2'] ?? '', $w['billing']['city'] ?? '']))) ?: ($p['address'] ?: '-');
                $meta = collect($w['meta_data'] ?? [])->pluck('value', 'key');
                $utm = array_filter([
                    'source' => $meta['_wc_order_attribution_utm_source'] ?? null, 'medium' => $meta['_wc_order_attribution_utm_medium'] ?? null,
                    'campaign' => $meta['_wc_order_attribution_utm_campaign'] ?? null, 'content' => $meta['_wc_order_attribution_utm_content'] ?? null,
                    'term' => $meta['_wc_order_attribution_utm_term'] ?? null, 'id' => $meta['_wc_order_attribution_utm_id'] ?? null,
                    'source_type' => $meta['_wc_order_attribution_source_type'] ?? null,
                ], fn ($v) => is_string($v) && $v !== '');

                DB::transaction(function () use ($w, $p, $phone, $name, $address, $utm, $made, $booked, $ended, $end, $cod, $total, $status, $variants, $now, &$customerOf, &$boughtBefore, &$payoutId, &$out, &$touched) {
                    $customerId = $customerOf[$phone] ?? null;
                    if (! $customerId) {
                        $customerId = DB::table('customers')->insertGetId(['name' => mb_substr($name, 0, 150), 'primary_phone' => $phone, 'created_at' => $made, 'updated_at' => $now]);
                        DB::table('customer_phones')->insert(['customer_id' => $customerId, 'phone' => $phone, 'is_primary' => true, 'created_at' => $made, 'updated_at' => $now]);
                        $customerOf[$phone] = $customerId;
                        $out['new_customers']++;
                    }
                    $lines = [];
                    $subtotal = 0;
                    foreach ($w['line_items'] ?? [] as $l) {
                        $v = $variants['WC-'.($l['variation_id'] ?: $l['product_id'])] ?? $variants['WC-'.$l['product_id']] ?? null;
                        if (! $v) {
                            $v = $variants[self::PLACEHOLDER_SKU] ?? $this->placeholder($variants);
                            $out['items_not_in_catalog']++;
                        }
                        $qty = max(1, (float) $l['quantity']);
                        $lineTotal = (float) $l['total'];
                        $subtotal += $lineTotal;
                        $lines[] = ['variant_id' => $v->id, 'name_snapshot' => mb_substr((string) $l['name'], 0, 255), 'sku_snapshot' => mb_substr((string) ($l['sku'] ?: $v->sku), 0, 60),
                            'unit' => $v->unit ?: 'pcs', 'qty' => $qty, 'unit_price' => round($lineTotal / $qty, 2), 'line_discount' => 0, 'line_total' => $lineTotal, 'weight_g' => (int) ($v->weight_g ?? 0)];
                    }
                    $orderId = DB::table('orders')->insertGetId([
                        'order_no' => 'W'.$w['number'], 'channel' => 'web', 'external_ref' => (string) $w['id'], 'external_status' => mb_substr((string) $w['status'], 0, 30), 'external_total' => $total,
                        'customer_id' => $customerId, 'status_id' => $status[$end],
                        'ship_name' => mb_substr($name, 0, 150), 'ship_phone' => $phone, 'ship_address' => mb_substr($address, 0, 500), 'ship_district' => mb_substr((string) ($w['billing']['state'] ?? ''), 0, 60) ?: null,
                        'subtotal' => $subtotal, 'discount_total' => (float) ($w['discount_total'] ?? 0), 'delivery_charge' => (float) ($w['shipping_total'] ?? 0), 'grand_total' => $total,
                        'cod_amount' => $cod, 'payment_status' => in_array($end, ['returned', 'in_transit'], true) ? 'unpaid' : 'cod_collected',
                        'utm' => $utm ? json_encode($utm) : null, 'ad_source' => Order::sourceFromUtm($utm ?: null, isset($boughtBefore[$customerId])),
                        'source_campaign' => isset($utm['campaign']) ? mb_substr($utm['campaign'], 0, 150) : null, 'ad_code' => isset($utm['content']) ? mb_substr($utm['content'], 0, 100) : null,
                        'customer_note' => mb_substr((string) ($w['customer_note'] ?? ''), 0, 500) ?: null,
                        'verified_at' => $made, 'confirmed_at' => $made, 'return_received_at' => in_array($end, ['returned', 'partial_delivered'], true) ? $ended : null,
                        'imported_at' => $now, 'created_at' => $made, 'updated_at' => $ended,
                    ]);
                    foreach ($lines as &$line) {
                        $line['order_id'] = $orderId;
                    }
                    DB::table('order_items')->insert($lines);
                    $open = $end === 'in_transit';
                    $collected = $end === 'returned' || $open ? 0 : $cod;
                    $payoutId = $open ? $payoutId : ($payoutId ?? $this->payout($now));
                    $shipmentId = DB::table('shipments')->insertGetId([
                        'order_id' => $orderId, 'courier' => 'steadfast', 'consignment_id' => $p['cn'], 'cod_amount' => $cod,
                        'courier_status' => $open ? 'pending' : ($end === 'returned' ? 'cancelled' : $end), 'collected_amount' => $collected, 'payout_id' => $open ? null : $payoutId, 'payout_collected' => $open ? null : $collected,
                        'booked_at' => $booked, 'final_at' => $open ? null : $ended, 'is_active' => true,
                        'raw_booking' => json_encode(['source' => self::NOTE, 'invoice' => $p['paid']['inv'] ?? null, 'payment' => $p['paid']['pay'] ?? null]), 'created_at' => $booked, 'updated_at' => $ended,
                    ]);
                    DB::table('orders')->where('id', $orderId)->update(['active_shipment_id' => $shipmentId]);
                    // Its history, by System, at the real times: came in, confirmed, given to the courier, how it ended.
                    $steps = [[null, 'new', $made], ['new', 'confirmed', $made], ['confirmed', 'handed_over', $booked], ['handed_over', $end, $ended]];
                    DB::table('order_events')->insert(array_map(fn ($s) => ['order_id' => $orderId, 'from_status_id' => $s[0] ? $status[$s[0]] : null, 'to_status_id' => $status[$s[1]],
                        'source' => 'system', 'user_id' => null, 'created_at' => $s[2]], $steps));
                    if (! in_array($end, ['returned', 'in_transit'], true)) {
                        $boughtBefore[$customerId] = true;
                    }
                    $touched[$customerId] = true;
                });
                $cns[] = $p['cn'];
            }
        }

        // Steadfast carried it and the website never had it: a Messenger or WhatsApp order (owner 2026-12-01), with what
        // the courier knows: who, where, how much, what it said was inside, and how it ended. Made when it was booked.
        // A parcel of an order that was made here (booked from the website in the first days of T5 CRM) is that order's,
        // not a new one: the same phone, booked from an hour before to ten days after the order.
        $live = [];
        foreach (DB::table('orders')->whereNull('imported_at')->get(['ship_phone', 'created_at']) as $o) {
            $live[$o->ship_phone][] = strtotime($o->created_at);
        }
        foreach ($parcels as $p) {
            $end = self::FINAL[$p['paid']['s'] ?? $p['status']] ?? 'in_transit';
            $phone = Phone::normalize($p['phones'][0] ?? ($p['paid']['phone'] ?? ''));
            if (! empty($p['used']) || isset($cnsHere[$p['cn']]) || ! $phone) {
                continue;
            }
            foreach ($p['phones'] as $ph) {
                foreach ($live[$ph] ?? [] as $t) {
                    if ($p['t'] >= $t - 3600 && $p['t'] <= $t + 10 * 86400) {
                        $out['parcel_of_an_order_here']++;

                        continue 3;
                    }
                }
            }
            if ($limit !== null && $out['imported'] + $out['chat_orders'] >= $limit) {
                break;
            }
            $out['chat_orders']++;
            $out['chat_'.$end]++;
            if ($dry) {
                continue;
            }
            $booked = Carbon::parse($p['booked_at']);
            $ended = ! empty($p['paid']['at']) ? Carbon::parse($p['paid']['at'])->setTimezone(config('app.timezone')) : $booked->copy();
            $ended = $ended->lt($booked) ? $booked->copy() : $ended;
            $cod = (float) ($p['paid']['cod'] ?? $p['amount']);
            $name = trim((string) ($p['paid']['name'] ?? $p['name'] ?? '')) ?: 'Customer';
            DB::transaction(function () use ($p, $phone, $name, $booked, $ended, $end, $cod, $status, $variants, $now, &$customerOf, &$payoutId, &$out, &$touched) {
                $customerId = $customerOf[$phone] ?? null;
                if (! $customerId) {
                    $customerId = DB::table('customers')->insertGetId(['name' => mb_substr($name, 0, 150), 'primary_phone' => $phone, 'created_at' => $booked, 'updated_at' => $now]);
                    DB::table('customer_phones')->insert(['customer_id' => $customerId, 'phone' => $phone, 'is_primary' => true, 'created_at' => $booked, 'updated_at' => $now]);
                    $customerOf[$phone] = $customerId;
                    $out['new_customers']++;
                }
                $v = $variants[self::PLACEHOLDER_SKU] ?? $this->placeholder($variants);
                $orderId = DB::table('orders')->insertGetId([
                    'order_no' => 'S'.$p['cn'], 'channel' => 'chat', 'customer_id' => $customerId, 'status_id' => $status[$end],
                    'ship_name' => mb_substr($name, 0, 150), 'ship_phone' => $phone, 'ship_address' => mb_substr((string) ($p['address'] ?: '-'), 0, 500),
                    'subtotal' => $p['amount'], 'grand_total' => $p['amount'], 'cod_amount' => $cod, 'payment_status' => in_array($end, ['returned', 'in_transit'], true) ? 'unpaid' : 'cod_collected',
                    'verified_at' => $booked, 'confirmed_at' => $booked, 'return_received_at' => in_array($end, ['returned', 'partial_delivered'], true) ? $ended : null,
                    'imported_at' => $now, 'created_at' => $booked, 'updated_at' => $ended,
                ]);
                DB::table('order_items')->insert(['order_id' => $orderId, 'variant_id' => $v->id, 'name_snapshot' => mb_substr(trim((string) ($p['paid']['items'] ?? '')) ?: 'Items not recorded', 0, 255),
                    'sku_snapshot' => $v->sku, 'unit' => 'pcs', 'qty' => 1, 'unit_price' => $p['amount'], 'line_discount' => 0, 'line_total' => $p['amount'], 'weight_g' => 0]);
                $open = $end === 'in_transit';
                $collected = $end === 'returned' || $open ? 0 : $cod;
                $payoutId = $open ? $payoutId : ($payoutId ?? $this->payout($now));
                $shipmentId = DB::table('shipments')->insertGetId([
                    'order_id' => $orderId, 'courier' => 'steadfast', 'consignment_id' => $p['cn'], 'cod_amount' => $cod,
                    'courier_status' => $open ? 'pending' : ($end === 'returned' ? 'cancelled' : $end), 'collected_amount' => $collected, 'payout_id' => $open ? null : $payoutId, 'payout_collected' => $open ? null : $collected,
                    'booked_at' => $booked, 'final_at' => $open ? null : $ended, 'is_active' => true,
                    'raw_booking' => json_encode(['source' => self::NOTE, 'invoice' => $p['paid']['inv'] ?? null, 'payment' => $p['paid']['pay'] ?? null]), 'created_at' => $booked, 'updated_at' => $ended,
                ]);
                DB::table('orders')->where('id', $orderId)->update(['active_shipment_id' => $shipmentId]);
                $steps = [[null, 'new', $booked], ['new', 'confirmed', $booked], ['confirmed', 'handed_over', $booked], ['handed_over', $end, $ended]];
                DB::table('order_events')->insert(array_map(fn ($s) => ['order_id' => $orderId, 'from_status_id' => $s[0] ? $status[$s[0]] : null, 'to_status_id' => $status[$s[1]],
                    'source' => 'system', 'user_id' => null, 'created_at' => $s[2]], $steps));
                $touched[$customerId] = true;
            });
            $cns[] = $p['cn'];
        }

        if (! $dry && $cns) {
            // The same parcel was in the customer's history from the courier's file: the order now says it, once.
            foreach (array_chunk($cns, 500) as $chunk) {
                DB::table('customer_past_orders')->whereIn('cn', $chunk)->delete();
            }
            if ($payoutId) {
                $sum = DB::table('shipments')->where('payout_id', $payoutId)->selectRaw('COUNT(*) as n, COALESCE(SUM(payout_collected), 0) as c')->first();
                DB::table('courier_payouts')->where('id', $payoutId)->update(['matched' => $sum->n, 'total_collected' => $sum->c, 'updated_at' => $now]);
            }
            foreach (array_chunk(array_keys($touched), 500) as $chunk) {
                CustomerStats::refresh($chunk);
            }
        }

        return $out;
    }

    /** The one payout that says: paid before T5 CRM (so what the courier owes is not counted twice). */
    private function payout(Carbon $now): int
    {
        return (int) (DB::table('courier_payouts')->where('reference', 'PRE-CRM')->value('id')
            ?? DB::table('courier_payouts')->insertGetId(['courier' => 'steadfast', 'paid_on' => $now->toDateString(), 'reference' => 'PRE-CRM', 'file_name' => self::NOTE, 'created_at' => $now, 'updated_at' => $now]));
    }

    /** The one stand-in item for a product the catalog no longer has (the line keeps the product's own name). */
    private function placeholder(\Illuminate\Support\Collection $variants): object
    {
        $productId = DB::table('products')->insertGetId(['name' => 'Imported item (not in the catalog)', 'slug' => 'imported-item-'.uniqid(), 'status' => 'archived', 'created_at' => now(), 'updated_at' => now()]);
        $id = DB::table('product_variants')->insertGetId(['product_id' => $productId, 'sku' => self::PLACEHOLDER_SKU, 'name' => 'Default', 'unit' => 'pcs', 'is_active' => false, 'created_at' => now(), 'updated_at' => now()]);
        $v = (object) ['id' => $id, 'sku' => self::PLACEHOLDER_SKU, 'unit' => 'pcs', 'weight_g' => null];
        $variants[self::PLACEHOLDER_SKU] = $v;

        return $v;
    }
}
