<?php

namespace App\Http\Controllers;

use App\Models\DeliveryZone;
use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\PaymentMethod;
use App\Models\StatusReason;
use App\Models\User;
use App\Models\VariantPrice;
use App\Services\ActivityLogger;
use App\Services\Calls\CallListService;
use App\Services\Customers\CustomerBlocker;
use App\Services\Orders\DeliveryCharges;
use App\Services\Orders\DeskService;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderMerger;
use App\Services\Orders\OrderPresence;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderStages;
use App\Services\Orders\OrderStateMachine;
use App\Services\Orders\VerificationEngine;
use App\Services\Orders\WooOrderSweep;
use App\Services\Work\ChatService;
use App\Support\Lists\ListState;
use App\Support\Units;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\ComponentAttributeBag;
use Illuminate\View\View;

class OrderController extends Controller
{
    /** The order list counts its matches up to this many (more shows as "10,000+"). */
    public const COUNT_CAP = 10000;

    public function __construct(private OrderService $orders, private OrderStateMachine $machine) {}

    public function index(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        // All orders is switched off (owner 2026-11-30): one order page. An old link or bookmark lands on the list
        // (Order activity, owner and managers) or on Order management (everyone else). ALL_ORDERS_PAGE=true brings
        // the page back (the tests keep it on until what they check is moved to Order management's tests).
        if (! config('app.all_orders_page')) {
            return redirect()->route($user->can('orders.reassign') ? 'orders.activity' : 'desk.index');
        }
        if (! $user->can('orders.reassign')) {
            return redirect()->route('desk.index');
        }
        $statusKeys = array_filter(array_column(OrderStatus::map(), 'key'));
        $list = ListState::from($request, ['id', 'grand_total'], [
            'tab' => ['take', 'mine', 'all'],
            'status' => $statusKeys,
            'channel' => array_keys(Order::CHANNELS),
            'moderator' => 'int',
            'from' => 'date',
            'to' => 'date',
        ], 'desc');
        $tab = $list->filter('tab') ?? 'all';
        $finals = array_keys(array_filter(OrderStatus::map(), fn ($s) => $s['final']));
        $q = trim($list->search);
        $digits = preg_replace('/\D/', '', $q);

        // Large, fast-growing list: simple pagination, indexed filters; the count above the list stops at COUNT_CAP.
        $query = Order::query()->visibleTo($user)
            ->select(['id', 'order_no', 'external_ref', 'channel', 'status_id', 'moderator_id', 'ship_name', 'ship_phone', 'grand_total', 'cod_amount',
                'is_duplicate_flag', 'duplicate_of_no', 'duplicate_items', 'duplicate_address', 'website_unpaid_at', 'packed_version', 'current_version', 'edited_after_pack', 'created_at'])
            ->addSelect(['courier' => DB::table('shipments')->select('courier')->whereColumn('shipments.id', 'orders.active_shipment_id')->limit(1),
                'courier_status' => DB::table('shipments')->select('courier_status')->whereColumn('shipments.id', 'orders.active_shipment_id')->limit(1)])
            ->with('moderator:id,name')
            // Status Cancelled: why, by whom and when; the newest cancel first (unless sorted by total).
            ->when($list->filter('status') === 'cancelled', function ($w) {
                $last = fn () => DB::table('order_events as e')->whereColumn('e.order_id', 'orders.id')->where('e.to_status_id', OrderStatus::idFor('cancelled'))->orderByDesc('e.id')->limit(1);
                $w->addSelect(['cancelled_at' => $last()->select('e.created_at'),
                    'cancel_reason' => $last()->join('status_reasons as r', 'r.id', '=', 'e.reason_id')->select('r.label_en'),
                    'cancelled_by' => $last()->join('users as u', 'u.id', '=', 'e.user_id')->select('u.name')]);
            })
            ->when($tab === 'take', fn ($w) => app(DeskService::class)->whereWaiting($w))
            ->when($tab === 'mine', fn ($w) => $w->where('moderator_id', $user->id)->whereNotIn('status_id', $finals))
            ->when($list->filter('status'), fn ($w, $k) => $w->where('status_id', OrderStatus::idFor($k)))
            ->when($list->filter('channel'), fn ($w, $c) => $w->where('channel', $c))
            ->when($list->filter('moderator'), fn ($w, $id) => $w->where('moderator_id', $id))
            ->when($list->filter('from'), fn ($w, $d) => $w->where('created_at', '>=', $d.' 00:00:00'))
            ->when($list->filter('to'), fn ($w, $d) => $w->where('created_at', '<=', $d.' 23:59:59'))
            ->when($q !== '', function ($w) use ($q, $digits) {
                // CN or tracking code (also of a deleted older parcel): looked up first, so the main query is
                // indexed columns OR'ed together (not a subquery evaluated per row: that scanned every order).
                $byCn = DB::table('shipments')->where('consignment_id', $q)->orWhere('tracking_code', strtoupper($q))->limit(20)->pluck('order_id')->all();
                $w->where(fn ($s) => $s
                    ->where('order_no', strtoupper($q))
                    ->when(strlen($digits) >= 4, fn ($s) => $s->orWhere('ship_phone', 'like', (str_starts_with($digits, '0') ? $digits : '0'.$digits).'%')->orWhere('order_no', 'IQ'.$digits))
                    ->orWhere('ship_name', 'like', $q.'%')
                    ->when($byCn, fn ($s) => $s->orWhereIn('id', $byCn)));
            })
            ->tap(fn ($w) => $list->filter('status') === 'cancelled' && $list->sort === 'id' ? $w->orderByDesc('cancelled_at')->orderByDesc('id') : $list->applySort($w));
        $orders = (clone $query)->simplePaginate($list->perPage)->withQueryString();
        // How many match, counted only up to the cap (shown as "10,000+"): cheap even on a big table.
        $total = DB::query()->fromSub((clone $query)->reorder()->setEagerLoads([])->select('orders.id')->limit(self::COUNT_CAP + 1), 'x')->count();

        $counts = [
            'take' => app(DeskService::class)->whereWaiting(Order::visibleTo($user))->count(),
            'mine' => Order::where('moderator_id', $user->id)->whereNotIn('status_id', $finals)->count(),
        ];

        return view('orders.index', [
            'orders' => $orders,
            'total' => $total,
            'list' => $list,
            'tab' => $tab,
            'counts' => $counts,
            'statuses' => OrderStatus::map(),
            'moderatorOptions' => $user->permissionScope('orders.view') === 'all' ? User::where('is_active', true)->orderBy('name')->pluck('name', 'id')->all() : [],
        ]);
    }

    public function create(Request $request): View
    {
        // From the Chat window: the order starts on that chat's channel (only one of the person's own).
        $chatChannels = app(ChatService::class)->channelsFor($request->user());
        $chatChannel = $chatChannels->firstWhere('id', $request->integer('chat_channel'));

        return view('orders.create', [
            'chatChannels' => $chatChannels,
            'chatChannel' => $chatChannel,
            'zones' => DeliveryZone::where('is_active', true)->orderBy('sort_order')->pluck('name', 'id')->all(),
            'methods' => PaymentMethod::where('is_active', true)->get(['id', 'name', 'requires_trx_id']),
            'districts' => config('bd.districts'),
            'discountLimit' => (float) settings('orders.discount_limit'),
            'districts' => config('bd.districts'),
        ]);
    }

    public function store(Request $request): RedirectResponse|Response
    {
        $data = $request->validate([
            'channel' => ['required', Rule::in(array_keys(Order::manualChannels()))],
            'ad_source' => ['required', Rule::in(array_keys(Order::SOURCES))],
            'ad_code' => ['nullable', 'string', 'max:100'],
            'phone' => ['required', 'string', 'max:20'],
            'alt_phone' => ['nullable', 'string', 'max:20'],
            'name' => ['required', 'string', 'max:150'],
            'customer_address_id' => ['nullable', 'integer'],
            'address_line' => ['nullable', 'required_without:customer_address_id', 'string', 'max:500'],
            'district' => ['nullable', 'string', 'max:60'],
            'thana' => ['nullable', 'string', 'max:80'],
            'zone_id' => ['nullable', Rule::exists('delivery_zones', 'id')],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.variant_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'items.*.line_discount' => ['nullable', 'numeric', 'min:0'],
            // A custom size on a line: another amount than the listed one, with its price typed (OrderService::customItem).
            'items.*.custom' => ['nullable', 'boolean'],
            'items.*.custom_qty' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
            'items.*.custom_unit' => ['nullable', Rule::in(array_keys(Units::CUSTOM))],
            'items.*.custom_price' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'items.*.pack_qty' => ['nullable', 'numeric', 'gt:0', 'max:1000000'],
            'items.*.pack_of' => ['nullable', Rule::in(Units::PACK_OF)],
            'order_discount' => ['nullable', 'numeric', 'min:0'],
            'customer_note' => ['nullable', 'string', 'max:500'],
            'delivery_by' => ['nullable', Rule::in(array_keys(\App\Services\Courier\OwnDelivery::choices()))],
            'advance.method_id' => ['nullable', 'integer'],
            'advance.amount' => ['nullable', 'numeric', 'min:0'],
            'advance.transaction_id' => ['nullable', 'string', 'max:100'],
            'advance.sender_number' => ['nullable', 'string', 'max:20'],
            'chat_channel_id' => ['nullable', 'integer'],
            'call_item' => ['nullable', 'integer'],
        ]);
        if (! empty($data['chat_channel_id'])) {
            $chat = app(ChatService::class)->channelsFor($request->user())->firstWhere('id', (int) $data['chat_channel_id']);
            if (! $chat) {
                throw ValidationException::withMessages(['chat_channel_id' => __('This chat channel is not yours.')]);
            }
        }

        if (($data['delivery_by'] ?? null) === 'own' && ! $request->user()->can('orders.own_delivery')) {
            throw ValidationException::withMessages(['delivery_by' => __('You are not allowed to choose Own delivery. Ask a manager.')]);
        }

        $order = $this->orders->create($data, $request->user());
        app(VerificationEngine::class)->run($order);
        $this->confirmTakenOrder($order->refresh(), $request->user());

        $message = __('Order :no created.', ['no' => $order->order_no]);
        // Taken during a call from a call list: linked to that call, and the caller stays on the call.
        $linked = ! empty($data['call_item']) && app(CallListService::class)->linkOrder((int) $data['call_item'], $order->id, $request->user());
        // Or made after the call was saved as Ordered: linked to that call all the same.
        if (! $linked && empty($data['call_item'])) {
            app(CallListService::class)->linkLater($order, $request->user());
        }
        // Made from the New order popup (Communication): the page behind it goes to Order management.
        if ($request->boolean('embed')) {
            if (empty($data['call_item'])) {
                session()->flash('success', $message);
            }

            return response()->view('orders.create-done', ['order' => $order, 'stay' => ! empty($data['call_item']), 'linked' => $linked]);
        }

        return redirect()->route('orders.show', $order)->with('success', $message);
    }

    public function show(Order $order, Request $request): View|RedirectResponse
    {
        $user = $request->user();
        abort_unless(Order::visibleTo($user)->whereKey($order->id)->exists(), 403);

        // One order view (owner 2026-11-30): a link to an order (search, a notification, a report) opens it in Order
        // management, on the tab of its stage. This page stays for the popup (embed=1) and for who cannot open it
        // there: no Order management, or somebody else's order without the right to see everyone's.
        if (! config('app.all_orders_page') && ! $request->boolean('embed') && $user->can('orders.edit')
            && ($order->moderator_id === $user->id || $user->permissionScope('orders.view') === 'all')) {
            $key = OrderStatus::map()[$order->status_id]['key'];
            $tab = match (true) {
                $key === 'new' => 'verify',
                $key === 'record_verified' => 'call',
                $key === 'no_answer' => 'again', // a No response order is always in Call again (owner 2026-12-12), due or not
                // Call, Call again or On hold, by the same rules as the tabs (owner 2026-12-12).
                $key === 'hold' => OrderStages::holdTab($order->id),
                $key === 'confirmed' => in_array($order->booking_state, ['none', 'failed'], true) ? 'send' : 'packaging',
                in_array($key, ['handed_over', 'in_transit'], true) => 'courier',
                in_array($key, ['delivered', 'partial_delivered'], true) => 'delivered',
                in_array($key, ['returned', 'cancelled'], true) => $key,
                default => 'packaging',
            };

            return redirect()->route('desk.index', ['tab' => $tab, 'order' => $order->id]);
        }

        $order->load(['items.variant:id,product_id', 'items.variant.product:id,image_url', 'moderator:id,name', 'zone:id,name', 'customer:id,name,orders_count,delivered_count,returned_count,risk_level', 'holdReason:id,label_en']);
        $notes = DB::table('order_notes as n')->leftJoin('users as u', 'u.id', '=', 'n.user_id')
            ->where('n.order_id', $order->id)->orderByDesc('n.id')->limit(200)
            ->get(['n.id', 'n.note_type', 'n.body', 'n.created_at', 'n.status_at_time_id', 'n.meta', 'u.name as user']);
        $payments = DB::table('order_payments as p')->join('payment_methods as m', 'm.id', '=', 'p.method_id')
            ->where('p.order_id', $order->id)->orderBy('p.id')
            ->get(['p.id', 'p.payment_type', 'p.amount', 'p.transaction_id', 'p.status', 'p.counts_now', 'p.received_at', 'm.name as method']);

        $amendments = DB::table('order_amendments as a')->join('users as u', 'u.id', '=', 'a.requested_by')
            ->join('status_reasons as r', 'r.id', '=', 'a.reason_id')
            ->where('a.order_id', $order->id)->where('a.approval_status', 'pending')
            ->get(['a.id', 'a.changes', 'a.amount_diff', 'a.created_at', 'u.name as by', 'r.label_en as reason']);

        $verification = DB::table('verification_runs as v')->leftJoin('verification_rules as r', 'r.id', '=', 'v.matched_rule_id')
            ->where('v.order_id', $order->id)->orderByDesc('v.id')->first(['v.outcome', 'v.inputs_snapshot', 'v.created_at', 'r.name as rule']);

        return view('orders.show', [
            'order' => $order,
            'verification' => $verification,
            'amendments' => $amendments,
            'canEdit' => OrderStatus::map()[$order->status_id]['edit_policy'] !== 'locked'
                && ($order->moderator_id === $user->id || $user->permissionScope('orders.view') === 'all') && $user->can('orders.edit'),
            'notes' => $notes,
            'payments' => $payments,
            'paymentMethods' => DB::table('payment_methods')->where('is_active', true)->orderBy('id')->pluck('name', 'id')->all(),
            'statuses' => OrderStatus::map(),
            'targets' => $this->machine->allowedTargets($order, $user),
            'reasons' => ['cancel' => StatusReason::staffOptions('cancel'), 'hold' => StatusReason::staffOptions('hold'), 'status' => StatusReason::options('status'), 'return' => StatusReason::options('return'), 'reassign' => StatusReason::options('reassign')],
            // Give to: only people who take orders, never an owner (owner 2026-12-10: no Super Admin in any list work is given from).
            'staffOptions' => $user->can('orders.reassign') ? User::where('is_active', true)->orderBy('name')->get(['id', 'name'])
                ->filter(fn ($u) => ! $u->isOwner() && $u->can('orders.take'))->pluck('name', 'id')->all() : [],
        ]);
    }

    public function transition(Order $order, Request $request): RedirectResponse
    {
        $user = $request->user();
        $this->authorizeWork($order, $user); // visible, taken (Take next), one at a time

        $data = $request->validate([
            'to' => ['required', 'string'],
            'reason_id' => ['nullable', 'integer'],
            'note' => ['nullable', 'string', 'max:500'],
            'lock_version' => ['required', 'integer'],
            'hold_expected_date' => ['nullable', 'date', 'after_or_equal:today'],
        ]);

        // Proof of a real call: a website order is confirmed by hand only after a logged call.
        if ($data['to'] === 'confirmed' && $order->channel === 'web'
            && ! DB::table('order_notes')->where('order_id', $order->id)->where('note_type', 'call')->exists()) {
            throw ValidationException::withMessages(['status' => __('Log the call first (Order management, or add a Call note below).')]);
        }

        if ($data['to'] === 'confirmed' && $this->orders->hasUncheckedAdvance($order) && OrderStatus::map()[$order->status_id]['key'] !== 'hold') {
            $this->orders->parkForPaymentCheck($order, $user, $data['note'] ?? null);

            return back()->with('success', __(':no waits in On hold for the payment check, then goes to booking by itself.', ['no' => $order->order_no]));
        }
        if ($data['to'] === 'hold') {
            app(DeskService::class)->checkHold($user, $order, $data['hold_expected_date'] ?? null, isset($data['reason_id']) ? (int) $data['reason_id'] : null);
        }
        $this->machine->transition($order, $data['to'], $user, 'user', $data['reason_id'] ?? null, $data['note'] ?? null, (int) $data['lock_version']);
        if ($data['to'] === 'hold' && ! empty($data['hold_expected_date'])) {
            $order->forceFill(['hold_expected_date' => $data['hold_expected_date']])->save();
        }

        return back()->with('success', __('Order :no is now :s.', ['no' => $order->order_no, 's' => OrderStatus::map()[$order->status_id]['name']]));
    }

    /** Booked by mistake: back to Call; the parcel is deleted at the courier by hand. */
    public function takeBack(Order $order, Request $request, DeskService $desk): RedirectResponse
    {
        $data = $request->validate(['why' => ['required', 'string', 'min:5', 'max:300']]);
        $desk->takeBack($order, $request->user(), $data['why']);

        return back()->with('success', __(':no is back in Call. Delete its parcel at the courier, then press Deleted.', ['no' => $order->order_no]));
    }

    /** The customer cancelled after the courier took the parcel: the managers are asked to get it back. */
    public function returnAsk(Order $order, Request $request, DeskService $desk): RedirectResponse
    {
        abort_unless(Order::visibleTo($request->user())->whereKey($order->id)->exists(), 403);
        $data = $request->validate(['why' => ['required', 'string', 'min:5', 'max:300']]);
        $desk->askReturn($order, $request->user(), $data['why']);

        return back()->with('success', __('Return asked for :no. The managers are told to ask Steadfast.', ['no' => $order->order_no]));
    }

    /** A manager told Steadfast to return the parcel. */
    public function courierTold(Order $order, Request $request, DeskService $desk): RedirectResponse
    {
        $desk->markCourierTold($order, $request->user());

        return back()->with('success', __('Saved: Steadfast was told to return :no.', ['no' => $order->order_no]));
    }

    /** The COD was changed by hand in the courier's panel. */
    public function codUpdated(Order $order, Request $request): RedirectResponse
    {
        $this->authorizeWork($order, $request->user());
        $this->orders->markCodUpdated($order, $request->user());

        return back()->with('success', __('COD confirmed at the courier. :no can be handed over.', ['no' => $order->order_no]));
    }

    /** The booking of a cancelled order was deleted by hand in the courier's panel. */
    public function courierCancelled(Order $order, Request $request): RedirectResponse
    {
        $this->authorizeWork($order, $request->user());
        $this->orders->markCourierCancelled($order, $request->user());

        return back()->with('success', __('Parcel :no is cancelled at the courier too.', ['no' => $order->order_no]));
    }

    /** Screens with this order open check in here every few seconds (who else is on it, who is editing). */
    public function presence(Order $order, Request $request, OrderPresence $presence): JsonResponse
    {
        abort_unless(Order::visibleTo($request->user())->whereKey($order->id)->exists(), 403);
        $data = $request->validate(['mode' => ['required', Rule::in(['view', 'edit', 'leave'])], 'take_over' => ['nullable', 'boolean']]);

        return response()->json($presence->checkIn($order, $request->user(), $data['mode'],
            ($data['take_over'] ?? false) && $request->user()->can('orders.reassign')));
    }

    public function note(Order $order, Request $request): RedirectResponse|JsonResponse
    {
        abort_unless(Order::visibleTo($request->user())->whereKey($order->id)->exists(), 403);
        $data = $request->validate(['type' => ['required', Rule::in(['manual', 'chat', 'packing'])], 'body' => ['required', 'string', 'max:2000']]);
        $this->orders->note($order, $data['type'], $data['body'], $request->user());
        if ($data['type'] === 'packing') {
            // Gathered on the order so the packing list, scan screen and A4 sheet read it with the order (no extra query).
            $order->forceFill(['packer_note' => trim(($order->packer_note ? $order->packer_note."\n" : '').$data['body'])])->save();
        }

        // Added from a page that stays open (Order management): send back the entry so it can slide into the history.
        if ($request->expectsJson()) {
            $entry = (object) ['note_type' => $data['type'], 'body' => $data['body'], 'user' => $request->user()->name, 'created_at' => now()];

            return response()->json(['html' => view('components.timeline', ['entries' => [$entry], 'attributes' => new ComponentAttributeBag])->render()]);
        }

        return back()->with('success', __('Note added.'));
    }

    public function reassign(Order $order, Request $request): RedirectResponse
    {
        $data = $request->validate(['user_id' => ['required', Rule::exists('users', 'id')->where('is_active', true)], 'reason_id' => ['required', Rule::exists('status_reasons', 'id')->where('reason_type', 'reassign')]]);
        $this->orders->reassign($order, $request->user(), User::findOrFail($data['user_id']), (int) $data['reason_id']);

        return back()->with('success', __('Reassigned.'));
    }

    public function verifyPayment(Order $order, int $payment, Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('payments.verify') || $request->user()->can('orders.approve'), 403);
        $data = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject'])]]);
        $this->orders->verifyPayment($order, $payment, $data['decision'] === 'approve', $request->user());

        return back()->with('success', __('Payment updated.'));
    }

    /** Money the customer sent after the order was placed (bKash and so on). */
    public function storePayment(Order $order, Request $request): RedirectResponse
    {
        $this->authorizeWork($order, $request->user());
        $data = $request->validate([
            'advance.method_id' => ['required', 'integer'],
            'advance.amount' => ['required', 'numeric', 'min:1'],
            'advance.transaction_id' => ['nullable', 'string', 'max:100'],
            'advance.sender_number' => ['nullable', 'string', 'max:20'],
        ]);
        // From the advance box on a website order: the moderator called and the customer sent it, so the call is logged
        // and (once the advance counts) the order goes on to booking instead of a second call.
        if ($request->boolean('called') && $order->channel === 'web' && $order->advance_required) {
            $this->orders->note($order, 'call', trim(__('Called: customer sent the advance').($request->input('note') ? ' · '.$request->input('note') : '')), $request->user(), ['outcome' => 'confirmed']);
        }
        $this->orders->addPayment($order, $data['advance'] + ['payment_type' => 'advance'], $request->user());

        return back()->with('success', __('Payment saved. It is checked on the Payments page.'));
    }

    public function advanceWillPayBy(Order $order, Request $request): RedirectResponse
    {
        $this->authorizeWork($order, $request->user());
        $data = $request->validate(['date' => ['required', 'date', 'after_or_equal:today'], 'note' => ['required', 'string', 'min:3', 'max:500']]);
        $this->orders->advanceWillPayBy($order, $request->user(), $data['date'], $data['note']);

        return back()->with('success', __('Noted. You are reminded on :d.', ['d' => Carbon::parse($data['date'])->format('d M')]));
    }

    /** "Ask admin: process without advance". */
    public function askWaiver(Order $order, Request $request): RedirectResponse
    {
        $this->authorizeWork($order, $request->user());
        $data = $request->validate(['why' => ['required', 'string', 'min:5', 'max:300']]);
        $this->orders->requestAdvanceWaiver($order, $request->user(), $data['why']);

        return back()->with('success', __('Asked. You get a notice when an admin decides.'));
    }

    /** A small order: the moderator lets it go without the advance themselves, with a reason. */
    public function selfWaiver(Order $order, Request $request): RedirectResponse
    {
        $this->authorizeWork($order, $request->user());
        $data = $request->validate(['why' => ['required', 'string', 'min:5', 'max:300']]);
        $this->orders->selfWaiveAdvance($order, $request->user(), $data['why']);

        return back()->with('success', __(':no goes on without advance.', ['no' => $order->order_no]));
    }

    public function decideWaiver(Order $order, Request $request): RedirectResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:allow,refuse']]);
        abort_if((int) $order->advance_waiver_requested_by === $request->user()->id, 403, __('Your own request is decided by another manager.'));
        $this->orders->decideAdvanceWaiver($order, $request->user(), $data['decision'] === 'allow');

        return back()->with('success', $data['decision'] === 'allow' ? __(':no goes on without advance.', ['no' => $order->order_no]) : __(':no keeps waiting for the advance.', ['no' => $order->order_no]));
    }

    /** Block the customer from this order (and cancel it, and block on the website): owner and managers. */
    public function block(Order $order, Request $request): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:200'],
            'types' => ['nullable', 'array'], 'types.*' => [Rule::in(['phone', 'device', 'ip'])],
            'days' => ['nullable', Rule::in(['0', '7', '30', 0, 7, 30])],
            'cancel' => ['nullable', 'boolean'],
            'cancel_reason_id' => [Rule::requiredIf(fn () => $request->boolean('cancel') && ! OrderStatus::map()[$order->status_id]['final']), 'nullable', 'integer'],
        ]);
        $data['cancel'] = $request->boolean('cancel');

        return back()->with('success', app(CustomerBlocker::class)->block($order, $request->user(), $data));
    }

    /** The IP a website order came from, read when the Block popup opens. */
    public function blockInfo(Order $order): JsonResponse
    {
        return response()->json(['ip' => app(CustomerBlocker::class)->ip($order)]);
    }

    public function unblock(Order $order, Request $request): RedirectResponse
    {
        return back()->with('success', app(CustomerBlocker::class)->unblock($order, $request->user()));
    }

    /** Out of stock or pre-order: the moderator asks an admin to let it be confirmed without the stock. */
    public function askStockWaiver(Order $order, Request $request): RedirectResponse
    {
        $this->authorizeWork($order, $request->user());
        $data = $request->validate(['why' => ['required', 'string', 'min:5', 'max:300']]);
        $this->orders->requestStockWaiver($order, $request->user(), $data['why']);

        return back()->with('success', __('Asked. You get a notice when an admin decides.'));
    }

    /** Send the items in stock now, the rest waits on a linked order (SplitDelivery). */
    public function split(Order $order, Request $request): RedirectResponse
    {
        $this->authorizeWork($order, $request->user());
        $data = $request->validate(['rest_delivery' => ['nullable', 'numeric', 'min:0', 'max:2000'], 'later' => ['nullable', 'array'], 'later.*' => ['integer'],
            'rest_date' => ['nullable', 'date', 'after:today']], ['rest_date.after' => __('The day for the later parcel must be after today.')]);
        $rest = app(\App\Services\Orders\SplitDelivery::class)->split($order, $request->user(), (float) ($data['rest_delivery'] ?? 0), $data['later'] ?? [], $data['rest_date'] ?? null);

        return back()->with('success', __(':no is confirmed with the items that go now. The rest waits on :rest.', ['no' => $order->order_no, 'rest' => $rest->order_no]));
    }

    public function decideStockWaiver(Order $order, Request $request): RedirectResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:allow,refuse']]);
        $this->orders->decideStockWaiver($order, $request->user(), $data['decision'] === 'allow');

        return back()->with('success', $data['decision'] === 'allow' ? __(':no may be confirmed without stock.', ['no' => $order->order_no]) : __(':no needs the stock first.', ['no' => $order->order_no]));
    }

    public function edit(Order $order, Request $request): View
    {
        $this->authorizeWork($order, $request->user());
        abort_if(OrderStatus::map()[$order->status_id]['edit_policy'] === 'locked', 403, __('This order can no longer be edited.'));
        $order->load('items.variant:id,product_id,name,unit,weight_g', 'items.variant.product:id,name');

        return view('orders.edit', [
            'order' => $order,
            'items' => $this->editLines($order, $request->old('items')),
            'zones' => DeliveryZone::where('is_active', true)->orderBy('sort_order')->pluck('name', 'id')->all(),
            'reasons' => StatusReason::options('amendment'),
            'policy' => OrderStatus::map()[$order->status_id]['edit_policy'],
            'orderDiscount' => app(OrderEditor::class)->orderDiscount($order),
            'paid' => (float) $order->advance_verified, // what the saved COD already takes off (OrderCalculator::applyPayments)
            'discountLimit' => (float) settings('orders.discount_limit'),
        ]);
    }

    /**
     * Lines for the edit form. After a save that came back with an error, the
     * lines as the person left them (added, removed, changed), not the saved
     * ones, so nothing they did is lost. Lines already on the order keep the
     * price they were sold at; new ones show today's online price.
     */
    private function editLines(Order $order, ?array $typed): Collection
    {
        $sold = $order->items->keyBy('variant_id');
        // Pictures of every line in one query (sold lines and lines typed since).
        $images = DB::table('product_variants as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->whereIn('v.id', $sold->keys()->merge(collect($typed ?? [])->pluck('variant_id'))->map(fn ($id) => (int) $id)->filter()->unique()->all())
            ->pluck('p.image_url', 'v.id');
        // What a custom size needs to know about each item: its size, its product's packs and today's listed price.
        $ids = $sold->keys()->merge(collect($typed ?? [])->pluck('variant_id'))->map(fn ($id) => (int) $id)->filter()->unique()->all();
        $listId = DB::table('price_lists')->where('system_key', 'online')->value('id');
        $about = DB::table('product_variants as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->leftJoin('variant_prices as vp', fn ($j) => $j->on('vp.variant_id', '=', 'v.id')->where('vp.price_list_id', $listId))
            ->whereIn('v.id', $ids)->get(['v.id', 'v.size_qty', 'v.size_unit', 'p.packs', 'vp.regular_price', 'vp.sale_price', 'vp.sale_starts_at', 'vp.sale_ends_at'])->keyBy('id');
        $custom = function (int $id) use ($about) {
            $a = $about[$id] ?? null;

            return ['size_qty' => $a?->size_qty !== null ? (float) $a->size_qty : null, 'size_unit' => $a?->size_unit, 'packs' => (object) (json_decode((string) ($a?->packs ?? ''), true) ?: []),
                'list' => $a && $a->regular_price !== null ? (float) (new VariantPrice((array) $a))->effective() : null];
        };
        // A custom line shows the item as listed (its name without the custom amount, today's listed price), so the
        // amount and price boxes under it are the one place that says what was sold.
        $line = fn ($i) => [
            'variant_id' => $i->variant_id, 'label' => ! $i->custom_unit ? $i->name_snapshot : ($i->variant?->product
                ? Units::itemName($i->variant->product->name, $i->variant->name) // the listed size, left out of a custom line's name
                : preg_replace('/ · [^·]+ \(custom\)$/u', '', $i->name_snapshot)),
            'image' => $images[$i->variant_id] ?? null, 'sub' => $i->sku_snapshot, 'price' => $i->custom_unit ? (float) ($custom((int) $i->variant_id)['list'] ?? $i->unit_price) : (float) $i->unit_price,
            'unit' => $i->unit, 'weight_g' => (int) ($i->variant?->weight_g ?? 0), 'qty' => (float) $i->qty, 'line_discount' => $i->custom_unit ? 0.0 : (float) $i->line_discount,
            'custom' => (bool) $i->custom_unit, 'custom_qty' => $i->custom_unit ? (float) $i->custom_qty : '', 'custom_unit' => $i->custom_unit, 'custom_price' => $i->custom_unit ? (float) $i->line_total : '',
        ] + $custom((int) $i->variant_id);
        if (! is_array($typed) || $typed === []) {
            return $order->items->map($line)->values();
        }

        $ids = collect($typed)->pluck('variant_id')->map(fn ($id) => (int) $id)->filter()->unique();
        $online = DB::table('price_lists')->where('system_key', 'online')->value('id');
        $variants = DB::table('product_variants as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->leftJoin('variant_prices as vp', fn ($j) => $j->on('vp.variant_id', '=', 'v.id')->where('vp.price_list_id', $online))
            ->whereIn('v.id', $ids)
            ->get(['v.id', 'v.sku', 'v.name as variant', 'v.unit', 'v.weight_g', 'p.name as product', 'vp.regular_price', 'vp.sale_price', 'vp.sale_starts_at', 'vp.sale_ends_at'])
            ->keyBy('id');

        return collect($typed)->map(function ($t) use ($sold, $variants, $line, $images, $custom) {
            $id = (int) ($t['variant_id'] ?? 0);
            if (isset($sold[$id])) {
                $row = $line($sold[$id]);
            } elseif ($v = $variants[$id] ?? null) {
                $row = [
                    'variant_id' => $id, 'label' => $v->product.' · '.$v->variant, 'image' => $images[$id] ?? null, 'sub' => $v->sku,
                    'price' => $v->regular_price === null ? 0.0 : (float) (new VariantPrice((array) $v))->effective(),
                    'unit' => $v->unit, 'weight_g' => (int) $v->weight_g, 'qty' => 1.0, 'line_discount' => 0.0,
                ] + $custom($id);
            } else {
                return null;
            }

            // The custom size as the person left it (ticked or not, amount, unit, price, what a pack holds).
            $typedCustom = ['custom' => ! empty($t['custom']), 'custom_qty' => $t['custom_qty'] ?? '', 'custom_unit' => $t['custom_unit'] ?? null, 'custom_price' => $t['custom_price'] ?? '',
                'pack_qty' => $t['pack_qty'] ?? '', 'pack_of' => $t['pack_of'] ?? null];

            return ['qty' => (float) ($t['qty'] ?? $row['qty']), 'line_discount' => (float) ($t['line_discount'] ?? 0)] + $typedCustom + $row;
        })->filter()->values();
    }

    public function amend(Order $order, Request $request, OrderEditor $editor): RedirectResponse|Response
    {
        $this->authorizeWork($order, $request->user());
        if ($other = app(OrderPresence::class)->editorOtherThan($order->id, $request->user()->id)) {
            throw ValidationException::withMessages(['order' => __(':n is editing this order. Wait until they finish.', ['n' => $other['name']])]);
        }
        $data = $request->validate([
            'lock_version' => ['required', 'integer'],
            'reason_id' => ['required', Rule::exists('status_reasons', 'id')->where('reason_type', 'amendment')],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.variant_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'numeric', 'gt:0'],
            'items.*.line_discount' => ['nullable', 'numeric', 'min:0'],
            // A custom size on a line: another amount than the listed one, with its price typed (OrderService::customItem).
            'items.*.custom' => ['nullable', 'boolean'],
            'items.*.custom_qty' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
            'items.*.custom_unit' => ['nullable', Rule::in(array_keys(Units::CUSTOM))],
            'items.*.custom_price' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'items.*.pack_qty' => ['nullable', 'numeric', 'gt:0', 'max:1000000'],
            'items.*.pack_of' => ['nullable', Rule::in(Units::PACK_OF)],
            'order_discount' => ['nullable', 'numeric', 'min:0'],
            'ship_name' => ['required', 'string', 'max:150'],
            'ship_phone' => ['required', 'string', 'max:20'],
            'ship_alt_phone' => ['nullable', 'string', 'max:20'],
            'ship_address' => ['required', 'string', 'max:500'],
            'ship_district' => ['nullable', 'string', 'max:60'],
            'ship_thana' => ['nullable', 'string', 'max:80'],
            'zone_id' => ['nullable', Rule::exists('delivery_zones', 'id')],
        ]);

        $result = $editor->request($order, $data, (int) $data['reason_id'], $request->user(), (int) $data['lock_version']);

        $message = $result['applied'] ? __('Order updated.') : __('Change sent to a manager for approval.');
        // Saved from the edit popup: the page behind it reloads and shows the message.
        if ($request->boolean('embed')) {
            session()->flash('success', $message);

            return response()->view('orders.edit-done');
        }

        return redirect()->route('orders.show', $order)->with('success', $message);
    }

    public function decideAmendment(Order $order, int $amendment, Request $request, OrderEditor $editor): RedirectResponse
    {
        $data = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject'])]]);
        $editor->decide($order, $amendment, $data['decision'] === 'approve', $request->user());

        return back()->with('success', $data['decision'] === 'approve' ? __('Change approved and applied.') : __('Change rejected.'));
    }

    /**
     * An order taken in a chat or a call was confirmed in that talk: straight to Confirmed (then booking
     * and packaging), no second call. The checks still ran first: an advance hold (bad courier record) stays.
     */
    private function confirmTakenOrder(Order $order, User $user): void
    {
        $key = OrderStatus::map()[$order->status_id]['key'];
        if ($order->channel === 'web' || ! in_array($key, ['new', 'record_verified'], true)) {
            return;
        }
        $run = DB::table('verification_runs')->where('order_id', $order->id)->orderByDesc('id')->first(['outcome', 'matched_rule_id']);
        if ($run && $run->outcome === 'manual_review' && $run->matched_rule_id) {
            return; // a rule asked for a person to look first (e.g. a blocked customer)
        }
        if ($key === 'new') {
            $order = $this->machine->transition($order, 'record_verified', $user, 'user', null, __('Taken in a chat or call'));
        }
        $this->machine->transition($order, 'confirmed', $user, 'user', null, __('Confirmed in the chat or call it was taken in'));
    }

    /** A manager checked a COD the courier reported differently: the handover is open again. */
    public function clearCourierMismatch(Order $order, Request $request): RedirectResponse
    {
        abort_unless(Order::visibleTo($request->user())->whereKey($order->id)->exists(), 403);
        if ($order->courier_mismatch_at) {
            $order->forceFill(['courier_mismatch_at' => null])->save(); // the checked amount stays, so the same news does not block again
            app(OrderService::class)->note($order, 'courier', __('Courier COD difference checked by :n.', ['n' => $request->user()->name]), $request->user());
        }

        return back()->with('success', __('Checked. The parcel can be handed over.'));
    }

    /** Two open orders of one customer in one parcel: this order's items go into the other, this one is cancelled. */
    public function merge(Order $order, Request $request, OrderMerger $merger): RedirectResponse
    {
        $this->authorizeWork($order, $request->user());
        $data = $request->validate(['into' => ['required', 'integer']]);
        $into = Order::visibleTo($request->user())->findOrFail($data['into']);
        $merger->merge($order, $into, $request->user());

        return redirect()->route('orders.show', $into)->with('success', __(':a merged into :b.', ['a' => $order->order_no, 'b' => $into->order_no]));
    }

    private function authorizeWork(Order $order, User $user): void
    {
        // One order at a time: an order waiting its turn in someone's hand is worked after the one before it.
        if ($order->moderator_id === $user->id && ($first = app(DeskService::class)->lockedBehind($order))) {
            abort(409, __('One order at a time: finish :no first.', ['no' => $first]));
        }
        abort_unless(Order::visibleTo($user)->whereKey($order->id)->exists(), 403);
        // An order nobody has is taken with Take next (oldest first), never picked by hand: nobody chooses the good
        // customers and leaves the hard ones. Managers (who give orders out) may still act on it.
        abort_if(! $order->moderator_id && ! OrderStatus::map()[$order->status_id]['final'] && ! $user->can('orders.reassign'), 403, __('Nobody has this order yet. Press Take next on the Desk: orders are taken oldest first.'));
        abort_if($order->moderator_id !== $user->id && $user->permissionScope('orders.view') !== 'all', 403);
    }

    /** Live delivery-charge preview for the order form (the server recomputes on save). */
    public function deliveryCharge(Request $request, DeliveryCharges $charges): JsonResponse
    {
        return response()->json(['charge' => $charges->for($request->integer('zone_id') ?: null, $request->integer('weight_g'), (float) $request->query('total', 0))]);
    }

    /**
     * Admins and managers: bring website orders now instead of waiting for the
     * webhook or the 10-minute sweep. The last 24 hours, through the same
     * intake, so nothing comes in twice and nothing here is touched without news.
     */
    public function syncWebsite(Request $request, WooOrderSweep $sweep): RedirectResponse
    {
        if (! Cache::add('woo:sync:manual', 1, 30)) {
            return back()->with('error', __('Synced a moment ago. Try again in half a minute.'));
        }
        $r = $sweep->sync(24);
        app(ActivityLogger::class)->log('orders.website_sync', null, null, ['new' => $r['new'], 'updated' => $r['updated'], 'checked' => $r['checked']]);

        return match (true) {
            $r['error'] !== null => back()->with('error', $r['error']),
            $r['busy'] => back()->with('success', __('A sync is already running. New orders appear in a moment.')),
            $r['new'] + $r['updated'] === 0 => back()->with('success', __('Nothing missing: :n website orders of the last 24 hours checked.', ['n' => $r['checked']])),
            default => back()->with('success', trim(
                trans_choice('{0}|{1} 1 new order brought in.|[2,*] :count new orders brought in.', $r['new']).' '.
                trans_choice('{0}|{1} 1 order updated.|[2,*] :count orders updated.', $r['updated']))),
        };
    }
}
