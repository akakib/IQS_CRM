{{-- Who delivers this order: the courier, or our own rider (Own delivery, owner 2026-12-23). An own delivery says so to
     everyone, so nobody looks for a CN. It is changed here (OwnDelivery::choose): before the order has a parcel by a
     manager or the moderator who holds it; after booking, while the parcel is still with us, by the rule of Booked by
     mistake (OwnDelivery::mayChange). A booked order gets its new parcel and label at once. One button for each other
     way to deliver (OwnDelivery::choices), so another courier later is one more button.
     <x-delivery-by :order="$order" /> --}}
@props(['order'])

@php
    $service = app(\App\Services\Courier\OwnDelivery::class);
    $own = $order->delivery_by === \App\Services\Courier\OwnDelivery::COURIER;
    $status = \App\Models\OrderStatus::map()[$order->status_id];
    $open = ! $status['final'] && $status['key'] !== 'cancelled';
    $booked = (bool) $order->active_shipment_id;
    $may = $open && auth()->user() && $service->mayChange($order, auth()->user());
    $others = $may ? collect(\App\Services\Courier\OwnDelivery::choices())->except($order->delivery_by)
        ->filter(fn ($label, $key) => ! $service->changeRefusal($order, $key)) : collect();
    $refusal = $may && $own && $others->isEmpty() ? $service->changeRefusal($order) : null;
    $cn = $booked && ! $own ? DB::table('shipments')->where('id', $order->active_shipment_id)->value('consignment_id') : null;
@endphp

@if ($own || $others->isNotEmpty())
    <div {{ $attributes->class(['flex flex-col gap-2 rounded-xl border px-4 text-sm sm:flex-row sm:items-center sm:gap-3', 'py-3' => $own, 'py-2 text-xs' => ! $own, 'border-amber-200 bg-amber-50 text-amber-900' => $own, 'border-gray-200 bg-white text-gray-700' => ! $own]) }}>
        <div class="min-w-0 sm:flex-1">
        <p>
            @if ($own)
                <b>{{ __('Own delivery') }}:</b> {{ __('our own rider takes this order. Nothing is booked at the courier.') }}
                @if (auth()->user()?->can('orders.own_delivery'))<a href="{{ route('own-delivery.index') }}" class="underline">{{ __('Open Own delivery') }}</a>@endif
            @elseif ($booked)
                {{ __('Booked at the courier (CN :cn). Customer near the shop? Our own rider can take it instead.', ['cn' => $cn ?? '-']) }}
            @else
                {{ __('Goes with the courier. Customer near the shop? Our own rider can take it.') }}
            @endif
        </p>
        {{-- Why it cannot be changed now: under the line, so it never squeezes it in a narrow panel. --}}
        @if ($refusal)
            <p class="mt-1 text-xs">{{ $refusal }}</p>
        @endif
        </div>
        @foreach ($others as $key => $label)
            @php
                $toOwn = $key === \App\Services\Courier\OwnDelivery::COURIER;
                $verb = $toOwn ? __('Own delivery') : __('Send with the courier');
                $message = match (true) {
                    $toOwn && $booked => __('Only while the parcel is still with us. The order gets an Own delivery label now, in place of the courier label. Its courier parcel (CN :cn) is closed here: delete it in the courier panel after this.', ['cn' => $cn ?? '-']),
                    $toOwn => __('When this order is confirmed nothing is booked at the courier. It is packed as usual, then given to our own rider on the Own delivery page.'),
                    $booked => __('The order is booked at the courier now and gets the courier label, in place of the Own delivery label.'),
                    default => __('When this order is confirmed it will be booked at the courier as usual.'),
                };
            @endphp
            <form method="POST" action="{{ route('orders.delivery-by', $order) }}" id="delivery-by-form-{{ $key }}" class="shrink-0">@csrf
                <input type="hidden" name="delivery_by" value="{{ $key }}">
                <x-button type="button" size="sm" variant="secondary" class="lockable" @click="$dispatch('open-confirm', { id: 'delivery-by-confirm-{{ $key }}', form: 'delivery-by-form-{{ $key }}', label: {{ \Illuminate\Support\Js::from($order->order_no) }} })">{{ $verb }}</x-button>
            </form>
            <x-confirm-modal :id="'delivery-by-confirm-'.$key" :verb="$verb" :danger="false" :message="$message" />
        @endforeach
    </div>
@endif
