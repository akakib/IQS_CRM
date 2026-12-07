<?php

namespace Tests\Feature;

use App\Models\OrderStatus;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Courier\BookingService;
use App\Services\Courier\SteadfastDriver;
use App\Services\Courier\SteadfastPayoutPull;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderStateMachine;
use App\Services\Reports\HomeMoney;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\CustomerSeeder;
use Database\Seeders\NotificationSeeder;
use Database\Seeders\OrderConfigSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** COD from courier: a statement marks parcels paid; what is missing or short stays visible. */
class CodPayoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_statement_matches_parcels_and_flags_the_short_and_the_unpaid(): void
    {
        (new CatalogSeeder)->run();
        (new CustomerSeeder)->run();
        (new OrderConfigSeeder)->run();
        (new NotificationSeeder)->run();
        OrderStatus::forget();
        Product::factory()->withVariant(1000)->create(['name' => 'Figs']);
        $owner = $this->owner();
        $this->actingAs($owner);

        $cns = [];
        foreach (['01712345671', '01712345672', '01712345673'] as $phone) {
            $o = app(OrderService::class)->create(['channel' => 'messenger', 'phone' => $phone, 'name' => 'Karim', 'address_line' => 'Road 1',
                'items' => [['variant_id' => ProductVariant::first()->id, 'qty' => 1]]], $owner);
            $sm = app(OrderStateMachine::class);
            $sm->transition($o->fresh(), 'record_verified', null, 'rule');
            $sm->transition($o->fresh(), 'confirmed', $owner);
            if (! DB::table('shipments')->where('order_id', $o->id)->exists()) {
                app(BookingService::class)->book([$o->id], $owner);
            }
            DB::table('shipments')->where('order_id', $o->id)->update(['final_at' => now()->subDays(9), 'collected_amount' => 1060, 'delivery_charge' => 60]);
            $cns[] = DB::table('shipments')->where('order_id', $o->id)->value('consignment_id');
        }

        $this->get(route('cod.index'))->assertOk()->assertSee('Still owed by the courier:')->assertSee('৳3,000')->assertSee('9 days waiting');

        $csv = "\xEF\xBB\xBFConsignment ID,Invoice,Collected Amount,Delivery Charge\n{$cns[0]},X,1060,60\n{$cns[1]},X,\"1,000\",60\n999999999,X,500,60\n,,3620,180\n";
        $this->post(route('cod.upload'), ['file' => UploadedFile::fake()->createWithContent('pay.csv', $csv), 'paid_on' => today()->toDateString(), 'reference' => 'PAY-1'])
            ->assertRedirect(route('cod.index', ['tab' => 'mismatch']))->assertSessionHas('error');

        $p = DB::table('courier_payouts')->first();
        $this->assertSame([1, 1, 1], [(int) $p->matched, (int) $p->mismatched, (int) $p->unknown]);
        $this->get(route('cod.index', ['tab' => 'mismatch']))->assertOk()->assertSee('short ৳60');
        $this->get(route('cod.index'))->assertSee('৳1,000'); // one parcel still unpaid: 1060 less 60
        $this->get(route('cod.index', ['tab' => 'statements']))->assertSee('PAY-1');

        // The same file again without a reference: refused, nothing counted twice.
        $this->post(route('cod.upload'), ['file' => UploadedFile::fake()->createWithContent('pay-again.csv', $csv), 'paid_on' => today()->toDateString()])
            ->assertSessionHasErrors('file');
        $this->assertSame(1, DB::table('courier_payouts')->count());

        $this->post(route('cod.upload'), ['file' => UploadedFile::fake()->createWithContent('bad.csv', "Name,Amount\nA,1\n"), 'paid_on' => today()->toDateString()])
            ->assertSessionHasErrors('file');
    }

    public function test_payments_made_by_steadfast_are_recorded_from_steadfast_once_and_old_orders_do_not_count_as_paid_today(): void
    {
        (new CatalogSeeder)->run();
        (new CustomerSeeder)->run();
        (new OrderConfigSeeder)->run();
        (new NotificationSeeder)->run();
        OrderStatus::forget();
        Product::factory()->withVariant(1000)->create(['name' => 'Figs']);
        $owner = $this->owner();
        $this->actingAs($owner);

        $o = app(OrderService::class)->create(['channel' => 'messenger', 'phone' => '01712345674', 'name' => 'Karim', 'address_line' => 'Road 1',
            'items' => [['variant_id' => ProductVariant::first()->id, 'qty' => 1]]], $owner);
        $sm = app(OrderStateMachine::class);
        $sm->transition($o->fresh(), 'record_verified', null, 'rule');
        $sm->transition($o->fresh(), 'confirmed', $owner);
        if (! DB::table('shipments')->where('order_id', $o->id)->exists()) {
            app(BookingService::class)->book([$o->id], $owner);
        }
        DB::table('shipments')->where('order_id', $o->id)->update(['consignment_id' => '5550001', 'final_at' => now()->subDays(2), 'collected_amount' => 1060, 'delivery_charge' => 60]);
        $back = DB::table('shipments')->insertGetId(['order_id' => $o->id, 'courier' => 'steadfast', 'consignment_id' => '5550002', 'is_active' => false, 'courier_status' => 'cancelled', 'cod_amount' => 1500,
            'final_at' => now()->subDays(2), 'collected_amount' => 0, 'created_at' => now()->subDays(3), 'updated_at' => now()->subDays(3)]);
        $this->get(route('cod.index'))->assertSee('Still owed by the courier:')->assertSee('৳1,000');

        // Already recorded by hand: SFC-1 on 3 days ago. The pull starts from there.
        $old = today()->subDays(3)->toDateString();
        DB::table('courier_payouts')->insert(['paid_on' => $old, 'reference' => 'SFC-1', 'file_name' => 'pay.csv', 'created_at' => now(), 'updated_at' => now()]);
        $day = fn (int $ago) => today()->subDays($ago)->format('Y-m-d').' 15:23:15';
        $list = [
            ['payment_id' => 'SFC-0', 'amount' => 900, 'total' => 800, 'status_label' => 'paid', 'paid_at' => $day(9)],  // before: left alone
            ['payment_id' => 'SFC-1', 'amount' => 500, 'total' => 450, 'status_label' => 'paid', 'paid_at' => $day(3)],  // here already
            ['payment_id' => 'SFC-2', 'amount' => 2060, 'total' => 1900, 'status_label' => 'paid', 'paid_at' => $day(1)],
            ['payment_id' => 'SFC-3', 'amount' => 700, 'total' => 650, 'status_label' => 'processing', 'paid_at' => null], // not sent yet
        ];
        $asked = [];
        Http::fake(function ($r) use ($list, &$asked) {
            $asked[] = $r->url();
            if (str_contains($r->url(), 'payments/SFC-2')) {
                return Http::response(['status' => 1, 'payment' => $list[2] + ['consignments' => [
                    ['consignment_id' => 5550001, 'invoice' => 'X', 'cod_amount' => 1060, 'status' => 'delivered'],
                    ['consignment_id' => 9990001, 'invoice' => 'B1', 'cod_amount' => 1000, 'status' => 'delivered'], // not ours
                    ['consignment_id' => 5550002, 'invoice' => 'X2', 'cod_amount' => 1500, 'status' => 'cancelled'], // returned: only its charge
                ]]]);
            }

            return Http::response(['status' => 1, 'payments' => str_contains($r->url(), 'page=1') ? $list : []]);
        });
        $steadfast = new SteadfastDriver(['api_key' => 'k', 'secret_key' => 's']);
        $pull = app(SteadfastPayoutPull::class);

        $out = $pull->run($steadfast);
        $this->assertSame(['SFC-2'], array_column($out['recorded'], 'reference'));
        $p = DB::table('courier_payouts')->where('reference', 'SFC-2')->first();
        $this->assertSame([today()->subDay()->toDateString(), 2, 0, 1, 2060.0, 160.0, null], [$p->paid_on, (int) $p->matched, (int) $p->mismatched, (int) $p->unknown, (float) $p->total_collected, (float) $p->total_charge, $p->uploaded_by]);
        $this->assertSame((int) $p->id, (int) DB::table('shipments')->where('consignment_id', '5550001')->value('payout_id'));
        $this->assertSame([(int) $p->id, 0.0], [(int) DB::table('shipments')->where('id', $back)->value('payout_id'), (float) DB::table('shipments')->where('id', $back)->value('payout_collected')]);
        $this->assertSame(0, Http::recorded()->filter(fn ($x) => str_contains($x[0]->url(), 'SFC-0') || str_contains($x[0]->url(), 'SFC-3'))->count());
        $this->get(route('cod.index'))->assertSee('0 parcels, collected ৳0');
        $this->get(route('cod.index', ['tab' => 'statements']))->assertSee('SFC-2')->assertSee('Steadfast (automatic)')->assertSee('৳1,900');

        // Again: nothing twice. When the processing one is paid, it comes on the next run.
        $this->assertSame([], $pull->run($steadfast)['recorded']);
        $this->assertSame(2, DB::table('courier_payouts')->count());

        // Dashboard: money that reached the bank on its day; the old orders' record (PRE-CRM) is not money paid that day.
        DB::table('courier_payouts')->insert(['paid_on' => today()->subDay()->toDateString(), 'reference' => 'PRE-CRM', 'file_name' => 'old orders', 'total_collected' => 9000000, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(1900.0, app(HomeMoney::class)->build(today()->subDays(2)->toDateString(), today()->toDateString())['paidOut']);

        // Not on the real Steadfast (tests, staging): the command does nothing.
        $this->artisan('courier:pull-payouts')->expectsOutputToContain('nothing to pull')->assertSuccessful();
    }
}
