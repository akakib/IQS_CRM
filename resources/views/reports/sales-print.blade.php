{{-- One tab of the Sales report for paper or PDF (owner 2026-12-06): the rows of the open tab for each step (Confirmed, Packed,
     Delivered), each closed by totals that are that step's own numbers (the bottom equals the top). The tables are
     SalesReportController::portion(). --}}
@php
    use App\Services\Reports\SalesReport;
    use App\Support\Units;
    use Illuminate\Support\Carbon;
    $num = fn ($n) => rtrim(rtrim(number_format((float) $n, 3), '0'), '.');
    $cell = fn (array $col, $v) => match (true) {
        $v === null || $v === '' => '',
        $col['type'] === 'money' => SalesReport::taka($v),
        $col['type'] === 'amount' => ($v[0] ?? 0) + ($v[1] ?? 0) > 0 ? Units::amount((float) $v[0], (float) $v[1]) : '-',
        $col['type'] === 'int' => is_numeric($v) ? number_format((float) $v) : $v,
        $col['type'] === 'num' => is_numeric($v) ? $num($v) : $v,
        default => $v,
    };
    $right = fn (array $col) => $col['type'] !== 'text';
    $dates = $from === $to ? Carbon::parse($from)->format('d M Y') : Carbon::parse($from)->format('d M Y').' to '.Carbon::parse($to)->format('d M Y');
    $back = route('sales-report.index', array_merge(['from' => $from, 'to' => $to, 'stage' => $stage], $tab !== 'all' ? ['tab' => $tab] : []));
@endphp
@php $name = $parts[0]['portion']['name']; @endphp
<x-print-page :title="__('Sales :s :f to :t', ['s' => $name, 'f' => $from, 't' => $to])" :back="$back">
    <x-slot:styles>.list tr.total td { font-weight: 700; background: #f3f4f6; } .list tr.total.first td { border-top: 2px solid #6b7280; } h2.step { margin: 22px 0 6px; font-size: 16px; } h2.step:first-of-type { margin-top: 8px; }</x-slot:styles>
    <h1>{{ __('Sales') }} · {{ $name }}</h1>
    <div class="meta">{{ $dates }} · {{ __('Printed :t by :n', ['t' => now()->format('d M Y, g:i A'), 'n' => auth()->user()->name]) }}</div>
    {{-- All three steps, one after the other (owner 2026-12-06). --}}
    @foreach ($parts as ['stage' => $step, 'summary' => $summary, 'portion' => $portion])
        <h2 class="step">{{ __(SalesReport::STAGES[$step]) }}</h2>
        <div class="sum">
            <span>{{ __('Orders') }}: <b>{{ number_format($summary['orders']) }}</b></span>
            <span>{{ __('Money') }}: <b>{{ SalesReport::taka($summary['money']) }}</b></span>
            <span>{{ __('Amount') }}: <b>{{ Units::amount($summary['grams'], $summary['ml']) }}</b></span>
        </div>
        @if ($portion['note'])<p class="warn">{{ $portion['note'] }}</p>@endif
        @if (! $portion['rows'])
            <p>{{ __('Nothing in these dates.') }}</p>
        @else
            <table class="list">
                <thead><tr><th>#</th>@foreach ($portion['cols'] as $col)<th @class(['n' => $right($col)])>{{ $col['label'] }}</th>@endforeach</tr></thead>
                <tbody>
                    @foreach ($portion['rows'] as $i => $row)
                        <tr><td>{{ $i + 1 }}</td>@foreach ($portion['cols'] as $k => $col)<td @class(['n' => $right($col)])>{{ $cell($col, $row[$k]) }}</td>@endforeach</tr>
                    @endforeach
                    @foreach ($portion['foot'] as $j => $row)
                        <tr @class(['total', 'first' => $j === 0])><td></td>@foreach ($portion['cols'] as $k => $col)<td @class(['n' => $right($col)])>{{ $cell($col, $row[$k]) }}</td>@endforeach</tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    @endforeach
</x-print-page>
