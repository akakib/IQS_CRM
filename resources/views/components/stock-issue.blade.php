{{-- An item of this order is out of stock or pre-order here (the website still took it). Orange, not red: the
     order goes through Verify and Call as usual, but it cannot be confirmed (go to packaging) until the item is
     changed (Edit order), or an admin allows it. The moderator may also hold it (no date needed for stock). The box
     only explains and asks the admin: Edit order, Hold and Cancel are the order's own buttons (one job, one button).
     edit: show the Edit order button here (the Desk moves it into this box, the fix for a missing item).
     <x-stock-issue :order="$order" :edit="true" /> --}}
@props(['order', 'short' => null, 'edit' => false])

@php
    $key = \App\Models\OrderStatus::map()[$order->status_id]['key'] ?? '';
    // The page may pass what it already read (one query less); else read here.
    $short ??= in_array($key, ['new', 'record_verified', 'no_answer', 'hold'], true) ? app(\App\Services\Orders\OrderService::class)->stockIssues($order) : [];
    $isAdmin = auth()->user()?->can('orders.approve');
    // Send what is here now, the rest later on a linked order (SplitDelivery): in Verify, Call or Hold, only when a
    // paid item is here beside the one that waits (owner 2026-12-20).
    $splitter = app(\App\Services\Orders\SplitDelivery::class);
    $splitWhy = $short && auth()->user()?->can('orders.edit') ? $splitter->refusal($order) : false;
    $splitLines = $splitWhy === null ? $splitter->lines($order) : null;
    // Said in words why it cannot be sent in part now, unless there is simply nothing to split.
    $splitWhy = $splitWhy && ! in_array($splitWhy, array_map('__', \App\Services\Orders\SplitDelivery::NOTHING), true) ? $splitWhy : null;
@endphp

@if ($short)
    <div x-data="{ ask: false, split: false }" {{ $attributes->merge(['class' => 'mb-3 rounded-xl border border-orange-300 bg-orange-50 px-4 py-3 text-sm text-orange-900']) }}>
        @php
            // The photos of the short items (one query, only when something is short).
            $shortImg = \Illuminate\Support\Facades\DB::table('order_items as i')->join('product_variants as v', 'v.id', '=', 'i.variant_id')->leftJoin('products as p', 'p.id', '=', 'v.product_id')
                ->where('i.order_id', $order->id)->whereIn('i.name_snapshot', array_keys($short))->pluck('p.image_url', 'i.name_snapshot');
        @endphp
        <p><b class="font-semibold">{{ in_array('out_of_stock', $short, true) ? __('Out of stock:') : __('Pre-order:') }}</b></p>
        <div class="mt-1 flex flex-wrap gap-1.5">
            @foreach ($short as $n => $s)
                <span class="inline-flex max-w-full items-center gap-1.5 rounded-lg border border-orange-200 bg-white py-0.5 pl-0.5 pr-2 text-xs"><x-product-thumb :src="$shortImg[$n] ?? null" size="sm" /><span class="min-w-0 truncate">{{ $n }}{{ $s === 'backorder' ? ' ('.__('pre-order').')' : '' }}</span></span>
            @endforeach
        </div>
        @if ($order->stock_waived_at)
            <p class="mt-1 font-medium">{{ $order->stock_waiver_note === \App\Services\Orders\StockArrival::NOTE ? __('Stock arrived for this order: it may be confirmed.') : __('An admin allowed it without stock: it may be confirmed.') }}</p>
        @else
            @if ($order->stock_waiver_requested_at)
                <p class="mt-2 rounded-lg bg-white px-3 py-2">{{ __('Asked an admin to send it without stock: ":w"', ['w' => $order->stock_waiver_note]) }} · {{ $order->stock_waiver_requested_at->diffForHumans() }}</p>
            @endif
            <div class="mt-2 flex flex-wrap gap-2">
                @if ($edit)
                    <button type="button" @click="$dispatch('open-order-edit')" class="lockable inline-flex items-center gap-1 rounded-lg border border-orange-400 bg-white px-3 py-2 text-xs font-semibold text-orange-900 ring-2 ring-orange-200 hover:bg-orange-100">
                        <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M16.86 4.49l2.65 2.65M4 20l1-4L16.5 4.5a1.87 1.87 0 012.65 2.65L7.65 18.65 4 20z"/></svg>
                        {{ __('Edit order') }}
                    </button>
                @endif
                @if ($splitLines)
                    <button type="button" @click="split = true" class="lockable rounded-lg border border-primary bg-primary px-3 py-2 text-xs font-semibold text-white hover:bg-primary-dark">{{ __('Send available items now') }}</button>
                @endif
                @if ($isAdmin)
                    <form method="POST" action="{{ route('orders.stock-waiver.decide', $order) }}">@csrf<input type="hidden" name="decision" value="allow">
                        <button class="rounded-lg border border-orange-400 bg-white px-3 py-2 text-xs font-semibold text-orange-900 hover:bg-orange-100">{{ __('Allow without stock') }}</button></form>
                    @if ($order->stock_waiver_requested_at)
                        <form method="POST" action="{{ route('orders.stock-waiver.decide', $order) }}">@csrf<input type="hidden" name="decision" value="refuse">
                            <button class="rounded-lg border border-orange-400 bg-white px-3 py-2 text-xs font-semibold text-orange-900 hover:bg-orange-100">{{ __('Refuse, stock needed') }}</button></form>
                    @endif
                @elseif (! $order->stock_waiver_requested_at)
                    <button type="button" @click="ask = ! ask" class="rounded-lg border border-orange-400 bg-white px-3 py-2 text-xs font-semibold text-orange-900 hover:bg-orange-100">{{ __('Ask admin: send without stock') }}</button>
                @endif
            </div>
            @if ($splitWhy)
                <p class="mt-2 text-xs">{{ __('Send available items now:') }} {{ $splitWhy }}</p>
            @endif
            @unless ($isAdmin)
                <form x-show="ask" x-cloak method="POST" action="{{ route('orders.stock-waiver', $order) }}" class="mt-2 space-y-2">
                    @csrf
                    <textarea name="why" required minlength="5" maxlength="300" rows="2" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-800 focus:border-primary focus:outline-none"
                        placeholder="{{ __('Why send it without stock? e.g. the item is on its way today') }}"></textarea>
                    <x-button size="sm">{{ __('Send to admin') }}</x-button>
                </form>
            @endunless
        @endif
        @if ($splitLines)
            {{-- On the body: a panel of the Desk would otherwise hold the fixed popup inside it. --}}
            <template x-teleport="body">
            <div x-show="split" x-cloak @keydown.escape.window="split = false" class="fixed inset-0 z-[90] flex items-center justify-center px-4 text-gray-800">
                <div class="absolute inset-0 bg-black/40" @click="split = false"></div>
                @php
                    $here = $splitLines->where('waits', false)->values();
                    $wait = $splitLines->where('waits', true)->values();
                    $qty = fn ($q) => rtrim(rtrim(number_format((float) $q, 3, '.', ''), '0'), '.');
                @endphp
                {{-- Now / Later: what the customer takes now. Starts as everything here goes now; what waits always waits. --}}
                <form method="POST" action="{{ route('orders.split', $order) }}" class="relative max-h-[90vh] w-full max-w-md overflow-y-auto rounded-xl bg-white p-5 shadow-xl"
                    x-data="{ later: [], prices: @js($here->mapWithKeys(fn ($l) => [$l->id => (float) $l->line_total])), wait: {{ (float) $wait->sum('line_total') }},
                        get now() { return Object.entries(this.prices).filter(([id]) => ! this.later.includes(+id)).reduce((a, [, p]) => a + p, 0) },
                        get rest() { return this.wait + Object.entries(this.prices).filter(([id]) => this.later.includes(+id)).reduce((a, [, p]) => a + p, 0) },
                        get paidNow() { return Object.entries(this.prices).some(([id, p]) => p > 0 && ! this.later.includes(+id)) },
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
                    <p class="mt-2 text-xs text-gray-500">{{ __('The parcel now keeps this order\'s delivery charge and is confirmed. The later parcel goes to Pre-order and is sent by itself when its stock comes, no call.') }}</p>
                    <p x-show="! paidNow" x-cloak class="mt-2 text-xs font-medium text-red-700">{{ __('Keep at least one item to send now.') }}</p>
                    <div class="mt-4 flex justify-end gap-2">
                        <button type="button" @click="split = false" class="h-8 rounded-lg border border-gray-300 px-4 text-sm text-gray-600 hover:bg-gray-50">{{ __('Cancel') }}</button>
                        <button :disabled="! paidNow" class="h-8 rounded-lg bg-primary px-4 text-sm font-semibold text-white hover:bg-primary-dark disabled:opacity-50">{{ __('Confirm and send') }}</button>
                    </div>
                </form>
            </div>
            </template>
        @endif
    </div>
@endif
