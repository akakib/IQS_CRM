{{-- Exchange or refund after delivery (AfterSaleService). On a delivered order: the button and its popup, and the
     cases already asked. On an exchange order: which order it replaces. <x-after-sale :order="$order" /> --}}
@props(['order'])

@php
    $user = auth()->user();
    $key = \App\Models\OrderStatus::map()[$order->status_id]['key'] ?? null;
    $canAsk = $user && $user->can('orders.edit') && in_array($key, \App\Services\Orders\AfterSaleService::STATES, true);
    // No query at all for an order that is neither delivered nor an exchange (most orders on the desk).
    $cases = ! in_array($key, \App\Services\Orders\AfterSaleService::STATES, true) ? collect() : \Illuminate\Support\Facades\DB::table('after_sales as a')->leftJoin('orders as x', 'x.id', '=', 'a.exchange_order_id')
        ->where('a.order_id', $order->id)->orderBy('a.id')->get(['a.id', 'a.kind', 'a.amount', 'a.status', 'a.item_back', 'a.received_at', 'a.exchange_order_id', 'x.order_no as exchange_no']);
    // Exchanges whose new parcel never reached the customer: their pieces can be asked for again.
    $undone = $cases->where('kind', 'exchange')->where('status', 'approved')->isEmpty() ? collect() : app(\App\Services\Orders\AfterSaleService::class)->undone($order->id)->pluck('id');
    // Delivered in part: the pieces that came back must be received first, so only kept pieces can be asked for.
    $waitsReturn = $key === 'partial_delivered' && ! $order->return_received_at;
    $parent = $order->exchange_of_id ? \Illuminate\Support\Facades\DB::table('orders')->where('id', $order->exchange_of_id)->value('order_no') : null;
@endphp

@if ($parent || $cases->isNotEmpty() || $canAsk)
    <div {{ $attributes }}>
        @if ($parent)
            <p class="rounded-lg bg-amber-50 px-3 py-1.5 text-xs font-medium text-amber-800">{{ __('Exchange for') }} <a href="{{ route('orders.show', $order->exchange_of_id) }}" class="font-mono underline">{{ $parent }}</a></p>
        @endif
        @foreach ($cases as $c)
            <p class="mt-1 text-xs text-gray-600">
                <span class="font-medium text-gray-800">{{ $c->kind === 'exchange' ? __('Exchange') : __('Refund ৳:a', ['a' => number_format((float) $c->amount)]) }}</span>
                · {{ ['pending' => __('waiting for a manager'), 'approved' => __('approved'), 'rejected' => __('not approved')][$c->status] }}
                @if ($c->exchange_no) · <a href="{{ route('orders.show', $c->exchange_order_id) }}" class="font-mono text-primary underline">{{ $c->exchange_no }}</a>@endif
                @if ($undone->contains($c->id)) · <span class="text-amber-700">{{ __('new parcel did not reach the customer: can be asked again') }}</span>
                @elseif ($c->status === 'approved' && $c->item_back === 'back') · {{ $c->received_at ? __('pieces back') : __('pieces not back yet') }}@endif
            </p>
        @endforeach

        @if ($canAsk && $waitsReturn)
            <p class="mt-2 text-right text-xs text-gray-500">{{ __('Exchange or refund: receive the returned pieces on Returns first.') }}</p>
        @elseif ($canAsk)
            @php
                $svc = app(\App\Services\Orders\AfterSaleService::class);
                $lines = collect($svc->openQty($order))->filter(fn ($l) => $l['open'] > 0);
                $refundable = $svc->refundable($order);
                $deliveryOpen = $svc->deliveryOpen($order);
                // From before T5 CRM: its line is not a product, so an exchange always waits to be given the real products.
                $standIn = $order->imported_at && $svc::hasStandInItem($order->id);
                $reopen = (int) old('as_order') === $order->id;
            @endphp
            <div x-data="{
                    open: @js($reopen), kind: @js(old('kind', '')), reason: @js(old('reason', 'problem')), back: @js(old('item_back', 'back')),
                    wePay: @js((bool) old('we_pay_delivery', true)), change: @js($standIn || (bool) old('change_items', false)), refundDelivery: @js((bool) old('refund_delivery', false)),
                    qty: @js(collect($lines)->map(fn ($l, $id) => $standIn ? (float) $l['open'] : (float) old('items.'.$id, 0))->all()),
                    worth: @js(old('worth', $standIn ? min(round((float) collect($lines)->sum(fn ($l) => $l['open'] * $l['exact']), 2), $refundable) : '')),
                    unit: @js(collect($lines)->map(fn ($l) => $l['exact'])->all()),
                    delivery: {{ $deliveryOpen ? (float) $order->delivery_charge : 0 }}, max: {{ $refundable }}, amount: @js(old('amount', '')), typed: @js(old('amount') !== null),
                    get value() { let v = 0; for (const id in this.qty) v += (parseFloat(this.qty[id]) || 0) * this.unit[id]; return Math.round(v * 100) / 100 },
                    get suggested() { return Math.min(this.max, Math.round((this.value + (this.refundDelivery ? this.delivery : 0)) * 100) / 100) },
                    money(n) { return Number(n).toLocaleString('en-US', { maximumFractionDigits: 2 }) },
                    pickReason(r) { this.reason = r; this.wePay = r === 'problem' },
                }" x-effect="if (! typed) amount = suggested || ''" class="mt-2 flex justify-end">
                <button type="button" @click="open = true" class="h-8 rounded-lg border border-primary/40 bg-white px-3 text-xs font-medium text-primary hover:bg-primary-soft">{{ __('Exchange or refund') }}</button>

                <div x-show="open" x-cloak class="fixed inset-0 z-[90] flex items-end justify-center sm:items-center sm:px-4">
                    <div class="absolute inset-0 bg-black/40" @click="open = false"></div>
                    <form method="POST" action="{{ route('after-sales.ask', $order) }}" class="relative max-h-[92vh] w-full max-w-lg overflow-y-auto rounded-t-2xl bg-white p-5 text-left shadow-xl sm:rounded-xl">
                        @csrf
                        <input type="hidden" name="as_order" value="{{ $order->id }}">
                        <input type="hidden" name="kind" :value="kind">
                        <h3 class="text-base font-semibold text-gray-900">{{ __('Exchange or refund for :no', ['no' => $order->order_no]) }}</h3>

                        @if ($errors->hasAny(['order', 'items', 'amount', 'note', 'kind']) && $reopen)
                            <div class="mt-2 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">
                                @foreach (['order', 'items', 'amount', 'note', 'kind'] as $f)
                                    @foreach ($errors->get($f) as $m)
                                        <p>{{ $m }}</p>
                                    @endforeach
                                @endforeach
                            </div>
                        @endif

                        {{-- Step 1: what kind --}}
                        <p class="mt-3 text-sm font-medium text-gray-700">{{ __('What does the customer get?') }}</p>
                        <div class="mt-1 grid grid-cols-2 gap-2">
                            <button type="button" @click="kind = 'exchange'" :class="kind === 'exchange' ? 'border-primary bg-primary-soft text-primary' : 'border-gray-300 text-gray-700'" class="rounded-lg border px-3 py-2 text-sm font-medium">{{ __('Exchange') }}<span class="block text-xs font-normal text-gray-500">{{ __('We send the pieces again') }}</span></button>
                            <button type="button" @click="kind = 'refund'" :class="kind === 'refund' ? 'border-primary bg-primary-soft text-primary' : 'border-gray-300 text-gray-700'" class="rounded-lg border px-3 py-2 text-sm font-medium">{{ __('Money back') }}<span class="block text-xs font-normal text-gray-500">{{ __('Refund, all or part') }}</span></button>
                        </div>

                        <div x-show="kind" x-cloak>
                            <p class="mt-4 text-sm font-medium text-gray-700">{{ __('Which pieces?') }}</p>
                            <div class="mt-1 divide-y divide-gray-100 rounded-lg border border-gray-200">
                                @forelse ($lines as $id => $l)
                                    @if ($standIn)
                                        {{-- From before T5 CRM: one line holds the whole parcel, so the pieces are said in taka. --}}
                                        @php($leftWorth = min(round($l['open'] * $l['exact'], 2), $refundable))
                                        <div class="px-3 py-2 text-sm">
                                            <p class="text-gray-800">{{ $l['name'] }} <span class="text-xs text-gray-500">· {{ __('৳:a left of this old parcel', ['a' => number_format($leftWorth, 2)]) }}</span></p>
                                            <input type="hidden" name="items[{{ $id }}]" value="{{ $l['open'] }}">
                                            <label x-show="kind === 'exchange'" class="mt-2 flex items-center gap-2 text-sm font-medium text-gray-700">{{ __('Price of what is exchanged (৳)') }}
                                                <input type="number" name="worth" x-model="worth" min="1" max="{{ $leftWorth }}" step="any" class="h-8 w-28 rounded-lg border border-gray-300 px-2 text-right text-sm tabular-nums focus:border-primary focus:outline-none">
                                            </label>
                                            <p x-show="kind === 'exchange'" class="mt-1 text-xs text-gray-500">{{ __('The old price had the delivery charge inside: type the price of the products only. Type less when only a part of the parcel is exchanged; the rest stays open.') }}</p>
                                            <p x-show="kind === 'refund'" x-cloak class="mt-1 text-xs text-gray-500">{{ __('Type below how much money goes back: that much of the old parcel is used up, the rest stays open.') }}</p>
                                        </div>
                                        @continue
                                    @endif
                                    <label class="flex items-center gap-3 px-3 py-2 text-sm">
                                        <span class="min-w-0 flex-1 text-gray-800">{{ $l['name'] }} <span class="text-xs text-gray-500">· ৳{{ number_format($l['unit'], 2) }} · {{ __('of :n', ['n' => $l['open'] + 0]) }}</span></span>
                                        <input type="number" name="items[{{ $id }}]" x-model="qty[{{ $id }}]" min="0" max="{{ $l['open'] }}" step="any" class="h-8 w-20 rounded-lg border border-gray-300 px-2 text-right text-sm tabular-nums focus:border-primary focus:outline-none">
                                    </label>
                                @empty
                                    <p class="px-3 py-2 text-sm text-gray-500">{{ __('Every piece was already exchanged or refunded.') }}</p>
                                @endforelse
                            </div>

                            <p class="mt-4 text-sm font-medium text-gray-700">{{ __('Why?') }}</p>
                            <input type="hidden" name="reason" :value="reason">
                            <div class="mt-1 flex flex-wrap gap-2">
                                @foreach (\App\Services\Orders\AfterSaleService::REASONS as $r => $label)
                                    <button type="button" @click="pickReason('{{ $r }}')" :class="reason === '{{ $r }}' ? 'border-primary bg-primary-soft text-primary' : 'border-gray-300 text-gray-700'" class="h-8 rounded-lg border px-3 text-xs font-medium">{{ __($label) }}</button>
                                @endforeach
                            </div>

                            <p class="mt-4 text-sm font-medium text-gray-700">{{ __('The old pieces') }}</p>
                            <input type="hidden" name="item_back" :value="back">
                            <div class="mt-1 flex flex-wrap gap-2">
                                <button type="button" @click="back = 'back'" :class="back === 'back' ? 'border-primary bg-primary-soft text-primary' : 'border-gray-300 text-gray-700'" class="h-8 rounded-lg border px-3 text-xs font-medium" x-text="kind === 'exchange' ? @js(__('Rider brings them back')) : @js(__('Customer sends them back'))"></button>
                                <button type="button" @click="back = 'kept'" :class="back === 'kept' ? 'border-primary bg-primary-soft text-primary' : 'border-gray-300 text-gray-700'" class="h-8 rounded-lg border px-3 text-xs font-medium">{{ __('Customer keeps them') }}</button>
                            </div>

                            <template x-if="kind === 'exchange'">
                                <div>
                                    <p class="mt-4 text-sm font-medium text-gray-700">{{ __('Delivery of the new parcel') }}</p>
                                    <input type="hidden" name="we_pay_delivery" :value="wePay ? 1 : 0">
                                    <div class="mt-1 flex flex-wrap gap-2">
                                        <button type="button" @click="wePay = true" :class="wePay ? 'border-primary bg-primary-soft text-primary' : 'border-gray-300 text-gray-700'" class="h-8 rounded-lg border px-3 text-xs font-medium">{{ __('Free for the customer') }}</button>
                                        <button type="button" @click="wePay = false" :class="! wePay ? 'border-primary bg-primary-soft text-primary' : 'border-gray-300 text-gray-700'" class="h-8 rounded-lg border px-3 text-xs font-medium">{{ __('Customer pays it') }}</button>
                                    </div>
                                    @if ($standIn)
                                        <input type="hidden" name="change_items" value="1">
                                        <p class="mt-4 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">{{ __('This order is from before T5 CRM, so its products are not known here. The new order waits in your Call tab: put the real products on it with Edit order, then confirm.') }}</p>
                                    @else
                                    <label class="mt-4 flex items-center gap-2 text-sm text-gray-700">
                                        <input type="checkbox" name="change_items" value="1" x-model="change" class="rounded border-gray-300 text-primary focus:ring-primary">
                                        {{ __('Customer wants a different item or size') }}
                                    </label>
                                    @endif
                                    <p x-show="! change" class="mt-2 text-xs text-gray-500">{{ __('A new order is made with the same pieces at the same price, paid by the exchange, so the customer pays only the delivery (or nothing). Once approved it is confirmed by itself and goes to booking and packaging: no call needed.') }}</p>
                                    @unless ($standIn)
                                        <p x-show="change" x-cloak class="mt-2 text-xs text-gray-500">{{ __('The new order waits in your Call tab: change the item or size on it, then confirm. The customer pays or gets back the difference.') }}</p>
                                    @endunless
                                </div>
                            </template>

                            <template x-if="kind === 'refund'">
                                <div>
                                    @if ($deliveryOpen)
                                        <label class="mt-4 flex items-center gap-2 text-sm text-gray-700">
                                            <input type="checkbox" name="refund_delivery" value="1" x-model="refundDelivery" class="rounded border-gray-300 text-primary focus:ring-primary">
                                            {{ __('Give back the delivery charge too (৳:d)', ['d' => number_format((float) $order->delivery_charge)]) }}
                                        </label>
                                    @endif
                                    <label class="mt-3 block text-sm font-medium text-gray-700">{{ __('Money back (৳)') }}
                                        <input type="number" name="amount" x-model="amount" @input="typed = true" min="1" :max="suggested" step="any" class="mt-1 h-10 w-full rounded-lg border border-gray-300 px-3 text-sm tabular-nums focus:border-primary focus:outline-none">
                                    </label>
                                    <p class="mt-1 text-xs text-gray-500">{{ __('At most ৳') }}<span x-text="money(suggested)"></span>{{ __(': what the customer paid for the pieces chosen') }}<span x-show="refundDelivery">{{ __(' and the delivery charge') }}</span>. {{ __('Less can be typed. Left on this order after earlier refunds and exchanges: ৳:m.', ['m' => number_format($refundable, 2)]) }}</p>
                                </div>
                            </template>

                            <label class="mt-4 block text-sm font-medium text-gray-700">{{ __('What happened?') }}
                                <textarea name="note" required minlength="3" maxlength="500" rows="2" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-primary focus:outline-none" placeholder="{{ __('e.g. 2 packets were broken, customer sent a photo') }}">{{ old('note') }}</textarea>
                            </label>
                            @cannot('orders.approve')
                                <p class="mt-2 text-xs text-gray-500">{{ __('A manager approves it; you are told the answer.') }}</p>
                            @endcannot
                        </div>

                        <div class="mt-4 flex justify-end gap-2">
                            <x-button type="button" variant="secondary" @click="open = false">{{ __('Close') }}</x-button>
                            <x-button x-bind:disabled="! kind">{{ $user->can('orders.approve') ? __('Approve and save') : __('Send to a manager') }}</x-button>
                        </div>
                    </form>
                </div>
            </div>
        @endif
    </div>
@endif
