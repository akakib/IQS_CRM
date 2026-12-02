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
        return collect([self::ACCOUNT_KINDS[$a->kind] ?? $a->kind, $a->bank_name, $a->account_no, $a->holder_name])->filter()->join(' · ');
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
            DB::raw('NULL as method_id'), DB::raw('NULL as ref'), DB::raw('NULL as account_id'), 'l.note', 'l.usd_remaining', 'l.created_at']);
        $payRows = DB::table('vendor_payments as p')->select([DB::raw("CASE WHEN p.amount_bdt < 0 THEN 'received' ELSE 'paid' END as type"), 'p.id', 'p.vendor_id', 'p.paid_on as on_date',
            DB::raw('NULL as usd'), DB::raw('NULL as rate'), DB::raw('ABS(p.amount_bdt) as amount'), 'p.payment_method_id as method_id', 'p.transaction_ref as ref', 'p.vendor_account_id as account_id', 'p.note',
            DB::raw('NULL as usd_remaining'), 'p.created_at']);
        $transactions = DB::query()->fromSub($lotRows->unionAll($payRows), 't')
            ->leftJoin('ad_vendors as v', 'v.id', '=', 't.vendor_id')->leftJoin('payment_methods as m', 'm.id', '=', 't.method_id')->leftJoin('ad_vendor_accounts as a', 'a.id', '=', 't.account_id')
            ->when($tf['vendor'], fn ($q) => $q->where('t.vendor_id', $tf['vendor']))->when($tf['type'], fn ($q) => $q->where('t.type', $tf['type']))
            ->when($tf['from'], fn ($q) => $q->where('t.on_date', '>=', $tf['from']))->when($tf['to'], fn ($q) => $q->where('t.on_date', '<=', $tf['to']))
            ->orderByDesc('t.on_date')->orderByDesc('t.created_at')
            ->select('t.*', 'v.name as vendor', 'm.name as method', 'a.kind', 'a.account_no', 'a.bank_name', 'a.holder_name')
            ->paginate($perPage, ['*'], 't_page')->withQueryString()->fragment('transactions');

        return view('marketing.lots', [
            'lots' => $lots,
            'vendors' => $vendors = $this->costs->vendorBalances()->each(fn ($v) => $v->accounts = $accounts->get($v->id, collect())->values()),
            'accounts' => $accounts->flatten(1),
            'totals' => ['due' => $vendors->sum('due'), 'advance' => $vendors->sum('advance'),
                'usd_left' => (float) DB::table('usd_lots')->sum('usd_remaining'),
                'usd_month' => (float) DB::table('usd_lots')->where('purchased_on', '>=', today()->startOfMonth()->toDateString())->sum('usd'),
                'bdt_month' => (float) DB::table('usd_lots')->where('purchased_on', '>=', today()->startOfMonth()->toDateString())->sum('bdt_total')],
            'methods' => DB::table('payment_methods')->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all(),
            'payments' => DB::table('vendor_payments as p')->join('ad_vendors as v', 'v.id', '=', 'p.vendor_id')
                ->leftJoin('payment_methods as m', 'm.id', '=', 'p.payment_method_id')->leftJoin('ad_vendor_accounts as a', 'a.id', '=', 'p.vendor_account_id')
                ->orderByDesc('p.id')->limit(10)->get(['p.*', 'v.name as vendor', 'm.name as method', 'a.kind as to_kind', 'a.account_no as to_no', 'a.bank_name as to_bank', 'a.holder_name as to_holder']),
            'filters' => ['vendor' => $vendor, 'open' => $request->query('open') === '1'],
            'transactions' => $transactions, 'tf' => $tf,
            'lotStatus' => $this->costs->lotStatuses(),
            'perPage' => $perPage,
        ]);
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
                'bank_name' => trim((string) ($a['bank_name'] ?? '')) ?: null, 'holder_name' => trim((string) ($a['holder_name'] ?? '')) ?: null];
        }

        return $rows;
    }

    /** Saves the vendor's accounts as typed: changed ones updated, new ones added, removed ones kept off (old payments still name them). */
    private function syncAccounts(int $vendor, array $rows): void
    {
        $keep = [];
        foreach ($rows as $r) {
            $fields = ['kind' => $r['kind'], 'account_no' => $r['account_no'], 'bank_name' => $r['bank_name'], 'holder_name' => $r['holder_name'], 'is_active' => true, 'updated_at' => now()];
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
            'transaction_ref' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        if ((float) ($data['paid_bdt'] ?? 0) > 0 && empty($data['payment_method_id'])) {
            return back()->withInput()->withErrors(['payment_method_id' => __('Choose how it was paid.')]);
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

    /** A lot typed by mistake: only while none of its dollars were used for ad cost. */
    public function destroyLot(int $lot): RedirectResponse
    {
        $row = DB::table('usd_lots')->where('id', $lot)->first() ?? abort(404);
        if ((float) $row->usd_remaining < (float) $row->usd) {
            return back()->with('error', __('Some dollars of this lot already paid for ads, so it cannot be deleted.'));
        }
        DB::table('usd_lots')->where('id', $lot)->delete();
        $this->logger->log('usd_lot.deleted', ['usd_lot', $lot], (array) $row, null);

        return back()->with('success', __('Lot deleted.'));
    }

    public function destroyPayment(int $payment): RedirectResponse
    {
        $row = DB::table('vendor_payments')->where('id', $payment)->first() ?? abort(404);
        DB::table('vendor_payments')->where('id', $payment)->delete();
        $this->logger->log('vendor_payment.deleted', ['vendor_payment', $payment], (array) $row, null);

        return back()->with('success', __('Payment deleted.'));
    }
}
