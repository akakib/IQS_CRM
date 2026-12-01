<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Orders\HistoryOrderImport;
use App\Services\Orders\OrderService;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\CustomerSeeder;
use Database\Seeders\OrderConfigSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class HistoryOrderImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_website_order_with_a_finished_steadfast_parcel_comes_in_with_its_real_times_and_nothing_else_moves(): void
    {
        (new CatalogSeeder)->run();
        (new CustomerSeeder)->run();
        (new OrderConfigSeeder)->run();
        \App\Models\OrderStatus::forget();
        Product::factory()->withVariant(500, ['sku' => 'WC-900'])->create(['name' => 'Dates 500g']);
        $dates = ProductVariant::firstWhere('sku', 'WC-900');
        $live = app(OrderService::class)->create(['channel' => 'messenger', 'phone' => '01712000001', 'name' => 'Live', 'address_line' => 'R', 'items' => [['variant_id' => $dates->id, 'qty' => 1]]], null);

        $dir = storage_path('framework/testing/hist-'.uniqid());
        mkdir($dir, 0777, true);
        $woo = fn (int $id, string $phone, float $total, string $at, array $lines) => ['id' => $id, 'number' => (string) $id, 'status' => 'call-verified', 'date_created' => $at, 'total' => (string) $total,
            'discount_total' => '0', 'shipping_total' => '80', 'billing' => ['first_name' => 'Old', 'last_name' => 'Buyer', 'phone' => $phone, 'address_1' => 'Road 1', 'city' => 'Dhaka', 'state' => 'Dhaka'],
            'line_items' => $lines, 'customer_note' => '', 'meta_data' => [['key' => '_wc_order_attribution_utm_source', 'value' => 'fb'], ['key' => '_wc_order_attribution_utm_medium', 'value' => 'paid']]];
        file_put_contents($dir.'/page_001.json', json_encode([
            $woo(501, '01811000001', 1080, '2026-08-01T10:00:00', [['name' => 'Dates 500g', 'product_id' => 900, 'variation_id' => 0, 'quantity' => 2, 'sku' => '', 'total' => '1000']]),
            $woo(502, '01811000002', 700, '2026-08-02T10:00:00', [['name' => 'Gone product', 'product_id' => 77, 'variation_id' => 0, 'quantity' => 1, 'sku' => '', 'total' => '620']]),
            $woo(503, '01811000003', 500, '2026-08-03T10:00:00', []), // no parcel: stays out
            $woo(504, '01811000004', 900, '2026-08-04T10:00:00', []), // its parcel is still on the way: comes in as With the courier
        ]));
        file_put_contents($dir.'/parcels.json', json_encode([
            ['cn' => '9001', 'phones' => ['01811000001'], 'booked_at' => '2026-08-01 13:00:00', 'amount' => 1080, 'status' => 'delivered', 'address' => 'x', 'paid' => ['s' => 'delivered', 'at' => '2026-08-03T06:00:00.000000Z', 'cod' => 1080, 'inv' => 'B1', 'pay' => 'SFC-1']],
            ['cn' => '9002', 'phones' => ['01811000002'], 'booked_at' => '2026-08-02 13:00:00', 'amount' => 700, 'status' => 'returned', 'address' => 'x', 'paid' => null],
            ['cn' => '9004', 'phones' => ['01811000004'], 'booked_at' => '2026-08-04 13:00:00', 'amount' => 900, 'status' => 'pending', 'address' => 'x', 'paid' => null],
            // The parcel of the order made here (same phone, booked after it): that order's, not a new one.
            ['cn' => '9006', 'phones' => ['01712000001'], 'name' => 'Live', 'booked_at' => now()->addHour()->toDateTimeString(), 'amount' => 500, 'status' => 'delivered', 'address' => 'x', 'paid' => null],
            // The website never had this one: a Messenger / WhatsApp order, with what the courier knows.
            ['cn' => '9005', 'phones' => ['01811000005'], 'name' => 'Chat Buyer', 'booked_at' => '2026-08-05 13:00:00', 'amount' => 1500, 'status' => 'delivered', 'address' => 'Feni',
                'paid' => ['s' => 'delivered', 'at' => '2026-08-07T06:00:00.000000Z', 'cod' => 1500, 'inv' => 'B5', 'pay' => 'SFC-2', 'name' => 'Chat Buyer', 'phone' => '01811000005', 'items' => '2kg kath badam']],
        ]));
        $notes = DB::table('app_notifications')->count();
        $stock = DB::table('stock_movements')->count();

        $this->assertSame(3, app(HistoryOrderImport::class)->run($dir, true)['imported']); // counting only: nothing written
        $this->assertSame(1, DB::table('orders')->count());
        $r = app(HistoryOrderImport::class)->run($dir);
        $this->assertSame([4, 3, 1, 1, 1, 1, 1], [$r['read'], $r['imported'], $r['delivered'], $r['returned'], $r['no_parcel'], $r['in_transit'], $r['chat_orders']]);
        // Still on the way: With the courier, its parcel open, in no payout, so the next word from Steadfast moves it like any parcel.
        $d = DB::table('orders')->where('external_ref', '504')->first();
        $open = DB::table('shipments')->where('order_id', $d->id)->first();
        $this->assertSame([\App\Models\OrderStatus::idFor('in_transit'), 'pending', null, null, 1], [(int) $d->status_id, $open->courier_status, $open->final_at, $open->payout_id, (int) $open->is_active]);
        $this->assertNotNull($d->imported_at);
        app(\App\Services\Courier\CourierUpdateProcessor::class)->apply(new \App\Services\Courier\Data\CourierUpdate('delivery_status', '9004', $d->order_no, 'delivered', raw: ['cod_amount' => 900]), null);
        $this->assertSame(\App\Models\OrderStatus::idFor('delivered'), (int) DB::table('orders')->where('id', $d->id)->value('status_id'));
        $this->assertSame(1, $r['parcel_of_an_order_here']);
        $c = DB::table('orders')->where('order_no', 'S9005')->first();
        $this->assertSame(['chat', 'Chat Buyer', '2026-08-05 13:00:00', \App\Models\OrderStatus::idFor('delivered'), null], [$c->channel, $c->ship_name, $c->created_at, (int) $c->status_id, $c->moderator_id]);
        $this->assertSame('2kg kath badam', DB::table('order_items')->where('order_id', $c->id)->value('name_snapshot'));
        $this->assertSame('Messenger / WhatsApp', \App\Models\Order::channelLabel('chat'));
        $this->assertArrayNotHasKey('chat', \App\Models\Order::manualChannels()); // nobody picks it by hand

        $a = DB::table('orders')->where('external_ref', '501')->first();
        $this->assertSame(['W501', 'web', \App\Models\OrderStatus::idFor('delivered'), null, '2026-08-01 10:00:00', 'fb_ad', 'cod_collected'],
            [$a->order_no, $a->channel, (int) $a->status_id, $a->moderator_id, $a->created_at, $a->ad_source, $a->payment_status]);
        $this->assertNotNull($a->imported_at);
        $this->assertSame('2026-08-03 12:00:00', DB::table('order_events')->where('order_id', $a->id)->where('to_status_id', \App\Models\OrderStatus::idFor('delivered'))->value('created_at')); // Steadfast's time, here
        $this->assertSame(4, DB::table('order_events')->where('order_id', $a->id)->where('source', 'system')->whereNull('user_id')->count());
        $this->assertSame($dates->id, (int) DB::table('order_items')->where('order_id', $a->id)->value('variant_id'));
        $ship = DB::table('shipments')->where('order_id', $a->id)->first();
        $this->assertSame(['9001', 'delivered', 1080.0], [$ship->consignment_id, $ship->courier_status, (float) $ship->collected_amount]);
        $this->assertNotNull($ship->payout_id); // paid long ago: not in what the courier owes

        $b = DB::table('orders')->where('external_ref', '502')->first();
        $this->assertSame(\App\Models\OrderStatus::idFor('returned'), (int) $b->status_id);
        $this->assertNotNull($b->return_received_at); // not in Returns to receive
        // Returns to receive counts what is still to be taken in (returned and partly delivered): none of the old ones.
        $this->assertSame(0, DB::table('orders')->whereNotNull('imported_at')->whereIn('status_id', \App\Models\OrderStatus::idsFor(\App\Services\Packaging\ReturnService::STATES))->whereNull('return_received_at')->count());
        $this->assertSame('Gone product', DB::table('order_items')->where('order_id', $b->id)->value('name_snapshot'));

        // Nobody was told, no stock moved, and the old customer now counts as one who bought before.
        $this->assertSame([$notes, $stock], [DB::table('app_notifications')->count(), DB::table('stock_movements')->count()]);
        $this->assertSame(1, (int) DB::table('customers')->where('id', $a->customer_id)->value('delivered_count'));
        $this->assertSame(0, (int) DB::table('customers')->where('id', $a->customer_id)->value('iqs_delivered_count')); // not worked here: the rules trust as before
        $this->assertSame([], app(\App\Services\Orders\WebsiteStatusPush::class)->plan(\App\Models\Order::find($a->id))); // never sent back to the website
        // Again: nothing twice.
        $again = app(HistoryOrderImport::class)->run($dir);
        $this->assertSame([0, 0], [$again['imported'], $again['chat_orders']]);
        $this->assertSame(5, DB::table('orders')->count());
        // The next live order takes the next IQ number, as if the old ones had no number.
        $next = app(OrderService::class)->create(['channel' => 'messenger', 'phone' => '01712000002', 'name' => 'Live 2', 'address_line' => 'R', 'items' => [['variant_id' => $dates->id, 'qty' => 1]]], null);
        $this->assertSame((int) substr($live->order_no, 2) + 1, (int) substr($next->order_no, 2));

        // Order management says it was imported and that the System did it; the Sales report counts it on its own day.
        $this->actingAs($this->owner())->get('/desk?order='.$a->id)->assertOk()->assertSee('Imported from previous data')->assertSee('W501');
        $s = app(\App\Services\Reports\SalesReport::class)->summary('2026-08-01', '2026-08-03');
        $this->assertSame([2, 1], [$s['confirmed']['orders'], $s['delivered']['orders']]);
        $this->assertSame(2, app(\App\Services\Reports\SalesReport::class)->summary('2026-08-01', '2026-08-31')['delivered']['orders']); // with the chat order // both were confirmed; one came back
        array_map('unlink', glob($dir.'/*'));
        rmdir($dir);
    }
}
