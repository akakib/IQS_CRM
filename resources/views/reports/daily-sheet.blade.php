{{-- The daily sales sheet (SalesReportController::dailySheet): every parcel packed on the day with where it is
     (given to the rider, or still in the shop), the parcels given that day but packed on another, and the orders on
     hold for stock; the shop day runs to 6 the next morning. For paper or PDF the same way as every list. No
     business name on it. Opened to read first; Print / PDF to save. --}}
@php
    $tk = fn ($n) => '৳'.number_format((float) $n, round((float) $n, 2) == floor((float) $n) ? 0 : 2);
    $colors = \App\Models\Order::CHANNEL_COLORS;
    $source = fn (?string $c) => '<span class="src" style="background:'.e($colors[$c] ?? '#9ca3af').'">'.e(\App\Models\Order::channelLabel($c)).'</span>';
    $go = fn (\Illuminate\Support\Carbon $d) => route('sales-report.daily-sheet', array_filter(['day' => $d->toDateString(), 'person' => request('person')]));
    $on = fn ($at) => \Illuminate\Support\Carbon::parse($at)->format('d M');
@endphp
<x-print-page :title="__('Daily sales sheet :d', ['d' => $day->format('d M Y')])" :autoprint="false" :back="route('sales-report.index', ['from' => $day->toDateString(), 'to' => $day->toDateString()])">
    <x-slot:actions>
        <a href="{{ $go($day->copy()->subDay()) }}">&lsaquo; {{ __('Day before') }}</a>
        @unless ($isToday)<a href="{{ $go($day->copy()->addDay()) }}">{{ __('Day after') }} &rsaquo;</a>@endunless
    </x-slot:actions>
    <x-slot:styles>
        .head { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 4px 16px; padding: 10px 12px; border-radius: 10px; background: #0d542b; color: #fff; margin-bottom: 10px; }
        .head h1 { color: #fff; font-size: 18px; margin: 0; }
        .head .when { font-size: 13px; opacity: .9; }
        .tiles { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 6px; margin-bottom: 8px; }
        .tile { border: 1px solid #d1d5db; border-radius: 8px; padding: 6px 8px; }
        .tile .k { font-size: 9.5px; text-transform: uppercase; letter-spacing: .03em; color: #6b7280; }
        .tile .v { font-size: 15px; font-weight: 700; margin-top: 2px; white-space: nowrap; }
        .tile.main { background: #eaf3de; border-color: #b7d7a8; }
        .shop { margin: 0 0 8px; padding: 6px 10px; border: 1px dashed #9ca3af; border-radius: 8px; font-size: 11.5px; color: #374151; }
        .shop b { color: #111827; }
        .sources { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 10px; font-size: 11px; color: #374151; }
        .src { display: inline-block; padding: 1px 7px; border-radius: 999px; color: #fff; font-weight: 600; font-size: 10px; white-space: nowrap; }
        .list td.c, .list th.c { text-align: center; }
        .list td.mono { font-family: ui-monospace, Consolas, monospace; white-space: nowrap; }
        .list tr.paid td { background: #eaf7ee; }
        .list tr.off td { color: #9ca3af; text-decoration: line-through; }
        .list tr.off td.note { text-decoration: none; }
        .list tfoot td { font-weight: 700; background: #f3f4f6; border-top: 2px solid #9ca3af; }
        .list td.note { font-size: 10px; color: #166534; font-weight: 600; }
        .list td.rider { white-space: nowrap; font-weight: 600; color: #166534; }
        .list td.rider.stay { color: #b45309; }
        .list tr.off td.rider { color: #9ca3af; }
        h2.plain { background: #e5e7eb; color: #374151; }
        .list tr.off td.note { color: #b91c1c; }
        h2 { font-size: 13px; margin: 14px 0 6px; padding: 5px 8px; border-radius: 6px; background: #fef3c7; color: #92400e; }
        .empty { color: #6b7280; margin: 4px 0 0; }
        .list.hold th { background: #fef3c7; }
        @media (max-width: 700px) { .tiles { grid-template-columns: repeat(2, minmax(0, 1fr)); } .page { overflow-x: auto; } }
        @media print { .head, .tile.main, .src, .list tr.paid td, .list tfoot td, h2, .list.hold th { -webkit-print-color-adjust: exact; print-color-adjust: exact; } }
    </x-slot:styles>

    <div class="head">
        <h1>{{ __('Daily sales sheet') }}{{ $person ? ' · '.$person : '' }}</h1>
        <span class="when">{{ $day->format('l, d F Y') }} · {{ __('parcels packed this day, and whether the rider has them') }}</span>
    </div>

    <div class="tiles">
        <div class="tile main"><div class="k">{{ __('Packed') }}</div><div class="v">{{ number_format($totals['orders']) }}</div></div>
        <div class="tile main"><div class="k">{{ __('Amount') }}</div><div class="v">{{ $tk($totals['amount']) }}</div></div>
        <div class="tile"><div class="k">{{ __('Delivery charge') }}</div><div class="v">{{ $tk($totals['delivery']) }}</div></div>
        <div class="tile"><div class="k">{{ __('After delivery charge') }}</div><div class="v">{{ $tk($totals['after']) }}</div></div>
        <div class="tile"><div class="k">{{ __('Paid in advance') }}</div><div class="v">{{ $tk($totals['advance']) }}</div></div>
        <div class="tile"><div class="k">{{ __('Cash to collect') }}</div><div class="v">{{ $tk($totals['cod']) }}</div></div>
    </div>
    <p class="shop">
        {{ __('Given to the rider this day') }}: <b>{{ number_format($given['n']) }}</b> ({{ $tk($given['money']) }})@if ($given['earlier']), {{ __(':n of them packed on another day', ['n' => number_format($given['earlier'])]) }}@endif
        · {{ __('Packed this day, still in the shop') }}: <b>{{ number_format($stays['n']) }}</b>@if ($stays['n']) ({{ $tk($stays['money']) }})@endif
    </p>
    @if ($inShop['packed']->n || $inShop['toPack']->n)
        <p class="shop">{{ __('In the shop now, from any day') }}: {{ __('packed, waiting for the rider') }} <b>{{ number_format($inShop['packed']->n) }}</b> ({{ $tk($inShop['packed']->money) }}) · {{ __('confirmed, waiting to be packed') }} <b>{{ number_format($inShop['toPack']->n) }}</b> ({{ $tk($inShop['toPack']->money) }})</p>
    @endif
    @if ($bySource->isNotEmpty())
        <div class="sources">
            @foreach ($bySource as $channel => $s)
                <span>{!! $source($channel) !!} {{ $s['n'] }} · {{ $tk($s['amount']) }}</span>
            @endforeach
        </div>
    @endif

    @if ($rows->isEmpty())
        <p class="empty">{{ __('No parcel was packed on this day.') }}</p>
    @else
        <table class="list">
            <thead><tr>
                <th class="c">#</th><th>{{ __('Order') }}</th><th>{{ __('Order date') }}</th><th class="c">{{ __('Source') }}</th><th>{{ __('Customer') }}</th><th>CN</th>
                <th class="n">{{ __('Amount') }}</th><th class="n">{{ __('Delivery') }}</th><th class="n">{{ __('After delivery') }}</th><th>{{ __('Rider') }}</th><th>{{ __('Note') }}</th>@unless ($person)<th>{{ __('Moderator') }}</th>@endunless
            </tr></thead>
            <tbody>
                @foreach ($rows as $i => $o)
                    <tr @class(['paid' => ! $o->cancelled && (float) $o->advance_verified > 0, 'off' => $o->cancelled])>
                        <td class="c">{{ $i + 1 }}</td>
                        <td class="mono">{{ $o->order_no }}</td>
                        <td style="white-space:nowrap">{{ $on($o->placed_at) }}</td>
                        <td class="c">{!! $source($o->channel) !!}</td>
                        <td>{{ $o->ship_name }}</td>
                        <td class="mono">{{ $o->consignment_id ?: '-' }}</td>
                        <td class="n">{{ number_format((float) $o->grand_total, 2) }}</td>
                        <td class="n">{{ number_format((float) $o->delivery_charge, 2) }}</td>
                        <td class="n">{{ number_format($o->after, 2) }}</td>
                        <td @class(['rider', 'stay' => $o->stays])>{{ $o->rider }}</td>
                        <td class="note">{{ $o->note }}</td>
                        @unless ($person)<td>{{ $o->person ?? '-' }}</td>@endunless
                    </tr>
                @endforeach
            </tbody>
            <tfoot><tr>
                <td colspan="6">{{ __('Packed, :n orders', ['n' => number_format($totals['orders'])]) }}{{ $rows->where('cancelled', true)->count() ? ' ('.__('struck-out ones not counted').')' : '' }}</td>
                <td class="n">{{ number_format($totals['amount'], 2) }}</td>
                <td class="n">{{ number_format($totals['delivery'], 2) }}</td>
                <td class="n">{{ number_format($totals['after'], 2) }}</td>
                <td colspan="{{ $person ? 2 : 3 }}"></td>
            </tr></tfoot>
        </table>
    @endif

    @if ($earlier->isNotEmpty())
        <h2 class="plain">{{ __('Given to the rider this day, packed on another day') }} · {{ number_format($earlier->count()) }}</h2>
        <table class="list">
            <thead><tr>
                <th class="c">#</th><th>{{ __('Order') }}</th><th>{{ __('Order date') }}</th><th class="c">{{ __('Source') }}</th><th>{{ __('Customer') }}</th><th>CN</th>
                <th class="n">{{ __('Amount') }}</th><th class="n">{{ __('Delivery') }}</th><th>{{ __('Packed on') }}</th><th>{{ __('Note') }}</th>@unless ($person)<th>{{ __('Moderator') }}</th>@endunless
            </tr></thead>
            <tbody>
                @foreach ($earlier as $i => $o)
                    <tr @class(['paid' => ! $o->cancelled && (float) $o->advance_verified > 0, 'off' => $o->cancelled])>
                        <td class="c">{{ $i + 1 }}</td>
                        <td class="mono">{{ $o->order_no }}</td>
                        <td style="white-space:nowrap">{{ $on($o->placed_at) }}</td>
                        <td class="c">{!! $source($o->channel) !!}</td>
                        <td>{{ $o->ship_name }}</td>
                        <td class="mono">{{ $o->consignment_id ?: '-' }}</td>
                        <td class="n">{{ number_format((float) $o->grand_total, 2) }}</td>
                        <td class="n">{{ number_format((float) $o->delivery_charge, 2) }}</td>
                        <td style="white-space:nowrap">{{ $o->packed_at ? $on($o->packed_at) : '-' }}</td>
                        <td class="note">{{ $o->note }}</td>
                        @unless ($person)<td>{{ $o->person ?? '-' }}</td>@endunless
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <h2>{{ __('On hold for stock now') }} · {{ number_format($hold->count()) }}</h2>
    @if ($hold->isEmpty())
        <p class="empty">{{ __('No order is on hold for stock.') }}</p>
    @else
        <table class="list hold">
            <thead><tr>
                <th class="c">#</th><th>{{ __('Order') }}</th><th>{{ __('Order date') }}</th><th class="c">{{ __('Source') }}</th><th>{{ __('Customer') }}</th><th>CN</th>
                <th class="n">{{ __('Amount') }}</th><th class="n">{{ __('Delivery') }}</th><th>{{ __('Why on hold') }}</th>@unless ($person)<th>{{ __('Moderator') }}</th>@endunless
            </tr></thead>
            <tbody>
                @foreach ($hold as $i => $o)
                    <tr>
                        <td class="c">{{ $i + 1 }}</td>
                        <td class="mono">{{ $o->order_no }}</td>
                        <td style="white-space:nowrap">{{ $on($o->placed_at) }}</td>
                        <td class="c">{!! $source($o->channel) !!}</td>
                        <td>{{ $o->ship_name }}</td>
                        <td class="mono">{{ $o->consignment_id ?: '-' }}</td>
                        <td class="n">{{ number_format((float) $o->grand_total, 2) }}</td>
                        <td class="n">{{ number_format((float) $o->delivery_charge, 2) }}</td>
                        <td>{{ $o->reason ? __($o->reason) : '-' }}{{ $o->hold_note ? ' · '.$o->hold_note : '' }}</td>
                        @unless ($person)<td>{{ $o->person ?? '-' }}</td>@endunless
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</x-print-page>
