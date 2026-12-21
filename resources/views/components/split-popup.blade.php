{{-- The Now / Later popup of "Send available items now" (SplitDelivery). Opened by the parent's Alpine `split`.
     With something waiting for stock (the orange box) the later parcel follows that stock. With everything here
     (owner 2026-12-22: the customer takes some items now, the rest later) a date sends the later parcel on that day
     by itself; no date: it waits on hold until someone sends it.
     <div x-data="{ split: false }"><x-split-popup :order="$order" :lines="$lines" /></div> --}}
@props(['order', 'lines'])

{{-- On the body: a panel of the Desk would otherwise hold the fixed popup inside it. --}}

<template x-teleport="body">
<div x-show="split" x-cloak @keydown.escape.window="split = false" class="fixed inset-0 z-[90] flex items-center justify-center px-4 text-gray-800">
    <div class="absolute inset-0 bg-black/40" @click="split = false"></div>
    @php
        $here = $lines->where('waits', false)->values();
        $wait = $lines->where('waits', true)->values();
        $qty = fn ($q) => rtrim(rtrim(number_format((float) $q, 3, '.', ''), '0'), '.');
    @endphp
    {{-- Now / Later: what the customer takes now. Starts as everything here goes now; what waits always waits. --}}
    <form method="POST" action="{{ route('orders.split', $order) }}" class="relative max-h-[90vh] w-full max-w-md overflow-y-auto rounded-xl bg-white p-5 shadow-xl"
        x-data="{ later: [], prices: @js($here->mapWithKeys(fn ($l) => [$l->id => (float) $l->line_total])), wait: {{ (float) $wait->sum('line_total') }},
            get now() { return Object.entries(this.prices).filter(([id]) => ! this.later.includes(+id)).reduce((a, [, p]) => a + p, 0) },
            get rest() { return this.wait + Object.entries(this.prices).filter(([id]) => this.later.includes(+id)).reduce((a, [, p]) => a + p, 0) },
            get paidNow() { return Object.entries(this.prices).some(([id, p]) => p > 0 && ! this.later.includes(+id)) },
            get ok() { return this.paidNow && (this.wait > 0 || this.later.length > 0) },
            flip(id) { this.later = this.later.includes(id) ? this.later.filter(x => x !== id) : [...this.later, id] } }">
        @csrf
        <h3 class="text-sm font-semibold">{{ __('Send available items now') }}</h3>
        <p class="mt-1 text-xs text-gray-500">{{ __('What does the customer take now?') }}</p>
        <ul class="mt-3 space-y-1.5 text-sm">
            @foreach ($here as $l)
                <li class="flex items-center justify-between gap-3">
                    <span class="min-w-0"><span class="block truncate">{{ $l->name_snapshot }} × {{ $qty($l->qty) }}</span><span class="text-xs text-gray-500">{{ $l->free ? __('Free') : '৳'.number_format((float) $l->line_total) }}</span></span>
                    @if ($l->free)
                        <span class="shrink-0 text-xs text-gray-500">{{ __('Goes now') }}</span>
                    @else
                        <span class="inline-flex shrink-0 overflow-hidden rounded-full border border-gray-300 text-xs font-medium">
                            <button type="button" @click="later.includes({{ $l->id }}) && flip({{ $l->id }})" class="h-[30px] px-3" :class="later.includes({{ $l->id }}) ? 'bg-white text-gray-600' : 'bg-primary text-white'">{{ __('Now') }}</button>
                            <button type="button" @click="later.includes({{ $l->id }}) || flip({{ $l->id }})" class="h-[30px] px-3" :class="later.includes({{ $l->id }}) ? 'bg-orange-500 text-white' : 'bg-white text-gray-600'">{{ __('Later') }}</button>
                        </span>
                    @endif
                </li>
            @endforeach
            @foreach ($wait as $l)
                <li class="flex items-center justify-between gap-3">
                    <span class="min-w-0"><span class="block truncate">{{ $l->name_snapshot }} × {{ $qty($l->qty) }}</span><span class="text-xs text-gray-500">৳{{ number_format((float) $l->line_total) }} · {{ $l->availability_status === 'backorder' ? __('pre-order') : __('out of stock') }}</span></span>
                    <span class="shrink-0 rounded-full bg-orange-100 px-3 py-1 text-xs font-medium text-orange-800">{{ __('Later') }}</span>
                </li>
            @endforeach
        </ul>
        <template x-for="id in later" :key="id"><input type="hidden" name="later[]" :value="id"></template>
        <div class="mt-3 flex justify-between rounded-lg bg-gray-50 px-3 py-2 text-sm">
            <span>{{ __('Now') }} <b x-text="'৳' + Math.round(now).toLocaleString('en-IN')"></b></span>
            <span>{{ __('Later') }} <b x-text="'৳' + Math.round(rest).toLocaleString('en-IN')"></b></span>
        </div>
        <label class="mt-3 block text-xs font-medium text-gray-600">{{ __('Delivery charge for the later parcel (0 = free)') }}
            <input type="number" name="rest_delivery" value="0" min="0" max="2000" step="1" class="mt-1 h-[30px] w-32 rounded-lg border border-gray-300 px-2 text-sm focus:border-primary focus:outline-none">
        </label>
        @if ($wait->isEmpty())
            {{-- Everything is here: the customer says when. A date sends it that day by itself; none: someone sends it. --}}
            <label class="mt-3 block text-xs font-medium text-gray-600">{{ __('Send the later parcel on (optional)') }}
                <input type="date" name="rest_date" value="{{ old('rest_date') }}" min="{{ today()->addDay()->toDateString() }}" class="mt-1 h-[30px] w-40 rounded-lg border border-gray-300 bg-white px-2 text-sm focus:border-primary focus:outline-none">
            </label>
            <p class="mt-2 text-xs text-gray-500">{{ __('The parcel now keeps this order\'s delivery charge and is confirmed. The later parcel waits On hold: with a date it goes to booking by itself that day; without one it waits until someone sends it.') }}</p>
        @else
            <p class="mt-2 text-xs text-gray-500">{{ __('The parcel now keeps this order\'s delivery charge and is confirmed. The later parcel goes to Pre-order and is sent by itself when its stock comes, no call.') }}</p>
        @endif
        <p x-show="! paidNow" x-cloak class="mt-2 text-xs font-medium text-red-700">{{ __('Keep at least one item to send now.') }}</p>
        <p x-show="paidNow && ! ok" x-cloak class="mt-2 text-xs font-medium text-red-700">{{ __('Mark at least one item Later.') }}</p>
        <div class="mt-4 flex justify-end gap-2">
            <button type="button" @click="split = false" class="h-8 rounded-lg border border-gray-300 px-4 text-sm text-gray-600 hover:bg-gray-50">{{ __('Cancel') }}</button>
            <button :disabled="! ok" class="h-8 rounded-lg bg-primary px-4 text-sm font-semibold text-white hover:bg-primary-dark disabled:opacity-50">{{ __('Confirm and send') }}</button>
        </div>
    </form>
</div>
</template>
