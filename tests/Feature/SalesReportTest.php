<?php

namespace Tests\Feature;

use App\Models\OrderStatus;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Orders\AfterSaleService;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderStateMachine;
use App\Services\Reports\SalesReport;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\CustomerSeeder;
use Database\Seeders\OrderConfigSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SalesReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirmed_packed_and_delivered_side_by_side_in_kg_and_litres(): void
    {
        (new CatalogSeeder)->run();
        (new CustomerSeeder)->run();
        (new OrderConfigSeeder)->run();
        OrderStatus::forget();
        $this->travelTo(now()->setTime(12, 0));
        Product::factory()->withVariant(500, ['sku' => 'DATE-500'])->create(['name' => 'Dates 500g']);
        Product::factory()->withVariant(300, ['sku' => 'OIL-1L'])->create(['name' => 'Oil 1 L']);
        $dates = ProductVariant::firstWhere('sku', 'DATE-500');
        $oil = ProductVariant::firstWhere('sku', 'OIL-1L');
        DB::table('product_variants')->where('id', $dates->id)->update(['size_qty' => 500, 'size_unit' => 'g']);
        DB::table('product_variants')->where('id', $oil->id)->update(['size_qty' => 1000, 'size_unit' => 'ml']);
        $owner = $this->owner();
        $sm = app(OrderStateMachine::class);
        $make = function (array $items) {
            static $n = 0;
            $n++;

            return app(OrderService::class)->create(['channel' => 'messenger', 'phone' => '0171200000'.$n, 'name' => 'C'.$n, 'address_line' => 'R',
                'items' => $items], null);
        };

        // Two confirmed today: 4 x 500 g dates and 2 x 1 L oil; the first also packed and delivered.
        $a = $make([['variant_id' => $dates->id, 'qty' => 3]]);
        $b = $make([['variant_id' => $oil->id, 'qty' => 2], ['variant_id' => $dates->id, 'qty' => 1]]);
        foreach ([$a, $b] as $o) {
            $sm->transition($o->fresh(), 'record_verified', null, 'rule');
            $sm->transition($o->fresh(), 'confirmed', $owner);
        }
        DB::table('orders')->where('id', $a->id)->update(['packed_at' => now()]);
        DB::table('order_events')->insert(['order_id' => $a->id, 'from_status_id' => null, 'to_status_id' => OrderStatus::idFor('delivered'), 'source' => 'webhook', 'created_at' => now()]);

        $s = app(SalesReport::class)->summary(today()->toDateString(), today()->toDateString());
        $this->assertSame([2, 2000.0, 2000.0], [$s['confirmed']['orders'], $s['confirmed']['grams'], $s['confirmed']['ml']]);
        $this->assertSame([1, 1500.0, 0.0], [$s['packed']['orders'], $s['packed']['grams'], $s['packed']['ml']]);
        $this->assertSame([1, 1500.0], [$s['delivered']['orders'], $s['delivered']['grams']]);

        // A line sold by the kilo or the litre counts in its own measure (1.5 kg = 1500 g, 2 l = 2000 ml), never in the other.
        DB::table('order_items')->where('order_id', $b->id)->where('variant_id', $dates->id)->update(['qty' => 1.5, 'unit' => 'kg']);
        DB::table('order_items')->where('order_id', $b->id)->where('variant_id', $oil->id)->update(['qty' => 2, 'unit' => 'l']);
        $s = app(SalesReport::class)->summary(today()->toDateString(), today()->toDateString());
        $this->assertSame([3000.0, 2000.0], [$s['confirmed']['grams'], $s['confirmed']['ml']]);
        DB::table('order_items')->where('order_id', $b->id)->where('variant_id', $dates->id)->update(['qty' => 1, 'unit' => 'pcs']);
        DB::table('order_items')->where('order_id', $b->id)->where('variant_id', $oil->id)->update(['qty' => 2, 'unit' => 'pcs']);

        // The page: the three side by side, the chosen step's items, by day; Print / PDF and Excel.
        $this->actingAs($owner)->get(route('sales-report.index'))->assertOk()
            ->assertSeeInOrder(['Confirmed', '2', 'Packed', '1', 'Delivered', '1'])->assertSee('2 kg · 2 L')->assertSee('Where the orders came from')->assertSee('Messenger')
            ->assertSeeInOrder(['Summary', 'Team', 'By hour', 'Top items', 'By category'])->assertDontSee('My list')->assertDontSee('Confirmed by hour');
        // Another tab: the steps are one small row (no big cards, no popup link), the tab's own list under it (owner 2026-12-06).
        $this->get(route('sales-report.index', ['tab' => 'items']))->assertOk()->assertSee('Dates 500g')->assertSee('2 kg · 2 L')->assertDontSee('Where the orders came from')
            ->assertSee('aria-current="true"', false)->assertDontSee('list=1', false)->assertDontSee('not counted. With it');
        $this->get(route('sales-report.index'))->assertSee('list=1', false); // Summary keeps the big cards that open the orders
        $this->get(route('sales-report.index', ['tab' => 'time']))->assertOk()->assertSee('Confirmed by hour');

        // Where they came from: both new customers; then a third order by the first (delivered) customer is returning.
        $sales = app(SalesReport::class);
        $this->assertSame([2, 0], [(int) $sales->channels('confirmed', today()->toDateString(), today()->toDateString())[0]->orders, (int) $sales->channels('confirmed', today()->toDateString(), today()->toDateString())[0]->ret]);
        DB::table('orders')->where('id', $a->id)->update(['status_id' => OrderStatus::idFor('delivered')]);
        $c = app(OrderService::class)->create(['channel' => 'whatsapp', 'customer_id' => $a->customer_id, 'phone' => '01712000001', 'name' => 'C1', 'address_line' => 'R',
            'items' => [['variant_id' => $dates->id, 'qty' => 1]]], null);
        $sm->transition($c->fresh(), 'record_verified', null, 'rule');
        $sm->transition($c->fresh(), 'confirmed', $owner);
        $wa = $sales->channels('confirmed', today()->toDateString(), today()->toDateString())->firstWhere('channel', 'whatsapp');
        $this->assertSame([1, 1], [(int) $wa->orders, (int) $wa->ret]);

        // The popups: a channel's, an item's and a day's orders.
        $this->get(route('sales-report.orders', ['channel' => 'whatsapp']))->assertOk()->assertSee($c->order_no)->assertSee('Repeat customer');
        $this->get(route('sales-report.orders', ['item' => $oil->id]))->assertOk()->assertSee($b->order_no)->assertDontSee($a->order_no)->assertSee('Returned: 0');
        $this->get(route('sales-report.orders', ['day' => today()->toDateString()]))->assertOk()->assertSee('3 orders');
        // Each order says what the courier last said about its parcel.
        $ship = DB::table('shipments')->insertGetId(['order_id' => $c->id, 'courier' => 'steadfast', 'consignment_id' => '900001', 'cod_amount' => 0, 'courier_status' => 'in_review', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('orders')->where('id', $c->id)->update(['active_shipment_id' => $ship]);
        $this->get(route('sales-report.orders', ['channel' => 'whatsapp']))->assertOk()->assertSee('Steadfast: In review');
        // One day picked: the chart is by hour, and an hour's bar opens that hour's orders. More days: by day.
        // The line under the chart names its axes: Orders / BDT / kg vs Hour, Day or Month.
        $this->get(route('sales-report.index', ['tab' => 'time']))->assertSee('Confirmed by hour')->assertDontSee('Confirmed by day')->assertSee("' vs ' + 'Hour'", false)->assertSee('Tap a bar for its orders')
            ->assertSee('label\u0022:\u00221am', false)->assertSee('label\u0022:\u002211pm', false); // every hour has its name under its bar (owner 2026-12-17)
        $this->get(route('sales-report.index', ['tab' => 'time', 'from' => today()->subDay()->toDateString(), 'to' => today()->toDateString()]))->assertSee('Confirmed by day')->assertSee('By day')->assertSee("' vs ' + 'Day'", false);
        $this->get(route('sales-report.orders', ['day' => today()->toDateString().' '.now()->format('H')]))->assertOk()->assertSee('3 orders');
        $this->get(route('sales-report.orders', ['day' => today()->toDateString().' '.now()->addHours(2)->format('H')]))->assertOk()->assertSee('No orders.');
        $this->get(route('sales-report.orders'))->assertNotFound();
        // A whole step (its card), searched, a page at a time.
        $this->get(route('sales-report.orders', ['all' => 1]))->assertOk()->assertSee('3 orders')->assertHeader('X-Pages', '1');
        $this->get(route('sales-report.orders', ['all' => 1, 'q' => $b->order_no]))->assertOk()->assertSee('1 order')->assertSee($b->order_no)->assertDontSee($a->order_no);
        $this->get(route('sales-report.index', ['list' => 1]))->assertOk()->assertDontSee('against the');

        // By category: the item with its sizes (kg apart from litres), and the item's orders across its sizes.
        $cat = $sales->categories($sales->products('confirmed', today()->toDateString(), today()->toDateString()))->firstWhere('name', 'No category');
        $dates = collect($cat['items'])->firstWhere('name', 'Dates 500g');
        $this->assertSame([2500.0, 0.0], [$dates['grams'], $dates['ml']]);
        $this->assertSame([2000.0, 2000.0], [$cat['grams'] - 500, $cat['ml']]);
        $this->get(route('sales-report.index', ['tab' => 'categories']))->assertSee('Tap a category for its items by size.');
        $this->get(route('sales-report.orders', ['product' => $dates['product_id']]))->assertOk()->assertSee($a->order_no)->assertSee($c->order_no);

        // Cancelled after it was confirmed: no sale, so it leaves today's Confirmed (the tile, the lists, the popups); the tile says what was left out.
        DB::table('orders')->where('id', $b->id)->update(['status_id' => OrderStatus::idFor('cancelled')]);
        $now = $sales->summary(today()->toDateString(), today()->toDateString())['confirmed'];
        $this->assertSame([2, 3, 1, 0], [$now['orders'], $now['all_orders'], $now['cancelled'], $now['hold']]);
        $this->assertSame(2, $sales->count('confirmed', today()->toDateString(), today()->toDateString()));
        $this->get(route('sales-report.index'))->assertSee('1 cancelled (')->assertSee('not counted. With it: 3 orders');
        $this->get(route('sales-report.orders', ['item' => $oil->id]))->assertDontSee($b->order_no);
        $this->get(route('sales-report.index', ['stage' => 'packed', 'tab' => 'items']))->assertOk()->assertSee('1.5 kg')->assertDontSee('Oil 1 L');
        $this->get(route('sales-report.print', ['stage' => 'confirmed', 'tab' => 'items']))->assertOk()->assertSee('Sales · Items')->assertSeeInOrder(['Confirmed', 'Packed', 'Delivered'])->assertDontSee('Oil 1 L'); // the only order with oil was cancelled
        $this->get(route('sales-report.excel'))->assertOk()->assertDownload();
        // The team, per channel, and the Excel file with its three sheets: the orders one by one, the team, the items.
        $team = $sales->team('confirmed', today()->toDateString(), today()->toDateString());
        $this->assertSame([2, array_sum(array_column($team['rows'], 'orders'))], [$team['total']['orders'], $team['total']['orders']]);
        $this->get(route('sales-report.index', ['tab' => 'team']))->assertSee('Team')->assertSee('by person and source');

        // On hold after it was confirmed: not a sale until it is confirmed again, so it is left out the same way and said so.
        DB::table('orders')->where('id', $c->id)->update(['status_id' => OrderStatus::idFor('hold')]);
        $held = $sales->summary(today()->toDateString(), today()->toDateString())['confirmed'];
        $this->assertSame([1, 3, 1, 1], [$held['orders'], $held['all_orders'], $held['cancelled'], $held['hold']]);
        $this->assertSame(1, $sales->count('confirmed', today()->toDateString(), today()->toDateString()));
        $this->get(route('sales-report.index'))->assertSee('1 on hold (')->assertSee('not counted. With it: 3 orders')->assertDontSee('Since then');
        $this->get(route('sales-report.orders', ['all' => 1]))->assertSee('1 order')->assertDontSee($c->order_no);
        $roas = fn () => (float) app(\App\Services\Reports\RoasReport::class)->build(today()->toDateString(), today()->toDateString())['totals']['confirmed'];
        $roasHeld = $roas();
        // The same hold, but only waiting for its stock (pre-order): the customer said yes, so it stays a sale (owner 2026-12-22).
        DB::table('orders')->where('id', $c->id)->update(['hold_reason_id' => DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'awaiting_stock')->value('id')]);
        $waits = $sales->summary(today()->toDateString(), today()->toDateString())['confirmed'];
        $this->assertSame([2, 3, 1, 0], [$waits['orders'], $waits['all_orders'], $waits['cancelled'], $waits['hold']]);
        $this->assertSame(2, $sales->count('confirmed', today()->toDateString(), today()->toDateString()));
        $this->get(route('sales-report.index'))->assertDontSee('on hold (');
        $this->assertEqualsWithDelta((float) $c->fresh()->grand_total, $roas() - $roasHeld, 0.01); // ROAS: its money is confirmed money again
        $this->get(route('sales-report.orders', ['all' => 1]))->assertSee('2 orders')->assertSee($c->order_no);
        DB::table('orders')->where('id', $c->id)->update(['status_id' => OrderStatus::idFor('confirmed'), 'hold_reason_id' => null]);
        // The CN of a booked order is in the Orders sheet (owner 2026-12-05).
        $ship = DB::table('shipments')->insertGetId(['order_id' => $a->id, 'courier' => 'steadfast', 'consignment_id' => '327700999', 'cod_amount' => 0, 'is_active' => true, 'booked_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('orders')->where('id', $a->id)->update(['active_shipment_id' => $ship]);
        $zip = new \ZipArchive;
        $zip->open($this->get(route('sales-report.excel'))->baseResponse->getFile()->getPathname());
        $this->assertStringContainsString('name="Confirmed Orders"', $book = $zip->getFromName('xl/workbook.xml'));
        $this->assertStringContainsString('name="Confirmed Team"', $book);
        $this->assertStringContainsString('name="Delivered Items"', $book);
        $this->assertStringContainsString($a->order_no, $zip->getFromName('xl/worksheets/sheet1.xml'));
        $this->assertStringContainsString('327700999', $zip->getFromName('xl/worksheets/sheet1.xml'));
        $this->assertStringNotContainsString($b->order_no, $zip->getFromName('xl/worksheets/sheet1.xml')); // the cancelled one is no sale

        $staff = User::factory()->create();
        $this->actingAs($staff)->get(route('sales-report.index'))->assertForbidden();
    }

    public function test_every_tab_prints_and_exports_its_rows_closed_by_totals_that_equal_the_tile_to_the_paisa(): void
    {
        (new CatalogSeeder)->run();
        (new CustomerSeeder)->run();
        (new OrderConfigSeeder)->run();
        OrderStatus::forget();
        $this->travelTo(now()->setTime(13, 0));
        Product::factory()->withVariant(500, ['sku' => 'T5-DATE'])->create(['name' => 'T5 TEST Dates']);
        Product::factory()->withVariant(300, ['sku' => 'T5-OIL'])->create(['name' => 'T5 TEST Oil']);
        $dates = ProductVariant::firstWhere('sku', 'T5-DATE');
        $oil = ProductVariant::firstWhere('sku', 'T5-OIL');
        $owner = $this->owner();
        $sm = app(OrderStateMachine::class);
        $n = 0;
        // An order confirmed today, with its delivery charge, a discount and an odd paisa on top (an adjustment), packed and delivered or not.
        $sell = function (string $channel, array $items, float $delivery, float $discount = 0, float $extra = 0, bool $packed = false, bool $delivered = false) use (&$n, $sm, $owner) {
            $n++;
            $o = app(OrderService::class)->create(['channel' => $channel, 'phone' => '0171300000'.$n, 'name' => 'T5 TEST '.$n, 'address_line' => 'R', 'items' => $items], null);
            $sm->transition($o->fresh(), 'record_verified', null, 'rule');
            $sm->transition($o->fresh(), 'confirmed', $owner);
            $sub = (float) DB::table('order_items')->where('order_id', $o->id)->sum('line_total');
            DB::table('orders')->where('id', $o->id)->update(['delivery_charge' => $delivery, 'discount_total' => $discount, 'grand_total' => $sub - $discount + $delivery + $extra,
                'cod_amount' => $sub - $discount + $delivery + $extra, 'packed_at' => $packed ? now() : null, 'packer_id' => $packed ? $owner->id : null]);
            if ($delivered) {
                DB::table('order_events')->insert(['order_id' => $o->id, 'from_status_id' => null, 'to_status_id' => OrderStatus::idFor('delivered'), 'source' => 'webhook', 'created_at' => now()]);
            }

            return $o->fresh();
        };
        $sell('web', [['variant_id' => $dates->id, 'qty' => 3]], 130, 0, 0, true, true);
        $sell('messenger', [['variant_id' => $oil->id, 'qty' => 2], ['variant_id' => $dates->id, 'qty' => 1]], 70, 50, 0, true);
        $sell('whatsapp', [['variant_id' => $oil->id, 'qty' => 1]], 130, 0, 7.5);                     // 7.50 over its lines: an adjustment
        $gone = $sell('web', [['variant_id' => $dates->id, 'qty' => 5]], 130, 0, 0, true);
        DB::table('orders')->where('id', $gone->id)->update(['status_id' => OrderStatus::idFor('cancelled')]);  // cancelled since: in no list, in no total
        $held = $sell('web', [['variant_id' => $oil->id, 'qty' => 4]], 130);
        DB::table('orders')->where('id', $held->id)->update(['status_id' => OrderStatus::idFor('hold')]);

        $day = today()->toDateString();
        $summary = app(SalesReport::class)->summary($day, $day);
        $this->assertSame([3, 2, 1], [$summary['confirmed']['orders'], $summary['packed']['orders'], $summary['delivered']['orders']]);
        $this->assertSame(1500.0 + 130 + 600 + 500 + 70 - 50 + 300 + 130 + 7.5, $summary['confirmed']['money']);

        $this->actingAs($owner);
        foreach (SalesReport::TABS as $tab) {
            // One Print / PDF of a tab has all three steps, one after the other (owner 2026-12-06), whichever step is picked.
            $parts = $this->get(route('sales-report.print', ['stage' => 'packed', 'tab' => $tab]))->assertOk()->viewData('parts');
            $this->assertSame(array_keys(SalesReport::STAGES), array_column($parts, 'stage'));
            foreach ($parts as ['stage' => $stage, 'portion' => $p]) {
                $top = $summary[$stage];
                $this->get(route('sales-report.index', ['stage' => $stage, 'tab' => $tab]))->assertOk();
                $foot = $p['foot'];
                $last = end($foot);
                [$orders, $money] = match ($tab) {
                    'all' => [count($p['rows']), $foot[0][6]],
                    'team' => [$last[count($last) - 2], $last[count($last) - 1]],
                    'time' => [$foot[0][1], $foot[0][2]],
                    'items' => [null, $last[4]],
                    'categories' => [null, $last[3]],
                };
                $this->assertEqualsWithDelta($top['money'], $money, 0.001, "$stage / $tab: the bottom is not the tile");
                if ($orders !== null) {
                    $this->assertSame($top['orders'], (int) $orders, "$stage / $tab: the order count is not the tile's");
                }
                if (in_array($tab, ['items', 'categories'], true)) {
                    // The list adds up to its first closing line, and the closing lines add up to the last one.
                    $col = $tab === 'items' ? 4 : 3;
                    $this->assertEqualsWithDelta(array_sum(array_column($p['rows'], $col)), $foot[0][$col], 0.001);
                    $this->assertEqualsWithDelta(array_sum(array_column(array_slice($foot, 0, -1), $col)), $last[$col], 0.001);
                    $this->assertStringContainsString(trans_choice('Total of the :n order|Total of the :n orders', $top['orders'], ['n' => $top['orders']]), $last[0]);
                }
            }
            $this->get(route('sales-report.excel', ['tab' => $tab]))->assertOk()->assertDownload();
        }
        // On paper the confirmed money keeps its paisa, the same at the top and the bottom.
        $this->get(route('sales-report.print', ['tab' => 'items']))->assertSee('Delivery charge')->assertSee('Discount')->assertSee('Other lines and adjustments')
            ->assertSee('৳3,187.50')->assertSee('Total of the 3 orders');
        $this->get(route('sales-report.index', ['tab' => 'items']))->assertSee('৳3,187.50')->assertSee('From items to the confirmed money');
        // Excel from Summary: every tab of every step a sheet; from another tab: that tab, a sheet for each step.
        $book = function (array $q) {
            $zip = new \ZipArchive;
            $zip->open($this->get(route('sales-report.excel', $q))->baseResponse->getFile()->getPathname());

            return $zip->getFromName('xl/workbook.xml');
        };
        $all = $book([]);
        foreach (SalesReport::STAGES as $step) {
            foreach (['Orders', 'Team', 'By hour', 'Items', 'Categories'] as $sheet) {
                $this->assertStringContainsString('name="'.$step.' '.$sheet.'"', $all);
            }
        }
        $one = $book(['tab' => 'categories', 'stage' => 'packed']);
        foreach (SalesReport::STAGES as $step) {
            $this->assertStringContainsString('name="'.$step.' Categories"', $one);
        }
        $this->assertStringNotContainsString('Orders"', $one);
        // A tab carries over to the dates and the step. My list is gone (owner 2026-12-06): its address opens Summary.
        $this->get(route('sales-report.index', ['tab' => 'team']))->assertSee(route('sales-report.print', ['from' => $day, 'to' => $day, 'stage' => 'confirmed', 'tab' => 'team']));
        $this->get(route('sales-report.index', ['tab' => 'mine']))->assertOk()->assertSee('Where the orders came from')->assertDontSee('My list');
    }

    public function test_the_daily_sheet_lists_the_days_packed_parcels_with_order_dates_and_the_stock_holds(): void
    {
        (new CatalogSeeder)->run();
        (new CustomerSeeder)->run();
        (new OrderConfigSeeder)->run();
        OrderStatus::forget();
        $this->travelTo(now()->setTime(22, 0));
        Product::factory()->withVariant(500, ['sku' => 'DATE-500'])->create(['name' => 'Dates 500g']);
        $v = ProductVariant::firstWhere('sku', 'DATE-500');
        $owner = $this->owner(['name' => 'Rasel']);
        $status = fn (string $key) => OrderStatus::idFor($key);
        // An order with its parcel: when it was packed, when it was given to the rider (null: not yet), its status now.
        $make = function (string $channel, string $phone, string $name, $packedAt = null, $givenAt = null, ?string $now = null) use ($v, $owner, $status) {
            $o = app(OrderService::class)->create(['channel' => $channel, 'phone' => $phone, 'name' => $name, 'address_line' => 'R', 'items' => [['variant_id' => $v->id, 'qty' => 2]]], $owner);
            $s = DB::table('shipments')->insertGetId(['order_id' => $o->id, 'courier' => 'steadfast', 'consignment_id' => '33'.$o->id, 'cod_amount' => $o->grand_total, 'is_active' => 1, 'booked_at' => now()->subDays(2), 'created_at' => now(), 'updated_at' => now()]);
            DB::table('orders')->where('id', $o->id)->update(['active_shipment_id' => $s, 'confirmed_by' => $owner->id, 'delivery_charge' => 130, 'grand_total' => 1130, 'packed_at' => $packedAt,
                'status_id' => $status($now ?? ($givenAt ? 'handed_over' : 'packed'))]);
            if ($givenAt) {
                DB::table('order_events')->insert(['order_id' => $o->id, 'from_status_id' => $status('packed'), 'to_status_id' => $status('handed_over'), 'source' => 'scan', 'created_at' => $givenAt]);
            }

            return $o->fresh();
        };
        $noon = today()->setTime(15, 0);
        $a = $make('web', '01711000001', 'মুসলিমা খাতুন', $noon, now());
        $b = $make('messenger', '01711000002', 'Sadia', $noon, now());
        $c = $make('whatsapp', '01711000003', 'Sanjida', $noon, now());
        $d = $make('web', '01711000004', 'Gone', $noon, now(), 'cancelled');
        DB::table('orders')->where('id', $a->id)->update(['advance_verified' => 1130, 'created_at' => now()->subDays(2)]);   // all paid before; placed 2 days ago
        DB::table('orders')->where('id', $b->id)->update(['advance_verified' => 500]);    // part paid
        DB::table('orders')->where('id', $c->id)->update(['advance_verified' => 130]);    // the delivery charge only
        // Packed today, the rider has not taken it: on the sheet, marked In the shop.
        $stays = $make('web', '01711000008', 'Still packed', $noon);
        // Packed yesterday and left behind, given today: listed below as packed on another day.
        $late = $make('web', '01711000011', 'Packed before', $noon->copy()->subDay(), now());
        $old = $make('web', '01711000005', 'Left yesterday', $noon->copy()->subDay(), now()->subDay());
        // The rider came after midnight: packed last evening, given at 00:30 today, it belongs to yesterday's shop day.
        $night = $make('web', '01711000007', 'After midnight', $noon->copy()->subDay(), today()->setTime(0, 30));
        $toPack = $make('web', '01711000009', 'To pack', null, null, 'confirmed');
        $reason = fn (string $key) => DB::table('status_reasons')->where('system_key', $key)->value('id');
        $stock = $make('web', '01711000006', 'No stock', null, null, 'hold');
        DB::table('orders')->where('id', $stock->id)->update(['active_shipment_id' => null, 'hold_reason_id' => $reason('stock_out'), 'hold_note' => 'WAITING DATES']);
        $advance = $make('web', '01711000010', 'No advance', null, null, 'hold');
        DB::table('orders')->where('id', $advance->id)->update(['active_shipment_id' => null, 'hold_reason_id' => $reason('advance_wait'), 'hold_note' => 'HOLD FOR DC']);

        // An exchange parcel packed today: pieces of 1,000 paid by the exchange credit, the customer pays the delivery.
        $swap = $make('web', '01711000013', 'Exchange parcel', $noon);
        DB::table('orders')->where('id', $swap->id)->update(['exchange_of_id' => $a->id, 'advance_verified' => 1000]);
        DB::table('order_payments')->insert(['order_id' => $swap->id, 'payment_type' => 'adjustment', 'method_id' => app(AfterSaleService::class)->exchangeMethodId(),
            'amount' => 1000, 'status' => 'verified', 'verified_at' => now(), 'received_at' => now(), 'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now()]);
        // A second variant is out of stock: the order held for it names it. A piece the packer reported is named too.
        Product::factory()->withVariant(900, ['sku' => 'FIG-1KG', 'availability_status' => 'out_of_stock'])->create(['name' => 'Anjeer 1kg']);
        $fig = ProductVariant::firstWhere('sku', 'FIG-1KG');
        DB::table('order_items')->where('order_id', $stock->id)->update(['variant_id' => $fig->id, 'name_snapshot' => 'Anjeer 1kg']);
        $missing = $make('web', '01711000012', 'Piece missing', null, null, 'hold');
        DB::table('orders')->where('id', $missing->id)->update(['hold_reason_id' => $reason('stock_out'), 'hold_note' => 'Out of stock: Dates 500g']);
        DB::table('stock_issue_reports')->insert(['order_id' => $missing->id, 'variant_id' => $v->id, 'status' => 'open', 'created_at' => now()]);
        DB::table('order_items')->where('order_id', $missing->id)->update(['name_snapshot' => 'Dates 500g']);

        $r = $this->actingAs($owner)->get(route('sales-report.daily-sheet'))->assertOk();
        $this->assertSame(['Waiting for stock: Anjeer 1kg · WAITING DATES', 'Waiting for stock: Dates 500g'], $r->viewData('hold')->pluck('why')->all());
        $r->assertSee('Daily packaging sheet')->assertSee('parcels packed this day')->assertSee('মুসলিমা খাতুন')->assertSee($a->order_no)->assertSee('33'.$a->id)
            ->assertSee('Order placed')->assertSee(now()->subDays(2)->format('d M'))
            ->assertSee('Full amount paid in advance')->assertSee('৳500 paid in advance')->assertSee('Delivery charge paid in advance')
            // Packed today is on it, with the rider or not; packed another day is not, even when it left today.
            ->assertSee('Cancelled now')->assertSee('Still packed')->assertDontSee('Packed before')->assertDontSee('Left yesterday')->assertDontSee('After midnight')->assertDontSee($toPack->order_no)
            ->assertSee('Confirmed, waiting to be packed now')
            // The exchange parcel is on the sheet; its pieces are not new money.
            ->assertSee('Exchange parcel')->assertSee('Exchange for '.$a->order_no.': pieces of ৳1,000 not counted')
            // Only the holds for stock belong on the sheet.
            ->assertSee('On hold for an item now')->assertSee('WAITING DATES')->assertDontSee('HOLD FOR DC')
            ->assertSee('Website')->assertSee('Messenger')->assertSee('WhatsApp')->assertSee('Rasel');
        // Packed today, the cancelled one left out: 4 orders of 1,130 each, 130 delivery each, 1,760 paid before,
        // and the exchange parcel with only its delivery of 130.
        $t = $r->viewData('totals');
        $this->assertSame([5, 4650.0, 650.0, 4000.0, 1760.0, 2890.0], [$t['orders'], (float) $t['amount'], (float) $t['delivery'], (float) $t['after'], (float) $t['advance'], (float) $t['cod']]);
        $this->assertSame(1, (int) $r->viewData('toPack')->n);
        // The dashboard's Handed over card: the shop day runs to 6 the next morning, so the rider after midnight is yesterday's.
        $sales = app(SalesReport::class);
        $this->assertSame(4, $sales->count('handed_over', today()->toDateString(), today()->toDateString())); // the exchange parcel is still in the shop
        $this->assertSame(2, $sales->count('handed_over', today()->subDay()->toDateString(), today()->subDay()->toDateString()));
        // Yesterday's sheet: what was packed yesterday.
        $this->get(route('sales-report.daily-sheet', ['day' => today()->subDay()->toDateString()]))->assertSee('Left yesterday')->assertSee('After midnight')->assertSee('Packed before')->assertDontSee($a->order_no);
        $this->get(route('sales-report.daily-sheet', ['person' => $owner->id]))->assertSee($a->order_no)->assertSee('Daily packaging sheet · Rasel');
        $this->get(route('sales-report.daily-sheet', ['day' => '2020-01-01']))->assertSee('No parcel was packed on this day.');
        $this->get(route('sales-report.daily-sheet', ['day' => 'abc']))->assertOk()->assertSee($a->order_no);
        // No business name on it; the Sales report has the button.
        $r->assertDontSee('Iqbal')->assertDontSee('IQS');
        $this->get(route('sales-report.index'))->assertSee('Packaging sheet')->assertSee(route('sales-report.daily-sheet', ['day' => today()->toDateString()]), false);
        // Past midnight the shop is still closing the same day: the sheet opens on it, and a handover started then is that day's.
        $shopDay = today()->toDateString();
        $this->travelTo(today()->addDay()->setTime(0, 40));
        $this->get(route('sales-report.daily-sheet'))->assertSee($a->order_no);
        $this->post(route('handover.start'), ['rider_name' => 'T5 TEST'])->assertRedirect();
        $this->assertSame($shopDay, Carbon::parse(DB::table('handover_sessions')->value('pickup_date'))->toDateString());
        // Someone without the reports cannot open it.
        $this->actingAs(User::factory()->create())->get(route('sales-report.daily-sheet'))->assertForbidden();
    }

    public function test_items_show_each_product_once_with_all_its_sizes_added_in_grams(): void
    {
        (new CatalogSeeder)->run();
        (new CustomerSeeder)->run();
        (new OrderConfigSeeder)->run();
        OrderStatus::forget();
        $this->travelTo(now()->setTime(12, 0));
        $owner = $this->owner();
        $sm = app(OrderStateMachine::class);
        $variant = function (Product $p, string $name, ?float $size, ?string $sizeUnit, string $unit = 'pcs', string $stock = 'in_stock') {
            $v = ProductVariant::create(['product_id' => $p->id, 'sku' => 'V-'.$p->id.'-'.str_replace(' ', '', $name), 'name' => $name, 'unit' => $unit, 'pack_qty' => 1,
                'availability_status' => $stock, 'search_text' => $name]);
            DB::table('product_variants')->where('id', $v->id)->update(['size_qty' => $size, 'size_unit' => $sizeUnit]); // set on the product page, not mass-filled

            return $v;
        };
        Product::factory()->withVariant(100, ['sku' => 'SEED'])->create(['name' => 'Seed']);
        $seed = ProductVariant::firstWhere('sku', 'SEED');
        $fig = Product::factory()->create(['name' => 'Dry Fig']);
        $f250 = $variant($fig, '250g', 250, 'g');
        $f500 = $variant($fig, '500g', 500, 'g');
        $f100 = $variant($fig, '100g', 100, 'g');
        $fKg = $variant($fig, 'Loose', null, null, 'kg');
        $fBox = $variant($fig, 'Gift box', null, null); // no size set
        $oil = Product::factory()->create(['name' => 'Olive Oil']);
        $o500 = $variant($oil, '500ml', 500, 'ml');
        $twin = Product::factory()->create(['name' => 'Dry Fig']); // another product with the same name stays apart
        $t1 = $variant($twin, '1kg', 1000, 'g');

        // Each line: variant, qty, unit, money. 100g x0.4 is a custom 40 g; Loose is sold by the kilo (1.25 kg).
        $lines = [[$f250, 3, 'pcs', 750], [$f250, 1, 'pcs', 250], [$f500, 2, 'pcs', 900], [$f100, 0.4, 'pcs', 30.5], [$fKg, 1.25, 'kg', 1125.25],
            [$fBox, 2, 'pcs', 1300], [$o500, 3, 'pcs', 1650], [$t1, 1, 'pcs', 1700]];
        foreach (array_chunk($lines, 3) as $n => $chunk) {
            $o = app(OrderService::class)->create(['channel' => 'messenger', 'phone' => '0171300000'.$n, 'name' => 'C'.$n, 'address_line' => 'R',
                'items' => [['variant_id' => $seed->id, 'qty' => 1]]], null);
            DB::table('order_items')->where('order_id', $o->id)->delete();
            foreach ($chunk as [$v, $qty, $unit, $money]) {
                DB::table('order_items')->insert(['order_id' => $o->id, 'variant_id' => $v->id, 'name_snapshot' => $v->name, 'sku_snapshot' => $v->sku, 'qty' => $qty, 'unit' => $unit,
                    'unit_price' => $money / $qty, 'line_total' => $money]);
            }
            $sm->transition($o->fresh(), 'record_verified', null, 'rule');
            $sm->transition($o->fresh(), 'confirmed', $owner);
        }

        // Out of stock now (after the sale): one size of the fig, the only size of the oil.
        DB::table('product_variants')->whereIn('id', [$f500->id, $o500->id])->update(['availability_status' => 'out_of_stock']);
        $sales = app(SalesReport::class);
        $products = $sales->products('confirmed', today()->toDateString(), today()->toDateString());
        $rows = $sales->byProduct($products);
        $this->assertCount(3, $rows); // Dry Fig, Olive Oil, the other Dry Fig
        $fig = $rows->firstWhere('product_id', $fig->id);
        // 4 x 250 + 2 x 500 + 0.4 x 100 + 1250 (by the kilo) = 3290 g; packs 3+1+2+0.4+2 (the kilo is not a pack); 2 boxes have no size.
        $this->assertSame([4355.75, 8.4, 3290.0, 0.0, 2.0, 5, 'some'], [$fig['money'], $fig['qty'], $fig['grams'], $fig['ml'], $fig['pcs'], $fig['sizes'], $fig['out']]);
        $this->assertSame([1650.0, 3.0, 0.0, 1500.0, 0.0, 'all'], array_values(array_intersect_key($rows->firstWhere('name', 'Olive Oil'), array_flip(['money', 'qty', 'grams', 'ml', 'pcs', 'out']))));
        $this->assertSame([1700.0, 1000.0, null], [$rows->firstWhere('product_id', $twin->id)['money'], $rows->firstWhere('product_id', $twin->id)['grams'], $rows->firstWhere('product_id', $twin->id)['out']]);
        // Nothing lost or counted twice: the rows add up to the item lines, to the paisa and the gram.
        $this->assertSame(round((float) DB::table('order_items')->sum('line_total'), 2), round($rows->sum('money'), 2));
        $this->assertSame((float) $products->sum('grams'), $rows->sum('grams'));
        $this->assertSame(['3,290 g (3.29 kg)', '1,500 ml (1.5 L)', '40.5 g (0.0405 kg)', '7,740,568.8 g (7,740.5688 kg) · 250 ml (0.25 L)', ''],
            [SalesReport::small(3290), SalesReport::small(0, 1500), SalesReport::small(40.5), SalesReport::small(7740568.8, 250), SalesReport::small(0)]);

        // The page: the name once, without a size; the amount in grams under it.
        $page = $this->actingAs($owner)->get(route('sales-report.index', ['tab' => 'items']))->assertOk();
        $page->assertSee('3,290 g (3.29 kg) · 2 pcs with no size')->assertSee('1,500 ml (1.5 L)')->assertSee('1,000 g (1 kg)')->assertSee('Some sizes out')->assertDontSee('Dry Fig · 250g')->assertSee('All items (3)')
            ->assertDontSee('Qty 8.4')->assertDontSee('Qty 3 ·'); // grams only: a pack count across sizes (0.4 of a pack) is not shown
        // The Dashboard's Selling list: the same rows, for reading the stock (grams, no order count).
        $home = $this->get('/dashboard')->assertOk()->assertSee('3 products sold')->assertSee('3,290 g (3.29 kg) · 2 pcs with no size')->assertSee('1,500 ml (1.5 L)');
        $this->assertSame([4355.75, 1700.0, 1650.0], $home->viewData('money')['selling']->pluck('money')->all());
        // Tapping a product lists the orders that had any of its sizes.
        $this->get(route('sales-report.orders', ['from' => today()->toDateString(), 'to' => today()->toDateString(), 'stage' => 'confirmed', 'product' => $fig['product_id']]), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
    }
}
