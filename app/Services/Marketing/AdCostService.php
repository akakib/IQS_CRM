<?php

namespace App\Services\Marketing;

use App\Http\Controllers\UsdLotController;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Reports\SalesReport;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * USD lots, vendor dues and the FIFO cost of ad spend.
 *
 * FIFO is rebuilt in full whenever a lot or a day's spend changes: one row
 * per account per day keeps that cheap (hundreds of rows a year), and a full
 * rebuild can never drift the way patching earlier days could.
 */
class AdCostService
{
    public function __construct(private ActivityLogger $logger) {}

    public function addLot(array $d, User $by): int
    {
        return DB::transaction(function () use ($d, $by) {
            $bdt = round((float) $d['usd'] * (float) $d['rate'], 2);
            $paid = min($bdt, (float) ($d['paid_bdt'] ?? 0));
            // Money already with the vendor (paid first, owner 2026-12-02) pays for these dollars before anything is owed:
            // a due date is asked only for the part neither that advance nor the money paid now covers.
            $advance = (float) ($this->vendorBalances()->firstWhere('id', (int) $d['vendor_id'])?->advance ?? 0);
            // The pay-by date is optional (owner 2026-12-03): without one the purchase is simply owed, with no reminder.
            $owedAfter = round($bdt - $paid - $advance, 2);
            $id = DB::table('usd_lots')->insertGetId([
                'vendor_id' => $d['vendor_id'], 'purpose_id' => $d['purpose_id'] ?? null, 'purchased_on' => $d['purchased_on'], 'usd' => $d['usd'], 'rate' => $d['rate'],
                'bdt_total' => $bdt, 'usd_remaining' => $d['usd'], 'due_date' => $owedAfter > 0 ? ($d['due_date'] ?? null) : null,
                'note' => $d['note'] ?? null, 'created_by' => $by->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($paid > 0) {
                $this->pay((int) $d['vendor_id'], ['amount_bdt' => $paid, 'paid_on' => $d['purchased_on'], 'lot_id' => $id,
                    'payment_method_id' => $d['payment_method_id'] ?? null, 'vendor_account_id' => $d['vendor_account_id'] ?? null, 'transaction_ref' => $d['transaction_ref'] ?? null], $by);
            }
            $this->logger->log('usd_lot.created', ['usd_lot', $id], null, $d + ['bdt_total' => $bdt]);
            $this->rebuild();

            return $id;
        });
    }

    public function pay(int $vendorId, array $d, User $by): void
    {
        $id = DB::table('vendor_payments')->insertGetId([
            'vendor_id' => $vendorId, 'lot_id' => $d['lot_id'] ?? null, 'amount_bdt' => $d['amount_bdt'], 'paid_on' => $d['paid_on'],
            'payment_method_id' => $d['payment_method_id'] ?? null, 'vendor_account_id' => $d['vendor_account_id'] ?? null, 'transaction_ref' => $d['transaction_ref'] ?? null,
            'note' => $d['note'] ?? null, 'created_by' => $by->id, 'created_at' => now(),
        ]);
        $this->logger->log('vendor_payment.created', ['vendor_payment', $id], null, $d + ['vendor_id' => $vendorId]);
    }

    /**
     * A dollar purchase corrected (owner 2026-12-02): the date, dollars, rate, due date or note, with the reason. Never fewer
     * dollars than ads already used from it. The log keeps what each changed field was and became; ad cost is worked out again.
     */
    public function updateLot(int $id, array $d, string $reason): void
    {
        DB::transaction(function () use ($id, $d, $reason) {
            $lot = DB::table('usd_lots')->where('id', $id)->lockForUpdate()->first() ?? abort(404);
            $used = $this->adUsed($id);
            if ((float) $d['usd'] < $used - 0.004) {
                throw ValidationException::withMessages(['usd' => __('Ads already used $:u of this purchase: it cannot be less than that.', ['u' => number_format($used, 2)])]);
            }
            $new = ['purchased_on' => $d['purchased_on'], 'usd' => round((float) $d['usd'], 2), 'rate' => round((float) $d['rate'], 4),
                'bdt_total' => round((float) $d['usd'] * (float) $d['rate'], 2), 'due_date' => $d['due_date'] ?? null, 'note' => $d['note'] ?? null];
            // What the dollars are for can be corrected too (owner 2026-12-03), but not once ads were paid from them.
            if (array_key_exists('purpose_id', $d)) {
                $new['purpose_id'] = $d['purpose_id'] ? (int) $d['purpose_id'] : null;
                if ($used > 0.004 && (int) $lot->purpose_id !== (int) $new['purpose_id'] && $lot->purpose_id) {
                    throw ValidationException::withMessages(['purpose_id' => __('Ads already used $:u of this purchase, so what it is for cannot change.', ['u' => number_format($used, 2)])]);
                }
            }
            [$before, $after] = $this->changed((array) $lot, $new);
            if ($after === []) {
                return;
            }
            DB::table('usd_lots')->where('id', $id)->update($new + ['updated_at' => now()]);
            $this->logger->log('usd_lot.updated', ['usd_lot', $id], $before, $after + ['reason' => $reason]);
            $this->rebuild();
        });
    }

    /** A payment (or money paid back) corrected: amount, date, how, which account, ref or note, with the reason. Its direction stays. */
    public function updatePayment(int $id, array $d, string $reason): void
    {
        DB::transaction(function () use ($id, $d, $reason) {
            $p = DB::table('vendor_payments')->where('id', $id)->lockForUpdate()->first() ?? abort(404);
            $amount = abs((float) $d['amount_bdt']) * ((float) $p->amount_bdt < 0 ? -1 : 1);
            $new = ['amount_bdt' => round($amount, 2), 'paid_on' => $d['paid_on'], 'payment_method_id' => $d['payment_method_id'] ?? null,
                'vendor_account_id' => $d['vendor_account_id'] ?? null, 'transaction_ref' => $d['transaction_ref'] ?? null, 'note' => $d['note'] ?? null];
            [$before, $after] = $this->changed((array) $p, $new);
            if ($after === []) {
                return;
            }
            DB::table('vendor_payments')->where('id', $id)->update($new);
            $this->logger->log('vendor_payment.updated', ['vendor_payment', $id], $before, $after + ['reason' => $reason]);
        });
    }

    /** Only the fields that really changed: [before, after]. Numbers and dates are compared by value, not by how they are written. */
    private function changed(array $old, array $new): array
    {
        $before = $after = [];
        foreach ($new as $k => $v) {
            $o = $old[$k] ?? null;
            $same = is_numeric($o) && is_numeric($v) ? abs((float) $o - (float) $v) < 0.00005 : (string) ($o ?? '') === (string) ($v ?? '');
            if (! $same) {
                $before[$k] = $o;
                $after[$k] = $v;
            }
        }

        return [$before, $after];
    }

    /**
     * Delete = move to Deleted (owner 2026-12-02): the whole row is kept in ad_dollar_trash and leaves the live table, so
     * no sum counts it. A purchase can go only while none of its dollars paid for ads.
     */
    public function trash(string $kind, int $id, User $by): void
    {
        DB::transaction(function () use ($kind, $id, $by) {
            $table = $kind === 'lot' ? 'usd_lots' : 'vendor_payments';
            $row = DB::table($table)->where('id', $id)->lockForUpdate()->first() ?? abort(404);
            if ($kind === 'lot' && $this->adUsed($id) > 0.004) {
                throw ValidationException::withMessages(['lot' => __('Some dollars of this purchase already paid for ads, so it cannot be deleted.')]);
            }
            DB::table('ad_dollar_trash')->insert(['kind' => $kind, 'original_id' => $id, 'vendor_id' => $row->vendor_id, 'data' => json_encode((array) $row), 'deleted_by' => $by->id, 'deleted_at' => now()]);
            DB::table($table)->where('id', $id)->delete();
            $this->logger->log(($kind === 'lot' ? 'usd_lot' : 'vendor_payment').'.deleted', [$kind === 'lot' ? 'usd_lot' : 'vendor_payment', $id], (array) $row, null);
            if ($kind === 'lot') {
                $this->rebuild();
            }
        });
    }

    /** Dollars of one purchase that ads already used. (What is left says nothing here: dollars bought for another purpose are spent at once.) */
    public function adUsed(int $lotId): float
    {
        return round((float) DB::table('usd_lot_allocations')->where('lot_id', $lotId)->sum('usd'), 2);
    }

    /** Put a deleted entry back as it was (same number, so its history stays with it). */
    public function restore(int $trashId): void
    {
        DB::transaction(function () use ($trashId) {
            $t = DB::table('ad_dollar_trash')->where('id', $trashId)->lockForUpdate()->first() ?? abort(404);
            $table = $t->kind === 'lot' ? 'usd_lots' : 'vendor_payments';
            $row = json_decode($t->data, true);
            if (DB::table($table)->where('id', $row['id'])->exists()) {
                throw ValidationException::withMessages(['trash' => __('This entry is already back.')]);
            }
            // What it pointed to may be gone since: a payment's purchase or account then stays empty.
            if ($t->kind === 'payment') {
                $row['lot_id'] = $row['lot_id'] && DB::table('usd_lots')->where('id', $row['lot_id'])->exists() ? $row['lot_id'] : null;
                $row['vendor_account_id'] = ($row['vendor_account_id'] ?? null) && DB::table('ad_vendor_accounts')->where('id', $row['vendor_account_id'])->exists() ? $row['vendor_account_id'] : null;
            } else {
                $row['usd_remaining'] = $row['usd'];
            }
            DB::table($table)->insert($row);
            DB::table('ad_dollar_trash')->where('id', $trashId)->delete();
            $this->logger->log(($t->kind === 'lot' ? 'usd_lot' : 'vendor_payment').'.restored', [$t->kind === 'lot' ? 'usd_lot' : 'vendor_payment', $row['id']], null, $row);
            if ($t->kind === 'lot') {
                $this->rebuild();
            }
        });
    }

    /** Delete for good, one entry or everything in Deleted (the owner only; the log still says what it was). @return int entries removed */
    public function purge(?int $trashId = null): int
    {
        $rows = DB::table('ad_dollar_trash')->when($trashId, fn ($q) => $q->where('id', $trashId))->get();
        foreach ($rows as $t) {
            $this->logger->log(($t->kind === 'lot' ? 'usd_lot' : 'vendor_payment').'.purged', [$t->kind === 'lot' ? 'usd_lot' : 'vendor_payment', $t->original_id], json_decode($t->data, true), null);
        }
        DB::table('ad_dollar_trash')->whereIn('id', $rows->pluck('id'))->delete();

        return $rows->count();
    }

    /**
     * Vendors with what we stand at: opening + bought - paid. Plus = we owe them (due),
     * minus = they hold our advance. The next due date is the first lot payments have
     * not covered yet (payments go to the opening balance first, then lots oldest first).
     *
     * @return Collection<int, object>
     */
    public function vendorBalances(): Collection
    {
        $lots = DB::table('usd_lots')->orderBy('purchased_on')->orderBy('id')->get(['vendor_id', 'bdt_total', 'due_date', 'purchased_on'])->groupBy('vendor_id');
        $paid = DB::table('vendor_payments')->groupBy('vendor_id')->selectRaw('vendor_id, SUM(amount_bdt) as t')->pluck('t', 'vendor_id');

        return DB::table('ad_vendors')->orderBy('name')->get()->map(function ($v) use ($lots, $paid) {
            $mine = $lots->get($v->id, collect());
            $v->opening = (float) $v->opening_balance;
            $v->bought = (float) $mine->sum('bdt_total');
            $v->paid = (float) ($paid[$v->id] ?? 0);
            $balance = round($v->opening + $v->bought - $v->paid, 2);
            $v->due = max(0.0, $balance);
            $v->advance = max(0.0, -$balance);
            $v->next_due = null;
            if ($v->due > 0) {
                $left = $v->paid - $v->opening; // payments (and an opening advance) cover the opening debt first, then lots
                foreach ($mine as $lot) {
                    $left -= (float) $lot->bdt_total;
                    if ($left < -0.005) {
                        $v->next_due = $lot->due_date; // no date set: owed, but no reminder and nothing overdue
                        break;
                    }
                }
            }

            return $v;
        });
    }

    /**
     * How much of each dollar purchase is paid (owner 2026-12-02): per vendor, money paid (and an opening advance) covers
     * an opening debt first, then purchases oldest first. lot id => [paid, status: paid | part | due].
     *
     * @return array<int, array{paid: float, status: string}>
     */
    public function lotStatuses(): array
    {
        $paid = DB::table('vendor_payments')->groupBy('vendor_id')->selectRaw('vendor_id, SUM(amount_bdt) as t')->pluck('t', 'vendor_id');
        $opening = DB::table('ad_vendors')->pluck('opening_balance', 'id');
        $out = [];
        foreach (DB::table('usd_lots')->orderBy('purchased_on')->orderBy('id')->get(['id', 'vendor_id', 'bdt_total'])->groupBy('vendor_id') as $vid => $lots) {
            $credit = (float) ($paid[$vid] ?? 0) - (float) ($opening[$vid] ?? 0);
            foreach ($lots as $l) {
                $cover = round(max(0.0, min((float) $l->bdt_total, $credit)), 2);
                $credit -= (float) $l->bdt_total;
                $out[$l->id] = ['paid' => $cover, 'status' => $cover >= (float) $l->bdt_total - 0.005 ? 'paid' : ($cover > 0 ? 'part' : 'due')];
            }
        }

        return $out;
    }

    /**
     * One vendor's ledger, oldest first: opening, each lot (we owe more), each payment
     * (we owe less), with the running balance. Plus = we owe them, minus = advance.
     *
     * @return Collection<int, array{date: string, kind: string, usd: ?float, rate: ?float, amount: float, ref: ?string, note: ?string, balance: float}>
     */
    public function ledger(int $vendorId): Collection
    {
        $v = DB::table('ad_vendors')->find($vendorId);
        $rows = collect();
        if ((float) $v->opening_balance != 0) {
            $rows->push(['date' => $v->opening_on ?? substr((string) $v->created_at, 0, 10), 'order' => 0, 'kind' => 'opening', 'usd' => null, 'rate' => null,
                'amount' => (float) $v->opening_balance, 'ref' => null, 'note' => null, 'id' => null]);
        }
        foreach (DB::table('usd_lots')->where('vendor_id', $vendorId)->get() as $l) {
            $rows->push(['date' => $l->purchased_on, 'order' => 1, 'kind' => 'lot', 'usd' => (float) $l->usd, 'rate' => (float) $l->rate,
                'amount' => (float) $l->bdt_total, 'ref' => null, 'note' => $l->note, 'id' => $l->id]);
        }
        foreach (DB::table('vendor_payments as p')->leftJoin('payment_methods as m', 'm.id', '=', 'p.payment_method_id')->leftJoin('ad_vendor_accounts as a', 'a.id', '=', 'p.vendor_account_id')
            ->where('p.vendor_id', $vendorId)->get(['p.*', 'm.name as method', 'a.kind', 'a.account_no', 'a.bank_name', 'a.branch_name', 'a.holder_name']) as $p) {
            // Paid to which of their accounts (owner 2026-12-02), in the ledger's ref.
            $to = $p->account_no ? __('to :a', ['a' => UsdLotController::accountLabel($p)]) : '';
            $rows->push(['date' => $p->paid_on, 'order' => 2, 'kind' => (float) $p->amount_bdt < 0 ? 'received' : 'payment', 'usd' => null, 'rate' => null,
                'amount' => -(float) $p->amount_bdt, 'ref' => trim(collect([trim(($p->method ?? '').' '.($p->transaction_ref ?? '')), $to])->filter()->join(' · ')) ?: null, 'note' => $p->note, 'id' => $p->id]);
        }
        $balance = 0.0;

        return $rows->sortBy([['date', 'asc'], ['order', 'asc'], ['id', 'asc']])->values()->map(function ($r) use (&$balance) {
            $balance = round($balance + $r['amount'], 2);

            return $r + ['balance' => $balance];
        });
    }

    /** Save one account-day (re-pulls overwrite it). */
    public function saveSpend(int $accountId, string $date, array $m, string $source): void
    {
        DB::table('ad_spend_daily')->updateOrInsert(['ad_account_id' => $accountId, 'spend_date' => $date], [
            'spend_usd' => round((float) ($m['spend_usd'] ?? 0), 2),
            'impressions' => (int) ($m['impressions'] ?? 0), 'clicks' => (int) ($m['clicks'] ?? 0),
            'messages' => (int) ($m['messages'] ?? 0), 'purchases' => (int) ($m['purchases'] ?? 0),
            'reported_value' => round((float) ($m['reported_value'] ?? 0), 2),
            'source' => $source, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Re-run FIFO over every lot and every day, then refresh the per-day order share. */
    public function rebuild(): void
    {
        DB::transaction(function () {
            DB::table('usd_lot_allocations')->delete();
            DB::table('usd_lots')->update(['usd_remaining' => DB::raw('usd')]);

            // Each ad account spends the dollars loaded into it, oldest first (owner 2026-12-03). Dollars bought for another
            // purpose (a subscription, a domain) are spent the day they are bought and never pay for ads. A purchase with
            // no purpose yet (entered before purposes) can pay for any account, after that account's own dollars.
            $lots = DB::table('usd_lots as l')->leftJoin('dollar_purposes as p', 'p.id', '=', 'l.purpose_id')
                ->orderBy('l.purchased_on')->orderBy('l.id')->get(['l.id', 'l.usd', 'l.rate', 'l.purpose_id', 'p.ad_account_id'])
                ->map(fn ($l) => (object) ['id' => $l->id, 'rate' => (float) $l->rate, 'pool' => $l->purpose_id === null ? 0 : (int) $l->ad_account_id,
                    'left' => $l->purpose_id !== null && ! $l->ad_account_id ? 0.0 : (float) $l->usd])->all();
            $pools = [];
            foreach ($lots as $l) {
                $pools[$l->pool][] = $l;
            }
            unset($pools[-1]);
            $lastRate = (float) settings('marketing.fallback_rate');
            $rows = [];

            foreach (DB::table('ad_spend_daily')->orderBy('spend_date')->orderBy('id')->get(['id', 'spend_usd', 'ad_account_id']) as $s) {
                $need = (float) $s->spend_usd;
                $bdt = 0.0;
                foreach ([(int) $s->ad_account_id, 0] as $pool) {
                    foreach ($pools[$pool] ?? [] as $lot) {
                        if ($need <= 0.004) {
                            break 2;
                        }
                        $take = min($need, $lot->left);
                        if ($take > 0.004) {
                            $rows[] = ['spend_id' => $s->id, 'lot_id' => $lot->id, 'usd' => round($take, 2), 'bdt' => round($take * $lot->rate, 2)];
                            $bdt += $take * $lot->rate;
                            $lot->left -= $take;
                            $need -= $take;
                            $lastRate = $lot->rate;
                        }
                    }
                }
                // No dollars left: cost it at the latest rate and show it as unfunded.
                $unfunded = $need > 0.004 ? round($need, 2) : 0;
                $bdt += $unfunded * $lastRate;
                DB::table('ad_spend_daily')->where('id', $s->id)->update(['bdt_cost' => round($bdt, 2), 'unfunded_usd' => $unfunded]);
            }

            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('usd_lot_allocations')->insert($chunk);
            }
            foreach ($lots as $l) {
                DB::table('usd_lots')->where('id', $l->id)->update(['usd_remaining' => round(max(0, $l->left), 2)]);
            }
        });

        $this->refreshCostDays();
    }

    /**
     * Each day's ad cost shared equally over the orders confirmed that day, midnight to midnight (owner 2026-12-07):
     * the same count as the dashboard's Confirmed tile (SalesReport stage confirmed: no exchange parcels, and not
     * cancelled or on hold now; an order that waits only for its stock counts). Days with nothing confirmed keep their cost visible here but add nothing to any order.
     */
    public function refreshCostDays(?string $from = null): void
    {
        $costs = DB::table('ad_spend_daily')->when($from, fn ($q) => $q->where('spend_date', '>=', $from))
            ->groupBy('spend_date')->selectRaw('spend_date, SUM(bdt_cost) as c')->pluck('c', 'spend_date');
        // A day whose spend was deleted costs nothing any more: its row goes, or the dashboard would keep showing it.
        DB::table('ad_cost_days')->when($from, fn ($q) => $q->where('day', '>=', $from))
            ->whereNotIn('day', $costs->keys()->map(fn ($d) => substr((string) $d, 0, 10))->all())->delete();
        if ($costs->isEmpty()) {
            return;
        }
        $days = $costs->keys()->map(fn ($d) => substr((string) $d, 0, 10));
        $orders = DB::query()->fromSub(app(SalesReport::class)->stage('confirmed', $days->min(), $days->max()), 'p')
            ->whereNotIn('p.order_id', DB::table('orders')->select('id')->whereNotNull('split_of_id')) // the rest of a split order is no new order
            ->selectRaw('DATE(at) as d, COUNT(*) as n')->groupByRaw('DATE(at)')->pluck('n', 'd');

        foreach ($costs as $day => $cost) {
            $day = substr((string) $day, 0, 10);
            $n = (int) ($orders[$day] ?? 0);
            DB::table('ad_cost_days')->updateOrInsert(['day' => $day], [
                'bdt_cost' => round((float) $cost, 2), 'orders' => $n, 'per_order' => $n ? round((float) $cost / $n, 2) : 0, 'updated_at' => now(),
            ]);
        }
    }
}
