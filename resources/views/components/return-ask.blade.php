{{-- The customer cancelled after the courier took the parcel (owner 2026-12-07): it cannot be cancelled here, so it
     is asked back. Before the ask: a button with a reason. After: a red banner until the parcel comes back or is
     delivered, with Told courier for managers.
     <x-return-ask :order="$order" /> (mode="banner" or mode="button" for one half, as Order Management places them) --}}
@props(['order', 'mode' => 'both'])

@php
    $desk = app(\App\Services\Orders\DeskService::class);
    $statusKey = \App\Models\OrderStatus::map()[$order->status_id]['key'] ?? null;
    $open = $order->return_asked_at && in_array($statusKey, ['handed_over', 'in_transit'], true);
@endphp

@if ($open && $mode !== 'button')
    @php
        $names = \Illuminate\Support\Facades\DB::table('users')->whereIn('id', array_filter([$order->return_asked_by, $order->courier_told_by]))->pluck('name', 'id');
        $cn = \Illuminate\Support\Facades\DB::table('shipments')->where('order_id', $order->id)->orderByDesc('id')->value('consignment_id');
    @endphp
    <div {{ $attributes->merge(['class' => 'mb-3 rounded-xl border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-900']) }}>
        <p class="font-semibold">{{ __('Return asked: the customer cancelled') }}</p>
        <p class="mt-0.5">{{ __(':by on :d. Why: :w', ['by' => $names[$order->return_asked_by] ?? '-', 'd' => $order->return_asked_at->format('d M, g:i A'), 'w' => $order->return_ask_reason]) }}</p>
        @if ($order->courier_told_at)
            <p class="mt-1 font-medium">{{ __('Steadfast told by :by on :d. It comes back through To Receive.', ['by' => $names[$order->courier_told_by] ?? '-', 'd' => $order->courier_told_at->format('d M, g:i A')]) }}</p>
        @else
            <p class="mt-1">{{ __('A manager asks Steadfast to return CN :cn, then presses Told courier.', ['cn' => $cn ?: '-']) }}</p>
            @can('orders.approve')
                <form method="POST" action="{{ route('orders.courier-told', $order) }}" class="mt-2" id="courier-told-{{ $order->id }}">
                    @csrf
                    <button type="button" class="lockable h-8 rounded-lg bg-red-600 px-3 text-xs font-semibold text-white hover:bg-red-700"
                        @click="$dispatch('open-confirm', { id: 'courier-told-confirm-{{ $order->id }}', form: 'courier-told-{{ $order->id }}', label: @js($order->order_no),
                            verb: @js(__('Yes, told')), message: @js(__('You asked Steadfast to return CN :cn?', ['cn' => $cn ?: '-'])), danger: false })">
                        {{ __('Told courier') }}
                    </button>
                </form>
                <x-confirm-modal :id="'courier-told-confirm-'.$order->id" :verb="__('Yes, told')" :danger="false" />
            @endcan
        @endif
    </div>
@elseif (! $open && $mode !== 'banner' && auth()->user()?->can('orders.edit') && $desk->canAskReturn($order))
    <div x-data="{ open: {{ $errors->has('why') && old('_return_ask') ? 'true' : 'false' }} }" {{ $attributes }}>
        <button type="button" @click="open = true" class="lockable h-8 rounded-lg border border-red-300 bg-white px-3 text-xs font-medium text-red-700 hover:bg-red-50">{{ __('Customer cancelled: ask courier to return') }}</button>
        <div x-show="open" x-cloak class="fixed inset-0 z-[90] flex items-end justify-center sm:items-center sm:px-4">
            <div class="absolute inset-0 bg-black/40" @click="open = false"></div>
            <form method="POST" action="{{ route('orders.return-ask', $order) }}" class="relative w-full max-w-md rounded-t-2xl bg-white p-5 shadow-xl sm:rounded-xl">
                @csrf
                <input type="hidden" name="_return_ask" value="1">
                <h3 class="text-base font-semibold text-gray-900">{{ __('Ask the courier to return :no?', ['no' => $order->order_no]) }}</h3>
                <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-gray-600">
                    <li>{{ __('The courier already has it, so it cannot be cancelled here.') }}</li>
                    <li>{{ __('The managers are told at once to ask Steadfast to return it.') }}</li>
                    <li>{{ __('When Steadfast cancels it, it comes back through To Receive.') }}</li>
                </ul>
                <label class="mt-3 block text-sm text-gray-700">{{ __('Why did the customer cancel?') }}
                    <textarea name="why" required minlength="5" maxlength="300" rows="2" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-primary focus:outline-none" placeholder="{{ __('e.g. customer bought it from another shop') }}">{{ old('_return_ask') ? old('why') : '' }}</textarea>
                </label>
                @if (old('_return_ask'))
                    @error('why')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                @endif
                <div class="mt-4 flex justify-end gap-2">
                    <button type="button" @click="open = false" class="h-8 rounded-lg border border-gray-300 px-4 text-sm text-gray-600 hover:bg-gray-50">{{ __('Keep it') }}</button>
                    <button class="h-8 rounded-lg bg-red-600 px-4 text-sm font-semibold text-white hover:bg-red-700">{{ __('Ask for return') }}</button>
                </div>
            </form>
        </div>
    </div>
@endif
