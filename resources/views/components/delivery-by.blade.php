{{-- Who delivers this order: the courier, or our own rider (Own delivery, owner 2026-12-23). An own delivery says so to
     everyone, so nobody looks for a CN. A manager, or the moderator who holds the order (OwnDelivery::mayTouch), changes
     it here, only before the order has a parcel (OwnDelivery::changeRefusal).
     <x-delivery-by :order="$order" /> --}}
@props(['order'])

@php
    $own = $order->delivery_by === \App\Services\Courier\OwnDelivery::COURIER;
    $may = auth()->user() && app(\App\Services\Courier\OwnDelivery::class)->mayTouch($order, auth()->user());
    $refusal = $may ? app(\App\Services\Courier\OwnDelivery::class)->changeRefusal($order) : null;
    $status = \App\Models\OrderStatus::map()[$order->status_id];
    $open = ! $status['final'] && $status['key'] !== 'cancelled';
@endphp

@if ($own || ($may && $open && ! $refusal))
    <div {{ $attributes->class(['flex flex-col gap-2 rounded-xl border px-4 text-sm sm:flex-row sm:items-center sm:gap-3', 'py-3' => $own, 'py-2 text-xs' => ! $own, 'border-amber-200 bg-amber-50 text-amber-900' => $own, 'border-gray-200 bg-white text-gray-700' => ! $own]) }}>
        <p class="min-w-0 sm:flex-1">
            @if ($own)
                <b>{{ __('Own delivery') }}:</b> {{ __('our own rider takes this order. Nothing is booked at the courier.') }}
                @if ($may)<a href="{{ route('own-delivery.index') }}" class="underline">{{ __('Open Own delivery') }}</a>@endif
            @else
                {{ __('Goes with the courier. Customer near the shop? Our own rider can take it.') }}
            @endif
        </p>
        @if ($may && $open && ! $refusal)
            <form method="POST" action="{{ route('orders.delivery-by', $order) }}" id="delivery-by-form" class="shrink-0">@csrf
                <input type="hidden" name="delivery_by" value="{{ $own ? 'courier' : 'own' }}">
                <x-button type="button" size="sm" variant="secondary" class="lockable" @click="$dispatch('open-confirm', { id: 'delivery-by-confirm', form: 'delivery-by-form', label: {{ \Illuminate\Support\Js::from($order->order_no) }} })">{{ $own ? __('Send with the courier') : __('Own delivery') }}</x-button>
            </form>
            <x-confirm-modal id="delivery-by-confirm" :verb="$own ? __('Send with the courier') : __('Own delivery')" :danger="false"
                :message="$own ? __('When this order is confirmed it will be booked at the courier as usual.') : __('When this order is confirmed nothing is booked at the courier. It is packed as usual, then given to our own rider on the Own delivery page.')" />
        @elseif ($may && $own && $open && $refusal)
            <p class="text-xs">{{ $refusal }}</p>
        @endif
    </div>
@endif
