<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Catalog\ProductService;
use App\Services\Catalog\StockService;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderStateMachine;
use App\Services\PermissionService;
use App\Services\Reports\SalesReport;
use App\Support\Units;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\CustomerSeeder;
use Database\Seeders\OrderConfigSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Custom size (owner 2026-12-01): any product, any order, another amount than the listed size, in any unit, with the
 * price typed by whoever makes or edits the order. Stock, cost, weight and the reports must follow.
 */
class CustomSizeTest extends TestCase
{
    use RefreshDatabase;

    private User $agent;

    private User $second;

    private ProductVariant $dates;   // a 250 g pack, listed at 500

    private ProductVariant $biscuit; // sold by the piece, no size, listed at 20

    private ProductVariant $oil;     // a 1 litre bottle, listed at 300

    private ProductVariant $loose;   // sold by the gram, 2 a gram

    protected function setUp(): void
    {
        parent::setUp();
        (new CatalogSeeder)->run();
        (new CustomerSeeder)->run();
        (new OrderConfigSeeder)->run();
        Artisan::call('notifications:sync');
        OrderStatus::forget();
        $role = $this->role(['orders.view' => 'own', 'orders.create', 'orders.edit'], [], 'Moderator')->id;
        $this->agent = User::factory()->create(['name' => 'Rasel']);
        $this->second = User::factory()->create(['name' => 'Esha']);
        $this->agent->roles()->attach($role);
        // The second person may open anyone's order (a senior moderator), still without the right to approve prices.
        $this->second->roles()->attach($this->role(['orders.view' => 'all', 'orders.create', 'orders.edit'], [], 'Senior moderator')->id);
        app(PermissionService::class)->bump();
        Product::factory()->withVariant(500, ['sku' => 'DATE250', 'weight_g' => 260, 'size_qty' => 250, 'size_unit' => 'g', 'cost_price' => 300])->create(['name' => 'Dates 250g']);
        Product::factory()->withVariant(20, ['sku' => 'BISC', 'weight_g' => 50, 'size_unit' => 'pc', 'cost_price' => 12])->create(['name' => 'Biscuit']);
        Product::factory()->withVariant(300, ['sku' => 'OIL1L', 'weight_g' => 1000, 'size_qty' => 1000, 'size_unit' => 'ml'])->create(['name' => 'Oil 1 L']);
        Product::factory()->withVariant(2, ['sku' => 'LOOSE', 'unit' => 'g'])->create(['name' => 'Loose nuts']);
        // Sizes and costs straight on the rows (the factory fills only what the product form's own fields allow).
        foreach (['DATE250' => [250, 'g', 300], 'BISC' => [null, 'pc', 12], 'OIL1L' => [1000, 'ml', null], 'LOOSE' => [null, null, null]] as $sku => [$size, $unit, $cost]) {
            DB::table('product_variants')->where('sku', $sku)->update(['size_qty' => $size, 'size_unit' => $unit, 'cost_price' => $cost]);
        }
        [$this->dates, $this->biscuit, $this->oil, $this->loose] = array_map(fn ($s) => ProductVariant::firstWhere('sku', $s), ['DATE250', 'BISC', 'OIL1L', 'LOOSE']);
    }

    private function store(array $items, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->agent)->post('/orders', ['channel' => 'messenger', 'ad_source' => 'organic', 'phone' => '0171'.random_int(1000000, 9999999), 'name' => 'T5 TEST', 'address_line' => 'Road 1',
            'zone_id' => DB::table('delivery_zones')->where('system_key', 'inside_dhaka')->value('id'), 'items' => $items]);
    }

    private function line(Order|int $order, ProductVariant $v): object
    {
        return DB::table('order_items')->where('order_id', is_int($order) ? $order : $order->id)->where('variant_id', $v->id)->first();
    }

    private function last(): Order
    {
        return Order::orderByDesc('id')->firstOrFail();
    }

    public function test_the_sum_from_a_custom_amount_to_the_items_own_unit(): void
    {
        $q = fn (float $n, string $u, ProductVariant $v, array $packs = []) => Units::customQty($n, $u, $v, $packs);
        // A weight out of a pack with a size: bigger, smaller, the same, odd.
        $this->assertSame([12.0, 0.4, 1.0, 4.0, 0.004, 0.28], [$q(3, 'kg', $this->dates), $q(100, 'g', $this->dates), $q(250, 'g', $this->dates), $q(1, 'kg', $this->dates), $q(1, 'g', $this->dates), $q(70, 'g', $this->dates)]);
        // A volume out of a bottle.
        $this->assertSame([0.25, 2.0, 0.005], [$q(250, 'ml', $this->oil), $q(2, 'l', $this->oil), $q(5, 'ml', $this->oil)]);
        // Pieces, a dozen, and packs the product knows: by the piece, and by weight.
        $this->assertSame([3.0, 12.0, 30.0, 24.0, 48.0], [$q(3, 'pcs', $this->biscuit), $q(1, 'dozen', $this->biscuit), $q(2.5, 'dozen', $this->biscuit), $q(1, 'box', $this->biscuit, ['box' => ['qty' => 24, 'of' => 'pcs']]), $q(2, 'box', $this->biscuit, ['box' => ['qty' => 24, 'of' => 'pcs']])]);
        $this->assertSame([100.0, 20.0, 2.0], [$q(1, 'bag', $this->dates, ['bag' => ['qty' => 25, 'of' => 'kg']]), $q(1, 'box', $this->dates, ['box' => ['qty' => 5000, 'of' => 'g']]), $q(2, 'packet', $this->dates, ['packet' => ['qty' => 1, 'of' => 'pcs']])]);
        // An item sold by the gram: grams stay grams, a kilo is a thousand of them.
        $this->assertSame([250.0, 2000.0, 0.5], [$q(250, 'g', $this->loose), $q(2, 'kg', $this->loose), $q(0.5, 'g', $this->loose)]);
        // "3 kg" and "3000 g" are the same thing, to the gram.
        $this->assertSame($q(3, 'kg', $this->dates), $q(3000, 'g', $this->dates));
        $this->assertSame(['3 kg', '250 g', '1 box', '2.5 dozen', '0.5 litre'], [Units::customLabel(3, 'kg'), Units::customLabel(250, 'g'), Units::customLabel(1, 'box'), Units::customLabel(2.5, 'dozen'), Units::customLabel(0.5, 'l')]);

        // What cannot be: a pack nobody described, a weight of a thing with no size, a weight of a liquid, pieces of a thing sold by weight, too little, an unknown unit.
        foreach ([[1, 'box', $this->biscuit, []], [1, 'carton', $this->dates, ['box' => ['qty' => 24, 'of' => 'pcs']]], [100, 'g', $this->biscuit, []], [100, 'g', $this->oil, []], [100, 'ml', $this->dates, []],
            [2, 'pcs', $this->loose, []], [1, 'dozen', $this->loose, []], [0.0001, 'g', $this->dates, []], [1, 'bucket', $this->dates, []], [1, 'box', $this->dates, ['box' => ['qty' => 0, 'of' => 'pcs']]],
            [1, 'box', $this->dates, ['box' => ['qty' => 5, 'of' => 'stone']]], [1, 'box', $this->dates, ['box' => ['qty' => 5, 'of' => 'l']]]] as [$n, $u, $v, $packs]) {
            try {
                $q($n, $u, $v, $packs);
                $this->fail("accepted: {$n} {$u} of {$v->sku}");
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function test_a_custom_line_on_a_new_order_keeps_stock_cost_weight_and_reports_right_and_names_who_set_it(): void
    {
        // 3 kg of dates listed as 250 g at 500 (listed: 6,000), sold at 2,000, lower on purpose: taken, never refused.
        $this->store([['variant_id' => $this->dates->id, 'qty' => 1, 'custom' => 1, 'custom_qty' => 3, 'custom_unit' => 'kg', 'custom_price' => 2000]])->assertSessionHasNoErrors()->assertRedirect();
        $o = $this->last();
        $l = $this->line($o, $this->dates);
        $this->assertSame([12.0, 2000.0, 'pcs', 3.0, 'kg', $this->agent->id], [(float) $l->qty, (float) $l->line_total, $l->unit, (float) $l->custom_qty, $l->custom_unit, (int) $l->custom_by]);
        $this->assertSame('Dates 250g · 3 kg (custom)', $l->name_snapshot);
        $this->assertEqualsWithDelta(2000.0, round((float) $l->qty * (float) $l->unit_price - (float) $l->line_discount, 2), 0.001);
    }

    public function test_a_size_variant_gives_its_place_in_the_name_to_the_custom_amount(): void
    {
        // A variant that is only a size (owner 2026-12-03, "Jordan Special Dates · 1kg · 250 g"): the custom amount takes its
        // place. A variant that is not a size stays. The edit form still shows the item as listed (with its size).
        DB::table('product_variants')->where('id', $this->dates->id)->update(['name' => '1kg']);
        $this->store([['variant_id' => $this->dates->id, 'qty' => 1, 'custom' => 1, 'custom_qty' => 250, 'custom_unit' => 'g', 'custom_price' => 300]])->assertSessionHasNoErrors();
        $sized = $this->last();
        $this->assertSame('Dates 250g · 250 g (custom)', $this->line($sized, $this->dates)->name_snapshot);
        $this->actingAs($this->agent)->get(route('orders.edit', $sized))->assertOk()->assertSee('1kg', false); // only the listed item's label carries it
        DB::table('product_variants')->where('id', $this->dates->id)->update(['name' => 'Ajwa']);
        $this->store([['variant_id' => $this->dates->id, 'qty' => 1, 'custom' => 1, 'custom_qty' => 250, 'custom_unit' => 'g', 'custom_price' => 300]])->assertSessionHasNoErrors();
        $this->assertSame('Dates 250g · Ajwa · 250 g (custom)', $this->line($this->last(), $this->dates)->name_snapshot);
    }

    public function test_a_size_the_product_name_already_says_is_saved_once_and_old_lines_are_tidied(): void
    {
        // Owner 2026-12-18: "Kunafa Bar – 100g · 100g". A new order saves the name once.
        DB::table('product_variants')->where('id', $this->dates->id)->update(['name' => '250 gm']);
        $this->store([['variant_id' => $this->dates->id, 'qty' => 1]])->assertSessionHasNoErrors()->assertRedirect();
        $new = $this->last();
        $this->assertSame('Dates 250g', $this->line($new, $this->dates)->name_snapshot);

        // Lines saved before: the size twice is tidied; a line whose product was renamed since, or a custom one, keeps its name.
        $this->store([['variant_id' => $this->dates->id, 'qty' => 1]])->assertRedirect();
        $twice = $this->last();
        DB::table('order_items')->where('order_id', $twice->id)->update(['name_snapshot' => 'Dates 250g · 250 gm']);
        DB::table('order_items')->where('order_id', $new->id)->update(['name_snapshot' => 'Old Dates 250g · 250 gm']);
        (require database_path('migrations/2026_12_18_100000_tidy_item_names_with_size_twice.php'))->up();
        $this->assertSame('Dates 250g', $this->line($twice, $this->dates)->name_snapshot);
        $this->assertSame('Old Dates 250g · 250 gm', $this->line($new, $this->dates)->name_snapshot);

        // A size the name does not say is still written.
        DB::table('product_variants')->where('id', $this->biscuit->id)->update(['name' => '10pcs']);
        $this->store([['variant_id' => $this->biscuit->id, 'qty' => 1]])->assertRedirect();
        $this->assertSame('Biscuit · 10pcs', $this->line($this->last(), $this->biscuit)->name_snapshot);
    }

    public function test_a_custom_line_adds_up_reports_and_stock(): void
    {
        $this->store([['variant_id' => $this->dates->id, 'qty' => 1, 'custom' => 1, 'custom_qty' => 3, 'custom_unit' => 'kg', 'custom_price' => 2000]])->assertSessionHasNoErrors()->assertRedirect();
        $o = $this->last();
        $l = $this->line($o, $this->dates);
        $this->assertEqualsWithDelta(2000.0, round((float) $l->qty * (float) $l->unit_price - (float) $l->line_discount, 2), 0.001); // the line adds up to the paisa
        $this->assertSame(12 * 260, (int) $l->weight_g);                           // 12 packs of 260 g for the delivery charge
        $this->assertSame(2000.0, (float) $o->subtotal - (float) $o->discount_total);
        $this->assertSame((float) $o->grand_total, 2000.0 + (float) $o->delivery_charge);
        $this->assertDatabaseHas('order_notes', ['order_id' => $o->id, 'body' => 'Custom size by Rasel: Dates 250g · 3 kg (custom), price ৳2,000.00.']);

        // Stock is counted in packs of 250 g: packing takes 12 of them; the report says 3 kg; cost is 12 packs' cost.
        DB::table('product_variants')->where('id', $this->dates->id)->update(['stock_qty' => 100]);
        $stock = app(StockService::class);
        $this->assertSame([$this->dates->id => 12.0], array_map('floatval', $stock->itemsOf($o)));
        $stock->settleOrder($o, $stock->itemsOf($o), 'packed', $this->agent);
        $this->assertSame(88.0, (float) $this->dates->fresh()->stock_qty);
        $sm = app(OrderStateMachine::class);
        $sm->transition($o->fresh(), 'record_verified', null, 'rule');
        $sm->transition($o->fresh(), 'confirmed', $this->agent);
        $s = app(SalesReport::class)->summary(today()->toDateString(), today()->toDateString())['confirmed'];
        $this->assertSame([1, 2000.0 + (float) $o->delivery_charge, 3000.0], [$s['orders'], (float) $s['money'], (float) $s['grams']]);
        $this->assertSame(300.0, (float) $this->line($o, $this->dates)->cost_price_snapshot); // per pack: 12 x 300 = 3,600 of cost
        $this->actingAs($this->owner())->get('/desk?order='.$o->id)->assertOk()->assertSee('3 kg (custom)')->assertSee('by Rasel');
    }

    public function test_corner_cases_of_custom_lines_on_a_new_order(): void
    {
        // Less than the pack (100 g of 250 g), a price that cannot be split to the paisa, a liquid, a dozen, an item sold by the gram: all at once.
        $this->store([
            ['variant_id' => $this->dates->id, 'qty' => 1, 'custom' => 1, 'custom_qty' => 100, 'custom_unit' => 'g', 'custom_price' => 215],
            ['variant_id' => $this->oil->id, 'qty' => 1, 'custom' => 1, 'custom_qty' => 333, 'custom_unit' => 'ml', 'custom_price' => 100],
            ['variant_id' => $this->biscuit->id, 'qty' => 1, 'custom' => 1, 'custom_qty' => 1, 'custom_unit' => 'dozen', 'custom_price' => 200],
            ['variant_id' => $this->loose->id, 'qty' => 1, 'custom' => 1, 'custom_qty' => 1.5, 'custom_unit' => 'kg', 'custom_price' => 2500],
        ])->assertSessionHasNoErrors();
        $o = $this->last();
        $this->assertSame([0.4, 0.333, 12.0, 1500.0], array_map(fn ($v) => (float) $this->line($o, $v)->qty, [$this->dates, $this->oil, $this->biscuit, $this->loose]));
        foreach ([[$this->dates, 215.0], [$this->oil, 100.0], [$this->biscuit, 200.0], [$this->loose, 2500.0]] as [$v, $price]) {
            $l = $this->line($o, $v);
            $this->assertSame($price, (float) $l->line_total);
            $this->assertEqualsWithDelta($price, round((float) $l->qty * (float) $l->unit_price - (float) $l->line_discount, 2), 0.001, $v->sku);
            $this->assertLessThan((float) $l->qty * 0.01 + 0.001, (float) $l->line_discount, $v->sku); // only the paisa of rounding (under a paisa an item), never a real discount
        }
        $this->assertSame(215.0 + 100 + 200 + 2500, round((float) $o->subtotal - (float) $o->discount_total, 2));
        $this->assertSame(1500, (int) $this->line($o, $this->loose)->weight_g); // 1.5 kg weighs 1.5 kg

        // A box nobody described: refused with a plain word, nothing saved. Told once on the order: saved on the product and used from then on.
        $n = Order::count();
        $this->store([['variant_id' => $this->biscuit->id, 'qty' => 1, 'custom' => 1, 'custom_qty' => 1, 'custom_unit' => 'box', 'custom_price' => 400]])->assertSessionHasErrors('items');
        $this->assertSame($n, Order::count());
        $this->store([['variant_id' => $this->biscuit->id, 'qty' => 1, 'custom' => 1, 'custom_qty' => 2, 'custom_unit' => 'box', 'custom_price' => 800, 'pack_qty' => 24, 'pack_of' => 'pcs']])->assertSessionHasNoErrors();
        $this->assertSame(48.0, (float) $this->line($this->last(), $this->biscuit)->qty);
        $this->assertEquals(['box' => ['qty' => 24, 'of' => 'pcs']], Product::find($this->biscuit->product_id)->packs);
        $this->store([['variant_id' => $this->biscuit->id, 'qty' => 1, 'custom' => 1, 'custom_qty' => 1, 'custom_unit' => 'box', 'custom_price' => 400]])->assertSessionHasNoErrors();
        $this->assertSame(24.0, (float) $this->line($this->last(), $this->biscuit)->qty);

        // Refused, each with nothing saved: no price, no unit, no amount, a minus price, a unit that is not one, a weight of a thing with no size, a weight of a liquid.
        $n = Order::count();
        foreach ([
            ['custom_qty' => 3, 'custom_unit' => 'kg'],
            ['custom_qty' => 3, 'custom_price' => 100],
            ['custom_unit' => 'kg', 'custom_price' => 100],
            ['custom_qty' => 0, 'custom_unit' => 'kg', 'custom_price' => 100],
            ['custom_qty' => 3, 'custom_unit' => 'kg', 'custom_price' => -5],
            ['custom_qty' => 3, 'custom_unit' => 'bucket', 'custom_price' => 100],
        ] as $bad) {
            $this->store([['variant_id' => $this->dates->id, 'qty' => 1, 'custom' => 1] + $bad])->assertSessionHasErrors();
        }
        $this->store([['variant_id' => $this->biscuit->id, 'qty' => 1, 'custom' => 1, 'custom_qty' => 100, 'custom_unit' => 'g', 'custom_price' => 50]])->assertSessionHasErrors('items');
        $this->store([['variant_id' => $this->oil->id, 'qty' => 1, 'custom' => 1, 'custom_qty' => 100, 'custom_unit' => 'g', 'custom_price' => 50]])->assertSessionHasErrors('items');
        $this->assertSame($n, Order::count());

        // A price of nothing (a free sample) is a price: taken. An item gone out of stock is still refused, custom or not.
        $this->store([['variant_id' => $this->dates->id, 'qty' => 1, 'custom' => 1, 'custom_qty' => 50, 'custom_unit' => 'g', 'custom_price' => 0]])->assertSessionHasNoErrors();
        $this->assertSame(0.0, (float) $this->line($this->last(), $this->dates)->line_total);
        DB::table('product_variants')->where('id', $this->oil->id)->update(['availability_status' => 'out_of_stock']);
        $this->store([['variant_id' => $this->oil->id, 'qty' => 1, 'custom' => 1, 'custom_qty' => 250, 'custom_unit' => 'ml', 'custom_price' => 90]])->assertSessionHasErrors('items');

        // A line that is not custom still cannot carry a typed price from a moderator: the listed price stands.
        $this->store([['variant_id' => $this->dates->id, 'qty' => 2, 'unit_price' => 1, 'custom_price' => 1, 'custom_qty' => 3, 'custom_unit' => 'kg']])->assertSessionHasNoErrors();
        $l = $this->line($this->last(), $this->dates);
        $this->assertSame([2.0, 500.0, 1000.0, null], [(float) $l->qty, (float) $l->unit_price, (float) $l->line_total, $l->custom_unit]);
        // The form itself has the box to tick.
        $this->get('/orders/create')->assertOk()->assertSee('Custom size')->assertSee('Price of this line')->assertSee('Check the price carefully before you set it.');
    }

    public function test_corner_cases_of_customising_an_order_that_exists_and_who_stays_responsible(): void
    {
        $this->store([['variant_id' => $this->dates->id, 'qty' => 2], ['variant_id' => $this->biscuit->id, 'qty' => 5]])->assertSessionHasNoErrors();
        $o = $this->last();
        $reason = (int) DB::table('status_reasons')->where('reason_type', 'amendment')->where('system_key', 'customer_request')->value('id');
        $amend = fn (array $items, User $as) => $this->actingAs($as)->post("/orders/{$o->id}/amend", ['lock_version' => $o->fresh()->lock_version, 'reason_id' => $reason,
            'items' => $items, 'ship_name' => 'T5 TEST', 'ship_phone' => $o->ship_phone, 'ship_address' => 'Road 1'])->assertRedirect();
        $biscuit = ['variant_id' => $this->biscuit->id, 'qty' => 5];

        // The customer wants 600 g in place of the two packs: the moderator customises the line and types the price.
        $amend([['variant_id' => $this->dates->id, 'qty' => 2, 'custom' => 1, 'custom_qty' => 600, 'custom_unit' => 'g', 'custom_price' => 1150], $biscuit], $this->agent)->assertSessionHasNoErrors();
        $l = $this->line($o, $this->dates);
        $this->assertSame([2.4, 1150.0, 'g', $this->agent->id], [(float) $l->qty, (float) $l->line_total, $l->custom_unit, (int) $l->custom_by]);
        $this->assertSame(100.0, (float) $this->line($o, $this->biscuit)->line_total); // the other line is as it was
        $this->assertSame(1250.0, round((float) $o->fresh()->subtotal - (float) $o->fresh()->discount_total, 2));
        // The edit page opens with the line ticked as custom and its numbers there.
        $this->actingAs($this->agent)->get("/orders/{$o->id}/edit")->assertOk()->assertSee('Custom size')->assertSee('custom'.chr(92).'u0022:true', false)->assertSee('custom_price'.chr(92).'u0022:1150', false);

        // Someone else saves the order again and leaves that line alone (changes the biscuits): the line stays the first person's.
        $amend([['variant_id' => $this->dates->id, 'qty' => 2.4, 'custom' => 1, 'custom_qty' => 600, 'custom_unit' => 'g', 'custom_price' => 1150], ['variant_id' => $this->biscuit->id, 'qty' => 6]], $this->second)->assertSessionHasNoErrors();
        $this->assertSame($this->agent->id, (int) $this->line($o, $this->dates)->custom_by);
        // They change its price: it is theirs now.
        $amend([['variant_id' => $this->dates->id, 'qty' => 2.4, 'custom' => 1, 'custom_qty' => 600, 'custom_unit' => 'g', 'custom_price' => 1000], ['variant_id' => $this->biscuit->id, 'qty' => 6]], $this->second)->assertSessionHasNoErrors();
        $l = $this->line($o, $this->dates);
        $this->assertSame([$this->second->id, 1000.0], [(int) $l->custom_by, (float) $l->line_total]);
        // And the amount: theirs too.
        $amend([['variant_id' => $this->dates->id, 'qty' => 2.4, 'custom' => 1, 'custom_qty' => 1, 'custom_unit' => 'kg', 'custom_price' => 1000], ['variant_id' => $this->biscuit->id, 'qty' => 6]], $this->agent)->assertSessionHasNoErrors();
        $l = $this->line($o, $this->dates);
        $this->assertSame([$this->agent->id, 4.0, 'Dates 250g · 1 kg (custom)'], [(int) $l->custom_by, (float) $l->qty, $l->name_snapshot]);

        // Custom taken off: the line is an ordinary one again, at the listed price, with nobody's name on it.
        $amend([['variant_id' => $this->dates->id, 'qty' => 3], ['variant_id' => $this->biscuit->id, 'qty' => 6]], $this->agent)->assertSessionHasNoErrors();
        $l = $this->line($o, $this->dates);
        $this->assertSame([3.0, 500.0, 1500.0, null, null, 'Dates 250g'], [(float) $l->qty, (float) $l->unit_price, (float) $l->line_total, $l->custom_unit, $l->custom_by, $l->name_snapshot]);

        // A bad custom line on an edit changes nothing on the order.
        $before = DB::table('order_items')->where('order_id', $o->id)->get()->toArray();
        $amend([['variant_id' => $this->dates->id, 'qty' => 3, 'custom' => 1, 'custom_qty' => 3, 'custom_unit' => 'kg'], ['variant_id' => $this->biscuit->id, 'qty' => 6]], $this->agent)->assertSessionHasErrors();
        $this->assertEquals($before, DB::table('order_items')->where('order_id', $o->id)->get()->toArray());

        // A website order: its lines came with the website's prices; a moderator customises one of them the same way.
        $web = app(OrderService::class)->create(['channel' => 'web', 'external_ref' => '900001', 'phone' => '01712000009', 'name' => 'T5 TEST', 'address_line' => 'R',
            'items' => [['variant_id' => $this->oil->id, 'qty' => 1, 'unit_price' => 280]]], null, 'webhook');
        $this->assertSame(280.0, (float) $this->line($web, $this->oil)->unit_price);
        // Nobody has taken it yet: a moderator cannot change it (the desk's own rule), custom or not.
        $send = fn (User $as, float $ml, float $price) => $this->actingAs($as)->post("/orders/{$web->id}/amend", ['lock_version' => $web->fresh()->lock_version, 'reason_id' => $reason,
            'items' => [['variant_id' => $this->oil->id, 'qty' => 1, 'custom' => 1, 'custom_qty' => $ml, 'custom_unit' => 'ml', 'custom_price' => $price]],
            'ship_name' => 'T5 TEST', 'ship_phone' => '01712000009', 'ship_address' => 'R']);
        $send($this->agent, 100, 1)->assertForbidden();
        $this->assertSame(280.0, (float) $this->line($web, $this->oil)->line_total);
        // The one working on it customises it.
        DB::table('orders')->where('id', $web->id)->update(['moderator_id' => $this->agent->id]);
        $send($this->agent, 500, 160)->assertRedirect()->assertSessionHasNoErrors();
        $l = $this->line($web, $this->oil);
        $this->assertSame([0.5, 160.0, 'Oil 1 L · 500 ml (custom)', $this->agent->id], [(float) $l->qty, (float) $l->line_total, $l->name_snapshot, (int) $l->custom_by]);
        $this->assertSame(160.0 + (float) $web->fresh()->delivery_charge, (float) $web->fresh()->grand_total);
    }

    public function test_packs_are_set_on_the_product_and_stay_in_the_crm(): void
    {
        $owner = $this->owner();
        $p = Product::find($this->biscuit->product_id);
        $svc = app(ProductService::class);
        // Only what makes sense is kept: a known pack, an amount above nothing, a known measure.
        $svc->saveProduct($p, ['name' => $p->name, 'packs' => ['box' => ['qty' => '24', 'of' => 'pcs'], 'carton' => ['qty' => '', 'of' => 'pcs'], 'bag' => ['qty' => 5, 'of' => 'stone'],
            'bucket' => ['qty' => 9, 'of' => 'pcs'], 'jar' => ['qty' => -1, 'of' => 'g'], 'bottle' => ['qty' => 0.5, 'of' => 'l']]], $owner->id);
        $this->assertEquals(['box' => ['qty' => 24, 'of' => 'pcs'], 'bottle' => ['qty' => 0.5, 'of' => 'l']], $p->fresh()->packs);
        // Every row emptied: no packs at all. A save that does not speak of packs leaves them alone.
        $svc->saveProduct($p->fresh(), ['name' => $p->name], $owner->id);
        $this->assertNotNull($p->fresh()->packs);
        $svc->saveProduct($p->fresh(), ['name' => $p->name, 'packs' => ['box' => ['qty' => '', 'of' => 'pcs']]], $owner->id);
        $this->assertNull($p->fresh()->packs);
        // The product form shows the rows; the order form's product search carries what a custom size needs.
        $this->actingAs($owner)->get(route('products.edit', $p->id))->assertOk()->assertSee('Packs of this product')->assertSee('1 box =');
        $svc->saveProduct($p->fresh(), ['name' => $p->name, 'packs' => ['box' => ['qty' => 24, 'of' => 'pcs']]], $owner->id);
        $found = collect($this->getJson(route('products.search', ['q' => 'Biscuit']))->assertOk()->json())->firstWhere('value', $this->biscuit->id);
        $this->assertEquals(['qty' => 24, 'of' => 'pcs'], $found['packs']['box']);
        $dates = collect($this->getJson(route('products.search', ['q' => 'Dates']))->json())->firstWhere('value', $this->dates->id);
        $this->assertSame([250.0, 'g'], [(float) $dates['size_qty'], $dates['size_unit']]);
    }
}
