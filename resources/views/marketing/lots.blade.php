@php
    $input = 'w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-primary focus:outline-none';
    $tk = fn ($v) => '৳'.number_format((float) $v);
    $usd = fn ($v) => '$'.number_format((float) $v, 2);
    $vendorOptions = $vendors->where('is_active', true)->pluck('name', 'id')->all();
    // Vendor phone box hidden for now (owner 2026-12-02): set true to show it again. A saved phone is kept as it is.
    $vendorPhone = false;
    $typeLabel = ['lot' => __('Buy USD'), 'paid' => __('Pay BDT'), 'received' => __('BDT back')];
    $statusBadge = ['paid' => ['green', __('Paid')], 'part' => ['amber', __('Part paid')], 'due' => ['red', __('Not paid')]];
    $editOpen = $errors->any() ? (int) old('_vendor') : 0;
    // Each vendor's own accounts, for "which of their accounts" (the add and the edit popups).
    // Purposes (owner 2026-12-03): what the dollars are for. Type first, then the names under it.
    $adType = \App\Http\Controllers\UsdLotController::AD_TYPE;
    $platformName = ['meta' => 'Meta', 'google' => 'Google'];
    $purposeName = fn ($p) => $p->name.($p->platform ? ' · '.$platformName[$p->platform] : '');
    $purposeLabel = $purposes->mapWithKeys(fn ($p) => [$p->id => $p->type.' · '.$purposeName($p)])->all();
    $purposeByType = $purposes->where('is_active', true)->groupBy('type')->map(fn ($g) => $g->mapWithKeys(fn ($p) => [$p->id => $purposeName($p)])->all());
    $purposeTypes = $purposes->pluck('type')->unique()->values();
    $oldPurposeType = old('purpose_id') ? ($purposes->firstWhere('id', (int) old('purpose_id'))->type ?? '') : '';
    $byVendor = $accounts->groupBy('vendor_id')->map(fn ($g) => $g->mapWithKeys(fn ($a) => [$a->id => \App\Http\Controllers\UsdLotController::accountLabel($a)])->all());
@endphp

{{-- Ad dollars (was "USD lots", owner 2026-12-02): dollars bought for ads, what we owe each vendor, and every transaction. --}}
<x-layouts.app :heading="__('Ad dollars')">
    <p class="mb-4 text-sm text-gray-500">{{ __('Dollars bought for ads. Ad spend is costed at the rate of the dollars bought first.') }}</p>

    {{-- Where we stand with all vendors together. --}}
    <div class="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div class="rounded-xl border border-gray-200 bg-white p-3"><p class="text-xs text-gray-500">{{ __('Vendors will get') }}</p><p @class(['text-lg font-semibold tabular-nums', 'text-red-700' => $totals['due'] > 0])>{{ $tk($totals['due']) }}</p><p class="text-xs text-gray-400">{{ __('from us') }}</p></div>
        <div class="rounded-xl border border-gray-200 bg-white p-3"><p class="text-xs text-gray-500">{{ __('We will get') }}</p><p class="text-lg font-semibold tabular-nums text-blue-700">{{ $tk($totals['advance']) }}</p><p class="text-xs text-gray-400">{{ __('paid in advance') }}</p></div>
        <div class="rounded-xl border border-gray-200 bg-white p-3"><p class="text-xs text-gray-500">{{ __('Dollars not spent yet') }}</p><p class="text-lg font-semibold tabular-nums">{{ $usd($totals['usd_left']) }}</p></div>
        <div class="rounded-xl border border-gray-200 bg-white p-3"><p class="text-xs text-gray-500">{{ __('Bought this month') }}</p><p class="text-lg font-semibold tabular-nums">{{ $usd($totals['usd_month']) }}</p><p class="text-xs text-gray-500">{{ $tk($totals['bdt_month']) }}</p></div>
    </div>

    @if ($noPurpose)
        <a href="{{ route('usd-lots.index') }}#transactions" class="mb-4 block rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800">{{ trans_choice(':n purchase has no purpose yet. Open it with Edit and choose what the dollars were for.|:n purchases have no purpose yet. Open each with Edit and choose what the dollars were for.', $noPurpose, ['n' => $noPurpose]) }}</a>
    @endif

    {{-- Tabs to look, one "Add transaction" button to add (owner 2026-12-02). Short tab names so a phone shows all three. --}}
    <div x-data="tabs('purchases')">
        <div class="flex flex-wrap items-end justify-between gap-2">
            <x-tabs :tabs="['purchases' => [__('Purchases'), '#purchases'], 'summary' => [__('Summary'), '#summary'], 'vendors' => [__('Vendors'), '#vendors', $vendors->count() ?: null], 'transactions' => [__('Transactions'), '#transactions'], 'purposes' => [__('Purposes'), '#purposes'], 'deleted' => [__('Deleted'), '#deleted', $trash->count() ?: null], 'log' => [__('Log'), '#log']]" active="purchases" />
            @can('marketing.create')
                <x-button type="button" size="sm" class="mb-3" @click="$dispatch('open-modal', 'add-transaction')">+ {{ __('Add transaction') }}</x-button>
            @endcan
        </div>

        {{-- Dollar purchases, each with how much of it is paid (money paid covers the oldest first). --}}
        <section x-show="tab === 'purchases'">
            <form method="GET" action="{{ route('usd-lots.index') }}#purchases" x-ref="f" @select-change="setTimeout(() => $refs.f.requestSubmit(), 0)" class="mb-3 flex flex-wrap items-center gap-2">
                <x-simple-select name="vendor" :options="['' => __('All vendors')] + $vendors->pluck('name', 'id')->all()" :value="(string) ($filters['vendor'] ?? '')" />
                <x-simple-select name="purpose" :options="['' => __('All purposes')] + $purposeLabel" :value="(string) ($filters['purpose'] ?? '')" />
                <x-simple-select name="open" :options="['' => __('All purchases'), '1' => __('With dollars left')]" :value="$filters['open'] ? '1' : ''" />
                <x-simple-select name="per_page" :options="[25 => __(':n / page', ['n' => 25]), 50 => __(':n / page', ['n' => 50]), 100 => __(':n / page', ['n' => 100])]" :value="$perPage" />
                @if ($filters['vendor'] || $filters['open'] || $filters['purpose'])
                    <a href="{{ route('usd-lots.index') }}" class="rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('Clear') }}</a>
                @endif
            </form>
            @if ($lots->isEmpty())
                <div class="rounded-xl border border-dashed border-gray-300 bg-white p-10 text-center text-sm text-gray-500">
                    {{ __('No dollar purchase yet.') }}
                    @can('marketing.create')<button type="button" @click="$dispatch('open-modal', 'add-transaction')" class="ml-1 font-medium text-primary hover:underline">{{ __('Add transaction') }}</button>@endcan
                </div>
            @else
                <x-list.table>
                    <x-slot:head>
                        <th>{{ __('Date') }}</th><th>{{ __('Vendor') }}</th><th>{{ __('Purpose') }}</th><th class="text-right">{{ __('USD') }}</th><th class="text-right">{{ __('Rate') }}</th>
                        <th class="text-right">{{ __('Taka') }}</th><th>{{ __('Payment') }}</th><th class="text-right">{{ __('Left') }}</th>
                    </x-slot:head>
                    @foreach ($lots as $l)
                        @php $st = $lotStatus[$l->id] ?? ['paid' => 0, 'status' => 'due']; @endphp
                        <tr class="border-t border-gray-100 [&_td]:px-4 [&_td]:py-3">
                            <td>{{ date('d M Y', strtotime($l->purchased_on)) }}</td>
                            <td>{{ $l->vendor }}@if ($l->note)<span class="block text-xs text-gray-400">{{ $l->note }}</span>@endif</td>
                            <td>@if ($l->purpose_id){{ $purposeLabel[$l->purpose_id] ?? '-' }}@else<span class="font-medium text-red-700">{{ __('Not set') }}</span>@endif</td>
                            <td class="text-right tabular-nums">{{ $usd($l->usd) }}</td>
                            <td class="text-right tabular-nums">{{ number_format((float) $l->rate, 2) }}</td>
                            <td class="text-right tabular-nums">{{ $tk($l->bdt_total) }}</td>
                            <td><x-badge :color="$statusBadge[$st['status']][0]">{{ $statusBadge[$st['status']][1] }}</x-badge>
                                @if ($st['status'] === 'part')<span class="block text-xs text-gray-500">{{ __(':p of :t', ['p' => $tk($st['paid']), 't' => $tk($l->bdt_total)]) }}</span>@endif
                                @if ($st['status'] !== 'paid' && $l->due_date)<span @class(['block text-xs', 'font-medium text-red-700' => $l->due_date <= today()->toDateString(), 'text-gray-500' => $l->due_date > today()->toDateString()])>{{ __('due :d', ['d' => date('d M', strtotime($l->due_date))]) }}</span>@endif</td>
                            <td @class(['text-right tabular-nums', 'text-gray-400' => (float) $l->usd_remaining <= 0, 'font-medium text-primary' => (float) $l->usd_remaining > 0])>{{ $usd($l->usd_remaining) }}</td>
                        </tr>
                    @endforeach
                </x-list.table>
                <x-list.cards>
                    @foreach ($lots as $l)
                        @php $st = $lotStatus[$l->id] ?? ['paid' => 0, 'status' => 'due']; @endphp
                        <div class="rounded-xl border border-gray-200 bg-white p-4">
                            <div class="flex items-center justify-between gap-2">
                                <p class="font-medium text-gray-800">{{ $usd($l->usd) }} <span class="text-xs font-normal text-gray-500">@ {{ number_format((float) $l->rate, 2) }}</span></p>
                                <x-badge :color="$statusBadge[$st['status']][0]">{{ $statusBadge[$st['status']][1] }}</x-badge>
                            </div>
                            <p class="mt-1 text-xs text-gray-500">{{ $l->vendor }} · {{ date('d M Y', strtotime($l->purchased_on)) }} · {{ $tk($l->bdt_total) }}@if ($st['status'] === 'part') · {{ __(':p paid', ['p' => $tk($st['paid'])]) }}@endif @if ($st['status'] !== 'paid' && $l->due_date) · {{ __('due :d', ['d' => date('d M', strtotime($l->due_date))]) }}@endif</p>
                            <p class="mt-1 text-xs">@if ($l->purpose_id)<span class="text-gray-700">{{ $purposeLabel[$l->purpose_id] ?? '-' }}</span>@else<span class="font-medium text-red-700">{{ __('Purpose not set') }}</span>@endif</p>
                            <p class="mt-1 text-sm tabular-nums text-primary">{{ __(':u left', ['u' => $usd($l->usd_remaining)]) }}</p>
                        </div>
                    @endforeach
                </x-list.cards>
                <div class="mt-4">{{ $lots->fragment('purchases')->links() }}</div>
            @endif
        </section>

        {{-- Vendors: each with where we stand and their accounts; Edit opens a popup like Add vendor. --}}
        {{-- Summary (owner 2026-12-12): any dates, this month unless chosen. Bought, by vendor, and what ads spent. --}}
        @php $sm = $summary; $rateText = fn ($r) => $r === null ? '-' : '৳'.number_format($r, 2); @endphp
        <section x-show="tab === 'summary'" x-cloak class="space-y-4">
            <form method="GET" action="{{ route('usd-lots.index') }}#summary" x-ref="sf" @select-change="setTimeout(() => $refs.sf.requestSubmit(), 0)" class="flex flex-wrap items-center gap-2">
                <x-date-range from-name="s_from" to-name="s_to" :from="$sm['from']" :to="$sm['to']" />
                @if (request()->query('s_from') || request()->query('s_to'))
                    <a href="{{ route('usd-lots.index') }}#summary" class="rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('Clear') }}</a>
                @endif
            </form>
            <p class="text-sm text-gray-500">{{ __(':a to :b', ['a' => date('d M Y', strtotime($sm['from'])), 'b' => date('d M Y', strtotime($sm['to']))]) }}</p>
            <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <div class="rounded-xl border border-gray-200 bg-white p-3"><p class="text-xs text-gray-500">{{ __('Dollars bought') }}</p><p class="text-lg font-semibold tabular-nums">{{ $usd($sm['usd']) }}</p><p class="text-xs text-gray-400">{{ trans_choice(':n purchase|:n purchases', $sm['n'], ['n' => $sm['n']]) }}</p></div>
                <div class="rounded-xl border border-gray-200 bg-white p-3"><p class="text-xs text-gray-500">{{ __('Taka paid for them') }}</p><p class="text-lg font-semibold tabular-nums">{{ $tk($sm['bdt']) }}</p></div>
                <div class="rounded-xl border border-gray-200 bg-white p-3"><p class="text-xs text-gray-500">{{ __('Average rate') }}</p><p class="text-lg font-semibold tabular-nums">{{ $rateText($sm['rate']) }}</p><p class="text-xs text-gray-400">{{ __('taka for one dollar') }}</p></div>
                <div class="rounded-xl border border-gray-200 bg-white p-3"><p class="text-xs text-gray-500">{{ __('Spent on ads') }}</p><p class="text-lg font-semibold tabular-nums">{{ $usd($sm['spent']['usd']) }}</p>
                    <p class="text-xs text-gray-500">{{ $tk($sm['spent']['bdt']) }} · {{ __('rate :r', ['r' => $rateText($sm['spent']['rate'])]) }}</p></div>
            </div>
            @if ($sm['spent']['unfunded'] > 0)
                <p class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">{{ __(':u of this ad spend has no bought dollars behind it yet: its taka is counted at the last rate until a purchase is added.', ['u' => $usd($sm['spent']['unfunded'])]) }}</p>
            @endif
            @if ($sm['vendors']->isEmpty())
                <div class="rounded-xl border border-dashed border-gray-300 bg-white p-8 text-center text-sm text-gray-500">{{ __('No dollars bought in these dates.') }}</div>
            @else
                {{-- Phone: a card per vendor. --}}
                <div class="space-y-2 md:hidden">
                    @foreach ($sm['vendors'] as $v)
                        <div class="rounded-xl border border-gray-200 bg-white p-3">
                            <div class="flex items-baseline justify-between gap-2"><a href="{{ route('usd-lots.vendor', $v->id) }}" class="font-medium text-gray-900 hover:underline">{{ $v->name }}</a><span class="text-xs text-gray-400">{{ trans_choice(':n purchase|:n purchases', (int) $v->n, ['n' => (int) $v->n]) }}</span></div>
                            <p class="mt-1 text-sm tabular-nums text-gray-700">{{ $usd($v->usd) }} × {{ $rateText($v->rate) }} = <span class="font-semibold text-gray-900">{{ $tk($v->bdt) }}</span></p>
                            @if ((float) $v->low !== (float) $v->high)<p class="text-xs text-gray-400">{{ __('average of :a to :b', ['a' => number_format((float) $v->low, 2), 'b' => number_format((float) $v->high, 2)]) }}</p>@endif
                        </div>
                    @endforeach
                    <div class="rounded-xl border border-gray-200 bg-gray-50 p-3 text-sm font-semibold tabular-nums">{{ __('Total') }}: {{ $usd($sm['usd']) }} × {{ $rateText($sm['rate']) }} = {{ $tk($sm['bdt']) }}</div>
                </div>
                <div class="hidden overflow-hidden rounded-xl border border-gray-200 bg-white md:block">
                    <table class="w-full text-sm">
                        <thead class="bg-gray-50 text-left text-xs text-gray-500"><tr>
                            <th class="px-3 py-2 font-medium">{{ __('Vendor') }}</th><th class="px-3 py-2 text-right font-medium">{{ __('Dollars') }}</th>
                            <th class="px-3 py-2 text-right font-medium">{{ __('Rate') }}</th><th class="px-3 py-2 text-right font-medium">{{ __('Taka') }}</th>
                        </tr></thead>
                        <tbody class="divide-y divide-gray-100">
                            @foreach ($sm['vendors'] as $v)
                                <tr>
                                    <td class="px-3 py-2"><a href="{{ route('usd-lots.vendor', $v->id) }}" class="font-medium text-gray-900 hover:underline">{{ $v->name }}</a>
                                        <p class="text-xs text-gray-400">{{ trans_choice(':n purchase|:n purchases', (int) $v->n, ['n' => (int) $v->n]) }}</p></td>
                                    <td class="px-3 py-2 text-right tabular-nums">{{ $usd($v->usd) }}</td>
                                    <td class="px-3 py-2 text-right tabular-nums">{{ $rateText($v->rate) }}
                                        @if ((float) $v->low !== (float) $v->high)<p class="text-xs text-gray-400">{{ __('average of :a to :b', ['a' => number_format((float) $v->low, 2), 'b' => number_format((float) $v->high, 2)]) }}</p>@endif</td>
                                    <td class="px-3 py-2 text-right tabular-nums">{{ $tk($v->bdt) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot class="border-t border-gray-200 font-semibold"><tr>
                            <td class="px-3 py-2">{{ __('Total') }}</td><td class="px-3 py-2 text-right tabular-nums">{{ $usd($sm['usd']) }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ $rateText($sm['rate']) }}</td><td class="px-3 py-2 text-right tabular-nums">{{ $tk($sm['bdt']) }}</td>
                        </tr></tfoot>
                    </table>
                </div>
            @endif
        </section>

        <section x-show="tab === 'vendors'" x-cloak class="space-y-4">
            @can('marketing.create')
                <div class="flex justify-end"><x-button type="button" size="sm" @click="$dispatch('open-modal', 'add-vendor')">+ {{ __('Add vendor') }}</x-button></div>
            @endcan
            <div class="grid gap-3 md:grid-cols-2">
                @forelse ($vendors as $v)
                    <div class="rounded-xl border border-gray-200 bg-white p-4">
                        <div class="flex items-center justify-between gap-2">
                            <p class="font-medium text-gray-800"><a href="{{ route('usd-lots.vendor', $v->id) }}" class="hover:text-primary hover:underline">{{ $v->name }}</a>
                                @can('marketing.create')<button type="button" @click="$dispatch('open-modal', 'edit-vendor-{{ $v->id }}')" class="ml-1 text-xs font-normal text-primary hover:underline">{{ __('Edit') }}</button>@endcan</p>
                            @if ($v->due > 0)
                                <x-badge :color="$v->next_due && $v->next_due <= today()->toDateString() ? 'red' : 'amber'">{{ __('Due :a', ['a' => $tk($v->due)]) }}</x-badge>
                            @elseif ($v->advance > 0)
                                <x-badge color="blue">{{ __('Advance :a', ['a' => $tk($v->advance)]) }}</x-badge>
                            @else
                                <x-badge color="green">{{ __('Paid up') }}</x-badge>
                            @endif
                        </div>
                        <p class="mt-1 text-xs text-gray-500">@if ($v->opening){{ __('Opening :o', ['o' => ($v->opening < 0 ? '-' : '').$tk(abs($v->opening))]) }} · @endif{{ __('Bought :b · paid :p', ['b' => $tk($v->bought), 'p' => $tk($v->paid)]) }}@if ($v->next_due) · {{ __('due by :d', ['d' => date('d M', strtotime($v->next_due))]) }}@endif</p>
                        @if ($v->accounts->isNotEmpty())
                            <ul class="mt-2 space-y-0.5 text-xs text-gray-700">
                                @foreach ($v->accounts as $a)<li class="select-all">{{ \App\Http\Controllers\UsdLotController::accountLabel($a) }}@if ($a->routing_no) · {{ __('Routing :r', ['r' => $a->routing_no]) }}@endif @if ($a->swift_code) · SWIFT {{ $a->swift_code }}@endif</li>@endforeach
                            </ul>
                        @endif
                        <a href="{{ route('usd-lots.vendor', $v->id) }}" class="mt-2 inline-block text-xs font-medium text-primary hover:underline">{{ __('Full ledger') }}</a>
                    </div>
                @empty
                    <div class="rounded-xl border border-dashed border-gray-300 bg-white p-6 text-sm text-gray-500 md:col-span-2">{{ __('Add a dollar vendor to start.') }}</div>
                @endforelse
            </div>
        </section>

        {{-- Transactions: every purchase, payment and money paid back, newest first, with filters and pages. --}}
        <section x-show="tab === 'transactions'" x-cloak>
            <form method="GET" action="{{ route('usd-lots.index') }}#transactions" x-ref="tf" @select-change="setTimeout(() => $refs.tf.requestSubmit(), 0)" @date-change="setTimeout(() => $refs.tf.requestSubmit(), 0)" class="mb-3 flex flex-wrap items-center gap-2">
                <x-simple-select name="t_vendor" :options="['' => __('All vendors')] + $vendors->pluck('name', 'id')->all()" :value="(string) ($tf['vendor'] ?? '')" />
                <x-simple-select name="t_purpose" :options="['' => __('All purposes')] + $purposeLabel" :value="(string) ($tf['purpose'] ?? '')" />
                <x-simple-select name="t_type" :options="['' => __('All types')] + $typeLabel" :value="(string) ($tf['type'] ?? '')" />
                <x-date-input name="t_from" size="sm" :value="$tf['from']" :max="today()->toDateString()" :placeholder="__('From')" />
                <x-date-input name="t_to" size="sm" :value="$tf['to']" :max="today()->toDateString()" :placeholder="__('To')" />
                @if (array_filter($tf))
                    <a href="{{ route('usd-lots.index') }}#transactions" class="rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('Clear') }}</a>
                @endif
            </form>
            @if ($transactions->isEmpty())
                <div class="rounded-xl border border-dashed border-gray-300 bg-white p-10 text-center text-sm text-gray-500">{{ array_filter($tf) ? __('No transaction matches these filters.') : __('No transaction yet.') }}</div>
            @else
                <div class="divide-y divide-gray-100 rounded-xl border border-gray-200 bg-white">
                    @foreach ($transactions as $t)
                        @php
                            $to = $t->account_no ? \App\Http\Controllers\UsdLotController::accountLabel($t) : null;
                            $key = ($t->type === 'lot' ? 'lot' : 'payment').':'.$t->id;
                            $hist = $history[$key] ?? [];
                            $edits = collect($hist)->where('what', __('Edited'));
                            $lastEdit = $edits->last();
                            $title = $typeLabel[$t->type].' · '.$t->vendor.' · '.date('d M Y', strtotime($t->on_date));
                        @endphp
                        <div class="flex flex-wrap items-start justify-between gap-2 px-4 py-3 text-sm">
                            <div class="min-w-0">
                                <p class="font-medium text-gray-900">{{ $typeLabel[$t->type] }} <span class="font-normal text-gray-500">· {{ $t->vendor }} · {{ date('d M Y', strtotime($t->on_date)) }}</span></p>
                                <p class="text-xs text-gray-500">
                                    @if ($t->type === 'lot'){{ $usd($t->usd) }} @ {{ number_format((float) $t->rate, 2) }} · @if ($t->purpose_id){{ $purposeLabel[$t->purpose_id] ?? '-' }}@else<span class="font-medium text-red-700">{{ __('Purpose not set') }}</span>@endif @endif
                                    @if ($t->method){{ $t->type === 'received' ? __('into :m', ['m' => $t->method]) : __('from :m', ['m' => $t->method]) }}@endif
                                    @if ($to) · {{ $t->type === 'received' ? __('from :a', ['a' => $to]) : __('to :a', ['a' => $to]) }}@endif
                                    @if ($t->ref) · {{ $t->ref }}@endif
                                    @if ($t->note) · {{ $t->note }}@endif
                                </p>
                                {{-- Who entered it, who changed it last, and the whole history one tap away (owner 2026-12-02). --}}
                                <p class="mt-0.5 text-xs text-gray-400">
                                    {{ __('Added by :n', ['n' => $people[$t->created_by] ?? '-']) }}
                                    @if ($lastEdit) · <span class="font-medium text-amber-700">{{ __('Last edited by :n, :t', ['n' => $lastEdit['by'], 't' => $lastEdit['at']]) }}</span>@endif
                                    @if ($hist) · <button type="button" @click="$dispatch('tx-history', { title: @js($title), rows: @js($hist) }); $dispatch('open-modal', 'tx-history')" class="font-medium text-primary hover:underline">{{ $edits->count() ? __('Edit history (:n)', ['n' => $edits->count()]) : __('History') }}</button>@endif
                                </p>
                            </div>
                            <div class="flex shrink-0 items-center gap-3">
                                <span @class(['font-semibold tabular-nums', 'text-green-700' => $t->type === 'received', 'text-gray-900' => $t->type !== 'received'])>{{ $t->type === 'received' ? '+' : '' }}{{ $tk($t->amount) }}</span>
                                @can('marketing.create')
                                    <button type="button" @click="$dispatch('open-modal', @js('edit-tx-'.$key))" class="text-xs font-medium text-primary hover:underline">{{ __('Edit') }}</button>
                                    @if ($t->type === 'lot')
                                        @if ((float) ($adUsed[$t->id] ?? 0) <= 0)<form method="POST" action="{{ route('usd-lots.destroy', $t->id) }}" id="tlot-del-{{ $t->id }}">@csrf @method('DELETE')<button type="button" @click="$dispatch('open-confirm', { id: 'tx-delete', form: 'tlot-del-{{ $t->id }}', label: @js($usd($t->usd).' · '.$t->vendor) })" class="text-xs text-red-600 hover:underline">{{ __('Delete') }}</button></form>@endif
                                    @else
                                        <form method="POST" action="{{ route('usd-lots.payments.destroy', $t->id) }}" id="pay-del-{{ $t->id }}">@csrf @method('DELETE')<button type="button" @click="$dispatch('open-confirm', { id: 'tx-delete', form: 'pay-del-{{ $t->id }}', label: @js($tk($t->amount).' · '.$t->vendor) })" class="text-xs text-red-600 hover:underline">{{ __('Delete') }}</button></form>
                                    @endif
                                @endcan
                            </div>
                        </div>
                    @endforeach
                </div>
                <div class="mt-4">{{ $transactions->links() }}</div>
            @endif
        </section>

        {{-- Purposes: what dollars are bought for. Type, then the names under it; each can be renamed or put out of use. --}}
        <section x-show="tab === 'purposes'" x-cloak class="space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="text-sm text-gray-500">{{ __('What we buy dollars for. Only "Ad account" dollars pay for ads; every other purpose is spent the day it is bought.') }}</p>
                @can('marketing.create')<x-button type="button" size="sm" @click="$dispatch('open-modal', 'add-purpose')">+ {{ __('Add purpose') }}</x-button>@endcan
            </div>
            @foreach ($purposes->groupBy('type') as $type => $list)
                <div class="rounded-xl border border-gray-200 bg-white">
                    <p class="border-b border-gray-100 px-4 py-2 text-sm font-semibold text-gray-900">{{ $type }} <span class="font-normal text-gray-400">· {{ $list->count() }}</span></p>
                    <div class="divide-y divide-gray-100">
                        @foreach ($list as $p)
                            <div class="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5 text-sm">
                                <div class="min-w-0">
                                    <p @class(['font-medium', 'text-gray-900' => $p->is_active, 'text-gray-400 line-through' => ! $p->is_active])>{{ $purposeName($p) }}@if (! $p->is_active) <span class="text-xs font-normal no-underline">{{ __('not in use') }}</span>@endif</p>
                                    <p class="text-xs tabular-nums text-gray-500">
                                        @if ($p->sum)
                                            {{ __('Bought :u', ['u' => $usd($p->sum->usd)]) }} · {{ $tk($p->sum->bdt) }}
                                            @if ($type === $adType) · {{ __('used :s', ['s' => $usd($p->sum->usd - $p->sum->usd_left)]) }} · <span class="font-medium text-primary">{{ __('left :l', ['l' => $usd($p->sum->usd_left)]) }}</span>@endif
                                            · {{ __('this month :m', ['m' => $usd($p->sum->usd_month)]) }}
                                        @else
                                            {{ __('No dollars bought for this yet') }}
                                        @endif
                                    </p>
                                </div>
                                @can('marketing.create')<button type="button" @click="$dispatch('open-modal', 'edit-purpose-{{ $p->id }}')" class="text-xs font-medium text-primary hover:underline">{{ __('Edit') }}</button>@endcan
                            </div>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </section>

        {{-- Deleted: what was deleted waits here, out of every sum. Put back, or (the owner) delete for good, one or all. --}}
        <section x-show="tab === 'deleted'" x-cloak>
            @if ($trash->isEmpty())
                <div class="rounded-xl border border-dashed border-gray-300 bg-white p-10 text-center text-sm text-gray-500">{{ __('Nothing deleted.') }}</div>
            @else
                <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                    <p class="text-sm text-gray-500">{{ __('Deleted entries are not counted anywhere. They stay here until the owner deletes them for good.') }}</p>
                    @if (auth()->user()->isOwner())
                        <form method="POST" action="{{ route('usd-lots.trash.purge') }}" id="purge-all">@csrf @method('DELETE')</form>
                        <button type="button" @click="$dispatch('open-confirm', { id: 'tx-purge', form: 'purge-all', label: @js(trans_choice(':n deleted entry|All :n deleted entries', $trash->count(), ['n' => $trash->count()])) })" class="h-8 rounded-lg border border-red-300 px-3 text-sm font-medium text-red-700 hover:bg-red-50">{{ __('Delete all for good') }}</button>
                    @endif
                </div>
                <div class="divide-y divide-gray-100 rounded-xl border border-gray-200 bg-white">
                    @foreach ($trash as $d)
                        @php
                            $r = json_decode($d->data, true);
                            $kind = $d->kind === 'lot' ? 'lot' : ((float) $r['amount_bdt'] < 0 ? 'received' : 'paid');
                            $amount = $d->kind === 'lot' ? (float) $r['bdt_total'] : abs((float) $r['amount_bdt']);
                        @endphp
                        <div class="flex flex-wrap items-start justify-between gap-2 px-4 py-3 text-sm">
                            <div class="min-w-0">
                                <p class="font-medium text-gray-500 line-through">{{ $typeLabel[$kind] }} · {{ $d->vendor }} · {{ date('d M Y', strtotime($d->kind === 'lot' ? $r['purchased_on'] : $r['paid_on'])) }}</p>
                                <p class="text-xs text-gray-500">@if ($d->kind === 'lot'){{ $usd($r['usd']) }} @ {{ number_format((float) $r['rate'], 2) }} · @endif{{ $tk($amount) }}@if ($r['note'] ?? null) · {{ $r['note'] }}@endif</p>
                                <p class="mt-0.5 text-xs font-medium text-red-700">{{ __('Deleted by :n, :t', ['n' => $d->by ?? '-', 't' => \Illuminate\Support\Carbon::parse($d->deleted_at)->format('d M Y, g:i A')]) }}</p>
                            </div>
                            <div class="flex shrink-0 items-center gap-3">
                                @can('marketing.create')
                                    <form method="POST" action="{{ route('usd-lots.trash.restore', $d->id) }}">@csrf<button class="text-xs font-medium text-primary hover:underline">{{ __('Put back') }}</button></form>
                                @endcan
                                @if (auth()->user()->isOwner())
                                    <form method="POST" action="{{ route('usd-lots.trash.purge', $d->id) }}" id="purge-{{ $d->id }}">@csrf @method('DELETE')</form>
                                    <button type="button" @click="$dispatch('open-confirm', { id: 'tx-purge', form: 'purge-{{ $d->id }}', label: @js($typeLabel[$kind].' · '.$tk($amount)) })" class="text-xs text-red-600 hover:underline">{{ __('Delete for good') }}</button>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </section>

        {{-- Log: everything done on this page, newest first: who, when, what. Never changed, never deleted. --}}
        <section x-show="tab === 'log'" x-cloak>
            @if ($log->isEmpty())
                <div class="rounded-xl border border-dashed border-gray-300 bg-white p-10 text-center text-sm text-gray-500">{{ __('Nothing logged yet.') }}</div>
            @else
                <div class="divide-y divide-gray-100 rounded-xl border border-gray-200 bg-white">
                    @foreach ($log as $l)
                        @php
                            $line = \App\Http\Controllers\UsdLotController::logLine($l);
                            $thing = ['usd_lot' => __('dollar purchase'), 'vendor_payment' => __('payment'), 'ad_vendor' => __('vendor'), 'dollar_purpose' => __('purpose')][$l->subject_type] ?? $l->subject_type;
                            $d = $l->after ?: $l->before ?: [];
                            $sum = collect([isset($d['usd']) ? $usd($d['usd']).(isset($d['rate']) ? ' @ '.number_format((float) $d['rate'], 2) : '') : null,
                                isset($d['amount_bdt']) ? $tk(abs((float) $d['amount_bdt'])) : null, $d['name'] ?? null])->filter()->join(' · ');
                        @endphp
                        <div class="px-4 py-3 text-sm">
                            <p class="text-gray-900"><b>{{ $line['by'] }}</b> · {{ $line['what'] }} {{ $thing }} #{{ $l->subject_id }}@if ($sum && ! $line['changes']) <span class="text-gray-500">· {{ $sum }}</span>@endif</p>
                            @foreach ($line['changes'] as $c)<p class="text-xs text-gray-700">{{ $c['field'] }}: <span class="text-gray-500 line-through">{{ $c['from'] }}</span> → <b>{{ $c['to'] }}</b></p>@endforeach
                            @if ($line['reason'])<p class="text-xs text-gray-600">{{ __('Reason') }}: {{ $line['reason'] }}</p>@endif
                            <p class="text-xs text-gray-400">{{ $line['at'] }}</p>
                        </div>
                    @endforeach
                </div>
                <div class="mt-4">{{ $log->links() }}</div>
            @endif
        </section>
    </div>

    {{-- History of one transaction: every change, who made it and when. Filled when "Edit history" is tapped. --}}
    <x-modal id="tx-history" :title="__('History')" width="max-w-md">
        <div x-data="{ title: '', rows: [] }" @tx-history.window="title = $event.detail.title; rows = $event.detail.rows">
            <p class="mb-2 text-sm font-medium text-gray-900" x-text="title"></p>
            <template x-for="(r, i) in rows" :key="i">
                <div class="border-t border-gray-100 py-2 text-sm">
                    <p class="text-gray-900"><b x-text="r.by"></b> · <span x-text="r.what"></span></p>
                    <template x-for="(c, j) in r.changes" :key="j">
                        <p class="text-xs text-gray-700"><span x-text="c.field"></span>: <span class="text-gray-500 line-through" x-text="c.from"></span> → <b x-text="c.to"></b></p>
                    </template>
                    <p class="text-xs text-gray-600" x-show="r.reason">{{ __('Reason') }}: <span x-text="r.reason"></span></p>
                    <p class="text-xs text-gray-400" x-text="r.at"></p>
                </div>
            </template>
        </div>
    </x-modal>

    {{-- Edit one transaction: the same boxes filled in, and a reason that is kept in its history. One popup per row on the page. --}}
    @can('marketing.create')
        @foreach ($transactions as $t)
            @php $key = ($t->type === 'lot' ? 'lot' : 'payment').':'.$t->id; $mine = old('_edit') === $key; @endphp
            <x-modal :id="'edit-tx-'.$key" :title="__('Edit: :t', ['t' => $typeLabel[$t->type].' · '.$t->vendor])" width="max-w-md" :show="$errors->any() && $mine">
                @if ($t->type === 'lot')
                    <form method="POST" action="{{ route('usd-lots.update', $t->id) }}" class="space-y-2">
                        @if ($errors->any() && $mine)<div class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700"><p class="font-semibold">{{ __('Not saved. Please fix:') }}</p><ul class="mt-0.5 list-disc pl-4">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif

                        @csrf @method('PUT')
                        <input type="hidden" name="_edit" value="{{ $key }}">
                        <x-simple-select name="purpose_id" :options="$purposeLabel" :value="(string) ($mine ? old('purpose_id') : $t->purpose_id)" :placeholder="__('Purpose: what the dollars are for')" full-width class="w-full" />
                        @error('purpose_id')@if ($mine)<p class="text-xs text-red-600">{{ $message }}</p>@endif @enderror
                        <x-date-input name="purchased_on" :value="$mine ? old('purchased_on') : $t->on_date" :max="today()->toDateString()" :clearable="false" full-width />
                        <div class="grid grid-cols-2 gap-2">
                            <input type="number" name="usd" step="0.01" min="1" required value="{{ $mine ? old('usd') : (float) $t->usd }}" placeholder="{{ __('USD') }}" class="{{ $input }}">
                            <input type="number" name="rate" step="0.01" min="50" required value="{{ $mine ? old('rate') : (float) $t->rate }}" placeholder="{{ __('Rate (৳ per $)') }}" class="{{ $input }}">
                        </div>
                        @error('usd')@if ($mine)<p class="text-xs text-red-600">{{ $message }}</p>@endif @enderror
                        <x-date-input name="due_date" :value="$mine ? old('due_date') : $t->due_date" :placeholder="__('Pay the rest by (optional)')" full-width />
                        <input name="note" maxlength="255" value="{{ $mine ? old('note') : $t->note }}" placeholder="{{ __('Note (optional)') }}" class="{{ $input }}">
                        <input name="reason" required minlength="3" maxlength="255" value="{{ $mine ? old('reason') : '' }}" placeholder="{{ __('Why are you changing it? (required)') }}" class="{{ $input }} border-amber-400">
                        @error('reason')@if ($mine)<p class="text-xs text-red-600">{{ $message }}</p>@endif @enderror
                        <x-button class="w-full">{{ __('Save changes') }}</x-button>
                    </form>
                @else
                    <form method="POST" action="{{ route('usd-lots.payments.update', $t->id) }}" class="space-y-2">
                        @if ($errors->any() && $mine)<div class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700"><p class="font-semibold">{{ __('Not saved. Please fix:') }}</p><ul class="mt-0.5 list-disc pl-4">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif

                        @csrf @method('PUT')
                        <input type="hidden" name="_edit" value="{{ $key }}">
                        <input type="number" name="amount_bdt" step="0.01" min="1" required value="{{ $mine ? old('amount_bdt') : (float) $t->amount }}" placeholder="{{ __('Amount (৳)') }}" class="{{ $input }}">
                        <x-date-input name="paid_on" :value="$mine ? old('paid_on') : $t->on_date" :max="today()->toDateString()" :clearable="false" full-width />
                        <x-simple-select name="payment_method_id" :options="$methods" :value="$mine ? old('payment_method_id') : $t->method_id" :placeholder="$t->type === 'received' ? __('Received in (our account)') : __('Paid from (our account)')" full-width class="w-full" />
                        @if (! empty($byVendor[$t->vendor_id]))
                            <x-simple-select name="vendor_account_id" :options="['' => __('No account')] + $byVendor[$t->vendor_id]" :value="(string) ($mine ? old('vendor_account_id') : $t->account_id)" :placeholder="__('Which of their accounts')" full-width class="w-full" />
                        @endif
                        <input name="transaction_ref" maxlength="100" value="{{ $mine ? old('transaction_ref') : $t->ref }}" placeholder="{{ __('Transaction ID') }}" class="{{ $input }}">
                        <input name="note" maxlength="255" value="{{ $mine ? old('note') : $t->note }}" placeholder="{{ __('Note (optional)') }}" class="{{ $input }}">
                        <input name="reason" required minlength="3" maxlength="255" value="{{ $mine ? old('reason') : '' }}" placeholder="{{ __('Why are you changing it? (required)') }}" class="{{ $input }} border-amber-400">
                        @error('reason')@if ($mine)<p class="text-xs text-red-600">{{ $message }}</p>@endif @enderror
                        <x-button class="w-full">{{ __('Save changes') }}</x-button>
                    </form>
                @endif
            </x-modal>
        @endforeach
    @endcan

    @can('marketing.create')
    @php

        $txType = in_array(old('_tx'), ['lot', 'paid', 'received'], true) ? old('_tx') : 'lot';
        // A refused purchase comes back with everything that was typed and the reason it was refused.
        $lotOld = old('_tx') === 'lot';
    @endphp
    <x-modal id="add-transaction" :title="__('Add transaction')" width="max-w-xl" :show="$errors->any() && old('_tx')">
        <div x-data="{ type: @js($txType) }" class="space-y-3">
            {{-- Every reason a save was refused, in words (owner 2026-12-03: an entry must never fail silently). --}}
            @if ($errors->any() && old('_tx'))<div class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700"><p class="font-semibold">{{ __('Not saved. Please fix:') }}</p><ul class="mt-0.5 list-disc pl-4">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif
            <p class="text-xs font-medium text-gray-600">{{ __('What happened?') }}</p>
            <div class="grid grid-cols-3 gap-1.5">
                @foreach (['lot' => __('Buy USD'), 'paid' => __('Pay BDT'), 'received' => __('BDT back')] as $k => $label)
                    <button type="button" @click="type = @js($k)" class="whitespace-nowrap rounded-lg border px-1 py-2.5 text-[13px] font-medium sm:px-3 sm:text-sm" :class="type === @js($k) ? 'border-primary bg-primary text-white' : 'border-gray-300 text-gray-700 hover:bg-gray-50'">{{ $label }}</button>
                @endforeach
            </div>
            <p class="text-xs text-gray-500" x-show="type === 'lot'">{{ __('We bought dollars (USD) from a vendor.') }}</p>
            <p class="text-xs text-gray-500" x-show="type === 'paid'" x-cloak>{{ __('We paid taka (BDT) to a vendor.') }}</p>
            <p class="text-xs text-gray-500" x-show="type === 'received'" x-cloak>{{ __('The vendor gave our taka (BDT) back, for example an advance we did not use.') }}</p>

            <div x-show="type === 'lot'">
                    <form method="POST" action="{{ route('usd-lots.store') }}" class="space-y-2" x-data="{ usd: @js((string) ($lotOld ? old('usd', '') : '')), rate: @js((string) ($lotOld ? old('rate', '') : '')), paid: @js((string) ($lotOld ? old('paid_bdt', '') : '')), ptype: @js((string) (old('_tx') === 'lot' ? $oldPurposeType : '')), vendorId: @js((string) (old('_tx') === 'lot' ? old('vendor_id', '') : '')), advances: {{ \Illuminate\Support\Js::from($vendors->mapWithKeys(fn ($v) => [(string) $v->id => round((float) $v->advance, 2)])) }},
                        get total() { return Math.round((+this.usd || 0) * (+this.rate || 0) * 100) / 100 }, get adv() { return this.advances[this.vendorId] || 0 },
                        get owed() { return Math.max(0, Math.round((this.total - (+this.paid || 0) - this.adv) * 100) / 100) } }">
                        <input type="hidden" name="_tx" value="lot">
                        @csrf
                        <div @select-change.stop="vendorId = String($event.detail ?? '')"><x-simple-select name="vendor_id" :options="$vendorOptions" :value="old('_tx') === 'lot' ? old('vendor_id') : null" :placeholder="__('Choose the vendor')" full-width class="w-full" /></div>
                        {{-- Purpose (owner 2026-12-03): the type first, then the names under that type. --}}
                        <div class="grid gap-2 sm:grid-cols-2">
                            <div @select-change.stop="ptype = String($event.detail ?? '')"><x-simple-select :options="$purposeByType->keys()->mapWithKeys(fn ($t) => [$t => $t])->all()" :value="old('_tx') === 'lot' ? $oldPurposeType : null" :placeholder="__('Purpose type')" full-width class="w-full" /></div>
                            @foreach ($purposeByType as $type => $opts)
                                <template x-if="ptype === @js((string) $type)">
                                    <div @select-change.stop><x-simple-select name="purpose_id" :options="$opts" :value="old('_tx') === 'lot' && $oldPurposeType === $type ? old('purpose_id') : (count($opts) === 1 ? array_key_first($opts) : null)" :placeholder="__('Choose: :t', ['t' => $type])" full-width class="w-full" /></div>
                                </template>
                            @endforeach
                            <p x-show="! ptype" class="flex items-center text-xs text-gray-500">{{ __('Choose the type first.') }}</p>
                        </div>
                        <p x-show="adv > 0" x-cloak class="rounded-lg bg-blue-50 px-3 py-2 text-xs text-blue-800">{{ __('This vendor holds our advance') }} ৳<span x-text="adv.toLocaleString()"></span>{{ __(': it pays for these dollars first.') }}</p>
                        <x-date-input name="purchased_on" :value="old('purchased_on', today()->toDateString())" :max="today()->toDateString()" :clearable="false" full-width />
                        <div class="grid grid-cols-2 gap-2">
                            <input type="number" name="usd" x-model="usd" step="0.01" min="1" required placeholder="{{ __('USD') }}" class="{{ $input }}">
                            <input type="number" name="rate" x-model="rate" step="0.01" min="50" required placeholder="{{ __('Rate (৳ per $)') }}" class="{{ $input }}">
                        </div>
                        <p class="text-xs text-gray-500" x-show="usd && rate">{{ __('Total') }}: ৳<span x-text="total.toLocaleString()"></span>
                            <span x-show="owed > 0"> · {{ __('left to pay') }} ৳<span x-text="owed.toLocaleString()"></span></span>
                            <span x-show="total > 0 && owed === 0" class="text-green-700"> · {{ __('fully paid') }}</span></p>
                        <input type="number" name="paid_bdt" x-model="paid" step="0.01" min="0" placeholder="{{ __('Paid now (৳)') }}" class="{{ $input }}">
                        <div x-show="paid > 0" class="space-y-2">
                            <x-simple-select name="payment_method_id" :options="$methods" :value="$defaultMethod" :placeholder="__('Paid from (our account)')" full-width class="w-full" />
                            {{-- Paid to which of the picked vendor's accounts (owner 2026-12-02). --}}
                            @foreach ($byVendor as $vid => $opts)
                                <template x-if="vendorId === @js((string) $vid) && paid > 0">
                                    <div><x-simple-select name="vendor_account_id" :options="$opts" :value="$defaultAccount[$vid] ?? null" :placeholder="__('Paid to which of their accounts')" full-width class="w-full" /></div>
                                </template>
                            @endforeach
                            <input name="transaction_ref" maxlength="100" placeholder="{{ __('Transaction ID') }}" class="{{ $input }}">
                        </div>
                        <div x-show="!(usd && rate) || owed > 0">
                            <p class="mb-1 text-xs text-gray-600">{{ __('Not fully paid? A date to pay the rest by, for a reminder (optional):') }}</p>
                            <x-date-input name="due_date" :value="$lotOld ? old('due_date') : null" :min="today()->toDateString()" :placeholder="__('Pay the rest by (optional)')" full-width />
                        </div>
                        <input name="note" maxlength="255" value="{{ $lotOld ? old('note') : '' }}" placeholder="{{ __('Note (optional)') }}" class="{{ $input }}">
                        <x-button class="w-full">{{ __('Save purchase') }}</x-button>
                    </form>
            </div>

            <div x-show="type !== 'lot'" x-cloak>
                <form method="POST" action="{{ route('usd-lots.payments.store') }}" class="space-y-2" x-data="{ vendorId: @js((string) (old('_tx') !== 'lot' ? old('vendor_id', '') : '')), has: {{ \Illuminate\Support\Js::from($byVendor->keys()->map(fn ($k) => (string) $k)->values()) }} }">
                    @csrf
                    <input type="hidden" name="_tx" :value="type">
                    <input type="hidden" name="direction" :value="type === 'received' ? 'in' : 'out'">
                    <div @select-change.stop="vendorId = String($event.detail ?? '')">
                        <x-simple-select name="vendor_id" :options="$vendorOptions" :value="old('_tx') !== 'lot' ? old('vendor_id') : null" :placeholder="__('Choose the vendor')" full-width class="w-full" />
                    </div>
                    @foreach ($byVendor as $vid => $opts)
                        <template x-if="vendorId === @js((string) $vid)">
                            <div><x-simple-select name="vendor_account_id" :options="$opts" :value="(string) old('vendor_id') === (string) $vid && old('vendor_account_id') ? old('vendor_account_id') : ($defaultAccount[$vid] ?? null)" :placeholder="__('Which of their accounts')" full-width class="w-full" /></div>
                        </template>
                    @endforeach
                    <p x-show="vendorId && ! has.includes(vendorId)" x-cloak class="text-xs text-gray-500">{{ __('This vendor has no account saved. Add one on the Vendors tab (Edit).') }}</p>
                    <input type="number" name="amount_bdt" step="0.01" min="1" required value="{{ old('amount_bdt') }}" placeholder="{{ __('Amount (৳)') }}" class="{{ $input }}">
                    <x-date-input name="paid_on" :value="old('paid_on', today()->toDateString())" :max="today()->toDateString()" :clearable="false" full-width />
                    <template x-if="type === 'paid'"><div><x-simple-select name="payment_method_id" :options="$methods" :value="old('payment_method_id', $defaultMethod)" :placeholder="__('Paid from (our account)')" full-width class="w-full" /></div></template>
                    <template x-if="type === 'received'"><div><x-simple-select name="payment_method_id" :options="$methods" :value="old('payment_method_id', $defaultMethod)" :placeholder="__('Received in (our account)')" full-width class="w-full" /></div></template>
                    <input name="transaction_ref" maxlength="100" value="{{ old('transaction_ref') }}" placeholder="{{ __('Transaction ID') }}" class="{{ $input }}">
                    <input name="note" maxlength="255" value="{{ old('note') }}" placeholder="{{ __('Note (optional)') }}" class="{{ $input }}">
                    <x-button class="w-full"><span x-text="type === 'received' ? @js(__('Save money received')) : @js(__('Save payment'))"></span></x-button>
                </form>
            </div>
        </div>
    </x-modal>
    @endcan

    @can('marketing.create')
    {{-- Add purpose: the type (a new type is the owner's to add), then the name; an ad account also says Meta or Google. --}}
    @php $pOld = old('_purpose') === 'new'; @endphp
    <x-modal id="add-purpose" :title="__('Add a purpose')" width="max-w-md" :show="$errors->any() && $pOld">
        <form method="POST" action="{{ route('usd-lots.purposes.store') }}" class="space-y-2" x-data="{ type: @js((string) ($pOld ? old('type') : '')), fresh: false }">
            @csrf
            <input type="hidden" name="_purpose" value="new">
            @if ($errors->any() && $pOld)<div class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700"><p class="font-semibold">{{ __('Not saved. Please fix:') }}</p><ul class="mt-0.5 list-disc pl-4">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif
            <input type="hidden" name="type" :value="type">
            <div x-show="! fresh" @select-change.stop="type = String($event.detail ?? '')"><x-simple-select :options="$purposeTypes->mapWithKeys(fn ($t) => [$t => $t])->all()" :value="$pOld ? old('type') : null" :placeholder="__('Type')" full-width class="w-full" /></div>
            @if (auth()->user()->isOwner())
                <input x-show="fresh" x-cloak x-model="type" maxlength="40" placeholder="{{ __('New type, like Hosting') }}" class="{{ $input }}">
                <button type="button" @click="fresh = ! fresh; type = ''" class="text-xs font-medium text-primary hover:underline" x-text="fresh ? @js(__('Choose from the list')) : @js(__('+ New type'))"></button>
            @endif
            @error('type')<p class="text-xs text-red-600">{{ $message }}</p>@enderror
            <input name="name" required maxlength="120" value="{{ $pOld ? old('name') : '' }}" placeholder="{{ __('Name, like IQS 6 or Canva subscription') }}" class="{{ $input }}">
            @error('name')@if ($pOld)<p class="text-xs text-red-600">{{ $message }}</p>@endif @enderror
            <template x-if="type === @js($adType)">
                <div><x-simple-select name="platform" :options="$platformName" :value="$pOld ? old('platform') : 'meta'" :placeholder="__('Meta or Google')" full-width class="w-full" /></div>
            </template>
            @error('platform')<p class="text-xs text-red-600">{{ $message }}</p>@enderror
            <x-button class="w-full">{{ __('Add purpose') }}</x-button>
        </form>
    </x-modal>
    @foreach ($purposes as $p)
        @php $pMine = old('_purpose') === (string) $p->id; @endphp
        <x-modal :id="'edit-purpose-'.$p->id" :title="__('Edit: :t', ['t' => $p->type])" width="max-w-md" :show="$errors->any() && $pMine">
            <form method="POST" action="{{ route('usd-lots.purposes.update', $p->id) }}" class="space-y-2">
                @csrf @method('PUT')
                <input type="hidden" name="_purpose" value="{{ $p->id }}">
                @if ($errors->any() && $pMine)<div class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700"><p class="font-semibold">{{ __('Not saved. Please fix:') }}</p><ul class="mt-0.5 list-disc pl-4">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif
                <input name="name" required maxlength="120" value="{{ $pMine ? old('name') : $p->name }}" placeholder="{{ __('Name') }}" class="{{ $input }}">
                @error('name')@if ($pMine)<p class="text-xs text-red-600">{{ $message }}</p>@endif @enderror
                <label class="flex items-center gap-2 text-sm text-gray-700"><input type="checkbox" name="is_active" value="1" @checked($p->is_active) class="rounded border-gray-300 text-primary"> {{ __('In use (shows when adding a transaction)') }}</label>
                <p class="text-xs text-gray-500">{{ __('Old purchases keep this purpose and show its new name.') }}</p>
                <x-button class="w-full">{{ __('Save') }}</x-button>
            </form>
        </x-modal>
    @endforeach

    {{-- Add vendor: a popup (owner 2026-12-02). Reopens with its errors after a refused save. --}}
    <x-modal id="add-vendor" :title="__('Add a vendor')" width="max-w-md" :show="$errors->any() && old('_vendor') === 'new'">
        <form method="POST" action="{{ route('usd-lots.vendors.store') }}" class="space-y-2">
            @csrf
            <input type="hidden" name="_vendor" value="new">
            @if ($errors->any() && old('_vendor') === 'new')<div class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700"><p class="font-semibold">{{ __('Not saved. Please fix:') }}</p><ul class="mt-0.5 list-disc pl-4">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif
            <input name="name" required maxlength="120" value="{{ old('_vendor') === 'new' ? old('name') : '' }}" placeholder="{{ __('Vendor name') }}" class="{{ $input }}">
            @if ($vendorPhone)<input name="phone" inputmode="tel" placeholder="{{ __('Phone (optional)') }}" class="{{ $input }}">@endif
                    <div x-data="{ side: @js('due') }" class="space-y-1.5">
                        <p class="text-xs font-medium text-gray-600">{{ __('Old balance before using the app (optional)') }}</p>
                        <input type="hidden" name="opening_side" :value="side">
                        <div class="flex gap-1.5">
                            <button type="button" @click="side = 'due'" class="flex-1 rounded-full border px-2 py-1 text-xs" :class="side === 'due' ? 'border-primary bg-primary text-white' : 'border-gray-300 text-gray-600'">{{ __('They will get (taka)') }}</button>
                            <button type="button" @click="side = 'advance'" class="flex-1 rounded-full border px-2 py-1 text-xs" :class="side === 'advance' ? 'border-primary bg-primary text-white' : 'border-gray-300 text-gray-600'">{{ __('We will get (advance)') }}</button>
                        </div>
                        <div class="grid grid-cols-2 gap-1.5">
                            <input type="number" name="opening_amount" min="0" step="0.01" value="" placeholder="{{ __('Amount (৳)') }}" class="w-full {{ $input }}">
                            <x-date-input name="opening_on" :value="null" :max="today()->toDateString()" :placeholder="__('Balance date')" full-width />
                        </div>
                    </div>
            @include('marketing._vendor-accounts', ['list' => []])
            <x-button class="w-full">{{ __('Add vendor') }}</x-button>
        </form>
    </x-modal>
    {{-- Edit vendor: the same popup, one per vendor. --}}
    @foreach ($vendors as $v)
        <x-modal :id="'edit-vendor-'.$v->id" :title="__('Edit :n', ['n' => $v->name])" width="max-w-md" :show="$editOpen === $v->id">
            <form method="POST" action="{{ route('usd-lots.vendors.update', $v->id) }}" class="space-y-2">
                @csrf @method('PUT')
                <input type="hidden" name="_vendor" value="{{ $v->id }}">
                @if ($errors->any() && $editOpen === $v->id)<div class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700"><p class="font-semibold">{{ __('Not saved. Please fix:') }}</p><ul class="mt-0.5 list-disc pl-4">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif
                <input name="name" value="{{ $v->name }}" maxlength="120" required placeholder="{{ __('Vendor name') }}" class="{{ $input }}">
                @if ($vendorPhone)<input name="phone" value="{{ $v->phone }}" inputmode="tel" placeholder="{{ __('Phone (optional)') }}" class="{{ $input }}">@endif
                    <div x-data="{ side: @js($v->opening < 0 ? 'advance' : 'due') }" class="space-y-1.5">
                        <p class="text-xs font-medium text-gray-600">{{ __('Old balance before using the app (optional)') }}</p>
                        <input type="hidden" name="opening_side" :value="side">
                        <div class="flex gap-1.5">
                            <button type="button" @click="side = 'due'" class="flex-1 rounded-full border px-2 py-1 text-xs" :class="side === 'due' ? 'border-primary bg-primary text-white' : 'border-gray-300 text-gray-600'">{{ __('They will get (taka)') }}</button>
                            <button type="button" @click="side = 'advance'" class="flex-1 rounded-full border px-2 py-1 text-xs" :class="side === 'advance' ? 'border-primary bg-primary text-white' : 'border-gray-300 text-gray-600'">{{ __('We will get (advance)') }}</button>
                        </div>
                        <div class="grid grid-cols-2 gap-1.5">
                            <input type="number" name="opening_amount" min="0" step="0.01" value="{{ abs($v->opening) ?: '' }}" placeholder="{{ __('Amount (৳)') }}" class="w-full {{ $input }}">
                            <x-date-input name="opening_on" :value="$v->opening_on" :max="today()->toDateString()" :placeholder="__('Balance date')" full-width />
                        </div>
                    </div>
                @include('marketing._vendor-accounts', ['list' => $v->accounts])
                <x-button class="w-full">{{ __('Save') }}</x-button>
            </form>
        </x-modal>
    @endforeach
    @endcan
    <x-confirm-modal id="tx-delete" :verb="__('Delete')" :message="__('It moves to the Deleted tab and is no longer counted. It can be put back from there.')" />
    <x-confirm-modal id="tx-purge" :verb="__('Delete for good')" :message="__('This cannot be undone. The log still says what it was.')" />
</x-layouts.app>
