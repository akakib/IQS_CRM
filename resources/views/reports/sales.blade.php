{{-- Sales report: the open tab (owner 2026-12-06): Summary (the three steps as big cards, tap one for its orders, and where
     the orders came from), Team, By hour / day / month, Top items, By category. On the other tabs the steps are one small row
     that only picks whose numbers the tab splits (no popup), so the tab's own answer is on the first screen. Print / PDF and
     Excel give the open tab for all three steps.
     Every bar and every row with › opens its orders in the popup below (sales-report.orders). --}}
@php
    use App\Models\Order;
    use App\Services\Reports\SalesReport;
    use App\Support\Units;
    $q = fn (array $more = []) => array_merge(['from' => $from, 'to' => $to, 'stage' => $stage], $tab !== 'all' ? ['tab' => $tab] : [], $more);
    $presets = [__('Today') => [today(), today()], __('Yesterday') => [today()->subDay(), today()->subDay()], __('7 days') => [today()->subDays(6), today()], __('This month') => [today()->startOfMonth(), today()]];
    $money = fn ($n) => SalesReport::taka($n);
    $num = fn ($n) => rtrim(rtrim(number_format((float) $n, 3), '0'), '.');
    $stageWord = mb_strtolower(__(SalesReport::STAGES[$stage]));
    $short = ['web' => 'WEB', 'messenger' => 'FB', 'whatsapp' => 'WA', 'comments' => 'FC', 'instagram' => 'IG', 'tiktok' => 'TT', 'telegram' => 'TG', 'phone' => 'PH', 'b2b' => 'B2B', 'other' => 'OT'];
    $all = ['orders' => (int) $channels->sum('orders'), 'money' => (float) $channels->sum('money'), 'ret' => (int) $channels->sum('ret'), 'retMoney' => (float) $channels->sum('ret_money')];
    $retPct = $all['orders'] ? (int) round($all['ret'] / $all['orders'] * 100) : 0;
    // One row per product, its sizes added together (owner 2026-12-08); the name alone, as the sizes are in it.
    $byProduct = app(SalesReport::class)->byProduct($products);
    $itemLine = fn (array $p) => SalesReport::amountLine($p); // grams (kg) or ml (L) under the name
    $items = $byProduct->map(fn ($p) => ['id' => $p['product_id'], 'name' => $p['name'], 'image' => $p['image'],
        'money' => $p['money'], 'amount' => $p['grams'] + $p['ml'],
        'moneyText' => $money($p['money']), 'amountText' => $itemLine($p),
        'out' => $p['out']])->values();
    $cats = app(SalesReport::class)->categories($products);
    $catTotal = max(1, $cats->sum('money'));
    // 12.5 kg · 2 L · 5 pcs: weight and volume apart, pieces for what has no size.
    $howMuch = fn (array $a) => collect([$a['grams'] + $a['ml'] > 0 ? Units::amount($a['grams'], $a['ml']) : null, $a['pcs'] > 0 ? $num($a['pcs']).' '.__('pcs') : null])->filter()->join(' · ') ?: '-';
    $days = \Illuminate\Support\Carbon::parse($from)->diffInDays(\Illuminate\Support\Carbon::parse($to)) + 1;
@endphp

<x-layouts.app :heading="__('Sales report')">
<div x-data="{
        pop: false, title: '', html: '', loading: false, order: null, params: null, q: '', page: 1, pages: 1,
        metric: 'orders', itemMetric: 'money',
        bars: {{ \Illuminate\Support\Js::from($bars) }},
        items: {{ \Illuminate\Support\Js::from($items) }},
        get max() { return Math.max(1, ...this.bars.map(b => b[this.metric])) },
        get top() { const k = this.itemMetric; return [...this.items].sort((a, b) => b[k] - a[k]).slice(0, 15) },
        {{-- Short numbers over the bars so they never run into each other (owner 2026-12-16): 229k, 2.2M, 676 kg, 56.3 kg; the exact amount is in the bar's popup. --}}
        barText(b) { const v = b[this.metric]; if (! v) return ''; if (this.metric === 'money') return v >= 1e6 ? (v / 1e6).toFixed(1) + 'M' : v >= 1000 ? Math.round(v / 1000) + 'k' : Math.round(v); if (this.metric === 'kg') return v >= 100 ? Math.round(v) : Math.round(v * 10) / 10; return v },
        axisText: @js(['orders' => __('Orders'), 'money' => __('BDT'), 'kg' => __('kg')]),
        async show(params, title) {
            this.params = params; this.q = ''; this.page = 1; this.pages = 1;
            this.title = title; this.order = null; this.html = ''; this.pop = true;
            await this.load();
        },
        async load() {
            this.loading = true;
            try {
                const r = await fetch(@js(route('sales-report.orders', $q())) + '&' + new URLSearchParams({ ...this.params, q: this.q, page: this.page }), { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                this.html = r.ok ? await r.text() : @js('<p class="py-6 text-center text-sm text-red-600">'.e(__('Could not load the orders. Try again.')).'</p>');
                this.pages = r.ok ? (parseInt(r.headers.get('X-Pages')) || 1) : 1;
                this.$nextTick(() => { if (this.$refs.popList) this.$refs.popList.scrollTop = 0 });
            } finally { this.loading = false }
        },
        go(n) { this.page = Math.min(this.pages, Math.max(1, n)); this.load() },
        showAll() { this.showTpl('allItems', @js(__('All items'))) },
        showTpl(ref, title) { this.params = null; this.title = title; this.order = null; this.html = this.$refs[ref].innerHTML; this.pop = true },
        pick(e) { const b = e.target.closest('[data-order]'); if (b) this.order = { id: b.dataset.order, no: b.dataset.no } },
    }" @keydown.escape.window="pop = false"@if (request()->boolean('list') && $tab === 'all') x-init="show({ all: 1 }, @js(__(SalesReport::STAGES[$stage])))"@endif>

    @include('reports._sales-tabs', ['active' => $tab])

    {{-- One filter row: dates; the tab's Print / PDF and Excel beside them; the packers' daily sheet under More. --}}
    <div class="mb-4 flex flex-wrap items-center gap-2">
        @foreach ($presets as $label => [$f, $t])
            @php $on = $from === $f->toDateString() && $to === $t->toDateString(); @endphp
            <a href="{{ route('sales-report.index', $q(['from' => $f->toDateString(), 'to' => $t->toDateString()])) }}" @class(['inline-flex min-h-8 items-center rounded-full border px-3 text-sm', 'border-primary bg-primary text-white' => $on, 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50' => ! $on])>{{ $label }}</a>
        @endforeach
        <form method="GET" x-ref="range" class="flex flex-wrap items-center gap-2">
            <input type="hidden" name="stage" value="{{ $stage }}">
            @if ($tab !== 'all')<input type="hidden" name="tab" value="{{ $tab }}">@endif
            <x-date-input name="from" :value="$from" :max="today()->toDateString()" :clearable="false" @date-change="$nextTick(() => $refs.range.requestSubmit())" />
            <span class="text-sm text-gray-400">{{ __('to') }}</span>
            <x-date-input name="to" :value="$to" :max="today()->toDateString()" :clearable="false" @date-change="$nextTick(() => $refs.range.requestSubmit())" />
        </form>
        <div class="flex items-center gap-1.5 md:ml-auto">
            <x-export-buttons :print="route('sales-report.print', $q())" :excel="route('sales-report.excel', $q())" />
            <x-dropdown width="min-w-[13rem]">
                <x-slot:trigger>{{ __('More') }}</x-slot:trigger>
                {{-- The day's packed parcels (for the last day picked): the packers' sheet, not a part of any tab. --}}
                <a href="{{ route('sales-report.daily-sheet', ['day' => $to]) }}" target="_blank" rel="noopener" title="{{ __("The day's packed parcels, for print or PDF") }}">{{ __('Packaging sheet') }}</a>
            </x-dropdown>
        </div>
    </div>

    @if ($tab === 'all')
    {{-- Summary: the three steps side by side. Tap one: the rest of the page follows it, and its orders open in the popup (owner 2026-11-29). --}}
    <div class="mb-5 grid gap-3 md:grid-cols-3">
        @foreach (SalesReport::STAGES as $key => $label)
            @php
                $s = $summary[$key];
                // The numbers are without the orders cancelled since and the ones on hold now; what was left out is told under them.
                $n = $s['orders'];
                $amount = $s['money'];
                $confirmedNet = $summary['confirmed']['orders'];
                $extra = match ($key) {
                    'confirmed' => $n ? __('avg :m an order', ['m' => '৳'.number_format($amount / $n)]) : null,
                    'packed' => $confirmedNet ? __(':p% of confirmed', ['p' => (int) round($n / $confirmedNet * 100)]) : null,
                    default => null,
                };
            @endphp
            <a href="{{ route('sales-report.index', $q(['stage' => $key, 'list' => 1])) }}" @if ($stage === $key) @click.prevent="show({ all: 1 }, @js(__($label)))" @endif @class(['block rounded-2xl border p-4 transition', 'border-primary bg-primary-soft ring-1 ring-primary' => $stage === $key, 'border-gray-200 bg-white hover:border-primary' => $stage !== $key])>
                <span class="flex items-center justify-between gap-2">
                    <span class="text-sm font-semibold text-gray-600">{{ __($label) }}</span>
                </span>
                <span class="mt-1 block text-3xl font-bold tabular-nums text-gray-900">{{ number_format($n) }} <span class="text-sm font-medium text-gray-500">{{ trans_choice('order|orders', $n) }}</span></span>
                <span class="block text-base font-semibold tabular-nums text-gray-800">{{ $money($amount) }}</span>
                <span class="mt-1 block text-sm tabular-nums text-gray-600">{{ Units::amount($s['grams'], $s['ml']) }}{{ $extra ? ' · '.$extra : '' }}</span>
                @php $left = array_filter([__(':n cancelled (:m)', ['n' => $s['cancelled'], 'm' => $money($s['cancelled_money'])]) => $s['cancelled'], __(':n on hold (:m)', ['n' => $s['hold'], 'm' => $money($s['hold_money'])]) => $s['hold']]); @endphp
                @if ($left)<span class="mt-2 block text-xs font-medium text-amber-700">{{ __(':list not counted. With it: :o orders, :t', ['list' => implode(', ', array_keys($left)), 'o' => number_format($s['all_orders']), 't' => $money($s['all_money'])]) }}</span>@endif
                @if ($s['exchange'] ?? 0)<span class="mt-2 block text-xs font-medium text-gray-600">{{ trans_choice(':n exchange parcel is not counted: it sends again what was already sold.|:n exchange parcels are not counted: they send again what was already sold.', $s['exchange'], ['n' => $s['exchange']]) }}{{ $s['exchange_money'] > 0 ? ' '.__('New money from them: :m', ['m' => $money($s['exchange_money'])]) : '' }}</span>@endif
                @php $since = array_filter([__(':n returned', ['n' => $s['returned']]) => $s['returned']]); @endphp
                @if ($since)<span class="mt-2 block text-xs font-medium text-amber-700">{{ __('Since then: :list', ['list' => implode(' · ', array_keys($since))]) }}</span>@endif
            </a>
        @endforeach
    </div>
    @else
    {{-- The other tabs: the steps as one small row (owner 2026-12-06). A tap only picks the step the tab splits; no popup. --}}
    <div class="mb-2 grid grid-cols-3 overflow-hidden rounded-xl border border-gray-300 bg-white text-center">
        @foreach (SalesReport::STAGES as $key => $label)
            <a href="{{ route('sales-report.index', $q(['stage' => $key])) }}" @if ($stage === $key) aria-current="true" @endif @class(['block px-1 py-2', 'border-l border-gray-200' => ! $loop->first, 'bg-primary text-white' => $stage === $key, 'text-gray-700 hover:bg-gray-50' => $stage !== $key])>
                <span class="block text-xs font-medium">{{ __($label) }}</span>
                <span class="block text-lg font-bold leading-tight tabular-nums">{{ number_format($summary[$key]['orders']) }}</span>
                <span @class(['block text-xs tabular-nums', 'text-white/90' => $stage === $key, 'text-gray-500' => $stage !== $key])>{{ $money($summary[$key]['money']) }}</span>
            </a>
        @endforeach
    </div>
    @php
        $s = $summary[$stage];
        $left = array_filter([__(':n cancelled (:m)', ['n' => $s['cancelled'], 'm' => $money($s['cancelled_money'])]) => $s['cancelled'], __(':n on hold (:m)', ['n' => $s['hold'], 'm' => $money($s['hold_money'])]) => $s['hold']]);
    @endphp
    <p class="mb-4 text-xs text-gray-500">{{ Units::amount($s['grams'], $s['ml']) }}@if ($left)<span class="text-amber-700"> · {{ __(':list not counted.', ['list' => implode(', ', array_keys($left))]) }}</span>@endif</p>
    @endif
    @if ($packingNote = SalesReport::packingNote($from))
        <p class="-mt-3 mb-5 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">{{ $packingNote }}</p>
    @endif

    {{-- Summary: where the orders came from: returning or new customer, and per channel. --}}
    @if ($tab === 'all')
    <section class="mb-5 rounded-2xl border border-gray-200 bg-white p-4">
        <div class="mb-3 flex flex-wrap items-baseline justify-between gap-2">
            <h2 class="text-base font-semibold text-gray-900">{{ __('Where the orders came from') }}</h2>
            <span class="text-xs text-gray-500">{{ __(':s orders in these dates', ['s' => __(SalesReport::STAGES[$stage])]) }}</span>
        </div>
        @if (! $all['orders'])
            <p class="py-4 text-center text-sm text-gray-500">{{ __('Nothing :s in these dates.', ['s' => $stageWord]) }}</p>
        @else
            <div class="grid gap-3 sm:grid-cols-2">
                <div class="rounded-xl border-l-4 border-primary bg-gray-50 p-3">
                    <p class="text-sm text-gray-600">{{ __('Repeat customers (bought before)') }}</p>
                    <p class="text-2xl font-bold tabular-nums text-gray-900">{{ $retPct }}%</p>
                    <p class="text-sm tabular-nums text-gray-600">{{ trans_choice(':n order|:n orders', $all['ret'], ['n' => $all['ret']]) }} · {{ $money($all['retMoney']) }}</p>
                </div>
                <div class="rounded-xl border-l-4 border-primary/30 bg-gray-50 p-3">
                    <p class="text-sm text-gray-600">{{ __('New customers (first order)') }}</p>
                    <p class="text-2xl font-bold tabular-nums text-gray-900">{{ 100 - $retPct }}%</p>
                    <p class="text-sm tabular-nums text-gray-600">{{ trans_choice(':n order|:n orders', $all['orders'] - $all['ret'], ['n' => $all['orders'] - $all['ret']]) }} · {{ $money($all['money'] - $all['retMoney']) }}</p>
                </div>
            </div>
            <div class="mt-3 flex h-3 overflow-hidden rounded-full bg-gray-100"><span class="bg-primary" style="width: {{ $retPct }}%"></span><span class="bg-primary/30" style="width: {{ 100 - $retPct }}%"></span></div>
            <p class="mt-2 flex gap-4 text-xs text-gray-500"><span><i class="mr-1 inline-block h-2.5 w-2.5 rounded-sm bg-primary"></i>{{ __('Repeat customers') }}</span><span><i class="mr-1 inline-block h-2.5 w-2.5 rounded-sm bg-primary/30"></i>{{ __('New customers') }}</span></p>

            <div class="mt-2">
                @foreach ($channels as $c)
                    @php $p = (int) round($c->ret / max(1, $c->orders) * 100); $label = Order::channelLabel($c->channel); @endphp
                    <button type="button" @click="show({ channel: @js($c->channel) }, @js($label))"
                        class="grid w-full grid-cols-[2.25rem_minmax(0,1fr)_auto] items-center gap-x-3 gap-y-1.5 rounded-xl px-1.5 py-2.5 text-left hover:bg-gray-50 focus-visible:bg-gray-50">
                        <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-gray-100 text-[11px] font-bold text-gray-500">{{ $short[$c->channel] ?? strtoupper(substr((string) $c->channel, 0, 2)) }}</span>
                        <span class="min-w-0">
                            <span class="block truncate text-sm font-semibold text-gray-900">{{ $label }}</span>
                            <span class="block text-xs text-gray-500">{{ __(':a% of orders · :b% repeat customers', ['a' => (int) round($c->orders / $all['orders'] * 100), 'b' => $p]) }}</span>
                        </span>
                        <span class="text-right tabular-nums">
                            <span class="block text-sm text-gray-900">{{ trans_choice(':n order|:n orders', $c->orders, ['n' => $c->orders]) }} <span class="font-semibold text-primary">›</span></span>
                            <span class="block text-xs text-gray-500">{{ $money($c->money) }}</span>
                        </span>
                        <span class="col-start-2 col-end-4 flex h-2 overflow-hidden rounded-full bg-gray-100"><span class="bg-primary" style="width: {{ $p }}%"></span><span class="bg-primary/30" style="width: {{ 100 - $p }}%"></span></span>
                    </button>
                @endforeach
            </div>
        @endif
    </section>
    @endif

    {{-- The team (owner 2026-11-30): each person's orders and money at this step, per channel, each channel on its own.
         A computer: one table; a phone: a card a person. --}}
    @if ($tab === 'team')
        <section class="mb-5 rounded-2xl border border-gray-200 bg-white p-4">
            <div class="mb-3 flex flex-wrap items-baseline justify-between gap-2">
                <h2 class="text-base font-semibold text-gray-900">{{ __('Team') }}</h2>
                <span class="text-xs text-gray-500">{{ __(':s orders in these dates, by person and source', ['s' => __(SalesReport::STAGES[$stage])]) }}</span>
            </div>
            @if (! $team['rows'])
                <p class="py-4 text-center text-sm text-gray-500">{{ __('Nothing :s in these dates.', ['s' => $stageWord]) }}</p>
            @else
            <div class="hidden overflow-x-auto md:block">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                            <th class="py-2 pr-3">{{ __('Person') }}</th>
                            @foreach ($team['channels'] as $c)<th class="px-3 py-2 text-right">{{ Order::channelLabel($c) }}</th>@endforeach
                            <th class="py-2 pl-3 text-right">{{ __('Total') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ([...$team['rows'], ['name' => __('Total'), 'total' => true] + $team['total']] as $r)
                            <tr @class(['tabular-nums', 'bg-gray-50 font-semibold' => $r['total'] ?? false])>
                                <td class="py-2 pr-3 font-medium text-gray-900">{{ $r['name'] }}</td>
                                @foreach ($team['channels'] as $c)
                                    <td class="px-3 py-2 text-right">@if ($cell = $r['cells'][$c] ?? null)<span class="block text-gray-900">{{ $cell['orders'] }}</span><span class="block text-xs text-gray-500">{{ $money($cell['money']) }}</span>@else<span class="text-gray-300">-</span>@endif</td>
                                @endforeach
                                <td class="py-2 pl-3 text-right"><span class="block font-semibold text-gray-900">{{ $r['orders'] }}</span><span class="block text-xs text-gray-600">{{ $money($r['money']) }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="space-y-2 md:hidden">
                @foreach ([...$team['rows'], ['name' => __('Total'), 'total' => true] + $team['total']] as $r)
                    <div @class(['rounded-xl border border-gray-200 p-3', 'bg-gray-50' => $r['total'] ?? false])>
                        <p class="flex items-baseline justify-between gap-2"><span class="font-semibold text-gray-900">{{ $r['name'] }}</span><span class="text-sm tabular-nums text-gray-900">{{ trans_choice(':n order|:n orders', $r['orders'], ['n' => $r['orders']]) }} · <b>{{ $money($r['money']) }}</b></span></p>
                        <div class="mt-2 grid grid-cols-2 gap-x-3 gap-y-1 text-sm">
                            @foreach ($team['channels'] as $c)
                                @if ($cell = $r['cells'][$c] ?? null)
                                    <span class="text-gray-600">{{ Order::channelLabel($c) }}</span><span class="text-right tabular-nums text-gray-900">{{ $cell['orders'] }} · {{ $money($cell['money']) }}</span>
                                @endif
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>
            @endif
        </section>
    @endif

    {{-- One day picked: by hour. More days: by day (by month when the dates run past two months). Tap a bar for its orders. --}}
    @if ($tab === 'time')
    <section class="mb-5 rounded-2xl border border-gray-200 bg-white p-4">
        <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-base font-semibold text-gray-900">{{ __(':s by :p', ['s' => __(SalesReport::STAGES[$stage]), 'p' => ['month' => __('month'), 'hour' => __('hour')][$by] ?? __('day')]) }}</h2>
            <div class="grid grid-cols-3 gap-1 rounded-xl bg-gray-100 p-1">
                @foreach (['orders' => __('Orders'), 'money' => '৳', 'kg' => __('kg')] as $k => $l)
                    <button type="button" @click="metric = @js($k)" :class="metric === @js($k) ? 'bg-white text-gray-900 shadow-sm' : 'text-gray-500'" class="min-h-8 rounded-lg px-3 text-xs font-semibold">{{ $l }}</button>
                @endforeach
            </div>
        </div>
        {{-- Every bar at least 2rem wide (a month 3.5rem) so its number fits; more bars than the screen holds scroll sideways. --}}
        <div class="flex h-52 items-end gap-1.5 overflow-x-auto border-b border-gray-200 pb-6 pt-2">
            <template x-for="b in bars" :key="b.key">
                <button type="button" @click="show({ day: b.key }, b.title)" :aria-label="b.title" class="group relative flex h-full {{ $by === 'month' ? 'min-w-[3.5rem]' : 'min-w-[2rem]' }} flex-1 flex-col items-center justify-end">
                    <span class="mb-0.5 whitespace-nowrap text-[11px] font-semibold tabular-nums text-gray-700" x-text="barText(b)"></span>
                    <span class="w-full max-w-9 rounded-t-md group-hover:ring-2 group-hover:ring-primary group-hover:ring-offset-1" :class="b[metric] ? 'bg-primary' : 'bg-gray-200'" :style="`height: ${Math.max(2, b[metric] / max * 150)}px`"></span>
                    <span class="absolute -bottom-5 whitespace-nowrap text-[10px] text-gray-500" x-text="b.label"></span>
                </button>
            </template>
        </div>
        {{-- What the two axes are: Orders / BDT / kg against Hour / Day / Month (owner 2026-12-16). --}}
        <p class="mt-2 flex items-center justify-between gap-2 text-xs">
            <span class="font-semibold text-gray-900" x-text="axisText[metric] + ' vs ' + @js(['hour' => __('Hour'), 'month' => __('Month')][$by] ?? __('Day'))"></span>
            <span class="text-gray-400">{{ __('Tap a bar for its orders') }}</span>
        </p>
    </section>
    @endif

    {{-- Top items and By category: the list adds up to the money of the items; the closing lines take it to the step's money (the tile). --}}
    @php
        $closingLines = $closing ? array_filter([
            [__('Items'), $closing['items']],
            $closing['delivery'] != 0 ? [__('Delivery charge'), $closing['delivery']] : null,
            $closing['discount'] != 0 ? [__('Discount'), -$closing['discount']] : null,
            abs($closing['other']) >= 0.005 ? [__('Other lines and adjustments'), $closing['other']] : null,
        ]) : [];
    @endphp
    @if (in_array($tab, ['items', 'categories'], true))
    <div class="mb-5 space-y-5">
        {{-- Top items: tap one for the orders that had it; out of stock = a top seller you cannot sell now. --}}
        @if ($tab === 'items')
        <section class="rounded-2xl border border-gray-200 bg-white p-4">
            <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-base font-semibold text-gray-900">{{ __('Top items') }}</h2>
                <div class="grid grid-cols-2 gap-1 rounded-xl bg-gray-100 p-1">
                    @foreach (['money' => '৳', 'amount' => __('g')] as $k => $l)
                        <button type="button" @click="itemMetric = @js($k)" :class="itemMetric === @js($k) ? 'bg-white text-gray-900 shadow-sm' : 'text-gray-500'" class="min-h-8 rounded-lg px-3 text-xs font-semibold">{{ $l }}</button>
                    @endforeach
                </div>
            </div>
            @if ($items->isEmpty())
                <p class="py-4 text-center text-sm text-gray-500">{{ __('Nothing :s in these dates.', ['s' => $stageWord]) }}</p>
            @else
                <template x-for="it in top" :key="it.id">
                    <button type="button" @click="show({ product: it.id }, it.name)" class="grid w-full grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 gap-y-1.5 rounded-xl px-1.5 py-2 text-left hover:bg-gray-50">
                        <span class="flex min-w-0 items-center gap-2 text-sm font-medium text-gray-900"><x-product-thumb x-src="it.image" size="sm" /><span class="line-clamp-2 min-w-0"><span x-text="it.name"></span><span x-show="it.out" class="ml-1.5 rounded-full bg-red-100 px-2 py-0.5 text-[11px] font-bold text-red-700" x-text="it.out === 'all' ? @js(__('Out of stock')) : @js(__('Some sizes out'))"></span></span></span>
                        <span class="text-sm font-semibold tabular-nums text-gray-900"><span x-text="itemMetric === 'money' ? it.moneyText : it.amountText"></span> <span class="text-primary">›</span></span>
                        <span class="col-span-2 h-2 overflow-hidden rounded-full bg-gray-100"><span class="block h-full rounded-full bg-primary" :style="`width: ${top[0][itemMetric] ? it[itemMetric] / top[0][itemMetric] * 100 : 0}%`"></span></span>
                    </button>
                </template>
                <button type="button" @click="showAll()" class="mt-2 inline-flex min-h-9 items-center rounded-lg border border-gray-300 px-3 text-sm font-medium text-gray-700 hover:bg-gray-50">{{ __('All items (:n)', ['n' => $items->count()]) }} ›</button>
            @endif
        </section>
        @endif

        {{-- Categories: the share of the money. --}}
        @if ($tab === 'categories')
        <section class="rounded-2xl border border-gray-200 bg-white p-4">
            <h2 class="mb-2 text-base font-semibold text-gray-900">{{ __('By category') }}</h2>
            @forelse ($cats as $ci => $c)
                {{-- Tap: the category's items with their sizes (template cat-N below, no extra request). --}}
                <button type="button" @click="showTpl('cat{{ $ci }}', @js($c['name']))" class="grid w-full grid-cols-[7.5rem_minmax(0,1fr)_3.75rem] items-center gap-3 rounded-lg px-1 py-1.5 text-left text-sm hover:bg-gray-50">
                    <span class="min-w-0"><span class="block truncate text-gray-800">{{ $c['name'] }}</span><span class="block truncate text-xs text-gray-500">{{ $howMuch($c) }}</span></span>
                    <span class="h-2 overflow-hidden rounded-full bg-gray-100"><span class="block h-full rounded-full bg-primary/40" style="width: {{ $c['money'] / $catTotal * 100 }}%"></span></span>
                    <span class="text-right font-semibold tabular-nums text-gray-600">{{ (int) round($c['money'] / $catTotal * 100) }}% <span class="text-primary">›</span></span>
                </button>
            @empty
                <p class="py-4 text-center text-sm text-gray-500">{{ __('Nothing :s in these dates.', ['s' => $stageWord]) }}</p>
            @endforelse
            @if ($cats->isNotEmpty())<p class="mt-2 text-xs text-gray-500">{{ __(':m in all. Tap a category for its items by size.', ['m' => $money($cats->sum('money'))]) }}</p>@endif
        </section>
        @endif

        @if ($closingLines)
            <section class="rounded-2xl border border-gray-200 bg-white p-4 text-sm">
                <h2 class="mb-2 text-base font-semibold text-gray-900">{{ __('From items to the :s money', ['s' => $stageWord]) }}</h2>
                @foreach ($closingLines as [$label, $value])
                    <p class="flex justify-between gap-3 py-1 tabular-nums"><span class="text-gray-600">{{ $label }}</span><span class="text-gray-900">{{ $money($value) }}</span></p>
                @endforeach
                <p class="mt-1 flex justify-between gap-3 border-t border-gray-200 pt-2 font-semibold tabular-nums"><span>{{ trans_choice('Total of the :n order|Total of the :n orders', $closing['orders'], ['n' => number_format($closing['orders'])]) }}</span><span>{{ $money($closing['total']) }}</span></p>
            </section>
        @endif
    </div>
    @endif

    {{-- Every item of this step, shown in the popup (All items). --}}
    {{-- Each category's items by size, shown in the popup. --}}
    @foreach ($cats as $ci => $c)
        <template x-ref="cat{{ $ci }}">
            <p class="mb-2 text-sm text-gray-600">{{ $howMuch($c) }} · {{ $money($c['money']) }}</p>
            <ul class="divide-y divide-gray-100">
                @foreach ($c['items'] as $it)
                    <li class="py-2.5 text-sm">
                        <div class="flex items-start justify-between gap-3">
                            <button type="button" @click="show({ product: {{ $it['product_id'] }} }, @js($it['name']))" class="flex min-w-0 items-center gap-2 text-left font-medium text-gray-900 hover:text-primary"><x-product-thumb :src="$it['image']" size="sm" /><span>{{ $it['name'] }} <span class="text-primary">›</span></span></button>
                            <span class="shrink-0 text-right tabular-nums"><span class="block font-semibold text-gray-900">{{ $howMuch($it) }}</span><span class="block text-xs text-gray-500">{{ $money($it['money']) }}</span></span>
                        </div>
                        <p class="mt-1 flex flex-wrap gap-1.5 text-xs text-gray-600">
                            @foreach ($it['sizes'] as $s)
                                <span class="rounded-full bg-gray-100 px-2 py-0.5">{{ $s['label'] ? $s['label'].' ' : '' }}{{ $s['qty'] }}@if ($s['unsized']) <span class="text-amber-700">· {{ __('size not set') }}</span>@endif</span>
                            @endforeach
                        </p>
                    </li>
                @endforeach
            </ul>
        </template>
    @endforeach

    <template x-ref="allItems">
        <ul class="divide-y divide-gray-100">
            @foreach ($byProduct as $p)
                <li class="flex items-start justify-between gap-3 py-2.5 text-sm">
                    <x-product-thumb :src="$p['image']" size="sm" />
                    <span class="min-w-0 flex-1">
                        <span class="block text-gray-900">{{ $p['name'] }}</span>
                        <span class="block text-xs text-gray-500">{{ $itemLine($p) }}</span>
                    </span>
                    <span class="shrink-0 font-semibold tabular-nums text-gray-900">{{ $money($p['money']) }}</span>
                </li>
            @endforeach
        </ul>
    </template>

    {{-- The popup: a list of orders (or all items); tap an order number to open the order inside it. --}}
    <div x-show="pop" x-cloak class="fixed inset-0 z-[80] flex items-end justify-center sm:items-center sm:px-4" role="dialog" aria-modal="true">
        <div class="absolute inset-0 bg-black/40"></div>{{-- a click outside does not close it (owner's ask); only the x does --}}
        <div class="relative flex max-h-[88dvh] w-full max-w-2xl flex-col rounded-t-2xl bg-white shadow-xl sm:rounded-2xl" :class="order ? 'h-[88dvh]' : ''">
            <div class="sticky top-0 z-10 flex shrink-0 items-center justify-between gap-3 border-b border-gray-100 bg-white px-5 py-3">
                <div class="flex min-w-0 items-center gap-2">
                    <button type="button" x-show="order" @click="order = null" class="text-sm font-medium text-primary">‹ {{ __('List') }}</button>
                    <h3 class="truncate text-sm font-semibold text-gray-900" x-text="order ? order.no : title"></h3>
                </div>
                <button type="button" @click="pop = false" class="text-xl leading-none text-gray-400 hover:text-gray-600" aria-label="{{ __('Close') }}">&times;</button>
            </div>
            {{-- An order list can be searched and comes a page at a time. --}}
            <div x-show="! order && params" class="shrink-0 border-b border-gray-100 px-5 py-2">
                <input type="search" x-model="q" @input.debounce.350ms="page = 1; load()" placeholder="{{ __('Search order no, name or phone') }}" autocomplete="off"
                    class="h-8 w-full rounded-lg border border-gray-300 px-3 text-sm focus:border-primary focus:ring-primary">
            </div>
            <div x-show="! order" x-ref="popList" class="min-h-0 overflow-y-auto px-5 py-3" @click="pick($event)">
                <p x-show="loading && ! html" class="py-6 text-center text-sm text-gray-500">{{ __('Loading...') }}</p>
                <div x-html="html" :class="loading ? 'opacity-50' : ''"></div>
            </div>
            <div x-show="! order && params && pages > 1" class="flex shrink-0 items-center justify-between gap-3 border-t border-gray-100 px-5 py-2 text-sm">
                <button type="button" @click="go(page - 1)" :disabled="page <= 1 || loading" class="inline-flex h-8 items-center rounded-lg border border-gray-300 px-3 font-medium text-gray-700 hover:border-primary disabled:opacity-40">{{ __('Previous') }}</button>
                <span class="tabular-nums text-gray-600">{{ __('Page') }} <span x-text="page"></span> {{ __('of') }} <span x-text="pages"></span></span>
                <button type="button" @click="go(page + 1)" :disabled="page >= pages || loading" class="inline-flex h-8 items-center rounded-lg border border-gray-300 px-3 font-medium text-gray-700 hover:border-primary disabled:opacity-40">{{ __('Next') }}</button>
            </div>
            <template x-if="order">
                <iframe :src="@js(route('desk.index', ['embed' => 1])) + '&order=' + order.id" title="{{ __('Order') }}" class="min-h-0 w-full flex-1 border-0 bg-gray-50"></iframe>
            </template>
        </div>
    </div>
</div>
</x-layouts.app>
