<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\User;
use App\Services\Packaging\ScanService;
use App\Services\Reports\SalesReport;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Rider handover: every parcel is scanned out; duplicates are caught, and
 * the manifest lists what was handed over and what was ready but missed.
 */
class HandoverController extends Controller
{
    /**
     * A packer (the same people as the simple Packaging page): scan only, no by-hand ticks, the Finish question in Bangla.
     * Everyone uses the same Handover page since 2026-11-29 (owner); a manager also hands over by hand and gets
     * Print / Excel and the totals on the earlier handovers, in English.
     */
    private function simple(User $u): bool
    {
        return ! $u->isOwner() && ! $u->can('packaging.manage') && ! $u->can('orders.edit') && $u->can('packaging.view');
    }

    /** Known riders, most recently used first. A new name typed is saved by start(). */
    private function riders(): Collection
    {
        return DB::table('riders')->orderByDesc('last_used_at')->orderBy('name')->limit(100)->get(['name', 'phone'])
            ->map(fn ($r) => ['name' => $r->name, 'phone' => (string) $r->phone])->values();
    }

    public function index(Request $request): View|RedirectResponse
    {
        $manager = ! $this->simple($request->user());
        if ($request->query('show') === 'earlier') {
            // Earlier handovers (owner 2026-11-29: packers see them too), today's finished ones included: newest first, a day to jump to, each opens its slip.
            $day = $request->validate(['day' => ['nullable', 'date']])['day'] ?? null;

            $base = DB::table('handover_sessions as s')->whereNotNull('s.closed_at')
                ->when($day, fn ($q, $d) => $q->whereDate('s.closed_at', $d))
                // Closed with nothing given: nothing to print, left out.
                ->whereExists(fn ($e) => $e->selectRaw('1')->from('scan_logs as l')->whereColumn('l.handover_session_id', 's.id')->where('l.result', 'ok'));
            // A manager: the totals of what is listed (one query), parcels and COD.
            $totals = $manager ? DB::table('scan_logs as l')->join('orders as o', 'o.id', '=', 'l.order_id')->where('l.result', 'ok')
                ->whereIn('l.handover_session_id', (clone $base)->select('s.id'))->selectRaw('COUNT(*) as parcels, COALESCE(SUM(o.cod_amount), 0) as cod')->first() : null;

            return view('handover.earlier', ['day' => $day, 'manager' => $manager, 'totals' => $totals, 'sessions' => (clone $base)->leftJoin('users as u', 'u.id', '=', 's.closed_by')
                ->orderByDesc('s.closed_at')->orderByDesc('s.id')
                ->selectRaw("s.id, s.rider_name, s.rider_phone, s.closed_at, u.name as by_name,
                    (SELECT COUNT(*) FROM scan_logs l WHERE l.handover_session_id = s.id AND l.result = 'ok') as parcels,
                    (SELECT COALESCE(SUM(o.cod_amount), 0) FROM scan_logs l JOIN orders o ON o.id = l.order_id WHERE l.handover_session_id = s.id AND l.result = 'ok') as cod")
                ->paginate(20)->withQueryString()]);
        }
        // Today's open handover: straight back into it. One from an earlier day: it is finished first (owner 2026-11-29),
        // then a new one starts. None: the Ready list and the Scan button (which asks the rider first).
        $open = DB::table('handover_sessions')->whereNull('closed_at')->orderByDesc('id')->first(['id', 'rider_name', 'started_at']);
        // "Today" is the shop day (to 6 the next morning): a handover begun at 11:50 PM is still today's at 00:10.
        if ($open && SalesReport::shopDay(Carbon::parse($open->started_at))->equalTo(SalesReport::shopDay())) {
            return redirect()->route('handover.show', $open->id);
        }
        $stale = $open;
        if ($stale) {
            $stale->given = DB::table('scan_logs')->where('handover_session_id', $stale->id)->where('result', 'ok')->count();
        }

        // Today's finished handovers: any slip can be printed again (torn, lost). Earlier days: Earlier handovers.
        $last = DB::table('handover_sessions as s')->whereNotNull('s.closed_at')->whereDate('s.closed_at', today())->orderByDesc('s.id')
            ->selectRaw("s.id, s.rider_name, s.closed_at, (SELECT COUNT(*) FROM scan_logs l WHERE l.handover_session_id = s.id AND l.result = 'ok') as parcels")->get();

        return view('handover.simple', ['session' => null, 'manager' => $manager, 'riders' => $this->riders(), 'last' => $last, 'stale' => $stale] + $this->manifestData(0));
    }

    public function start(Request $request): RedirectResponse
    {
        $data = $request->validate(['rider_name' => ['required', 'string', 'max:100'], 'rider_phone' => ['nullable', 'string', 'max:20']]);
        // One open handover at a time (owner 2026-11-29): the open one is finished first.
        $open = DB::table('handover_sessions')->whereNull('closed_at')->orderByDesc('id')->value('id');
        if ($open) {
            return redirect()->route('handover.index')->with('error', __('Finish the open handover first.'));
        }
        $this->remember($data['rider_name'], $data['rider_phone'] ?? null);
        $id = DB::table('handover_sessions')->insertGetId([
            'courier' => 'steadfast', 'pickup_date' => SalesReport::shopDay(), 'rider_name' => $data['rider_name'] ?? null,
            'rider_phone' => Phone::normalize($data['rider_phone'] ?? null), 'started_by' => $request->user()->id, 'started_at' => now(),
        ]);

        // Straight to scanning: the camera opens by itself.
        return redirect()->route('handover.show', ['session' => $id, 'scan' => 1]);
    }

    /**
     * An Own delivery parcel, packed and on the shelf: the person at Handover gives it to our own rider (owner
     * 2027-01-01; before, only a manager or moderator could, on the Own delivery page). The same checks as there run.
     * The rider's cash and the result stay on the Own delivery page, with the managers and moderators.
     */
    public function own(Request $request, \App\Services\Courier\OwnDelivery $own): RedirectResponse
    {
        $data = $request->validate([
            'order_id' => ['required', 'integer'], 'rider_name' => ['required', 'string', 'max:100'], 'rider_phone' => ['nullable', 'string', 'max:20'],
        ], ['rider_name.required' => __('Type the rider\'s name.')]);
        $r = $own->give([$data['order_id']], $data['rider_name'], $data['rider_phone'] ?? null, $request->user(), true);
        $no = DB::table('orders')->where('id', $data['order_id'])->value('order_no');

        // Back where it was pressed (the open handover, or the Handover home): one redirect, so the message is seen.
        return redirect()->back(302, [], route('handover.index'))
            ->with($r['done'] ? 'success' : 'error', $r['done']
                ? __(':no given to our rider :r.', ['no' => $no, 'r' => trim($data['rider_name'])])
                : ($r['refused'][0] ?? __('Nothing was given.')));
    }

    /** Remember the rider (new name = new rider; a changed phone replaces the old one). */
    private function remember(string $name, ?string $phone): void
    {
        $name = trim($name);
        $phone = Phone::normalize($phone);
        if ($name === '') {
            return;
        }
        $rider = DB::table('riders')->where('name', $name)->first();
        $rider
            ? DB::table('riders')->where('id', $rider->id)->update(['phone' => $phone ?: $rider->phone, 'last_used_at' => now(), 'updated_at' => now()])
            : DB::table('riders')->insert(['name' => $name, 'phone' => $phone, 'last_used_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** The wrong rider picked: another one, while nothing has been given yet (after that the record stands). */
    public function rider(int $session, Request $request): RedirectResponse
    {
        $data = $request->validate(['rider_name' => ['required', 'string', 'max:100'], 'rider_phone' => ['nullable', 'string', 'max:20']]);
        $s = DB::table('handover_sessions')->find($session);
        abort_unless($s && ! $s->closed_at, 422, __('This handover is closed.'));
        abort_if(DB::table('scan_logs')->where('handover_session_id', $session)->where('result', 'ok')->exists(), 422, __('Parcels were already given to this rider.'));
        $this->remember($data['rider_name'], $data['rider_phone'] ?? null);
        DB::table('handover_sessions')->where('id', $session)->update(['rider_name' => trim($data['rider_name']), 'rider_phone' => Phone::normalize($data['rider_phone'] ?? null)]);

        return redirect()->route('handover.show', $session);
    }

    public function show(int $session, Request $request): View
    {
        $s = DB::table('handover_sessions')->find($session);
        abort_unless($s, 404);
        $data = $this->manifestData($session);
        if ($s->closed_at) {
            // Finished: Stays is what stayed then (not what waits now); an older one finished before this was kept has none.
            $ids = json_decode((string) $s->left_order_ids, true) ?: [];
            $data['missing'] = DB::table('orders as o')->leftJoin('shipments as sh', 'sh.id', '=', 'o.active_shipment_id')->whereIn('o.id', $ids ?: [0])->orderBy('o.id')
                ->get(['o.id', 'o.order_no', 'o.ship_name', 'o.ship_district', 'o.ship_thana', 'o.cod_amount', 'sh.consignment_id']);
            $data['stayKnown'] = $s->left_order_ids !== null;
        }

        return view('handover.simple', ['session' => $s, 'manager' => ! $this->simple($request->user()), 'riders' => $s->closed_at ? collect() : $this->riders(), 'packers' => $this->packers($session)] + $data);
    }

    public function scan(int $session, Request $request, ScanService $scans): JsonResponse
    {
        $s = DB::table('handover_sessions')->find($session);
        abort_unless($s && ! $s->closed_at, 422, __('This handover is closed.'));
        $data = $request->validate(['code' => ['required', 'string', 'max:80'], 'via' => ['nullable', 'in:camera,scanner,typed']]);
        $code = $this->labelFor($data['code']);
        if (is_array($code)) {
            return response()->json(['ok' => false, 'level' => 'red', 'result' => 'unknown', 'message' => $code['message']]);
        }

        return response()->json($scans->handover($session, $code, $request->user(), ($data['via'] ?? null) === 'typed'));
    }

    /** Manual tab: hand over the ticked parcels without scanning. Each one passes the same checks as a scan. */
    public function manual(int $session, Request $request, ScanService $scans): RedirectResponse
    {
        abort_if($this->simple($request->user()), 403, __('Scan each parcel. A manager hands over by hand.'));
        $s = DB::table('handover_sessions')->find($session);
        abort_unless($s && ! $s->closed_at, 422, __('This handover is closed.'));
        $data = $request->validate(['order_ids' => ['required', 'array', 'min:1', 'max:300'], 'order_ids.*' => ['integer']]);

        $done = 0;
        $refused = [];
        foreach (Order::whereIn('id', $data['order_ids'])->get() as $order) {
            $r = $scans->handoverByHand($session, $order, $request->user());
            $r['ok'] ? $done++ : $refused[] = $order->order_no.': '.$r['message'];
        }

        return redirect()->route('handover.show', $session)
            ->with($done ? 'success' : 'error', trans_choice('{0} Nothing was handed over.|{1} :count parcel handed over by hand.|[2,*] :count parcels handed over by hand.', $done, ['count' => $done]))
            ->with('refused', $refused);
    }

    public function close(int $session, Request $request): RedirectResponse
    {
        // The parcels ready but not given stay on record as they were at this moment (the finished page's Stays list).
        $left = $this->manifestData($session)['missing']->pluck('id')->values()->all();
        $closed = DB::table('handover_sessions')->where('id', $session)->whereNull('closed_at')
            ->update(['closed_at' => now(), 'closed_by' => $request->user()->id, 'left_order_ids' => json_encode($left)]);
        if ($closed) {
            // Packed but not scanned in this handover: they wait for the next pickup.
            Order::whereIn('status_id', OrderStatus::idsFor(['packed', 'ready_for_pickup']))
                ->where(fn ($q) => $q->whereNull('pickup_date')->orWhere('pickup_date', '<=', today()))
                ->update(['pickup_date' => today()->addDay()]);
        }

        // The same page: the summary and the slips to print for the rider to sign. Nothing given: no slip, a new one starts.
        $given = DB::table('scan_logs')->where('handover_session_id', $session)->where('result', 'ok')->exists();

        return $given ? redirect()->route('handover.show', $session) : redirect()->route('handover.index');
    }

    /**
     * A torn barcode: the label no, the order no, or its last digits (3 to 6) among the parcels ready now.
     * The label code itself goes straight through (ScanService checks it).
     *
     * @return string|array{message: string}
     */
    private function labelFor(string $code): string|array
    {
        $code = strtoupper(trim($code));
        if (DB::table('shipment_labels')->where('barcode', $code)->exists()) {
            return $code;
        }
        $digits = preg_replace('/\D/', '', $code);
        $ready = DB::table('orders as o')->join('shipment_labels as l', fn ($j) => $j->on('l.order_id', '=', 'o.id')->whereNull('l.voided_at'))
            ->whereIn('o.status_id', OrderStatus::idsFor(['packed', 'ready_for_pickup']));
        $hits = (clone $ready)->where('o.order_no', $code)->pluck('l.barcode');
        if ($hits->isEmpty() && strlen($digits) >= 3 && strlen($digits) <= 6) {
            $hits = (clone $ready)->where('o.order_no', 'like', '%'.$digits)->limit(3)->pluck('l.barcode');
        }

        return match ($hits->count()) {
            1 => $hits->first(),
            0 => $code, // ScanService says Unknown label (and logs it)
            default => ['message' => __('More than one parcel ends in :d: type more digits.', ['d' => $digits])],
        };
    }

    /** Who scanned the parcels of this handover (the slip says who gave them). */
    private function packers(int $session): string
    {
        return DB::table('scan_logs as l')->join('users as u', 'u.id', '=', 'l.user_id')->where('l.handover_session_id', $session)->where('l.result', 'ok')
            ->distinct()->pluck('u.name')->implode(', ');
    }

    public function manifest(int $session): View
    {
        $s = DB::table('handover_sessions')->find($session);
        abort_unless($s, 404);

        return view('handover.manifest', ['session' => $s] + $this->manifestData($session));
    }

    /** @return array{handed: Collection, missing: Collection, own: Collection, bad: Collection} */
    private function manifestData(int $session): array
    {
        $handed = DB::table('scan_logs as l')->join('orders as o', 'o.id', '=', 'l.order_id')
            ->leftJoin('shipments as sh', 'sh.id', '=', 'o.active_shipment_id')
            ->where('l.handover_session_id', $session)->where('l.result', 'ok')
            ->orderByDesc('l.id')->get(['o.id', 'o.order_no', 'o.ship_name', 'o.ship_district', 'o.ship_thana', 'o.cod_amount', 'o.advance_verified', 'sh.consignment_id', 'l.created_at', 'l.manual']);

        return [
            'handed' => $handed,
            // Ready but not scanned in this handover.
            'missing' => DB::table('orders as o')->leftJoin('shipments as sh', 'sh.id', '=', 'o.active_shipment_id')
                ->whereIn('o.status_id', OrderStatus::idsFor(['packed', 'ready_for_pickup']))->whereNotIn('o.id', $handed->pluck('id'))
                ->where('o.delivery_by', '!=', 'own') // an own delivery is given on its own page, never to the courier's rider
                ->orderByDesc('o.created_at')->orderByDesc('o.id')->limit(500)
                ->selectRaw('o.id, o.order_no, o.ship_name, o.ship_district, o.ship_thana, o.cod_amount, sh.consignment_id,
                    (SELECT COUNT(*) FROM order_items i WHERE i.order_id = o.id) as items')->get(),
            // Packed Own delivery parcels: our own rider takes them, each given on its own (never in the courier rider's scan).
            'own' => DB::table('orders as o')->whereIn('o.status_id', OrderStatus::idsFor(['packed', 'ready_for_pickup']))->where('o.delivery_by', 'own')
                ->orderBy('o.id')->limit(100)->selectRaw('o.id, o.order_no, o.ship_name, o.ship_district, o.ship_thana, o.cod_amount, NULL as consignment_id')->get(),
            'bad' => DB::table('scan_logs')->where('handover_session_id', $session)->where('result', '!=', 'ok')->orderByDesc('id')->limit(30)->get(),
        ];
    }
}
