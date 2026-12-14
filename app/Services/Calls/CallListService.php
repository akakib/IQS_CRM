<?php

namespace App\Services\Calls;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\User;
use App\Services\Orders\OrderService;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Calls from a list: a manager fills a list from an imported file and gives
 * it to staff; each caller presses Next call and gets the next number from
 * the shared pool. No answer comes back later (at most three tries); a
 * customer who says not to call again is never in a list again.
 */
class CallListService
{
    public const PURPOSES = ['feedback' => 'Feedback', 'upsell' => 'Sell again', 'confirm' => 'Confirm order', 'other' => 'Other'];

    public const OUTCOMES = [
        'answered' => 'Talked',
        'ordered' => 'Ordered',
        'later' => 'Call later',
        'no_answer' => 'No answer',
        'busy' => 'Busy or off',
        'wrong' => 'Wrong number',
        'do_not_call' => 'Do not call again',
    ];

    /** Outcomes where the customer spoke: how satisfied is a must, the proof is the recording. */
    public const SPOKE = ['answered', 'ordered', 'later', 'do_not_call'];

    public const SATISFACTION = [0 => 'Very unhappy', 25 => 'Unhappy', 50 => 'Okay', 75 => 'Happy', 100 => 'Very happy'];

    /** Results where the customer was not reached: no order can come from such a call. */
    public const NOT_REACHED = ['no_answer', 'busy', 'wrong', 'do_not_call'];

    public const TOPICS = ['product' => 'Product quality', 'delivery' => 'Delivery', 'packaging' => 'Packaging', 'price' => 'Price', 'staff' => 'Staff'];

    /** No answer or busy: tried again after this long, at most this many times. */
    private const RETRY_HOURS = 3;

    private const MAX_ATTEMPTS = 3;

    /** A number taken and left (page closed) goes back to the pool after this long. */
    private const HOLD_MINUTES = 30;

    /** Who comes first in a new list (owner 2026-12-10). */
    public const FILL_ORDER = ['latest' => 'Latest order first', 'oldest' => 'Oldest order first', 'most_orders' => 'Most orders first', 'highest' => 'Biggest order first', 'lowest' => 'Smallest order first'];

    /** Where a list's customers come from: CRM orders, or an imported file (its id). */
    public const FROM_CRM = 'crm';

    /**
     * Fills a list with customers (one row per person) from an imported file, or from the CRM's own orders when
     * $importId is null, skipping anyone who asked not to be called. Amounts are per order; the order of filling
     * is the order the numbers go out in.
     *
     * @param  array{status?: ?string, from?: ?string, to?: ?string, min?: ?numeric, max?: ?numeric, sort?: ?string}  $filter
     */
    public function fill(int $listId, ?int $importId, array $filter): int
    {
        $status = $filter['status'] ?? null;
        if ($importId) {
            [$at, $amount] = ['p.ordered_at', 'p.amount'];
            $orders = DB::table('customer_past_orders as p')->where('p.customer_import_id', $importId)
                ->when($status, fn ($q, $s) => $q->where('p.status', $s));
        } else {
            [$at, $amount] = ['p.created_at', 'p.grand_total'];
            $ids = fn (array $keys) => array_values(array_filter(array_map(fn ($k) => OrderStatus::idFor($k), $keys)));
            $orders = DB::table('orders as p')
                ->when($status === 'refunded', fn ($q) => $q->whereExists(fn ($r) => $r->selectRaw('1')->from('order_payments as op')->whereColumn('op.order_id', 'p.id')->where('op.payment_type', 'refund')))
                ->when($status && $status !== 'refunded', fn ($q) => $q->whereIn('p.status_id', $ids($status === 'delivered' ? ['delivered', 'partial_delivered'] : [$status])));
        }
        $min = $filter['min'] ?? null;
        $max = $filter['max'] ?? null;
        // A ৳0 order (an exchange or a free replacement) is not a purchase: it never puts someone first or last by amount.
        $people = $orders->where($amount, '>', 0)->join('customers as c', 'c.id', '=', 'p.customer_id')
            ->whereNull('c.deleted_at')->whereNull('c.do_not_call_at')->whereNotNull('c.primary_phone')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('customers as m')->whereColumn('m.merged_into_id', 'c.id')->whereNotNull('m.do_not_call_at'))
            ->when($filter['from'] ?? null, fn ($q, $d) => $q->where($at, '>=', $d.' 00:00:00'))
            ->when($filter['to'] ?? null, fn ($q, $d) => $q->where($at, '<=', $d.' 23:59:59'))
            ->when($min !== null && $min !== '', fn ($q) => $q->where($amount, '>=', (float) $min))
            ->when($max !== null && $max !== '', fn ($q) => $q->where($amount, '<=', (float) $max))
            ->groupBy('c.id', 'c.primary_phone', 'c.name')
            ->selectRaw("c.id, c.primary_phone as phone, c.name, MAX($at) as last_at, COUNT(*) as orders_n, MAX($amount) as top, MIN($amount) as low");
        $people = match ($filter['sort'] ?? 'latest') {
            // Whose last order is the oldest (longest without buying) first.
            'oldest' => $people->orderBy('last_at'),
            'most_orders' => $people->orderByDesc('orders_n')->orderByDesc('last_at'),
            'highest' => $people->orderByDesc('top')->orderByDesc('last_at'),
            'lowest' => $people->orderBy('low')->orderByDesc('last_at'),
            default => $people->orderByDesc('last_at'),
        };
        $now = now();
        $added = 0;
        foreach ($people->get()->chunk(500) as $chunk) {
            $added += DB::table('call_list_items')->insertOrIgnore($chunk->map(fn ($p) => [
                'call_list_id' => $listId, 'customer_id' => $p->id, 'phone' => $p->phone, 'name' => mb_substr((string) $p->name, 0, 150),
                'created_at' => $now, 'updated_at' => $now,
            ])->values()->all());
        }

        return $added;
    }

    /**
     * Gives held numbers back to the pool. A number already tried keeps its place as a call-back (a promise to
     * the customer); an untouched one goes behind the numbers nobody has opened yet.
     */
    public static function giveBack(Builder $held): int
    {
        $now = now()->format('Y-m-d H:i:s');

        return $held->update([
            'state' => DB::raw("CASE WHEN attempts > 0 THEN 'later' ELSE 'waiting' END"),
            'next_at' => DB::raw("CASE WHEN attempts > 0 THEN COALESCE(next_at, '$now') ELSE '$now' END"),
            'user_id' => null, 'taken_at' => null, 'updated_at' => $now,
        ]);
    }

    /** Numbers left open too long (page closed, phone died) go back to the pool. */
    private function releaseStale(array $listIds): void
    {
        if ($listIds) {
            self::giveBack(DB::table('call_list_items')->whereIn('call_list_id', $listIds)->where('state', 'in_hand')
                ->where('taken_at', '<', now()->subMinutes(self::HOLD_MINUTES)));
        }
    }

    /** Customers who asked not to be called (following merges to the customer that is left). */
    private function doNotCall(): Builder
    {
        return DB::table('customers')->whereNotNull('do_not_call_at')->select('id');
    }

    /** The number this person is on, or the next one from the pool (taken so nobody else gets it). */
    public function next(int $listId, User $user): ?object
    {
        $now = now();
        $this->releaseStale([$listId]);

        $mine = DB::table('call_list_items')->where('call_list_id', $listId)->where('state', 'in_hand')->where('user_id', $user->id)->first();
        if ($mine) {
            // Back on the page: the hold starts again, so it is not handed to someone else while being worked.
            DB::table('call_list_items')->where('id', $mine->id)->update(['taken_at' => $now]);
            $mine->taken_at = $now->format('Y-m-d H:i:s');

            return $mine;
        }
        // Someone who asked not to be called since the list was made: closed, never handed out.
        DB::table('call_list_items')->where('call_list_id', $listId)->whereIn('state', ['waiting', 'later'])->whereIn('customer_id', $this->doNotCall())
            ->update(['state' => 'done', 'outcome' => 'do_not_call', 'done_at' => $now, 'updated_at' => $now]);
        // Call-backs that are due first (a promise to the customer), then the pool: untouched numbers (newest buyers, as
        // filled) before ones given back or skipped.
        for ($try = 0; $try < 5; $try++) {
            $id = DB::table('call_list_items')->where('call_list_id', $listId)
                ->where(fn ($q) => $q->where('state', 'waiting')->orWhere(fn ($l) => $l->where('state', 'later')->where('next_at', '<=', $now)))
                ->orderByRaw("CASE WHEN state = 'later' THEN 0 ELSE 1 END")->orderByRaw('CASE WHEN next_at IS NULL THEN 0 ELSE 1 END')->orderBy('next_at')->orderBy('id')->value('id');
            if (! $id) {
                return null;
            }
            $taken = DB::table('call_list_items')->where('id', $id)->whereIn('state', ['waiting', 'later'])
                ->update(['state' => 'in_hand', 'user_id' => $user->id, 'taken_at' => $now, 'updated_at' => $now]);
            if ($taken) {
                return DB::table('call_list_items')->find($id);
            }
            // Someone else took it in the same moment: try the next one.
        }

        return null;
    }

    /** The caller is working this number (Call tapped): the hold starts again. */
    public function touch(int $itemId, User $user): void
    {
        DB::table('call_list_items')->where('id', $itemId)->where('user_id', $user->id)->where('state', 'in_hand')->update(['taken_at' => now()]);
    }

    /** Skip: not a call and not counted; the number goes behind the others (an hour later for a call-back). */
    public function release(object $item, User $user): void
    {
        DB::table('call_list_items')->where('id', $item->id)->where('user_id', $user->id)->where('state', 'in_hand')->update([
            'state' => $item->attempts ? 'later' : 'waiting', 'user_id' => null, 'taken_at' => null, 'updated_at' => now(),
            'next_at' => $item->attempts ? now()->addHour() : now(),
        ]);
    }

    /**
     * Records one call: what happened, how satisfied, the proof, and where the number goes next.
     *
     * @param  array{outcome: string, satisfaction?: ?int, topics?: array, note?: ?string, later_at?: ?string, seconds?: ?int}  $data
     */
    public function record(object $item, User $user, array $data, ?UploadedFile $proof): void
    {
        $gone = ValidationException::withMessages(['outcome' => __('This number is no longer with you (it waited too long and went back to the list). Press Next call.')]);
        if ($item->state !== 'in_hand' || (int) $item->user_id !== $user->id) {
            throw $gone;
        }
        $outcome = $data['outcome'];
        if ($item->order_id && in_array($outcome, self::NOT_REACHED, true)) {
            throw ValidationException::withMessages(['outcome' => __('An order was taken on this call, so the customer was reached. Pick Ordered or Talked.')]);
        }
        $spoke = in_array($outcome, self::SPOKE, true);
        if ($spoke && ! array_key_exists((int) ($data['satisfaction'] ?? -1), self::SATISFACTION)) {
            throw ValidationException::withMessages(['satisfaction' => __('Pick how satisfied the customer is.')]);
        }
        if (! $proof) {
            throw ValidationException::withMessages(['proof' => __('Add the call recording or a screenshot of the call log.')]);
        }
        if ($outcome === 'later' && empty($data['later_at'])) {
            throw ValidationException::withMessages(['later_at' => __('Pick when to call again.')]);
        }

        // A recording or a screenshot, whatever the result (the caller picks any file); never a file used for another call, nor one of another number.
        $checked = app(CallProof::class)->check($proof, null, [$item->phone], $data['proof_modified'] ?? null, ! empty($data['proof_old_ok']));

        $now = now();
        $attempts = $item->attempts + 1;
        $topics = array_intersect_key(array_filter((array) ($data['topics'] ?? []), fn ($v) => in_array($v, ['good', 'bad'], true)), self::TOPICS);
        $satisfaction = $spoke ? (int) $data['satisfaction'] : null;
        // Work time: from taking the number (or tapping Call) to saving, never more than the hold.
        $started = Carbon::parse($item->taken_at ?? $now)->max($now->copy()->subMinutes(self::HOLD_MINUTES));

        // Where the number goes: tried again later, or finished.
        [$state, $nextAt] = match (true) {
            $outcome === 'later' => ['later', Carbon::parse($data['later_at'])],
            in_array($outcome, ['no_answer', 'busy'], true) && $attempts < self::MAX_ATTEMPTS => ['later', $now->copy()->addHours(self::RETRY_HOURS)],
            default => ['done', null],
        };
        // An order made on this call (from the popup) is linked; else the newest one made for this customer in the last two hours by this person.
        $orderId = $item->order_id ?? ($outcome === 'ordered' && $item->customer_id
            ? DB::table('orders')->where('customer_id', $item->customer_id)->where('created_by', $user->id)->where('created_at', '>=', $now->copy()->subHours(2))
                ->whereNotIn('id', DB::table('call_list_items')->whereNotNull('order_id')->select('order_id'))->orderByDesc('id')->value('id')
            : null);
        $path = CallProof::store($proof, 'call-proofs/'.$item->call_list_id, $item->id.'-'.$attempts.'-'.$now->format('YmdHis'), $checked['ext']);

        DB::transaction(function () use ($item, $user, $data, $outcome, $satisfaction, $topics, $path, $checked, $state, $nextAt, $attempts, $orderId, $now, $started, $gone) {
            // Still with this caller at the moment of saving (not handed on meanwhile).
            $kept = DB::table('call_list_items')->where('id', $item->id)->where('state', 'in_hand')->where('user_id', $user->id)->update([
                'state' => $state, 'next_at' => $nextAt, 'attempts' => $attempts, 'outcome' => $outcome,
                'satisfaction' => $satisfaction ?? $item->satisfaction, 'topics' => $topics ? json_encode($topics) : $item->topics,
                'note' => empty($data['note']) ? $item->note : mb_substr($data['note'], 0, 500), 'order_id' => $orderId,
                'taken_at' => null, 'done_at' => $state === 'done' ? $now : null, 'updated_at' => $now,
            ]);
            if (! $kept) {
                Storage::disk('local')->delete($path);
                throw $gone;
            }
            $note = mb_substr(trim(__(self::OUTCOMES[$outcome]).(empty($data['note']) ? '' : ': '.$data['note'])), 0, 500);
            $callId = DB::table('customer_calls')->insertGetId([
                'order_id' => $orderId, 'phone' => $item->phone, 'direction' => 'out', 'user_id' => $user->id,
                'started_at' => $started, 'ended_at' => $now,
                'outcome' => match ($outcome) {
                    'no_answer' => 'no_answer', 'busy' => 'busy', 'wrong' => 'wrong', default => 'answered'
                },
                'duration_seconds' => isset($data['seconds']) && $data['seconds'] !== '' ? min(7200, max(0, (int) $data['seconds'])) : null,
                'note' => $note, 'satisfaction' => $satisfaction, 'call_list_item_id' => $item->id,
            ] + CallProof::columns($path, $checked));
            // The order made on the call keeps the call in its own history, as a call made from the order does.
            if ($orderId && ($order = Order::find($orderId))) {
                app(OrderService::class)->note($order, 'call', __('Called from a call list').': '.$note, $user,
                    ['customer_call_id' => $callId, 'call_outcome' => $outcome, 'satisfaction' => $satisfaction]);
            }
            if ($outcome === 'do_not_call' && $item->customer_id) {
                // On the customer that is left after merges, and out of every list, also a number someone holds now.
                $ids = [$item->customer_id];
                for ($id = $item->customer_id, $hop = 0; $hop < 10 && ($m = DB::table('customers')->where('id', $id)->value('merged_into_id')); $hop++) {
                    $ids[] = $id = $m;
                }
                DB::table('customers')->whereIn('id', $ids)->update(['do_not_call_at' => $now]);
                DB::table('call_list_items')->whereIn('customer_id', $ids)->where('id', '!=', $item->id)->whereIn('state', ['waiting', 'later', 'in_hand'])
                    ->update(['state' => 'done', 'outcome' => 'do_not_call', 'user_id' => null, 'taken_at' => null, 'done_at' => $now, 'updated_at' => $now]);
            }
        });
    }

    /** The file's real type (from its content), as a safe extension; null when it is not what this call needs. */
    public static function proofExtension(UploadedFile $file, bool $recording): ?string
    {
        $mime = strtolower((string) $file->getMimeType());
        $audio = ['audio/mp4' => 'm4a', 'audio/x-m4a' => 'm4a', 'audio/m4a' => 'm4a', 'audio/mpeg' => 'mp3', 'audio/mp3' => 'mp3', 'audio/aac' => 'aac', 'audio/x-hx-aac-adts' => 'aac',
            'audio/amr' => 'amr', 'audio/x-amr' => 'amr', 'audio/ogg' => 'ogg', 'audio/opus' => 'ogg', 'audio/x-wav' => 'wav', 'audio/wav' => 'wav', 'audio/wave' => 'wav',
            'audio/3gpp' => '3gp', 'video/3gpp' => '3gp', 'video/mp4' => 'm4a', 'audio/webm' => 'webm', 'video/webm' => 'webm'];
        $image = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/heic' => 'heic', 'image/heif' => 'heic', 'image/gif' => 'gif'];

        return ($recording ? $audio : $image)[$mime] ?? null;
    }

    /**
     * An order made after the call was saved as Ordered (owner 2026-12-14: callers saved the call first, then made the
     * order a few minutes later, so the order was never counted): the same caller's latest call with this customer,
     * saved as Ordered within the last two hours and with no order yet, gets it, and the order keeps the call in its history.
     */
    public function linkLater(Order $order, User $user): bool
    {
        if (! $order->customer_id) {
            return false;
        }
        $since = now()->subHours(2);
        $call = DB::table('customer_calls as cc')->join('call_list_items as i', 'i.id', '=', 'cc.call_list_item_id')
            ->where('i.customer_id', $order->customer_id)->where('i.outcome', 'ordered')->whereNull('i.order_id')
            ->where('cc.user_id', $user->id)->where('cc.ended_at', '>=', $since)->whereNull('cc.order_id')
            ->orderByDesc('cc.id')->first(['cc.id', 'cc.call_list_item_id', 'cc.note', 'cc.satisfaction']);
        if (! $call || DB::table('call_list_items')->where('order_id', $order->id)->exists()) {
            return false;
        }

        return DB::transaction(function () use ($call, $order, $user) {
            if (! DB::table('call_list_items')->where('id', $call->call_list_item_id)->whereNull('order_id')->update(['order_id' => $order->id, 'updated_at' => now()])) {
                return false;
            }
            DB::table('customer_calls')->where('id', $call->id)->update(['order_id' => $order->id]);
            app(OrderService::class)->note($order, 'call', __('Called from a call list').': '.$call->note, $user,
                ['customer_call_id' => $call->id, 'call_outcome' => 'ordered', 'satisfaction' => $call->satisfaction]);

            return true;
        });
    }

    /** An order made in the popup during this call: linked at once. Tells whether it was still this person's number. */
    public function linkOrder(int $itemId, int $orderId, User $user): bool
    {
        return DB::table('call_list_items')->where('id', $itemId)->where('user_id', $user->id)->where('state', 'in_hand')->update(['order_id' => $orderId, 'updated_at' => now()]) > 0;
    }

    /**
     * Progress of a list: overall, today per caller, and what the calls brought.
     *
     * @return array{total: int, done: int, waiting: int, later: int, in_hand: int, people: Collection, outcomes: Collection, satisfaction: ?int, orders: int, sold: float, unhappy: Collection}
     */
    public function progress(object $list): array
    {
        $states = DB::table('call_list_items')->where('call_list_id', $list->id)->groupBy('state')->selectRaw('state, COUNT(*) as n')->pluck('n', 'state');
        $calls = DB::table('customer_calls as cc')->join('call_list_items as i', 'i.id', '=', 'cc.call_list_item_id')->where('i.call_list_id', $list->id);
        $today = (clone $calls)->where('cc.started_at', '>=', now()->startOfDay())->groupBy('cc.user_id')->selectRaw('cc.user_id, COUNT(*) as n')->pluck('n', 'cc.user_id');
        $all = (clone $calls)->groupBy('cc.user_id')->selectRaw('cc.user_id, COUNT(*) as n')->pluck('n', 'cc.user_id');
        $people = DB::table('call_list_user as lu')->join('users as u', 'u.id', '=', 'lu.user_id')->where('lu.call_list_id', $list->id)->orderBy('u.name')
            ->get(['u.id', 'u.name'])->each(function ($p) use ($today, $all, $list) {
                $p->today = (int) ($today[$p->id] ?? 0);
                $p->all = (int) ($all[$p->id] ?? 0);
                $p->target = (int) $list->daily_target;
            });
        $orders = DB::table('call_list_items as i')->join('orders as o', 'o.id', '=', 'i.order_id')->where('i.call_list_id', $list->id);

        return [
            'total' => (int) $states->sum(),
            'done' => (int) ($states['done'] ?? 0),
            'waiting' => (int) ($states['waiting'] ?? 0),
            'later' => (int) ($states['later'] ?? 0),
            'in_hand' => (int) ($states['in_hand'] ?? 0),
            'people' => $people,
            'outcomes' => DB::table('call_list_items')->where('call_list_id', $list->id)->whereNotNull('outcome')->groupBy('outcome')->selectRaw('outcome, COUNT(*) as n')->pluck('n', 'outcome'),
            'satisfaction' => ($s = DB::table('call_list_items')->where('call_list_id', $list->id)->whereNotNull('satisfaction')->avg('satisfaction')) === null ? null : (int) round($s),
            'orders' => (clone $orders)->count(),
            'sold' => (float) (clone $orders)->sum('o.grand_total'),
        ];
    }

    /** Lists given to this person, with what is left and today's count. */
    public function mine(User $user): Collection
    {
        $lists = DB::table('call_lists as l')->join('call_list_user as lu', 'lu.call_list_id', '=', 'l.id')
            ->where('lu.user_id', $user->id)->where('l.is_active', true)->orderByDesc('l.id')->get(['l.*']);
        $ids = $lists->pluck('id');
        $this->releaseStale($ids->all());
        $left = DB::table('call_list_items')->whereIn('call_list_id', $ids)
            ->where(fn ($q) => $q->where('state', 'waiting')->orWhere(fn ($l) => $l->where('state', 'later')->where('next_at', '<=', now()))->orWhere(fn ($h) => $h->where('state', 'in_hand')->where('user_id', $user->id)))
            ->groupBy('call_list_id')->selectRaw('call_list_id, COUNT(*) as n')->pluck('n', 'call_list_id');
        $today = DB::table('customer_calls as cc')->join('call_list_items as i', 'i.id', '=', 'cc.call_list_item_id')
            ->whereIn('i.call_list_id', $ids)->where('cc.user_id', $user->id)->where('cc.started_at', '>=', now()->startOfDay())
            ->groupBy('i.call_list_id')->selectRaw('i.call_list_id, COUNT(*) as n')->pluck('n', 'i.call_list_id');

        return $lists->each(function ($l) use ($left, $today) {
            $l->left = (int) ($left[$l->id] ?? 0);
            $l->today = (int) ($today[$l->id] ?? 0);
        });
    }

    /** The content type for a stored proof, from the extension it was saved with (which came from its real type). */
    public static function proofMime(string $path): string
    {
        return ['m4a' => 'audio/mp4', 'mp3' => 'audio/mpeg', 'aac' => 'audio/aac', 'amr' => 'audio/amr', 'ogg' => 'audio/ogg', 'wav' => 'audio/wav', '3gp' => 'audio/3gpp',
            'webm' => 'audio/webm', 'jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'heic' => 'image/heic', 'gif' => 'image/gif',
        ][strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    }
}
