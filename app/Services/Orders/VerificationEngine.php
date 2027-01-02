<?php

namespace App\Services\Orders;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\User;
use App\Services\Customers\FraudCheckService;
use Illuminate\Support\Facades\DB;

/**
 * Record Verified and "skip the call" are decided ONLY here, by the
 * admin-editable verification_rules (never by staff choice). Rules run by
 * priority; all conditions of a rule must pass; the first match decides.
 * Every run stores the exact inputs and the matched rule.
 */
class VerificationEngine
{
    public const FIELDS = [
        'provider_success_rate' => 'Courier success rate (%)',
        'provider_total_parcels' => 'Courier parcel count',
        'any_provider_success_rate' => 'Best success rate of any courier (%)',
        'all_providers_success_rate' => 'Worst success rate of all couriers (%)',
        'is_new_customer' => 'New customer (true/false)',
        'own_success_rate' => 'Our delivery success rate (%)',
        'own_delivered_count' => 'Delivered orders with us',
        'own_return_count' => 'Returned orders with us',
        'imported_delivered_count' => 'Delivered orders in imported files',
        'imported_return_count' => 'Returned orders in imported files',
        'order_total' => 'Order total (৳)',
        'cod_amount' => 'COD amount (৳)',
        'advance_paid_amount' => 'Advance paid (৳, verified or pending)',
        'advance_paid_percent' => 'Advance paid (% of total)',
        'phone_valid' => 'Phone valid (true/false)',
        'address_thana_matched' => 'Address has thana (true/false)',
        'is_duplicate_within_hours' => 'Possible duplicate (true/false)',
        'customer_is_blocked' => 'Customer blocked (true/false)',
        'has_backorder_item' => 'Has pre-order item (true/false)',
    ];

    public const PROVIDER_FIELDS = ['provider_success_rate', 'provider_total_parcels'];

    public function __construct(private FraudCheckService $fraud, private OrderStateMachine $machine, private OrderService $orders) {}

    /** @return array{inputs: array, rule: ?object, outcome: string} decision without changing anything */
    /** $fresh: ask the providers again instead of using a recent saved answer (a person pressed Run checks again). */
    public function evaluate(Order $order, bool $fresh = false): array
    {
        $inputs = $this->inputs($order, $fresh);
        $rules = DB::table('verification_rules')->where('is_active', true)
            ->whereIn('applies_to_channel', ['all', $order->channel])->orderBy('priority')->orderBy('id')->get();
        $conditions = DB::table('verification_rule_conditions')->whereIn('rule_id', $rules->pluck('id'))->get()->groupBy('rule_id');

        foreach ($rules as $rule) {
            // All conditions must pass, or (match_mode any) one is enough; no conditions match every order.
            $passed = collect($conditions[$rule->id] ?? [])->map(fn ($c) => $this->compare(in_array($c->field, self::PROVIDER_FIELDS, true)
                ? ($inputs['providers'][$c->provider_id][$c->field === 'provider_success_rate' ? 'success_rate' : 'total_parcels'] ?? null)
                : ($inputs[$c->field] ?? null), $c->operator, $c->value));
            $ok = $passed->isEmpty() || (($rule->match_mode ?? 'all') === 'any' ? $passed->contains(true) : ! $passed->contains(false));
            if ($ok) {
                return ['inputs' => $inputs, 'rule' => $rule, 'outcome' => $rule->outcome];
            }
        }

        return ['inputs' => $inputs, 'rule' => null, 'outcome' => 'manual_review'];
    }

    /** Run and apply (only while the order is still New). */
    public function run(Order $order, ?User $by = null, bool $fresh = false): string
    {
        $decision = $this->evaluate($order, $fresh);
        DB::table('verification_runs')->insert([
            'order_id' => $order->id,
            'matched_rule_id' => $decision['rule']?->id,
            'outcome' => $decision['outcome'],
            'inputs_snapshot' => json_encode($decision['inputs']),
            'ran_by' => $by ? 'user' : 'system',
            'user_id' => $by?->id,
            'created_at' => now(),
        ]);
        $order->forceFill(['verification_rule_id' => $decision['rule']?->id])->save();

        $ruleName = $decision['rule']->name ?? __('no rule matched');
        // Say plainly which check did not answer, so nobody reads it as a new customer.
        $failed = ($f = $decision['inputs']['provider_failures'] ?? []) ? ' '.implode('. ', $f).'.' : '';
        $status = OrderStatus::map()[$order->status_id];
        // Not paid on the website yet: the checks are kept, but no rule moves it. A person calls first, or the money comes.
        $unpaid = $status['key'] === 'new' && $order->website_unpaid_at !== null;
        // Past New the checks only inform: say so, so "record verified" on a confirmed order is not read as a step back.
        $this->orders->note($order, 'verification', ($unpaid
            ? __('Checks: :o (:r). Not applied: the customer has not paid on the website. Call first.', ['o' => str_replace('_', ' ', $decision['outcome']), 'r' => $ruleName])
            : ($status['key'] === 'new'
            ? __('Checks: :o (:r).', ['o' => str_replace('_', ' ', $decision['outcome']), 'r' => $ruleName])
            : __('Checks: :r (order already :s, status unchanged).', ['r' => $ruleName, 's' => $status['name']]))).$failed, $by, [
                'rule_id' => $decision['rule']?->id,
            ]);

        if ($status['key'] !== 'new' || $unpaid) {
            return $decision['outcome'];
        }

        match ($decision['outcome']) {
            'record_verified' => $this->machine->transition($order, 'record_verified', null, 'rule', null, $ruleName),
            'record_verified_and_confirmed' => (function () use ($order, $ruleName) {
                $this->machine->transition($order, 'record_verified', null, 'rule', null, $ruleName);
                // Out of stock or pre-order: not confirmed by a rule, a person calls first (OrderStateMachine guards it too).
                if (! app(OrderService::class)->stockIssues($order)) {
                    $this->machine->transition($order, 'confirmed', null, 'rule', null, __('Auto-confirmed: :r', ['r' => $ruleName]));
                }
            })(),
            'hold_for_advance' => (function () use ($order, $ruleName, $decision) {
                // The rule's advance (delivery charge, a fixed amount or a percent of the total); an admin can let it go without (Ask admin).
                $amount = self::advanceFor($decision['rule'], $order);
                $order->forceFill(['advance_required' => $amount, 'advance_hold_since' => now(), 'advance_reminded_at' => null, 'next_call_at' => null])->save();
                $this->machine->transition($order, 'hold', null, 'rule',
                    DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'advance_wait')->value('id'),
                    __(':r: ৳:a in advance', ['r' => $ruleName, 'a' => number_format($amount)]));
            })(),
            default => null, // manual_review: stays New for a person to look at
        };

        return $decision['outcome'];
    }

    /** How much a Hold for advance rule asks for this order: at least ৳1, never more than the order. */
    public static function advanceFor(?object $rule, Order $order): float
    {
        $value = (float) ($rule->advance_value ?? 0);
        $amount = match ($rule->advance_type ?? 'delivery') {
            'fixed' => $value,
            'percent' => ceil((float) $order->grand_total * $value / 100),
            default => (float) $order->delivery_charge,
        };

        return max(1, min($amount, max(1, (float) $order->grand_total)));
    }

    private function inputs(Order $order, bool $fresh = false): array
    {
        $customer = Customer::find($order->customer_id);
        $checks = $customer ? $this->fraud->check($customer, $fresh) : collect();
        $providers = DB::table('fraud_check_providers')->where('is_active', true)->get()->keyBy('system_key');

        $byProvider = [];
        foreach ($checks as $key => $check) {
            $byProvider[$providers[$key]->id ?? 0] = [
                'key' => $key,
                'success_rate' => $check->success_rate === null ? null : (float) $check->success_rate,
                'total_parcels' => (int) $check->total_parcels,
                // The rest of the score, shown small on the order (cancel/return rates, fraud reports, risk level).
                'detail' => array_intersect_key((array) $check->raw_response, array_flip(['cancellation_ratio', 'return_ratio', 'volume_range', 'total_reports', 'fraud_categories', 'doubtful_reports', 'level', 'score', 'reasons'])),
            ];
        }
        $rates = collect($byProvider)->pluck('success_rate')->filter(fn ($r) => $r !== null);
        $anyHistory = collect($byProvider)->sum('total_parcels') > 0;
        $failures = $customer ? $this->fraud->failures() : [];
        $ownHistory = (int) $customer?->iqs_delivered_count > 0 || (int) $customer?->iqs_returned_count > 0;

        $advance = (float) DB::table('order_payments')->where('order_id', $order->id)->whereIn('payment_type', ['advance', 'adjustment'])
            ->whereIn('status', ['verified', 'pending_verification'])->sum('amount');
        $total = (float) $order->grand_total;

        return [
            'providers' => $byProvider,
            'any_provider_success_rate' => $rates->max(),
            'all_providers_success_rate' => $rates->min(),
            // Only what IQS saw itself decides on its own; imported files are separate conditions an admin may add.
            // Known history anywhere = not new. A provider that did not answer = unknown (null never passes a rule), never "new".
            'is_new_customer' => $anyHistory || $ownHistory ? false : ($failures ? null : true),
            'provider_failures' => $failures,
            // Delivered out of delivered + returned with IQS; no finished order yet = no data (never passes).
            'own_success_rate' => ($d = (int) $customer?->iqs_delivered_count) + ($r = (int) $customer?->iqs_returned_count) > 0 ? round($d * 100 / ($d + $r), 2) : null,
            'own_delivered_count' => (int) $customer?->iqs_delivered_count,
            'own_return_count' => (int) $customer?->iqs_returned_count,
            'imported_delivered_count' => $customer ? $customer->importedCounts()['delivered'] : 0,
            'imported_return_count' => $customer ? $customer->importedCounts()['returned'] : 0,
            'order_total' => $total,
            'cod_amount' => (float) $order->cod_amount,
            'advance_paid_amount' => $advance,
            'advance_paid_percent' => $total > 0 ? round($advance * 100 / $total, 2) : 0,
            'phone_valid' => (bool) preg_match('/^01[3-9]\d{8}$/', (string) $order->ship_phone),
            'address_thana_matched' => filled($order->ship_thana),
            'is_duplicate_within_hours' => (bool) $order->is_duplicate_flag,
            'customer_is_blocked' => $customer?->risk_level === 'blocked',
            'has_backorder_item' => DB::table('order_items as i')->join('product_variants as v', 'v.id', '=', 'i.variant_id')
                ->where('i.order_id', $order->id)->where('v.availability_status', 'backorder')->exists(),
        ];
    }

    private function compare(mixed $actual, string $op, string $expected): bool
    {
        if ($actual === null) {
            return false; // no data never satisfies a condition
        }
        if (is_bool($actual)) {
            $want = in_array(strtolower($expected), ['1', 'true', 'yes'], true);

            return match ($op) { '=' => $actual === $want, '!=' => $actual !== $want, default => false };
        }
        $a = (float) $actual;
        $b = (float) $expected;

        return match ($op) {
            '>=' => $a >= $b, '<=' => $a <= $b, '>' => $a > $b, '<' => $a < $b,
            '=' => abs($a - $b) < 0.0001, '!=' => abs($a - $b) >= 0.0001,
        };
    }
}
