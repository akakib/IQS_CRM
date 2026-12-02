{{-- The print station (PackagingController::printStation): one page open all day on the shop's Android phone.
     Connect the sticker printer (Bluetooth) and the receipt printer (USB cable) once; Print next batch then makes the
     batch and prints its stickers and its list right here. The printers are remembered (a dropped Bluetooth link and
     a reopened page connect again by themselves); only Disconnect lets go. The screen is kept on. --}}
<x-layouts.app :heading="__('Reprint labels')">
<div class="mx-auto max-w-xl space-y-3" x-data="station()" x-init="init()">
    <p x-show="!pdfMode" class="rounded-2xl bg-amber-50 px-4 py-3 text-sm font-medium text-amber-900">{{ __('Connect once: the printers are remembered and come back by themselves. Only Disconnect lets them go. Keep this page open on the printing phone (the screen stays on). For Ongoing and Done use another tab or phone.') }}</p>

    {{-- A phone that cannot reach the printers (iPhone, iPad): the batch comes as PDF files instead. --}}
    <p x-show="pdfMode" x-cloak class="rounded-2xl bg-blue-50 px-4 py-3 text-sm font-medium text-blue-900">{{ __('This phone cannot reach the printers, so each batch comes as two PDF files: the labels (51 x 76 mm) and the list (76 mm). Save them, then print or send them.') }}</p>

    {{-- The two printers: connected once. --}}
    <div x-show="!pdfMode" class="grid grid-cols-2 gap-2">
        <template x-for="p in [{ key: 'sticker', name: @js(__('Label printer')), how: 'Bluetooth' }, { key: 'receipt', name: @js(__('Receipt printer')), how: @js(__('USB cable')) }]" :key="p.key">
            <div class="rounded-2xl border bg-white p-3" :class="st[p.key] ? 'border-green-300' : 'border-gray-200'">
                <p class="text-sm font-semibold text-gray-900" x-text="p.name"></p>
                <p class="text-xs text-gray-500" x-text="p.how"></p>
                <p class="mt-2 text-sm font-semibold" :class="st[p.key] ? 'text-green-700' : (p.key === 'sticker' && st.reconnecting ? 'text-amber-700' : 'text-gray-500')"
                    x-text="st[p.key] ? '✓ ' + (st[p.key + 'Name'] || @js(__('Connected'))) : (p.key === 'sticker' && st.reconnecting ? @js(__('Reconnecting…')) : @js(__('Not connected')))"></p>
                <button type="button" x-show="!st[p.key]" @click="connect(p.key, false)" :disabled="busy" class="mt-2 h-10 w-full rounded-xl border border-blue-600 bg-blue-600 text-sm font-semibold text-white disabled:opacity-50">{{ __('Connect') }}</button>
                <button type="button" x-show="st[p.key]" x-cloak @click="disconnect(p.key)" :disabled="busy" class="mt-2 h-10 w-full rounded-xl border border-red-300 text-sm font-semibold text-red-700 disabled:opacity-50">{{ __('Disconnect') }}</button>
            </div>
        </template>
    </div>

    {{-- One press: the next batch, its stickers, its list. --}}
    {{-- Ticked on the packer page (urgent, out of turn): one tap makes them one batch and prints it. --}}
    @if ($mayMake)
    <template x-if="picked.length">
        <div class="mb-3 rounded-2xl border-2 border-blue-600 bg-blue-50 p-4">
            <p class="text-sm text-blue-900">{{ __('Selected on the packer page') }}: <b x-text="picked.map(p => p.no).join(', ')"></b></p>
            <button type="button" @click="printNext(picked.map(p => p.id))" :disabled="busy" class="mt-3 flex h-14 w-full items-center justify-center rounded-xl bg-blue-600 text-lg font-semibold text-white disabled:opacity-50"
                x-text="(pdfMode ? @js(__('Make batch of selected')) : @js(__('Print selected'))) + ' (' + picked.length + ')'"></button>
        </div>
    </template>
    <button type="button" @click="printNext()" :disabled="busy || !next" class="flex w-full items-center justify-between rounded-2xl bg-blue-600 px-5 py-5 text-left text-white disabled:opacity-50">
        <span class="text-xl font-semibold" x-text="pdfMode ? @js(__('Make next batch')) : @js(__('Print next batch'))">{{ __('Print next batch') }}</span>
        <span class="text-sm" x-text="next ? next + ' ' + @js(__('orders')) : @js(__('Nothing waiting'))"></span>
    </button>
    @endif
    {{-- PDF mode: the batch just made (or picked below), its two files. A tap saves (the phone allows a file only from a tap). --}}
    <div x-show="pdfMode && ready && !ready.id" x-cloak class="rounded-2xl border border-blue-200 bg-white p-4">
        <p class="text-sm font-semibold text-gray-900" x-text="ready ? ready.batch + ' · ' + ready.labels.length + ' ' + @js(__('orders')) : ''"></p>
        <div class="mt-3 grid grid-cols-2 gap-2">
            <button type="button" @click="savePdf('labels')" class="h-12 rounded-xl bg-blue-600 text-sm font-semibold text-white">{{ __('Labels PDF') }}</button>
            <button type="button" @click="savePdf('list')" class="h-12 rounded-xl border border-blue-600 text-sm font-semibold text-blue-700">{{ __('List PDF') }}</button>
        </div>
    </div>
    <p x-show="msg" x-cloak class="whitespace-pre-line rounded-2xl px-4 py-3 text-sm font-medium" :class="bad ? 'bg-red-50 text-red-800' : 'bg-green-50 text-green-800'" x-text="msg"></p>

    {{-- One label again (torn while putting it on): the same label no, so Done's scan and Handover still match. --}}
    <div class="rounded-2xl border border-gray-200 bg-white p-4">
        <p class="text-sm font-semibold text-gray-900">{{ __('Reprint one label') }}</p>
        <p class="mb-2 text-xs text-gray-500">{{ __('Torn label: type the order no (the last digits are enough) or scan what is left of it.') }}</p>
        <x-scan-input quiet :placeholder="__('Order or label no')" @scan="findOne($event.detail)" />
        <div x-show="choices.length" x-cloak class="mt-2 flex flex-wrap gap-2">
            <template x-for="c in choices" :key="c"><button type="button" @click="findOne(c)" class="h-10 rounded-xl border border-blue-600 px-3 font-mono text-sm font-semibold text-blue-700" x-text="c"></button></template>
        </div>
        <button type="button" x-show="pdfMode && oneReady" x-cloak @click="onePdf(oneReady)" class="mt-2 h-11 w-full rounded-xl bg-blue-600 text-sm font-semibold text-white" x-text="@js(__('Label PDF')) + ' ' + (oneReady ? oneReady.barcode : '')"></button>
    </div>

    {{-- Today's batches: print again (a lost list, a whole batch). One label opens the batch's orders, each with its own
         Label button, so one parcel's label is printed without the rest (owner 2026-12-01: tapping the batch no was not found). --}}
    <div class="rounded-2xl border border-gray-200 bg-white">
        {{-- Which day: Today and Yesterday for everyone; any other day for the packaging managers only (owner 2026-12-01). --}}
        @php
            $isToday = $day->isToday();
            $isYesterday = $day->isYesterday();
            $chip = fn (bool $on) => 'inline-flex h-8 items-center rounded-full border px-3 text-xs font-semibold '.($on ? 'border-blue-600 bg-blue-600 text-white' : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50');
        @endphp
        <div class="flex flex-wrap items-center gap-2 border-b border-gray-100 px-4 py-2">
            <p class="mr-auto text-sm font-semibold text-gray-900">{{ $isToday ? __('Today\'s batches') : ($isYesterday ? __('Yesterday\'s batches') : __('Batches of :d', ['d' => $day->format('d M Y')])) }}</p>
            <a href="{{ route('packaging.print-station') }}" class="{{ $chip($isToday) }}">{{ __('Today') }}</a>
            <a href="{{ route('packaging.print-station', ['day' => 'yesterday']) }}" class="{{ $chip($isYesterday) }}">{{ __('Yesterday') }}</a>
            @if ($mayLookBack)
                <form method="GET" action="{{ route('packaging.print-station') }}" x-data x-ref="dayForm">
                    <x-date-input name="day" size="sm" :value="$isToday || $isYesterday ? null : $day->toDateString()" :max="today()->toDateString()" :placeholder="__('Other day')" :clearable="false"
                        @date-change="$nextTick(() => $refs.dayForm.requestSubmit())" />
                </form>
            @endif
        </div>
        {{-- One wrapper per batch: a template draws only its first element, so the row and its orders must share one. --}}
        <template x-for="b in recent" :key="b.id">
            <div class="border-b border-gray-100 last:border-0">
            <div class="flex flex-wrap items-center justify-between gap-2 px-4 py-2">
                {{-- Handed over (nothing left to give the rider): grey; still to hand over: blue (owner 2026-11-29). --}}
                <button type="button" @click="toggle(b.id)" class="text-left text-sm"><b class="font-mono underline" :class="b.left_n == 0 ? 'text-gray-400' : 'text-blue-700'" x-text="b.batch_no"></b> <span class="text-gray-500" x-text="'· ' + b.orders + ' ' + @js(__('orders')) + (b.left_n == 0 ? ' · ' + @js(__('handed over')) : '')"></span></button>
                <span class="flex shrink-0 gap-1.5">
                    <button type="button" @click="toggle(b.id)" :class="open === b.id ? 'border-blue-600 bg-blue-600 text-white' : 'border-blue-600 text-blue-700'" class="h-8 rounded-lg border px-2.5 text-xs font-semibold">{{ __('One label') }}</button>
                    <button type="button" x-show="pdfMode" x-cloak @click="again(b.id, 'pdf')" :disabled="busy" :class="b.left_n == 0 ? 'border-gray-300 text-gray-400' : 'border-blue-600 text-blue-700'" class="h-8 rounded-lg border px-3 text-xs font-semibold">PDF</button>
                    <button type="button" x-show="!pdfMode" @click="again(b.id, 'stickers')" :disabled="busy" class="h-8 rounded-lg border border-gray-300 px-2.5 text-xs font-medium text-gray-700">{{ __('Labels') }}</button>
                    <button type="button" x-show="!pdfMode" @click="again(b.id, 'list')" :disabled="busy" class="h-8 rounded-lg border border-gray-300 px-2.5 text-xs font-medium text-gray-700">{{ __('List') }}</button>
                </span>
            </div>
            {{-- PDF tapped on this batch: its two files right here, not at the top of the page where nobody looks (owner 2026-12-01). --}}
            <div x-show="pdfMode && ready && ready.id === b.id" x-cloak class="grid grid-cols-2 gap-2 border-t border-blue-100 bg-blue-50 px-4 py-3">
                <button type="button" @click="savePdf('labels')" class="h-11 rounded-xl bg-blue-600 text-sm font-semibold text-white">{{ __('Labels PDF') }}</button>
                <button type="button" @click="savePdf('list')" class="h-11 rounded-xl border border-blue-600 bg-white text-sm font-semibold text-blue-700">{{ __('List PDF') }}</button>
            </div>
            <div x-show="open === b.id" x-cloak class="border-t border-gray-100 bg-gray-50 px-4 py-2">
                <template x-for="s in (orders[b.id] || [])" :key="s.order_no">
                    <div class="flex items-center justify-between py-1">
                        <span class="min-w-0 text-sm"><b class="font-mono" x-text="s.barcode"></b> <span x-show="s.renewed" class="rounded-full bg-orange-100 px-2 py-0.5 text-xs font-semibold text-orange-800">{{ __('New label · order changed') }}</span> <span class="text-gray-800" x-text="s.name"></span> <span class="text-gray-500" x-show="s.cn" x-text="'CN ' + s.cn"></span></span>
                        {{-- A phone that cannot reach the printer: the tap itself saves this one label as a PDF. --}}
                        <button type="button" @click="pdfMode ? onePdf(s) : printOne(s)" :disabled="busy" class="h-8 shrink-0 rounded-lg border border-blue-600 px-3 text-xs font-semibold text-blue-700" x-text="pdfMode ? @js(__('Label PDF')) : @js(__('Print label'))"></button>
                    </div>
                </template>
                <p x-show="!(orders[b.id] || []).length" class="text-sm text-gray-500">{{ __('Loading…') }}</p>
                <p x-show="(orders[b.id] || []).length" class="pt-1 text-xs text-gray-500">{{ __('Each button prints that one parcel only.') }}</p>
            </div>
            </div>
        </template>
        <p x-show="!recent.length" class="px-4 py-3 text-sm text-gray-500">{{ $isToday ? __('No batch yet today.') : __('No batch on this day.') }}</p>
    </div>
    {{-- Printer test moved here from the packer's page (owner 2026-11-29): only needed when a printer acts up. --}}
    <p class="text-center text-sm"><a href="{{ route('packaging.printer-test') }}" class="text-gray-500 underline">{{ __('Printer not working? Printer test') }}</a></p>
</div>

@include('packaging._direct-print')
<script>
function station() {
    const url = @js(route('packaging.station-batch')), csrf = @js(csrf_token()), store = @js($store);
    return {
        picked: @js($selected->map(fn ($no, $id) => ['id' => $id, 'no' => $no])->values()),
        st: {}, busy: false, pdfMode: !IqsPrint.canPrint, ready: null, choices: [], oneReady: null, open: null, orders: {}, msg: '', bad: false, next: @js(count($next['ids'])), recent: @js($recent),
        init() {
            const up = () => { this.st = IqsPrint.status(); }; up(); window.addEventListener('iqs-printers', up); setInterval(up, 3000);
            // The screen stays on while this page is open (a sleeping phone drops Bluetooth).
            const awake = () => { if (document.visibilityState === 'visible') navigator.wakeLock?.request('screen').catch(() => {}); };
            awake(); document.addEventListener('visibilitychange', awake);
        },
        async disconnect(key) { this.busy = true; await IqsPrint.disconnect(key); this.say(@js(__('Disconnected. Tap Connect to use a printer again.'))); this.st = IqsPrint.status(); this.busy = false; },
        say(t, bad = false) { this.msg = t; this.bad = bad; },
        fail(e) { this.say(e.name === 'NotFoundError' ? @js(__('No printer chosen. Is it on (and its cable in)?')) : (e.message || String(e)), true); },
        async connect(key, change) {
            this.busy = true;
            try { key === 'sticker' ? await IqsPrint.connectSticker(change) : await IqsPrint.connectReceipt(change); this.say(@js(__('Connected.'))); } catch (e) { this.fail(e); }
            this.st = IqsPrint.status(); this.busy = false;
        },
        async load(batch, orders) {
            const r = await fetch(url, { method: 'POST', headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(batch ? { batch } : (orders ? { orders } : {})) });
            if (!r.ok) throw new Error(@js(__('The CRM did not answer. Check the internet and try again.')));
            return r.json();
        },
        // orders: the ones ticked on the packer page (one batch of just those); none: the next batch in turn.
        async printNext(orders) {
            this.busy = true; this.say(@js(__('Making the batch…')));
            try {
                const b = await this.load(null, orders || null);
                if (orders) { this.picked = []; try { sessionStorage.removeItem('iqs.pack.picked'); } catch (e) {} history.replaceState(null, '', location.pathname); }
                if (!b.ok) { this.say(b.message, true); if (!orders) this.next = 0; this.busy = false; return; }
                this.recent.unshift({ id: b.id, batch_no: b.batch, orders: b.stickers.length }); this.next = b.next;
                if (this.pdfMode) { this.keep(b); this.busy = false; return; }
                await IqsPrint.printStickers(b.stickers, store, false, t => this.say(b.batch + ': ' + t));
                await IqsPrint.marked(b.printed, csrf);
                this.say(b.batch + ': ' + @js(__('labels done, printing the list…')));
                await IqsPrint.printReceipt(b.receipt, false, t => {});
                this.say(b.batch + ': ' + b.stickers.length + ' ' + @js(__('labels and the list printed. Pack them in Ongoing.')));
            } catch (e) { this.fail(e); }
            this.st = IqsPrint.status(); this.busy = false;
        },
        // PDF mode: hold the batch, then each tap saves one file. Saving does not mark the labels printed (only a real print does).
        keep(b, id = null) { this.ready = { id, batch: b.batch, labels: b.stickers, list: b.receipt, printed: b.printed }; this.say(b.batch + ': ' + @js(__('ready. Tap Labels PDF and List PDF to save them.'))); },
        savePdf(what) {
            const r = this.ready; if (!r) return;
            if (what === 'labels') IqsPrint.labelsPdf(r.labels, store, r.batch + '-labels.pdf'); // a saved PDF is not a printed label: no mark
            else IqsPrint.listPdf(r.list, r.batch + '-list.pdf');
        },
        async toggle(id) {
            this.open = this.open === id ? null : id;
            if (this.open && !this.orders[id]) { try { this.orders = { ...this.orders, [id]: (await this.load(id)).stickers }; } catch (e) { this.fail(e); } }
        },
        async findOne(code) {
            this.choices = []; this.oneReady = null;
            try {
                const r = await fetch(@js(route('packaging.station-label')), { method: 'POST', headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ code }) });
                if (!r.ok) throw new Error(@js(__('The CRM did not answer. Check the internet and try again.')));
                const j = await r.json();
                window.dispatchEvent(new CustomEvent('scan-result', { detail: { ok: j.ok, message: j.ok ? j.sticker.barcode : j.message } }));
                if (!j.ok) { this.choices = j.choices || []; this.say(j.message, !j.choices); return; }
                await this.printOne(j.sticker);
            } catch (e) { this.fail(e); }
        },
        // One label as a PDF file, from the tap itself (the shop name lives in this script, not in the page's data).
        onePdf(s) { IqsPrint.labelsPdf([s], store, s.barcode + '-label.pdf'); this.say(s.barcode + ': ' + @js(__('label saved as a PDF.'))); },
        // One label: the printer (or, on an iPhone, a PDF button). Not marked printed again: it was printed before.
        async printOne(s) {
            if (this.pdfMode) { this.oneReady = s; this.say(s.barcode + ': ' + @js(__('ready. Tap Label PDF to save it.'))); return; }
            this.busy = true;
            try { await IqsPrint.printStickers([s], store, false, t => {}); this.say(s.barcode + ': ' + @js(__('label printed again.'))); } catch (e) { this.fail(e); }
            this.st = IqsPrint.status(); this.busy = false;
        },
        async again(id, what) {
            this.busy = true;
            try {
                const b = await this.load(id);
                if (this.pdfMode) { this.keep(b, id); this.busy = false; return; }
                if (what === 'stickers') { await IqsPrint.printStickers(b.stickers, store, false, t => this.say(b.batch + ': ' + t)); await IqsPrint.marked(b.printed, csrf); }
                else await IqsPrint.printReceipt(b.receipt, false, t => {});
                this.say(b.batch + ': ' + @js(__('printed again.')));
            } catch (e) { this.fail(e); }
            this.st = IqsPrint.status(); this.busy = false;
        },
    };
}
</script>
</x-layouts.app>
