<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Services\NotificationService;
use App\Services\Orders\DeskService;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderStateMachine;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Report as fake (owner 2026-12-04): from the Cancel popup a moderator reports an order as fake. It waits on Hold
 * ("Reported as fake") and the managers and owners are told. Approved: cancelled as a fake order and nobody loses
 * points (PointHooks). Not fake: back to where it was, its moderator told.
 */
class FakeReportController extends Controller
{
    /** Stages an order can be reported from: not booked with the courier yet. */
    public const FROM = ['new', 'record_verified', 'no_answer', 'confirmed', 'hold'];

    public function __construct(private OrderStateMachine $machine, private OrderService $orders, private NotificationService $notifications) {}

    public function ask(Order $order, Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500'], 'lock_version' => ['required', 'integer']]);
        $key = OrderStatus::map()[$order->status_id]['key'];
        $why = match (true) {
            $order->lock_version !== (int) $data['lock_version'] => __('This order just changed. Look again before acting.'),
            DB::table('fake_order_reports')->where('order_id', $order->id)->where('status', 'pending')->exists() => __('This order is already reported as fake. A manager will answer.'),
            ! in_array($key, self::FROM, true) || $order->active_shipment_id => __('This order is already booked with the courier, so it cannot be reported as fake here. Ask a manager.'),
            default => null,
        };
        if ($why) {
            throw ValidationException::withMessages(['order' => $why]);
        }

        $reasonId = (int) DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'fake_check')->value('id');
        $note = trim(__('Reported as fake by :n', ['n' => $user->name]).(($data['note'] ?? null) ? ': '.$data['note'] : ''));
        $reportId = DB::transaction(function () use ($order, $user, $data, $key, $reasonId, $note) {
            $id = DB::table('fake_order_reports')->insertGetId([
                'order_id' => $order->id, 'reported_by' => $user->id, 'note' => $data['note'] ?? null, 'from_status_id' => $order->status_id,
                'from_hold_reason_id' => $key === 'hold' ? $order->hold_reason_id : null, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($key === 'hold') {
                $order->forceFill(['hold_reason_id' => $reasonId])->save();
                $this->orders->note($order, 'system', $note, $user);
            } else {
                // No date and not counted in the person's hold limit (DeskService::checkHold): the manager decides.
                $this->machine->transition($order, 'hold', $user, 'system', $reasonId, $note);
            }

            return $id;
        });

        $this->notifications->send('fake_order_report', __(':no reported as fake (৳:t)', ['no' => $order->order_no, 't' => number_format((float) $order->grand_total)]),
            $note, ['link' => route('fake-reports.index'), 'subject' => ['fake_report', $reportId], 'priority' => 'urgent', 'user_ids' => app(DeskService::class)->managerIds()]);

        return redirect()->route('desk.index', array_filter(['tab' => $request->input('tab')]))
            ->with('success', __(':no sent to the managers as fake. If they agree it is cancelled, and no points are cut.', ['no' => $order->order_no]));
    }

    public function index(): View
    {
        $cols = ['f.*', 'o.order_no', 'o.grand_total', 'o.ship_name', 'o.ship_district', 'o.channel', 'r.name as reporter', 'm.name as moderator'];

        return view('desk.fake-reports', [
            'pending' => DB::table('fake_order_reports as f')->join('orders as o', 'o.id', '=', 'f.order_id')
                ->leftJoin('users as r', 'r.id', '=', 'f.reported_by')->leftJoin('users as m', 'm.id', '=', 'o.moderator_id')
                ->where('f.status', 'pending')->orderBy('f.id')->get($cols),
            'recent' => DB::table('fake_order_reports as f')->join('orders as o', 'o.id', '=', 'f.order_id')
                ->leftJoin('users as r', 'r.id', '=', 'f.reported_by')->leftJoin('users as m', 'm.id', '=', 'o.moderator_id')->leftJoin('users as d', 'd.id', '=', 'f.decided_by')
                ->where('f.status', '!=', 'pending')->orderByDesc('f.decided_at')->limit(20)->get([...$cols, 'd.name as decider']),
        ]);
    }

    public function decide(Request $request, int $id): RedirectResponse
    {
        $user = $request->user();
        $row = DB::table('fake_order_reports')->where('id', $id)->where('status', 'pending')->first()
            ?? throw ValidationException::withMessages(['report' => __('This report was already answered.')]);
        $approve = (bool) $request->validate(['approve' => ['required', 'boolean']])['approve'];
        $order = Order::findOrFail($row->order_id);
        $reasonId = (int) DB::table('status_reasons')->where('reason_type', 'hold')->where('system_key', 'fake_check')->value('id');
        if (OrderStatus::map()[$order->status_id]['key'] !== 'hold' || (int) $order->hold_reason_id !== $reasonId) {
            // Someone moved the order meanwhile: the report has nothing left to decide.
            DB::table('fake_order_reports')->where('id', $row->id)->update(['status' => 'rejected', 'decided_by' => $user->id, 'decided_at' => now(), 'updated_at' => now()]);
            throw ValidationException::withMessages(['report' => __(':no is no longer waiting as fake (it was moved). Nothing was changed.', ['no' => $order->order_no])]);
        }

        DB::transaction(function () use ($row, $approve, $order, $user) {
            // Marked first: PointHooks reads it when the order is cancelled.
            DB::table('fake_order_reports')->where('id', $row->id)->update(['status' => $approve ? 'approved' : 'rejected', 'decided_by' => $user->id, 'decided_at' => now(), 'updated_at' => now()]);
            if ($approve) {
                $fake = DB::table('status_reasons')->where('reason_type', 'cancel')->where('system_key', 'fake_order')->value('id');
                $this->machine->transition($order, 'cancelled', $user, 'user', $fake, __('Fake order, approved by :n. No points cut.', ['n' => $user->name]));

                return;
            }
            $from = OrderStatus::map()[$row->from_status_id]['key'] ?? null;
            if ($from === 'hold') {
                $order->forceFill(['hold_reason_id' => $row->from_hold_reason_id])->save();
                $this->orders->note($order, 'system', __('Not fake, said :n. Back on hold as before.', ['n' => $user->name]), $user);
            } else {
                $this->machine->transition($order, $from === 'confirmed' ? 'confirmed' : 'record_verified', $user, 'system', null, __('Not fake, said :n. Back to its moderator.', ['n' => $user->name]));
            }
        });

        $this->notifications->send('fake_order_report', $approve ? __(':no cancelled as fake. No points cut.', ['no' => $order->order_no]) : __(':no is not fake: back to you', ['no' => $order->order_no]),
            null, ['link' => route('orders.show', $order), 'subject' => ['order', $order->id], 'only' => true,
                'user_ids' => array_values(array_unique(array_filter([(int) $row->reported_by, (int) $order->moderator_id])))]);
        $this->notifications->markActed('fake_report', $row->id);

        return back()->with('success', $approve ? __(':no cancelled as fake. No points cut.', ['no' => $order->order_no]) : __(':no went back to its moderator.', ['no' => $order->order_no]));
    }
}
