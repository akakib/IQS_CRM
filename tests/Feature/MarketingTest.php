<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\OrderStatus;
use App\Models\User;
use App\Services\Marketing\AdCostService;
use App\Services\PermissionService;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\CustomerSeeder;
use Database\Seeders\OrderConfigSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MarketingTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $vendor;

    private int $account;

    private int $purpose;

    protected function setUp(): void
    {
        parent::setUp();
        (new CatalogSeeder)->run();
        (new CustomerSeeder)->run();
        (new OrderConfigSeeder)->run();
        Artisan::call('notifications:sync');
        OrderStatus::forget();
        $this->owner = $this->owner();
        $this->vendor = DB::table('ad_vendors')->insertGetId(['name' => 'Dollar Bhai', 'is_active' => true]);
        $this->account = DB::table('ad_accounts')->insertGetId(['platform' => 'meta', 'name' => 'Main', 'timezone' => 'Asia/Dhaka', 'is_active' => true]);
        $this->purpose = DB::table('dollar_purposes')->insertGetId(['type' => 'Ad account', 'name' => 'Main', 'ad_account_id' => $this->account, 'is_active' => true]);
    }

    private function lot(float $usd, float $rate, string $date, float $paid = 0, ?string $due = '2026-12-31'): void
    {
        app(AdCostService::class)->addLot(['vendor_id' => $this->vendor, 'purpose_id' => $this->purpose, 'purchased_on' => $date, 'usd' => $usd, 'rate' => $rate,
            'paid_bdt' => $paid, 'due_date' => $due, 'payment_method_id' => DB::table('payment_methods')->value('id')], $this->owner);
    }

    /** Owner 2026-12-02: one Add transaction popup; money a vendor sends back lowers our advance with them. */
    public function test_money_a_vendor_pays_back_lowers_our_advance(): void
    {
        $this->actingAs($this->owner);
        $method = DB::table('payment_methods')->value('id');
        $pay = fn (array $d) => $this->post(route('usd-lots.payments.store'), $d + ['vendor_id' => $this->vendor, 'paid_on' => today()->toDateString(), 'payment_method_id' => $method]);
        $pay(['amount_bdt' => 10000, 'direction' => 'out'])->assertSessionHasNoErrors();           // we paid first: our advance 10,000
        $this->lot(50, 120, today()->toDateString(), 0);                                             // took $50 = 6,000: advance 4,000
        $v = fn () => app(AdCostService::class)->vendorBalances()->firstWhere('id', $this->vendor);
        $this->assertEqualsWithDelta(4000, $v()->advance, 0.01);
        $pay(['amount_bdt' => 3000, 'direction' => 'in', '_tx' => 'received'])->assertSessionHasNoErrors(); // they sent 3,000 back
        $this->assertEqualsWithDelta(1000, $v()->advance, 0.01);
        $this->assertSame(-3000.0, (float) DB::table('vendor_payments')->orderByDesc('id')->value('amount_bdt'));
        // A minus amount typed is still taken as the amount; a wrong direction is refused.
        $pay(['amount_bdt' => -500, 'direction' => 'in'])->assertSessionHasErrors('amount_bdt');
        $pay(['amount_bdt' => 500, 'direction' => 'sideways'])->assertSessionHasErrors('direction');
        $this->get(route('usd-lots.index'))->assertOk()->assertSee('Add transaction')->assertSee('BDT back')->assertSee('+৳3,000')->assertDontSee('Pay a vendor');
        $this->get(route('usd-lots.vendor', $this->vendor))->assertSee('Paid back to us');
        // Back to zero: they return the last 1,000.
        $pay(['amount_bdt' => 1000, 'direction' => 'in'])->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(0, $v()->advance, 0.01);
        $this->assertEqualsWithDelta(0, $v()->due, 0.01);
    }

    /** Owner 2026-12-02: a vendor's accounts (several, mobile or bank) and which of them a payment went to. */
    public function test_vendor_accounts_are_kept_and_a_payment_names_one_of_them(): void
    {
        $this->actingAs($this->owner);
        $method = DB::table('payment_methods')->value('id');
        $this->post(route('usd-lots.vendors.store'), ['name' => 'Sayem-Fund-127', 'accounts' => [
            ['kind' => 'bkash', 'account_no' => '017 1234-5678'],
            ['kind' => 'bank', 'account_no' => '1234567890', 'bank_name' => 'City Bank, Gulshan', 'holder_name' => 'Sayem'],
            ['kind' => 'nagad', 'account_no' => ''], // an empty row: skipped
        ]])->assertSessionHasNoErrors();
        $v = DB::table('ad_vendors')->where('name', 'Sayem-Fund-127')->value('id');
        $acc = DB::table('ad_vendor_accounts')->where('vendor_id', $v)->orderBy('id')->get();
        $this->assertSame([['bkash', '01712345678'], ['bank', '1234567890']], $acc->map(fn ($a) => [$a->kind, $a->account_no])->all());
        $this->get(route('usd-lots.index'))->assertOk()->assertSee('bKash · 01712345678')->assertSee('Bank · City Bank, Gulshan · 1234567890 · Sayem');

        // Wrong numbers are refused, nothing saved.
        $this->post(route('usd-lots.vendors.store'), ['name' => 'X1', 'accounts' => [['kind' => 'bkash', 'account_no' => '12345']]])->assertSessionHasErrors('accounts.0.account_no');
        $this->post(route('usd-lots.vendors.store'), ['name' => 'X2', 'accounts' => [['kind' => 'bank', 'account_no' => '999']]])->assertSessionHasErrors('accounts.0.bank_name');
        $this->post(route('usd-lots.vendors.store'), ['name' => 'X3', 'accounts' => [['kind' => 'paypal', 'account_no' => '999']]])->assertSessionHasErrors('accounts.0.kind');
        $this->assertSame(0, DB::table('ad_vendors')->whereIn('name', ['X1', 'X2', 'X3'])->count());

        // A payment to one of their accounts; never to another vendor's, nor to one taken off.
        $this->post(route('usd-lots.payments.store'), ['vendor_id' => $v, 'amount_bdt' => 5000, 'paid_on' => today()->toDateString(), 'payment_method_id' => $method, 'vendor_account_id' => $acc[0]->id])->assertSessionHasNoErrors();
        $this->assertSame($acc[0]->id, (int) DB::table('vendor_payments')->where('vendor_id', $v)->value('vendor_account_id'));
        $other = DB::table('ad_vendor_accounts')->insertGetId(['vendor_id' => $this->vendor, 'kind' => 'rocket', 'account_no' => '01811111111', 'is_active' => true]);
        $this->post(route('usd-lots.payments.store'), ['vendor_id' => $v, 'amount_bdt' => 100, 'paid_on' => today()->toDateString(), 'payment_method_id' => $method, 'vendor_account_id' => $other])->assertSessionHasErrors('vendor_account_id');
        // Without an account: still allowed (an old vendor with none saved).
        $this->post(route('usd-lots.payments.store'), ['vendor_id' => $this->vendor, 'amount_bdt' => 100, 'paid_on' => today()->toDateString(), 'payment_method_id' => $method])->assertSessionHasNoErrors();
        // The ledger and the latest payments say where it went.
        $this->get(route('usd-lots.vendor', $v))->assertSee('to bKash · 01712345678');
        $this->get(route('usd-lots.index'))->assertSee('01712345678');

        // Edit: the bank changed, the bKash removed, a Rocket added. The removed one stays for the old payment, off the list.
        $this->put(route('usd-lots.vendors.update', $v), ['name' => 'Sayem-Fund-127', 'accounts' => [
            ['id' => $acc[1]->id, 'kind' => 'bank', 'account_no' => '1234567890', 'bank_name' => 'City Bank, Banani'],
            ['kind' => 'rocket', 'account_no' => '01911111111'],
        ]])->assertSessionHasNoErrors();
        $live = DB::table('ad_vendor_accounts')->where('vendor_id', $v)->where('is_active', true)->orderBy('id')->get();
        $this->assertSame(['City Bank, Banani', null], $live->pluck('bank_name')->all());
        $this->assertSame(0, (int) DB::table('ad_vendor_accounts')->where('id', $acc[0]->id)->value('is_active'));
        $this->get(route('usd-lots.vendor', $v))->assertSee('to bKash · 01712345678'); // the old payment still names it
        $this->post(route('usd-lots.payments.store'), ['vendor_id' => $v, 'amount_bdt' => 100, 'paid_on' => today()->toDateString(), 'payment_method_id' => $method, 'vendor_account_id' => $acc[0]->id])->assertSessionHasErrors('vendor_account_id');
        // Another vendor's account id sent on this vendor's form is not taken over.
        $this->put(route('usd-lots.vendors.update', $v), ['name' => 'Sayem-Fund-127', 'accounts' => [['id' => $other, 'kind' => 'bkash', 'account_no' => '01722222222']]])->assertSessionHasNoErrors();
        $this->assertSame('01811111111', DB::table('ad_vendor_accounts')->where('id', $other)->value('account_no'));
        $this->assertSame($this->vendor, (int) DB::table('ad_vendor_accounts')->where('id', $other)->value('vendor_id'));
    }

    /**
     * Owner 2026-12-02: taka paid and dollars taken are separate entries at different times, each lot at its own rate.
     * The balance is in taka; money paid first covers the next dollars without a due date; ad cost uses each lot's own rate.
     */
    public function test_payments_and_dollars_at_different_rates_add_up(): void
    {
        $this->actingAs($this->owner);
        $m = DB::table('payment_methods')->value('id');
        $v = fn () => app(AdCostService::class)->vendorBalances()->firstWhere('id', $this->vendor);
        $pay = fn (float $a, string $dir = 'out', string $on = '2026-11-01') => $this->post(route('usd-lots.payments.store'), ['vendor_id' => $this->vendor, 'amount_bdt' => $a, 'direction' => $dir, 'paid_on' => $on, 'payment_method_id' => $m]);
        $take = fn (array $d) => $this->post(route('usd-lots.store'), $d + ['purpose_id' => $this->purpose, 'vendor_id' => $this->vendor, 'purchased_on' => '2026-11-02', '_tx' => 'lot']);

        $pay(13000)->assertSessionHasNoErrors();                                         // paid first
        $this->assertEqualsWithDelta(13000, $v()->advance, 0.01);
        $take(['usd' => 100, 'rate' => 125])->assertSessionHasNoErrors();               // $100 @125 = 12,500: covered, no due date asked
        $this->assertEqualsWithDelta(500, $v()->advance, 0.01);
        $this->assertNull(DB::table('usd_lots')->orderByDesc('id')->value('due_date'));

        $take(['usd' => 50, 'rate' => 128, 'due_date' => '2026-11-10'])->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(5900, $v()->due, 0.01);
        $this->assertSame('2026-11-10', $v()->next_due);

        $take(['usd' => 20.5, 'rate' => 126.75, 'paid_bdt' => 2598.38, 'payment_method_id' => $m])->assertSessionHasNoErrors(); // paid in full now, paisa
        $this->assertEqualsWithDelta(5900, $v()->due, 0.01);                              // 20.5 x 126.75 = 2,598.375 -> 2,598.38

        $pay(5900, 'out', '2026-11-05')->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(0, $v()->due, 0.01);
        $this->assertEqualsWithDelta(0, $v()->advance, 0.01);

        // Ad cost: oldest dollars first, each at its own rate. $120 spent = 100 x 125 + 20 x 128.
        $costs = app(AdCostService::class);
        $costs->saveSpend($this->account, '2026-11-06', ['spend_usd' => 120], 'manual');
        $costs->rebuild();
        $this->assertSame(100 * 125 + 20 * 128.0, (float) DB::table('ad_spend_daily')->where('spend_date', '2026-11-06')->value('bdt_cost'));
        $this->assertEqualsWithDelta(50.5, (float) DB::table('usd_lots')->sum('usd_remaining'), 0.001);  // 30 @128 + 20.5 @126.75 left

        // They return money we overpaid later: our advance first goes up (we paid 1,000 too much), then back to zero.
        $pay(1000, 'out', '2026-11-07')->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(1000, $v()->advance, 0.01);
        $pay(1000, 'in', '2026-11-08')->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(0, $v()->advance, 0.01);
        // The ledger's running balance ends where the balance is.
        $rows = $costs->ledger($this->vendor);
        $this->assertEqualsWithDelta(0, (float) $rows->last()['balance'], 0.01);
    }

    /** Owner 2026-12-02: each purchase says how much of it is paid; Transactions lists all, filtered by vendor, type and dates. */
    public function test_purchase_status_and_transaction_filters(): void
    {
        $this->actingAs($this->owner);
        $m = DB::table('payment_methods')->value('id');
        $this->lot(100, 120, '2026-11-01', 0, '2026-11-20');   // 12,000
        $this->lot(50, 125, '2026-11-03', 0, '2026-11-25');    // 6,250
        $this->lot(10, 130, '2026-11-04', 0, '2026-11-30');    // 1,300
        $this->post(route('usd-lots.payments.store'), ['vendor_id' => $this->vendor, 'amount_bdt' => 15000, 'direction' => 'out', 'paid_on' => '2026-11-05', 'payment_method_id' => $m]);
        $ids = DB::table('usd_lots')->orderBy('purchased_on')->pluck('id');
        $st = app(AdCostService::class)->lotStatuses();
        $this->assertSame(['paid', 'part', 'due'], [$st[$ids[0]]['status'], $st[$ids[1]]['status'], $st[$ids[2]]['status']]);
        $this->assertSame(3000.0, $st[$ids[1]]['paid']);       // 15,000 - 12,000 on the second purchase
        $this->get(route('usd-lots.index'))->assertOk()->assertSee('Part paid')->assertSee('Not paid')->assertSee('৳3,000 of ৳6,250');

        $other = DB::table('ad_vendors')->insertGetId(['name' => 'Other Vendor', 'is_active' => true]);
        $this->post(route('usd-lots.payments.store'), ['vendor_id' => $other, 'amount_bdt' => 700, 'direction' => 'in', 'paid_on' => '2026-11-06', 'payment_method_id' => $m]);
        $list = fn (array $q) => $this->get(route('usd-lots.index', $q))->assertOk()->viewData('transactions');
        $this->assertSame(5, $list([])->total());
        $this->assertSame(3, $list(['t_type' => 'lot'])->total());
        $this->assertSame(1, $list(['t_type' => 'received'])->total());
        $this->assertSame(1, $list(['t_vendor' => $other])->total());
        $this->assertSame(2, $list(['t_from' => '2026-11-04', 't_to' => '2026-11-05'])->total());
        $this->assertSame(5, $list(['t_from' => 'rubbish', 't_type' => '<script>'])->total());   // bad filters are ignored
        $this->get(route('usd-lots.index', ['t_vendor' => $other]))->assertSee('BDT back')->assertSee('+৳700');
        // The vendor edit popup reopens on its own error.
        $this->put(route('usd-lots.vendors.update', $other), ['_vendor' => $other, 'name' => 'Dollar Bhai'])->assertSessionHasErrors('name');
        $this->get(route('usd-lots.index'))->assertSee('Edit Other Vendor');
    }

    /**
     * Owner 2026-12-02: a transaction can be edited only with a reason, and its history says who, when and what;
     * delete moves it to Deleted (out of every sum) from where it is put back or, by the owner only, deleted for good.
     */
    public function test_edit_history_and_the_deleted_tab(): void
    {
        $m = DB::table('payment_methods')->value('id');
        $keeper = User::factory()->create(['name' => 'Taukir']);
        $keeper->roles()->attach($this->role(['marketing.view', 'marketing.create'], [], 'Dollar Keeper')->id);
        app(PermissionService::class)->bump();
        $v = fn () => app(AdCostService::class)->vendorBalances()->firstWhere('id', $this->vendor);

        // The keeper (a manager given the role) enters a purchase and a payment.
        $this->actingAs($keeper);
        $this->post(route('usd-lots.store'), ['purpose_id' => $this->purpose, 'vendor_id' => $this->vendor, 'purchased_on' => '2026-11-02', 'usd' => 100, 'rate' => 125, 'due_date' => '2026-12-20', '_tx' => 'lot'])->assertSessionHasNoErrors();
        $this->post(route('usd-lots.payments.store'), ['vendor_id' => $this->vendor, 'amount_bdt' => 5000, 'direction' => 'out', 'paid_on' => '2026-11-03', 'payment_method_id' => $m])->assertSessionHasNoErrors();
        $lot = DB::table('usd_lots')->value('id');
        $pay = DB::table('vendor_payments')->value('id');
        $this->assertEqualsWithDelta(7500, $v()->due, 0.01);

        // Edit needs a reason; without one nothing changes.
        $this->put(route('usd-lots.update', $lot), ['purpose_id' => $this->purpose, 'purchased_on' => '2026-11-02', 'usd' => 100, 'rate' => 126])->assertSessionHasErrors('reason');
        $this->assertSame(125.0, (float) DB::table('usd_lots')->value('rate'));
        $this->put(route('usd-lots.update', $lot), ['purpose_id' => $this->purpose, 'purchased_on' => '2026-11-02', 'usd' => 100, 'rate' => 126, 'due_date' => '2026-12-20', 'reason' => 'Rate was typed wrong'])->assertSessionHasNoErrors();
        $this->assertSame(12600.0, (float) DB::table('usd_lots')->value('bdt_total'));
        $this->assertEqualsWithDelta(7600, $v()->due, 0.01);
        $this->put(route('usd-lots.payments.update', $pay), ['amount_bdt' => 5500, 'paid_on' => '2026-11-03', 'payment_method_id' => $m, 'reason' => 'bKash showed 5,500'])->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(7100, $v()->due, 0.01);
        // Saving with nothing changed writes no history line.
        $before = DB::table('activity_log')->count();
        $this->put(route('usd-lots.payments.update', $pay), ['amount_bdt' => 5500, 'paid_on' => '2026-11-03', 'payment_method_id' => $m, 'reason' => 'no change'])->assertSessionHasNoErrors();
        $this->assertSame($before, DB::table('activity_log')->count());

        // The page: last edited by, the history with the old and new value and the reason, and the Log tab.
        $page = $this->get(route('usd-lots.index'))->assertOk();
        $page->assertSee('Last edited by Taukir')->assertSee('Edit history (1)')->assertSee('Rate was typed wrong')->assertSee('bKash showed 5,500')->assertSee('Added by Taukir');
        $h = $page->viewData('history')['lot:'.$lot];
        $edit = collect($h)->firstWhere('what', 'Edited');
        $this->assertSame('Taukir', $edit['by']);
        $this->assertContains(['field' => 'Rate', 'from' => '125.00', 'to' => '126.00'], $edit['changes']);
        $this->assertContains(['field' => 'Taka', 'from' => '৳12,500.00', 'to' => '৳12,600.00'], $edit['changes']);

        // Fewer dollars than ads already used: refused.
        app(AdCostService::class)->saveSpend($this->account, '2026-11-05', ['spend_usd' => 60], 'manual');
        app(AdCostService::class)->rebuild();
        $this->put(route('usd-lots.update', $lot), ['purpose_id' => $this->purpose, 'purchased_on' => '2026-11-02', 'usd' => 50, 'rate' => 126, 'reason' => 'less'])->assertSessionHasErrors('usd');
        $this->put(route('usd-lots.update', $lot), ['purpose_id' => $this->purpose, 'purchased_on' => '2026-11-02', 'usd' => 80, 'rate' => 126, 'reason' => 'Only 80 came'])->assertSessionHasNoErrors();
        $this->assertSame(20.0, (float) DB::table('usd_lots')->value('usd_remaining'));

        // Delete: the payment moves to Deleted and is no longer counted; a purchase used for ads cannot go.
        $this->delete(route('usd-lots.payments.destroy', $pay))->assertSessionHas('success');
        $this->assertSame(0, DB::table('vendor_payments')->count());
        $this->assertSame(1, DB::table('ad_dollar_trash')->count());
        $this->assertEqualsWithDelta(80 * 126, $v()->due, 0.01);
        $this->delete(route('usd-lots.destroy', $lot))->assertSessionHas('error');
        $this->get(route('usd-lots.index'))->assertSee('Deleted by Taukir')->assertSee('Put back')->assertDontSee('Delete all for good');

        // The keeper cannot delete for good; the owner can, one or all. Put back restores the same entry and its history.
        $trash = DB::table('ad_dollar_trash')->value('id');
        $this->delete(route('usd-lots.trash.purge', $trash))->assertForbidden();
        $this->delete(route('usd-lots.trash.purge'))->assertForbidden();
        $this->post(route('usd-lots.trash.restore', $trash))->assertSessionHas('success');
        $this->assertSame($pay, (int) DB::table('vendor_payments')->value('id'));
        $this->assertEqualsWithDelta(80 * 126 - 5500, $v()->due, 0.01);
        $this->assertSame(0, DB::table('ad_dollar_trash')->count());
        $this->get(route('usd-lots.index'))->assertSee('bKash showed 5,500'); // its history came back with it

        $this->delete(route('usd-lots.payments.destroy', $pay));
        $this->post(route('usd-lots.payments.store'), ['vendor_id' => $this->vendor, 'amount_bdt' => 100, 'direction' => 'out', 'paid_on' => '2026-11-04', 'payment_method_id' => $m]);
        $this->delete(route('usd-lots.payments.destroy', DB::table('vendor_payments')->value('id')));
        $this->assertSame(2, DB::table('ad_dollar_trash')->count());
        $this->actingAs($this->owner);
        $this->get(route('usd-lots.index'))->assertSee('Delete all for good');
        $this->delete(route('usd-lots.trash.purge', DB::table('ad_dollar_trash')->min('id')))->assertSessionHas('success');
        $this->assertSame(1, DB::table('ad_dollar_trash')->count());
        $this->delete(route('usd-lots.trash.purge'))->assertSessionHas('success');
        $this->assertSame(0, DB::table('ad_dollar_trash')->count());
        $this->assertEqualsWithDelta(80 * 126, $v()->due, 0.01);
        // The log keeps every step, also what was deleted for good.
        $this->assertSame(2, DB::table('activity_log')->where('action', 'vendor_payment.purged')->count());
        $this->get(route('usd-lots.index'))->assertSee('Deleted for good');

        // Someone with only the view right sees the page but no Edit, Delete or Add, and cannot post.
        $viewer = User::factory()->create();
        $viewer->roles()->attach($this->role(['marketing.view'], [], 'Viewer')->id);
        app(PermissionService::class)->bump();
        $this->actingAs($viewer)->get(route('usd-lots.index'))->assertOk()->assertDontSee('Add transaction')->assertDontSee('Save changes');
        $this->put(route('usd-lots.update', $lot), ['purpose_id' => $this->purpose, 'purchased_on' => '2026-11-02', 'usd' => 80, 'rate' => 130, 'reason' => 'x y z'])->assertForbidden();
        $this->delete(route('usd-lots.destroy', $lot))->assertForbidden();
    }

    /** Owner 2026-12-02: a bank account keeps branch, routing number and SWIFT; money paid with a purchase names their account. */
    public function test_bank_details_and_the_account_paid_with_a_purchase(): void
    {
        $this->actingAs($this->owner);
        $m = DB::table('payment_methods')->value('id');
        $this->post(route('usd-lots.vendors.store'), ['name' => 'Bank Vendor', 'accounts' => [
            ['kind' => 'bank', 'account_no' => '1234567890', 'bank_name' => 'City Bank', 'branch_name' => 'Gulshan', 'routing_no' => '225 261-732', 'swift_code' => 'cibl bddh', 'holder_name' => 'Sayem'],
            ['kind' => 'bkash', 'account_no' => '01712345678', 'branch_name' => 'ignored', 'routing_no' => '999', 'swift_code' => 'XX'],
        ]])->assertSessionHasErrors('accounts.0.swift_code'); // a space in the SWIFT code: refused
        $this->post(route('usd-lots.vendors.store'), ['name' => 'Bank Vendor', 'accounts' => [
            ['kind' => 'bank', 'account_no' => '1234567890', 'bank_name' => 'City Bank', 'branch_name' => 'Gulshan', 'routing_no' => '225 261-732', 'swift_code' => 'ciblbddh', 'holder_name' => 'Sayem'],
            ['kind' => 'bkash', 'account_no' => '01712345678', 'branch_name' => 'ignored', 'routing_no' => '999', 'swift_code' => 'XX'],
        ]])->assertSessionHasNoErrors();
        $v = DB::table('ad_vendors')->where('name', 'Bank Vendor')->value('id');
        [$bank, $bkash] = DB::table('ad_vendor_accounts')->where('vendor_id', $v)->orderBy('id')->get()->all();
        $this->assertSame(['Gulshan', '225261732', 'CIBLBDDH'], [$bank->branch_name, $bank->routing_no, $bank->swift_code]);
        $this->assertSame([null, null, null], [$bkash->branch_name, $bkash->routing_no, $bkash->swift_code]); // only a bank keeps them
        $this->get(route('usd-lots.index'))->assertSee('Bank · City Bank · Gulshan · 1234567890 · Sayem')->assertSee('Routing 225261732')->assertSee('SWIFT CIBLBDDH');
        $this->post(route('usd-lots.vendors.store'), ['name' => 'Bad Routing', 'accounts' => [['kind' => 'bank', 'account_no' => '1', 'bank_name' => 'B', 'routing_no' => 'abc']]])->assertSessionHasErrors('accounts.0.routing_no');

        // Bought dollars and paid part now, to their bank account: the payment names it.
        $this->post(route('usd-lots.store'), ['purpose_id' => $this->purpose, 'vendor_id' => $v, 'purchased_on' => '2026-11-02', 'usd' => 100, 'rate' => 125, 'paid_bdt' => 5000, 'payment_method_id' => $m,
            'vendor_account_id' => $bank->id, 'due_date' => '2026-12-20', '_tx' => 'lot'])->assertSessionHasNoErrors();
        $this->assertSame($bank->id, (int) DB::table('vendor_payments')->where('vendor_id', $v)->value('vendor_account_id'));
        $this->get(route('usd-lots.index'))->assertSee('to Bank · City Bank · Gulshan · 1234567890 · Sayem');
        // The accounts are picked by themselves next time (owner 2026-12-02): theirs = the one paid to last (before any
        // payment, their first); ours = the one the last payment went from. Both can still be changed.
        $page = $this->get(route('usd-lots.index'))->assertOk();
        $this->assertSame((string) $bank->id, $page->viewData('defaultAccount')[$v]);
        $this->assertSame((string) $m, $page->viewData('defaultMethod'));
        $this->post(route('usd-lots.payments.store'), ['vendor_id' => $v, 'amount_bdt' => 100, 'direction' => 'out', 'paid_on' => '2026-11-03', 'payment_method_id' => $m, 'vendor_account_id' => $bkash->id]);
        $this->assertSame((string) $bkash->id, $this->get(route('usd-lots.index'))->viewData('defaultAccount')[$v]);
        // Another vendor's account on a purchase: refused, nothing saved. No money paid now: no account kept.
        $other = DB::table('ad_vendor_accounts')->insertGetId(['vendor_id' => $this->vendor, 'kind' => 'rocket', 'account_no' => '01811111111', 'is_active' => true]);
        $this->post(route('usd-lots.store'), ['purpose_id' => $this->purpose, 'vendor_id' => $v, 'purchased_on' => '2026-11-03', 'usd' => 10, 'rate' => 125, 'paid_bdt' => 1250, 'payment_method_id' => $m, 'vendor_account_id' => $other, '_tx' => 'lot'])->assertSessionHasErrors('vendor_account_id');
        $this->assertSame(1, DB::table('usd_lots')->where('vendor_id', $v)->count());
    }

    public function test_spend_uses_oldest_lot_first_and_rebuilds_when_a_day_changes(): void
    {
        $this->lot(100, 120, '2026-09-01');
        $this->lot(100, 125, '2026-09-10');
        $costs = app(AdCostService::class);
        $costs->saveSpend($this->account, '2026-09-20', ['spend_usd' => 80], 'manual');
        $costs->saveSpend($this->account, '2026-09-21', ['spend_usd' => 50], 'manual');
        $costs->rebuild();

        $cost = fn ($d) => (float) DB::table('ad_spend_daily')->where('spend_date', $d)->value('bdt_cost');
        $this->assertSame(9600.0, $cost('2026-09-20'));            // 80 x 120
        $this->assertSame(20 * 120 + 30 * 125.0, $cost('2026-09-21')); // rest of lot 1, then lot 2
        $this->assertSame(70.0, (float) DB::table('usd_lots')->sum('usd_remaining'));

        // A re-pull corrects the first day: everything after is re-costed.
        $costs->saveSpend($this->account, '2026-09-20', ['spend_usd' => 100], 'api');
        $costs->rebuild();
        $this->assertSame(12000.0, $cost('2026-09-20'));
        $this->assertSame(50 * 125.0, $cost('2026-09-21'));
    }

    /** Owner 2026-12-12: for any dates, dollars bought from several vendors at several rates, the taka, the average rate and what ads spent. */
    public function test_the_summary_adds_up_dollars_bought_at_many_rates_for_the_dates_chosen(): void
    {
        $b = DB::table('ad_vendors')->insertGetId(['name' => 'T5 TEST Vendor B', 'is_active' => true]);
        $c = DB::table('ad_vendors')->insertGetId(['name' => 'T5 TEST Vendor C', 'is_active' => true]);
        $costs = app(AdCostService::class);
        $buy = fn (int $v, float $usd, float $rate, string $d) => $costs->addLot(['vendor_id' => $v, 'purpose_id' => $this->purpose, 'purchased_on' => $d, 'usd' => $usd, 'rate' => $rate, 'due_date' => '2026-12-31'], $this->owner);
        $buy($this->vendor, 100, 130, '2026-10-15'); // before the dates: left out of bought, but ads spend it first
        $buy($this->vendor, 1000, 125, '2026-11-02');
        $buy($this->vendor, 200, 126, '2026-11-30');
        $buy($b, 500, 127, '2026-11-10');
        $buy($c, 800, 126, '2026-11-01');
        $buy($c, 100, 124, '2026-11-15');
        $buy($c, 300, 128, '2026-11-20');
        $buy($b, 999, 140, '2026-12-01'); // after the dates
        $costs->saveSpend($this->account, '2026-11-20', ['spend_usd' => 150], 'manual');
        $costs->saveSpend($this->account, '2026-12-01', ['spend_usd' => 10], 'manual');
        $costs->rebuild();

        $this->actingAs($this->owner)->get('/usd-lots?s_from=2026-11-01&s_to=2026-11-30')->assertOk()
            ->assertSee('Summary')->assertSee('01 Nov 2026 to 30 Nov 2026')
            // 2,900 dollars, 365,300 taka, 125.97 a dollar; 6 purchases at 6 rates.
            ->assertSeeInOrder(['Dollars bought', '$2,900.00', '6 purchases', 'Taka paid for them', '৳365,300', 'Average rate', '৳125.97'])
            // Ads spent 150: 100 of the October dollars at 130 and 50 of the first November ones (Vendor C, 1 Nov, 126).
            ->assertSeeInOrder(['Spent on ads', '$150.00', '৳19,300', 'rate ৳128.67'])
            // By vendor, most dollars first; a vendor with more than one rate says so.
            ->assertSeeInOrder(['Dollar Bhai', '2 purchases', '$1,200.00', '৳125.17', 'average of 125.00 to 126.00', '৳150,200',
                'T5 TEST Vendor C', '3 purchases', '$1,200.00', '৳126.33', 'average of 124.00 to 128.00', '৳151,600',
                'T5 TEST Vendor B', '1 purchase', '$500.00', '৳127.00', '৳63,500', 'Total', '$2,900.00', '৳125.97', '৳365,300'])
            ->assertDontSee('average of 127.00');

        // Dates typed the wrong way round are turned round; a wrong date falls back to this month.
        $this->get('/usd-lots?s_from=2026-11-30&s_to=2026-11-01')->assertSee('01 Nov 2026 to 30 Nov 2026')->assertSee('$2,900.00');
        $this->get('/usd-lots?s_from=2026-11-31&s_to=junk')->assertOk()->assertSee(today()->startOfMonth()->format('d M Y').' to '.today()->format('d M Y'));
        // One day: only that day's purchase; a day with nothing says so.
        $this->get('/usd-lots?s_from=2026-11-15&s_to=2026-11-15')->assertSeeInOrder(['$100.00', '1 purchase', '৳12,400', '৳124.00']);
        $this->get('/usd-lots?s_from=2026-11-16&s_to=2026-11-19')->assertSee('No dollars bought in these dates.')->assertSee('Average rate');
        // Ad spend with no bought dollars behind it is said, not hidden.
        $costs->saveSpend($this->account, '2026-11-21', ['spend_usd' => 5000], 'manual');
        $costs->rebuild();
        $this->get('/usd-lots?s_from=2026-11-01&s_to=2026-11-30')->assertSee('has no bought dollars behind it yet');
    }

    /** Owner 2026-12-12: Ad spend has one Add button; the popup asks what (a day's spend, a CSV, an ad account), a refused save opens it again with what was typed. */
    public function test_ad_spend_adds_through_one_popup_and_a_refused_save_reopens_it(): void
    {
        $this->actingAs($this->owner)->get(route('marketing.index'))->assertOk()
            ->assertSee("open-modal', 'add-ad'", false)->assertSee('What do you want to add?')
            ->assertSeeInOrder(["A day's spend", 'Import CSV', 'Ad account'], false)
            ->assertDontSee('Add a day by hand')->assertSee('Main'); // the accounts list stays
        $page = fn () => $this->get(route('marketing.index'));

        // A day's spend: refused without an account, the popup opens on that form with the dollars kept.
        $this->from(route('marketing.index'))->post(route('marketing.spend.store'), ['_add' => 'spend', 'spend_date' => '2026-12-10', 'spend_usd' => '42.50'])->assertSessionHasErrors('ad_account_id');
        $page()->assertSee('open: true', false)->assertSee('Not saved. Please fix:')->assertSee("type: 'spend'", false)->assertSee('value="42.50"', false);
        $this->post(route('marketing.spend.store'), ['_add' => 'spend', 'ad_account_id' => $this->account, 'spend_date' => '2026-12-10', 'spend_usd' => '42.50'])->assertSessionHas('success');
        $this->assertSame(42.5, (float) DB::table('ad_spend_daily')->where('spend_date', '2026-12-10')->value('spend_usd'));

        // An ad account: refused without a name, the popup opens on the account form with the id kept.
        $this->from(route('marketing.index'))->post(route('marketing.accounts.store'), ['_add' => 'account', 'platform' => 'google', 'external_id' => 'T5TEST1', 'timezone' => 'Asia/Dhaka'])->assertSessionHasErrors('name');
        $page()->assertSee("type: 'account'", false)->assertSee('value="T5TEST1"', false);
        $this->post(route('marketing.accounts.store'), ['_add' => 'account', 'platform' => 'google', 'name' => 'T5 TEST Google', 'timezone' => 'Asia/Dhaka'])->assertSessionHas('success');
        $page()->assertSee('T5 TEST Google')->assertSee('open: false', false);

        // A CSV: refused without a file, the popup opens on Import CSV.
        $this->from(route('marketing.index'))->post(route('marketing.import'), ['_add' => 'csv', 'ad_account_id' => $this->account])->assertSessionHasErrors('file');
        $page()->assertSee("type: 'csv'", false)->assertSee('Not saved. Please fix:');
        // An account renamed in the list (no popup) never opens the popup.
        $this->from(route('marketing.index'))->put(route('marketing.accounts.update', $this->account), ['name' => ''])->assertSessionHasErrors('name');
        $page()->assertDontSee('Not saved. Please fix:');
    }

    public function test_spend_beyond_all_lots_is_flagged_unfunded(): void
    {
        $this->lot(10, 120, '2026-09-01');
        app(AdCostService::class)->saveSpend($this->account, '2026-09-02', ['spend_usd' => 15], 'manual');
        app(AdCostService::class)->rebuild();

        $row = DB::table('ad_spend_daily')->first();
        $this->assertSame(5.0, (float) $row->unfunded_usd);
        $this->assertSame(10 * 120 + 5 * 120.0, (float) $row->bdt_cost);
    }

    public function test_vendor_dues_and_reminder(): void
    {
        $this->lot(100, 120, today()->toDateString(), 5000, today()->toDateString());
        $v = app(AdCostService::class)->vendorBalances()->first();
        $this->assertSame(7000.0, $v->due);

        $this->artisan('vendors:due-reminders')->expectsOutputToContain('1 reminder')->assertSuccessful();
        $this->actingAs($this->owner)->post(route('usd-lots.payments.store'), ['vendor_id' => $this->vendor, 'amount_bdt' => 7000,
            'paid_on' => today()->toDateString(), 'payment_method_id' => DB::table('payment_methods')->value('id')])->assertSessionHas('success');
        $this->assertSame(0.0, app(AdCostService::class)->vendorBalances()->first()->due);
    }

    public function test_buying_on_credit_needs_no_date_and_a_refusal_is_said_in_words(): void
    {
        // Fully on credit with no pay-by date (owner 2026-12-03): saved, owed, but no reminder and nothing overdue.
        $this->actingAs($this->owner)->post(route('usd-lots.store'), ['purpose_id' => $this->purpose, 'vendor_id' => $this->vendor,
            'purchased_on' => today()->toDateString(), 'usd' => 430, 'rate' => 127, '_tx' => 'lot'])->assertSessionHasNoErrors();
        $v = app(AdCostService::class)->vendorBalances()->firstWhere('id', $this->vendor);
        $this->assertSame([54610.0, null], [(float) $v->due, $v->next_due]);
        Artisan::call('vendors:due-reminders');
        $this->assertSame(0, DB::table('app_notifications')->where('title', 'like', 'Pay %')->count());

        // A refused entry comes back open, with what was typed and every reason in words.
        $this->from(route('usd-lots.index'))->followingRedirects()->post(route('usd-lots.store'), ['vendor_id' => $this->vendor,
            'purchased_on' => today()->toDateString(), 'usd' => 430, 'rate' => 127, '_tx' => 'lot'])
            ->assertOk()->assertSee('Not saved. Please fix:')->assertSee('Choose what these dollars are for.')->assertSee("usd: '430'", false)->assertSee("rate: '127'", false);
        $this->from(route('usd-lots.index'))->followingRedirects()->post(route('usd-lots.payments.store'), ['vendor_id' => $this->vendor, 'amount_bdt' => 1000,
            'paid_on' => today()->toDateString(), '_tx' => 'paid'])->assertOk()->assertSee('Not saved. Please fix:')->assertSee('payment method id field is required');
    }

    public function test_the_live_server_never_makes_ad_spend_up_and_a_pull_never_writes_over_a_typed_day(): void
    {
        // A typed day stays as typed when the spend is pulled (here by the pretend driver of a test server).
        DB::table('ad_spend_daily')->insert(['ad_account_id' => $this->account, 'spend_date' => today()->toDateString(), 'spend_usd' => 7.5, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->owner)->post(route('marketing.pull'))->assertSessionHas('success');
        $this->assertEquals(7.5, DB::table('ad_spend_daily')->where('spend_date', today()->toDateString())->value('spend_usd'));
        $this->assertSame('manual', DB::table('ad_spend_daily')->where('spend_date', today()->toDateString())->value('source'));
        $this->assertSame(2, DB::table('ad_spend_daily')->where('ad_account_id', $this->account)->where('source', 'fake')->count());

        // On the live server an account with no Meta connection is not pulled at all, and the button says so.
        DB::table('ad_spend_daily')->where('source', 'fake')->delete();
        $this->app['env'] = 'production';
        try {
            $this->withoutMiddleware(ValidateCsrfToken::class) // the form token is only waived on a test server
                ->withSession(['two_factor_passed' => $this->owner->id])
                ->post(route('marketing.pull'))->assertSessionHas('error', 'Nothing was pulled: no ad account is connected to Meta. Enter the spend by hand or import a file.');
        } finally {
            $this->app['env'] = 'testing';
        }
        $this->assertSame(0, DB::table('ad_spend_daily')->where('source', 'fake')->count());
        $this->assertSame(1, DB::table('ad_spend_daily')->count()); // the typed day only
        $this->assertSame(1, DB::table('ad_cost_days')->count()); // and the days whose spend is gone cost nothing any more
    }

    public function test_csv_import_pull_and_pages(): void
    {
        $this->lot(1000, 122, '2026-09-01');
        $csv = UploadedFile::fake()->createWithContent('google.csv', "Day,Cost,Clicks,Impr.\n2026-10-01,25.50,40,3000\n2026-10-02,\"1,000\",10,100\nbad,x,1,1\n");
        $this->actingAs($this->owner)->post(route('marketing.import'), ['ad_account_id' => $this->account, 'file' => $csv])->assertSessionHas('success');
        $this->assertSame(2, DB::table('ad_spend_daily')->where('source', 'import')->count());
        $this->assertSame(25.5 * 122, (float) DB::table('ad_spend_daily')->where('spend_date', '2026-10-01')->value('bdt_cost'));

        $this->post(route('marketing.pull'))->assertSessionHas('success'); // fake driver, last 3 days
        $this->assertGreaterThanOrEqual(3, DB::table('ad_spend_daily')->where('source', 'fake')->count());
        $this->assertSame(DB::table('ad_spend_daily')->distinct()->count('spend_date'), DB::table('ad_cost_days')->count());

        $this->get(route('marketing.index', ['from' => '2026-09-25', 'to' => today()->toDateString()]))->assertOk()->assertSee('Delivered ROAS');
        $this->get(route('usd-lots.index'))->assertOk()->assertSee('Dollar Bhai');
        $this->get(route('analysis.index'))->assertOk()->assertDontSee('Profit after ads'); // profit is off for now
        config(['app.dashboard_profit' => true]);
        $this->get(route('analysis.index'))->assertOk()->assertSee('Profit after ads');
    }

    public function test_typing_mistakes_are_fixed_or_deleted(): void
    {
        $this->actingAs($this->owner)->put(route('usd-lots.vendors.update', $this->vendor), ['name' => 'Dollar Bhai Ctg', 'phone' => '01712345678'])->assertSessionHas('success');
        $this->assertSame('Dollar Bhai Ctg', DB::table('ad_vendors')->where('id', $this->vendor)->value('name'));
        $this->put(route('marketing.accounts.update', $this->account), ['name' => 'Main page', 'external_id' => 'act_1'])->assertSessionHas('success');
        $this->assertSame('act_1', DB::table('ad_accounts')->where('id', $this->account)->value('external_id'));

        // A lot whose dollars were used stays; an untouched one goes.
        $this->lot(100, 120, '2026-09-01');
        $this->lot(50, 125, '2026-09-02');
        app(AdCostService::class)->saveSpend($this->account, '2026-09-20', ['spend_usd' => 10], 'manual');
        app(AdCostService::class)->rebuild();
        [$used, $fresh] = DB::table('usd_lots')->orderBy('id')->pluck('id')->all();
        $this->get(route('usd-lots.index'))->assertOk()->assertSee('lot-del-'.$fresh, false)->assertDontSee('lot-del-'.$used.'"', false);
        $this->delete(route('usd-lots.destroy', $used))->assertSessionHas('error');
        $this->delete(route('usd-lots.destroy', $fresh))->assertSessionHas('success');
        $this->assertSame(1, DB::table('usd_lots')->count());

        $this->post(route('usd-lots.payments.store'), ['vendor_id' => $this->vendor, 'amount_bdt' => 500, 'paid_on' => today()->toDateString(), 'payment_method_id' => DB::table('payment_methods')->value('id')]);
        $pay = DB::table('vendor_payments')->value('id');
        $this->delete(route('usd-lots.payments.destroy', $pay))->assertSessionHas('success');
        $this->assertSame(0, DB::table('vendor_payments')->count());
    }

    public function test_vendor_opening_advance_ledger_and_next_due(): void
    {
        $this->actingAs($this->owner);
        $method = DB::table('payment_methods')->value('id');
        // A new vendor who already held ৳5,000 of our money before the app.
        $this->post(route('usd-lots.vendors.store'), ['name' => 'Dollar Ghor', 'opening_amount' => 5000, 'opening_side' => 'advance', 'opening_on' => '2026-09-01'])->assertSessionHas('success');
        $v = (int) DB::table('ad_vendors')->where('name', 'Dollar Ghor')->value('id');
        $this->assertSame(-5000.0, (float) DB::table('ad_vendors')->where('id', $v)->value('opening_balance'));

        // 100 dollars at 122 = 12,200; the advance covers 5,000, so 7,200 is owed by the lot's due date.
        $this->post(route('usd-lots.store'), ['purpose_id' => $this->purpose, 'vendor_id' => $v, 'purchased_on' => '2026-09-05', 'usd' => 100, 'rate' => 122, 'due_date' => '2026-09-20']);
        $bal = fn () => app(AdCostService::class)->vendorBalances()->firstWhere('id', $v);
        $this->assertSame([7200.0, 0.0, '2026-09-20'], [$bal()->due, $bal()->advance, $bal()->next_due]);

        // Paying 10,000 clears it and leaves 2,800 as our advance.
        $this->post(route('usd-lots.payments.store'), ['vendor_id' => $v, 'amount_bdt' => 10000, 'paid_on' => '2026-09-10', 'payment_method_id' => $method]);
        $this->assertSame([0.0, 2800.0, null], [$bal()->due, $bal()->advance, $bal()->next_due]);

        $this->get(route('usd-lots.index'))->assertOk()->assertSee('Advance ৳2,800')->assertSee('We will get')->assertSee('paid in advance');
        $this->get(route('usd-lots.vendor', $v))->assertOk()->assertSee('Opening balance')->assertSee('we owe ৳7,200')->assertSee('advance ৳2,800');

        // Editing the name keeps the opening balance (the form sends it back).
        $this->put(route('usd-lots.vendors.update', $v), ['name' => 'Dollar Ghor Ctg', 'opening_amount' => 5000, 'opening_side' => 'advance', 'opening_on' => '2026-09-01']);
        $this->assertSame(-5000.0, (float) DB::table('ad_vendors')->where('id', $v)->value('opening_balance'));
    }

    public function test_an_ads_manager_csv_gives_campaign_adset_and_ad_results(): void
    {
        $this->lot(1000, 120, '2026-09-01');
        DB::table('ad_accounts')->where('id', $this->account)->update(['external_id' => 'act_111']);
        $csv = "\xEF\xBB\xBFAccount ID,Campaign name,Ad set name,Ad name,Day,Amount spent (USD),Results,Result indicator,Impressions,Link clicks,Messaging conversations started\n"
            ."111,Dates Oct,Dhaka 25-45,Video A,2026-10-01,10.00,20,actions:onsite_conversion.messaging_conversation_started_7d,5000,90,20\n"
            ."111,Dates Oct,Dhaka 25-45,Video B,2026-10-01,5.00,5,actions:onsite_conversion.messaging_conversation_started_7d,2000,30,5\n"
            ."111,Nuts,All BD,Photo,2026-10-02,4.00,2,actions:offsite_conversion.fb_pixel_purchase,1000,10,0\n"
            ."999,Other,X,Y,2026-10-02,1.00,1,a,1,1,1\n"
            .",,,,,20.00,,,,,\n";
        $this->actingAs($this->owner)->post(route('campaigns.import'), ['file' => UploadedFile::fake()->createWithContent('ads.csv', $csv), 'fill_daily' => 1])
            ->assertSessionHas('error'); // one unknown account id is reported
        $this->assertSame(3, DB::table('ad_insights')->count());
        // The account's daily spend came from the same file, and its taka cost from the lot.
        $this->assertSame(15.0, (float) DB::table('ad_spend_daily')->where('spend_date', '2026-10-01')->value('spend_usd'));
        $this->assertSame(1800.0, (float) DB::table('ad_spend_daily')->where('spend_date', '2026-10-01')->value('bdt_cost'));

        $q = ['from' => '2026-10-01', 'to' => '2026-10-02'];
        $this->get(route('campaigns.index', $q))->assertOk()->assertSee('Dates Oct')->assertSee('$15.00')->assertSee('৳1,800')->assertSee('৳72'); // 1,800 / 25 results
        $this->get(route('campaigns.index', $q + ['level' => 'ad']))->assertOk()->assertSee('Video B')->assertSee('Dates Oct › Dhaka 25-45');

        // The same file again replaces, it does not add.
        $this->post(route('campaigns.import'), ['file' => UploadedFile::fake()->createWithContent('ads.csv', $csv), 'fill_daily' => 1]);
        $this->assertSame(3, DB::table('ad_insights')->count());

        $this->post(route('campaigns.import'), ['file' => UploadedFile::fake()->createWithContent('bad.csv', "Name,Cost\nA,1\n")])->assertSessionHasErrors('file');
    }

    public function test_an_advance_covers_lots_and_one_ad_is_not_counted_twice(): void
    {
        $this->actingAs($this->owner);
        // Opening advance 10,000; lot 1 8,000 due 5 Oct is covered, lot 2 12,000 due 20 Oct is the next due.
        DB::table('ad_vendors')->where('id', $this->vendor)->update(['opening_balance' => -10000, 'opening_on' => '2026-09-01']);
        $this->post(route('usd-lots.store'), ['purpose_id' => $this->purpose, 'vendor_id' => $this->vendor, 'purchased_on' => '2026-09-02', 'usd' => 80, 'rate' => 100, 'due_date' => '2026-10-05']);
        $this->post(route('usd-lots.store'), ['purpose_id' => $this->purpose, 'vendor_id' => $this->vendor, 'purchased_on' => '2026-09-03', 'usd' => 120, 'rate' => 100, 'due_date' => '2026-10-20']);
        $v = app(AdCostService::class)->vendorBalances()->firstWhere('id', $this->vendor);
        $this->assertSame([10000.0, '2026-10-20'], [$v->due, $v->next_due]);

        // The same ad as day rows, then as a whole-month row: the month row is refused, not added.
        DB::table('ad_accounts')->where('id', $this->account)->update(['external_id' => 'act_5']);
        $daily = "Account ID,Campaign name,Ad name,Day,Amount spent (USD),Results\n5,C1,A1,2026-10-01,10,2\n";
        $this->post(route('campaigns.import'), ['file' => UploadedFile::fake()->createWithContent('d.csv', $daily)]);
        $month = "Account ID,Campaign name,Ad name,Reporting starts,Reporting ends,Amount spent (USD),Results\n5,C1,A1,2026-10-01,2026-10-31,300,60\n";
        $this->post(route('campaigns.import'), ['file' => UploadedFile::fake()->createWithContent('m.csv', $month)])->assertSessionHas('error');
        $this->assertSame(10.0, (float) DB::table('ad_insights')->sum('spend_usd'));
    }

    public function test_daily_import_adds_rows_of_one_day_and_refuses_a_month_report(): void
    {
        $this->lot(1000, 120, '2026-09-01');
        $this->actingAs($this->owner);
        // One row per campaign for the same day: added up, not the last one only.
        $daily = "Day,Campaign name,Amount spent (USD)\n2026-09-02,A,10\n2026-09-02,B,5.5\n2026-09-03,A,4\n";
        $this->post(route('marketing.import'), ['ad_account_id' => $this->account, 'file' => UploadedFile::fake()->createWithContent('d.csv', $daily)])->assertSessionHas('success');
        $this->assertSame(15.5, (float) DB::table('ad_spend_daily')->where('spend_date', '2026-09-02')->value('spend_usd'));
        $this->assertSame(4.0, (float) DB::table('ad_spend_daily')->where('spend_date', '2026-09-03')->value('spend_usd'));

        // A month by campaign is refused with the way to do it, and saves nothing.
        $month = "\"Reporting starts\",\"Reporting ends\",\"Campaign name\",\"Amount spent (USD)\"\n2026-09-01,2026-09-30,A,1582.79\n2026-09-01,2026-09-30,B,0\n";
        $this->post(route('marketing.import'), ['ad_account_id' => $this->account, 'file' => UploadedFile::fake()->createWithContent('m.csv', $month)])
            ->assertSessionHas('error');
        $this->assertNull(DB::table('ad_spend_daily')->where('spend_date', '2026-09-01')->value('spend_usd'));
    }

    public function test_dollars_go_to_a_purpose_and_each_ad_account_spends_its_own(): void
    {
        $this->actingAs($this->owner);
        $base = ['vendor_id' => $this->vendor, 'purchased_on' => '2026-11-02', 'due_date' => '2026-12-20', '_tx' => 'lot'];

        // No purpose: refused. A purpose out of use: refused.
        $this->post(route('usd-lots.store'), $base + ['usd' => 100, 'rate' => 120])->assertSessionHasErrors('purpose_id');
        $this->assertSame(0, DB::table('usd_lots')->count());

        // A second ad account and a subscription, added from the page. The ad account also lands on the ad account list.
        $this->post(route('usd-lots.purposes.store'), ['type' => 'Ad account', 'name' => 'T5 TEST 2', '_purpose' => 'new'])->assertSessionHasErrors('platform');
        $this->post(route('usd-lots.purposes.store'), ['type' => 'Ad account', 'name' => 'T5 TEST 2', 'platform' => 'meta', '_purpose' => 'new'])->assertSessionHasNoErrors();
        $this->post(route('usd-lots.purposes.store'), ['type' => 'ad account', 'name' => 't5 test 2', 'platform' => 'meta', '_purpose' => 'new'])->assertSessionHasErrors('name'); // same name twice
        $two = DB::table('dollar_purposes')->where('name', 'T5 TEST 2')->first();
        $this->assertSame('T5 TEST 2', DB::table('ad_accounts')->where('id', $two->ad_account_id)->value('name'));
        $sub = DB::table('dollar_purposes')->where('name', 'Meta subscription')->value('id');

        // Account Main gets $100 @120, account two $100 @130, the subscription $40 @125.
        $this->post(route('usd-lots.store'), $base + ['purpose_id' => $this->purpose, 'usd' => 100, 'rate' => 120])->assertSessionHasNoErrors();
        $this->post(route('usd-lots.store'), $base + ['purpose_id' => $two->id, 'usd' => 100, 'rate' => 130])->assertSessionHasNoErrors();
        $this->post(route('usd-lots.store'), $base + ['purpose_id' => $sub, 'usd' => 40, 'rate' => 125])->assertSessionHasNoErrors();
        [$a, $b, $c] = DB::table('usd_lots')->orderBy('id')->pluck('id')->all();

        // The subscription dollars are spent at once and are not "dollars left"; the vendor is still owed for all three.
        $this->assertSame(0.0, (float) DB::table('usd_lots')->where('id', $c)->value('usd_remaining'));
        $this->assertSame(200.0, (float) DB::table('usd_lots')->sum('usd_remaining'));
        $this->assertSame(30000.0, (float) app(AdCostService::class)->vendorBalances()->firstWhere('id', $this->vendor)->due);

        // Account two spends $30: it comes from its own dollars at 130, not from the older ones of Main.
        app(AdCostService::class)->saveSpend($two->ad_account_id, '2026-11-03', ['spend_usd' => 30], 'manual');
        app(AdCostService::class)->rebuild();
        $this->assertSame(3900.0, (float) DB::table('ad_spend_daily')->where('ad_account_id', $two->ad_account_id)->value('bdt_cost'));
        $this->assertSame([100.0, 70.0, 0.0], DB::table('usd_lots')->orderBy('id')->pluck('usd_remaining')->map(fn ($v) => (float) $v)->all());

        // More than the account holds: the rest is unfunded, the other account's dollars are not touched.
        app(AdCostService::class)->saveSpend($two->ad_account_id, '2026-11-04', ['spend_usd' => 90], 'manual');
        app(AdCostService::class)->rebuild();
        $this->assertSame(20.0, (float) DB::table('ad_spend_daily')->where('spend_date', '2026-11-04')->value('unfunded_usd'));
        $this->assertSame(100.0, (float) DB::table('usd_lots')->where('id', $a)->value('usd_remaining'));

        // Bought = ad accounts + other purposes, to the cent.
        $this->assertSame((float) DB::table('usd_lots')->sum('usd'), 100.0 + 100.0 + 40.0);

        // A purchase ads already used cannot change its purpose or be deleted; an untouched one can, with the reason logged.
        $edit = ['purchased_on' => '2026-11-02', 'due_date' => '2026-12-20', 'reason' => 'Wrong purpose picked'];
        $this->put(route('usd-lots.update', $b), $edit + ['purpose_id' => $this->purpose, 'usd' => 100, 'rate' => 130, '_edit' => 'lot:'.$b])->assertSessionHasErrors('purpose_id');
        $this->delete(route('usd-lots.destroy', $b))->assertSessionHas('error');
        $this->put(route('usd-lots.update', $c), $edit + ['purpose_id' => $this->purpose, 'usd' => 40, 'rate' => 125, '_edit' => 'lot:'.$c])->assertSessionHasNoErrors();
        $this->assertSame(40.0, (float) DB::table('usd_lots')->where('id', $c)->value('usd_remaining')); // now ad dollars of Main
        $log = ActivityLog::where('action', 'usd_lot.updated')->where('subject_id', $c)->latest('id')->first();
        $this->assertSame($sub, (int) $log->before['purpose_id']);
        $this->assertSame('Wrong purpose picked', $log->after['reason']);
        $this->put(route('usd-lots.update', $c), $edit + ['purpose_id' => $sub, 'usd' => 40, 'rate' => 125])->assertSessionHasNoErrors();

        // Delete and put back: the purpose comes back with it, and a subscription purchase is deletable though nothing is "left".
        $this->delete(route('usd-lots.destroy', $c))->assertSessionHas('success');
        $this->post(route('usd-lots.trash.restore', DB::table('ad_dollar_trash')->value('id')))->assertSessionHas('success');
        $this->assertSame($sub, (int) DB::table('usd_lots')->where('id', $c)->value('purpose_id'));
        $this->assertSame(0.0, (float) DB::table('usd_lots')->where('id', $c)->value('usd_remaining'));

        // Rename: old purchases show the new name, the ad account list follows. Out of use: no new purchase, old ones stay.
        $this->put(route('usd-lots.purposes.update', $two->id), ['name' => 'T5 TEST renamed', 'is_active' => 1])->assertSessionHasNoErrors();
        $this->assertSame('T5 TEST renamed', DB::table('ad_accounts')->where('id', $two->ad_account_id)->value('name'));
        $this->get(route('usd-lots.index'))->assertOk()->assertSee('T5 TEST renamed')->assertSee('Purposes')->assertSee('Meta subscription')->assertDontSee('no purpose yet');
        $this->put(route('usd-lots.purposes.update', $sub), ['name' => 'Meta subscription'])->assertSessionHasNoErrors();
        $this->post(route('usd-lots.store'), $base + ['purpose_id' => $sub, 'usd' => 10, 'rate' => 125])->assertSessionHasErrors('purpose_id');
        $this->get(route('usd-lots.index', ['purpose' => $sub]))->assertOk()->assertSee('$40.00');

        // A purchase from before purposes: counted, flagged on the page, and it can pay for any account after that account's own.
        DB::table('usd_lots')->insert(['vendor_id' => $this->vendor, 'purchased_on' => '2026-10-01', 'usd' => 50, 'rate' => 110, 'bdt_total' => 5500, 'usd_remaining' => 50, 'created_at' => now(), 'updated_at' => now()]);
        app(AdCostService::class)->rebuild();
        $this->assertSame(0.0, (float) DB::table('ad_spend_daily')->where('spend_date', '2026-11-04')->value('unfunded_usd')); // the $20 found its dollars
        $this->get(route('usd-lots.index'))->assertSee('1 purchase has no purpose yet');

        // A new type is the owner's to add; a name under a known type is not.
        $keeper = User::factory()->create();
        $keeper->roles()->attach($this->role(['marketing.view', 'marketing.create'], [], 'T5 TEST keeper')->id);
        app(PermissionService::class)->bump();
        $this->actingAs($keeper)->post(route('usd-lots.purposes.store'), ['type' => 'Hosting', 'name' => 'T5 TEST host', '_purpose' => 'new'])->assertSessionHasErrors('type');
        $this->actingAs($keeper)->post(route('usd-lots.purposes.store'), ['type' => 'Subscription', 'name' => 'T5 TEST tool', '_purpose' => 'new'])->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->post(route('usd-lots.purposes.store'), ['type' => 'Hosting', 'name' => 'T5 TEST host', '_purpose' => 'new'])->assertSessionHasNoErrors();
    }
}
