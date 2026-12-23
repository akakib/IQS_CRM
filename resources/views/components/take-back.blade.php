{{-- "Booked by mistake": a booked order goes back to Call. Shown only to
     someone allowed to do it (see DeskService::canTakeBack).
     <x-take-back :order="$order" /> --}}
@props(['order'])

@if (auth()->user() && app(\App\Services\Orders\DeskService::class)->canTakeBack($order, auth()->user()))
    {{-- Booked, then held for stock (owner 2026-12-22): the same step, said as what it is. --}}
    @php($heldBooked = app(\App\Services\Orders\DeskService::class)->heldWithBooking($order))
    <div x-data="{ open: false }" {{ $attributes }}>
        <button type="button" @click="open = true" class="lockable h-8 rounded-lg border border-red-300 bg-white px-3 text-xs font-medium text-red-700 hover:bg-red-50">{{ $heldBooked ? __('Take back booking') : __('Booked by mistake') }}</button>
        <div x-show="open" x-cloak class="fixed inset-0 z-[90] flex items-end justify-center sm:items-center sm:px-4">
            <div class="absolute inset-0 bg-black/40"></div>
            <form method="POST" action="{{ route('orders.take-back', $order) }}" class="relative w-full max-w-md rounded-t-2xl bg-white p-5 shadow-xl sm:rounded-xl">
                @csrf
                <h3 class="text-base font-semibold text-gray-900">{{ __('Take :no back to Call?', ['no' => $order->order_no]) }}</h3>
                <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-gray-600">
                    <li>{{ __('The label stops working, so it can never be packed or sent.') }}</li>
                    @unless ($order->delivery_by === 'own')<li>{{ __('Delete the parcel in the courier panel, then press Deleted on the order.') }}</li>@endunless
                    @if ($order->packer_id || $order->packed_at)
                        <li class="font-medium text-red-700">{{ __('A packer already started it: they are told to open the box and put the items back.') }}</li>
                    @endif
                    @unless ($order->delivery_by === 'own')<li>{{ __('It can be confirmed again only after the parcel is deleted.') }}</li>@endunless
                </ul>
                @if ($heldBooked)
                    <p class="mt-2 text-sm text-gray-600">{{ __('For a customer who wants the other items now, or cancels: after Deleted, Send available items now or Cancel on the order.') }}</p>
                @endif
                <label class="mt-3 block text-sm text-gray-700">{{ $heldBooked ? __('Why?') : __('What went wrong?') }}
                    <textarea name="why" required minlength="5" maxlength="300" rows="2" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-primary focus:outline-none" placeholder="{{ __('e.g. customer had not confirmed yet') }}"></textarea>
                </label>
                @error('why')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                <div class="mt-4 flex justify-end gap-2">
                    <button type="button" @click="open = false" class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('Keep it') }}</button>
                    <button class="rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white hover:bg-red-700">{{ __('Take back') }}</button>
                </div>
            </form>
        </div>
    </div>
@endif
