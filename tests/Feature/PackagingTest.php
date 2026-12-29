<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\VariantPrice;
use App\Services\Catalog\ProductService;
use App\Services\Courier\BookingService;
use App\Services\Orders\DeskService;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderStateMachine;
use App\Services\Packaging\BatchService;
use App\Services\PermissionService;
use App\Services\Reports\SalesReport;
use App\Services\SettingsService;
use App\Services\Telegram\TelegramService;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\CustomerSeeder;
use Database\Seeders\NotificationSeeder;
use Database\Seeders\OrderConfigSeeder;
use Database\Seeders\PointsSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PackagingTest extends TestCase
{
    use RefreshDatabase;

    private User $desk;

    private User $packer;

    private ProductVariant $dates;

    private ProductVariant $nuts;

    protected function setUp(): void
    {
        parent::setUp();
        (new CatalogSeeder)->run();
        (new CustomerSeeder)->run();
        (new OrderConfigSeeder)->run();
        (new RoleSeeder)->run();
        (new NotificationSeeder)->run();
        OrderStatus::forget();
        TelegramService::$sent = [];
        config(['services.telegram.shop_chat_id' => '-100123']);

        Product::factory()->withVariant(600, ['sku' => 'DATE', 'shelf_code' => 'B2'])->create(['name' => 'Dates']);
        Product::factory()->withVariant(400, ['sku' => 'NUTS', 'shelf_code' => 'A1'])->create(['name' => 'Nuts']);
        $this->dates = ProductVariant::firstWhere('sku', 'DATE');
        $this->nuts = ProductVariant::firstWhere('sku', 'NUTS');

        $this->desk = $this->owner(['name' => 'Desk']);
        $this->packer = User::factory()->create(['name' => 'Packer', 'telegram_user_id' => '555']);
        $this->packer->roles()->attach(DB::table('roles')->where('system_key', 'packaging')->value('id'));
        app(PermissionService::class)->bump();
    }

    private function booked(string $phone, array $items): Order
    {
        $order = app(OrderService::class)->create([
            'channel' => 'messenger', 'phone' => $phone, 'name' => 'Karim', 'address_line' => 'Road 1', 'items' => $items,
        ], $this->desk);
        $sm = app(OrderStateMachine::class);
        $sm->transition($order, 'record_verified', null, 'rule');
        $sm->transition($order, 'confirmed', $this->desk);
        app(BookingService::class)->book([$order->id], $this->desk);

        return $order->fresh();
    }

    private function key(Order $o): string
    {
        return OrderStatus::map()[$o->fresh()->status_id]['key'];
    }

    private function label(Order $o): string
    {
        return DB::table('shipment_labels')->where('order_id', $o->id)->whereNull('voided_at')->value('barcode');
    }

    /** Scan the label (claims the order), tick every item, press Packed. */
    private function packIt(Order $o, ?string $code = null): void
    {
        $this->postJson('/packaging/scan', ['code' => $code ?? $this->label($o)])->assertJson(['ok' => true]);
        $this->postJson("/packaging/orders/{$o->id}/pack", ['items' => DB::table('order_items')->where('order_id', $o->id)->pluck('id')->all()])->assertJson(['ok' => true]);
    }

    public function test_packed_tabs_list_what_was_packed_own_for_a_packer_all_for_a_manager_without_the_phone_for_the_shop(): void
    {
        $a = $this->booked('01811111111', [['variant_id' => $this->dates->id, 'qty' => 2]]);
        $b = $this->booked('01822222222', [['variant_id' => $this->nuts->id, 'qty' => 1]]);
        $other = User::factory()->create(['name' => 'Second packer']);
        $other->roles()->attach(DB::table('roles')->where('system_key', 'packaging')->value('id'));
        $this->actingAs($this->packer);
        $this->packIt($a);
        $this->actingAs($other);
        $this->packIt($b);

        // The packer: their own only, with the items, who packed, waiting for the rider, the label again; never a phone.
        $this->actingAs($this->packer)->get('/packaging?show=today')->assertOk()
            ->assertSeeInOrder(['To pack', 'Repack', 'Waiting', 'Mine', 'On hold', 'Today', 'Packed'], false);
        $this->get('/packaging?show=packed&from='.today()->toDateString().'&to='.today()->toDateString())->assertOk()
            ->assertSee($a->order_no)->assertDontSee($b->order_no)->assertSee('Dates')->assertSee('Packed by Packer')
            ->assertSee('Waiting for rider')->assertSee('Print label again')->assertDontSee('01811111111');
        $this->get('/packaging?show=packed&q=01811111111')->assertDontSee($a->order_no); // no search by phone for the shop
        $this->get('/packaging?show=packed&q='.$a->order_no)->assertSee($a->order_no);
        $this->get('/packaging?show=packed&from='.today()->subDay()->toDateString().'&to='.today()->subDay()->toDateString())->assertDontSee($a->order_no);

        // A manager: everyone's, by packer, with the phone and search by it.
        $this->actingAs($this->desk)->get('/packaging?show=packed')->assertSee($a->order_no)->assertSee($b->order_no)->assertSee('01811111111');
        $this->get('/packaging?show=packed&packer='.$other->id)->assertSee($b->order_no)->assertDontSee($a->order_no);
        $this->get('/packaging?show=packed&q=01822222222')->assertSee($b->order_no)->assertDontSee($a->order_no);

        // Every list shows the product photo: the packed list, the packing checklist, the order page and Order management.
        $photo = 'https://iqbalstorebd.com/wp-content/uploads/t5-test-dates.jpg';
        DB::table('products')->where('id', $this->dates->product_id)->update(['image_url' => $photo]);
        $this->actingAs($this->packer)->get('/packaging?show=today')->assertSee($photo, false);
        $this->getJson(route('packaging.preview', $a))->assertJsonPath('items.0.image', $photo);
        $this->actingAs($this->desk)->get('/orders/'.$a->id)->assertSee($photo, false);
        $this->get('/desk?order='.$a->id)->assertSee($photo, false);

        // The label prints again (the same one: the box still scans).
        $before = $this->label($a);
        $this->actingAs($this->packer)->get(route('packaging.labels', ['orders' => $a->id]))->assertOk()->assertSee($before);
        $this->assertSame($before, $this->label($a));
    }

    public function test_batches_go_by_lines_of_paper_never_split_an_order_and_print_on_80mm_without_customer_details(): void
    {
        app(SettingsService::class)->set(['packaging.batch_lines' => 6, 'packaging.batch_orders' => 15]);
        // Oldest first: a (1 item = 2 lines), b (2 items = 3 lines), c (1 item = 2 lines). 6 lines: a + b fit (5), c waits.
        $a = $this->booked('01811111111', [['variant_id' => $this->dates->id, 'qty' => 2]]);
        $b = $this->booked('01822222222', [['variant_id' => $this->dates->id, 'qty' => 1], ['variant_id' => $this->nuts->id, 'qty' => 1]]);
        $c = $this->booked('01833333333', [['variant_id' => $this->nuts->id, 'qty' => 3]]);

        $this->actingAs($this->packer)->get('/packaging')->assertSee('Print next batch')->assertSee('2 orders');
        $this->actingAs($this->desk)->get('/packaging')->assertSee('Next batch: 2 orders · 5 lines')->assertSee('3 waiting in all');
        $this->actingAs($this->packer);
        $this->post(route('packaging.next-batch'))->assertRedirect();
        $first = DB::table('batches')->orderBy('id')->first();
        $this->assertSame([$a->id, $b->id], DB::table('orders')->where('batch_id', $first->id)->orderBy('id')->pluck('id')->all());
        $this->assertStringStartsWith('B'.now()->format('dmy').'-01', $first->batch_no);

        // The 80 mm list: shelves first, then each order with its items to tick; no customer name or phone.
        $this->get(route('packaging.batch-list', $first->id))->assertOk()->assertSee('BATCH '.$first->batch_no)
            ->assertSeeInOrder(['PACK EACH ORDER', $a->order_no, $b->order_no])->assertDontSee('TAKE FROM THE SHELVES')
            ->assertSee('Print 2 labels')->assertSee('Print the list')->assertDontSee('01811111111'); // the name rides along for the stickers, never the phone

        // Next press: c alone (02). Then nothing left.
        $this->actingAs($this->desk)->get('/packaging')->assertSee('Next batch: 1 orders · 2 lines')->assertSeeText($first->batch_no.' · 0/2 packed');
        $this->actingAs($this->packer);
        $this->post(route('packaging.next-batch'));
        $this->assertSame(2, DB::table('batches')->count());
        $this->assertNotNull($c->fresh()->batch_id);
        $this->actingAs($this->desk)->get('/packaging')->assertSee('No new order to print.');
        $this->actingAs($this->packer);

        // One order bigger than the limit goes alone, never split.
        $big = $this->booked('01844444444', [['variant_id' => $this->dates->id, 'qty' => 1], ['variant_id' => $this->nuts->id, 'qty' => 1]]);
        app(SettingsService::class)->set(['packaging.batch_lines' => 2]);
        $this->actingAs($this->desk)->get('/packaging')->assertSee('Next batch: 1 orders · 3 lines');
        $this->actingAs($this->packer);

        // Its labels: the sticker points to the batch list for items that do not fit.
        $this->get(route('packaging.labels', ['orders' => $a->id]))->assertOk()->assertSee($first->batch_no)->assertDontSee('Dates')->assertSee('Batch list (80 mm)'); // no item list on the sticker, the batch no under the barcode
    }

    public function test_today_sheet_ticks_packed_then_label_on_locks_them_and_only_a_manager_takes_one_back(): void
    {
        Artisan::call('notifications:sync');
        $a = $this->booked('01811111111', [['variant_id' => $this->dates->id, 'qty' => 2]]);
        $this->actingAs($this->packer)->post(route('packaging.next-batch'));
        $label = $this->label($a);

        // The sheet: the label, the items, Packed to press; Label on waits for Packed.
        $this->get('/packaging?show=today')->assertOk()->assertSee($label)->assertSee('Dates')->assertSee('After Packed')->assertDontSee('01811111111');
        $this->post(route('packaging.mark', [$a->id, 'label']))->assertSessionHasErrors('order'); // not before Packed

        // Packed: one yes, no scan needed. Then Label on.
        $this->post(route('packaging.mark', [$a->id, 'packed']))->assertSessionHasNoErrors();
        $this->assertSame('packed', $this->key($a));
        $this->assertSame($this->packer->id, (int) $a->fresh()->packer_id);
        $this->post(route('packaging.mark', [$a->id, 'label']))->assertSessionHasNoErrors();
        $this->assertNotNull(DB::table('shipment_labels')->where('barcode', $label)->value('applied_at'));
        $this->get('/packaging?show=today')->assertSee('✓ Packed', false)->assertSee('✓ Label on', false)->assertSee('Ask to undo')->assertSeeText('Packed 1/1 · Label 1/1');

        // Locked: a packer cannot take it back, only ask; the managers are told.
        $this->post(route('packaging.undo-now', $a->id), ['mark' => 'label', 'reason' => 'wrong box'])->assertForbidden();
        $this->post(route('packaging.undo-ask', $a->id), ['mark' => 'label', 'reason' => 'Put it on the wrong box'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('app_notifications', ['user_id' => $this->desk->id, 'title' => 'Undo Label on? '.$a->order_no]);
        $this->assertNotNull(DB::table('shipment_labels')->where('barcode', $label)->value('applied_at')); // stays until answered

        // The manager approves: Label on goes, Packed stays. Then takes Packed back themselves: back to packing.
        $ask = DB::table('packing_undo_requests')->value('id');
        $this->actingAs($this->desk)->post(route('packaging.undo-decide', $ask), ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->assertNull(DB::table('shipment_labels')->where('barcode', $label)->value('applied_at'));
        $this->assertSame('packed', $this->key($a));
        $this->post(route('packaging.undo-now', $a->id), ['mark' => 'packed', 'reason' => 'Box was empty'])->assertSessionHasNoErrors();
        $this->assertSame('ready_for_packaging', $this->key($a));
        $this->assertNull($a->fresh()->packed_at);
    }

    public function test_a_packers_simple_page_is_two_tabs_and_one_button_print_label_then_done(): void
    {
        $a = $this->booked('01811111111', [['variant_id' => $this->dates->id, 'qty' => 2], ['variant_id' => $this->nuts->id, 'qty' => 1]]);
        DB::table('shipment_labels')->where('order_id', $a->id)->update(['printed_at' => null]);

        // Four tabs (On hold before Packed). To pack: how many wait and Print next batch; nothing to press on an order. No manager tools, no phone.
        $this->actingAs($this->packer)->get('/packaging')->assertOk()->assertSeeInOrder(['To pack', 'Ongoing', 'On hold', 'Packed', 'Stock'])
            ->assertSee('Print next batch')->assertSee($a->order_no)->assertSee('Dates')->assertDontSee('>Packing Done</button>', false)->assertDontSee('>Hold</button>', false)
            ->assertDontSee('Tools')->assertSee('Select all')->assertDontSee('01811111111'); // Select all: ticks for Print selected (who prints batches)

        // Printed as a batch: it is Ongoing, opened first, with its items; a label not marked printed (a PDF) still gets Done.
        $this->post(route('packaging.next-batch'));
        $this->get('/packaging')->assertSee('Dates')->assertSee('Nuts')->assertSee('>Packing Done</button>', false)->assertDontSee('>Print label<', false)->assertDontSee('>Print labels<', false)->assertSee('Reprint labels')->assertDontSee('Printer test')->assertDontSee('Print next batch');

        // Printed: the button is Done. One yes = packed and the label on.
        $this->get(route('packaging.labels', ['orders' => $a->id]));
        $this->get('/packaging')->assertSee('Yes, done')->assertDontSee('Print label</a>', false);
        // Done needs the label on the box scanned: none or another label is refused, this order's label goes through.
        $this->post(route('packaging.mark-done', $a->id))->assertSessionHasErrors('code');
        $this->post(route('packaging.mark-done', $a->id), ['code' => 'IQ99999-1'])->assertSessionHasErrors('code');
        $this->post(route('packaging.mark-done', $a->id), ['code' => strtolower(DB::table('shipment_labels')->where('order_id', $a->id)->whereNull('voided_at')->value('barcode'))])->assertSessionHasNoErrors();
        $this->assertSame('packed', $this->key($a));
        $this->assertNotNull(DB::table('shipment_labels')->where('order_id', $a->id)->whereNull('voided_at')->value('applied_at'));
        $this->get('/packaging?show=ongoing')->assertSee('Nothing in hand.'); // left Ongoing (the page now opens on To pack)

        // Packed: their own, today and yesterday at a tap.
        $this->get(route('packaging.index', ['show' => 'packed', 'from' => today()->toDateString(), 'to' => today()->toDateString()]))
            ->assertSee($a->order_no)->assertSee('Yesterday')->assertSee('Waiting for rider');

        // The owner keeps the full page.
        $this->actingAs($this->desk)->get('/packaging')->assertSee('Repack')->assertSee('On hold')->assertSee('Mine');
    }

    public function test_a_packer_sees_the_customer_note_and_the_for_packer_note_on_their_page_and_in_done(): void
    {
        $a = $this->booked('01811111111', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $b = $this->booked('01822222222', [['variant_id' => $this->nuts->id, 'qty' => 1]]);
        DB::table('orders')->where('id', $a->id)->update(['customer_note' => 'Gift wrap please, call 01712-345678', 'packer_note' => "Two separate packets\nNo bill inside"]);

        // To pack: the notes inside the opened order, the phone hidden; an order without notes shows none.
        $this->actingAs($this->packer)->get('/packaging?show=all')->assertOk()
            ->assertSee('Customer note: Gift wrap please, call')->assertSee('For packer: Two separate packets', false)
            ->assertDontSee('01712-345678')->assertSeeInOrder([$a->order_no, 'Customer note', $b->order_no]);
        $this->assertSame(2, substr_count($this->get('/packaging?show=all')->getContent(), 'Customer note: ')); // the one order's, and the Done popup's (empty until a scan)

        // Ongoing: on the card above the items, and in the Done popup after the scan.
        $this->post(route('packaging.next-batch'));
        $this->get(route('packaging.labels', ['orders' => $a->id.','.$b->id]));
        $page = $this->get('/packaging?show=ongoing')->assertSee('Customer note: Gift wrap please, call')->assertSee('x-text="pop.note"', false)
            ->assertSee('x-text="pop.packerNote"', false)->assertDontSee('01712-345678');
        $this->assertStringContainsString('Gift wrap please, call', html_entity_decode($page->getContent()));
    }

    public function test_a_sticker_has_the_full_address_the_district_by_name_and_no_phone(): void
    {
        $a = $this->booked('01811111111', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        DB::table('orders')->where('id', $a->id)->update(['ship_address' => 'House 5, Road 2, call 01712-345678 before', 'ship_thana' => 'Panchlaish', 'ship_district' => 'BD-10']);
        $this->actingAs($this->packer)->get(route('packaging.labels', ['orders' => $a->id]))->assertOk()
            ->assertSee('House 5, Road 2, call before, Panchlaish, Chattogram')
            ->assertDontSee('BD-10')->assertDontSee('01712-345678')->assertDontSee('01811111111')->assertDontSee('Iqbal Store');
    }

    public function test_a_packer_holds_from_ongoing_it_leaves_their_lists_and_comes_back_to_ongoing(): void
    {
        Artisan::call('notifications:sync');
        $a = $this->booked('01811111111', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $this->actingAs($this->packer)->post(route('packaging.next-batch'));
        $this->get('/packaging')->assertSee($a->order_no)->assertSee('Put on hold')->assertSee('Stock out')->assertSee('In godown or shop')->assertSee('Damaged or wrong item on the shelf')
            ->assertDontSee('Item not found while packaging')->assertDontSee('Waiting for stock')->assertDontSee('Waiting for advance payment');

        // Hold with a reason, no scan needed: on hold, out of Ongoing and To pack, the moderator and managers told.
        $reason = DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'stock_out')->value('id');
        // Item not found asks which item (owner 2026-12-03): without one it is refused in words, the popup comes back.
        $this->post(route('packaging.hold', $a->id), ['reason_id' => $reason, 'note' => 'Dates not on the shelf', '_hold_no' => $a->order_no, '_hold_url' => route('packaging.hold', $a->id), '_hold_items' => '[]'])
            ->assertSessionHasErrors('variant_ids');
        $this->assertSame('ready_for_packaging', $this->key($a));
        $this->followingRedirects()->post(route('packaging.hold', $a->id), ['reason_id' => $reason, '_hold_no' => $a->order_no, '_hold_url' => route('packaging.hold', $a->id), '_hold_items' => '[]'])
            ->assertSee('Not saved. Please fix:')->assertSee('Tick the item that is missing.');
        $this->post(route('packaging.hold', $a->id), ['reason_id' => $reason, 'variant_ids' => [$this->nuts->id]])->assertSessionHasErrors('variant_ids.0'); // not in this order
        $this->post(route('packaging.hold', $a->id), ['reason_id' => $reason, 'note' => 'Dates not on the shelf', 'variant_ids' => [$this->dates->id]])->assertSessionHasNoErrors();
        $this->assertSame('hold', $this->key($a));
        $this->assertDatabaseHas('stock_issue_reports', ['order_id' => $a->id, 'variant_id' => $this->dates->id, 'status' => 'open']);
        $this->assertDatabaseHas('app_notifications', ['title' => 'Item not found: '.$this->dates->product->name.($this->dates->name !== 'Default' ? ' · '.$this->dates->name : '')]);
        $this->get('/packaging?show=hold')->assertSee('Missing')->assertSee('Waiting for manager');
        $this->get('/packaging?show=ongoing')->assertSee('Nothing in hand.');
        $this->get('/packaging?show=all')->assertDontSee($a->order_no.'</span>', false);
        $this->assertDatabaseHas('app_notifications', ['title' => $a->order_no.' held by packer Packer']);
        // The packer sees it in On hold, with the reason and the note.
        $this->get('/packaging?show=hold')->assertOk()->assertSee($a->order_no)->assertSee('Stock out')->assertSee('Dates not on the shelf');

        // Sent back to packaging: Ongoing again (its sticker is printed, its batch kept).
        app(OrderStateMachine::class)->transition($a->fresh(), 'ready_for_packaging', $this->desk);
        $this->get('/packaging?show=ongoing')->assertSee($a->order_no)->assertSee('>Packing Done</button>', false); // its label not marked printed: Done all the same (the yes marks it printed)
        $this->post(route('packaging.mark-done', $a->id), ['code' => DB::table('shipment_labels')->where('order_id', $a->id)->whereNull('voided_at')->value('barcode')])->assertSessionHasNoErrors();
        $this->assertNotNull(DB::table('shipment_labels')->where('order_id', $a->id)->whereNull('voided_at')->value('printed_at')); // on the box = printed
    }

    public function test_the_print_station_makes_the_next_batch_and_gives_its_stickers_and_list_without_leaving_the_page(): void
    {
        $a = $this->booked('01811111111', [['variant_id' => $this->dates->id, 'qty' => 2], ['variant_id' => $this->nuts->id, 'qty' => 1]]);
        $this->actingAs($this->packer)->get('/packaging')->assertSee(route('packaging.print-station'), false);
        $this->get(route('packaging.print-station'))->assertOk()->assertSee('Keep this page open')->assertSee('Print next batch');

        $r = $this->postJson(route('packaging.station-batch'))->assertOk()->assertJsonPath('ok', true)->json();
        $this->assertCount(1, $r['stickers']);
        $this->assertSame($a->order_no, $r['stickers'][0]['order_no']);
        $this->assertNotSame('', $r['stickers'][0]['bars']);
        $this->assertStringNotContainsString('01811111111', json_encode($r)); // never the phone
        $this->assertCount(2, $r['receipt']['orders'][0]['items']);
        $this->postJson($r['printed'])->assertJsonPath('marked', 1);
        $this->get('/packaging?show=ongoing')->assertSee('Packing Done');

        // Print again: the same batch; nothing left: a clear no.
        $this->postJson(route('packaging.station-batch'), ['batch' => $r['id']])->assertJsonPath('batch', $r['batch']);
        $this->postJson(route('packaging.station-batch'))->assertJsonPath('ok', false);

        // Reprint one label (torn): by the label no, the order no or its last digits; the same label no again. Unknown: a clear no.
        $label = $r['stickers'][0]['barcode'];
        $this->postJson(route('packaging.station-label'), ['code' => strtolower($label)])->assertJsonPath('ok', true)->assertJsonPath('sticker.barcode', $label);
        $this->postJson(route('packaging.station-label'), ['code' => $a->order_no])->assertJsonPath('sticker.barcode', $label);
        $this->postJson(route('packaging.station-label'), ['code' => substr($a->order_no, -3)])->assertJsonPath('sticker.order_no', $a->order_no);
        $this->postJson(route('packaging.station-label'), ['code' => 'IQ99999'])->assertJsonPath('ok', false);
        $this->get(route('packaging.print-station'))->assertSee('Reprint one label');
    }

    /** Corner cases (owner 2026-12-01): packers see today's and yesterday's batches; a manager any day. */
    public function test_corner_cases_of_which_days_batches_the_print_station_lists(): void
    {
        $orders = collect(['01811111111', '01822222222', '01833333333'])->map(fn ($p) => $this->booked($p, [['variant_id' => $this->dates->id, 'qty' => 1]]));
        $this->actingAs($this->packer);
        $ids = [];
        foreach ($orders as $o) {
            $ids[] = $this->postJson(route('packaging.station-batch'), ['orders' => [$o->id]])->assertJsonPath('ok', true)->json('id');
        }
        [$today, $yesterday, $old] = $ids;
        $no = fn ($id) => DB::table('batches')->where('id', $id)->value('batch_no');
        DB::table('batches')->where('id', $yesterday)->update(['created_at' => today()->subDay()->setTime(15, 0)]);
        DB::table('batches')->where('id', $old)->update(['created_at' => today()->subDays(5)->setTime(10, 0)]);
        $page = fn (array $q = []) => $this->get(route('packaging.print-station', $q))->assertOk();

        // A packer: Today and Yesterday, nothing older, and no day picker.
        $page()->assertSee($no($today))->assertDontSee($no($yesterday))->assertDontSee($no($old))->assertSee('Yesterday')->assertDontSee('Other day');
        $page(['day' => 'yesterday'])->assertSee($no($yesterday))->assertDontSee($no($today))->assertSee('Yesterday&#039;s batches', false);
        // Asking for an older day by hand, a day to come, or rubbish: today instead, never the old batch.
        foreach ([today()->subDays(5)->toDateString(), today()->addDay()->toDateString(), 'abc', '2026-13-45', '<script>'] as $d) {
            $page(['day' => $d])->assertSee($no($today))->assertDontSee($no($old));
        }
        // Nor by asking for the old batch's labels straight.
        $this->postJson(route('packaging.station-batch'), ['batch' => $old])->assertForbidden()->assertJsonPath('ok', false);
        $this->postJson(route('packaging.station-batch'), ['batch' => $yesterday])->assertOk()->assertJsonPath('batch', $no($yesterday));

        // A packaging manager (and the owner): any day before today, with a day picker.
        $manager = User::factory()->create(['name' => 'Taukir']);
        $manager->roles()->attach($this->role(['packaging.view', 'packaging.manage'], [], 'Packaging manager')->id); // as the Manager role holds them on production
        app(PermissionService::class)->bump();
        foreach ([$manager, $this->desk] as $who) {
            $this->actingAs($who);
            $page()->assertSee('Other day');
            $page(['day' => today()->subDays(5)->toDateString()])->assertSee($no($old))->assertDontSee($no($today))->assertSee('Batches of '.today()->subDays(5)->format('d M Y'));
            $this->postJson(route('packaging.station-batch'), ['batch' => $old])->assertOk()->assertJsonPath('batch', $no($old));
            $page(['day' => today()->subDays(30)->toDateString()])->assertSee('No batch on this day.');
            $page(['day' => today()->addDays(3)->toDateString()])->assertSee($no($today)); // a day to come: today
        }
        // A manager can do here all the owner can: make a new batch too, with the button for it.
        $this->actingAs($manager);
        $page()->assertSee('Print next batch');
        $this->postJson(route('packaging.station-batch'))->assertOk()->assertJsonPath('ok', false); // nothing waiting: a plain no, not a refusal
        $this->postJson(route('packaging.station-label'), ['code' => $orders[0]->order_no])->assertJsonPath('ok', true);
        // Someone with neither (a moderator) cannot open the page at all.
        $this->actingAs(User::factory()->create())->get(route('packaging.print-station'))->assertForbidden();
    }

    /** Corner cases (owner 2026-12-01): one parcel's label out of a batch, never the whole batch by mistake. */
    /** Owner 2026-12-02: once an order is edited, its old label is never printed again, from any reprint. */
    public function test_an_edited_order_never_gets_its_old_label_from_a_reprint(): void
    {
        $a = $this->booked('01811111111', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $b = $this->booked('01822222222', [['variant_id' => $this->nuts->id, 'qty' => 1]]);
        $this->actingAs($this->packer);
        $id = $this->postJson(route('packaging.station-batch'))->assertJsonPath('ok', true)->json('id');
        $old = $this->label($a);
        $keep = $this->label($b);

        // The order is edited after the batch (a substitute item): version 2. Its old label was printed already:
        // the packer's card is red and says why, with Print label instead of Done.
        DB::table('shipment_labels')->where('barcode', $old)->update(['printed_at' => now()]);
        DB::table('orders')->where('id', $a->id)->update(['current_version' => 2]);
        $this->get(route('packaging.index', ['filter' => 'ongoing']))->assertOk()->assertSee('Order changed: print the new label')->assertSee('Print label');

        // One label: the new label, never the old one; the old one is voided.
        $one = $this->postJson(route('packaging.station-label'), ['code' => $a->order_no])->assertJsonPath('ok', true)->json('sticker');
        $this->assertNotSame($old, $one['barcode']);
        $this->assertSame($a->order_no.'-2', $one['barcode']);
        $this->assertNotNull(DB::table('shipment_labels')->where('barcode', $old)->value('voided_at'));
        // The old label no no longer finds anything to print.
        $this->postJson(route('packaging.station-label'), ['code' => $old])->assertJsonPath('ok', true)->assertJsonPath('sticker.barcode', $a->order_no.'-2');

        // The whole batch again: the edited order with its new label, the other order untouched; asking twice makes no third label.
        foreach ([1, 2] as $time) {
            $st = collect($this->postJson(route('packaging.station-batch'), ['batch' => $id])->json('stickers'))->keyBy('order_no');
            $this->assertSame($a->order_no.'-2', $st[$a->order_no]['barcode']);
            $this->assertSame($keep, $st[$b->order_no]['barcode']);
            $this->assertTrue($st[$a->order_no]['renewed']);
            $this->assertFalse($st[$b->order_no]['renewed']);
        }
        $this->assertSame(1, DB::table('shipment_labels')->where('order_id', $a->id)->whereNull('voided_at')->count());
        $this->assertSame(2, DB::table('shipment_labels')->where('order_id', $a->id)->count());

        // A cancelled order in the batch gets no new label and no sticker.
        DB::table('orders')->where('id', $b->id)->update(['current_version' => 2, 'status_id' => OrderStatus::idFor('cancelled')]);
        DB::table('shipment_labels')->where('order_id', $b->id)->update(['voided_at' => now()]);
        $st = collect($this->postJson(route('packaging.station-batch'), ['batch' => $id])->json('stickers'))->keyBy('order_no');
        $this->assertFalse($st->has($b->order_no));
        $this->assertSame(0, DB::table('shipment_labels')->where('order_id', $b->id)->whereNull('voided_at')->count());
    }

    public function test_corner_cases_of_reprinting_one_label_of_a_batch(): void
    {
        $a = $this->booked('01811111111', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $b = $this->booked('01822222222', [['variant_id' => $this->nuts->id, 'qty' => 1]]);
        $c = $this->booked('01833333333', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $this->actingAs($this->packer);
        $r = $this->postJson(route('packaging.station-batch'))->assertOk()->assertJsonPath('ok', true)->json();
        $this->assertCount(3, $r['stickers']);

        // The batch opened again lists each parcel with what tells it apart: label no, name, order no. Never the phone.
        $again = $this->postJson(route('packaging.station-batch'), ['batch' => $r['id']])->assertOk()->json();
        $this->assertSame([$a->order_no, $b->order_no, $c->order_no], collect($again['stickers'])->pluck('order_no')->sort()->values()->all());
        foreach ($again['stickers'] as $s) {
            $this->assertNotSame('', $s['barcode']);
            $this->assertSame('Karim', $s['name']);
            $this->assertArrayHasKey('cn', $s);
            $this->assertNotSame('', $s['bars']);
        }
        foreach (['01811111111', '01822222222', '01833333333'] as $phone) {
            $this->assertStringNotContainsString($phone, json_encode($again['stickers'])); // the whole phone: a courier no can hold 018 by chance
        }
        // Opening a batch to look does not print or mark anything.
        $this->assertSame(0, DB::table('shipment_labels')->whereNotNull('printed_at')->count());

        // One label by its order no, its label no, small letters, spaces: that parcel only, with the same label no as before.
        foreach ([$b->order_no, strtolower($b->order_no), ' '.substr($b->order_no, 0, 3).' '.substr($b->order_no, 3).' ', $this->label($b)] as $code) {
            $one = $this->postJson(route('packaging.station-label'), ['code' => $code])->assertJsonPath('ok', true)->json('sticker');
            $this->assertSame([$b->order_no, $this->label($b)], [$one['order_no'], $one['barcode']]);
        }
        // Last digits: the one order that ends so. Digits that are the end of two orders: the page offers both to pick from, and gives no label by itself.
        $this->postJson(route('packaging.station-label'), ['code' => substr($c->order_no, -2)])->assertJsonPath('sticker.order_no', $c->order_no);
        DB::table('orders')->where('id', $c->id)->update(['order_no' => 'IQ2'.substr($b->order_no, -4)]); // now two orders end with the same four digits
        $shared = $this->postJson(route('packaging.station-label'), ['code' => substr($b->order_no, -4)])->assertJsonPath('ok', false)->assertJsonMissingPath('sticker')->json();
        $this->assertEqualsCanonicalizing([$b->order_no, 'IQ2'.substr($b->order_no, -4)], $shared['choices']);
        // Digits that end no order.
        $this->postJson(route('packaging.station-label'), ['code' => '7777'])->assertJsonPath('ok', false)->assertJsonMissingPath('choices');
        // Nothing typed, rubbish, an order that was never in a batch: a clear no.
        $never = app(OrderService::class)->create(['channel' => 'messenger', 'phone' => '01899999999', 'name' => 'New', 'address_line' => 'R', 'items' => [['variant_id' => $this->dates->id, 'qty' => 1]]], $this->desk);
        foreach (['', '   ', '!!!', 'IQ99999', $never->order_no] as $code) {
            $this->postJson(route('packaging.station-label'), ['code' => $code])->assertJsonPath('ok', false)->assertJsonMissingPath('sticker');
        }
        // The page itself: the button that opens a batch's parcels, and a label button for each.
        $this->get(route('packaging.print-station'))->assertOk()->assertSee('One label')->assertSee('Each button prints that one parcel only.');
        // Someone with no packaging work cannot ask for labels.
        $this->actingAs(User::factory()->create())->postJson(route('packaging.station-label'), ['code' => $b->order_no])->assertForbidden();
    }

    public function test_a_packers_bottom_bar_is_packaging_and_handover_only(): void
    {
        $bar = fn ($html) => Str::between($html, 'app-bottom-nav', '</nav>');
        $html = $bar($this->actingAs($this->packer)->get('/packaging')->assertOk()->getContent());
        $this->assertStringContainsString('Handover', $html);
        $this->assertStringNotContainsString('Chats', $html);
        $this->assertStringNotContainsString('Products', $html);
        $this->assertStringNotContainsString('>Home', str_replace(['
', ' '], '', $html));
    }

    public function test_a_manager_pauses_packaging_booking_goes_on_and_the_packer_gets_the_orders_on_resume(): void
    {
        $before = $this->booked('01712345601', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $this->travel(1)->minutes();
        $this->actingAs($this->desk)->post(route('packaging.pause'))->assertSessionHas('success');
        $this->travel(1)->minutes();
        $during = $this->booked('01712345602', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $this->assertSame('ready_for_packaging', $this->key($during)); // booked as usual

        // The packer sees only what came before the pause, and nothing about a pause; the manager sees it all.
        $this->actingAs($this->packer)->get('/packaging')->assertOk()->assertSee($before->order_no)->assertDontSee($during->order_no)->assertDontSee('Resume packaging')->assertDontSee('orders waiting'); // (the manager's flash message rides this test's shared session)
        $this->actingAs($this->desk)->get('/packaging')->assertSee('Packaging paused')->assertSee('1 order waiting')->assertSee($during->order_no);
        $this->actingAs($this->packer)->post(route('packaging.pause'))->assertForbidden();
        // Nor by ID, the A4 sheet, the shop pick list or the shop Telegram digest.
        $this->getJson('/packaging/orders/'.$during->id)->assertNotFound();
        $this->getJson('/packaging/orders/'.$before->id)->assertOk();
        $this->get(route('packaging.sheet'))->assertSee($before->order_no)->assertDontSee($during->order_no);
        $this->actingAs($this->desk)->post('/packaging/release')->assertRedirect();
        $this->assertNull($during->fresh()->batch_id);
        $this->assertNotNull($before->fresh()->batch_id);
        TelegramService::$sent = [];
        Artisan::call('telegram:shop-summary');
        $this->assertStringContainsString('Still in the shop: 1', TelegramService::$sent[0]['text']);

        // Resume: it reaches the packer now, and the packing clock starts now.
        $this->travel(30)->minutes();
        $this->actingAs($this->desk)->post(route('packaging.pause'))->assertSessionHas('success', 'Packaging resumed: 1 orders sent to the packers.');
        $this->assertTrue($during->fresh()->packaging_sent_at->gte(now()->subSecond()));
        $this->actingAs($this->packer)->get('/packaging?show=all')->assertSee($during->order_no); // To pack
    }

    public function test_labels_print_with_an_a4_sheet_the_scan_marks_the_label_on_and_an_edit_tells_the_packer_what_to_do(): void
    {
        $a = $this->booked('01712345611', [['variant_id' => $this->dates->id, 'qty' => 2]]);
        $b = $this->booked('01712345612', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $labelA = $this->label($a);

        // One print: the stickers, and the A4 sheet of the same orders with the same label IDs and big item lines.
        $page = $this->actingAs($this->packer)->get(route('packaging.labels'))->assertOk()->assertDontSee('Packing sheet (A4)'); // A4 is off until the shop has an A4 printer (the sheet page stays)
        $run = DB::table('shipment_labels')->where('barcode', $labelA)->value('print_run');
        $this->assertNotNull($run);
        $this->get(route('packaging.sheet', ['run' => $run]))->assertOk()->assertSeeInOrder([$labelA, 'Dates', $this->label($b)])->assertSee('Label on')
            ->assertDontSee($b->fresh()->ship_phone); // no customer phone on the sheet: the shop goes by the order no

        // A scan only finds the order: the label counts as on the box when Label on is ticked (Today sheet).
        $this->postJson('/packaging/scan', ['code' => $labelA])->assertJson(['ok' => true]);
        $this->assertNull(DB::table('shipment_labels')->where('barcode', $labelA)->value('applied_at'));

        // Edited now (no manager needed): the packers hear it at once with the old and new label; the old one names the new one.
        $type = DB::table('notification_types')->where('system_key', 'order_needs_repack')->value('id');
        DB::table('notification_rules')->insert(['type_id' => $type, 'target' => 'user', 'user_id' => $this->packer->id, 'channel_in_app' => true, 'channel_telegram' => false, 'channel_sms' => false, 'is_active' => true]);
        app(OrderEditor::class)->request($a->fresh(), ['items' => [['variant_id' => $this->dates->id, 'qty' => 3]]],
            DB::table('status_reasons')->where('reason_type', 'amendment')->where('system_key', 'customer_request')->value('id'), $this->desk, $a->fresh()->lock_version);
        $newLabel = $this->label($a);
        $this->assertNotSame($labelA, $newLabel);
        $this->assertDatabaseHas('app_notifications', ['user_id' => $this->packer->id, 'type_id' => $type, 'title' => $a->order_no.' edited after packaging: repack']); // items changed and the label is already on the box
        $this->postJson('/packaging/scan', ['code' => $labelA])->assertJson(['ok' => false])->assertJsonFragment(['message' => "Old label {$labelA}: use the new label {$newLabel}. Order edited (version 2)"]);
        $this->get(route('packaging.sheet', ['run' => $run]))->assertSee('CHANGED: use the new label '.$newLabel);
    }

    public function test_one_or_several_picked_orders_print_again_and_the_others_are_left_alone(): void
    {
        $a = $this->booked('01712345631', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $b = $this->booked('01712345632', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $c = $this->booked('01712345633', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $this->actingAs($this->desk)->get(route('packaging.index'))->assertOk()->assertSee('Print selected');
        $this->actingAs($this->packer);

        // One order: only its label, and it can be printed again.
        $this->get(route('packaging.labels', ['orders' => $b->id]))->assertOk()->assertSee($this->label($b))->assertDontSee($this->label($a));
        $first = DB::table('shipment_labels')->where('order_id', $b->id)->value('print_run');
        $this->assertNull(DB::table('shipment_labels')->where('order_id', $a->id)->value('printed_at'));

        // Several, in the picked order; the reprint joins the new run so its A4 sheet lists them all.
        $this->travel(2)->seconds();
        $this->get(route('packaging.labels', ['orders' => $c->id.','.$b->id]))->assertOk()->assertSeeInOrder([$this->label($c), $this->label($b)]);
        $run = DB::table('shipment_labels')->where('order_id', $c->id)->value('print_run');
        $this->assertNotSame($first, $run);
        $this->get(route('packaging.sheet', ['run' => $run]))->assertSee($this->label($b))->assertSee($this->label($c))->assertDontSee($this->label($a));

        // A picked order that is not in the packaging queue prints nothing.
        $this->get(route('packaging.labels', ['orders' => '999999']))->assertRedirect(route('packaging.index'));
    }

    public function test_release_posts_one_pick_list_sorted_by_shelf_without_customer_details(): void
    {
        $this->booked('01712345678', [['variant_id' => $this->dates->id, 'qty' => 2], ['variant_id' => $this->nuts->id, 'qty' => 1]]);
        $this->booked('01812345678', [['variant_id' => $this->dates->id, 'qty' => 1]]);

        $this->actingAs($this->desk)->post('/packaging/release')->assertRedirect();

        $batch = DB::table('batches')->first();
        $lines = app(BatchService::class)->pickList($batch->id);
        $this->assertSame(['A1', 'B2'], $lines->pluck('shelf_code')->all());
        $this->assertEquals(3, $lines->firstWhere('shelf_code', 'B2')->qty);

        $msg = TelegramService::$sent[0];
        $this->assertSame('-100123', $msg['chat_id']);
        $this->assertStringContainsString('[A1] Nuts', $msg['text']);
        $this->assertStringNotContainsString('01712345678', $msg['text']);
        $this->assertStringNotContainsString('Karim', $msg['text']);
    }

    public function test_a_missing_item_goes_out_of_stock_on_the_website_only_after_a_manager_says_yes(): void
    {
        Artisan::call('notifications:sync');
        $this->manager();
        $this->manager(true); // two managers are on the team before anyone says yes
        DB::table('channel_product_links')->insert(['variant_id' => $this->dates->id, 'channel' => 'woocommerce', 'external_product_id' => '77', 'created_at' => now(), 'updated_at' => now()]);
        $a = $this->booked('01811111112', [['variant_id' => $this->dates->id, 'qty' => 2], ['variant_id' => $this->nuts->id, 'qty' => 1]]);
        $b = $this->booked('01811111113', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $this->actingAs($this->packer)->post(route('packaging.next-batch'));
        $reason = DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'stock_out')->value('id');

        // The packer sees the price beside each size, and in Hold ticks which item is missing.
        $this->get('/packaging?show=ongoing')->assertSee('Which item is missing?')->assertSee(' each)');
        $this->post(route('packaging.hold', $a->id), ['reason_id' => $reason, 'variant_ids' => [$this->dates->id]])->assertSessionHasNoErrors();
        $this->post(route('packaging.hold', $b->id), ['reason_id' => $reason, 'variant_ids' => [$this->dates->id]])->assertSessionHasNoErrors();
        // Nothing on the website yet: the item is still in stock, nothing sent.
        $this->assertSame('in_stock', $this->dates->fresh()->availability_status);
        $this->assertDatabaseMissing('channel_sync_jobs', ['variant_id' => $this->dates->id]);
        // The managers are asked once for the item, one card naming both orders.
        $this->assertSame(1, DB::table('app_notifications')->where('title', 'like', 'Item not found:%')->distinct()->count('subject_id'));
        $this->actingAs($this->desk)->get(route('packaging.issues'))->assertOk()->assertSee($a->order_no.', '.$b->order_no);

        // A manager says Out of stock: one yes of two, nothing changes yet; the others are asked for the second.
        $id = DB::table('stock_issue_reports')->where('order_id', $a->id)->value('id');
        $this->actingAs($this->manager())->get(route('packaging.issues'))->assertSee('Out of stock (1st yes)');
        $this->post(route('packaging.issues.resolve', $id), ['decision' => 'out_of_stock'])->assertSessionHas('success');
        $this->assertSame('in_stock', $this->dates->fresh()->availability_status);
        $this->assertDatabaseMissing('channel_sync_jobs', ['variant_id' => $this->dates->id]);
        $this->get(route('packaging.issues'))->assertSee('Out of stock: 1 of 2 approved (Second Manager)')->assertSee('waiting for another manager')->assertDontSee('Out of stock (2nd yes)');
        $this->post(route('packaging.issues.resolve', $id), ['decision' => 'out_of_stock'])->assertSessionHas('error'); // the same person twice is not two
        $this->assertSame('in_stock', $this->dates->fresh()->availability_status);
        foreach ([$this->manager(true), $this->desk] as $asked) {
            $this->assertDatabaseHas('app_notifications', ['user_id' => $asked->id, 'title' => 'Stock out: 1 of 2 approved: '.$this->dates->product->name]);
        }
        $this->assertDatabaseMissing('app_notifications', ['user_id' => $this->packer->id, 'title' => 'Stock out: 1 of 2 approved: '.$this->dates->product->name]);

        // Another manager says the second yes: both asks answered, the item out of stock, the website told.
        $this->actingAs($this->manager(true))->get(route('packaging.issues'))->assertSee('Out of stock (2nd yes)');
        $this->post(route('packaging.issues.resolve', $id), ['decision' => 'out_of_stock'])->assertSessionHas('success');
        $this->assertSame(0, DB::table('stock_issue_reports')->where('status', 'open')->count());
        $this->assertSame('out_of_stock', $this->dates->fresh()->availability_status);
        $this->assertDatabaseHas('channel_sync_jobs', ['variant_id' => $this->dates->id, 'channel' => 'woocommerce', 'status' => 'sent']); // sent when the request ended, no schedule
        $this->actingAs($this->packer)->get('/packaging?show=hold')->assertSee('Out of stock')->assertDontSee('Waiting for manager');
    }

    public function test_a_custom_line_shows_only_its_custom_amount_to_everyone(): void
    {
        DB::table('product_variants')->where('id', $this->dates->id)->update(['name' => '1kg', 'size_qty' => 1000, 'size_unit' => 'g']);
        $a = $this->booked('01811111114', [['variant_id' => $this->dates->id, 'qty' => 1, 'custom' => 1, 'custom_qty' => 3, 'custom_unit' => 'kg', 'custom_price' => 1500]]);
        $this->actingAs($this->packer)->post(route('packaging.next-batch'));
        // The packer: the amount and its price, never the size it is cut from.
        $this->get('/packaging?show=ongoing')->assertSee('Dates · 3 kg (custom)')->assertSee('৳1,500')->assertDontSee('from 1kg')->assertDontSee('1kg');
        $reason = DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'stock_out')->value('id');
        $this->post(route('packaging.hold', $a->id), ['reason_id' => $reason, 'variant_ids' => [$this->dates->id]])->assertSessionHasNoErrors();
        $this->get('/packaging?show=hold')->assertSee('Missing')->assertSee('Dates · 3 kg (custom)')->assertDontSee('1kg');
        // Managers and moderators too (owner 2026-12-04): the custom amount only, never the size it is cut from.
        $this->actingAs($this->desk)->get('/packaging?show=hold')->assertSee('Dates · 3 kg (custom)')->assertDontSee('1kg');
        $this->get(route('packaging.issues'))->assertSee('Dates · 3 kg (custom)')->assertDontSee('1kg');
        $this->get(route('orders.show', $a))->assertSee('Dates · 3 kg (custom)')->assertDontSee('1kg');
        $this->get('/desk?order='.$a->id)->assertSee('Dates · 3 kg (custom)')->assertDontSee('from 1kg');
    }

    public function test_in_godown_or_shop_waits_on_top_of_on_hold_until_the_packer_brings_it(): void
    {
        Artisan::call('notifications:sync');
        $a = $this->booked('01811111116', [['variant_id' => $this->dates->id, 'qty' => 1], ['variant_id' => $this->nuts->id, 'qty' => 1]]);
        $b = $this->booked('01811111117', [['variant_id' => $this->nuts->id, 'qty' => 1]]);
        $this->actingAs($this->packer)->post(route('packaging.next-batch'));
        $stock = DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'stock_out')->value('id');
        $godown = DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'in_godown')->value('id');
        // B held first (stock out), A after (in the godown): A is on top all the same.
        $this->post(route('packaging.hold', $b->id), ['reason_id' => $stock, 'variant_ids' => [$this->nuts->id]])->assertSessionHasNoErrors();
        // Which item to bring: without one it is refused in words.
        $this->post(route('packaging.hold', $a->id), ['reason_id' => $godown])->assertSessionHasErrors(['variant_ids' => 'Tick the item to bring.']);
        $this->post(route('packaging.hold', $a->id), ['reason_id' => $godown, 'variant_ids' => [$this->dates->id]])->assertSessionHasNoErrors();
        $this->assertSame('hold', $this->key($a));
        // Not a stock out: nothing for the managers to decide, stock and website untouched, the order not flagged.
        $this->assertSame(0, DB::table('stock_issue_reports')->where('order_id', $a->id)->where('status', 'open')->count());
        $this->assertSame('in_stock', $this->dates->fresh()->availability_status);
        $this->assertFalse((bool) $a->fresh()->stock_issue_flag);
        $this->assertDatabaseHas('app_notifications', ['title' => $a->order_no.' held by packer Packer', 'body' => 'In godown or shop: '.DB::table('order_items')->where('order_id', $a->id)->where('variant_id', $this->dates->id)->value('name_snapshot')]);
        $this->assertStringNotContainsString($a->order_no, (string) $this->actingAs($this->desk)->get(route('packaging.issues'))->viewData('reports')->pluck('order_no')->join(','));

        $page = $this->actingAs($this->packer)->get('/packaging?show=hold')->assertSee('Bring')->assertSee('Item brought: pack now')->getContent();
        $this->assertLessThan(strpos($page, $b->order_no.' '), strpos($page, $a->order_no.' '));
        // Only an order waiting for an item from the godown goes back this way.
        $this->post(route('packaging.brought', $b->id))->assertSessionHas('error');
        $this->assertSame('hold', $this->key($b));
        // Brought: back in Ongoing, the moderator and managers told, the item no longer listed.
        $this->post(route('packaging.brought', $a->id))->assertRedirect(route('packaging.index', ['show' => 'ongoing']));
        $this->assertSame('ready_for_packaging', $this->key($a));
        $this->assertDatabaseHas('app_notifications', ['title' => $a->order_no.': item brought, back to packing']);
        $this->assertDatabaseHas('stock_issue_reports', ['order_id' => $a->id, 'status' => 'brought']);
        $this->get('/packaging?show=ongoing')->assertSee($a->order_no);
        $this->post(route('packaging.brought', $a->id))->assertSessionHas('error'); // twice: refused, said in words
    }

    /** Owner 2026-12-06: an On hold card shows the whole order; a manager (no packing rights) sends it back to packing. */
    public function test_on_hold_card_shows_the_whole_order_and_a_manager_sends_it_back_to_packing(): void
    {
        Artisan::call('notifications:sync');
        $a = $this->booked('01811111131', [['variant_id' => $this->dates->id, 'qty' => 2], ['variant_id' => $this->nuts->id, 'qty' => 1]]);
        $this->actingAs($this->packer)->post(route('packaging.next-batch'));
        $stock = DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'stock_out')->value('id');
        $this->post(route('packaging.hold', $a->id), ['reason_id' => $stock, 'variant_ids' => [$this->nuts->id]])->assertSessionHasNoErrors();
        $this->assertSame('hold', $this->key($a));

        $manager = User::factory()->create(['name' => 'Taukir']);
        $manager->roles()->attach($this->role(['orders.view', 'orders.edit', 'orders.approve', 'packaging.view'], [], 'Shop manager')->id);
        app(PermissionService::class)->bump();
        $names = DB::table('order_items')->where('order_id', $a->id)->pluck('name_snapshot');
        $page = $this->actingAs($manager)->get('/packaging?show=hold')->assertOk()
            ->assertSee(route('orders.show', $a->id))->assertSee($a->fresh()->ship_name)->assertSee('Back to packing')->assertSee('× 2', false);
        foreach ($names as $n) {
            $page->assertSee($n);
        }
        // A packer sees no manager button; only a manager may press it.
        $this->actingAs($this->packer)->get('/packaging?show=hold')->assertDontSee('Back to packing');
        $this->post(route('packaging.resume-held', $a->id))->assertForbidden();

        $this->actingAs($manager)->post(route('packaging.resume-held', $a->id))->assertSessionHas('success');
        $this->assertSame('ready_for_packaging', $this->key($a));
        $this->assertSame(0, DB::table('stock_issue_reports')->where('order_id', $a->id)->where('status', 'open')->count());
        $this->post(route('packaging.resume-held', $a->id))->assertSessionHas('error'); // twice: refused in words
    }

    public function test_stock_coming_in_sends_packer_held_orders_back_to_packing_and_tells_packers_and_moderators(): void
    {
        Artisan::call('notifications:sync');
        $a = $this->booked('01811111118', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $b = $this->booked('01811111119', [['variant_id' => $this->dates->id, 'qty' => 1], ['variant_id' => $this->nuts->id, 'qty' => 1]]);
        $c = $this->booked('01811111120', [['variant_id' => $this->nuts->id, 'qty' => 1]]);
        $this->actingAs($this->packer)->post(route('packaging.next-batch'));
        $stock = DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'stock_out')->value('id');
        foreach ([$a, $b] as $o) {
            $this->post(route('packaging.hold', $o->id), ['reason_id' => $stock, 'variant_ids' => [$this->dates->id]])->assertSessionHasNoErrors();
        }
        $this->post(route('packaging.hold', $c->id), ['reason_id' => $stock, 'variant_ids' => [$this->nuts->id]])->assertSessionHasNoErrors();
        $label = DB::table('shipment_labels')->where('order_id', $a->id)->whereNull('voided_at')->value('barcode');

        // The manager marks dates out of stock, nuts too; then dates come back in.
        $products = app(ProductService::class);
        $products->setAvailability([$this->dates->id, $this->nuts->id], 'out_of_stock', $this->desk->id);
        $products->setAvailability([$this->dates->id], 'in_stock', $this->desk->id);
        // A: only dates, back to packing with its label and booking. B: nuts still out, stays on hold. C: nuts, stays.
        $this->assertSame(['ready_for_packaging', 'hold', 'hold'], [$this->key($a), $this->key($b), $this->key($c)]);
        $this->assertSame($label, DB::table('shipment_labels')->where('order_id', $a->id)->whereNull('voided_at')->value('barcode'));
        $this->assertFalse((bool) $a->fresh()->stock_issue_flag);
        foreach ([$this->packer->id, $a->moderator_id] as $id) {
            $this->assertDatabaseHas('app_notifications', ['user_id' => $id, 'title' => $a->order_no.': stock arrived, back to packing']);
        }
        $this->actingAs($this->packer)->get('/packaging?show=ongoing')->assertSee($a->order_no);

        // The manager's "In stock" on the packer's report does the same: nuts were there all along.
        $products->setAvailability([$this->nuts->id], 'in_stock', $this->desk->id); // B and C now free by stock as well
        $this->assertSame(['ready_for_packaging', 'ready_for_packaging'], [$this->key($b), $this->key($c)]);
    }

    public function test_the_managers_in_stock_answer_sends_the_held_order_back_to_packing(): void
    {
        $a = $this->booked('01811111121', [['variant_id' => $this->nuts->id, 'qty' => 1]]);
        $this->actingAs($this->packer)->post(route('packaging.next-batch'));
        $stock = DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'stock_out')->value('id');
        $this->post(route('packaging.hold', $a->id), ['reason_id' => $stock, 'variant_ids' => [$this->nuts->id]])->assertSessionHasNoErrors();
        $this->actingAs($this->desk)->get(route('packaging.issues'))->assertSee('In stock')->assertDontSee('dismiss)');
        $id = DB::table('stock_issue_reports')->where('order_id', $a->id)->value('id');
        $this->post(route('packaging.issues.resolve', $id), ['decision' => 'dismiss'])->assertSessionHasNoErrors();
        $this->assertSame('ready_for_packaging', $this->key($a));
        $this->assertSame('in_stock', $this->nuts->fresh()->availability_status);
    }

    public function test_on_hold_says_for_how_long_and_turns_red_after_three_days(): void
    {
        $a = $this->booked('01811111122', [['variant_id' => $this->nuts->id, 'qty' => 1]]);
        $this->actingAs($this->packer)->post(route('packaging.next-batch'));
        $damaged = DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'item_damaged')->value('id');
        // Damaged or wrong item: which one is asked too (owner 2026-12-06), and On hold names it; no ask to the managers.
        $this->post(route('packaging.hold', $a->id), ['reason_id' => $damaged])->assertSessionHasErrors(['variant_ids' => 'Tick the item that is damaged or wrong.']);
        $this->post(route('packaging.hold', $a->id), ['reason_id' => $damaged, 'variant_ids' => [$this->nuts->id]])->assertSessionHasNoErrors();
        $this->assertSame(['damaged'], DB::table('stock_issue_reports')->where('order_id', $a->id)->pluck('status')->all());
        $this->assertFalse((bool) $a->fresh()->stock_issue_flag);
        $this->get('/packaging?show=hold')->assertSee('Damaged or wrong:');
        $event = DB::table('order_events')->where('order_id', $a->id)->where('to_status_id', OrderStatus::idFor('hold'))->value('id');
        $at = fn ($t) => DB::table('order_events')->where('id', $event)->update(['created_at' => $t]);
        $at(now()->subHours(5));
        $this->get('/packaging?show=hold')->assertSee('On hold 5 h')->assertDontSee('bg-red-600 text-white">On hold', false);
        $at(now()->subDays(3)->addHour());
        $this->get('/packaging?show=hold')->assertSee('On hold 2 days')->assertDontSee('bg-red-600 text-white">On hold', false);
        $at(now()->subDays(3)->subHour());
        $this->get('/packaging?show=hold')->assertSee('bg-red-600 text-white">On hold 3 days', false)->assertSee('border-2 border-red-500 bg-red-100', false);
    }

    public function test_a_packer_holds_only_the_order_in_their_hands(): void
    {
        $order = $this->booked('01712345641', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $reason = DB::table('status_reasons')->where('reason_type', 'hold')->whereNotIn('system_key', ['item_not_found', 'stock_out', 'in_godown', 'item_damaged'])->value('id');
        // Another packer is on it: not theirs to hold (one nobody took, any packer may hold: the packer page needs no scan).
        $other = User::factory()->create();
        $other->roles()->attach(DB::table('roles')->where('system_key', 'packaging')->value('id'));
        DB::table('orders')->where('id', $order->id)->update(['packer_id' => $other->id]);
        $this->actingAs($this->packer)->post("/packaging/orders/{$order->id}/hold", ['reason_id' => $reason])->assertSessionHasErrors('order');
        DB::table('orders')->where('id', $order->id)->update(['packer_id' => null]);
        $this->assertSame('ready_for_packaging', $this->key($order->fresh()));

        $confirmed = app(OrderService::class)->create(['channel' => 'messenger', 'phone' => '01712345642', 'name' => 'Karim', 'address_line' => 'Road 1', 'items' => [['variant_id' => $this->dates->id, 'qty' => 1]]], $this->desk);
        $this->post("/packaging/orders/{$confirmed->id}/hold", ['reason_id' => $reason])->assertSessionHasErrors('order'); // not in packaging at all

        $this->postJson('/packaging/scan', ['code' => $this->label($order)])->assertJson(['ok' => true]);
        $this->post("/packaging/orders/{$order->id}/hold", ['reason_id' => $reason])->assertSessionHas('success');
        $this->assertSame('hold', $this->key($order->fresh()));
    }

    public function test_scan_to_pack_then_edit_marks_red_and_repack_with_new_label_clears_it(): void
    {
        $order = $this->booked('01712345678', [['variant_id' => $this->dates->id, 'qty' => 2]]);
        $this->actingAs($this->packer);

        // Scan = mine, with a checklist. Not packed until every item is ticked.
        $this->postJson('/packaging/scan', ['code' => $this->label($order)])->assertJson(['ok' => true, 'level' => 'ok'])->assertJsonPath('checklist.order_no', $order->order_no);
        $this->assertSame('ready_for_packaging', $this->key($order));
        $this->assertSame($this->packer->id, $order->fresh()->packer_id);
        $this->postJson("/packaging/orders/{$order->id}/pack", ['items' => []])->assertStatus(422);
        $this->packIt($order);
        $this->assertSame('packed', $this->key($order));
        $this->assertNotNull($order->fresh()->packed_at);
        $this->postJson('/packaging/scan', ['code' => $this->label($order)])->assertJson(['ok' => false, 'result' => 'duplicate']);

        // Content edit after packaging (manager approves since status needs approval).
        app(OrderEditor::class)->request($order->fresh(), ['items' => [['variant_id' => $this->dates->id, 'qty' => 3]]],
            DB::table('status_reasons')->where('reason_type', 'amendment')->where('system_key', 'customer_request')->value('id'), $this->desk, $order->fresh()->lock_version);
        $this->assertSame('repack', $order->fresh()->packMark());
        // The red banner stays on top of the packaging page until the box is repacked.
        $this->get('/packaging')->assertSee('Changed after packing: open the box and pack it again')->assertSee('Repack done'); // the packer's simple page: Repack done (its yes says the new label is on, so printed)

        $old = $order->order_no.'-1';
        // The edit itself issued the new label (unprinted), so the packer can print it without asking anyone.
        $this->assertDatabaseHas('shipment_labels', ['barcode' => $order->order_no.'-2', 'voided_at' => null, 'printed_at' => null]);
        $this->postJson('/packaging/scan', ['code' => $old])->assertJson(['ok' => false])->assertJsonFragment(['result' => 'blocked']); // voided now
        $this->get(route('packaging.labels', ['orders' => $order->id]))->assertOk()->assertSee($order->order_no.'-2');
        $this->assertNotNull(DB::table('shipment_labels')->where('barcode', $order->order_no.'-2')->value('printed_at'));
        $this->postJson('/packaging/scan', ['code' => $order->order_no.'-2'])->assertJson(['ok' => true, 'level' => 'edited'])->assertJsonPath('checklist.repack', true);
        $this->assertSame('repack', $order->fresh()->packMark()); // still red until the items are ticked again
        $this->packIt($order, $order->order_no.'-2');
        $this->assertSame('edited', $order->fresh()->packMark());
    }

    public function test_a_note_for_the_packer_reaches_the_packing_list_and_sheet_and_the_list_follows_changes(): void
    {
        $order = $this->booked('01712345678', [['variant_id' => $this->dates->id, 'qty' => 2]]);
        $this->actingAs($this->desk)->post("/orders/{$order->id}/notes", ['type' => 'manual', 'body' => 'Customer was rude'])->assertSessionHas('success');
        $this->post("/orders/{$order->id}/notes", ['type' => 'packing', 'body' => 'Two separate packets'])->assertSessionHas('success');
        $this->assertSame('Two separate packets', $order->fresh()->packer_note);
        $this->assertDatabaseHas('order_notes', ['order_id' => $order->id, 'note_type' => 'packing']);

        $this->actingAs($this->packer);
        $this->getJson("/packaging/orders/{$order->id}")->assertJsonPath('packer_note', 'Two separate packets');
        $this->postJson('/packaging/scan', ['code' => $this->label($order)])->assertJsonPath('checklist.packer_note', 'Two separate packets');
        $this->get('/packaging/sheet')->assertSee('For packer: Two separate packets')->assertDontSee('Customer was rude');

        // The page's pulse changes when the list does.
        $before = $this->getJson('/packaging/pulse')->assertOk()->json('sig');
        $this->packIt($order);
        $this->assertNotSame($before, $this->getJson('/packaging/pulse')->json('sig'));
    }

    public function test_a_cod_change_after_booking_blocks_handover_until_someone_confirms_it_was_updated_by_hand(): void
    {
        $order = $this->booked('01712345678', [['variant_id' => $this->dates->id, 'qty' => 2]]);
        $this->actingAs($this->packer);
        $this->packIt($order);
        $reason = DB::table('status_reasons')->where('reason_type', 'amendment')->where('system_key', 'customer_request')->value('id');

        // More items: the cash to collect goes up after the courier was booked.
        app(OrderEditor::class)->request($order->fresh(), ['items' => [['variant_id' => $this->dates->id, 'qty' => 3]]], $reason, $this->desk, $order->fresh()->lock_version);
        $this->assertNotNull(app(OrderService::class)->pendingCodUpdate($order->fresh()));
        $this->assertDatabaseHas('app_notifications', ['title' => 'Update the COD of '.$order->order_no.' at the courier']);
        $this->packIt($order->fresh(), $this->label($order->fresh())); // repacked with the new label

        $this->post('/handover', ['rider_name' => ''])->assertSessionHasErrors('rider_name'); // a handover names its rider
        $this->post('/handover', ['rider_name' => 'Rafiq']);
        $session = DB::table('handover_sessions')->value('id');
        $this->postJson("/handover/{$session}/scan", ['code' => $this->label($order->fresh())])
            ->assertJson(['ok' => false, 'result' => 'blocked', 'level' => 'cod'])->assertJsonFragment(['message' => 'COD changed to ৳1,800 but not updated at the courier yet. Keep the parcel; ask the moderator or admin to update it, then scan again.']);

        // The stop is in the order's history: when, where, why, who packed it. Scanned again: counted, not repeated; one notice.
        $this->postJson("/handover/{$session}/scan", ['code' => $this->label($order->fresh())]);
        $stops = DB::table('order_notes')->where('order_id', $order->id)->where('note_type', 'scan')->get();
        $this->assertCount(1, $stops);
        $this->assertSame($this->packer->id, (int) $stops[0]->user_id);
        $this->assertStringStartsWith('Stopped at handover: COD changed to ৳1,800', $stops[0]->body);
        $this->assertStringContainsString('Handover of '.SalesReport::shopDay()->format('d M').', rider Rafiq', $stops[0]->body);
        $this->assertStringContainsString('Packed by '.$this->packer->name.' at ', $stops[0]->body);
        $this->assertStringEndsWith('Scanned 2 times', $stops[0]->body);
        $this->assertSame(1, DB::table('app_notifications')->where('title', $order->order_no.' stopped at handover')->distinct()->count('title'));
        $this->actingAs($this->desk)->get("/orders/{$order->id}")->assertSee('Stopped at handover');
        $this->actingAs($this->packer);

        // The packer cannot confirm it (no button, and the server refuses).
        $this->actingAs($this->packer)->post("/orders/{$order->id}/cod-updated")->assertForbidden();
        $this->assertNotNull(app(OrderService::class)->pendingCodUpdate($order->fresh()));

        // Someone changed it in the courier panel and says so: the parcel can go.
        $this->actingAs($this->desk)->get("/orders/{$order->id}")->assertSee('Update the COD at');
        $this->post("/orders/{$order->id}/cod-updated")->assertSessionHas('success');
        $this->assertNull(app(OrderService::class)->pendingCodUpdate($order->fresh()));
        $this->assertDatabaseHas('order_notes', ['order_id' => $order->id, 'note_type' => 'courier', 'user_id' => $this->desk->id]);
        $this->actingAs($this->packer)->postJson("/handover/{$session}/scan", ['code' => $this->label($order->fresh())])->assertJson(['ok' => true]);
    }

    public function test_handover_catches_duplicates_lists_missing_and_writes_the_manifest(): void
    {
        $a = $this->booked('01712345678', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $b = $this->booked('01812345678', [['variant_id' => $this->nuts->id, 'qty' => 1]]);
        $this->actingAs($this->packer);
        $this->packIt($a);
        $this->packIt($b);

        $this->post('/handover', ['rider_name' => 'Rafiq', 'rider_phone' => '01911111111']);
        $session = DB::table('handover_sessions')->value('id');

        $this->postJson("/handover/{$session}/scan", ['code' => $this->label($a)])->assertJson(['ok' => true]);
        $this->postJson("/handover/{$session}/scan", ['code' => $this->label($a)])->assertJson(['ok' => false, 'result' => 'duplicate']);
        $this->postJson("/handover/{$session}/scan", ['code' => 'NOPE-1'])->assertJson(['ok' => false, 'result' => 'unknown']);
        $this->assertSame('handed_over', $this->key($a));

        $this->actingAs($this->desk)->post("/handover/{$session}/close")->assertRedirect("/handover/{$session}"); // everyone: the finished page (slip, A4 = the pickup sheet)
        $this->get("/handover/{$session}")->assertOk()->assertSee('Slip PDF')->assertSee(route('handover.manifest', $session), false);
        $this->get("/handover/{$session}/manifest")->assertOk()->assertSee($a->order_no)->assertSee('NOT handed over')->assertSee($b->order_no)->assertSee('Pickup sheet')->assertSee(route('handover.excel', $session), false)->assertSee('Received by rider')->assertDontSee('window.print(), 300');
        $this->get("/handover/{$session}/manifest?print=1")->assertSee('Print / PDF')->assertSee('window.print(), 300', false)
            ->assertDontSee('window.close()', false)->assertDontSee('as=pdf', false); // Back, not Close; one Print / PDF button
        $this->assertSame(3, DB::table('scan_logs')->where('handover_session_id', $session)->count());

        // Any time later, from the list: the handed parcels only, same columns as the orders export; contact masked for packers.
        $this->get('/handover?show=earlier')->assertOk()->assertSee(route('handover.print', $session))->assertSee(route('handover.excel', $session))->assertSee('COD <b>', false); // a manager: Print, Excel, totals
        $print = $this->actingAs($this->packer)->get("/handover/{$session}/print")->assertOk()->assertSee('Rider: Rafiq 01911111111')->assertSee($a->order_no)->assertDontSee($b->order_no)->assertSee('Orders: <b>1</b>', false);
        $print->assertDontSee('01712345678');
        $excel = $this->get("/handover/{$session}/excel")->assertOk();
        $zip = new \ZipArchive;
        $zip->open($excel->baseResponse->getFile()->getPathname());
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $this->assertStringContainsString($a->order_no, $sheet);
        $this->assertStringNotContainsString($b->order_no, $sheet);
    }

    public function test_helpers_are_set_with_the_packers_and_the_packers_report_counts_per_head(): void
    {
        // The day's packer and two helpers (names only, no login).
        $this->actingAs($this->desk)->post('/packaging/shift', ['user_ids' => [$this->packer->id], 'helpers' => [$this->packer->id => 'Karim, Sohel, Karim']])->assertSessionHas('success');
        $this->assertDatabaseHas('packer_shifts', ['user_id' => $this->packer->id, 'helpers' => 'Karim, Sohel', 'helper_count' => 2]);
        $this->get('/packaging')->assertSee('Packer + Karim, Sohel');

        $this->actingAs($this->packer);
        foreach (['01712345678', '01812345678', '01912345678'] as $phone) {
            $this->packIt($this->booked($phone, [['variant_id' => $this->dates->id, 'qty' => 1]]));
        }
        $this->postJson('/packaging/scan', ['code' => 'NOPE-1']); // a scan error

        // 3 packed by 1 packer + 2 helpers on 1 day = 1 per head.
        $this->actingAs($this->desk)->get('/packers-report')->assertOk()
            ->assertSeeInOrder(['Packer', '3', '1', '2', '3', '1'])->assertSeeInOrder(['Scan errors', 'Packer']);
        // Worked: time on each box (a box left open counts at most 30 minutes).
        $ids = DB::table('orders')->where('packer_id', $this->packer->id)->orderBy('id')->pluck('id');
        DB::table('orders')->where('id', $ids[0])->update(['packaging_started_at' => now()->subMinutes(10), 'packed_at' => now()]);
        DB::table('orders')->where('id', $ids[1])->update(['packaging_started_at' => now()->subHours(5), 'packed_at' => now()->subHours(3)]);
        $this->get('/packers-report')->assertSeeInOrder(['Packer', '3', '40 min']);
        $this->actingAs($this->packer)->get('/packers-report')->assertForbidden();
    }

    public function test_a_packers_handover_is_ready_and_given_rider_first_typed_digits_and_a_slip_at_the_end(): void
    {
        $a = $this->booked('01712345678', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $b = $this->booked('01812345678', [['variant_id' => $this->nuts->id, 'qty' => 1]]);
        $this->actingAs($this->packer);
        $this->packIt($a);
        $this->packIt($b);

        $this->get('/handover')->assertOk()->assertSee('Which rider?')->assertSee($a->order_no)->assertDontSee('Recent handovers');
        $this->post('/handover', ['rider_name' => 'Rafiq', 'rider_phone' => '01911111111'])->assertRedirectContains('scan=1');
        $session = DB::table('handover_sessions')->value('id');
        $this->get('/handover')->assertRedirect("/handover/{$session}"); // open: straight back into it
        $this->get("/handover/{$session}")->assertOk()->assertSee('Rafiq')->assertSee('Finish')->assertDontSee('Manual');

        // A torn barcode: the order no's last digits.
        $this->postJson("/handover/{$session}/scan", ['code' => substr($a->order_no, -4), 'via' => 'typed'])->assertJson(['ok' => true]);
        $this->assertStringContainsString('To rider Rafiq 01911111111', DB::table('order_notes')->where('order_id', $a->id)->where('note_type', 'status')->orderByDesc('id')->value('body'));
        // Ticking by hand is for a manager.
        $this->post("/handover/{$session}/manual", ['order_ids' => [$b->id]])->assertForbidden();

        $this->post("/handover/{$session}/close")->assertRedirect("/handover/{$session}");
        $this->get("/handover/{$session}")->assertOk()->assertSee('Slip PDF')->assertSee('A4 print')->assertSee('stays for the next pickup');
        $this->get('/handover')->assertOk()->assertSee("Today's handovers")->assertSee('Rafiq')->assertSee('1 parcel');
        // Earlier days: the packer sees them too, newest first.
        DB::table('handover_sessions')->where('id', $session)->update(['closed_at' => now()->subDays(2)]);
        $this->get('/handover?show=earlier')->assertOk()->assertSee('Earlier handovers')->assertSee('Rafiq')->assertSee(route('handover.show', $session), false);
        $this->get('/handover?show=earlier&day='.today()->subDays(5)->toDateString())->assertOk()->assertSee('No handover on this day.');
    }

    public function test_an_open_handover_from_an_earlier_day_is_finished_before_a_new_one_and_the_rider_changes_until_a_parcel_is_given(): void
    {
        $a = $this->booked('01712345678', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $this->actingAs($this->packer);
        $this->packIt($a);
        $old = DB::table('handover_sessions')->insertGetId(['courier' => 'steadfast', 'pickup_date' => today()->subDays(3), 'rider_name' => 'Ashraf',
            'started_by' => $this->packer->id, 'started_at' => now()->subDays(3)]);

        // Not walked into: shown, and finished first.
        $this->get('/handover')->assertOk()->assertSee('Not finished:')->assertSee('Ashraf')->assertSee('Close, nothing given');
        $this->post('/handover', ['rider_name' => 'Rafiq'])->assertRedirect('/handover')->assertSessionHas('error');
        $this->assertSame(1, DB::table('handover_sessions')->count());
        $this->post("/handover/{$old}/close")->assertRedirect('/handover'); // nothing given: no slip, straight to a new one
        $this->get('/handover')->assertOk()->assertDontSee('Not finished:');

        // The wrong rider: changed while nothing is given, not after.
        $this->post('/handover', ['rider_name' => 'Rafiq']);
        $session = DB::table('handover_sessions')->whereNull('closed_at')->value('id');
        $this->post("/handover/{$session}/rider", ['rider_name' => 'Karim', 'rider_phone' => '01911111111'])->assertRedirect("/handover/{$session}");
        $this->assertSame('Karim', DB::table('handover_sessions')->where('id', $session)->value('rider_name'));
        $this->postJson("/handover/{$session}/scan", ['code' => $this->label($a->fresh())])->assertJson(['ok' => true]);
        $this->post("/handover/{$session}/rider", ['rider_name' => 'Rafiq'])->assertStatus(422);
    }

    public function test_packer_search_opens_the_orders_tab_and_a_finished_handover_lists_given_and_stays(): void
    {
        $a = $this->booked('01712345678', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $b = $this->booked('01812345678', [['variant_id' => $this->nuts->id, 'qty' => 1]]);
        $this->actingAs($this->packer);
        $this->get('/packaging?q='.substr($a->order_no, -4))->assertOk()->assertSee('Showing:')->assertSee($a->order_no)->assertDontSee($b->order_no);
        $this->packIt($a);
        $this->packIt($b);

        $this->post('/handover', ['rider_name' => 'Rafiq']);
        $session = DB::table('handover_sessions')->value('id');
        $this->postJson("/handover/{$session}/scan", ['code' => $this->label($a->fresh())])->assertJson(['ok' => true]);
        $this->post("/handover/{$session}/close");
        $this->assertSame([$b->id], json_decode(DB::table('handover_sessions')->where('id', $session)->value('left_order_ids'), true));
        $this->get("/handover/{$session}")->assertOk()->assertSee('Stays')->assertSee($b->order_no);

        // The night alert names the open handover.
        $this->post('/handover', ['rider_name' => 'Karim']);
        $this->artisan('handover:left-open')->expectsOutput('1 open handover(s).')->assertSuccessful();
    }

    public function test_ticked_orders_print_as_one_batch_out_of_turn_on_the_print_station(): void
    {
        $a = $this->booked('01712345678', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $b = $this->booked('01812345678', [['variant_id' => $this->nuts->id, 'qty' => 1]]);
        $keeper = User::factory()->create(['name' => 'Shop head']);
        $keeper->roles()->attach($this->role(['packaging.view', 'packaging.create'], [], 'Shop head')->id);
        $this->actingAs($keeper)->get('/packaging?show=all')->assertOk()->assertSee('Select all')->assertSee('Print selected');
        $this->get('/packaging/print-station?orders='.$b->id)->assertOk()->assertSee($b->order_no)->assertSee('Selected on the packer page');
        $r = $this->postJson(route('packaging.station-batch'), ['orders' => [$b->id]])->assertOk()->assertJson(['ok' => true]);
        $this->assertCount(1, $r->json('stickers'));
        $this->assertNotNull($b->fresh()->batch_id);
        $this->assertNull($a->fresh()->batch_id); // only the ticked one, though the other waited longer
        $this->assertMatchesRegularExpression('/^B\d{6}-\d{2}$/', DB::table('batches')->value('batch_no'));
    }

    public function test_handover_by_hand_runs_the_same_checks_and_is_marked_manual(): void
    {
        $good = $this->booked('01712345678', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $edited = $this->booked('01812345678', [['variant_id' => $this->nuts->id, 'qty' => 1]]);
        $this->actingAs($this->packer);
        $this->packIt($good);
        $this->packIt($edited);
        // Edited after packaging: must be repacked, so it cannot leave, by scan or by hand.
        app(OrderEditor::class)->request($edited->fresh(), ['items' => [['variant_id' => $this->nuts->id, 'qty' => 2]]],
            DB::table('status_reasons')->where('reason_type', 'amendment')->where('system_key', 'customer_request')->value('id'), $this->desk, $edited->fresh()->lock_version);

        $this->actingAs($this->desk)->post('/handover', ['rider_name' => 'Rafiq']); // by hand is for a manager
        $session = DB::table('handover_sessions')->value('id');
        $this->get("/handover/{$session}")->assertOk()->assertSee('Hand over by hand')->assertSee($good->order_no)->assertSee('Finish handover?'); // a manager: by hand, English

        $this->post("/handover/{$session}/manual", ['order_ids' => [$good->id, $edited->id]])->assertSessionHas('success');

        $this->assertSame('handed_over', $this->key($good));
        $this->assertDatabaseHas('scan_logs', ['handover_session_id' => $session, 'order_id' => $good->id, 'result' => 'ok', 'manual' => true]);
        $this->assertNotSame('handed_over', $this->key($edited));
        $this->assertStringContainsString($edited->order_no, session('refused')[0]);
        $this->get("/handover/{$session}/manifest")->assertOk()->assertSee('ticked by hand');
    }

    public function test_cancelled_or_held_order_is_refused_at_packaging(): void
    {
        $order = $this->booked('01712345678', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $code = $this->label($order);
        app(OrderStateMachine::class)->transition($order, 'cancelled', $this->desk, 'user',
            DB::table('status_reasons')->where('reason_type', 'cancel')->where('system_key', 'customer_cancelled')->value('id'));

        $this->actingAs($this->packer)->postJson('/packaging/scan', ['code' => $code])
            ->assertJson(['ok' => false, 'level' => 'red']);
        $this->assertSame('cancelled', $this->key($order));
    }

    public function test_a_parcel_cancelled_after_booking_is_deleted_at_the_courier_by_hand_and_confirmed(): void
    {
        $order = $this->booked('01712345678', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        app(OrderStateMachine::class)->transition($order, 'cancelled', $this->desk, 'user',
            DB::table('status_reasons')->where('reason_type', 'cancel')->where('system_key', 'customer_cancelled')->value('id'));
        $service = app(OrderService::class);

        // The label no longer scans, people are told, and the order says what to do.
        $this->assertNull(DB::table('shipment_labels')->where('order_id', $order->id)->whereNull('voided_at')->value('id'));
        $this->assertDatabaseHas('app_notifications', ['title' => 'Delete '.$order->order_no.' at the courier']);
        $this->assertNotNull($service->pendingCourierCancel($order->fresh()));
        $this->actingAs($this->desk)->get("/orders/{$order->id}")->assertSee('Delete this parcel at');

        // A packer cannot confirm; a manager can, and it is recorded.
        $this->actingAs($this->packer)->post("/orders/{$order->id}/courier-cancelled")->assertForbidden();
        $this->actingAs($this->desk)->post("/orders/{$order->id}/courier-cancelled")->assertSessionHas('success');
        $this->assertNull($service->pendingCourierCancel($order->fresh()));
        $this->assertDatabaseHas('order_notes', ['order_id' => $order->id, 'note_type' => 'courier', 'user_id' => $this->desk->id]);
    }

    public function test_packer_reports_missing_item_admin_marks_out_of_stock_and_orders_hold(): void
    {
        $order = $this->booked('01712345678', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $this->actingAs($this->desk)->post('/packaging/release');
        $batch = DB::table('batches')->value('id');

        $this->actingAs($this->packer)->post('/packaging/report', ['variant_id' => $this->dates->id, 'batch_id' => $batch])->assertSessionHas('success');
        $this->assertTrue((bool) $order->fresh()->stock_issue_flag);
        $this->postJson('/packaging/scan', ['code' => $this->label($order)])->assertJson(['ok' => false]);
        $this->assertSame('ready_for_packaging', $this->key($order)); // packer cannot change availability

        $report = DB::table('stock_issue_reports')->value('id');
        $this->actingAs($this->packer)->post("/packaging/issues/{$report}", ['decision' => 'out_of_stock'])->assertForbidden();
        $this->actingAs($this->desk)->post("/packaging/issues/{$report}", ['decision' => 'out_of_stock'])->assertSessionHas('success'); // the owner alone

        $this->assertSame('out_of_stock', $this->dates->fresh()->availability_status);
        $this->assertSame('hold', $this->key($order));
        $this->assertFalse((bool) $order->fresh()->stock_issue_flag);
    }

    public function test_back_in_stock_releases_pre_order_holds_first_come_first_served(): void
    {
        $this->dates->update(['availability_status' => 'backorder']);
        $order = app(OrderService::class)->create(['channel' => 'messenger', 'phone' => '01712345678', 'name' => 'K', 'address_line' => 'R',
            'items' => [['variant_id' => $this->dates->id, 'qty' => 1]]], $this->desk);
        $sm = app(OrderStateMachine::class);
        $sm->transition($order, 'record_verified', null, 'rule');
        $sm->transition($order, 'confirmed', $this->desk); // -> hold (stock arriving)
        $this->assertSame('hold', $this->key($order));

        // A pre-order item with orders waiting is not one tap In stock (owner 2026-12-20): Stock arrived asks how much came.
        $this->actingAs($this->desk)->post('/products/availability', ['ids' => [$this->dates->id], 'status' => 'in_stock'])->assertSessionHasErrors('status');
        $this->assertSame('hold', $this->key($order));
        $this->post('/desk/stock-arrived/'.$this->dates->product_id, ['came' => [$this->dates->id => 5], 'orders' => [$order->id], 'in_stock' => [$this->dates->id]])->assertSessionHasNoErrors();

        $this->assertSame('ready_for_packaging', $this->key($order)); // confirmed again, so the courier is booked right away
        $this->assertDatabaseHas('restock_releases', ['variant_id' => $this->dates->id]);
        $this->assertSame('in_stock', $this->dates->fresh()->availability_status); // ticked In stock
    }

    public function test_stock_out_and_back_in_tells_everyone_and_the_dashboard_lists_what_is_out(): void
    {
        $type = DB::table('notification_types')->where('system_key', 'stock_changed')->value('id');
        $second = $this->outOfStock([$this->dates->id]);
        // Everyone hears it, not the person who did it.
        $this->assertDatabaseHas('app_notifications', ['user_id' => $this->packer->id, 'type_id' => $type, 'title' => 'Out of stock: '.$this->dates->product->name]);
        $this->assertDatabaseMissing('app_notifications', ['user_id' => $second->id, 'type_id' => $type]);

        // The owner sees one tile with the count (the list is on Stock status); a packer without the right sees nothing of it.
        $this->get('/dashboard')->assertOk()->assertSee('Out of stock')->assertSee(route('products.availability'), false)->assertDontSee('Back in stock');
        $this->actingAs($this->packer)->get('/dashboard')->assertOk()->assertDontSee('Back in stock')->assertSee('To pack')->assertSee('Returns to receive');
        // The person who puts stock back (Ridoy) gets the full list with Back in stock.
        $stock = User::factory()->create(['name' => 'Stock keeper']);
        $stock->roles()->attach($this->role(['products.availability', 'packaging.view'], [], 'Stock keeper')->id);
        app(PermissionService::class)->bump();
        $this->actingAs($stock)->get('/dashboard')->assertOk()->assertSee($this->dates->product->name)->assertSee('Back in stock');

        $this->actingAs($this->desk)->post('/products/availability', ['ids' => [$this->dates->id], 'status' => 'in_stock'])->assertSessionHas('success');
        $this->assertDatabaseHas('app_notifications', ['user_id' => $this->packer->id, 'type_id' => $type, 'title' => 'Back in stock: '.$this->dates->product->name]);
        $this->actingAs($stock)->get('/dashboard')->assertSee('Nothing is out of stock.');
    }

    public function test_back_in_stock_a_website_order_nobody_called_goes_to_call_a_chat_order_to_confirmed(): void
    {
        $sm = app(OrderStateMachine::class);
        $web = app(OrderService::class)->create(['channel' => 'web', 'phone' => '01712345671', 'name' => 'W', 'address_line' => 'R',
            'items' => [['variant_id' => $this->dates->id, 'qty' => 1]]], null, 'webhook');
        $chat = app(OrderService::class)->create(['channel' => 'messenger', 'phone' => '01712345672', 'name' => 'C', 'address_line' => 'R',
            'items' => [['variant_id' => $this->dates->id, 'qty' => 1]]], $this->desk);
        $sm->transition($chat, 'record_verified', null, 'rule');
        $this->outOfStock([$this->dates->id]);
        // Not confirmed yet: not held by the system (orange flag instead); the moderator holds them for the stock.
        $this->assertSame(['new', 'record_verified'], [$this->key($web), $this->key($chat)]);
        $stockOut = (int) DB::table('status_reasons')->where('system_key', 'stock_out')->value('id');
        $sm->transition($web->fresh(), 'hold', $this->desk, 'user', $stockOut);
        $sm->transition($chat->fresh(), 'hold', $this->desk, 'user', $stockOut);

        // Order management offers what ending the hold will do: the chat order goes on, the website order is called first.
        $this->get(route('desk.index', ['order' => $chat->id]))->assertSee('Send to packaging')->assertDontSee('Resume, call next');
        $this->get(route('desk.index', ['order' => $web->id]))->assertSee('Resume, call next');

        $this->post('/products/availability', ['ids' => [$this->dates->id], 'status' => 'in_stock']);
        $this->assertSame('record_verified', $this->key($web)); // never booked before a call
        $this->assertDatabaseHas('order_notes', ['order_id' => $web->id, 'body' => 'Hold → Record verified · Stock arrived: call the customer before it is booked.']);
        $this->assertSame('ready_for_packaging', $this->key($chat)); // confirmed in the chat: on to booking
    }

    public function test_telegram_picked_button_counts_for_the_linked_packer(): void
    {
        config(['services.telegram.webhook_secret' => 'tg-secret']);
        $this->booked('01712345678', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $this->actingAs($this->desk)->post('/packaging/release');
        $batch = DB::table('batches')->value('id');

        $this->postJson('/webhooks/telegram', ['callback_query' => ['id' => 'cb1', 'from' => ['id' => 555], 'data' => "picked:{$batch}"]],
            ['X-Telegram-Bot-Api-Secret-Token' => 'tg-secret'])->assertOk();
        $this->assertSame($this->packer->id, DB::table('batches')->value('picked_by'));

        $this->postJson('/webhooks/telegram', [], ['X-Telegram-Bot-Api-Secret-Token' => 'wrong'])->assertStatus(401);
    }

    public function test_mini_app_needs_valid_telegram_sign_in(): void
    {
        config(['services.telegram.bot_token' => '123:ABC']);
        $user = json_encode(['id' => 555, 'first_name' => 'Packer']);
        $fields = ['auth_date' => (string) time(), 'user' => $user];
        ksort($fields);
        $check = implode("\n", array_map(fn ($k, $v) => "{$k}={$v}", array_keys($fields), $fields));
        $hash = hash_hmac('sha256', $check, hash_hmac('sha256', '123:ABC', 'WebAppData', true));
        $initData = http_build_query($fields + ['hash' => $hash]);

        $this->booked('01712345678', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $this->actingAs($this->desk)->post('/packaging/release');
        auth()->logout();
        $batch = DB::table('batches')->value('id');

        $this->postJson('/tg/app/data', ['batch' => $batch, 'init_data' => $initData])->assertOk()->assertJsonPath('name', 'Packer');
        $this->postJson('/tg/app/data', ['batch' => $batch, 'init_data' => $initData.'x'])->assertStatus(401);
        $this->postJson('/tg/app/report', ['batch' => $batch, 'variant_id' => $this->dates->id, 'init_data' => $initData])->assertOk();
        $this->assertDatabaseHas('stock_issue_reports', ['reported_by' => $this->packer->id]);
    }

    public function test_a_packer_sees_the_simple_stock_page_out_of_stock_first_then_in_stock(): void
    {
        $this->dates->forceFill(['availability_status' => 'out_of_stock'])->save();
        $this->actingAs($this->packer)->get('/products/stock')->assertOk()->assertSeeInOrder(['Out of stock', 'In stock'])
            ->assertSee($this->dates->product->name)->assertDontSee('Not counted')->assertDontSee('History');
        // The selling price shows on both tabs.
        $list = PriceList::firstOrCreate(['system_key' => PriceList::ONLINE], ['name' => 'Online']);
        VariantPrice::updateOrCreate(['variant_id' => $this->dates->id, 'price_list_id' => $list->id], ['regular_price' => 1234]);
        $this->get('/products/stock')->assertOk()->assertSee('৳1,234');
        $this->dates->forceFill(['availability_status' => 'in_stock'])->save();
        $this->get('/products/stock?show=in')->assertOk()->assertSee('৳1,234');
        $this->dates->forceFill(['availability_status' => 'out_of_stock'])->save();
        $this->get('/products/stock?show=in')->assertOk()->assertDontSee($this->dates->product->name.' ', false);
        // Category (owner 2026-12-07): picked once, it stays on the next visit; All categories (or Clear) shows all again.
        $nuts = Category::create(['name' => 'T5 TEST Nuts', 'slug' => 't5-test-nuts', 'is_active' => true]);
        $other = Category::create(['name' => 'T5 TEST Other', 'slug' => 't5-test-other', 'is_active' => true]);
        $this->dates->product->forceFill(['category_id' => $other->id])->save();
        $name = $this->dates->product->name;
        $this->get('/products/stock')->assertSee('All categories')->assertSee('T5 TEST Nuts')->assertSee($name);
        $this->get("/products/stock?category={$nuts->id}")->assertOk()->assertDontSee($name.' ', false)->assertSee('Clear');
        $this->get('/products/stock')->assertDontSee($name.' ', false); // remembered
        $this->get("/products/stock?category={$other->id}")->assertSee($name);
        $child = Category::create(['name' => 'T5 TEST Child', 'slug' => 't5-test-child', 'is_active' => true, 'parent_id' => $nuts->id]);
        $this->dates->product->forceFill(['category_id' => $child->id])->save();
        $this->get("/products/stock?category={$nuts->id}")->assertSee($name)->assertDontSee('T5 TEST Child'); // a sub-category's products come with it; the list has main ones only
        $this->get("/products/stock?category={$child->id}")->assertSee($name)->assertDontSee('>Clear<', false); // a sub-category picked by hand is not kept
        $this->dates->product->forceFill(['category_id' => $other->id])->save();
        $this->get('/products/stock?category=')->assertSee($name)->assertDontSee('>Clear<', false); // All categories: forgotten
        $this->get("/products/stock?category={$nuts->id}");
        $nuts->forceFill(['is_active' => false])->save();
        $this->get('/products/stock')->assertOk()->assertSee($name); // a stopped category is forgotten too
        // Who counts stock keeps the full page.
        $this->actingAs($this->desk)->get('/products/stock')->assertOk()->assertSee('Stock count')->assertSee('Not counted')->assertSee('৳1,234'); // the price is there too
    }

    public function test_a_packer_who_may_change_stock_taps_a_row_to_turn_it_in_or_out(): void
    {
        $this->dates->forceFill(['availability_status' => 'out_of_stock'])->save();
        $this->actingAs($this->packer)->get('/products/stock')->assertOk()->assertDontSee('Mark in stock'); // look only
        $keeper = User::factory()->create(['name' => 'Stock keeper']);
        $keeper->roles()->attach($this->role(['products.availability', 'packaging.view', 'products.view'], [], 'Keeper')->id);
        $this->actingAs($keeper)->get('/products/stock')->assertOk()->assertSee('Mark in stock')->assertSee('Yes, all sizes');
        $this->postJson(route('products.availability.update'), ['ids' => [$this->dates->id], 'status' => 'in_stock'])->assertOk()->assertJsonPath('statuses.'.$this->dates->id, 'in_stock');
        $this->assertSame('in_stock', $this->dates->fresh()->availability_status);
        // Pre-order still takes orders: In stock (first), and a tap only asks for out of stock (two managers decide).
        $this->dates->forceFill(['availability_status' => 'backorder'])->save();
        $this->get('/products/stock?show=in')->assertSee('Pre-order')->assertSee($this->dates->product->name)->assertSee('Ask to mark out of stock')->assertDontSee('Approve out of stock');
        $this->get('/products/stock?show=out')->assertDontSee($this->dates->product->name.' ', false);
        $this->actingAs($this->desk)->get('/products/stock?show=in')->assertOk(); // the owner gets the full Stock page, not the packer's
    }

    public function test_out_of_stock_needs_two_managers_a_packer_or_moderator_only_asks(): void
    {
        Artisan::call('notifications:sync');
        DB::table('channel_product_links')->insert(['variant_id' => $this->dates->id, 'channel' => 'woocommerce', 'external_product_id' => '77', 'created_at' => now(), 'updated_at' => now()]);
        $keeper = User::factory()->create(['name' => 'Ridoy T5 TEST']);
        $keeper->roles()->attach($this->role(['products.availability', 'packaging.view', 'products.view'], [], 'Keeper')->id);
        $moderator = User::factory()->create(['name' => 'Mod T5 TEST']);
        $moderator->roles()->attach(DB::table('roles')->where('system_key', 'moderator')->value('id'));
        $moderator->roles()->attach($this->role(['products.availability'], [], 'Stock tap')->id);
        app(PermissionService::class)->bump();
        $order = $this->booked('01811111119', [['variant_id' => $this->dates->id, 'qty' => 1]]);

        // The packer taps Out of stock: a request only. Still in stock, still sells, nothing to the website, no order held.
        $this->actingAs($keeper)->postJson(route('products.availability.update'), ['ids' => [$this->dates->id], 'status' => 'out_of_stock', 'flash' => true])
            ->assertOk()->assertJsonPath('statuses.'.$this->dates->id, 'in_stock')->assertJsonPath('message', 'Stock out request sent for 1 item. It stays in stock and still sells until two managers approve.');
        $this->assertSame('in_stock', $this->dates->fresh()->availability_status);
        $this->assertDatabaseMissing('channel_sync_jobs', ['variant_id' => $this->dates->id]);
        $this->assertSame('ready_for_packaging', $this->key($order));
        $this->assertFalse((bool) $order->fresh()->stock_issue_flag);
        $this->assertDatabaseHas('app_notifications', ['user_id' => $this->desk->id, 'title' => 'Stock out request: '.$this->dates->product->name]);
        // A moderator the same; asking twice is still one card.
        $this->actingAs($moderator)->post('/products/availability', ['ids' => [$this->dates->id], 'status' => 'out_of_stock'])->assertSessionHas('success');
        $this->assertSame('in_stock', $this->dates->fresh()->availability_status);
        $this->actingAs($this->manager())->get(route('packaging.issues'))->assertOk()->assertSee('Out of stock (1st yes)');
        $this->actingAs($this->desk)->get(route('packaging.issues'))->assertOk()->assertSee('Stock out request')->assertDontSee('Out of stock (1st yes)') // the owner: plain Out of stock
            ->assertSee('Reported by Ridoy T5 TEST, Mod T5 TEST', false);

        // Not even by another door: the missing-item decision, a typed count of 0.
        $report = DB::table('stock_issue_reports')->where('status', 'open')->value('id');
        $this->actingAs($keeper)->post(route('packaging.issues.resolve', $report), ['decision' => 'out_of_stock'])->assertSessionHas('error');
        $this->assertSame('in_stock', $this->dates->fresh()->availability_status);

        // The first yes (a manager), then the second (another manager): out of stock here and on the website, the booked order held.
        $this->actingAs($this->manager(true))->post(route('packaging.issues.resolve', $report), ['decision' => 'out_of_stock'])->assertSessionHas('success');
        $this->assertSame('in_stock', $this->dates->fresh()->availability_status);
        $this->actingAs($this->manager())->postJson(route('products.availability.update'), ['ids' => [$this->dates->id], 'status' => 'out_of_stock'])
            ->assertOk()->assertJsonPath('statuses.'.$this->dates->id, 'out_of_stock');
        $this->assertSame('out_of_stock', $this->dates->fresh()->availability_status);
        $this->assertDatabaseHas('channel_sync_jobs', ['variant_id' => $this->dates->id, 'channel' => 'woocommerce']);
        $this->assertSame('hold', $this->key($order));
        $this->assertSame(0, DB::table('stock_issue_reports')->where('status', 'open')->count());
        $this->assertDatabaseHas('availability_events', ['variant_id' => $this->dates->id, 'to_status' => 'out_of_stock', 'user_id' => $this->manager()->id,
            'note' => 'Approved by Third Manager and Second Manager']);

        // Stock in stays one tap, for the packer too.
        $this->actingAs($keeper)->postJson(route('products.availability.update'), ['ids' => [$this->dates->id], 'status' => 'in_stock'])->assertJsonPath('statuses.'.$this->dates->id, 'in_stock');

        // The owner needs nobody (owner 2026-12-06): one tap, out at once, and the Stock page says Mark out of stock.
        $this->actingAs($this->desk)->postJson(route('products.availability.update'), ['ids' => [$this->dates->id], 'status' => 'out_of_stock'])
            ->assertJsonPath('statuses.'.$this->dates->id, 'out_of_stock')->assertJsonPath('message', '1 item is out of stock now, here and on the website.');
    }

    public function test_the_asker_cancels_their_own_stock_out_request_before_the_managers_decide(): void
    {
        Artisan::call('notifications:sync');
        $keeper = User::factory()->create(['name' => 'Ridoy T5 TEST']);
        $keeper->roles()->attach($this->role(['products.availability', 'packaging.view', 'products.view'], [], 'Keeper')->id);
        $other = User::factory()->create(['name' => 'Other T5 TEST']);
        $other->roles()->attach($this->role(['products.availability', 'packaging.view', 'products.view'], [], 'Keeper two')->id);
        app(PermissionService::class)->bump();
        $id = $this->dates->id;
        $ask = fn (User $u) => $this->actingAs($u)->postJson(route('products.availability.update'), ['ids' => [$id], 'status' => 'out_of_stock'])->assertOk();
        $cancel = fn (User $u) => $this->actingAs($u)->postJson(route('products.stock.cancel-request'), ['ids' => [$id]]);
        $open = fn () => DB::table('stock_issue_reports')->where('variant_id', $id)->where('status', 'open');
        $told = fn () => DB::table('app_notifications')->where('title', 'Stock out request cancelled: '.$this->dates->product->name);

        // Asked: the asker's own Stock page marks the row; nobody else's does, and nobody else can cancel it.
        $ask($keeper);
        $this->actingAs($keeper)->get(route('products.stock', ['show' => 'in']))->assertOk()->assertSee('Stock out request sent');
        $this->actingAs($other)->get(route('products.stock', ['show' => 'in']))->assertOk()->assertDontSee('Stock out request sent');
        $cancel($other)->assertStatus(422);
        $this->assertSame(1, $open()->count());

        // One manager already said yes. The asker cancels: kept as withdrawn with who did it, the item still sells,
        // that manager is told, and the old yes is gone (the next manager's yes is a first yes again).
        $report = (int) $open()->value('id');
        $first = $this->manager(true);
        $this->actingAs($first)->post(route('packaging.issues.resolve', $report), ['decision' => 'out_of_stock'])->assertSessionHas('success');
        $cancel($keeper)->assertOk()->assertJsonPath('message', 'Stock out request cancelled for 1 item. It stays in stock.');
        $this->assertDatabaseHas('stock_issue_reports', ['id' => $report, 'status' => 'withdrawn', 'resolved_by' => $keeper->id]);
        $this->assertSame(0, $open()->count());
        $this->assertSame('in_stock', $this->dates->fresh()->availability_status);
        $this->assertSame([$first->id], $told()->pluck('user_id')->all());
        $this->actingAs($keeper)->get(route('products.stock', ['show' => 'in']))->assertOk()->assertDontSee('Stock out request sent');
        $cancel($keeper)->assertStatus(422); // nothing left to cancel
        $this->actingAs($this->manager())->postJson(route('products.availability.update'), ['ids' => [$id], 'status' => 'out_of_stock'])
            ->assertOk()->assertJsonPath('statuses.'.$id, 'in_stock');

        // Two people asked and a manager said yes before the second ask: the first asker cancels, the other ask stays
        // open and keeps that yes, so one more manager still marks it out. Nobody is told "cancelled".
        DB::table('stock_issue_reports')->delete();
        $ask($keeper);
        $this->actingAs($first)->post(route('packaging.issues.resolve', (int) $open()->value('id')), ['decision' => 'out_of_stock'])->assertSessionHas('success');
        $ask($other);
        $cancel($keeper)->assertOk();
        $this->assertSame([$other->id], $open()->pluck('reported_by')->all());
        $this->assertSame($first->id, (int) $open()->value('approved_by'));
        $this->assertSame(1, $told()->count());
        $this->actingAs($this->manager())->postJson(route('products.availability.update'), ['ids' => [$id], 'status' => 'out_of_stock'])
            ->assertOk()->assertJsonPath('statuses.'.$id, 'out_of_stock');

        // An item a packer could not find for an order is not a request: it holds the order until a manager decides.
        app(\App\Services\Catalog\ProductService::class)->setAvailability([$id], 'in_stock', $this->desk->id);
        $order = $this->booked('01811111118', [['variant_id' => $id, 'qty' => 1]]);
        app(\App\Services\Packaging\StockIssueService::class)->report($id, $order->id, null, $keeper);
        $cancel($keeper)->assertStatus(422);
        $this->assertSame(1, $open()->whereNotNull('order_id')->count());
    }

    public function test_managers_who_have_not_said_yes_are_reminded_once_a_day_about_waiting_stock_out_requests(): void
    {
        Artisan::call('notifications:sync');
        $keeper = User::factory()->create(['name' => 'Ridoy T5 TEST']);
        $keeper->roles()->attach($this->role(['products.availability', 'packaging.view', 'products.view'], [], 'Keeper')->id);
        app(PermissionService::class)->bump();
        $id = $this->dates->id;
        $first = $this->manager(true);
        $second = $this->manager();
        $waiting = fn (?User $u = null) => DB::table('app_notifications')->where('subject_type', 'stock_out_waiting')->when($u, fn ($q) => $q->where('user_id', $u->id));

        // Nothing waits: nobody is reminded.
        Artisan::call('stock-out:remind');
        $this->assertSame(0, $waiting()->count());

        // A request with one yes: the other manager and the owner are reminded, with the item named and the page to open.
        // Not the manager whose yes is on it, not the asker.
        $this->actingAs($keeper)->postJson(route('products.availability.update'), ['ids' => [$id], 'status' => 'out_of_stock'])->assertOk();
        $this->actingAs($first)->post(route('packaging.issues.resolve', (int) DB::table('stock_issue_reports')->where('status', 'open')->value('id')), ['decision' => 'out_of_stock'])->assertSessionHas('success');
        Artisan::call('stock-out:remind');
        $this->assertDatabaseHas('app_notifications', ['user_id' => $second->id, 'title' => 'Stock out request waiting: 1 item', 'priority' => 'urgent', 'link_url' => route('packaging.issues'), 'acted_at' => null]);
        $this->assertStringContainsString($this->dates->product->name, (string) $waiting($second)->value('body'));
        $this->assertSame(1, $waiting($this->desk)->count());
        $this->assertSame(0, $waiting($first)->count());
        $this->assertSame(0, $waiting($keeper)->count());

        // The next day: yesterday's reminder is closed, one open reminder per person.
        Artisan::call('stock-out:remind');
        $this->assertSame(2, $waiting($second)->count());
        $this->assertSame(1, $waiting($second)->whereNull('acted_at')->count());

        // The second yes: nothing waits, so the reminder stops being highlighted at once and none comes the next day.
        $this->actingAs($second)->postJson(route('products.availability.update'), ['ids' => [$id], 'status' => 'out_of_stock'])->assertOk()->assertJsonPath('statuses.'.$id, 'out_of_stock');
        $this->assertSame(0, $waiting()->whereNull('acted_at')->count());
        Artisan::call('stock-out:remind');
        $this->assertSame(2, $waiting($second)->count());

        // The pages call it by its name.
        $this->actingAs($second)->get(route('packaging.issues'))->assertOk()->assertSee('Stock out requests');
    }

    public function test_a_stock_out_request_turned_down_or_overtaken_by_stock_in_closes_and_the_asker_hears(): void
    {
        Artisan::call('notifications:sync');
        $keeper = User::factory()->create(['name' => 'Ridoy T5 TEST']);
        $keeper->roles()->attach($this->role(['products.availability', 'packaging.view', 'products.view'], [], 'Keeper')->id);
        app(PermissionService::class)->bump();

        // Asked, one yes, then a manager says In stock: closed, the first yes gone, the packer told.
        $this->actingAs($keeper)->post('/products/availability', ['ids' => [$this->dates->id], 'status' => 'out_of_stock']);
        $report = DB::table('stock_issue_reports')->where('status', 'open')->value('id');
        $this->actingAs($this->manager(true))->post(route('packaging.issues.resolve', $report), ['decision' => 'out_of_stock']);
        $this->actingAs($this->manager())->post(route('packaging.issues.resolve', $report), ['decision' => 'dismiss'])->assertSessionHas('success');
        $this->assertSame('in_stock', $this->dates->fresh()->availability_status);
        $this->assertSame(0, DB::table('stock_issue_reports')->where('status', 'open')->count());
        $this->assertDatabaseHas('app_notifications', ['user_id' => $keeper->id, 'title' => 'Stock out request not approved: '.$this->dates->product->name]);

        // A new ask starts from nothing: the old first yes does not count, one yes is not enough.
        $this->actingAs($keeper)->post('/products/availability', ['ids' => [$this->dates->id], 'status' => 'out_of_stock']);
        $this->actingAs($this->manager())->post('/products/availability', ['ids' => [$this->dates->id], 'status' => 'out_of_stock']);
        $this->assertSame('in_stock', $this->dates->fresh()->availability_status);

        // The item set to Pre-order and then In stock (stock came): the plain ask and its yes are over.
        $this->actingAs($keeper)->post('/products/availability', ['ids' => [$this->dates->id], 'status' => 'backorder']);
        $this->post('/products/availability', ['ids' => [$this->dates->id], 'status' => 'in_stock']);
        $this->assertSame(0, DB::table('stock_issue_reports')->where('status', 'open')->count());
        $this->actingAs($this->manager(true))->post('/products/availability', ['ids' => [$this->dates->id], 'status' => 'out_of_stock']);
        $this->assertSame('in_stock', $this->dates->fresh()->availability_status); // a fresh first yes, not a second
    }

    public function test_a_cancel_with_the_packers_tells_them_at_once_and_pops_up_on_their_page(): void
    {
        Artisan::call('notifications:sync');
        $cancel = (int) DB::table('status_reasons')->where('reason_type', 'cancel')->value('id');
        // The label is printed by the packer, nothing pressed yet: a manager cancels it.
        $a = $this->booked('01822222222', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        DB::table('shipment_labels')->where('order_id', $a->id)->update(['printed_at' => now(), 'printed_by' => $this->packer->id]);
        app(OrderStateMachine::class)->transition($a->fresh(), 'cancelled', $this->manager(), 'user', $cancel);
        $this->assertSame($this->packer->id, $a->fresh()->unpack_packer_id);

        // The packer is told what to do (open the box), not "delete it at the courier" (that is for the managers).
        $told = fn (string $key, int $id) => DB::table('app_notifications as n')->join('notification_types as t', 't.id', '=', 'n.type_id')
            ->where('t.system_key', $key)->where('n.subject_id', $id)->pluck('n.user_id')->map(fn ($u) => (int) $u)->all();
        $this->assertSame([$this->packer->id], $told('order_unpack_needed', $a->id));
        $this->assertDatabaseHas('app_notifications', ['title' => "Stop: {$a->order_no} was cancelled", 'user_id' => $this->packer->id]);
        $this->assertNotContains($this->packer->id, $told('courier_cancel_needed', $a->id));

        // The packer page pops it up at once, and the 30-second check brings it too (theirs, or nobody's).
        $this->actingAs($this->packer)->get('/packaging')->assertOk()->assertSee('মাল ফেরত রেখেছি')->assertSee($a->order_no);
        $this->getJson('/packaging/pulse')->assertJsonPath('unpack.0.no', $a->order_no)->assertJsonPath('unpack.0.taken_back', false);
        $other = User::factory()->create();
        DB::table('orders')->where('id', $a->id)->update(['unpack_packer_id' => $other->id]);
        $this->getJson('/packaging/pulse')->assertJsonPath('unpack', []); // another packer's box is not popped up here
        DB::table('orders')->where('id', $a->id)->update(['unpack_packer_id' => $this->packer->id]);

        // "Put back done" from the popup: back on the shelf, nothing left to pop up.
        $this->post(route('packaging.unpacked', $a->id))->assertSessionHas('success');
        $this->getJson('/packaging/pulse')->assertJsonPath('unpack', []);

        // Nobody had it by name (packed, no packer kept): today's packers on duty are told.
        $b = $this->booked('01833333333', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        DB::table('orders')->where('id', $b->id)->update(['packed_at' => now()]);
        DB::table('packer_shifts')->insert(['work_date' => today()->toDateString(), 'user_id' => $this->packer->id, 'created_at' => now()]);
        app(OrderStateMachine::class)->transition($b->fresh(), 'cancelled', $this->manager(), 'user', $cancel);
        $this->assertSame([$this->packer->id], $told('order_unpack_needed', $b->id));
    }

    public function test_a_label_printed_then_taken_back_waits_in_undo_pack_and_the_scan_says_why(): void
    {
        // The label is printed (the sticker is with the packer) but nothing was pressed yet: taken back as booked by mistake.
        $a = $this->booked('01811111111', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        DB::table('shipment_labels')->where('order_id', $a->id)->update(['printed_at' => now(), 'printed_by' => $this->packer->id]);
        app(DeskService::class)->takeBack($a->fresh(), $this->desk, 'T5 TEST');
        $this->assertNotNull($a->fresh()->unpack_needed_at);
        $this->assertSame($this->packer->id, $a->fresh()->unpack_packer_id);
        $this->actingAs($this->packer)->get('/packaging?show=unpack')->assertOk()->assertSee($a->order_no)->assertSee('Put back done');

        // Its sticker scanned (the voided label, or a bare order number): the reason, not Unknown label.
        $this->postJson('/packaging/scan', ['code' => $a->order_no])->assertJson(['ok' => false, 'message' => $a->order_no.' was taken back. Do not hand over.']);
        DB::table('orders')->where('id', $a->id)->update(['status_id' => OrderStatus::idFor('cancelled')]);
        $this->postJson('/packaging/scan', ['code' => $a->order_no])->assertJson(['ok' => false, 'message' => $a->order_no.' is cancelled. Do not hand over.']);
        $this->postJson('/packaging/scan', ['code' => 'IQ99999'])->assertJson(['ok' => false, 'message' => 'Unknown label.']);
    }

    public function test_an_order_edited_after_its_label_was_printed_is_red_for_the_packer_and_the_scan_says_so(): void
    {
        // The label is printed (the packer may be filling the box), then the order gets one more piece.
        $a = $this->booked('01811111111', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        DB::table('shipment_labels')->where('order_id', $a->id)->update(['printed_at' => now(), 'printed_by' => $this->packer->id]);
        $old = $this->label($a);
        $this->post(route('packaging.next-batch'));
        app(OrderEditor::class)->request($a->fresh(), ['items' => [['variant_id' => $this->dates->id, 'qty' => 3]]], (int) DB::table('status_reasons')->where('reason_type', 'amendment')->value('id'), $this->desk, $a->fresh()->lock_version);
        $this->assertNotSame($old, $this->label($a));

        // The packer's page: the order is red, says why and what changed; the pack scan of the new label says it too.
        $this->actingAs($this->packer)->get('/packaging?show=ongoing')->assertOk()->assertSee($a->order_no)
            ->assertSee('Order changed: print the new label');
        $this->postJson('/packaging/scan', ['code' => $this->label($a)])->assertJson(['ok' => true, 'level' => 'edited', 'message' => 'This order was edited after its label was printed: check every item, then press Packed.']);
        $this->postJson('/packaging/scan', ['code' => $old])->assertJson(['ok' => false]); // the old label never scans

        // Packed: no longer red.
        $this->packIt($a);
        $this->get('/packaging?show=ongoing')->assertDontSee('Order changed: print the new label');
    }

    public function test_a_full_box_size_takes_its_stock_from_the_piece_size(): void
    {
        // Dates by the piece, and a full box of 6 made of them (saved on the product page): 10 pieces counted.
        $box = $this->dates->replicate()->fill(['sku' => 'DATE-BOX', 'name' => '6 pcs Full Box', 'unit' => 'box', 'is_default' => false, 'sort_order' => 1]);
        $box->save();
        DB::table('variant_prices')->insert(['variant_id' => $box->id, 'price_list_id' => DB::table('price_lists')->where('system_key', 'online')->value('id'), 'regular_price' => 3000, 'updated_at' => now()]);
        app(ProductService::class)->saveVariant($box->product, $box, ['sku' => 'DATE-BOX', 'name' => '6 pcs Full Box', 'unit' => 'box', 'stock_of_id' => $this->dates->id, 'stock_units' => 6, 'sort_order' => 1], null, 'manual');
        $this->assertSame($this->dates->id, $box->fresh()->stock_of_variant_id);
        $this->actingAs($this->desk)->postJson('/products/stock/'.$this->dates->id, ['qty' => 10])->assertOk();
        $this->postJson('/products/stock/'.$box->id, ['qty' => 5])->assertStatus(422); // counted on the pieces, not here
        $this->get('/products/stock')->assertOk()->assertSee('from the main size (one holds 6)', false);

        // One box packed: 6 pieces leave the shelf; 4 are left, not enough for another box, so the box is Out of stock (the piece stays In stock).
        $a = $this->booked('01811111111', [['variant_id' => $box->id, 'qty' => 1]]);
        $this->actingAs($this->packer);
        $this->packIt($a);
        $this->assertSame(4.0, $this->dates->fresh()->stock_qty);
        $this->assertNull($box->fresh()->stock_qty);
        $this->assertSame('out_of_stock', $box->fresh()->availability_status);
        $this->assertSame('in_stock', $this->dates->fresh()->availability_status);

        // The box put back: 10 pieces again, the box is back In stock.
        DB::table('orders')->where('id', $a->id)->update(['unpack_needed_at' => now(), 'status_id' => OrderStatus::idFor('cancelled')]);
        app(DeskService::class)->markUnpacked($a->fresh(), $this->packer);
        $this->assertSame(10.0, $this->dates->fresh()->stock_qty);
        $this->assertSame('in_stock', $box->fresh()->availability_status);
    }

    public function test_counted_stock_goes_down_when_packed_back_up_when_the_box_is_put_back_and_out_at_zero(): void
    {
        // Count Dates on the shelf: 3. Nuts are not counted, so they are not tracked.
        $this->actingAs($this->desk)->get('/products/stock')->assertOk()->assertSee('Stock count')->assertSee('Not counted');
        $this->postJson('/products/stock/'.$this->dates->id, ['qty' => 3])->assertOk()->assertJson(['qty' => 3]);
        $this->actingAs($this->packer)->postJson('/products/stock/'.$this->dates->id, ['qty' => 9])->assertForbidden(); // counting is for stock managers

        $a = $this->booked('01811111111', [['variant_id' => $this->dates->id, 'qty' => 2], ['variant_id' => $this->nuts->id, 'qty' => 1]]);
        $b = $this->booked('01822222222', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $this->assertSame(3.0, $this->dates->fresh()->stock_qty); // confirmed is not off the shelf yet

        $this->actingAs($this->packer);
        $this->packIt($a);
        $this->assertSame(1.0, $this->dates->fresh()->stock_qty);
        $this->assertNull($this->nuts->fresh()->stock_qty);

        // The last one packed: none left, so it goes Out of stock by itself.
        $this->packIt($b);
        $this->assertSame(0.0, $this->dates->fresh()->stock_qty);
        $this->assertSame('out_of_stock', $this->dates->fresh()->availability_status);

        // Cancelled after packing: the box is opened and the item put back, on the shelf again and back In stock.
        DB::table('orders')->where('id', $b->id)->update(['unpack_needed_at' => now(), 'status_id' => OrderStatus::idFor('cancelled')]);
        // The packer sees it on their own page, with Unpacked to press.
        // The packer: an Undo pack tab while a box waits, with Put back done; after it the tab is gone and the box is in Undo pack history.
        $this->actingAs($this->packer)->get('/packaging')->assertOk()->assertSee('Undo pack');
        $this->get('/packaging?show=unpack')->assertOk()->assertSee('Open these boxes and put the items back')->assertSee($b->order_no)->assertSee('Put back done');
        $this->get('/packaging/undo-pack-history')->assertOk()->assertDontSee($b->order_no);
        app(DeskService::class)->markUnpacked($b->fresh(), $this->packer);
        $this->assertSame(1.0, $this->dates->fresh()->stock_qty);
        $this->get('/packaging')->assertOk()->assertDontSee('Undo pack<', false);
        $this->get('/packaging/undo-pack-history')->assertOk()->assertSee($b->order_no)->assertSee('Put back by '.$this->packer->name);
        $this->assertSame('in_stock', $this->dates->fresh()->availability_status);
        app(DeskService::class)->markUnpacked($b->fresh(), $this->packer); // twice changes nothing
        $this->assertSame(1.0, $this->dates->fresh()->stock_qty);

        // Every change is listed with why and which order.
        // Newest first, numbers and status changes in one list (here all in the same second: the status rows first).
        $qtyRows = collect($this->actingAs($this->desk)->getJson('/products/stock/'.$this->dates->id.'/history')->assertOk()
            ->assertJsonPath('rows.0.why', 'Out of stock → In stock')->json('rows'))->where('kind', 'qty')->values();
        $this->assertSame($b->order_no, $qtyRows[0]['order']);
        $this->assertSame(['Box put back', 'Packed', 'Packed', 'Counted'], $qtyRows->pluck('why')->all());
        $this->assertSame(3, $qtyRows[3]['after']);
        // The status changes are in the same list, with who did them; each row on the page says its last change.
        $rows = collect($this->getJson('/products/stock/'.$this->dates->id.'/history')->json('rows'));
        $this->assertTrue($rows->contains(fn ($r) => $r['kind'] === 'status' && $r['why'] === 'In stock → Out of stock'));
        $this->travel(1)->minutes();
        $this->outOfStock([$this->dates->id], ['note' => 'Shelf empty']);
        $this->getJson('/products/stock/'.$this->dates->id.'/history')->assertJsonPath('rows.0.why', 'In stock → Out of stock')
            ->assertJsonPath('rows.0.who', $this->desk->name)->assertJsonPath('rows.0.note', 'Shelf empty');
        $this->get('/products/stock')->assertSee('Last change: Out of stock · '.$this->desk->name, false);
        $this->get('/products/availability?status=out_of_stock')->assertSee('Out of stock · '.$this->desk->name, false);
    }

    /** Out of stock: the owner (the desk) needs nobody's yes (owner 2026-12-06). */
    private function outOfStock(array $ids, array $extra = []): User
    {
        $this->actingAs($this->desk)->post('/products/availability', ['ids' => $ids, 'status' => 'out_of_stock'] + $extra);

        return $this->desk;
    }

    private ?User $secondManager = null;

    private ?User $thirdManager = null;

    /** A manager: a yes of two for Out of stock. $other: a second, different manager. */
    private function manager(bool $other = false): User
    {
        if ($other) {
            if (! $this->thirdManager) {
                $this->thirdManager = User::factory()->create(['name' => 'Third Manager']);
                $this->thirdManager->roles()->attach(DB::table('roles')->where('system_key', 'manager')->value('id'));
                $this->thirdManager->roles()->attach(DB::table('roles')->where('name', 'Packaging pages')->value('id') ?? $this->role(['packaging.view'], [], 'Packaging pages')->id);
                app(PermissionService::class)->bump();
            }

            return $this->thirdManager;
        }
        if (! $this->secondManager) {
            $this->secondManager = User::factory()->create(['name' => 'Second Manager']);
            // The Manager role (it has the stock out yes from the seeder) plus the packaging pages, as the managers have on the live system.
            $this->secondManager->roles()->attach(DB::table('roles')->where('system_key', 'manager')->value('id'));
            $this->secondManager->roles()->attach($this->role(['packaging.view'], [], 'Packaging pages')->id);
            app(PermissionService::class)->bump();
        }

        return $this->secondManager;
    }

    /** The courier sent it back: status Returned, as the webhook leaves it. */
    private function returned(Order $o, string $when = 'now'): void
    {
        DB::table('orders')->where('id', $o->id)->update(['status_id' => OrderStatus::idFor('returned')]);
        DB::table('order_events')->insert(['order_id' => $o->id, 'to_status_id' => OrderStatus::idFor('returned'), 'source' => 'webhook', 'created_at' => Carbon::parse($when)]);
    }

    public function test_returns_are_found_by_the_courier_cn_and_many_whole_parcels_are_received_at_once(): void
    {
        $this->actingAs($this->desk)->postJson('/products/stock/'.$this->dates->id, ['qty' => 10]);
        $a = $this->booked('01811111111', [['variant_id' => $this->dates->id, 'qty' => 2]]);
        $b = $this->booked('01822222222', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $c = $this->booked('01833333333', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $this->actingAs($this->packer);
        foreach ([$a, $b, $c] as $o) {
            $this->packIt($o);
        }
        $this->returned($a);
        $this->returned($b);
        DB::table('orders')->where('id', $c->id)->update(['status_id' => OrderStatus::idFor('partial_delivered')]);
        $ship = DB::table('shipments')->where('id', $a->fresh()->active_shipment_id);
        $ship->update(['consignment_id' => '555001', 'tracking_code' => 'SFR1TESTCODE']);

        // Our label is gone: the CN typed by hand (with spaces or CN before it), or the courier's own sticker, finds it and says what it is.
        $this->postJson('/returns/find', ['code' => ' CN 555 001 '])->assertJson(['ok' => true, 'order' => ['order_no' => $a->order_no, 'status' => 'Returned', 'cn' => '555001', 'partial' => false]]);
        $this->postJson('/returns/find', ['code' => 'https://steadfast.com.bd/t/SFR1TESTCODE'])->assertJson(['ok' => true, 'order' => ['order_no' => $a->order_no]]);
        // Steadfast's return sticker, as its QR reads (hub-hub-lot-CN with zeros in front): the same parcel, the same answer.
        $this->postJson('/returns/find', ['code' => '001-0148-001-00000555001'])->assertJson(['ok' => true, 'order' => ['order_no' => $a->order_no, 'cn' => '555001']]);
        $this->postJson('/returns/find', ['code' => '001-0148-001-00999999999'])->assertJson(['ok' => false]);
        $this->get('/returns')->assertSee('our label or the courier sticker')->assertSee('qr: true', false);
        $this->postJson('/returns/find', ['code' => $c->order_no])->assertJson(['ok' => true, 'order' => ['partial' => true]]);
        $this->get('/returns?q=555001')->assertOk()->assertSee($a->order_no)->assertDontSee($b->order_no);

        // Many at once: the fully returned ones go back on the shelf as Good; the partly delivered one is left for a scan.
        $this->get('/returns')->assertOk()->assertSee('Receive picked, all good');
        $before = $this->dates->fresh()->stock_qty;
        $this->post('/returns/receive-many', ['ids' => [$a->id, $b->id, $c->id]])->assertSessionHas('success', '2 parcels received, every item good. 1 was left as it is.');
        $this->assertSame($before + 3, $this->dates->fresh()->stock_qty);
        $this->assertNotNull($a->fresh()->return_received_at);
        $this->assertNull($c->fresh()->return_received_at);
        $this->assertDatabaseHas('return_items', ['order_id' => $b->id, 'condition' => 'good']);
        $this->post('/returns/receive-many', ['ids' => [$a->id]])->assertSessionHas('error'); // not twice
        $this->assertSame($before + 3, $this->dates->fresh()->stock_qty);
    }

    /** Owner 2026-12-12: the list goes by the day each one came back, with a count per day, a Receive button per row and a Returned on filter. */
    public function test_returns_wait_under_the_day_they_came_back_with_a_receive_button_and_a_date_filter(): void
    {
        $this->actingAs($this->desk)->postJson('/products/stock/'.$this->dates->id, ['qty' => 10]);
        [$old, $today, $yday, $yday2, $nodate] = collect(['01811111111', '01822222222', '01833333333', '01844444444', '01855555555'])
            ->map(fn ($p) => $this->booked($p, [['variant_id' => $this->dates->id, 'qty' => 1]]))->all();
        $this->actingAs($this->packer);
        foreach ([$old, $today, $yday, $yday2, $nodate] as $o) {
            $this->packIt($o);
        }
        // The highest order number came back first: the list must still put today's on top.
        $this->returned($old, 'today 09:00');
        $this->returned($yday, 'yesterday 18:00');
        $this->returned($yday2, 'yesterday 08:00');
        $this->returned($today, '-3 days');
        DB::table('order_events')->where('order_id', $today->id)->update(['created_at' => today()->setTime(11, 0)]);
        DB::table('orders')->where('id', $nodate->id)->update(['status_id' => OrderStatus::idFor('partial_delivered')]); // no event: date not known

        $this->get('/returns')->assertOk()
            ->assertSeeInOrder(['Today', '· 2', $today->order_no, $old->order_no, 'Yesterday', '· 2', $yday->order_no, $yday2->order_no, 'Return date not known', '· 1', $nodate->order_no])
            ->assertSee("\$dispatch('return-open', '".$yday->order_no."')", false)
            ->assertSee('Returned on');
        // One day picked: only that day, its heading counts only it; the tab badge still counts every one waiting.
        $d = today()->subDay()->toDateString();
        $this->get("/returns?from={$d}&to={$d}")->assertOk()->assertSee($yday->order_no)->assertSee($yday2->order_no)
            ->assertDontSee($today->order_no)->assertDontSee($old->order_no)->assertDontSee($nodate->order_no)->assertSeeInOrder(['Yesterday', '· 2']);
        $this->get('/returns?from='.today()->addDay()->toDateString())->assertOk()->assertSee('No returned parcel is on its way back.');
        // A wrong date is ignored, not an error.
        $this->get('/returns?from=12-12-2026')->assertOk()->assertSee($nodate->order_no);

        // Received: no day headings, newest taken in first, the filter still works there.
        $this->post('/returns/receive-many', ['ids' => [$yday->id]]);
        $this->get('/returns?tab=received')->assertOk()->assertSee($yday->order_no)->assertDontSee('Return date not known')->assertDontSee("return-open'", false);
        $this->get('/returns?tab=received&from='.today()->toDateString())->assertOk()->assertDontSee($yday->order_no);
        $this->get('/returns')->assertSeeInOrder(['Yesterday', '· 1', $yday2->order_no]);
    }

    /** Corner cases (owner 2026-12-01): every way a returned parcel may be asked for, and what must be refused. */
    public function test_corner_cases_of_finding_a_returned_parcel(): void
    {
        $a = $this->booked('01811111111', [['variant_id' => $this->dates->id, 'qty' => 2]]);
        $d = $this->booked('01844444444', [['variant_id' => $this->dates->id, 'qty' => 1]]); // on its way: not a return
        $this->actingAs($this->packer);
        $this->packIt($a);
        $this->returned($a);
        DB::table('shipments')->where('id', $a->fresh()->active_shipment_id)->update(['consignment_id' => '322867116']);
        // The parcel was booked once before under another CN (a replaced booking): the old number still leads to it.
        DB::table('shipments')->insert(['order_id' => $a->id, 'courier' => 'steadfast', 'consignment_id' => '300000001', 'cod_amount' => 0, 'is_active' => false, 'created_at' => now(), 'updated_at' => now()]);
        $find = fn (string $code) => $this->postJson('/returns/find', ['code' => $code]);

        foreach (['322867116', ' 322 867 116 ', 'CN322867116', 'cn: 322867116', 'CN#322867116', '001-0148-001-00322867116', '003-0210-001-00322867116', '300000001',
            $a->order_no, strtolower($a->order_no), $this->label($a), $a->order_no.'-9'] as $code) {
            $this->assertTrue($find($code)->json('ok'), 'not found by: ['.$code.']');
            $find($code)->assertJson(['ok' => true, 'order' => ['order_no' => $a->order_no]]);
        }
        // Nothing, rubbish, a number too short to be a CN in sticker shape, a sticker of a parcel that is not ours.
        foreach (['', '   ', 'CN', '12-34-56-789', '001-0148-001-00999999999', 'https://steadfast.com.bd/t/'] as $code) {
            $find($code)->assertJson(['ok' => false, 'level' => 'red']);
        }
        // A parcel that is not a return is never taken in; one taken in already says so.
        $find($d->order_no)->assertJson(['ok' => false, 'level' => 'red'])->assertJsonMissingPath('order');
        $items = DB::table('order_items')->where('order_id', $a->id)->pluck('id');
        $this->postJson("/returns/{$a->id}", ['items' => [$items[0] => 'good']])->assertOk();
        $find('001-0148-001-00322867116')->assertJson(['ok' => false, 'level' => 'orange']);
        // Someone who only looks (no packaging work) cannot find or take in.
        $viewer = User::factory()->create(['name' => 'Viewer']);
        $this->actingAs($viewer)->postJson('/returns/find', ['code' => '322867116'])->assertForbidden();
        $this->post('/returns/receive-many', ['ids' => [$a->id]])->assertForbidden();
    }

    public function test_corner_cases_of_a_partly_delivered_return_kept_is_sold_good_goes_back_damaged_is_a_loss(): void
    {
        $this->actingAs($this->desk)->postJson('/products/stock/'.$this->dates->id, ['qty' => 10]); // dates are counted; nuts are not
        $c = $this->booked('01833333333', [['variant_id' => $this->dates->id, 'qty' => 3], ['variant_id' => $this->nuts->id, 'qty' => 2]]);
        $this->actingAs($this->packer);
        $this->packIt($c);
        $this->assertSame(7.0, $this->dates->fresh()->stock_qty);
        DB::table('orders')->where('id', $c->id)->update(['status_id' => OrderStatus::idFor('partial_delivered')]);
        $i = DB::table('order_items')->where('order_id', $c->id)->pluck('id', 'variant_id');
        $send = fn (array $items) => $this->postJson("/returns/{$c->id}", ['items' => $items]);

        // Refused: a line left out, numbers that do not add up (too few, too many), a minus, a word that is no state.
        $send([$i[$this->dates->id] => ['kept' => 1, 'good' => 2]])->assertStatus(422);
        $send([$i[$this->dates->id] => ['kept' => 1, 'good' => 1], $i[$this->nuts->id] => 'kept'])->assertStatus(422);
        $send([$i[$this->dates->id] => ['kept' => 2, 'good' => 2], $i[$this->nuts->id] => 'kept'])->assertStatus(422);
        $send([$i[$this->dates->id] => ['kept' => 4, 'good' => -1], $i[$this->nuts->id] => 'kept'])->assertStatus(422);
        $send([$i[$this->dates->id] => 'lost', $i[$this->nuts->id] => 'kept'])->assertStatus(422);
        $this->assertNull($c->fresh()->return_received_at);
        $this->assertSame(7.0, $this->dates->fresh()->stock_qty);

        // 3 dates: the customer kept 1, 1 came back good, 1 came back damaged (a part of a pack counts: 0.5 + 0.5). Both nuts kept.
        $notes = DB::table('app_notifications')->where('title', 'like', 'Return %')->count();
        $send([$i[$this->dates->id] => ['kept' => 1, 'good' => 1, 'damaged' => 0.5, 'missing' => 0.5], $i[$this->nuts->id] => 'kept'])
            ->assertOk()->assertJson(['ok' => true, 'message' => $c->order_no.' received: 1 good, 0.5 damaged, 0.5 not in the parcel. 3 kept by the customer.']);
        $this->assertSame(8.0, $this->dates->fresh()->stock_qty);                 // only the good one is back on the shelf
        $this->assertNull($this->nuts->fresh()->stock_qty);                       // not counted: nothing moves
        $this->assertSame(1, DB::table('stock_movements')->where('order_id', $c->id)->where('reason', 'return_good')->count());
        $this->assertSame(3.0, (float) DB::table('return_items')->where('order_id', $c->id)->where('condition', 'kept')->sum('qty'));
        $this->assertSame(1.0, (float) DB::table('return_items')->where('order_id', $c->id)->whereIn('condition', ['damaged', 'missing'])->sum('qty'));
        $this->assertGreaterThan($notes, DB::table('app_notifications')->where('title', 'like', 'Return %')->count()); // the managers hear of the damage
        // Once only.
        $send([$i[$this->dates->id] => 'good', $i[$this->nuts->id] => 'good'])->assertStatus(422);
        $this->assertSame(8.0, $this->dates->fresh()->stock_qty);
        $this->get('/returns?tab=received')->assertSee($c->order_no)->assertSee('3 kept by the customer');

        // A fully returned parcel: nothing can be "kept" (the customer took nothing).
        $e = $this->booked('01855555555', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $this->packIt($e);
        $this->returned($e);
        $this->postJson("/returns/{$e->id}", ['items' => [DB::table('order_items')->where('order_id', $e->id)->value('id') => 'kept']])->assertStatus(422);
    }

    public function test_corner_cases_of_receiving_many_returns_at_once(): void
    {
        $this->actingAs($this->desk)->postJson('/products/stock/'.$this->dates->id, ['qty' => 20]);
        $make = fn (string $phone, array $items) => $this->booked($phone, $items);
        $a = $make('01811111111', [['variant_id' => $this->dates->id, 'qty' => 2], ['variant_id' => $this->nuts->id, 'qty' => 1]]);
        $b = $make('01822222222', [['variant_id' => $this->dates->id, 'qty' => 1.5]]);
        $c = $make('01833333333', [['variant_id' => $this->dates->id, 'qty' => 1]]); // will be partly delivered
        $d = $make('01844444444', [['variant_id' => $this->dates->id, 'qty' => 1]]); // delivered, not a return
        $e = $make('01855555555', [['variant_id' => $this->dates->id, 'qty' => 1]]); // taken in before
        $this->actingAs($this->packer);
        foreach ([$a, $b, $c, $d, $e] as $o) {
            $this->packIt($o);
        }
        $this->returned($a);
        $this->returned($b);
        $this->returned($e);
        DB::table('orders')->where('id', $c->id)->update(['status_id' => OrderStatus::idFor('partial_delivered')]);
        DB::table('orders')->where('id', $d->id)->update(['status_id' => OrderStatus::idFor('delivered')]);
        $this->postJson("/returns/{$e->id}", ['items' => [DB::table('order_items')->where('order_id', $e->id)->value('id') => 'damaged']])->assertOk();
        $before = $this->dates->fresh()->stock_qty;

        // Nothing picked, too many picked, a word in place of a number: refused, nothing moves.
        $this->post('/returns/receive-many', [])->assertSessionHasErrors('ids');
        $this->post('/returns/receive-many', ['ids' => range(1, 101)])->assertSessionHasErrors('ids');
        $this->post('/returns/receive-many', ['ids' => ['abc']])->assertSessionHasErrors('ids.0');
        $this->assertSame($before, $this->dates->fresh()->stock_qty);

        // Everything at once, with the same one twice and a number that is no order: only the two whole returns are taken in.
        $this->post('/returns/receive-many', ['ids' => [$a->id, $a->id, $b->id, $c->id, $d->id, $e->id, 999999]])
            ->assertSessionHas('success', '2 parcels received, every item good. 5 were left as they are.');
        $this->assertSame($before + 3.5, $this->dates->fresh()->stock_qty);     // 2 + 1.5, a part of a pack too
        $this->assertNull($this->nuts->fresh()->stock_qty);                      // not counted: nothing moves, and no error
        $this->assertSame(2, DB::table('return_items')->where('order_id', $a->id)->where('condition', 'good')->count());
        $this->assertNull($c->fresh()->return_received_at);                      // partly delivered: one by one
        $this->assertNull($d->fresh()->return_received_at);                      // not a return
        $this->assertSame(1, DB::table('return_items')->where('order_id', $e->id)->count()); // the damaged mark from before stays
        $this->assertDatabaseHas('order_notes', ['order_id' => $b->id, 'body' => 'Return received at the shop by Packer: 1.5 good, 0 damaged, 0 not in the parcel.']);
        // The list: the two are under Received, and only the partly delivered one is left to receive, with no tick box (nothing to pick).
        $this->get('/returns')->assertSee($c->order_no)->assertDontSee($a->order_no)->assertDontSee('Receive picked, all good');
        $this->get('/returns?tab=received')->assertSee($a->order_no)->assertSee($b->order_no);
    }

    public function test_a_returned_parcel_is_received_item_by_item_and_good_items_go_back_on_the_shelf(): void
    {
        $this->actingAs($this->desk)->postJson('/products/stock/'.$this->dates->id, ['qty' => 3]);
        $a = $this->booked('01811111111', [['variant_id' => $this->dates->id, 'qty' => 2], ['variant_id' => $this->nuts->id, 'qty' => 1]]);
        $this->actingAs($this->packer);
        $this->packIt($a);
        $this->assertSame(1.0, $this->dates->fresh()->stock_qty);
        $this->returned($a);

        // To receive lists it; a scan of its label finds it with its items.
        $this->get('/returns')->assertOk()->assertSee($a->order_no);
        $items = DB::table('order_items')->where('order_id', $a->id)->pluck('id', 'variant_id');
        $this->postJson('/returns/find', ['code' => $this->label($a)])->assertJson(['ok' => true])->assertJsonCount(2, 'order.items');

        // Every item must be marked; then Good goes back on the shelf, Damaged does not, and the managers hear of it.
        $this->postJson("/returns/{$a->id}", ['items' => [$items[$this->dates->id] => 'good']])->assertStatus(422);
        // Piece by piece: of the 2 dates, 1 good and 1 damaged; the numbers must add up.
        $this->postJson("/returns/{$a->id}", ['items' => [$items[$this->dates->id] => ['good' => 1], $items[$this->nuts->id] => 'damaged']])->assertStatus(422);
        $this->postJson("/returns/{$a->id}", ['items' => [$items[$this->dates->id] => ['good' => 1, 'kept' => 1], $items[$this->nuts->id] => 'damaged']])->assertStatus(422); // not a partial
        $this->postJson("/returns/{$a->id}", ['items' => [$items[$this->dates->id] => ['good' => 1, 'damaged' => 1], $items[$this->nuts->id] => 'damaged']])
            ->assertOk()->assertJson(['ok' => true]);
        $this->assertSame(2.0, $this->dates->fresh()->stock_qty);
        $this->assertNotNull($a->fresh()->return_received_at);
        $this->assertDatabaseHas('return_items', ['order_id' => $a->id, 'variant_id' => $this->nuts->id, 'condition' => 'damaged']);
        $this->assertDatabaseHas('order_notes', ['order_id' => $a->id, 'body' => 'Return received at the shop by Packer: 1 good, 2 damaged, 0 not in the parcel.']);
        $this->assertSame(1.0, (float) DB::table('return_items')->where('order_id', $a->id)->where('variant_id', $this->dates->id)->where('condition', 'damaged')->value('qty'));

        // Twice is refused; an order that was not returned is not taken in.
        $this->postJson('/returns/find', ['code' => $a->order_no])->assertJson(['ok' => false, 'level' => 'orange']);
        $this->postJson("/returns/{$a->id}", ['items' => [$items[$this->dates->id] => 'good', $items[$this->nuts->id] => 'good']])->assertStatus(422);
        $this->assertSame(2.0, $this->dates->fresh()->stock_qty);
        $b = $this->booked('01822222222', [['variant_id' => $this->nuts->id, 'qty' => 1]]);
        $this->postJson('/returns/find', ['code' => $b->order_no])->assertJson(['ok' => false, 'level' => 'red']);
        $this->get('/returns?tab=received')->assertSee($a->order_no)->assertSee('2 damaged');

        // Still not back after the setting's days: red, ask the courier.
        $this->returned($b, '-8 days');
        $this->get('/returns')->assertSee('Not back after 8 days');

        // The real reason is set from the Returns page; the report counts it, the loss and the damaged item.
        DB::table('order_items')->where('order_id', $a->id)->where('variant_id', $this->nuts->id)->update(['cost_price_snapshot' => 250]);
        DB::table('orders')->where('id', $a->id)->update(['return_charge' => 60]);
        $refused = (int) DB::table('status_reasons')->where('reason_type', 'return')->where('system_key', 'refused')->value('id');
        $this->actingAs($this->desk)->post("/returns/{$a->id}/reason", ['reason_id' => $refused])->assertSessionHas('success');
        $this->get('/returns-report')->assertOk()
            ->assertSee('Customer refused at door')->assertSee('Nuts')->assertSee($a->order_no)
            ->assertSee('৳310', false) // loss: courier ৳60 + damaged nuts ৳250
            ->assertSee('1 damaged');
        $this->actingAs($this->packer)->get('/returns-report')->assertForbidden();
    }

    public function test_a_partly_delivered_parcel_marks_what_the_customer_kept_and_no_alarm_goes_out(): void
    {
        $this->actingAs($this->desk)->postJson('/products/stock/'.$this->dates->id, ['qty' => 5]);
        $a = $this->booked('01833333333', [['variant_id' => $this->dates->id, 'qty' => 3]]);
        $this->actingAs($this->packer);
        $this->packIt($a);
        DB::table('orders')->where('id', $a->id)->update(['status_id' => OrderStatus::idFor('partial_delivered')]);
        $item = DB::table('order_items')->where('order_id', $a->id)->value('id');

        $this->postJson("/returns/{$a->id}", ['items' => [$item => ['kept' => 2, 'good' => 1]]])->assertOk();
        $this->assertSame(3.0, $this->dates->fresh()->stock_qty); // 5 - 3 packed + 1 back
        $this->assertSame(0, DB::table('app_notifications')->where('subject_id', $a->id)->where('title', 'like', '%damaged or missing%')->count());
        $this->get('/returns?tab=received')->assertSee('2 kept by the customer');
    }

    public function test_a_part_of_a_pack_is_counted_in_the_same_unit(): void
    {
        // 10 packs of dates sold; 0.9 of a pack came back good, the rest spoiled.
        $this->actingAs($this->desk)->postJson('/products/stock/'.$this->dates->id, ['qty' => 12]);
        $a = $this->booked('01844444444', [['variant_id' => $this->dates->id, 'qty' => 10]]);
        $this->actingAs($this->packer);
        $this->packIt($a);
        $this->returned($a);
        $item = DB::table('order_items')->where('order_id', $a->id)->value('id');

        $this->postJson("/returns/{$a->id}", ['items' => [$item => ['good' => 0.9, 'damaged' => 9]]])->assertStatus(422); // must add up to 10
        $this->postJson("/returns/{$a->id}", ['items' => [$item => ['good' => 0.9, 'damaged' => 9.1]]])->assertOk();
        $this->assertSame(2.9, $this->dates->fresh()->stock_qty);
        $this->assertSame(9.1, (float) DB::table('return_items')->where('order_id', $a->id)->where('condition', 'damaged')->value('qty'));

        // A count can be a part too, and under one whole pack it cannot fill an order.
        // Typed by a manager it is one yes of two (owner 2026-12-06), and the counter is told; the owner's count makes it out.
        $this->actingAs($this->manager())->postJson('/products/stock/'.$this->dates->id, ['qty' => 0.9])->assertOk()
            ->assertJson(['qty' => 0.9, 'status' => 'in_stock', 'message' => 'Stock out request sent. It stays in stock and still sells until two managers approve.']);
        $this->actingAs($this->desk)->postJson('/products/stock/'.$this->dates->id, ['qty' => 0.9])->assertOk()->assertJson(['qty' => 0.9, 'status' => 'out_of_stock', 'message' => null]);
    }

    public function test_a_box_to_open_is_settled_when_the_order_is_packed_again(): void
    {
        $this->actingAs($this->desk)->postJson('/products/stock/'.$this->dates->id, ['qty' => 5]);
        $a = $this->booked('01855555555', [['variant_id' => $this->dates->id, 'qty' => 2]]);
        $this->actingAs($this->packer);
        $this->packIt($a);
        $this->assertSame(3.0, $this->dates->fresh()->stock_qty);

        // Taken back after packing, then booked and packed again before anyone opened the old box (the same box went out).
        DB::table('orders')->where('id', $a->id)->update(['unpack_needed_at' => now(), 'unpack_packer_id' => $this->packer->id, 'status_id' => OrderStatus::idFor('ready_for_packaging'), 'packer_id' => null, 'packed_at' => null]);
        $this->packIt($a->fresh());
        $this->assertNull($a->fresh()->unpack_needed_at);
        $this->assertSame(3.0, $this->dates->fresh()->stock_qty); // taken once, not twice

        // Even if an old entry were left, Unpacked on a parcel that is on its way puts nothing back.
        DB::table('orders')->where('id', $a->id)->update(['unpack_needed_at' => now()]);
        app(DeskService::class)->markUnpacked($a->fresh(), $this->packer);
        $this->assertSame(3.0, $this->dates->fresh()->stock_qty);
        $this->assertNull($a->fresh()->unpack_needed_at);
    }

    public function test_a_label_typed_by_hand_is_marked_and_earns_no_packing_point(): void
    {
        (new PointsSeeder)->run();
        $a = $this->booked('01866666666', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $b = $this->booked('01877777777', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $this->actingAs($this->packer);
        $items = fn (Order $o) => DB::table('order_items')->where('order_id', $o->id)->pluck('id')->all();

        // The card no longer shows the code to type.
        $this->getJson("/packaging/orders/{$a->id}")->assertOk();
        // Typed by hand: it opens, is logged as by hand, and packing it earns no point.
        $this->postJson('/packaging/scan', ['code' => $this->label($a), 'via' => 'typed'])->assertJson(['ok' => true]);
        $this->assertSame(1, (int) DB::table('scan_logs')->where('order_id', $a->id)->where('result', 'ok')->value('manual'));
        $this->postJson("/packaging/orders/{$a->id}/pack", ['items' => $items($a)])->assertJson(['ok' => true]);
        // Scanned: the usual point.
        $this->postJson('/packaging/scan', ['code' => $this->label($b), 'via' => 'scanner'])->assertJson(['ok' => true]);
        $this->postJson("/packaging/orders/{$b->id}/pack", ['items' => $items($b)])->assertJson(['ok' => true]);

        $points = fn (Order $o) => DB::table('point_ledger')->where('user_id', $this->packer->id)->where('order_id', $o->id)->count();
        $this->assertSame(0, $points($a));
        $this->assertSame(1, $points($b));
    }

    public function test_the_customer_note_reaches_the_packer_without_any_phone_number(): void
    {
        $order = $this->booked('01712345651', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $order->forceFill(['customer_note' => 'Gift wrap please, call 01812345678 before delivery'])->save();
        $this->actingAs($this->packer)->getJson('/packaging/orders/'.$order->id)->assertOk()
            ->assertJsonFragment(['note' => 'Gift wrap please, call [phone] before delivery']);
        $this->get(route('packaging.labels'));
        $run = DB::table('shipment_labels')->where('order_id', $order->id)->value('print_run');
        $this->get(route('packaging.sheet', ['run' => $run]))->assertSee('Gift wrap please')->assertDontSee('01812345678');
    }

    public function test_todays_sheet_lists_every_order_of_the_day_with_its_items_and_totals(): void
    {
        $a = $this->booked('01712345661', [['variant_id' => $this->dates->id, 'qty' => 2], ['variant_id' => $this->nuts->id, 'qty' => 1]]);
        $b = $this->booked('01712345662', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $this->actingAs($this->packer);
        $this->packIt($a);
        $this->get('/packaging')->assertDontSee("Today's sheet"); // A4 off for now: the page below still works for when the shop has an A4 printer
        $this->get(route('packaging.sheet', ['today' => 1]))->assertOk()->assertSee("Today's packing sheet")
            ->assertSeeInOrder([$a->order_no, 'Dates', 'Nuts', $b->order_no, 'Dates'])
            ->assertSeeInOrder(['Total', '2', 'Packed', '1', 'Still to pack', '1']);
    }

    public function test_an_order_held_after_reaching_the_packers_tells_them_and_shows_in_on_hold(): void
    {
        $order = $this->booked('01712345671', [['variant_id' => $this->dates->id, 'qty' => 1]]);
        $reason = DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'customer_wait')->value('id');
        app(OrderStateMachine::class)->transition($order->fresh(), 'hold', $this->desk, 'user', $reason, 'Customer travelling');
        $order->forceFill(['hold_note' => 'Back on Sunday'])->save();

        $this->assertDatabaseHas('app_notifications', ['user_id' => $this->packer->id, 'title' => $order->order_no.' on hold: set the parcel aside, do not send']);
        $this->actingAs($this->desk)->get('/packaging')->assertSee('On hold');
        $this->actingAs($this->packer);
        $this->get('/packaging?show=hold')->assertOk()->assertSee($order->order_no)->assertSee($this->label($order))->assertSee('Customer asked to wait')
            ->assertSee('Back on Sunday')->assertSee('Do not send it');
        $this->get('/packaging')->assertDontSee('Set the parcel aside');
    }
}
