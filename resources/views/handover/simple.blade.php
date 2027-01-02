{{-- A packer's Handover (HandoverController, simple): Ready and Given, one big Scan button.
     No handover open: Scan asks the rider (a known one in one tap, or a new name and phone), then the camera opens.
     Open: each scan moves a parcel from Ready to Given (green or red, a sound, a buzz). Typing the order no or its last digits works
     for a torn barcode; ticking by hand is for a manager. Finish: the summary, then the slip for the rider to sign (thermal printer,
     a 76 mm PDF, or A4). The parcels not given wait for the next pickup. --}}
@php
    $open = $session && ! $session->closed_at;
    $closed = $session && $session->closed_at;
    $area = fn ($r) => $r->ship_thana ? $r->ship_thana.($r->ship_district ? ', '.$r->ship_district : '') : ($r->ship_district ?: '-');
    $manager = $manager ?? false;
    $card = fn ($r) => ['id' => $r->id, 'no' => $r->order_no, 'cn' => (string) $r->consignment_id, 'name' => (string) $r->ship_name, 'area' => $area($r), 'cod' => '৳'.number_format((float) $r->cod_amount)];
@endphp
{{-- An open handover is the Handover home for the packer: no Back (it would only come back here). --}}
<x-layouts.app :heading="__('Handover')" :back="! $open">
    <div x-data="{
            tab: 'ready', last: null, pick: false, name: '', phone: '', riders: @js($riders),
            ready: @js($missing->map($card)->values()),
            {{-- Own delivery parcels on the shelf, and the one being given to our own rider now (the rider sheet asks who). --}}
            own: @js(($own ?? collect())->map($card)->values()), ownId: null,
            given: @js($handed->map($card)->values()),
            async handle(code) {
                try {
                    const r = await fetch(@js($open ? route('handover.scan', $session->id) : ''), { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify({ code, via: window.iqsScanVia || null }) });
                    this.last = await r.json();
                } catch (e) { this.last = { ok: false, level: 'red', message: @js(__('Connection problem. Scan again.')) }; }
                if (this.last.ok) {
                    const no = this.last.order?.order_no, i = this.ready.findIndex(p => p.no === no);
                    this.given.unshift(i >= 0 ? this.ready.splice(i, 1)[0] : { no, cn: '', name: '', area: '', cod: '' });
                }
                $dispatch('scan-result', { ok: this.last.ok, message: this.last.message, level: this.last.level });
            },
        }" x-init="@if ($open && request('scan')) $nextTick(() => document.querySelector('#hand-scan button[aria-label]')?.click()) @endif">
        <x-packaging-tabs active="handover" />

        @if ($closed)
            {{-- Finished: the summary and the slip. --}}
            <div class="rounded-2xl border border-gray-200 bg-white p-4 text-center">
                <p class="text-sm text-gray-500">{{ \Illuminate\Support\Carbon::parse($session->closed_at)->format('d M Y, g:i A') }}</p>
                <p class="mt-1 text-lg font-semibold text-gray-900">{{ $session->rider_name ?? __('Rider') }} <span class="font-normal text-gray-500">{{ $session->rider_phone }}</span></p>
                <p class="mt-3 text-4xl font-bold tabular-nums text-green-700">{{ $handed->count() }}</p>
                <p class="text-base font-medium text-green-800">{{ trans_choice('parcel given|parcels given', $handed->count()) }}</p>
                @if ($missing->isNotEmpty())
                    <p class="mt-2 inline-block rounded-full bg-amber-100 px-3 py-1 text-sm font-semibold text-amber-800">{{ trans_choice(':count stays for the next pickup|:count stay for the next pickup', $missing->count()) }}</p>
                @endif
            </div>

            @php
                $slip = [
                    'rider' => trim(($session->rider_name ?? __('Rider')).' '.($session->rider_phone ?? '')),
                    'head' => [\Illuminate\Support\Carbon::parse($session->closed_at)->format('d M Y, g:i A')],
                    'parcels' => $handed->map(fn ($r) => ['no' => $r->order_no, 'cn' => (string) $r->consignment_id, 'area' => $area($r), 'cod' => '৳'.number_format((float) $r->cod_amount), 'adv' => (float) $r->advance_verified > 0 ? 'Advance paid ৳'.number_format((float) $r->advance_verified) : ''])->values(),
                    'count' => trans_choice(':count parcel|:count parcels', $handed->count()),
                    'total' => 'COD ৳'.number_format((float) $handed->sum('cod_amount')),
                    // Paid in advance is a sale too (owner 2026-11-30): its total, and COD + advance together, under the COD total.
                    'more' => (float) $handed->sum('advance_verified') > 0 ? ['Advance ৳'.number_format((float) $handed->sum('advance_verified')), 'Total sale ৳'.number_format((float) $handed->sum('cod_amount') + (float) $handed->sum('advance_verified'))] : [],
                    'by' => $packers ?: '-',
                ];
            @endphp
            @if ($handed->isNotEmpty())
                <div class="mt-4 space-y-2" x-data="{ msg: '', bad: false, busy: false, canPrint: IqsPrint.canPrint,
                        async print() {
                            this.busy = true; this.bad = false; this.msg = @js(__('Printing…'));
                            try { await IqsPrint.printReceipt(@js($slip), !IqsPrint.status().receipt, () => {}, IqsPrint.slip); this.msg = @js(__('Printed. The rider signs it.')); }
                            catch (e) { this.bad = true; this.msg = e.name === 'NotFoundError' ? @js(__('No printer chosen. Is it on (and its cable in)?')) : (e.message || String(e)); }
                            this.busy = false;
                        } }">
                    <button type="button" x-show="canPrint" :disabled="busy" @click="print()" class="flex h-14 w-full items-center justify-center rounded-xl bg-primary text-base font-semibold text-white disabled:opacity-50">{{ __('Print slip') }}</button>
                    <button type="button" @click="IqsPrint.slipPdf(@js($slip), @js('handover-'.$session->id.'.pdf'))" :class="canPrint ? 'border-2 border-primary bg-white text-primary' : 'bg-primary text-white'" class="flex h-12 w-full items-center justify-center rounded-xl text-base font-semibold">{{ __('Slip PDF') }}</button>
                    <a href="{{ route('handover.manifest', $session->id) }}" class="flex h-12 w-full items-center justify-center rounded-xl border border-gray-300 bg-white text-base font-medium text-gray-700">{{ __('A4 print') }}</a>
                    <p x-show="msg" x-text="msg" class="text-center text-sm font-medium" :class="bad ? 'text-red-700' : 'text-green-800'"></p>
                </div>
            @endif
            <a href="{{ route('handover.index') }}" class="mt-4 flex h-12 w-full items-center justify-center rounded-xl border border-gray-300 bg-white text-base font-medium text-gray-700">{{ __('New handover') }}</a>

            {{-- Which parcels went, and which stayed (owner 2026-11-29): to check against the boxes without the slip. --}}
            <div class="mt-4" x-init="tab = 'given'">
                <div class="mb-3 grid grid-cols-2 gap-1 rounded-2xl bg-gray-200/70 p-1">
                    <button type="button" @click="tab = 'given'" class="rounded-xl py-2.5 text-center text-sm sm:text-base" :class="tab === 'given' ? 'bg-white font-semibold text-green-700 shadow-sm' : 'text-gray-600'">{{ __('Given') }} <b class="tabular-nums" x-text="given.length"></b></button>
                    <button type="button" x-show="@js($stayKnown ?? true)" @click="tab = 'ready'" class="rounded-xl py-2.5 text-center text-sm sm:text-base" :class="tab === 'ready' ? 'bg-white font-semibold text-amber-700 shadow-sm' : 'text-gray-600'">{{ __('Stays') }} <b class="tabular-nums" x-text="ready.length"></b></button>
                </div>
                <div class="space-y-2">
                    <template x-for="p in (tab === 'given' ? given : ready)" :key="p.no">
                        <div class="rounded-xl border bg-white p-3" :class="tab === 'given' ? 'border-green-200' : 'border-amber-200'">
                            <div class="flex items-baseline justify-between gap-2">
                                <p class="font-mono text-base font-bold text-gray-900"><span x-text="p.no"></span> <span x-show="p.cn" class="font-sans text-sm font-medium text-gray-500" x-text="'CN ' + p.cn"></span></p>
                                <p class="shrink-0 text-sm font-semibold tabular-nums text-gray-700" x-text="p.cod"></p>
                            </div>
                            <p class="truncate text-sm text-gray-600"><span x-text="p.name"></span><span x-show="p.name && p.area"> · </span><span x-text="p.area"></span></p>
                        </div>
                    </template>
                    <p x-show="!(tab === 'given' ? given : ready).length" class="rounded-xl border border-dashed border-gray-300 bg-white p-6 text-center text-sm text-gray-500">{{ __('None.') }}</p>
                </div>
            </div>
        @else
            {{-- Who takes them, and the count. --}}
            @if ($open)
                <div class="mb-3 rounded-2xl border border-gray-200 bg-white p-3">
                    <p class="text-sm text-gray-500">{{ __('Rider') }}</p>
                    <div class="flex items-center justify-between gap-2">
                        <p class="min-w-0 text-lg font-semibold text-gray-900">{{ $session->rider_name ?? '-' }} <span class="font-normal text-gray-500">{{ $session->rider_phone }}</span></p>
                        {{-- The wrong rider: another one, while nothing has been given yet. --}}
                        <button type="button" x-show="!given.length" @click="ownId = null; pick = true" class="shrink-0 rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-medium text-gray-700">{{ __('Change') }}</button>
                    </div>
                </div>
            @endif

            <div class="mb-3 grid grid-cols-2 gap-1 rounded-2xl bg-gray-200/70 p-1">
                <button type="button" @click="tab = 'ready'" class="rounded-xl py-3 text-center text-sm sm:text-base" :class="tab === 'ready' ? 'bg-white font-semibold text-blue-700 shadow-sm' : 'text-gray-600'">{{ __('Ready') }}<br><b class="text-xl tabular-nums" x-text="ready.length + own.length"></b></button>
                <button type="button" @click="tab = 'given'" class="rounded-xl py-3 text-center text-sm sm:text-base" :class="tab === 'given' ? 'bg-white font-semibold text-green-700 shadow-sm' : 'text-gray-600'">{{ __('Given') }}<br><b class="text-xl tabular-nums" x-text="given.length"></b></button>
            </div>

            @if ($open)
                {{-- The earlier ones are reachable from here too (a handover in hand is the Handover home). --}}
                <a href="{{ route('handover.index', ['show' => 'earlier']) }}" class="-mt-1 mb-3 block text-right text-sm font-medium text-blue-700">{{ __('Earlier handovers') }} ›</a>
                <div id="hand-scan" class="mb-3"><x-scan-input quiet :placeholder="__('Scan, or type the order no')" @scan="handle($event.detail)" /></div>
                {{-- The last scan, big: green given, red keep it aside (the reason in words). --}}
                <div x-show="last" x-cloak class="mb-3 rounded-xl border-2 p-3"
                    :class="{ 'border-green-600 bg-green-50 text-green-900': last?.ok, 'border-amber-500 bg-amber-50 text-amber-950': !last?.ok && ['warn', 'cod', 'orange'].includes(last?.level), 'border-red-600 bg-red-50 text-red-900': !last?.ok && !['warn', 'cod', 'orange'].includes(last?.level) }">
                    <p class="text-lg font-bold" x-text="last?.message"></p>
                    <p class="font-mono text-sm" x-text="last?.order?.order_no"></p>
                </div>
            @else
                {{-- One from an earlier day still open: finish it first (owner 2026-11-29), then a new one starts. --}}
                @if ($stale)
                    <div class="mb-3 rounded-2xl border-2 border-amber-400 bg-amber-50 p-3">
                        <p class="text-base font-semibold text-amber-900">{{ __('Not finished: :d · :r · :n given', ['d' => \Illuminate\Support\Carbon::parse($stale->started_at)->format('d M'), 'r' => $stale->rider_name ?? __('Rider'), 'n' => $stale->given]) }}</p>
                        <form method="POST" action="{{ route('handover.close', $stale->id) }}" class="mt-2">@csrf
                            <button class="h-12 w-full rounded-xl bg-amber-500 text-base font-semibold text-white">{{ $stale->given ? __('Finish it') : __('Close, nothing given') }}</button>
                        </form>
                    </div>
                @endif
                {{-- Scan: first the rider. --}}
                <div>
                    <button type="button" @click="ownId = null; pick = true" :disabled="!ready.length || @js((bool) $stale)" class="mb-3 flex h-14 w-full items-center justify-center rounded-xl bg-primary text-lg font-semibold text-white disabled:opacity-40">
                        <svg class="mr-2 h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 8V5a1 1 0 011-1h3M16 4h3a1 1 0 011 1v3M20 16v3a1 1 0 01-1 1h-3M8 20H5a1 1 0 01-1-1v-3M8 9v6M11 9v6M14 9v6M17 9v6"/></svg>{{ __('Scan') }}</button>
                    {{-- Earlier days too (owner 2026-11-29). --}}
                    <a href="{{ route('handover.index', ['show' => 'earlier']) }}" class="mb-3 flex h-11 w-full items-center justify-center rounded-xl border border-gray-300 bg-white text-sm font-medium text-gray-700">{{ __('Earlier handovers') }} ›</a>
                    @if ($last->isNotEmpty())
                        {{-- Today's handovers: tap one to see it and print its slip again. --}}
                        <div class="mb-3 rounded-2xl border border-gray-200 bg-white">
                            <p class="border-b border-gray-100 px-3 py-2 text-sm font-semibold text-gray-700">{{ __("Today's handovers") }}</p>
                            @foreach ($last as $h)
                                <a href="{{ route('handover.show', $h->id) }}" class="flex items-center justify-between gap-3 border-b border-gray-100 px-3 py-2.5 last:border-0">
                                    <span class="min-w-0 truncate text-base font-medium text-gray-900">{{ $h->rider_name ?? __('Rider') }} <span class="text-sm font-normal text-gray-500">{{ \Illuminate\Support\Carbon::parse($h->closed_at)->format('g:i A') }}</span></span>
                                    <span class="shrink-0 text-sm text-gray-600">{{ trans_choice(':count parcel|:count parcels', $h->parcels) }} <span class="text-blue-700">{{ __('Print') }} ›</span></span>
                                </a>
                            @endforeach
                        </div>
                    @endif
                </div>
            @endif

            {{-- Own delivery (owner 2027-01-01): our own rider takes these, never the courier's. Each is given on its own,
                 and the sheet asks which rider. His cash and the result are entered later on the Own delivery page. --}}
            <div x-show="tab === 'ready' && own.length" x-cloak class="mb-3 rounded-2xl border-2 border-blue-200 bg-blue-50 p-3">
                <p class="text-base font-semibold text-blue-900">{{ __('Own delivery') }} <b class="tabular-nums" x-text="own.length"></b></p>
                <p class="mb-2 text-sm text-blue-900">{{ __('Our own rider takes these, not the courier.') }}</p>
                <div class="space-y-2">
                    <template x-for="p in own" :key="p.no">
                        <div class="rounded-xl border border-blue-200 bg-white p-3">
                            <div class="flex items-baseline justify-between gap-2">
                                <p class="font-mono text-base font-bold text-gray-900" x-text="p.no"></p>
                                <p class="shrink-0 text-sm font-semibold tabular-nums text-gray-700" x-text="p.cod"></p>
                            </div>
                            <p class="truncate text-sm text-gray-600"><span x-text="p.name"></span><span x-show="p.name && p.area"> · </span><span x-text="p.area"></span></p>
                            <button type="button" @click="ownId = p.id; name = ''; phone = ''; pick = true" class="mt-2 h-11 w-full rounded-xl bg-primary text-base font-semibold text-white">{{ __('Give to our rider') }}</button>
                        </div>
                    </template>
                </div>
            </div>

            {{-- The parcels: enough to find the box on the shelf. --}}
            <div class="space-y-2">
                <template x-for="p in (tab === 'ready' ? ready : given)" :key="p.no">
                    <div class="rounded-xl border bg-white p-3" :class="tab === 'given' ? 'border-green-200' : 'border-gray-200'">
                        <div class="flex items-baseline justify-between gap-2">
                            <p class="font-mono text-base font-bold text-gray-900"><span x-text="p.no"></span> <span x-show="p.cn" class="font-sans text-sm font-medium text-gray-500" x-text="'CN ' + p.cn"></span></p>
                            <p class="shrink-0 text-sm font-semibold tabular-nums text-gray-700" x-text="p.cod"></p>
                        </div>
                        <p class="truncate text-sm text-gray-600"><span x-text="p.name"></span><span x-show="p.name && p.area"> · </span><span x-text="p.area"></span></p>
                        @if ($open && $manager)
                            {{-- A manager only: hand over without the scan (the same checks run; marked by hand). --}}
                            <button type="button" x-show="tab === 'ready'" @click="$refs.handId.value = p.id; $dispatch('open-confirm', { id: 'hand-one-confirm', form: 'hand-one', label: p.no })"
                                class="mt-2 rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-medium text-gray-700">{{ __('Hand over by hand') }}</button>
                        @endif
                    </div>
                </template>
                @if ($open && $manager)
                    <form id="hand-one" method="POST" action="{{ route('handover.manual', $session->id) }}" class="hidden">@csrf<input type="hidden" name="order_ids[]" x-ref="handId"></form>
                    <x-confirm-modal id="hand-one-confirm" :verb="__('Hand over')" :danger="false" :message="__('Confirm the rider has this parcel in hand. It is recorded as handed over by hand.')" />
                @endif
                @foreach (session('refused', []) as $line)<p class="rounded-xl bg-red-50 px-3 py-2 text-sm text-red-800">{{ $line }}</p>@endforeach
                <p x-show="!(tab === 'ready' ? ready : given).length && !(tab === 'ready' && own.length)" class="rounded-xl border border-dashed border-gray-300 bg-white p-8 text-center text-sm text-gray-500"
                    x-text="tab === 'ready' ? @js(__('Nothing is ready to hand over.')) : @js(__('Nothing given yet.'))"></p>
            </div>

            @if ($open)
                {{-- Finish: the question in Bangla, big (owner 2026-11-29, like the packer's Done popup). --}}
                <div x-data="{ ask: false, bn: n => String(n).replace(/\d/g, d => '০১২৩৪৫৬৭৮৯'[d]) }">
                    <button type="button" :disabled="!given.length" @click="ask = true" class="mt-4 h-14 w-full rounded-xl bg-green-600 text-lg font-semibold text-white disabled:opacity-40">{{ __('Finish') }}</button>
                    <div x-show="ask" x-cloak class="fixed inset-0 z-[90] flex items-center justify-center bg-black/40 px-4" @click.self="ask = false" @keydown.escape.window="ask = false">
                        <form method="POST" action="{{ route('handover.close', $session->id) }}" class="w-full max-w-sm rounded-2xl bg-white p-5 text-center shadow-xl">@csrf
                            <p class="text-xl font-semibold text-gray-900">@if ($manager){{ __('Finish handover?') }}@else হ্যান্ডওভার শেষ?@endif</p>
                            {{-- A manager's account: English (owner 2026-11-29); a packer: Bangla. --}}
                            @if ($manager)
                                <p class="mt-3 text-lg leading-relaxed text-gray-800"><b class="font-semibold text-green-700" x-text="given.length"></b> {{ __('given to') }} <b>{{ $session->rider_name ?? __('the rider') }}</b>.</p>
                                <p x-show="ready.length" class="mt-3 rounded-xl bg-amber-50 px-3 py-2 text-lg leading-relaxed text-amber-900"><b x-text="ready.length"></b> {{ __('stay for the next pickup.') }}</p>
                            @else
                                <p class="mt-3 text-lg leading-relaxed text-gray-800"><b class="font-semibold text-green-700" x-text="bn(given.length) + 'টা'"></b> পার্সেল রাইডার <b>{{ $session->rider_name ?? '' }}</b>-কে দেওয়া হয়েছে।</p>
                                <p x-show="ready.length" class="mt-3 rounded-xl bg-amber-50 px-3 py-2 text-lg leading-relaxed text-amber-900"><b x-text="bn(ready.length) + 'টা'"></b> পার্সেল পরের পিকআপে যাবে।</p>
                            @endif
                            <div class="mt-6 grid grid-cols-2 gap-3">
                                <button type="button" @click="ask = false" class="h-12 rounded-xl border-2 border-gray-300 text-lg font-semibold text-gray-700">@if ($manager){{ __('Cancel') }}@else না@endif</button>
                                <button class="h-12 rounded-xl bg-green-600 text-lg font-semibold text-white">@if ($manager){{ __('Yes, finish') }}@else হ্যাঁ, শেষ@endif</button>
                            </div>
                        </form>
                    </div>
                </div>
            @endif
        @endif

        {{-- Which rider: to start, or (nothing given yet) to change. --}}
        @if (! $closed)
                    <div x-show="pick" x-cloak class="fixed inset-0 z-50 flex items-end justify-center bg-black/40 sm:items-center" @click.self="pick = false" @keydown.escape.window="pick = false">
                        {{-- The same sheet gives one Own delivery parcel to our own rider (ownId set): it posts to handover.own. --}}
                        <form method="POST" :action="ownId ? @js(route('handover.own')) : @js($open ? route('handover.rider', $session->id) : route('handover.start'))" x-ref="start" class="max-h-[85vh] w-full max-w-md overflow-y-auto rounded-t-2xl bg-white p-4 pb-[calc(1rem+env(safe-area-inset-bottom))] sm:rounded-2xl">
                            @csrf
                            <input type="hidden" name="rider_name" :value="name"><input type="hidden" name="rider_phone" :value="phone">
                            <input type="hidden" name="order_id" :value="ownId" :disabled="!ownId">
                            <p class="mb-3 text-lg font-semibold text-gray-900" x-text="ownId ? @js(__('Which of our own riders takes :no?', ['no' => '__NO__'])).replace('__NO__', own.find(p => p.id === ownId)?.no ?? '') : @js(__('Which rider?'))"></p>
                            <div class="space-y-2">
                                <template x-for="r in riders" :key="r.name">
                                    <button type="button" @click="name = r.name; phone = r.phone; $nextTick(() => $refs.start.submit())" class="flex h-14 w-full items-center justify-between rounded-xl border-2 border-gray-200 px-4 text-left hover:border-primary">
                                        <span class="truncate text-base font-semibold text-gray-900" x-text="r.name"></span><span class="shrink-0 text-sm tabular-nums text-gray-500" x-text="r.phone"></span>
                                    </button>
                                </template>
                            </div>
                            <p class="mb-2 mt-4 text-sm font-medium text-gray-700">{{ __('New rider') }}</p>
                            <input x-model="name" maxlength="100" placeholder="{{ __('Rider name') }}" class="mb-2 h-12 w-full rounded-xl border border-gray-300 px-3 text-base">
                            <input x-model="phone" inputmode="tel" maxlength="20" placeholder="{{ __('Rider phone') }}" class="mb-3 h-12 w-full rounded-xl border border-gray-300 px-3 text-base">
                            <button type="submit" :disabled="!name.trim()" class="h-12 w-full rounded-xl bg-primary text-base font-semibold text-white disabled:opacity-40" x-text="ownId ? @js(__('Give to this rider')) : @js($open ? __('Save') : __('Start scanning'))"></button>
                            <button type="button" @click="pick = false" class="mt-2 h-11 w-full rounded-xl border border-gray-300 text-base text-gray-700">{{ __('Cancel') }}</button>
                        </form>
                    </div>
        @endif
    </div>
    @include('packaging._direct-print')
</x-layouts.app>
