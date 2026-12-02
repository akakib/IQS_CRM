<?php

namespace App\Http\Controllers;

use App\Services\ActivityLogger;
use App\Services\Marketing\AdCostService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** Marketing > USD lots: dollars bought from vendors, what is left (FIFO) and what we still owe. */
class UsdLotController extends Controller
{
    /** The kinds of account a vendor is paid to (owner 2026-12-02); the mobile ones are an 11-digit number. */
    public const ACCOUNT_KINDS = ['bkash' => 'bKash', 'nagad' => 'Nagad', 'rocket' => 'Rocket', 'upay' => 'Upay', 'bank' => 'Bank', 'other' => 'Other'];

    private const MOBILE_KINDS = ['bkash', 'nagad', 'rocket', 'upay'];

    public function __construct(private AdCostService $costs, private ActivityLogger $logger) {}

    /** "bKash · 01712345678", "Bank · City Bank · 1234567890 · Karim". */
    public static function accountLabel(object $a): string
    {
        return collect([self::ACCOUNT_KINDS[$a->kind] ?? $a->kind, $a->bank_name, $a->branch_name ?? null, $a->account_no, $a->holder_name])->filter()->join(' · ');
    }

    public function index(Request $request): View
    {
        $perPage = in_array((int) $request->query('per_page'), [25, 50, 100], true) ? (int) $request->query('per_page') : 25;
        $vendor = $request->integer('vendor') ?: null;

        $lots = DB::table('usd_lots as l')->join('ad_vendors as v', 'v.id', '=', 'l.vendor_id')
            ->when($vendor, fn ($q) => $q->where('l.vendor_id', $vendor))
            ->when($request->query('open') === '1', fn ($q) => $q->where('l.usd_remaining', '>', 0))
            ->orderByDesc('l.purchased_on')->orderByDesc('l.id')
            ->select('l.*', 'v.name as vendor')->paginate($perPage)->withQueryString();

        $accounts = DB::table('ad_vendor_accounts')->where('is_active', true)->orderBy('id')->get()->groupBy('vendor_id');

        // Transactions (owner 2026-12-02): every dollar purchase, payment and money paid back in one list, with filters.
        $tf = ['vendor' => $request->integer('t_vendor') ?: null, 'type' => in_array($request->query('t_type'), ['lot', 'paid', 'received'], true) ? $request->query('t_type') : null,
            'from' => $this->day($request->query('t_from')), 'to' => $this->day($request->query('t_to'))];
        $lotRows = DB::table('usd_lots as l')->select([DB::raw("'lot' as type"), 'l.id', 'l.vendor_id', 'l.purchased_on as on_date', 'l.usd', 'l.rate', 'l.bdt_total as amount',
            DB::raw('NULL as method_id'), DB::raw('NULL as ref'), DB::raw('NULL as account_id'), 'l.note', 'l.usd_remaining', 'l.due_date', 'l.created_by', 'l.created_at']);
        $payRows = DB::table('vendor_payments as p')->select([DB::raw("CASE WHEN p.amount_bdt < 0 THEN 'received' ELSE 'paid' END as type"), 'p.id', 'p.vendor_id', 'p.paid_on as on_date',
            DB::raw('NULL as usd'), DB::raw('NULL as rate'), DB::raw('ABS(p.amount_bdt) as amount'), 'p.payment_method_id as method_id', 'p.transaction_ref as ref', 'p.vendor_account_id as account_id', 'p.note',
            DB::raw('NULL as usd_remaining'), DB::raw('NULL as due_date'), 'p.created_by', 'p.created_at']);
        $transactions = DB::query()->fromSub($lotRows->unionAll($payRows), 't')
            ->leftJoin('ad_vendors as v', 'v.id', '=', 't.vendor_id')->leftJoin('payment_methods as m', 'm.id', '=', 't.method_id')->leftJoin('ad_vendor_accounts as a', 'a.id', '=', 't.account_id')
            ->when($tf['vendor'], fn ($q) => $q->where('t.vendor_id', $tf['vendor']))->when($tf['type'], fn ($q) => $q->where('t.type', $tf['type']))
            ->when($tf['from'], fn ($q) => $q->where('t.on_date', '>=', $tf['from']))->when($tf['to'], fn ($q) => $q->where('t.on_date', '<=', $tf['to']))
            ->orderByDesc('t.on_date')->orderByDesc('t.created_at')
            ->select('t.*', 'v.name as vendor', 'm.name as method', 'a.kind', 'a.account_no', 'a.bank_name', 'a.branch_name', 'a.holder_name')
            ->paginate($perPage, ['*'], 't_page')->withQueryString()->fragment('transactions');

        return view('marketing.lots', [
            'lots' => $lots,
            'vendors' => $vendors = $this->costs->vendorBalances()->each(fn ($v) => $v->accounts = $accounts->get($v->id, collect())->values()),
            'accounts' => $accounts->flatten(1),
            // The account picked by itself when money is paid (owner 2026-12-02): the one this vendor was paid to last, else their first.
            'defaultAccount' => $accounts->map(function ($list, $vid) {
                $last = DB::table('vendor_payments')->where('vendor_id', $vid)->whereNotNull('vendor_account_id')->orderByDesc('id')->value('vendor_account_id');

                return (string) ($list->firstWhere('id', $last)->id ?? $list->first()->id);
            }),
            'totals' => ['due' => $vendors->sum('due'), 'advance' => $vendors->sum('advance'),
                'usd_left' => (float) DB::table('usd_lots')->sum('usd_remaining'),
                'usd_month' => (float) DB::table('usd_lots')->where('purchased_on', '>=', today()->startOfMonth()->toDateString())->sum('usd'),
                'bdt_month' => (float) DB::table('usd_lots')->where('purchased_on', '>=', today()->startOfMonth()->toDateString())->sum('bdt_total')],
            'methods' => $methods = DB::table('payment_methods')->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all(),
            // Our own account picked by itself too: the one the last payment went from (still changeable).
            'defaultMethod' => ($m = DB::table('vendor_payments')->whereNotNull('payment_method_id')->orderByDesc('id')->value('payment_method_id')) && isset($methods[$m]) ? (string) $m : null,
            'payments' => DB::table('vendor_payments as p')->join('ad_vendors as v', 'v.id', '=', 'p.vendor_id')
                ->leftJoin('payment_methods as m', 'm.id', '=', 'p.payment_method_id')->leftJoin('ad_vendor_accounts as a', 'a.id', '=', 'p.vendor_account_id')
                ->orderByDesc('p.id')->limit(10)->get(['p.*', 'v.name as vendor', 'm.name as method', 'a.kind as to_kind', 'a.account_no as to_no', 'a.bank_name as to_bank', 'a.holder_name as to_holder']),
            'filters' => ['vendor' => $vendor, 'open' => $request->query('open') === '1'],
            'transactions' => $transactions, 'tf' => $tf,
            'history' => $this->history($transactions->getCollection()),
            'people' => DB::table('users')->pluck('name', 'id'),
            'trash' => DB::table('ad_dollar_trash as t')->leftJoin('ad_vendors as v', 'v.id', '=', 't.vendor_id')->leftJoin('users as u', 'u.id', '=', 't.deleted_by')
                ->orderByDesc('t.id')->limit(200)->get(['t.*', 'v.name as vendor', 'u.name as by']),
            'log' => \App\Models\ActivityLog::query()->where(fn ($q) => $q->where('action', 'like', 'usd_lot.%')->orWhere('action', 'like', 'vendor_payment.%')->orWhere('action', 'like', 'ad_vendor.%'))
                ->with('actor:id,name')->orderByDesc('id')->paginate(30, ['*'], 'l_page')->withQueryString()->fragment('log'),
            'lotStatus' => $this->costs->lotStatuses(),
            'perPage' => $perPage,
        ]);
    }

    /**
     * What happened to the listed transactions, from the activity log (one query): "lot:5" / "payment:9" => rows of
     * who, when, what (created, updated with each field's before and after and the reason, restored).
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function history(\Illuminate\Support\Collection $rows): array
    {
        $lots = $rows->where('type', 'lot')->pluck('id')->all();
        $pays = $rows->where('type', '!=', 'lot')->pluck('id')->all();
        if (! $lots && ! $pays) {
            return [];
        }
        $out = [];
        $logs = \App\Models\ActivityLog::query()->with('actor:id,name')
            ->where(fn ($q) => $q->where(fn ($a) => $a->where('subject_type', 'usd_lot')->whereIn('subject_id', $lots ?: [0]))
                ->orWhere(fn ($b) => $b->where('subject_type', 'vendor_payment')->whereIn('subject_id', $pays ?: [0])))
            ->orderBy('id')->get();
        foreach ($logs as $l) {
            $out[($l->subject_type === 'usd_lot' ? 'lot' : 'payment').':'.$l->subject_id][] = self::logLine($l);
        }

        return $out;
    }

    /** One log row in plain words for the page: who, when, what, the changes and the reason. */
    public static function logLine(\App\Models\ActivityLog $l): array
    {
        $what = ['created' => __('Added'), 'updated' => __('Edited'), 'deleted' => __('Deleted'), 'restored' => __('Put back'), 'purged' => __('Deleted for good')][\Illuminate\Support\Str::after($l->action, '.')] ?? $l->action;
        $names = ['purchased_on' => __('Date'), 'usd' => 'USD', 'rate' => __('Rate'), 'bdt_total' => __('Taka'), 'due_date' => __('Due date'), 'note' => __('Note'), 'amount_bdt' => __('Amount'),
            'paid_on' => __('Date'), 'payment_method_id' => __('Our account'), 'vendor_account_id' => __('Their account'), 'transaction_ref' => __('Transaction ID'), 'name' => __('Name'), 'phone' => __('Phone'),
            'opening_balance' => __('Old balance'), 'opening_on' => __('Balance date')];
        $changes = [];
        if (str_ends_with($l->action, '.updated') && is_array($l->before)) {
            foreach ($l->before as $k => $old) {
                if (isset($names[$k])) {
                    $changes[] = ['field' => $names[$k], 'from' => self::show($k, $old), 'to' => self::show($k, $l->after[$k] ?? null)];
                }
            }
        }

        return ['what' => $what, 'by' => $l->actor?->name ?? __('System'), 'at' => $l->created_at->format('d M Y, g:i A'), 'changes' => $changes, 'reason' => is_array($l->after) ? ($l->after['reason'] ?? null) : null];
    }

    /** A logged value as a person reads it: an account or method by its name, money and dates tidy, empty as a dash. */
    private static function show(string $key, mixed $v): string
    {
        if ($v === null || $v === '') {
            return '-';
        }

        return match ($key) {
            'payment_method_id' => (string) (DB::table('payment_methods')->where('id', $v)->value('name') ?? '#'.$v),
            'vendor_account_id' => ($a = DB::table('ad_vendor_accounts')->where('id', $v)->first()) ? self::accountLabel($a) : '#'.$v,
            'amount_bdt', 'bdt_total', 'opening_balance' => '৳'.number_format(abs((float) $v), 2),
            'usd' => '$'.number_format((float) $v, 2),
            'rate' => number_format((float) $v, 2),
            'purchased_on', 'paid_on', 'due_date', 'opening_on' => date('d M Y', strtotime((string) $v)),
            default => (string) $v,
        };
    }

    /** A Y-m-d day from a filter, or null. */
    private function day(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) ? $v : null;
    }

    /** One vendor's ledger: every lot and payment by date with the running balance. */
    public function vendor(int $vendor): View
    {
        $v = $this->costs->vendorBalances()->firstWhere('id', $vendor) ?? abort(404);

        return view('marketing.vendor', ['vendor' => $v, 'rows' => $this->costs->ledger($vendor)->reverse()->values()]);
    }

    /**
     * The accounts typed on the vendor form: accounts[i][id|kind|account_no|bank_name|holder_name]. A mobile account is
     * an 11-digit number; a bank account needs the bank. Empty rows are skipped.
     *
     * @return list<array<string, mixed>>
     */
    private function accountRows(Request $request): array
    {
        $request->validate([
            'accounts' => ['nullable', 'array', 'max:10'],
            'accounts.*.id' => ['nullable', 'integer'],
            'accounts.*.kind' => ['nullable', 'in:'.implode(',', array_keys(self::ACCOUNT_KINDS))],
            'accounts.*.account_no' => ['nullable', 'string', 'max:40'],
            'accounts.*.bank_name' => ['nullable', 'string', 'max:80'],
            'accounts.*.branch_name' => ['nullable', 'string', 'max:80'],
            'accounts.*.routing_no' => ['nullable', 'string', 'max:20', 'regex:/^[0-9 -]*$/'],
            'accounts.*.swift_code' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9]*$/'],
            'accounts.*.holder_name' => ['nullable', 'string', 'max:120'],
        ]);
        $rows = [];
        foreach ((array) $request->input('accounts', []) as $i => $a) {
            $no = trim((string) ($a['account_no'] ?? ''));
            if ($no === '') {
                continue;
            }
            $kind = $a['kind'] ?? 'bkash';
            if (in_array($kind, self::MOBILE_KINDS, true)) {
                $no = preg_replace('/\D/', '', $no);
                if (! preg_match('/^01[3-9]\d{8}$/', $no)) {
                    throw \Illuminate\Validation\ValidationException::withMessages(["accounts.$i.account_no" => __(':k number must be 11 digits, like 01712345678.', ['k' => self::ACCOUNT_KINDS[$kind]])]);
                }
            }
            if ($kind === 'bank' && trim((string) ($a['bank_name'] ?? '')) === '') {
                throw \Illuminate\Validation\ValidationException::withMessages(["accounts.$i.bank_name" => __('Write the bank name for the bank account.')]);
            }
            $rows[] = ['id' => isset($a['id']) ? (int) $a['id'] : null, 'kind' => $kind, 'account_no' => $no,
                'bank_name' => trim((string) ($a['bank_name'] ?? '')) ?: null, 'holder_name' => trim((string) ($a['holder_name'] ?? '')) ?: null,
                // Branch, routing number and SWIFT code belong to a bank account only.
                'branch_name' => $kind === 'bank' ? (trim((string) ($a['branch_name'] ?? '')) ?: null) : null,
                'routing_no' => $kind === 'bank' ? (preg_replace('/\D/', '', (string) ($a['routing_no'] ?? '')) ?: null) : null,
                'swift_code' => $kind === 'bank' ? (strtoupper(trim((string) ($a['swift_code'] ?? ''))) ?: null) : null];
        }

        return $rows;
    }

    /** Saves the vendor's accounts as typed: changed ones updated, new ones added, removed ones kept off (old payments still name them). */
    private function syncAccounts(int $vendor, array $rows): void
    {
        $keep = [];
        foreach ($rows as $r) {
            $fields = ['kind' => $r['kind'], 'account_no' => $r['account_no'], 'bank_name' => $r['bank_name'], 'branch_name' => $r['branch_name'], 'routing_no' => $r['routing_no'],
                'swift_code' => $r['swift_code'], 'holder_name' => $r['holder_name'], 'is_active' => true, 'updated_at' => now()];
            if ($r['id'] && DB::table('ad_vendor_accounts')->where('id', $r['id'])->where('vendor_id', $vendor)->update($fields) !== false
                && DB::table('ad_vendor_accounts')->where('id', $r['id'])->where('vendor_id', $vendor)->exists()) {
                $keep[] = $r['id'];
            } else {
                $keep[] = DB::table('ad_vendor_accounts')->insertGetId($fields + ['vendor_id' => $vendor, 'created_at' => now()]);
            }
        }
        DB::table('ad_vendor_accounts')->where('vendor_id', $vendor)->whereNotIn('id', $keep ?: [0])->update(['is_active' => false, 'updated_at' => now()]);
    }

    /** Opening balance as typed: an amount and which way it goes (we owe them, or they hold our advance). */
    private function opening(Request $request): array
    {
        $o = $request->validate(['opening_amount' => ['nullable', 'numeric', 'min:0', 'max:100000000'], 'opening_side' => ['nullable', 'in:due,advance'], 'opening_on' => ['nullable', 'date', 'before_or_equal:today']]);
        $amount = round((float) ($o['opening_amount'] ?? 0), 2);

        return ['opening_balance' => ($o['opening_side'] ?? 'due') === 'advance' ? -$amount : $amount, 'opening_on' => $amount ? ($o['opening_on'] ?? today()->toDateString()) : null];
    }

    public function storeVendor(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120', 'unique:ad_vendors,name'], 'phone' => ['nullable', 'regex:/^01[3-9]\d{8}$/'], 'note' => ['nullable', 'string', 'max:255']]);
        $data += $this->opening($request);
        $accounts = $this->accountRows($request);
        $id = DB::transaction(function () use ($data, $accounts) {
            $id = DB::table('ad_vendors')->insertGetId($data + ['is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            $this->syncAccounts($id, $accounts);

            return $id;
        });
        $this->logger->log('ad_vendor.created', ['ad_vendor', $id], null, $data);

        return back()->with('success', __('Vendor added.'));
    }

    public function storeLot(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'vendor_id' => ['required', 'integer', 'exists:ad_vendors,id'],
            'purchased_on' => ['required', 'date', 'before_or_equal:today'],
            'usd' => ['required', 'numeric', 'min:1', 'max:1000000'],
            'rate' => ['required', 'numeric', 'min:50', 'max:500'],
            'paid_bdt' => ['nullable', 'numeric', 'min:0'],
            'due_date' => ['nullable', 'date'],
            'payment_method_id' => ['nullable', 'integer', 'exists:payment_methods,id'],
            'vendor_account_id' => ['nullable', 'integer'],
            'transaction_ref' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        if ((float) ($data['paid_bdt'] ?? 0) > 0 && empty($data['payment_method_id'])) {
            return back()->withInput()->withErrors(['payment_method_id' => __('Choose how it was paid.')]);
        }
        // Money paid with the purchase: to one of this vendor's own accounts (owner 2026-12-02), never another vendor's.
        if (! empty($data['vendor_account_id']) && ! DB::table('ad_vendor_accounts')->where('id', $data['vendor_account_id'])->where('vendor_id', $data['vendor_id'])->where('is_active', true)->exists()) {
            return back()->withInput()->withErrors(['vendor_account_id' => __('Choose one of this vendor\'s accounts.')]);
        }
        if ((float) ($data['paid_bdt'] ?? 0) <= 0) {
            $data['vendor_account_id'] = null;
        }
        $this->costs->addLot($data, $request->user());

        return back()->with('success', __('Lot added. Ad spend was re-costed oldest dollars first.'));
    }

    public function storePayment(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'vendor_id' => ['required', 'integer', 'exists:ad_vendors,id'],
            'amount_bdt' => ['required', 'numeric', 'min:1'],
            'paid_on' => ['required', 'date', 'before_or_equal:today'],
            'payment_method_id' => ['required', 'integer', 'exists:payment_methods,id'],
            'vendor_account_id' => ['nullable', 'integer'],
            'direction' => ['nullable', 'in:out,in'],
            'transaction_ref' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        // Paid to: one of this vendor's own accounts, never another vendor's.
        if (! empty($data['vendor_account_id']) && ! DB::table('ad_vendor_accounts')->where('id', $data['vendor_account_id'])->where('vendor_id', $data['vendor_id'])->where('is_active', true)->exists()) {
            return back()->withInput()->withErrors(['vendor_account_id' => __('Choose one of this vendor\'s accounts.')]);
        }
        // Money a vendor sent back (owner 2026-12-02): kept as a payment the other way (minus), so dues and advances follow.
        $in = ($data['direction'] ?? 'out') === 'in';
        $data['amount_bdt'] = $in ? -abs((float) $data['amount_bdt']) : abs((float) $data['amount_bdt']);
        unset($data['direction']);
        $this->costs->pay((int) $data['vendor_id'], $data, $request->user());

        return back()->with('success', $in ? __('Money received saved.') : __('Payment recorded.'));
    }

    /** A vendor's name or phone corrected. */
    public function updateVendor(Request $request, int $vendor): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120', \Illuminate\Validation\Rule::unique('ad_vendors', 'name')->ignore($vendor)], 'phone' => ['nullable', 'regex:/^01[3-9]\d{8}$/']]);
        $data += $this->opening($request);
        abort_unless(DB::table('ad_vendors')->where('id', $vendor)->exists(), 404);
        $accounts = $this->accountRows($request);
        DB::transaction(function () use ($vendor, $data, $accounts) {
            DB::table('ad_vendors')->where('id', $vendor)->update($data + ['updated_at' => now()]);
            $this->syncAccounts($vendor, $accounts);
        });
        $this->logger->log('ad_vendor.updated', ['ad_vendor', $vendor], null, $data);

        return back()->with('success', __('Vendor saved.'));
    }

    /** A dollar purchase corrected, with the reason (kept in its history). */
    public function updateLot(Request $request, int $lot): RedirectResponse
    {
        $data = $request->validate([
            'purchased_on' => ['required', 'date', 'before_or_equal:today'],
            'usd' => ['required', 'numeric', 'min:1', 'max:1000000'],
            'rate' => ['required', 'numeric', 'min:50', 'max:500'],
            'due_date' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);
        $this->costs->updateLot($lot, $data, $data['reason']);

        return back()->with('success', __('Purchase saved. Its history keeps what changed.'));
    }

    /** A payment or money paid back corrected, with the reason. */
    public function updatePayment(Request $request, int $payment): RedirectResponse
    {
        $data = $request->validate([
            'amount_bdt' => ['required', 'numeric', 'min:1'],
            'paid_on' => ['required', 'date', 'before_or_equal:today'],
            'payment_method_id' => ['required', 'integer', 'exists:payment_methods,id'],
            'vendor_account_id' => ['nullable', 'integer'],
            'transaction_ref' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:255'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);
        $row = DB::table('vendor_payments')->where('id', $payment)->first() ?? abort(404);
        if (! empty($data['vendor_account_id']) && ! DB::table('ad_vendor_accounts')->where('id', $data['vendor_account_id'])->where('vendor_id', $row->vendor_id)->exists()) {
            return back()->withInput()->withErrors(['vendor_account_id' => __('Choose one of this vendor\'s accounts.')]);
        }
        $this->costs->updatePayment($payment, $data, $data['reason']);

        return back()->with('success', __('Transaction saved. Its history keeps what changed.'));
    }

    /** Delete = move to the Deleted tab (owner 2026-12-02): out of every sum, kept until the owner deletes it for good. */
    public function destroyLot(Request $request, int $lot): RedirectResponse
    {
        try {
            $this->costs->trash('lot', $lot, $request->user());
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->with('error', collect($e->errors())->flatten()->first()); // used for ads already: said as a plain message
        }

        return back()->with('success', __('Moved to Deleted.'));
    }

    public function destroyPayment(Request $request, int $payment): RedirectResponse
    {
        $this->costs->trash('payment', $payment, $request->user());

        return back()->with('success', __('Moved to Deleted.'));
    }

    public function restore(int $trash): RedirectResponse
    {
        $this->costs->restore($trash);

        return back()->with('success', __('Put back.'));
    }

    /** Delete for good: one entry, or (no id) everything in Deleted. The owner only. */
    public function purge(Request $request, ?int $trash = null): RedirectResponse
    {
        abort_unless($request->user()->isOwner(), 403);
        $n = $this->costs->purge($trash);

        return back()->with('success', trans_choice('{0} Nothing to delete.|{1} 1 entry deleted for good.|[2,*] :n entries deleted for good.', $n, ['n' => $n]));
    }
}
