<?php

namespace Tests\Feature;

use App\Models\OrderStatus;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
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
            ->assertSeeInOrder(['Confirmed', '2', 'Packed', '1', 'Delivered', '1'])->assertSee('2 kg · 2 L')->assertSee('Dates 500g')->assertSee('1.5 kg')
            ->assertSee('Confirmed by hour')->assertSee('Where the orders came from')->assertSee('Messenger');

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
        $this->get(route('sales-report.index'))->assertSee('Confirmed by hour')->assertDontSee('Confirmed by day');
        $this->get(route('sales-report.index', ['from' => today()->subDay()->toDateString(), 'to' => today()->toDateString()]))->assertSee('Confirmed by day');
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
        $this->get(route('sales-report.index'))->assertSee('Tap a category for its items by size.');
        $this->get(route('sales-report.orders', ['product' => $dates['product_id']]))->assertOk()->assertSee($a->order_no)->assertSee($c->order_no);

        // Cancelled after it was confirmed: no sale, so it leaves today's Confirmed (the tile, the lists, the popups); the tile says what was left out.
        DB::table('orders')->where('id', $b->id)->update(['status_id' => OrderStatus::idFor('cancelled')]);
        $now = $sales->summary(today()->toDateString(), today()->toDateString())['confirmed'];
        $this->assertSame([2, 3, 1, 0], [$now['orders'], $now['all_orders'], $now['cancelled'], $now['hold']]);
        $this->assertSame(2, $sales->count('confirmed', today()->toDateString(), today()->toDateString()));
        $this->get(route('sales-report.index'))->assertSee('1 cancelled (')->assertSee('not counted. With it: 3 orders');
        $this->get(route('sales-report.orders', ['item' => $oil->id]))->assertDontSee($b->order_no);
        $this->get(route('sales-report.index', ['stage' => 'packed']))->assertOk()->assertSee('1.5 kg')->assertDontSee('Oil 1 L');
        $this->get(route('sales-report.print', ['stage' => 'confirmed']))->assertOk()->assertSee('Sales: Confirmed')->assertDontSee('Oil 1 L'); // the only order with oil was cancelled
        $this->get(route('sales-report.excel'))->assertOk()->assertDownload();
        // The team, per channel, and the Excel file with its three sheets: the orders one by one, the team, the items.
        $team = $sales->team('confirmed', today()->toDateString(), today()->toDateString());
        $this->assertSame([2, array_sum(array_column($team['rows'], 'orders'))], [$team['total']['orders'], $team['total']['orders']]);
        $this->get(route('sales-report.index'))->assertSee('Team')->assertSee('by person and source');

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

    public function test_the_daily_sheet_lists_what_left_the_shop_on_the_day_with_order_dates_and_the_stock_holds(): void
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
        // An order with its parcel; $givenAt: when it was given to the rider (null: still in the shop).
        $make = function (string $channel, string $phone, string $name, $givenAt = null, string $now = 'handed_over') use ($v, $owner, $status) {
            $o = app(OrderService::class)->create(['channel' => $channel, 'phone' => $phone, 'name' => $name, 'address_line' => 'R', 'items' => [['variant_id' => $v->id, 'qty' => 2]]], $owner);
            $s = DB::table('shipments')->insertGetId(['order_id' => $o->id, 'courier' => 'steadfast', 'consignment_id' => '33'.$o->id, 'cod_amount' => $o->grand_total, 'is_active' => 1, 'booked_at' => now()->subDay(), 'created_at' => now(), 'updated_at' => now()]);
            DB::table('orders')->where('id', $o->id)->update(['active_shipment_id' => $s, 'confirmed_by' => $owner->id, 'delivery_charge' => 130, 'grand_total' => 1130, 'status_id' => $status($now)]);
            if ($givenAt) {
                DB::table('order_events')->insert(['order_id' => $o->id, 'from_status_id' => $status('packed'), 'to_status_id' => $status('handed_over'), 'source' => 'scan', 'created_at' => $givenAt]);
            }

            return $o->fresh();
        };
        $a = $make('web', '01711000001', 'মুসলিমা খাতুন', now());
        $b = $make('messenger', '01711000002', 'Sadia', now());
        $c = $make('whatsapp', '01711000003', 'Sanjida', now());
        $d = $make('web', '01711000004', 'Gone', now(), 'cancelled');
        DB::table('orders')->where('id', $a->id)->update(['advance_verified' => 1130, 'created_at' => now()->subDays(2)]);   // all paid before; placed 2 days ago
        DB::table('orders')->where('id', $b->id)->update(['advance_verified' => 500]);    // part paid
        DB::table('orders')->where('id', $c->id)->update(['advance_verified' => 130]);    // the delivery charge only
        $old = $make('web', '01711000005', 'Left yesterday', now()->subDay());
        // The rider came after midnight: given at 00:30 today, it belongs to yesterday's shop day.
        $night = $make('web', '01711000007', 'After midnight', today()->setTime(0, 30));
        // Booked and packed today, still in the shop: not a sale of the day yet.
        $packed = $make('web', '01711000008', 'Still packed', null, 'packed');
        $toPack = $make('web', '01711000009', 'To pack', null, 'confirmed');
        $reason = fn (string $key) => DB::table('status_reasons')->where('system_key', $key)->value('id');
        $stock = $make('web', '01711000006', 'No stock', null, 'hold');
        DB::table('orders')->where('id', $stock->id)->update(['active_shipment_id' => null, 'hold_reason_id' => $reason('stock_out'), 'hold_note' => 'WAITING DATES']);
        $advance = $make('web', '01711000010', 'No advance', null, 'hold');
        DB::table('orders')->where('id', $advance->id)->update(['active_shipment_id' => null, 'hold_reason_id' => $reason('advance_wait'), 'hold_note' => 'HOLD FOR DC']);

        $r = $this->actingAs($owner)->get(route('sales-report.daily-sheet'))->assertOk();
        $r->assertSee('Daily sales sheet')->assertSee('parcels given to the rider this day')->assertSee('মুসলিমা খাতুন')->assertSee($a->order_no)->assertSee('33'.$a->id)
            ->assertSee('Order date')->assertSee(now()->subDays(2)->format('d M'))
            ->assertSee('Full amount paid in advance')->assertSee('৳500 paid in advance')->assertSee('Delivery charge paid in advance')
            ->assertSee('Cancelled after it left')->assertDontSee('Left yesterday')->assertDontSee('After midnight')->assertDontSee('Still packed')->assertDontSee($toPack->order_no)
            ->assertSee('Still in the shop now')->assertSee('packed, waiting for the rider')
            // Only the holds for stock belong on the sheet.
            ->assertSee('On hold for stock now')->assertSee('WAITING DATES')->assertDontSee('HOLD FOR DC')
            ->assertSee('Website')->assertSee('Messenger')->assertSee('WhatsApp')->assertSee('Rasel');
        // Totals leave the cancelled one out: 3 orders of 1,130 each, 130 delivery each, 1,630 paid before.
        $t = $r->viewData('totals');
        $this->assertSame([3, 3390.0, 390.0, 3000.0, 1760.0, 1630.0], [$t['orders'], (float) $t['amount'], (float) $t['delivery'], (float) $t['after'], (float) $t['advance'], (float) $t['cod']]);
        $this->assertSame([1, 1], [(int) $r->viewData('inShop')['packed']->n, (int) $r->viewData('inShop')['toPack']->n]);
        // The dashboard's Handed over card counts the same parcels on the same shop day.
        $sales = app(SalesReport::class);
        $this->assertSame(3, $sales->count('handed_over', today()->toDateString(), today()->toDateString()));
        $this->assertSame(2, $sales->count('handed_over', today()->subDay()->toDateString(), today()->subDay()->toDateString()));
        // Yesterday's sheet has the parcel given after midnight too. One person, a day with nothing, rubbish for a date.
        $this->get(route('sales-report.daily-sheet', ['day' => today()->subDay()->toDateString()]))->assertSee('Left yesterday')->assertSee('After midnight')->assertDontSee($a->order_no);
        $this->get(route('sales-report.daily-sheet', ['person' => $owner->id]))->assertSee($a->order_no)->assertSee('Daily sales sheet · Rasel');
        $this->get(route('sales-report.daily-sheet', ['day' => '2020-01-01']))->assertSee('No parcel was given to the rider on this day.');
        $this->get(route('sales-report.daily-sheet', ['day' => 'abc']))->assertOk()->assertSee($a->order_no);
        // No business name on it; the Sales report has the button.
        $r->assertDontSee('Iqbal')->assertDontSee('IQS');
        $this->get(route('sales-report.index'))->assertSee('Daily sheet')->assertSee(route('sales-report.daily-sheet', ['day' => today()->toDateString()]), false);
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
