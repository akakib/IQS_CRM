{{-- The packer's simple page (PackagingController::isSimple): two tabs, To pack and Packed. In To pack each order has
     one big button, the next thing to do: Print label, then Done (everything in the box and the label on it, one yes).
     Changed after packing: the row is red, Repack. Packed: their own, today first, any day by date. --}}
@php
    // Under each name (owner 2026-11-30): the weight and how many, always, also when the name says the weight (a long name is cut).
    $pack = function ($i) {
        // A custom size: the amount that was asked for, to be measured out (the name says it too).
        if ($i->custom_unit ?? null) {
            return \App\Support\Units::customLabel($i->custom_qty, $i->custom_unit).' ('.__('custom').')';
        }
        $s = \App\Support\Units::itemSize((object) ['unit' => $i->unit, 'variant' => (object) ['size_qty' => $i->size_qty, 'size_unit' => $i->size_unit]]);

        // No weight set on the product: its size name as typed ("1 pis", "Large"), if it has one.
        $s = $s ?: (filled($i->variant_name ?? null) && $i->variant_name !== 'Default' ? $i->variant_name : null);

        return trim(($s ? $s.' ' : '').\App\Support\Units::qty($i->qty, $i->unit));
    };
    // Beside the size (owner 2026-12-03): the price, so the packer can tell two sizes of one item apart. More than one
    // piece: the line and one piece.
    $taka = fn ($n) => '৳'.number_format((float) $n, fmod((float) $n, 1) == 0 ? 0 : 2);
    $price = function ($i) use ($taka) {
        $each = ! ($i->custom_unit ?? null) && ! \App\Support\Units::measured($i->unit) && (float) $i->qty > 1;

        return $taka($i->line_total).($each ? ' ('.__(':p each', ['p' => $taka($i->unit_price)]).')' : '');
    };
    $day = fn ($d) => route('packaging.index', ['show' => 'packed', 'from' => $d, 'to' => $d]);
    // Hold, reopened after a refused save with what was picked (never fails silently).
    $holdOld = $errors->any() && old('_hold_no') ? ['no' => old('_hold_no'), 'url' => old('_hold_url'), 'items' => json_decode((string) old('_hold_items'), true) ?: [],
        'reason' => old('reason_id'), 'picked' => array_map('intval', (array) old('variant_ids', [])), 'note' => old('note')] : null;
@endphp

<x-layouts.app :heading="__('Packaging')">
<div class="mx-auto max-w-2xl lg:max-w-none"><x-packaging-tabs active="packaging" /></div>
<div class="mx-auto max-w-2xl lg:max-w-none" x-data="{ pop: null, hold: @js($holdOld), missing: @js($missingReasons ?? []), godown: @js($godownReasons ?? []), damaged: @js($damagedReasons ?? []), picks(h) { const r = Number(h?.reason); return this.missing.includes(r) || this.godown.includes(r) || this.damaged.includes(r); },
        // Done = scan the label on the box first: only this order's label lets the yes through (the server checks it again).
        check(c) {
            const code = String(c || '').trim().toUpperCase(), ok = !!this.pop && code === this.pop.label;
            // An older label of this same order: the order was edited after that label was printed (owner 2026-11-30: the scan says so).
            const old = !ok && !!this.pop && code.startsWith(this.pop.no.toUpperCase() + '-');
            window.dispatchEvent(new CustomEvent('scan-result', { detail: ok
                ? { ok: true, message: this.pop.stale ? @js(__('Right label. This order was edited: check every item.')) : @js(__('Right label.')), close: true }
                : { ok: false, message: (old ? @js(__('Old label: this order was edited. Check the items and put on the new label')) : @js(__('Wrong label')) + ': ' + code + '. ' + @js(__('This box needs'))) + ' ' + (this.pop?.label || '') } }));
            if (ok) { this.pop.code = code; this.pop.scanned = true; }
        } }" @keydown.escape.window="pop = null; hold = null">

    {{-- Print the next batch of stickers (the oldest orders waiting): on To pack only. --}}
    @if ($nextBatch && $nextBatch['ids'] && $filter === 'all')
        {{-- Blue (owner 2026-11-28): a call to act, apart from the green Done. Printing happens on the print station
             (one page open all day on the printing phone, printers connected once). --}}
        <a href="{{ route('packaging.print-station') }}" class="mb-3 flex w-full items-center justify-between gap-3 rounded-2xl bg-blue-600 px-5 py-4 text-left text-white hover:bg-blue-700">
            <span class="text-lg font-semibold">{{ __('Print next batch') }}</span>
            <span class="text-sm">{{ __(':n orders', ['n' => count($nextBatch['ids'])]) }}</span>
        </a>
    @endif


    {{-- Search (owner 2026-11-29): type the order no, CN or name, or scan the label; the order's tab opens with it. --}}
    <form method="GET" action="{{ route('packaging.index') }}" x-ref="find" class="mb-3" x-data>
        <input type="hidden" name="q" x-ref="q" value="{{ $search }}">
        <x-scan-input quiet once :results="false" :placeholder="__('Find: order no, CN or name')" @scan="$refs.q.value = $event.detail; $refs.find.submit()" />
        @if ($search !== '')
            <p class="mt-2 flex items-center justify-between rounded-xl bg-blue-50 px-3 py-2 text-sm text-blue-900">
                <span>{{ __('Showing: :q', ['q' => $search]) }}</span>
                <a href="{{ route('packaging.index') }}" class="rounded-lg border border-blue-300 bg-white px-3 py-1 font-medium">{{ __('Clear') }}</a>
            </p>
        @endif
    </form>

    {{-- Three tabs: waiting to print, the work in hand (the only place with Done), what is done. --}}
    {{-- Undo pack (owner 2026-11-30): a fifth tab, there only while a box waits to be opened (taken back or cancelled after packing). --}}
    @php $undo = $toUnpack->isNotEmpty() || $filter === 'unpack'; @endphp
    <div @class(['mb-3 grid gap-1 rounded-2xl bg-gray-200/70 p-1', 'grid-cols-5' => $undo, 'grid-cols-4' => ! $undo])>
        <a href="{{ route('packaging.index', ['show' => 'all']) }}" @class(['rounded-xl py-3 text-center text-sm sm:text-base', 'bg-white font-semibold text-gray-900 shadow-sm' => $filter === 'all', 'text-gray-600' => $filter !== 'all'])>{{ __('To pack') }}<br><b class="tabular-nums">{{ $counts['to_pack'] }}</b></a>
        <a href="{{ route('packaging.index', ['show' => 'ongoing']) }}" @class(['rounded-xl py-3 text-center text-sm sm:text-base', 'bg-white font-semibold text-gray-900 shadow-sm' => $filter === 'ongoing', 'text-gray-600' => $filter !== 'ongoing'])>{{ __('Ongoing') }}<br><b class="tabular-nums">{{ $counts['ongoing'] }}</b></a>
        <a href="{{ route('packaging.index', ['show' => 'hold']) }}" @class(['rounded-xl py-3 text-center text-sm sm:text-base', 'bg-white font-semibold text-gray-900 shadow-sm' => $filter === 'hold', 'text-gray-600' => $filter !== 'hold'])>{{ __('On hold') }}<br><b class="tabular-nums">{{ $counts['hold'] }}</b></a>
        <a href="{{ $day(today()->toDateString()) }}" @class(['rounded-xl py-3 text-center text-sm sm:text-base', 'bg-white font-semibold text-gray-900 shadow-sm' => $filter === 'packed', 'text-gray-600' => $filter !== 'packed'])>{{ __('Packed') }}<br><b class="tabular-nums">{{ $counts['today'] }}</b></a>
        @if ($undo)
            <a href="{{ route('packaging.index', ['show' => 'unpack']) }}" @class(['rounded-xl py-3 text-center text-sm sm:text-base', 'bg-white font-semibold text-red-700 shadow-sm' => $filter === 'unpack', 'text-red-700' => $filter !== 'unpack'])><span class="whitespace-nowrap max-sm:text-[13px] max-sm:tracking-tighter">{{ __('Undo pack') }}</span><br><b class="tabular-nums">{{ $toUnpack->count() }}</b></a>
        @endif
    </div>

    @if ($filter === 'unpack')
        @include('packaging._to-unpack', ['canManage' => false])
        @if ($toUnpack->isEmpty())<x-empty-state :message="__('No box to open.')" />@endif
        <p class="mt-3 text-center text-sm"><a href="{{ route('packaging.undo-history') }}" class="text-primary hover:underline">{{ __('Undo pack history') }}</a></p>
    @elseif ($filter === 'hold')
        <div class="space-y-2">@include('packaging._held')</div>
    @elseif ($filter === 'packed')
        @php $from = $packed['list']?->filter('from'); @endphp
        @php
            $to = $packed['list']?->filter('to');
            $isDay = fn ($d) => $from === $d && $to === $d;
            $custom = $from && ! $isDay(today()->toDateString()) && ! $isDay(today()->subDay()->toDateString());
        @endphp
        {{-- Today, Yesterday, or any dates: From and To, then Show. --}}
        <div class="mb-1" x-data="{ range: @js($custom) }">
            <div class="flex flex-wrap gap-2">
                @foreach ([today()->toDateString() => __('Today'), today()->subDay()->toDateString() => __('Yesterday')] as $d => $label)
                    <a href="{{ $day($d) }}" @class(['rounded-full border px-4 py-1.5 text-sm', 'border-primary bg-primary text-white' => $isDay($d), 'border-gray-300 bg-white text-gray-700' => ! $isDay($d)])>{{ $label }}</a>
                @endforeach
                <button type="button" @click="range = !range" @class(['rounded-full border px-4 py-1.5 text-sm', 'border-primary bg-primary text-white' => $custom, 'border-gray-300 bg-white text-gray-700' => ! $custom])>{{ __('Date range') }}</button>
            </div>
            <form x-show="range" x-cloak method="GET" action="{{ route('packaging.index') }}" class="mt-2 flex flex-wrap items-end gap-2 rounded-2xl border border-gray-200 bg-white p-3">
                <input type="hidden" name="show" value="packed">
                <label class="min-w-0 flex-1 text-xs text-gray-500">{{ __('From') }}<x-date-input name="from" :value="$from" :max="today()->toDateString()" full-width class="mt-1" /></label>
                <label class="min-w-0 flex-1 text-xs text-gray-500">{{ __('To') }}<x-date-input name="to" :value="$to" :max="today()->toDateString()" full-width class="mt-1" /></label>
                <button class="h-10 rounded-xl bg-primary px-5 text-sm font-semibold text-white">{{ __('Show') }}</button>
            </form>
        </div>
        @include('packaging._packed', ['numbered' => true])
    @elseif ($filter === 'all')
        {{-- To pack: the order no and its CN; a tap opens what is in it (photos, amounts). No Done or Hold here: those are in Ongoing. --}}
        @if ($queue->isNotEmpty())
            {{-- Tick (owner 2026-11-29): urgent orders printed out of turn. The ticks stay while moving between pages;
                 Print selected opens the print station with them, where one tap makes their batch and prints it. --}}
            @php $canPick = $nextBatch !== null; $pageIds = $queue->pluck('id')->values(); @endphp
            <div x-data="{
                    open: null, picked: [],
                    init() { try { this.picked = JSON.parse(sessionStorage.getItem('iqs.pack.picked') || '[]') } catch (e) {} this.$watch('picked', v => { try { sessionStorage.setItem('iqs.pack.picked', JSON.stringify(v)) } catch (e) {} }) },
                    get allHere() { return @js($pageIds).every(id => this.picked.includes(id)) },
                    toggleAll() { const ids = @js($pageIds); this.picked = this.allHere ? this.picked.filter(id => !ids.includes(id)) : [...new Set([...this.picked, ...ids])] },
                }">
            @if ($canPick)
                <div class="mb-2 flex justify-end"><button type="button" @click="toggleAll()" class="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-700" x-text="allHere ? @js(__('Unselect all')) : @js(__('Select all'))"></button></div>
            @endif
            <div class="divide-y divide-gray-100 rounded-2xl border border-gray-200 bg-white">
                @foreach ($queue as $o)
                    @php $its = $items[$o->id] ?? collect(); @endphp
                    <div>
                        <div class="flex items-center">
                        @if ($canPick)
                            <label class="flex shrink-0 items-center self-stretch pl-4 pr-1"><input type="checkbox" value="{{ $o->id }}" x-model.number="picked" class="h-6 w-6 rounded border-gray-300 text-primary" aria-label="{{ __('Select :no', ['no' => $o->order_no]) }}"></label>
                        @endif
                        <button type="button" @click="open = open === {{ $o->id }} ? null : {{ $o->id }}" class="flex min-w-0 flex-1 items-center justify-between gap-3 px-4 py-3 text-left">
                            <span class="min-w-0">
                                <span class="flex flex-wrap items-baseline gap-x-3"><span class="font-mono text-lg font-semibold text-gray-900">{{ $o->order_no }}</span>
                                @if ($cns[$o->id] ?? null)<span class="text-sm text-gray-600">CN <b class="font-semibold text-gray-900">{{ $cns[$o->id] }}</b></span>@endif</span>
                            </span>
                            <span class="flex shrink-0 items-center gap-2 text-sm text-gray-500">{{ trans_choice(':count item|:count items', $its->count(), ['count' => $its->count()]) }}
                                <svg class="h-5 w-5 transition" :class="open === {{ $o->id }} ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg></span>
                        </button>
                        </div>
                        <div x-show="open === {{ $o->id }}" x-cloak class="space-y-2 px-4 pb-3">
                            {{-- Who prepared the order (left) and when it was placed (right), owner 2026-11-29. --}}
                            <p class="flex justify-between gap-2 text-xs text-gray-500"><span>@if ($o->moderator ?? null){{ __('Prepared by') }} {{ $o->moderator }}@endif</span><span>{{ __('Placed') }} {{ \Illuminate\Support\Carbon::parse($o->created_at)->format('d M, g:i A') }}</span></p>
                            {{-- The customer's note and the moderator's "For packer" note (owner 2026-12-13), as on the full page and the sheet. --}}
                            @include('packaging._notes', ['o' => $o])
                            @foreach ($its as $i)
                                <div class="flex items-center gap-3 rounded-xl border border-gray-200 px-2 py-1.5 text-sm text-gray-800"><x-product-thumb :src="$i->image_url" /><span class="min-w-0 flex-1">{{ $i->name_snapshot }}<span class="block"><b class="text-base text-gray-900">{{ $pack($i) }}</b> <span class="font-medium text-gray-600">· {{ $price($i) }}</span></span></span></div>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>
            <x-page-numbers :pages="$queue" arrows class="mt-3" />
            @if ($canPick)
                <div x-show="picked.length" x-cloak class="above-nav sticky bottom-0 z-10 -mx-4 mt-3 flex gap-2 border-t border-gray-200 bg-white p-3 md:mx-0 md:rounded-xl md:border">
                    <button type="button" @click="picked = []" class="h-12 shrink-0 rounded-xl border border-gray-300 px-4 text-base text-gray-700">{{ __('Clear') }}</button>
                    <a :href="@js(route('packaging.print-station')) + '?orders=' + picked.join(',')" class="flex h-12 flex-1 items-center justify-center rounded-xl bg-blue-600 text-base font-semibold text-white" x-text="@js(__('Print selected')) + ' (' + picked.length + ')'"></a>
                </div>
            @endif
            </div>
        @else
            <div class="rounded-2xl border border-dashed border-gray-300 bg-white p-10 text-center text-base text-gray-500">{{ __('Nothing waiting.') }}</div>
        @endif
    @else
        <div class="space-y-3">
            @forelse ($queue as $o)
                @php
                    $label = $labels[$o->id] ?? null;
                    $v = $versions[$o->id] ?? null;
                    $its = $items[$o->id] ?? collect();
                    $printed = $label && $label->printed_at && $v && (int) $v->label_version === (int) $v->current_version;
                    $repack = (bool) $o->is_red;
                    // Edited after its label was printed, not packed yet; or the label printed is an old one (made before an edit,
                    // owner 2026-12-02): either way the card is red and says so, instead of Done just turning into Print label.
                    $stale = ! $repack && ((bool) ($o->is_stale ?? false) || ($label && $label->printed_at && ! $printed));
                    $popItems = $its->map(fn ($i) => ['name' => $i->name_snapshot, 'pack' => $pack($i), 'price' => $price($i), 'image' => $i->image_url])->values();
                    $holdItems = $its->filter(fn ($i) => $i->variant_id)->unique('variant_id')->map(fn ($i) => ['id' => (int) $i->variant_id, 'name' => $i->name_snapshot, 'pack' => $pack($i), 'price' => $price($i), 'image' => $i->image_url])->values();
                @endphp
                <div @class(['rounded-2xl border bg-white p-4', 'border-red-400 bg-red-50' => $repack || $stale, 'border-gray-200' => ! $repack && ! $stale])>
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <p class="flex flex-wrap items-baseline gap-x-3"><span class="font-mono text-xl font-bold text-gray-900">{{ $label->barcode ?? $o->order_no }}</span>
                                @if ($cns[$o->id] ?? null)<span class="text-sm text-gray-600">CN <b class="font-semibold text-gray-900">{{ $cns[$o->id] }}</b></span>@endif</p>
                            <p class="text-sm text-gray-500">{{ collect([$o->ship_thana, \App\Support\BdDistricts::name($o->ship_district)])->filter()->unique()->join(', ') ?: '-' }} · {{ trans_choice(':count item|:count items', $its->count(), ['count' => $its->count()]) }}</p>
                            @if ($repack)<p class="mt-1 text-sm font-semibold text-red-700">{{ __('Changed after packing: open the box and pack it again') }}</p>@endif
                            @if ($stale)
                                <p class="mt-1 text-sm font-semibold text-red-700">{{ __('Order changed: print the new label') }}</p>
                                @if ($what = $changed[$o->id] ?? null)<p class="mt-0.5 text-sm text-red-800">{{ \Illuminate\Support\Str::before($what, ' · reason:') }}</p>@endif
                            @endif
                        </div>
                        {{-- When the order was placed, top right (owner 2026-11-29), same words as the To pack list. --}}
                        <p class="shrink-0 text-right text-xs text-gray-500">{{ __('Placed') }}<br>{{ \Illuminate\Support\Carbon::parse($o->created_at)->format('d M, g:i A') }}</p>
                    </div>
                    @if (trim((string) $o->customer_note) !== '' || trim((string) $o->packer_note) !== '')<div class="mt-3 space-y-2">@include('packaging._notes', ['o' => $o])</div>@endif
                    <div class="mt-3 flex flex-wrap gap-2">
                        @foreach ($its as $i)
                            <span class="flex w-full items-center gap-2 rounded-xl border border-gray-200 bg-white py-1 pl-1 pr-3 text-sm text-gray-800"><x-product-thumb :src="$i->image_url" /><span class="min-w-0 flex-1">{{ $i->name_snapshot }}<span class="block"><b class="text-base text-gray-900">{{ $pack($i) }}</b> <span class="font-medium text-gray-600">· {{ $price($i) }}</span></span></span></span>
                        @endforeach
                    </div>
                    <div class="mt-3">
                        {{-- Print label only when the printed one is out of date (the order changed after). A label not marked printed yet
                             (made from a PDF) still gets Done: its yes says the label is on the box, so it is marked printed then. --}}
                        {{-- A computer (owner 2026-11-29): Done and Hold on one line; a phone keeps them one under the other. --}}
                        <div class="lg:flex lg:gap-2">
                        @if (! $label || (! $printed && $label->printed_at))
                            <a href="{{ route('packaging.labels', ['orders' => $o->id]) }}" target="_blank" class="flex h-12 w-full items-center justify-center rounded-xl border-2 border-primary bg-white text-base font-semibold text-primary lg:w-auto lg:flex-1">{{ __('Print label') }}</a>
                        @else
                            <button type="button" @click="pop = { no: @js($o->order_no), label: @js(strtoupper($label->barcode)), items: @js($popItems), url: @js(route('packaging.mark-done', $o->id)), repack: @js($repack), stale: @js($stale), what: @js($stale ? \Illuminate\Support\Str::before((string) ($changed[$o->id] ?? ''), ' · reason:') : ''), note: @js(\App\Support\Phone::hideIn($o->customer_note)), packerNote: @js(\App\Support\Phone::hideIn($o->packer_note)), scanned: false, code: '' }; $nextTick(() => document.querySelector('#done-scan button[aria-label]')?.click())"
                                @class(['lockable flex h-12 w-full items-center justify-center rounded-xl text-base font-semibold text-white lg:w-auto lg:flex-1', 'bg-red-600 hover:bg-red-700' => $repack, 'bg-primary hover:bg-primary-dark' => ! $repack])>
                                {{-- Scan icon (owner 2026-11-29): Done opens the camera, the picture says so. --}}
                                <svg class="mr-2 h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 8V5a1 1 0 011-1h3M16 4h3a1 1 0 011 1v3M20 16v3a1 1 0 01-1 1h-3M8 20H5a1 1 0 01-1-1v-3M8 9v6M11 9v6M14 9v6M17 9v6"/></svg>{{ $repack ? __('Repack done') : __('Packing Done') }}</button>
                        @endif
                        @if ($filter === 'ongoing')
                            {{-- A problem (item missing, damaged): Hold with a reason. It leaves the packer's lists; the moderator and managers are told and send it back. --}}
                            <button type="button" @click="hold = { no: @js($o->order_no), url: @js(route('packaging.hold', $o->id)), items: @js($holdItems), reason: null, picked: [], note: '' }" class="mt-2 h-10 w-full rounded-xl border border-amber-400 bg-white text-sm font-semibold text-amber-800 lg:mt-0 lg:h-12 lg:w-48 lg:shrink-0">{{ __('Hold') }}</button>
                        @endif
                        </div>
                    </div>
                </div>
            @empty
                <div class="rounded-2xl border border-dashed border-gray-300 bg-white p-10 text-center text-base text-gray-500">{{ __('Nothing in hand.') }}@if ($counts['to_pack'])<br><a href="{{ route('packaging.index', ['show' => 'all']) }}" class="mt-2 inline-block text-blue-700 underline">{{ __('Print the next batch') }}</a>@endif</div>
            @endforelse
        </div>
        <x-page-numbers :pages="$queue" arrows class="mt-4" />
    @endif

    {{-- Hold: why (one tap), a note if needed. --}}
    <div x-show="hold" x-cloak class="fixed inset-0 z-[70] flex items-end justify-center bg-black/40 sm:items-center sm:p-4">
        <div class="absolute inset-0" @click="hold = null"></div>
        <template x-if="hold">
        <form method="POST" :action="hold.url" class="relative max-h-[90vh] w-full max-w-md overflow-y-auto rounded-t-2xl bg-white p-5 shadow-xl sm:rounded-2xl">
            @csrf
            <input type="hidden" name="_hold_no" :value="hold.no"><input type="hidden" name="_hold_url" :value="hold.url"><input type="hidden" name="_hold_items" :value="JSON.stringify(hold.items || [])">
            <p class="font-mono text-2xl font-bold text-gray-900" x-text="hold.no"></p>
            @if ($errors->any())
                <div class="mt-2 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700"><p class="font-semibold">{{ __('Not saved. Please fix:') }}</p><ul class="mt-0.5 list-disc pl-4">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>
            @endif
            <p class="mt-1 text-sm text-gray-600">{{ __('Why can it not be packed?') }}</p>
            <div class="mt-3 grid gap-2">
                @foreach ($holdReasons as $id => $label)
                    <label class="flex cursor-pointer items-center gap-3 rounded-xl border px-4 py-3 text-base" :class="hold.reason == {{ $id }} ? 'border-amber-500 bg-amber-50 font-semibold text-amber-900' : 'border-gray-200 text-gray-800'">
                        <input type="radio" name="reason_id" value="{{ $id }}" x-model="hold.reason" class="h-5 w-5 text-amber-600" required> {{ __($label) }}
                    </label>
                @endforeach
            </div>
            {{-- Stock out: which item (owner 2026-12-03); the managers are asked to mark it out of stock, after their yes the
                 website shows it too. In godown or shop (2026-12-04): which item to bring; stock and website stay as they are. --}}
            <div x-show="picks(hold)" class="mt-3">
                <p class="text-sm font-semibold text-gray-800" x-text="godown.includes(Number(hold.reason)) ? @js(__('Which item to bring?')) : (damaged.includes(Number(hold.reason)) ? @js(__('Which item is damaged or wrong?')) : @js(__('Which item is missing?')))"></p>
                <div class="mt-2 grid gap-2">
                    <template x-for="i in hold.items" :key="i.id">
                        <label class="flex cursor-pointer items-center gap-3 rounded-xl border px-3 py-2 text-sm" :class="hold.picked.includes(i.id) ? 'border-red-400 bg-red-50 text-red-900' : 'border-gray-200 text-gray-800'">
                            <input type="checkbox" name="variant_ids[]" :value="i.id" x-model.number="hold.picked" :disabled="!picks(hold)" class="h-5 w-5 shrink-0 rounded border-gray-300 text-red-600">
                            <x-product-thumb x-src="i.image" />
                            <span class="min-w-0 flex-1"><span x-text="i.name"></span><span class="block"><b class="text-gray-900" x-text="i.pack"></b> <span class="font-medium text-gray-600" x-text="'· ' + i.price"></span></span></span>
                        </label>
                    </template>
                </div>
                <p x-show="missing.includes(Number(hold.reason))" class="mt-2 text-xs text-gray-500">{{ __('A manager is asked to mark it out of stock. After their yes it shows out of stock on the website too.') }}</p>
                <p x-show="godown.includes(Number(hold.reason))" class="mt-2 text-xs text-gray-500">{{ __('It stays in stock. The order waits at the top of On hold; bring the item, then press Item brought.') }}</p>
                <p x-show="damaged.includes(Number(hold.reason))" class="mt-2 text-xs text-gray-500">{{ __('The moderator and admin are told which item. Stock stays as it is.') }}</p>
            </div>
            <input name="note" maxlength="255" x-model="hold.note" placeholder="{{ __('Note (optional)') }}" class="mt-3 h-11 w-full rounded-xl border border-gray-300 px-3 text-sm focus:border-primary focus:outline-none">
            <p class="mt-3 rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-900">{{ __('Set the box aside with its label. Do not send it.') }}</p>
            <p x-show="picks(hold) && !hold.picked.length" class="mt-2 text-sm font-medium text-red-600" x-text="godown.includes(Number(hold.reason)) ? @js(__('Tick the item to bring.')) : (damaged.includes(Number(hold.reason)) ? @js(__('Tick the item that is damaged or wrong.')) : @js(__('Tick the item that is missing.')))"></p>
            <div class="mt-4 grid grid-cols-2 gap-2">
                <button type="button" @click="hold = null" class="h-12 rounded-xl border border-gray-300 text-base text-gray-700">{{ __('Cancel') }}</button>
                <button :disabled="!hold.reason || (picks(hold) && !hold.picked.length)" class="lockable h-12 rounded-xl bg-amber-600 text-base font-semibold text-white disabled:opacity-50">{{ __('Put on hold') }}</button>
            </div>
        </form>
        </template>
    </div>

    {{-- Done: the items to see and the label to match, one yes. --}}
    <div x-show="pop" x-cloak class="fixed inset-0 z-[70] flex items-end justify-center bg-black/40 sm:items-center sm:p-4">
        <div class="absolute inset-0" @click="pop = null"></div>
        <form method="POST" :action="pop?.url" class="relative max-h-[90vh] w-full max-w-md overflow-y-auto rounded-t-2xl bg-white p-5 shadow-xl sm:rounded-2xl">
            @csrf
            <input type="hidden" name="code" :value="pop?.code || ''">
            {{-- Step 1: the label on the box, by camera (opens by itself) or typed. --}}
            <div x-show="pop && !pop.scanned">
                <p class="font-mono text-2xl font-bold text-gray-900" x-text="pop?.no"></p>
                <p class="mt-1 mb-3 text-base font-medium text-gray-700">প্যাকেজের লেবেলটা scan করুন</p>
                <div id="done-scan"><x-scan-input quiet @scan="check($event.detail)" :placeholder="__('Scan the label or type its code')" /></div>
            </div>
            <template x-if="pop && pop.scanned">
                <div>
                    <p class="font-mono text-2xl font-bold text-gray-900" x-text="pop.no"></p>
                    <div x-show="pop.stale" class="mt-2 rounded-xl border border-red-300 bg-red-50 p-3">
                        <p class="text-base font-semibold text-red-700">{{ __('This order was edited after the label was printed. Check every item.') }}</p>
                        <p x-show="pop.what" class="mt-1 text-sm text-red-800" x-text="pop.what"></p>
                    </div>
                    <p x-show="pop.note" class="mt-2 rounded-xl bg-amber-50 px-3 py-2 text-base font-medium text-amber-900">{{ __('Customer note') }}: <span x-text="pop.note"></span></p>
                    <p x-show="pop.packerNote" class="mt-2 whitespace-pre-line rounded-xl bg-orange-50 px-3 py-2 text-base font-medium text-orange-900">{{ __('For packer') }}: <span x-text="pop.packerNote"></span></p>
                    <p class="mt-1 text-base font-medium text-gray-700">সব প্রোডাক্ট এই প্যাকেজে দেওয়া হয়েছে?</p>{{-- Bangla on purpose: the owner asked for the packer's two questions in Bangla (2026-11-28). --}}
                    <div class="mt-3 divide-y divide-gray-100 rounded-xl border border-gray-200">
                        <template x-for="(i, n) in pop.items" :key="n">
                            <div class="flex items-center gap-3 px-3 py-2 text-base">
                                <x-product-thumb x-src="i.image" size="lg" />
                                <span class="min-w-0 flex-1 text-gray-800"><span x-text="i.name"></span><span class="block"><b class="text-lg text-gray-900" x-text="i.pack"></b> <span class="font-medium text-gray-600" x-text="'· ' + i.price"></span></span></span>
                            </div>
                        </template>
                    </div>
                    <div class="mt-4 rounded-xl bg-green-50 p-3 text-center">
                        <p class="text-base font-semibold text-green-800">✓ {{ __('Label matched') }}</p>
                        <p class="font-mono text-2xl font-bold tracking-wider text-gray-900" x-text="pop.label"></p>
                    </div>
                </div>
            </template>
            <div class="mt-4 grid grid-cols-2 gap-2">
                <button type="button" @click="pop = null" class="h-12 rounded-xl border border-gray-300 text-base text-gray-700">{{ __('Cancel') }}</button>
                <button x-show="pop?.scanned" class="lockable h-12 rounded-xl bg-primary text-base font-semibold text-white hover:bg-primary-dark">{{ __('Yes, done') }}</button>
            </div>
        </form>
    </div>

    {{-- A box to open (owner 2026-12-07): an order with this packer (or with nobody) was cancelled or taken back. It pops
         up at once, here and within 30 seconds of the cancel (packaging.pulse), with a short sound once the page was
         tapped (the browser's rule). In Bangla, as the packer's Done popup. Later hides it until the page opens again;
         the red Undo pack tab keeps it. --}}
    <div x-data="{
            list: @js(\App\Http\Controllers\PackagingController::boxesToOpenFor(auth()->id())), later: [], box: null,
            init() { this.pick(); setInterval(() => this.poll(), 30000) },
            async poll() {
                if (document.hidden) return;
                try { const d = await (await fetch(@js(route('packaging.pulse')), { headers: { Accept: 'application/json' } })).json(); this.list = d.unpack || [] } catch (e) { return }
                this.pick();
            },
            pick() {
                const next = this.list.find(b => !this.later.includes(b.id)) || null;
                if (next && next.id !== this.box?.id) this.beep();
                this.box = next;
            },
            beep() {
                try {
                    const c = new (window.AudioContext || window.webkitAudioContext)(), o = c.createOscillator(), g = c.createGain();
                    o.frequency.value = 880; g.gain.setValueAtTime(0.3, c.currentTime); g.gain.exponentialRampToValueAtTime(0.001, c.currentTime + 0.7);
                    o.connect(g); g.connect(c.destination); o.start(); o.stop(c.currentTime + 0.7);
                } catch (e) {}
            },
        }" x-show="box" x-cloak class="fixed inset-0 z-[90] flex items-end justify-center sm:items-center sm:px-4">
        <div class="absolute inset-0 bg-black/50"></div>
        <div class="relative w-full max-w-md rounded-t-2xl border-t-4 border-red-600 bg-white p-5 shadow-xl sm:rounded-2xl sm:border-4">
            <p class="text-2xl font-bold text-red-700"><span x-text="box?.no"></span> <span x-text="box?.taken_back ? 'ফেরত নেওয়া হয়েছে' : 'ক্যান্সেল হয়েছে'"></span></p>
            <p class="mt-2 text-lg text-gray-800">বক্স খুলে মাল তাকে ফেরত রাখুন। এই পার্সেল পাঠাবেন না।</p>
            <p x-show="list.length > 1" class="mt-1 text-sm text-gray-500" x-text="'আরও ' + (list.length - 1) + 'টা বক্স খুলতে হবে'"></p>
            <form method="POST" :action="box?.url" class="mt-5 grid grid-cols-2 gap-2">
                @csrf
                <button type="button" @click="later.push(box.id); pick()" class="h-12 rounded-xl border border-gray-300 text-base text-gray-700">পরে করব</button>
                <button class="lockable h-12 rounded-xl bg-red-600 text-base font-semibold text-white hover:bg-red-700">মাল ফেরত রেখেছি</button>
            </form>
        </div>
    </div>
</div>
</x-layouts.app>
