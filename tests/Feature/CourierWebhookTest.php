<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Courier\BookingService;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderStateMachine;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\CustomerSeeder;
use Database\Seeders\NotificationSeeder;
use Database\Seeders\OrderConfigSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CourierWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'sf-token';

    private Order $order;

    private string $cn;

    protected function setUp(): void
    {
        parent::setUp();
        // Issues go to the moderator only inside their shift: run at a working hour, not whenever the suite runs.
        $this->travelTo(now()->next('Sunday')->setTime(12, 0));
        (new CatalogSeeder)->run();
        (new CustomerSeeder)->run();
        (new OrderConfigSeeder)->run();
        (new RoleSeeder)->run();
        (new NotificationSeeder)->run();
        OrderStatus::forget();
        config(['courier.steadfast.webhook_token' => self::TOKEN]);

        Product::factory()->withVariant(900)->create();
        $owner = $this->owner();
        $order = app(OrderService::class)->create([
            'channel' => 'messenger', 'phone' => '01712345678', 'name' => 'Karim', 'address_line' => 'Road 1',
            'items' => [['variant_id' => ProductVariant::first()->id, 'qty' => 1]],
        ], $owner);
        $sm = app(OrderStateMachine::class);
        $sm->transition($order, 'record_verified', null, 'rule');
        $sm->transition($order, 'confirmed', $owner);
        app(BookingService::class)->book([$order->id], $owner);
        $this->order = $order->fresh();
        $this->cn = DB::table('shipments')->where('order_id', $order->id)->value('consignment_id');
    }

    private function hook(array $payload, string $token = self::TOKEN)
    {
        return $this->withToken($token)->postJson('/webhooks/steadfast', $payload);
    }

    private function key(): string
    {
        return OrderStatus::map()[$this->order->fresh()->status_id]['key'];
    }

    public function test_delivered_webhook_finishes_the_order_and_counts_for_the_customer(): void
    {
        $this->hook(['notification_type' => 'delivery_status', 'consignment_id' => (int) $this->cn, 'invoice' => $this->order->order_no,
            'status' => 'delivered', 'cod_amount' => 1000, 'delivery_charge' => 60, 'tracking_message' => 'Delivered to customer'])
            ->assertOk()->assertJson(['status' => 'received']);

        $this->assertSame('delivered', $this->key());
        $events = DB::table('order_events')->where('order_id', $this->order->id)->where('source', 'webhook')->pluck('to_status_id')
            ->map(fn ($id) => OrderStatus::map()[$id]['key'])->all();
        $this->assertSame(['in_transit', 'delivered'], $events); // handover scan was skipped: noted, not stuck
        $this->assertSame(1, Customer::first()->delivered_count);
        $shipment = DB::table('shipments')->where('order_id', $this->order->id)->first();
        $this->assertEquals(60, (float) $shipment->delivery_charge);
        $this->assertNotNull($shipment->final_at);
        $this->assertNotNull(DB::table('courier_events')->value('processed_at'));
    }

    public function test_another_parcel_made_at_the_courier_with_our_invoice_does_not_change_our_parcel(): void
    {
        $this->hook(['notification_type' => 'delivery_status', 'consignment_id' => (int) $this->cn, 'invoice' => $this->order->order_no,
            'status' => 'delivered', 'cod_amount' => 1000, 'delivery_charge' => 60])->assertOk();
        // An exchange parcel made in the Steadfast panel with the same invoice (IQ11741, 2026-12-20).
        $this->hook(['notification_type' => 'delivery_status', 'consignment_id' => 999000111, 'invoice' => $this->order->order_no,
            'status' => 'partial_delivered', 'cod_amount' => 300, 'delivery_charge' => 60, 'tracking_message' => 'Exchange'])->assertOk();

        $this->assertSame('delivered', $this->key());
        $this->assertEquals(1000, (float) DB::table('shipments')->where('order_id', $this->order->id)->value('collected_amount'));
        $this->assertTrue(DB::table('order_notes')->where('order_id', $this->order->id)->where('body', 'like', '%CN 999000111%')->exists());
    }

    public function test_a_parcel_remade_at_the_courier_before_ours_is_finished_still_counts(): void
    {
        // The first parcel was deleted at Steadfast by mistake and a new one made there for the same invoice (IQ12323).
        $this->hook(['notification_type' => 'delivery_status', 'consignment_id' => 999000222, 'invoice' => $this->order->order_no,
            'status' => 'delivered', 'cod_amount' => 1000, 'delivery_charge' => 60])->assertOk();
        $this->assertSame('delivered', $this->key());
        // Its later correction is still this order's, though the parcel is finished: Steadfast takes the delivery back.
        $this->hook(['notification_type' => 'delivery_status', 'consignment_id' => 999000222, 'invoice' => $this->order->order_no,
            'status' => 'pending', 'cod_amount' => 1000, 'delivery_charge' => 60])->assertOk();
        $this->assertSame('in_transit', $this->key());
    }

    public function test_tracking_update_goes_to_the_timeline(): void
    {
        $this->hook(['notification_type' => 'tracking_update', 'consignment_id' => $this->cn, 'tracking_message' => 'Rider picked up the parcel']);

        $this->assertDatabaseHas('order_notes', ['order_id' => $this->order->id, 'note_type' => 'courier', 'body' => 'Courier: Rider picked up the parcel']);
        $this->assertSame('ready_for_packaging', $this->key());
    }

    public function test_hold_opens_a_delivery_issue_for_the_moderator(): void
    {
        $this->hook(['notification_type' => 'delivery_status', 'consignment_id' => $this->cn, 'status' => 'hold']);

        $issue = DB::table('delivery_issues')->where('order_id', $this->order->id)->first();
        $this->assertSame('hold', $issue->issue_type);
        $this->assertSame($this->order->moderator_id, $issue->assigned_to);
        $this->assertNotNull($issue->sla_due_at);
        $this->assertDatabaseHas('app_notifications', ['user_id' => $this->order->moderator_id, 'subject_type' => 'order', 'priority' => 'urgent']);
        $this->assertSame('ready_for_packaging', $this->key());
    }

    public function test_a_parcel_steadfast_cannot_find_is_asked_three_times_then_the_managers_are_told_in_plain_words(): void
    {
        $text = 'The parcel was not found at Steadfast. Check whether it was a test order or a wrong entry.';
        $unknown = fn (int $minute) => $this->courierSays('unknown');
        $n = DB::table('app_notifications')->count();
        // The first and second "unknown": nobody is told yet, the parcel is asked about again.
        $unknown(1);
        $unknown(2);
        $this->assertSame(0, DB::table('delivery_issues')->where('order_id', $this->order->id)->count());
        $this->assertSame($n, DB::table('app_notifications')->count());
        $this->assertSame([2, 'unknown'], [(int) DB::table('shipments')->where('consignment_id', $this->cn)->value('unknown_checks'), DB::table('shipments')->where('consignment_id', $this->cn)->value('courier_status')]);
        // The third in a row: the issue, the managers' notice and the order's history, all in plain words.
        $unknown(3);
        $issue = DB::table('delivery_issues')->where('order_id', $this->order->id)->first();
        $this->assertSame($text, $issue->note);
        $this->assertDatabaseHas('app_notifications', ['title' => $this->order->order_no.': '.$text]);
        $this->assertDatabaseHas('order_notes', ['order_id' => $this->order->id, 'body' => $text]);
        // A fourth: no second issue, no second alarm.
        $n = DB::table('app_notifications')->count();
        $unknown(4);
        $this->assertSame(1, DB::table('delivery_issues')->where('order_id', $this->order->id)->count());
        $this->assertSame($n, DB::table('app_notifications')->count());
    }

    public function test_a_parcel_handed_to_a_rider_that_steadfast_calls_unknown_is_urgent_for_the_managers_with_who_took_it(): void
    {
        // Owner 2026-12-04 (IQ11535): handed to the rider, then Steadfast said "unknown" while its own app said Returned.
        $session = DB::table('handover_sessions')->insertGetId(['courier' => 'steadfast', 'pickup_date' => today(), 'rider_name' => 'Manik', 'rider_phone' => '01817179561', 'started_at' => now()]);
        DB::table('scan_logs')->insert(['station' => 'handover', 'handover_session_id' => $session, 'code' => 'X', 'order_id' => $this->order->id, 'result' => 'ok', 'created_at' => '2026-12-01 22:52:00']);
        foreach ([1, 2, 3] as $i) {
            $this->courierSays('unknown');
        }
        $text = 'Handed to rider Manik 01817179561 on 01 Dec, 10:52 PM, but Steadfast says unknown. Ask Steadfast support and the rider where the parcel is.';
        $this->assertSame($text, DB::table('delivery_issues')->where('order_id', $this->order->id)->value('note'));
        $this->assertDatabaseHas('order_notes', ['order_id' => $this->order->id, 'body' => $text]);
        $managers = app(\App\Services\Orders\DeskService::class)->managerIds();
        $this->assertNotEmpty($managers);
        foreach ($managers as $id) {
            $this->assertDatabaseHas('app_notifications', ['user_id' => $id, 'title' => $this->order->order_no.': '.$text, 'priority' => 'urgent']);
        }
    }

    public function test_unknown_twice_then_a_real_answer_starts_the_count_again(): void
    {
        $say = fn (string $st, int $m) => $this->courierSays($st);
        $say('unknown', 1);
        $say('unknown', 2);
        $say('in_review', 3); // found after all
        $this->assertSame(0, (int) DB::table('shipments')->where('consignment_id', $this->cn)->value('unknown_checks'));
        $say('unknown', 4);
        $say('unknown', 5);
        $this->assertSame(0, DB::table('delivery_issues')->where('order_id', $this->order->id)->count()); // two in a row only
        $say('unknown', 6);
        $this->assertSame(1, DB::table('delivery_issues')->where('order_id', $this->order->id)->count());
        // Another status keeps its own words.
        $say('hold', 7);
        $this->assertDatabaseHas('delivery_issues', ['order_id' => $this->order->id, 'issue_type' => 'hold']);
    }

    /** One answer from the courier, saved and applied as the half-hourly check does (one message, applied once). */
    private function courierSays(string $status): string
    {
        $id = DB::table('courier_events')->insertGetId(['courier' => 'fake', 'consignment_id' => $this->cn, 'notification_type' => 'resync', 'payload' => json_encode(['delivery_status' => $status]), 'created_at' => now()]);

        return app(\App\Services\Courier\CourierUpdateProcessor::class)->apply(new \App\Services\Courier\Data\CourierUpdate('delivery_status', $this->cn, $this->order->order_no, $status), $id);
    }

    /** A courier that never answers (down, or this server blocked). */
    private function silentCourier(int $answerFor = 0): void
    {
        $silent = new class($answerFor) extends \App\Services\Courier\FakeCourierDriver {
            public function __construct(private int $answerFor) {}

            public function statusByInvoice(string $invoice): ?\App\Services\Courier\Data\CourierUpdate
            {
                if ($this->answerFor-- > 0) {
                    return parent::statusByInvoice($invoice);
                }
                throw new \RuntimeException('Steadfast status_by_cid failed: HTTP 500');
            }
        };
        $manager = \Mockery::mock(\App\Services\Courier\CourierManager::class)->makePartial();
        $manager->shouldReceive('driver')->andReturn($silent);
        $manager->shouldReceive('resolvedName')->andReturn('fake');
        $this->app->instance(\App\Services\Courier\CourierManager::class, $manager);
    }

    public function test_no_answer_three_checks_in_a_row_tells_the_managers_and_a_whole_outage_is_told_once(): void
    {
        $text = 'Steadfast did not answer about this parcel three times. Check it on the Steadfast panel.';
        $this->silentCourier();
        $this->artisan('courier:resync');
        $this->artisan('courier:resync');
        $this->assertSame(2, (int) DB::table('shipments')->where('consignment_id', $this->cn)->value('failed_checks'));
        $this->assertSame(0, DB::table('delivery_issues')->where('order_id', $this->order->id)->count());
        $this->artisan('courier:resync');
        $this->assertDatabaseHas('delivery_issues', ['order_id' => $this->order->id, 'note' => $text]);
        $this->assertDatabaseHas('app_notifications', ['title' => $this->order->order_no.': '.$text]);
        // A fourth miss: not told again. Then it answers: the count starts again.
        $n = DB::table('app_notifications')->count();
        $this->artisan('courier:resync');
        $this->assertSame($n, DB::table('app_notifications')->count());
        $this->silentCourier(1);
        $this->artisan('courier:resync');
        $this->assertSame(0, (int) DB::table('shipments')->where('consignment_id', $this->cn)->value('failed_checks'));

        // Many parcels and Steadfast answers for none: one "not answering" notice, not one per parcel, and once in six hours.
        DB::table('delivery_issues')->delete();
        DB::table('app_notifications')->delete();
        $first = DB::table('shipments')->where('consignment_id', $this->cn)->first();
        foreach (range(1, 6) as $k) {
            $row = (array) $first;
            unset($row['id']);
            DB::table('shipments')->insert(['consignment_id' => 'X'.$k, 'failed_checks' => 0] + $row);
        }
        $this->silentCourier();
        foreach (range(1, 4) as $run) {
            $this->artisan('courier:resync');
        }
        $this->assertSame(1, DB::table('app_notifications')->where('title', 'Steadfast is not answering')->count() / max(1, DB::table('app_notifications')->where('title', 'Steadfast is not answering')->distinct()->count('user_id')));
        $this->assertSame(0, DB::table('delivery_issues')->count()); // the parcels are not blamed for Steadfast being down
        $this->assertSame(0, (int) DB::table('shipments')->max('failed_checks'));
    }

    public function test_cancelled_is_a_return_with_a_reason_to_set(): void
    {
        // Before pickup it is not a return: the parcel is on our shelf, someone books it again or cancels.
        $this->hook(['notification_type' => 'delivery_status', 'consignment_id' => $this->cn, 'status' => 'cancelled', 'tracking_message' => 'rejected']);
        $this->assertSame('ready_for_packaging', $this->key());
        $this->assertDatabaseHas('delivery_issues', ['order_id' => $this->order->id, 'issue_type' => 'cancel']);
        DB::table('delivery_issues')->delete();
        DB::table('courier_events')->delete();

        DB::table('orders')->where('id', $this->order->id)->update(['status_id' => OrderStatus::idFor('handed_over')]);
        $this->hook(['notification_type' => 'delivery_status', 'consignment_id' => $this->cn, 'status' => 'cancelled']);

        $this->assertSame('returned', $this->key());
        $this->assertSame(1, Customer::first()->returned_count);
        $this->assertDatabaseHas('delivery_issues', ['order_id' => $this->order->id, 'issue_type' => 'cancel']);
    }

    public function test_bad_token_and_duplicates(): void
    {
        $payload = ['notification_type' => 'delivery_status', 'consignment_id' => $this->cn, 'status' => 'delivered'];
        $this->hook($payload, 'wrong')->assertStatus(401);
        $this->hook($payload)->assertOk();
        $this->hook($payload)->assertJson(['status' => 'duplicate']);
        $this->assertSame(1, DB::table('courier_events')->count());
    }

    public function test_resync_pulls_status_from_the_fake_courier(): void
    {
        $this->travel(3)->hours(); // fake journey reaches delivered
        Artisan::call('courier:resync');

        $this->assertSame('delivered', $this->key());
        $this->assertDatabaseHas('courier_events', ['notification_type' => 'resync']);
    }

    public function test_pending_and_in_review_leave_a_parcel_on_our_shelf_alone(): void
    {
        // Steadfast reports in_review, then pending, from the moment a parcel is created: the box is still with us.
        foreach (['in_review', 'pending'] as $status) {
            $this->hook(['notification_type' => 'delivery_status', 'consignment_id' => (int) $this->cn, 'invoice' => $this->order->order_no, 'status' => $status])->assertOk();
            $this->assertSame('ready_for_packaging', $this->key());
        }
        $this->assertSame(0, DB::table('delivery_issues')->count());
        $this->assertSame(0, DB::table('courier_events')->whereNull('processed_at')->count());

        // After the handover scan the same words change nothing either; delivered or returned does.
        DB::table('orders')->where('id', $this->order->id)->update(['status_id' => OrderStatus::idFor('handed_over')]);
        $this->hook(['notification_type' => 'delivery_status', 'consignment_id' => (int) $this->cn, 'invoice' => $this->order->order_no, 'status' => 'pending'])->assertOk();
        $this->assertSame('handed_over', $this->key());
    }

    public function test_a_closed_order_or_a_held_order_never_loses_the_courier_news(): void
    {
        // Held: delivered cannot be applied, so an issue is opened and the event is not retried forever.
        DB::table('orders')->where('id', $this->order->id)->update(['status_id' => OrderStatus::idFor('hold')]);
        $this->hook(['notification_type' => 'delivery_status', 'consignment_id' => $this->cn, 'status' => 'delivered', 'cod_amount' => 900])->assertOk();
        $this->assertDatabaseHas('delivery_issues', ['order_id' => $this->order->id, 'issue_type' => 'other']);
        $this->assertNotNull(DB::table('courier_events')->value('processed_at'));

        // Cancelled, but the courier delivered it: written on the parcel, managers told.
        DB::table('courier_events')->delete();
        DB::table('orders')->where('id', $this->order->id)->update(['status_id' => OrderStatus::idFor('cancelled')]);
        $this->hook(['notification_type' => 'delivery_status', 'consignment_id' => $this->cn, 'status' => 'delivered', 'cod_amount' => 900])->assertOk();
        $this->assertEquals(900, (float) DB::table('shipments')->where('consignment_id', $this->cn)->value('collected_amount'));
        $this->assertDatabaseHas('app_notifications', ['title' => $this->order->order_no.': courier says delivered']);
    }

    public function test_a_parcel_changed_at_the_courier_blocks_the_handover_until_checked(): void
    {
        $cod = (float) $this->order->cod_amount;
        // Same COD: nothing happens.
        $this->hook(['notification_type' => 'delivery_status', 'consignment_id' => (int) $this->cn, 'status' => 'in_review', 'cod_amount' => $cod])->assertOk();
        $this->assertNull($this->order->fresh()->courier_mismatch_at);

        // Changed in the Steadfast panel: flagged, managers told.
        $this->hook(['notification_type' => 'delivery_status', 'consignment_id' => (int) $this->cn, 'status' => 'pending', 'cod_amount' => $cod + 500])->assertOk();
        $this->assertNotNull($this->order->fresh()->courier_mismatch_at);
        $this->assertDatabaseHas('app_notifications', ['title' => $this->order->order_no.': courier COD differs']);

        // The handover refuses it until a manager presses Checked.
        $owner = \App\Models\User::whereHas('roles', fn ($q) => $q->where('system_key', 'owner'))->first();
        $session = DB::table('handover_sessions')->insertGetId(['courier' => 'steadfast', 'pickup_date' => today(), 'started_by' => $owner->id, 'started_at' => now()]);
        DB::table('orders')->where('id', $this->order->id)->update(['status_id' => OrderStatus::idFor('ready_for_pickup'), 'packed_version' => 1]);
        $label = DB::table('shipment_labels')->where('order_id', $this->order->id)->whereNull('voided_at')->value('barcode');
        $r = app(\App\Services\Packaging\ScanService::class)->handover($session, $label, $owner);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('different COD', $r['message']);

        $this->actingAs($owner)->post(route('orders.courier-mismatch.clear', $this->order))->assertSessionHas('success');
        $this->assertNull($this->order->fresh()->courier_mismatch_at);
        $this->get(route('orders.show', $this->order))->assertOk()->assertDontSee('The courier has a different COD');
        // The same amount again does not block; another new amount does.
        $this->hook(['notification_type' => 'delivery_status', 'consignment_id' => (int) $this->cn, 'status' => 'pending', 'cod_amount' => $cod + 500, 'tracking_message' => 'again'])->assertOk();
        $this->assertNull($this->order->fresh()->courier_mismatch_at);
        $this->hook(['notification_type' => 'delivery_status', 'consignment_id' => (int) $this->cn, 'status' => 'pending', 'cod_amount' => $cod + 900])->assertOk();
        $this->assertNotNull($this->order->fresh()->courier_mismatch_at);
    }

    private function word(string $status, int $cod, string $at): string
    {
        $this->hook(['notification_type' => 'delivery_status', 'consignment_id' => (int) $this->cn, 'invoice' => $this->order->order_no,
            'status' => $status, 'cod_amount' => $cod, 'delivery_charge' => 60, 'updated_at' => $at])->assertOk();

        return $this->key();
    }

    public function test_the_courier_takes_back_a_delivery_and_the_order_follows_its_last_word(): void
    {
        $shipment = fn () => DB::table('shipments')->where('order_id', $this->order->id)->first();

        $this->assertSame('delivered', $this->word('delivered', 1000, '2026-11-26 11:48:00'));
        // Pending again: on its way, nothing collected, not a delivered order of the customer any more.
        $this->assertSame('in_transit', $this->word('pending', 1000, '2026-11-26 20:23:00'));
        $this->assertNull($shipment()->final_at);
        $this->assertNull($shipment()->collected_amount);
        $this->assertSame(0, Customer::first()->delivered_count);
        // The corrected outcome and amount.
        $this->assertSame('delivered', $this->word('delivered', 900, '2026-11-26 20:25:00'));
        $this->assertEquals(900, (float) $shipment()->collected_amount);
        $this->assertSame(1, Customer::first()->delivered_count);
        // The same outcome with another amount: the amount alone is corrected.
        $this->assertSame('delivered', $this->word('delivered', 850, '2026-11-26 20:30:00'));
        $this->assertEquals(850, (float) $shipment()->collected_amount);
        // Another outcome with no pending between: partial, then returned.
        $this->assertSame('partial_delivered', $this->word('partial_delivered', 130, '2026-11-26 20:40:00'));
        $this->assertEquals(130, (float) $shipment()->collected_amount);
        $this->assertSame('returned', $this->word('cancelled', 130, '2026-11-26 20:50:00'));
        $this->assertEquals(0, (float) $shipment()->collected_amount);
        $this->assertSame(0, Customer::first()->delivered_count);
    }

    public function test_an_old_pending_message_tried_again_never_undoes_a_newer_delivery(): void
    {
        $old = $this->savedButNotApplied(['notification_type' => 'delivery_status', 'consignment_id' => (int) $this->cn, 'invoice' => $this->order->order_no,
            'status' => 'pending', 'cod_amount' => 1000, 'updated_at' => '2026-11-26 10:00:00']);
        DB::table('courier_events')->where('id', $old)->update(['shipment_id' => DB::table('shipments')->where('order_id', $this->order->id)->value('id')]);
        $this->assertSame('delivered', $this->word('delivered', 1000, '2026-11-26 11:48:00'));

        $this->travel(5)->minutes();
        app(\App\Services\Courier\CourierUpdateProcessor::class)->retryPending();
        $this->assertSame('delivered', $this->key());
        $this->assertNotNull(DB::table('courier_events')->where('id', $old)->value('processed_at'));
    }

    private function delivered(): array
    {
        return ['notification_type' => 'delivery_status', 'consignment_id' => (int) $this->cn, 'invoice' => $this->order->order_no,
            'status' => 'delivered', 'cod_amount' => 1000, 'delivery_charge' => 60, 'tracking_message' => 'Delivered'];
    }

    private function savedButNotApplied(array $payload): int
    {
        return DB::table('courier_events')->insertGetId(['courier' => 'steadfast', 'consignment_id' => (string) ($payload['consignment_id'] ?? ''),
            'notification_type' => $payload['notification_type'], 'payload' => json_encode($payload), 'idempotency_key' => sha1(json_encode($payload)),
            'created_at' => now()->subMinutes(5)]);
    }

    public function test_a_message_saved_but_never_applied_is_tried_again(): void
    {
        $id = $this->savedButNotApplied($this->delivered()); // the process stopped after saving it

        $this->assertSame(1, app(\App\Services\Courier\CourierUpdateProcessor::class)->retryPending());
        $this->assertSame('delivered', $this->key());
        $this->assertNotNull(DB::table('courier_events')->where('id', $id)->value('processed_at'));
    }

    public function test_the_same_message_sent_again_is_applied_when_the_first_copy_was_not(): void
    {
        $this->savedButNotApplied($this->delivered());

        $this->hook($this->delivered())->assertOk()->assertJson(['status' => 'received']);
        $this->assertSame('delivered', $this->key());
        $this->hook($this->delivered())->assertJson(['status' => 'duplicate']); // applied now: a third copy is refused
        $this->assertSame(1, DB::table('courier_events')->count());
    }

    public function test_a_message_for_an_unknown_parcel_is_tried_five_times_then_closed(): void
    {
        $id = $this->savedButNotApplied(['notification_type' => 'delivery_status', 'consignment_id' => 999999, 'status' => 'delivered']);
        $retry = app(\App\Services\Courier\CourierUpdateProcessor::class);

        $retry->retryPending();
        $row = DB::table('courier_events')->find($id);
        $this->assertNull($row->processed_at);
        $this->assertSame('No shipment for this consignment / invoice.', $row->error);

        foreach (range(1, 4) as $n) {
            $retry->retryPending();
        }
        $row = DB::table('courier_events')->find($id);
        $this->assertSame(5, (int) $row->attempts);
        $this->assertNotNull($row->processed_at);
        $this->assertStringStartsWith('Gave up after 5 tries', $row->error);
    }

    public function test_an_ad_event_left_queued_is_sent_by_the_retry(): void
    {
        $log = DB::table('tracking_event_logs')->insertGetId(['order_id' => $this->order->id, 'platform' => 'meta_capi', 'event_name' => 'Purchase',
            'event_id' => 'e1', 'event_time' => now(), 'value' => 100, 'status' => 'queued', 'created_at' => now()->subMinutes(15)]);

        $this->assertSame(1, app(\App\Services\Tracking\TrackingSender::class)->retryStuck());
        $this->assertSame('sent', DB::table('tracking_event_logs')->where('id', $log)->value('status')); // fake send off production
    }

    public function test_delivery_credit_goes_to_whoever_confirmed_on_every_report(): void
    {
        $confirmer = (int) $this->order->confirmed_by;
        $other = \App\Models\User::factory()->create();
        DB::table('orders')->where('id', $this->order->id)->update(['moderator_id' => $other->id]); // given to someone else later
        $this->hook($this->delivered());

        $sales = app(\App\Services\Reports\SalesReport::class);
        $day = today()->toDateString();
        $this->assertSame(1, $sales->count('delivered', $day, $day, $confirmer));
        $this->assertSame(0, $sales->count('delivered', $day, $day, $other->id));
    }

    public function test_a_partial_delivery_counts_as_delivered_and_its_returned_pieces_as_returned(): void
    {
        DB::table('orders')->where('id', $this->order->id)->update(['status_id' => OrderStatus::idFor('partial_delivered')]);
        DB::table('order_events')->insert(['order_id' => $this->order->id, 'to_status_id' => OrderStatus::idFor('partial_delivered'), 'source' => 'webhook', 'created_at' => now()]);
        $item = DB::table('order_items')->where('order_id', $this->order->id)->first();
        DB::table('return_items')->insert(['order_id' => $this->order->id, 'order_item_id' => $item->id, 'variant_id' => $item->variant_id, 'qty' => 1, 'condition' => 'good', 'created_at' => now()]);

        $this->actingAs($this->owner())->get('/returns-report')->assertOk()
            ->assertSeeInOrder(['Returned', '0', 'Return rate', '0%', 'Partly returned', '1'])
            ->assertSee($item->name_snapshot);
    }
}
