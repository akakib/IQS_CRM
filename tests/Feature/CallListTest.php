<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\OrderStatus;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Calls\CallListService;
use App\Services\Customers\CustomerService;
use App\Services\PermissionService;
use App\Services\Reports\WorkTime;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\CustomerSeeder;
use Database\Seeders\OrderConfigSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** A manager makes a call list from an imported file and gives it to callers; callers share the pool and record each call. */
class CallListTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $rakin;

    private User $pranta;

    private int $importId;

    protected function setUp(): void
    {
        parent::setUp();
        (new CustomerSeeder)->run();
        Storage::fake('local');
        $this->owner = $this->owner();
        $role = $this->role(['calls.work', 'customers.view'], [], 'Caller');
        $this->rakin = User::factory()->create(['name' => 'Rakin', 'is_active' => true]);
        $this->pranta = User::factory()->create(['name' => 'Pranta', 'is_active' => true]);
        $this->rakin->roles()->attach($role->id);
        $this->pranta->roles()->attach($role->id);

        // An imported file: three delivered customers, one returned, one who asked not to be called.
        $csv = "Name,CN,Phone,Address,Products,Amount,Date,Status\n"
            ."Rahima,DM100001,01711111111,Mirpur,Dates,1200,2026-07-01,Delivered\n"
            ."Rahima,DM100002,01711111111,Mirpur,Honey,800,2026-07-20,Delivered\n"
            ."Karim,DM100003,01722222222,Feni,Dates,900,2026-07-02,Delivered\n"
            ."Nusrat,DM100004,01733333333,Sylhet,Dates,700,2026-07-03,Delivered\n"
            ."Kamal,DM100005,01744444444,Gazipur,Dates,500,2026-07-04,Returned\n"
            ."Old,DM100006,01755555555,Dhaka,Dates,400,2026-07-05,Delivered\n";
        $this->actingAs($this->owner)->post('/customers/history', ['file' => UploadedFile::fake()->createWithContent('lifetime.csv', $csv)]);
        $this->importId = (int) DB::table('customer_imports')->max('id'); // imports on upload
        Customer::where('primary_phone', '01755555555')->update(['do_not_call_at' => now()]);
    }

    private int $files = 0;

    /** Each file different (the same file cannot prove two calls). */
    private function fakeFile(string $name, int $kb, ?string $mime = null): UploadedFile
    {
        $file = UploadedFile::fake()->createWithContent($name, str_repeat('x', $kb).' '.++$this->files);

        return $mime ? $file->mimeType($mime) : $file;
    }

    private function makeList(array $callers, array $extra = []): int
    {
        $this->actingAs($this->owner)->post(route('calls.lists.store'), $extra + [
            'name' => 'Feedback July', 'purpose' => 'feedback', 'daily_target' => 2, 'import_id' => $this->importId, 'status' => 'delivered',
            'callers' => array_map(fn ($u) => $u->id, $callers), 'instructions' => 'Ask how the dates were.',
        ])->assertRedirect();

        return (int) DB::table('call_lists')->max('id');
    }

    private function item(User $user, int $list): object
    {
        return DB::table('call_list_items')->where('call_list_id', $list)->where('state', 'in_hand')->where('user_id', $user->id)->first();
    }

    public function test_a_list_is_made_from_an_import_and_shared_by_its_callers(): void
    {
        $list = $this->makeList([$this->rakin, $this->pranta]);
        // One line per customer, delivered only, never someone who asked not to be called.
        $this->assertEqualsCanonicalizing(['01711111111', '01722222222', '01733333333'], DB::table('call_list_items')->where('call_list_id', $list)->pluck('phone')->all());

        // Owners are never offered as callers: calling is not their job.
        $callers = $this->actingAs($this->owner)->get(route('calls.lists.create'))->viewData('callers');
        $this->assertSame(['Pranta', 'Rakin'], array_values($callers));

        // Each caller sees the list; someone not on it cannot open it.
        $this->actingAs($this->rakin)->get(route('calls.mine'))->assertOk()->assertSee('Feedback July')->assertSeeText('0 / 2');
        $outsider = User::factory()->create(['is_active' => true]);
        $outsider->roles()->attach($this->role(['calls.work'], [], 'Other caller')->id);
        $this->actingAs($outsider)->get(route('calls.work', $list))->assertForbidden();

        // The pool: two callers get two different numbers; opening again keeps the same one.
        $this->actingAs($this->rakin)->get(route('calls.work', $list))->assertOk()->assertSee('Ask how the dates were.');
        $this->actingAs($this->pranta)->get(route('calls.work', $list))->assertOk();
        $r = $this->item($this->rakin, $list);
        $p = $this->item($this->pranta, $list);
        $this->assertNotSame($r->phone, $p->phone);
        $this->actingAs($this->rakin)->get(route('calls.work', $list));
        $this->assertSame($r->id, $this->item($this->rakin, $list)->id);

        // Skip gives it back untouched.
        $this->post(route('calls.skip', [$list, $r->id]))->assertRedirect(route('calls.mine'));
        $this->assertSame('waiting', DB::table('call_list_items')->find($r->id)->state);
        $this->assertSame(0, DB::table('customer_calls')->count());
    }

    public function test_a_call_needs_satisfaction_and_proof_then_counts_shows_and_moves_on(): void
    {
        $list = $this->makeList([$this->rakin]);
        $this->actingAs($this->rakin)->get(route('calls.work', $list));
        $item = $this->item($this->rakin, $list);
        $rec = fn () => $this->fakeFile('call.m4a', 300, 'audio/mp4');

        // Talked: how satisfied and the recording are a must.
        $this->post(route('calls.record', [$list, $item->id]), ['outcome' => 'answered', 'proof' => $rec()])->assertSessionHasErrors('satisfaction');
        $this->post(route('calls.record', [$list, $item->id]), ['outcome' => 'answered', 'satisfaction' => 75])->assertSessionHasErrors('proof');
        $this->post(route('calls.record', [$list, $item->id]), ['outcome' => 'answered', 'satisfaction' => 25, 'topics' => ['delivery' => 'bad', 'product' => 'good'],
            'note' => 'Box crushed', 'proof' => $rec(), 'seconds' => 95])->assertRedirect(route('calls.work', $list));
        $done = DB::table('call_list_items')->find($item->id);
        $this->assertSame(['done', 'answered', 25], [$done->state, $done->outcome, $done->satisfaction]);
        $call = DB::table('customer_calls')->first();
        $this->assertSame([25, 95, 'answered'], [$call->satisfaction, $call->duration_seconds, $call->outcome]);
        Storage::disk('local')->assertExists($call->proof_path);

        // It counts for today, shows on the journey and as unhappy for the manager; the proof opens for the caller and managers only.
        $this->get(route('calls.mine'))->assertSeeText('1 / 2');
        $this->get(route('customers.show', $item->customer_id))->assertSee('25% satisfied');
        $this->get(route('calls.proof', $call->id))->assertOk();
        // Another caller: told plainly it is not theirs to hear (403, not a missing file). A call that does not exist: 404.
        $this->actingAs($this->pranta)->get(route('calls.proof', $call->id))->assertForbidden();
        $this->get(route('calls.proof', 999999))->assertNotFound();
        // A manager (sees everyone's orders) hears the team's calls without the call-list right (owner 2026-12-02).
        $manager = User::factory()->create(['name' => 'Taukir']);
        $manager->roles()->attach($this->role(['orders.reassign'], [], 'Manager for calls')->id);
        app(PermissionService::class)->bump();
        $this->assertFalse($manager->can('calls.manage'));
        $this->actingAs($manager)->get(route('calls.proof', $call->id))->assertOk();
        $this->actingAs($this->owner)->get(route('calls.lists.show', $list))->assertOk()->assertSee('Overview')->assertSee('Box crushed')->assertSee('Rakin');
        $this->get(route('calls.proof', $call->id))->assertOk();

        // Back on the page, the next number is already there.
        $this->actingAs($this->rakin)->get(route('calls.work', $list))->assertOk();
        $this->assertNotSame($item->id, $this->item($this->rakin, $list)->id);
    }

    public function test_an_order_made_after_the_call_was_saved_as_ordered_is_linked_and_counted_on_the_calls_day(): void
    {
        (new CatalogSeeder)->run();
        (new OrderConfigSeeder)->run();
        OrderStatus::forget();
        Product::factory()->withVariant(700)->create(['name' => 'Ajwa Dates']);
        $orders = $this->role(['orders.create', 'orders.view', 'orders.edit'], [], 'Orders')->id;
        $this->rakin->roles()->attach($orders);
        $this->pranta->roles()->attach($orders);
        $list = $this->makeList([$this->rakin, $this->pranta]);
        $make = fn ($item) => $this->post(route('orders.store'), ['channel' => 'phone', 'ad_source' => 'organic', 'phone' => $item->phone, 'name' => $item->name, 'address_line' => 'Road 1',
            'items' => [['variant_id' => ProductVariant::first()->id, 'qty' => 1]]]);

        // Saved as Ordered first, the order made a few minutes after: linked, and the order keeps the call.
        $this->actingAs($this->rakin)->get(route('calls.work', $list));
        $a = $this->item($this->rakin, $list);
        $this->post(route('calls.record', [$list, $a->id]), ['outcome' => 'ordered', 'satisfaction' => 100, 'note' => 'Wants two', 'proof' => $this->fakeFile('a.m4a', 10)])->assertSessionHasNoErrors();
        $this->assertNull(DB::table('call_list_items')->find($a->id)->order_id);
        $make($a);
        $first = (int) DB::table('orders')->max('id');
        $this->assertSame($first, DB::table('call_list_items')->find($a->id)->order_id);
        $this->assertSame($first, DB::table('customer_calls')->where('call_list_item_id', $a->id)->value('order_id'));
        $this->assertDatabaseHas('order_notes', ['order_id' => $first, 'note_type' => 'call']);
        // A second order for the same customer is not linked again.
        $make($a);
        $this->assertSame(1, DB::table('call_list_items')->whereNotNull('order_id')->count());

        // Not linked: another person's order, an order after two hours, a call saved as Talked.
        $this->get(route('calls.work', $list));
        $b = $this->item($this->rakin, $list);
        $this->post(route('calls.record', [$list, $b->id]), ['outcome' => 'ordered', 'satisfaction' => 100, 'proof' => $this->fakeFile('b.m4a', 10)]);
        $this->actingAs($this->pranta);
        $make($b);
        $this->assertNull(DB::table('call_list_items')->find($b->id)->order_id);
        DB::table('customer_calls')->where('call_list_item_id', $b->id)->update(['ended_at' => now()->subHours(3)]);
        $this->actingAs($this->rakin);
        $make($b);
        $this->assertNull(DB::table('call_list_items')->find($b->id)->order_id);
        $this->get(route('calls.work', $list));
        $c = $this->item($this->rakin, $list);
        $this->post(route('calls.record', [$list, $c->id]), ['outcome' => 'answered', 'satisfaction' => 50, 'proof' => $this->fakeFile('c.m4a', 10)]);
        $make($c);
        $this->assertNull(DB::table('call_list_items')->find($c->id)->order_id);

        // The Overview counts it on the call's day: all days 1, a week without that call 0, the call's day 1; Numbers agree.
        $total = (float) DB::table('orders')->where('id', $first)->value('grand_total');
        DB::table('customer_calls')->where('call_list_item_id', $a->id)->update(['started_at' => now()->subDays(10)]);
        $all = $this->actingAs($this->owner)->get(route('calls.lists.show', $list))->assertOk()->viewData('overview');
        $this->assertSame([1, $total], [$all['orders'], $all['sold']]);
        $week = ['from' => now()->subDays(6)->toDateString(), 'to' => now()->toDateString()];
        $res = $this->get(route('calls.lists.show', [$list] + $week));
        $this->assertSame([0, 0.0], [$res->viewData('overview')['orders'], $res->viewData('overview')['sold']]);
        $this->assertSame([], $this->get(route('calls.lists.show', [$list, 'tab' => 'numbers', 'flag' => 'ordered'] + $week))->viewData('numbers')->getCollection()->pluck('id')->all());
        $day = ['from' => now()->subDays(10)->toDateString(), 'to' => now()->subDays(10)->toDateString()];
        $res = $this->get(route('calls.lists.show', [$list] + $day));
        $this->assertSame(1, $res->viewData('overview')['orders']);
        $this->assertSame(1, (int) $res->viewData('overview')['people']->firstWhere('user_id', $this->rakin->id)->orders);
        $this->assertSame([$a->id], $this->get(route('calls.lists.show', [$list, 'tab' => 'numbers', 'flag' => 'ordered'] + $day))->viewData('numbers')->getCollection()->pluck('id')->all());
    }

    public function test_overview_by_dates_and_downloads_of_what_is_filtered(): void
    {
        $list = $this->makeList([$this->rakin]);
        $this->actingAs($this->rakin)->get(route('calls.work', $list));
        $old = $this->item($this->rakin, $list);
        $this->post(route('calls.record', [$list, $old->id]), ['outcome' => 'answered', 'satisfaction' => 25, 'topics' => ['delivery' => 'bad'], 'note' => 'Late', 'proof' => $this->fakeFile('a.m4a', 20, 'audio/mp4')]);
        DB::table('customer_calls')->where('call_list_item_id', $old->id)->update(['started_at' => now()->subDays(10)]);
        $this->get(route('calls.work', $list));
        $new = $this->item($this->rakin, $list);
        $this->post(route('calls.record', [$list, $new->id]), ['outcome' => 'answered', 'satisfaction' => 100, 'topics' => ['product' => 'good'], 'proof' => $this->fakeFile('b.m4a', 20, 'audio/mp4')]);

        // All days: both calls; the last 7 days: only the new one, in the Overview and in Numbers.
        $all = $this->actingAs($this->owner)->get(route('calls.lists.show', $list))->assertOk()->viewData('overview');
        $this->assertSame([2, 1, 1, 1], [$all['calls'], $all['happy'], $all['unhappy'], $all['topics']['delivery']['bad']]);
        $week = ['from' => now()->subDays(6)->toDateString(), 'to' => now()->toDateString()];
        $res = $this->get(route('calls.lists.show', [$list] + $week))->assertOk();
        $this->assertSame([1, 1, 0], [$res->viewData('overview')['calls'], $res->viewData('overview')['happy'], $res->viewData('overview')['unhappy']]);
        $this->assertSame([$new->id], $res->viewData('numbers')->getCollection()->pluck('id')->all());
        $res->assertSee('Settings')->assertSee(route('calls.lists.excel', [$list] + $week));

        // Excel and PDF carry the same filters: unhappy, all days -> only the old call's customer.
        $xlsx = $this->get(route('calls.lists.excel', [$list, 'mood' => 'unhappy']))->assertOk();
        $this->assertStringContainsString('.xlsx', $xlsx->headers->get('content-disposition'));
        $zip = new \ZipArchive;
        $zip->open($xlsx->baseResponse->getFile()->getPathname());
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $this->assertStringContainsString($old->name, $sheet);
        $this->assertStringNotContainsString($new->name, $sheet);
        $this->assertStringContainsString('Delivery', $sheet);
        $this->get(route('calls.lists.print', [$list, 'mood' => 'unhappy'] + $week))->assertOk()->assertSee('No number matches these filters.');
        $this->get(route('calls.lists.print', $list))->assertSee('Print / PDF')->assertSee('Save as PDF')->assertDontSee('as=pdf', false);
        $this->get(route('calls.lists.print', [$list, 'mood' => 'unhappy']))->assertOk()->assertSee($old->name)->assertDontSee($new->name)->assertSee('Unhappy');
        $this->assertSame(4, DB::table('activity_log')->where('action', 'call_list.exported')->count()); // every download is logged
        $this->actingAs($this->rakin)->get(route('calls.lists.excel', $list))->assertForbidden(); // managers only
    }

    public function test_saved_from_the_page_problems_come_back_per_field(): void
    {
        $list = $this->makeList([$this->rakin]);
        $this->actingAs($this->rakin)->get(route('calls.work', $list))->assertSee('data-error', false);
        $item = $this->item($this->rakin, $list);
        $json = ['Accept' => 'application/json'];

        // A problem: the reason for that field, nothing saved, the number still with the caller.
        $this->post(route('calls.record', [$list, $item->id]), ['outcome' => 'answered', 'satisfaction' => 75, 'proof' => UploadedFile::fake()->createWithContent('x.txt', 'hi')], $json)
            ->assertStatus(422)->assertJsonPath('errors.proof.0', 'This is not a recording or a picture. Add the call recording or a screenshot of the call log.');
        $this->assertSame('in_hand', DB::table('call_list_items')->find($item->id)->state);

        // Saved: where to go next, and the message for the next page.
        $this->post(route('calls.record', [$list, $item->id]), ['outcome' => 'answered', 'satisfaction' => 75, 'proof' => $this->fakeFile('ok.m4a', 10, 'audio/mp4')], $json)
            ->assertOk()->assertJsonPath('next', route('calls.work', $list))->assertSessionHas('success');
        $this->assertSame('done', DB::table('call_list_items')->find($item->id)->state);
    }

    public function test_no_not_reached_result_once_an_order_was_taken_on_the_call(): void
    {
        $list = $this->makeList([$this->rakin]);
        $this->actingAs($this->rakin)->get(route('calls.work', $list));
        $item = $this->item($this->rakin, $list);
        (new OrderConfigSeeder)->run();

        $orderId = DB::table('orders')->insertGetId(['order_no' => 'IQ1', 'channel' => 'phone', 'status_id' => OrderStatus::query()->value('id') ?? 1, 'customer_id' => $item->customer_id, 'ship_name' => 'X', 'ship_phone' => $item->phone, 'ship_address' => 'Y', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('call_list_items')->where('id', $item->id)->update(['order_id' => $orderId]);
        $this->post(route('calls.record', [$list, $item->id]), ['outcome' => 'busy', 'proof' => UploadedFile::fake()->image('log.png', 44, 10)])
            ->assertSessionHasErrors(['outcome' => 'An order was taken on this call, so the customer was reached. Pick Ordered or Talked.']);
    }

    public function test_callers_see_their_own_call_history_only(): void
    {
        $list = $this->makeList([$this->rakin, $this->pranta]);
        // Rakin talks to one customer, Pranto gets no answer from another.
        $this->actingAs($this->rakin)->get(route('calls.work', $list));
        $mine = $this->item($this->rakin, $list);
        $this->post(route('calls.record', [$list, $mine->id]), ['outcome' => 'answered', 'satisfaction' => 75, 'note' => 'Liked the dates', 'proof' => $this->fakeFile('c.m4a', 20, 'audio/mp4'), 'seconds' => 70]);
        $this->actingAs($this->pranta)->get(route('calls.work', $list));
        $theirs = $this->item($this->pranta, $list);
        $this->post(route('calls.record', [$list, $theirs->id]), ['outcome' => 'no_answer', 'proof' => UploadedFile::fake()->image('log.png', 33, 10)]);

        // My calls keeps the calling in focus: today and a link; the history is its own page.
        $this->actingAs($this->rakin)->get(route('calls.mine'))->assertOk()->assertSee('Calls today')->assertSee(route('calls.history'))->assertDontSee('Talked: Liked the dates');
        $this->get(route('calls.history'))->assertOk()
            ->assertSee('My call history')->assertSee($mine->name)->assertSee('Talked: Liked the dates')->assertDontSee($theirs->name)->assertSee('Play call');
        $this->get(route('calls.history', ['result' => 'no_answer']))->assertSee('No call matches.');
        $this->get(route('calls.history', ['day' => 'yesterday']))->assertSee('No call matches.');
        $this->get(route('calls.history', ['q' => '+88 '.$mine->phone, 'day' => 'today']))->assertSee($mine->name);

        // The details: only their own calls, and only numbers they called.
        $d = $this->getJson(route('calls.mine.item', $mine->id))->assertOk()->json();
        $this->assertSame([1, 'Talked: Liked the dates', '1:10'], [count($d['calls']), $d['calls'][0]['note'], $d['calls'][0]['duration']]);
        $this->getJson(route('calls.mine.item', $theirs->id))->assertNotFound();

        // Put off for later: it shows when it comes back.
        $this->get(route('calls.work', $list));
        $later = $this->item($this->rakin, $list);
        $this->post(route('calls.record', [$list, $later->id]), ['outcome' => 'later', 'satisfaction' => 50, 'later_at' => now()->addDay()->format('Y-m-d\TH:i'), 'proof' => $this->fakeFile('d.m4a', 20, 'audio/mp4')]);
        // The last search is remembered: the plain page comes back to it; Clear empties it for good.
        $this->get(route('calls.history'))->assertRedirect(route('calls.history', ['q' => '+88 '.$mine->phone, 'day' => 'today']));
        $this->get(route('calls.history', ['clear' => 1]))->assertRedirect(route('calls.history'));
        $this->get(route('calls.mine'))->assertOk()->assertSee('Call-backs')->assertSee('Comes back');

        // Rows a page: 10, 25, 50 or 100 (anything else is 25).
        $this->assertSame(10, $this->get(route('calls.history', ['per' => 10]))->viewData('calls')->perPage());
        $this->assertSame(25, $this->get(route('calls.history', ['per' => 7]))->viewData('calls')->perPage());
    }

    public function test_managers_see_every_number_filter_them_and_open_each_call(): void
    {
        $list = $this->makeList([$this->rakin]);
        $this->actingAs($this->rakin)->get(route('calls.work', $list));
        $item = $this->item($this->rakin, $list);
        $this->post(route('calls.record', [$list, $item->id]), ['outcome' => 'answered', 'satisfaction' => 25, 'topics' => ['delivery' => 'bad', 'product' => 'good'],
            'note' => 'Box crushed', 'proof' => $this->fakeFile('Call 20260101.m4a', 50, 'audio/mp4'), 'proof_old_ok' => '1', 'seconds' => 95]);
        $call = DB::table('customer_calls')->where('call_list_item_id', $item->id)->first();

        // Every number of the list is on the page, called or not; filters narrow it down.
        $page = fn (array $q = []) => $this->actingAs($this->owner)->get(route('calls.lists.show', [$list] + $q))->assertOk();
        $page()->assertSee('Numbers')->assertSee($item->name)->assertSee('Not called yet')->assertSee('Box crushed');
        $page(['state' => 'done'])->assertSee($item->name)->assertSee('1 number');
        $ids = fn (array $q) => $page($q)->viewData('numbers')->getCollection()->pluck('id')->all();
        $this->assertNotContains($item->id, $ids(['state' => 'not_called']));
        $this->assertSame([$item->id], $ids(['mood' => 'unhappy', 'caller' => $this->rakin->id]));
        $this->assertSame([$item->id], $ids(['flag' => 'earlier']));
        $page(['flag' => 'ordered'])->assertSee('No number matches.');
        $this->assertSame([$item->id], $ids(['q' => '+88 '.$item->phone])); // any way of writing the number
        $page(['sort' => 'unhappy', 'state' => 'nonsense'])->assertOk(); // unknown values are ignored
        $this->assertSame(100, $page(['per' => 100])->viewData('numbers')->perPage());
        // Coming back to the list opens it as it was left; a link that sets filters says clear=1.
        $this->get(route('calls.lists.show', $list))->assertRedirect(route('calls.lists.show', [$list, 'per' => 100]));
        $this->get(route('calls.lists.show', [$list, 'mood' => 'unhappy', 'clear' => 1]))->assertRedirect(route('calls.lists.show', [$list, 'mood' => 'unhappy']));
        $this->get(route('calls.lists.show', [$list, 'clear' => 1]));
        $this->get(route('calls.lists.show', $list))->assertOk();

        // A number opens with where it stands and every call with its file.
        $d = $this->getJson(route('calls.lists.item', [$list, $item->id]))->assertOk()->json();
        $this->assertSame(['Done', 'Talked', 1, 25], [$d['state'], $d['outcome'], $d['attempts'], $d['satisfaction']['value']]);
        $this->assertSame([['label' => 'Delivery', 'good' => false], ['label' => 'Product quality', 'good' => true]], $d['topics']);
        $this->assertSame('1:35', $d['calls'][0]['duration']);
        $this->assertSame(route('calls.proof', $call->id), $d['calls'][0]['proof']['url']);
        $this->assertTrue($d['calls'][0]['proof']['old']);
        $this->assertSame('Call 20260101.m4a', $d['calls'][0]['proof']['picked']);
        $this->getJson(route('calls.lists.item', [$list + 99, $item->id]))->assertNotFound(); // only through its own list

        // Callers do not get the manager's view.
        $this->actingAs($this->rakin)->getJson(route('calls.lists.item', [$list, $item->id]))->assertForbidden();
        $this->get(route('calls.lists.show', $list))->assertForbidden();
    }

    public function test_no_answer_comes_back_later_three_times_and_do_not_call_is_kept(): void
    {
        $list = $this->makeList([$this->rakin]);
        $shot = fn () => UploadedFile::fake()->image('log.png', 10 + ++$this->files, 10);
        $this->actingAs($this->rakin)->get(route('calls.work', $list));
        $item = $this->item($this->rakin, $list);

        // No answer: the call-log screenshot is the proof; it comes back in 3 hours, at most three tries.
        $this->post(route('calls.record', [$list, $item->id]), ['outcome' => 'no_answer'])->assertSessionHasErrors('proof');
        $this->post(route('calls.record', [$list, $item->id]), ['outcome' => 'no_answer', 'proof' => $shot()]);
        $row = DB::table('call_list_items')->find($item->id);
        $this->assertSame(['later', 1], [$row->state, $row->attempts]);
        $this->assertEqualsWithDelta(now()->addHours(3)->getTimestamp(), strtotime($row->next_at), 5);
        foreach ([2, 3] as $try) {
            DB::table('call_list_items')->where('id', $item->id)->update(['next_at' => now()->subMinute()]);
            DB::table('call_list_items')->where('id', '!=', $item->id)->where('state', 'in_hand')->update(['state' => 'waiting', 'user_id' => null]);
            $this->get(route('calls.work', $list)); // a due call-back comes before new numbers
            $this->assertSame($item->id, $this->item($this->rakin, $list)->id);
            $this->post(route('calls.record', [$list, $item->id]), ['outcome' => 'busy', 'proof' => $shot()]);
        }
        $this->assertSame(['done', 3], [DB::table('call_list_items')->find($item->id)->state, DB::table('call_list_items')->find($item->id)->attempts]);

        // Call later: a time is a must.
        $this->get(route('calls.work', $list));
        $next = $this->item($this->rakin, $list);
        $this->post(route('calls.record', [$list, $next->id]), ['outcome' => 'later', 'satisfaction' => 75, 'proof' => $this->fakeFile('c.mp3', 10, 'audio/mpeg')])->assertSessionHasErrors('later_at');
        $this->post(route('calls.record', [$list, $next->id]), ['outcome' => 'later', 'satisfaction' => 75, 'later_at' => now()->addDay()->format('Y-m-d\TH:i'), 'proof' => $this->fakeFile('c.mp3', 10, 'audio/mpeg')]);
        $this->assertSame('later', DB::table('call_list_items')->find($next->id)->state);

        // Do not call again: kept on the customer, out of every list, never in a new one.
        $this->get(route('calls.work', $list));
        $third = $this->item($this->rakin, $list);
        $other = $this->makeList([$this->pranta]);
        $this->actingAs($this->rakin)->post(route('calls.record', [$list, $third->id]), ['outcome' => 'do_not_call', 'satisfaction' => 0, 'proof' => $this->fakeFile('c.amr', 10)]);
        $this->assertNotNull(Customer::find($third->customer_id)->do_not_call_at);
        $this->assertSame('done', DB::table('call_list_items')->where('call_list_id', $other)->where('customer_id', $third->customer_id)->value('state'));
        $again = $this->makeList([$this->pranta]);
        $this->assertFalse(DB::table('call_list_items')->where('call_list_id', $again)->where('customer_id', $third->customer_id)->exists());

        // A file that is neither a recording nor a picture is refused.
        $this->actingAs($this->pranta)->get(route('calls.work', $again));
        $p = $this->item($this->pranta, $again);
        $this->post(route('calls.record', [$again, $p->id]), ['outcome' => 'no_answer', 'proof' => $this->fakeFile('x.exe', 10)])->assertSessionHasErrors('proof');
    }

    public function test_an_order_taken_on_the_call_is_linked_and_the_caller_stays(): void
    {
        (new CatalogSeeder)->run();
        (new OrderConfigSeeder)->run();
        OrderStatus::forget();
        Product::factory()->withVariant(700)->create(['name' => 'Ajwa Dates']);
        $this->rakin->roles()->attach($this->role(['orders.create', 'orders.view', 'orders.edit'], [], 'Orders')->id);
        $list = $this->makeList([$this->rakin]);
        $this->actingAs($this->rakin)->get(route('calls.work', $list))->assertSee('Take an order');
        $item = $this->item($this->rakin, $list);

        $done = $this->post(route('orders.store'), ['channel' => 'phone', 'ad_source' => 'organic', 'phone' => $item->phone, 'name' => $item->name, 'address_line' => 'Road 1', 'embed' => 1, 'call_item' => $item->id,
            'items' => [['variant_id' => ProductVariant::first()->id, 'qty' => 1]]]);
        $done->assertOk()->assertSee('stay', false);
        $orderId = (int) DB::table('orders')->max('id');
        $this->assertSame($orderId, DB::table('call_list_items')->find($item->id)->order_id);

        $this->post(route('calls.record', [$list, $item->id]), ['outcome' => 'ordered', 'satisfaction' => 100, 'proof' => $this->fakeFile('c.m4a', 10)]);
        $this->assertSame($orderId, DB::table('customer_calls')->value('order_id'));
        $this->actingAs($this->owner)->get(route('calls.lists.show', $list))->assertSee('Orders from these calls');
        $this->assertSame(1, app(CallListService::class)->progress(DB::table('call_lists')->find($list))['orders']);
    }

    public function test_managers_change_callers_and_pause(): void
    {
        $list = $this->makeList([$this->rakin]);
        $this->actingAs($this->rakin)->get(route('calls.work', $list));
        $held = $this->item($this->rakin, $list);
        $this->actingAs($this->owner)->put(route('calls.lists.update', $list), ['name' => 'Feedback July', 'purpose' => 'upsell', 'daily_target' => 40,
            'callers' => [$this->pranta->id], 'is_active' => 1])->assertRedirect();
        // Taken off the list: the number goes back, the list is gone from their page.
        $this->assertSame('waiting', DB::table('call_list_items')->find($held->id)->state);
        $this->actingAs($this->rakin)->get(route('calls.work', $list))->assertForbidden();
        $this->actingAs($this->pranta)->get(route('calls.mine'))->assertSeeText('0 / 40');
        $this->actingAs($this->owner)->put(route('calls.lists.update', $list), ['name' => 'Feedback July', 'purpose' => 'upsell', 'daily_target' => 40, 'callers' => [$this->pranta->id], 'is_active' => 0]);
        $this->actingAs($this->pranta)->get(route('calls.mine'))->assertDontSee('Feedback July');
        // Callers cannot manage.
        $this->get(route('calls.lists'))->assertForbidden();
    }

    public function test_review_fixes_pool_order_holds_and_do_not_call(): void
    {
        $list = $this->makeList([$this->rakin, $this->pranta]);
        $rec = fn () => $this->fakeFile('c.m4a', 10, 'audio/mp4');

        // Skip puts the number behind the others: the caller gets a different one next.
        $this->actingAs($this->rakin)->get(route('calls.work', $list));
        $first = $this->item($this->rakin, $list);
        $this->post(route('calls.skip', [$list, $first->id]));
        $this->get(route('calls.work', $list));
        $this->assertNotSame($first->id, $this->item($this->rakin, $list)->id);

        // A call-back left with someone who went away keeps its place: the next caller gets it before fresh numbers.
        $held = $this->item($this->rakin, $list);
        DB::table('call_list_items')->where('id', $held->id)->update(['attempts' => 1, 'next_at' => now()->subHour(), 'taken_at' => now()->subMinutes(31)]);
        $this->actingAs($this->pranta)->get(route('calls.work', $list));
        $this->assertSame($held->id, $this->item($this->pranta, $list)->id);

        // Being on the page (or tapping Call) keeps the hold: not handed on while it is worked.
        DB::table('call_list_items')->where('id', $held->id)->update(['taken_at' => now()->subMinutes(25)]);
        $this->postJson(route('calls.touch', [$list, $held->id]))->assertOk();
        $this->assertGreaterThan(now()->subMinute()->getTimestamp(), strtotime(DB::table('call_list_items')->find($held->id)->taken_at));

        // Saving a number that went to someone else meanwhile: a clear message, nothing saved.
        $this->actingAs($this->rakin)->get(route('calls.work', $list));
        $mine = $this->item($this->rakin, $list);
        DB::table('call_list_items')->where('id', $mine->id)->update(['user_id' => $this->pranta->id]);
        $this->post(route('calls.record', [$list, $mine->id]), ['outcome' => 'answered', 'satisfaction' => 50, 'proof' => $rec()])->assertSessionHasErrors('outcome');
        $this->assertSame(0, DB::table('customer_calls')->count());
        DB::table('call_list_items')->where('id', $mine->id)->update(['user_id' => $this->rakin->id]);

        // Do not call again also takes the customer's number out of someone else's hands in another list.
        $other = $this->makeList([$this->pranta]);
        $this->actingAs($this->pranta)->get(route('calls.work', $other));
        $theirs = $this->item($this->pranta, $other);
        DB::table('call_list_items')->where('id', $theirs->id)->update(['customer_id' => $mine->customer_id]);
        $this->actingAs($this->rakin)->post(route('calls.record', [$list, $mine->id]), ['outcome' => 'do_not_call', 'satisfaction' => 0, 'proof' => $rec()]);
        $this->assertSame(['done', null], [DB::table('call_list_items')->find($theirs->id)->state, DB::table('call_list_items')->find($theirs->id)->user_id]);

        // Merging keeps the wish: the customer left after a merge is not called either.
        $keep = Customer::where('primary_phone', '01733333333')->first();
        app(CustomerService::class)->merge($keep, Customer::find($mine->customer_id), $this->owner->id);
        $this->assertNotNull($keep->fresh()->do_not_call_at);
    }

    public function test_a_proof_is_judged_by_what_it_is_and_served_safely(): void
    {
        $list = $this->makeList([$this->rakin]);
        $this->actingAs($this->rakin)->get(route('calls.work', $list));
        $item = $this->item($this->rakin, $list);

        // A web page named like a picture is not a screenshot; a picture is not a recording.
        // A real file (its type read from the content, as on the server), named like a picture.
        $path = tempnam(sys_get_temp_dir(), 'p');
        file_put_contents($path, '<html><body><script>alert(1)</script></body></html>');
        $html = new UploadedFile($path, 'log.jpg', 'image/jpeg', null, true);
        $this->post(route('calls.record', [$list, $item->id]), ['outcome' => 'no_answer', 'proof' => $html])->assertSessionHasErrors('proof');
        // Any result takes a recording or a screenshot (the caller picks any file); only a fake picture is refused above.
        $this->post(route('calls.record', [$list, $item->id]), ['outcome' => 'answered', 'satisfaction' => 100, 'proof' => $this->fakeFile('call.m4a', 10, 'audio/mp4'), 'seconds' => 300]);

        $call = DB::table('customer_calls')->first();
        $this->assertStringEndsWith('.m4a', $call->proof_path);
        $r = $this->get(route('calls.proof', $call->id))->assertOk();
        $this->assertSame('audio/mp4', $r->headers->get('Content-Type'));
        $this->assertSame('nosniff', $r->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('sandbox', (string) $r->headers->get('Content-Security-Policy'));
    }

    public function test_work_time_reports_and_the_order_popup_see_list_calls(): void
    {
        Carbon::setTestNow('2026-10-18 13:00:00'); // a working day at midday (Friday is the day off)
        // The people were made before the clock was set (on the real date): they joined before the day looked at, as in
        // life. Left on the real date, the report rightly leaves out a day before someone joined, and the test broke
        // as soon as the calendar passed 18 October.
        DB::table('users')->update(['created_at' => '2026-09-01 09:00:00']);
        $list = $this->makeList([$this->rakin]);
        $this->actingAs($this->rakin)->get(route('calls.work', $list));
        $item = $this->item($this->rakin, $list);
        // Taken in the morning and saved after hours: never more than the 30-minute hold counts as work.
        DB::table('call_list_items')->where('id', $item->id)->update(['taken_at' => now()->subHours(9)]);
        $this->post(route('calls.record', [$list, $item->id]), ['outcome' => 'busy', 'proof' => UploadedFile::fake()->image('log.png', 10 + ++$this->files, 10)]);
        $call = DB::table('customer_calls')->first();
        $this->assertLessThanOrEqual(30 * 60, strtotime($call->ended_at) - strtotime($call->started_at));

        // Someone who only makes list calls is in Team Activity.
        $this->assertNotNull(app(WorkTime::class)->day(today())['people']->firstWhere('id', $this->rakin->id));
        // On their day off too, when they made list calls that day; with none, the day off leaves them out.
        Carbon::setTestNow('2026-10-16 13:00:00'); // a Friday, the day off
        $this->assertNull(app(WorkTime::class)->day(today())['people']->firstWhere('id', $this->rakin->id));
        DB::table('customer_calls')->insert(['phone' => $item->phone, 'direction' => 'out', 'user_id' => $this->rakin->id, 'call_list_item_id' => $item->id, 'started_at' => now()->subMinutes(5), 'ended_at' => now(), 'outcome' => 'busy']);
        $this->assertNotNull(app(WorkTime::class)->day(today())['people']->firstWhere('id', $this->rakin->id));
        Carbon::setTestNow('2026-10-18 13:00:00');

        // The calls report counts the proof as a recording.
        $this->actingAs($this->owner)->get(route('calls-report.index'))->assertOk();

        // A caller who may create orders but not browse them still gets the order popup.
        $taker = User::factory()->create(['is_active' => true]);
        $taker->roles()->attach($this->role(['calls.work', 'orders.create'], [], 'Caller who orders')->id);
        $other = $this->makeList([$taker]);
        $this->actingAs($taker)->get(route('calls.work', $other))->assertSee('Take an order')->assertSee('order-new.window', false);
    }

    /** Owner 2026-12-10: a list from the CRM's own orders, by amount, with who is called first. */
    public function test_a_list_is_made_from_crm_orders_by_amount_and_order(): void
    {
        (new OrderConfigSeeder)->run();
        app()->forgetInstance('order-statuses.map');
        Cache::forget('order_statuses:map');
        $n = 0;
        $order = function (string $phone, string $status, float $total, string $at = '2026-11-10') use (&$n) {
            DB::table('orders')->insert(['order_no' => 'IQT'.++$n, 'channel' => 'web', 'status_id' => OrderStatus::idFor($status), 'grand_total' => $total,
                'customer_id' => Customer::where('primary_phone', $phone)->value('id'), 'ship_name' => 'T5 TEST', 'ship_phone' => $phone, 'ship_address' => 'T5 TEST',
                'created_at' => $at.' 10:00:00', 'updated_at' => now()]);
        };
        $order('01711111111', 'delivered', 3000);
        $order('01711111111', 'delivered', 500, '2026-11-12');
        $order('01722222222', 'partial_delivered', 1500);
        $order('01733333333', 'cancelled', 5000);
        $order('01733333333', 'delivered', 0); // an exchange at ৳0 is not a purchase: never first by smallest
        $order('01755555555', 'delivered', 9000); // asked not to be called
        $order('01744444444', 'delivered', 2000, '2026-10-01'); // before the dates picked below
        $phones = fn (int $list) => DB::table('call_list_items')->where('call_list_id', $list)->orderBy('id')->pluck('phone')->all();

        // Biggest order first, orders of at least 1,000 only, in the dates picked.
        $list = $this->makeList([$this->rakin], ['import_id' => 'crm', 'amount_min' => 1000, 'sort' => 'highest', 'from' => '2026-11-01', 'to' => '2026-11-30']);
        $this->assertSame(['01711111111', '01722222222'], $phones($list));
        $this->actingAs($this->owner)->get(route('calls.lists'))->assertSee('CRM orders');
        // Smallest order first; most orders first.
        $this->assertSame(['01711111111', '01722222222'], $phones($this->makeList([$this->rakin], ['import_id' => 'crm', 'sort' => 'lowest', 'from' => '2026-11-01'])));
        $this->assertSame(['01722222222', '01744444444'], array_slice($phones($this->makeList([$this->rakin], ['import_id' => 'crm', 'amount_min' => 1500, 'sort' => 'lowest'])), 0, 2));
        $this->assertSame('01711111111', $phones($this->makeList([$this->rakin], ['import_id' => 'crm', 'sort' => 'most_orders']))[0]);
        // Oldest first: whose last order is the oldest (Kamal's in October) comes first.
        $this->assertSame(['01744444444', '01722222222', '01711111111'], $phones($this->makeList([$this->rakin], ['import_id' => 'crm', 'sort' => 'oldest'])));
        // In a file: Rahima's last order (20 July) is the newest, so she is last.
        $this->assertSame(['01722222222', '01733333333', '01711111111'], $phones($this->makeList([$this->rakin], ['sort' => 'oldest'])));
        // A file is sorted the same way: Rahima's biggest is 1,200, Karim's 900.
        $this->assertSame(['01711111111', '01722222222', '01733333333'], $phones($this->makeList([$this->rakin], ['sort' => 'highest'])));
        $this->assertSame(['01722222222'], $phones($this->makeList([$this->rakin], ['amount_min' => 850, 'amount_max' => 1000])));

        // Nobody matches: no empty list, the reason is said and what was typed stays.
        $before = DB::table('call_lists')->count();
        $this->post(route('calls.lists.store'), ['name' => 'T5 TEST none', 'purpose' => 'feedback', 'daily_target' => 2, 'import_id' => 'crm', 'amount_min' => 99999, 'callers' => [$this->rakin->id]])
            ->assertSessionHasErrors('import_id');
        $this->post(route('calls.lists.store'), ['name' => 'T5 TEST bad', 'purpose' => 'feedback', 'daily_target' => 2, 'import_id' => 'crm', 'amount_min' => 500, 'amount_max' => 100, 'callers' => [$this->rakin->id]])
            ->assertSessionHasErrors('amount_max');
        $this->post(route('calls.lists.store'), ['name' => 'T5 TEST x', 'purpose' => 'feedback', 'daily_target' => 2, 'import_id' => 'nothing', 'callers' => [$this->rakin->id]])
            ->assertSessionHasErrors('import_id');
        $this->assertSame($before, DB::table('call_lists')->count());
    }

    /** Owner 2026-12-10: the same number on two lists: the second caller sees and hears the first call. */
    public function test_a_caller_hears_earlier_calls_to_a_number_on_their_list(): void
    {
        $first = $this->makeList([$this->rakin]);
        $this->actingAs($this->rakin)->get(route('calls.work', $first));
        $item = $this->item($this->rakin, $first);
        $this->post(route('calls.record', [$first, $item->id]), ['outcome' => 'answered', 'satisfaction' => 75, 'note' => 'Offered honey, said next month',
            'proof' => $this->fakeFile('call.m4a', 10, 'audio/mp4'), 'seconds' => 120]);
        $call = DB::table('customer_calls')->first();

        // Pranta's list has the same number (only that one, so it is the one handed out).
        $second = $this->makeList([$this->pranta]);
        DB::table('call_list_items')->where('call_list_id', $second)->where('phone', '!=', $item->phone)->delete();
        $this->actingAs($this->pranta)->get(route('calls.work', $second))->assertOk()
            ->assertSee('Called before')->assertSee('Offered honey, said next month')->assertSee('Rakin')->assertSee('Feedback July')->assertSee('Play call');
        $this->get(route('calls.proof', $call->id))->assertOk();

        // A caller without that number on any of their lists may not listen.
        $outsider = User::factory()->create(['is_active' => true]);
        $outsider->roles()->attach($this->role(['calls.work'], [], 'Other caller')->id);
        $this->actingAs($outsider)->get(route('calls.proof', $call->id))->assertForbidden();
    }
}
