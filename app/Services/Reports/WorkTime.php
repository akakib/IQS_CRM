<?php

namespace App\Services\Reports;

use App\Models\OrderStatus;
use App\Models\User;
use App\Services\Orders\OrderTimeline;
use App\Services\Work\WorkCalendar;
use Carbon\CarbonPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One day of work per person, without a countdown: for every turn of an
 * order in someone's hands (given that day), how long until they opened it,
 * until they first acted, and the net time until it left the desk.
 * Medians, not averages: one order held three days does not hide a good day.
 * Four queries for the whole day.
 */
class WorkTime
{
    public function __construct(private OrderTimeline $timeline, private FreeTime $free, private WorkCalendar $calendar) {}

    /**
     * @return array{people: Collection<int, array<string, mixed>>, turns: Collection<int, Collection<int, array<string, mixed>>>}
     */
    public function day(Carbon $day): array
    {
        return $this->period($day, $day);
    }

    /**
     * The same for several days together (7 days, 30 days, a chosen range): orders given in the range,
     * medians over all of them, free time and breaks added up day by day.
     *
     * @return array{people: Collection<int, array<string, mixed>>, turns: Collection<int, Collection<int, array<string, mixed>>>}
     */
    public function period(Carbon $start, Carbon $end): array
    {
        $from = $start->copy()->startOfDay();
        $to = $end->copy()->endOfDay();
        // The days that can have free time: not in the future.
        $days = collect(CarbonPeriod::create($from, min($to, now())->copy()->startOfDay()))->map(fn ($d) => Carbon::parse($d));
        $rows = DB::table('order_assignments as a')->join('users as u', 'u.id', '=', 'a.user_id')->join('orders as o', 'o.id', '=', 'a.order_id')
            ->where('a.role', 'moderator')->whereBetween('a.started_at', [$from, $to])->orderBy('a.started_at')
            ->get(['a.id', 'a.order_id', 'a.user_id', 'a.how', 'a.started_at', 'a.first_opened_at', 'a.first_action_at', 'a.ended_at', 'a.ended_reason',
                'u.name', 'u.photo_path', 'o.order_no', 'o.ship_name', 'o.status_id']);
        $ids = $rows->pluck('order_id')->unique()->values()->all();
        $events = $this->timeline->events($ids);
        $returns = $this->timeline->returns($ids);
        $sentIds = OrderStatus::idsFor(['confirmed', 'cancelled']);
        $statuses = OrderStatus::map();

        $turns = $rows->map(function ($a) use ($events, $returns, $sentIds, $statuses) {
            $given = Carbon::parse($a->started_at);
            $end = $a->ended_at ? Carbon::parse($a->ended_at) : null;
            $orderEvents = $events->get($a->order_id, collect());
            $sent = $orderEvents->first(fn ($e) => in_array($e->to_status_id, $sentIds, true) && Carbon::parse($e->created_at)->gte($given)
                && (! $end || Carbon::parse($e->created_at)->lte($end)));
            $sentAt = $sent ? Carbon::parse($sent->created_at) : null;
            $opened = $a->first_opened_at ? Carbon::parse($a->first_opened_at) : null;
            $acted = $a->first_action_at ? Carbon::parse($a->first_action_at) : null;

            return [
                'user_id' => $a->user_id, 'order_id' => $a->order_id, 'order_no' => $a->order_no, 'customer' => $a->ship_name,
                'how' => $a->how, 'given' => $given, 'opened' => $opened, 'acted' => $acted, 'sent' => $sentAt,
                'sent_to' => $sent ? $statuses[$sent->to_status_id]['key'] : null,
                'status' => $statuses[$a->status_id]['name'] ?? '',
                'ended_reason' => $a->ended_reason,
                'open_seconds' => $opened ? (int) $given->diffInSeconds($opened, true) : null,
                'start_seconds' => $acted ? (int) $given->diffInSeconds($acted, true) : null,
                'net_seconds' => $sentAt ? $this->timeline->netFromEvents($orderEvents, $given, $sentAt, $returns->get($a->order_id, collect())) : null,
            ];
        })->groupBy('user_id');

        $breakRows = DB::table('staff_breaks')->where('started_at', '<=', $to)->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $from))
            ->get(['user_id', 'started_at', 'ended_at', 'minutes', 'counts_as_break'])->groupBy('user_id');
        $breaks = $breakRows->map(fn ($b) => (int) $b->where('counts_as_break', true)->filter(fn ($x) => Carbon::parse($x->started_at)->between($from, $to))
            ->sum(fn ($x) => $x->minutes ?? (int) Carbon::parse($x->started_at)->diffInMinutes(now(), true)));

        // Everyone who works orders and was on shift that day, even with no order at all (free all day is worth seeing).
        $staff = User::where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $turns->keys()))->get(['id', 'name', 'photo_path', 'created_at', 'is_active'])
            ->filter(fn ($u) => ($u->can('orders.take') || $u->can('calls.work') || ! $u->is_active) && ! $u->isOwner());
        $this->calendar->preload($staff->pluck('id')->all());
        // Days before someone joined are not their free time.
        $joined = fn ($u, $d) => ! $u->created_at || $d->gte($u->created_at->copy()->startOfDay());
        // Someone who made a call-list call in the dates is in too, also on their day off (the calls are their work then).
        $called = DB::table('customer_calls')->whereIn('user_id', $staff->pluck('id'))->whereNotNull('call_list_item_id')
            ->whereBetween('started_at', [$from, $to])->distinct()->pluck('user_id')->flip();
        $staff = $staff->filter(fn ($u) => $turns->has($u->id) || $called->has($u->id) || ($u->is_active && $days->contains(fn ($d) => $joined($u, $d) && $this->calendar->shift($u->id, $d))));

        // A night shift (8 PM to 9 AM) runs into the next morning: free and worked time look that far ahead.
        $until = min($to->copy()->addDay(), now());

        // Free time: turns that touch the day (also ones given before it), their history, breaks, orders waiting.
        $open = DB::table('order_assignments')->where('role', 'moderator')->whereIn('user_id', $staff->pluck('id'))->where('started_at', '<=', $until)
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $from))->get(['user_id', 'order_id', 'started_at', 'ended_at', 'first_opened_at', 'first_action_at'])->groupBy('user_id');
        $allIds = $open->flatten(1)->pluck('order_id')->unique()->values()->all();
        $allEvents = $this->timeline->events($allIds);
        $allReturns = $this->timeline->returns($allIds);
        $waitingSpans = $this->free->waiting($from, $until);
        $nightBreaks = DB::table('staff_breaks')->whereIn('user_id', $staff->pluck('id'))->where('started_at', '<=', $until)
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $from))->get(['user_id', 'started_at', 'ended_at', 'counts_as_break'])->groupBy('user_id');
        $chats = DB::table('chat_sessions')->whereIn('user_id', $staff->pluck('id'))->where('started_at', '<=', $until)
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $from))->get(['user_id', 'started_at', 'ended_at'])->groupBy('user_id');
        // Calls from a call list are work too: from taking the number to saving the call.
        $listCalls = DB::table('customer_calls')->whereIn('user_id', $staff->pluck('id'))->whereNotNull('call_list_item_id')
            ->where('started_at', '<=', $until)->where('ended_at', '>=', $from)->get(['user_id', 'started_at', 'ended_at'])->groupBy('user_id');
        $chatCounts = DB::table('chat_events')->whereIn('user_id', $staff->pluck('id'))->whereBetween('created_at', [$from, $to])
            ->groupBy('user_id', 'kind')->selectRaw('user_id, kind, COUNT(*) as n')->get()->groupBy('user_id');
        $chatOrders = DB::table('orders')->whereIn('created_by', $staff->pluck('id'))->whereNotNull('chat_channel_id')->whereNull('exchange_of_id')->whereNull('split_of_id')->whereBetween('created_at', [$from, $to])
            ->groupBy('created_by')->selectRaw('created_by, COUNT(*) as n')->pluck('n', 'created_by');
        $freeOf = function ($u) use ($days, $open, $allEvents, $allReturns, $nightBreaks, $chats, $listCalls, $waitingSpans, $joined, $from, $to, $until) {
            $id = $u->id;
            $busy = $this->free->busy($open->get($id, collect()), $allEvents, $allReturns, $nightBreaks->get($id, collect()), $chats->get($id, collect())->concat($listCalls->get($id, collect())));
            $sum = ['waiting' => 0, 'nothing' => 0];
            foreach ($days->filter(fn ($d) => $joined($u, $d)) as $d) {
                $f = $this->free->forPerson($id, $d, $busy, $waitingSpans);
                $sum['waiting'] += $f['waiting'];
                $sum['nothing'] += $f['nothing'];
            }
            // Worked = orders being worked on and Communication (breaks left out); overtime = the part outside the shifts.
            // The range belongs to this person's work days: a night shift's morning goes with the evening it began.
            $before = $this->calendar->shift($id, $from->copy()->subDay());
            $last = $this->calendar->shift($id, $to->copy()->startOfDay());
            $a = max($from->getTimestamp(), $before && $before[1]->gt($from) ? $before[1]->getTimestamp() : 0);
            $b = min(now()->getTimestamp(), max($to->getTimestamp(), $last ? $last[1]->getTimestamp() : 0));
            $work = FreeTime::clip($this->free->busy($open->get($id, collect()), $allEvents, $allReturns, collect(), $chats->get($id, collect())->concat($listCalls->get($id, collect()))), $a, $b);
            $shifts = [];
            foreach (CarbonPeriod::create($from->copy()->subDay(), $until->copy()->startOfDay()) as $d) {
                if ($s = $this->calendar->shift($id, Carbon::parse($d))) {
                    $shifts[] = [$s[0]->getTimestamp(), $s[1]->getTimestamp()];
                }
            }
            $sum['worked'] = FreeTime::length($work);
            $sum['overtime'] = FreeTime::length(FreeTime::subtract($work, FreeTime::union($shifts)));

            return $sum;
        };
        $nowTs = now()->getTimestamp();
        $outside = app(OutsideShift::class)->orders($staff->pluck('id')->all(), $from, $to);

        $people = $staff->map(function ($u) use ($turns, $breaks, $freeOf, $chats, $chatCounts, $chatOrders, $from, $to, $nowTs, $outside) {
            $mine = $turns->get($u->id, collect());
            $free = $freeOf($u);
            $kinds = $chatCounts->get($u->id, collect())->pluck('n', 'kind');
            $chatSpans = $chats->get($u->id, collect())->map(fn ($c) => [Carbon::parse($c->started_at)->getTimestamp(), $c->ended_at ? Carbon::parse($c->ended_at)->getTimestamp() : $nowTs])->all();

            return [
                'id' => $u->id, 'name' => $u->name, 'photo' => $u->photo_path,
                'free_waiting' => $free['waiting'], 'free_nothing' => $free['nothing'],
                'worked' => $free['worked'], 'overtime' => $free['overtime'], 'left' => ! $u->is_active,
                'outside' => $outside->get($u->id, collect())->values(),
                'outside_confirmed' => $outside->get($u->id, collect())->where('kind', 'confirmed')->count(),
                'outside_made' => $outside->get($u->id, collect())->where('kind', 'made')->count(),
                'chat_seconds' => FreeTime::length(FreeTime::clip(FreeTime::union($chatSpans), $from->getTimestamp(), min($to->getTimestamp(), $nowTs))),
                'chat_messages' => (int) ($kinds['message'] ?? 0) - (int) ($kinds['undo'] ?? 0),
                'chat_no_order' => (int) ($kinds['no_order'] ?? 0),
                'chat_orders' => (int) ($chatOrders[$u->id] ?? 0),
                'turns' => $mine->count(),
                'confirmed' => $mine->where('sent_to', 'confirmed')->count(),
                'cancelled' => $mine->where('sent_to', 'cancelled')->count(),
                'given_back' => $mine->whereIn('ended_reason', ['idle', 'timeout'])->count(),
                'open' => $this->median($mine->pluck('open_seconds')),
                'start' => $this->median($mine->pluck('start_seconds')),
                'net' => $this->median($mine->where('sent_to', 'confirmed')->pluck('net_seconds')),
                'break_minutes' => (int) ($breaks[$u->id] ?? 0),
            ];
        })->sortBy('name')->values();

        return ['people' => $people, 'turns' => $turns];
    }

    private function median(Collection $values): ?int
    {
        $v = $values->filter(fn ($x) => $x !== null)->sort()->values();
        if ($v->isEmpty()) {
            return null;
        }
        $mid = intdiv($v->count(), 2);

        return (int) ($v->count() % 2 ? $v[$mid] : round(($v[$mid - 1] + $v[$mid]) / 2));
    }

    /** "4 min", "1 h 12 min", "35 s" */
    public static function span(?int $seconds): string
    {
        return match (true) {
            $seconds === null => '-',
            $seconds < 60 => $seconds.' s',
            $seconds < 3600 => intdiv($seconds, 60).' min',
            default => intdiv($seconds, 3600).' h '.intdiv($seconds % 3600, 60).' min',
        };
    }
}
