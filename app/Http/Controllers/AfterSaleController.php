<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Services\Orders\AfterSaleService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Exchange and refund after delivery: ask (order page), approve and mark pieces back (managers). See AfterSaleService. */
class AfterSaleController extends Controller
{
    public function __construct(private AfterSaleService $service) {}

    public function ask(Order $order, Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless(Order::visibleTo($user)->whereKey($order->id)->exists(), 403);
        $data = $request->validate([
            'kind' => ['required', Rule::in(['exchange', 'refund'])],
            'reason' => ['required', Rule::in(array_keys(AfterSaleService::REASONS))],
            'item_back' => ['required', Rule::in(['back', 'kept'])],
            'we_pay_delivery' => ['nullable', 'boolean'],
            'change_items' => ['nullable', 'boolean'],
            'refund_delivery' => ['nullable', 'boolean'],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'worth' => ['nullable', 'numeric', 'min:0', 'max:10000000'], // an order from before T5 CRM: the price of what is exchanged
            'note' => ['required', 'string', 'min:3', 'max:500'],
            'items' => ['nullable', 'array', 'max:50'],
            'items.*' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            // An exchange: more items the customer buys with it (owner 2026-12-08).
            'extra' => ['nullable', 'array', 'max:20'],
            'extra.*.variant_id' => ['required', 'integer'],
            'extra.*.qty' => ['required', 'numeric', 'min:0.001', 'max:1000'],
            // A different item: what the customer takes instead, picked in the same popup (owner 2026-12-22).
            'instead' => ['nullable', 'array', 'max:20'],
            'instead.*.variant_id' => ['required', 'integer'],
            'instead.*.qty' => ['required', 'numeric', 'min:0.001', 'max:1000'],
        ], ['note.required' => __('Write what happened (a few words).')]);
        $data['items'] = array_filter($data['items'] ?? [], fn ($q) => (float) $q > 0);

        $id = $this->service->ask($order, $data, $user);
        $case = DB::table('after_sales')->find($id);
        $exchange = $case->exchange_order_id ? Order::find($case->exchange_order_id) : null;
        $message = match (true) {
            (bool) $exchange => __('Exchange made: :what', ['what' => $this->whereItIs($exchange)]),
            $case->status === 'approved' => __('Refund of ৳:a approved: give it back or keep it as credit on Payments, Refunds.', ['a' => number_format((float) $case->amount)]),
            default => __('Sent to the managers. You will be told when they answer.'),
        };

        return back()->with('success', $message);
    }

    public function index(Request $request): View
    {
        $tab = in_array($request->query('tab'), ['waiting', 'back', 'all'], true) ? $request->query('tab') : 'waiting';
        $base = fn () => DB::table('after_sales as a')->join('orders as o', 'o.id', '=', 'a.order_id')
            ->leftJoin('users as r', 'r.id', '=', 'a.requested_by')->leftJoin('users as d', 'd.id', '=', 'a.decided_by')
            ->leftJoin('orders as x', 'x.id', '=', 'a.exchange_order_id')
            ->select(['a.*', 'o.order_no', 'o.ship_name', 'o.ship_district', 'o.grand_total', 'r.name as asker', 'd.name as decider', 'x.order_no as exchange_no', 'x.status_id as exchange_status_id']);
        $closed = [OrderStatus::idFor('cancelled'), OrderStatus::idFor('returned')];
        $counts = [
            'waiting' => DB::table('after_sales')->where('status', 'pending')->count(),
            'back' => DB::table('after_sales as a')->leftJoin('orders as x', 'x.id', '=', 'a.exchange_order_id')->where('a.status', 'approved')->where('a.item_back', 'back')
                ->whereNull('a.received_at')->where(fn ($q) => $q->whereNull('x.id')->orWhereNotIn('x.status_id', $closed))->count(),
        ];
        $rows = match ($tab) {
            'waiting' => $base()->where('a.status', 'pending')->orderBy('a.id'),
            // An exchange whose new parcel was cancelled or came back: the rider took nothing, so nothing is awaited.
            'back' => $base()->where('a.status', 'approved')->where('a.item_back', 'back')->whereNull('a.received_at')
                ->where(fn ($q) => $q->whereNull('x.id')->orWhereNotIn('x.status_id', $closed))->orderBy('a.decided_at'),
            default => $base()->orderByDesc('a.id'),
        };
        $rows = $rows->paginate(in_array((int) $request->query('per_page'), [10, 25, 50, 100], true) ? (int) $request->query('per_page') : 25)->withQueryString();
        $items = DB::table('after_sale_items as i')->join('order_items as l', 'l.id', '=', 'i.order_item_id')->whereIn('i.after_sale_id', $rows->pluck('id'))
            ->get(['i.id', 'i.after_sale_id', 'i.qty', 'i.good_qty', 'i.damaged_qty', 'l.name_snapshot'])->groupBy('after_sale_id');

        return view('desk.after-sales', compact('tab', 'rows', 'items', 'counts'));
    }

    public function decide(Request $request, int $id): RedirectResponse
    {
        $approve = (bool) $request->validate(['approve' => ['required', 'boolean']])['approve'];
        $exchange = $this->service->decide($id, $approve, $request->user());

        return back()->with('success', match (true) {
            ! $approve => __('Not approved. The person who asked is told.'),
            (bool) $exchange => __('Approved: :what', ['what' => $this->whereItIs($exchange)]),
            default => __('Approved: the refund waits on Payments, Refunds.'),
        });
    }

    /** Where the new exchange order went on approval, in words: confirmed by itself, waiting to be changed, or on hold. */
    private function whereItIs(Order $exchange): string
    {
        return match (OrderStatus::map()[$exchange->status_id]['key'] ?? null) {
            'record_verified' => __('new order :x waits in the Call tab of the person who asked: change the item or size on it, then confirm.', ['x' => $exchange->order_no]),
            'hold' => __('new order :x is confirmed and on hold (:why).', ['x' => $exchange->order_no,
                'why' => DB::table('status_reasons')->where('id', $exchange->hold_reason_id)->value('label_en') ?? __('see the order')]),
            default => __('new order :x is confirmed and goes to booking and packaging. No call needed.', ['x' => $exchange->order_no]),
        };
    }

    public function receive(Request $request, int $id): RedirectResponse
    {
        $data = $request->validate(['lines' => ['required', 'array'], 'lines.*.good' => ['nullable', 'numeric', 'min:0'], 'lines.*.damaged' => ['nullable', 'numeric', 'min:0']]);
        $this->service->receive($id, $data['lines'], $request->user());

        return back()->with('success', __('Marked. Good pieces are back on the shelf.'));
    }
}
