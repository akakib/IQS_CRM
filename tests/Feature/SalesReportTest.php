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
            ->assertSeeInOrder(['All sales', 'Team', 'By hour', 'Top items', 'By category', 'My list'])->assertDontSee('Confirmed by hour');
        $this->get(route('sales-report.index', ['tab' => 'items']))->assertOk()->assertSee('Dates 500g')->assertSee('1.5 kg')->assertDontSee('Where the orders came from');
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
        $this->get(route('sales-report.index', ['tab' => 'time']))->assertSee('Confirmed by hour')->assertDontSee('Confirmed by day');
        $this->get(route('sales-report.index', ['tab' => 'time', 'from' => today()->subDay()->toDateString(), 'to' => today()->toDateString()]))->assertSee('Confirmed by day')->assertSee('By day');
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
        $this->get(route('sales-report.print', ['stage' => 'confirmed', 'tab' => 'items']))->assertOk()->assertSee('Sales: Confirmed')->assertDontSee('Oil 1 L'); // the only order with oil was cancelled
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
        DB::table('orders')->where('id', $c->id)->update(['status_id' => OrderStatus::idFor('confirmed')]);
        // The CN of a booked order is in the Orders sheet (owner 2026-12-05).
        $ship = DB::table('shipments')->insertGetId(['order_id' => $a->id, 'courier' => 'steadfast', 'consignment_id' => '327700999', 'cod_amount' => 0, 'is_active' => true, 'booked_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('orders')->where('id', $a->id)->update(['active_shipment_id' => $ship]);
        $zip = new \ZipArchive;
        $zip->open($this->get(route('sales-report.excel'))->baseResponse->getFile()->getPathname());
        $this->assertStringContainsString('name="Orders"', $book = $zip->getFromName('xl/workbook.xml'));
        $this->assertStringContainsString('name="Team"', $book);
        $this->assertStringContainsString('name="Items"', $book);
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
        foreach (array_keys(SalesReport::STAGES) as $stage) {
            $top = $summary[$stage];
            foreach (SalesReport::TABS as $tab) {
                $this->get(route('sales-report.index', ['stage' => $stage, 'tab' => $tab]))->assertOk();
                $p = $this->get(route('sales-report.print', ['stage' => $stage, 'tab' => $tab]))->assertOk()->viewData('portion');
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
                $this->get(route('sales-report.excel', ['stage' => $stage, 'tab' => $tab]))->assertOk()->assertDownload();
            }
        }
        // On paper the confirmed money keeps its paisa, the same at the top and the bottom.
        $this->get(route('sales-report.print', ['tab' => 'items']))->assertSee('Delivery charge')->assertSee('Discount')->assertSee('Other lines and adjustments')
            ->assertSee('৳3,187.50')->assertSee('Total of the 3 orders');
        $this->get(route('sales-report.index', ['tab' => 'items']))->assertSee('৳3,187.50')->assertSee('From items to the confirmed money');
        // Excel from All sales: every tab a sheet; from another tab: that tab alone.
        $book = function (array $q) {
            $zip = new \ZipArchive;
            $zip->open($this->get(route('sales-report.excel', $q))->baseResponse->getFile()->getPathname());

            return $zip->getFromName('xl/workbook.xml');
        };
        $all = $book([]);
        foreach (['Orders', 'Team', 'By hour', 'Items', 'Categories'] as $sheet) {
            $this->assertStringContainsString('name="'.$sheet.'"', $all);
        }
        $one = $book(['tab' => 'categories']);
        $this->assertStringContainsString('name="Categories"', $one);
        $this->assertStringNotContainsString('name="Orders"', $one);
        // A tab carries over to the dates and the step, and My list links back to the tabs.
        $this->get(route('sales-report.index', ['tab' => 'team']))->assertSee(route('sales-report.print', ['from' => $day, 'to' => $day, 'stage' => 'confirmed', 'tab' => 'team']));
        $this->get(route('sales-report.index', ['tab' => 'mine']))->assertOk()->assertSee('Top items')->assertSee('By category');
    }

    public function test_my_list_shows_each_watched_product_and_category_by_channel_for_today_7_and_30_days(): void
    {
        (new CatalogSeeder)->run();
        (new CustomerSeeder)->run();
        (new OrderConfigSeeder)->run();
        OrderStatus::forget();
        $this->travelTo(now()->setTime(12, 0));
        $cat = DB::table('categories')->insertGetId(['name' => 'Dates', 'slug' => 'dates-watch', 'created_at' => now(), 'updated_at' => now()]);
        Product::factory()->withVariant(500, ['sku' => 'AJWA'])->create(['name' => 'Ajwa', 'category_id' => $cat]);
        Product::factory()->withVariant(300, ['sku' => 'HONEY'])->create(['name' => 'Honey']);
        $ajwa = ProductVariant::firstWhere('sku', 'AJWA');
        $honey = ProductVariant::firstWhere('sku', 'HONEY');
        $owner = $this->owner();
        $sm = app(OrderStateMachine::class);
        $sell = function (string $channel, array $items, string $phone) use ($owner, $sm) {
            $o = app(OrderService::class)->create(['channel' => $channel, 'phone' => $phone, 'name' => 'C', 'address_line' => 'R', 'items' => $items], null);
            $sm->transition($o->fresh(), 'record_verified', null, 'rule');
            $sm->transition($o->fresh(), 'confirmed', $owner);
        };

        $this->travel(-10)->days();
        $sell('web', [['variant_id' => $ajwa->id, 'qty' => 1]], '01712000001'); // 10 days ago: only in 30 days
        $this->travelBack();
        $this->travelTo(now()->setTime(12, 0));
        $sell('web', [['variant_id' => $ajwa->id, 'qty' => 2]], '01712000002');
        $sell('whatsapp', [['variant_id' => $ajwa->id, 'qty' => 1], ['variant_id' => $honey->id, 'qty' => 3]], '01712000003');

        DB::table('product_variants')->where('id', $honey->id)->update(['availability_status' => 'out_of_stock']); // sold out after
        $this->actingAs($owner)->getJson(route('sales-report.watch.options', ['q' => 'Dat']))->assertOk()->assertJsonFragment(['value' => 'category:'.$cat, 'sub' => 'Category']);
        $this->post(route('sales-report.watch.add'), ['item' => 'category:'.$cat])->assertSessionHas('success');
        $this->post(route('sales-report.watch.add'), ['item' => 'product:'.$honey->product_id])->assertSessionHas('success');
        $this->post(route('sales-report.watch.add'), ['item' => 'product:'.$honey->product_id]); // twice: still once

        $rows = collect(app(SalesReport::class)->watch($owner->id, 'confirmed'))->keyBy('name');
        $this->assertCount(2, $rows);
        $dates = $rows['Dates'];
        $this->assertSame([2.0, 2.0, 3.0], [$dates['total']['today_orders'], $dates['total']['week_orders'], $dates['total']['month_orders']]);
        $this->assertSame([1.0, 2.0], [$dates['channels']['web']['today_orders'], $dates['channels']['web']['month_orders']]);
        $this->assertSame(1.0, $dates['channels']['whatsapp']['today_orders']);
        $this->assertSame(1000.0, $dates['channels']['web']['today_money']);
        $this->assertSame([3.0, 900.0], [$rows['Honey']['total']['month_pcs'], $rows['Honey']['total']['month_money']]);
        $this->assertSame(1, $rows['Honey']['stock']['out']);

        $this->get(route('sales-report.index', ['tab' => 'mine']))->assertOk()->assertSee('My list')->assertSeeInOrder(['Honey', 'Out of stock', 'WhatsApp'])->assertSee('Last 30 days');
        $this->get(route('sales-report.index'))->assertOk()->assertSee('My list');

        // Each person's own list; nobody removes another's.
        $other = $this->owner(['email' => 'other@example.com']);
        $this->actingAs($other)->get(route('sales-report.index', ['tab' => 'mine']))->assertSee('Your list is empty');
        $this->delete(route('sales-report.watch.remove', DB::table('sales_watch_items')->value('id')));
        $this->assertSame(2, DB::table('sales_watch_items')->where('user_id', $owner->id)->count());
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
}
