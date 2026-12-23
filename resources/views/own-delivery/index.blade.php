@php
    $input = 'w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-primary focus:outline-none';
    $url = fn (string $t) => route('own-delivery.index', ['tab' => $t]);
    $tabs = [
        'waiting' => [__('Not packed yet'), $url('waiting'), (int) $counts->n_waiting],
        'ready' => [__('To give'), $url('ready'), (int) $counts->n_ready],
        'out' => [__('With the rider'), $url('out'), (int) $counts->n_out],
        'done' => [__('Finished'), $url('done')],
    ];
    $where = fn ($o) => implode(', ', array_filter([$o->ship_address, $o->ship_thana, $o->ship_district]));
@endphp

<x-layouts.app :heading="__('Own delivery')">
    <p class="mb-4 text-sm text-gray-500">{{ __('Orders our own rider takes, not the courier. Nothing is booked at Steadfast for them. Give a packed parcel to the rider here, and when he is back say what happened and type the cash he brought.') }}</p>

    <x-tabs :tabs="$tabs" :active="$tab" />

    @foreach (session('refused', []) as $line)<p class="mb-2 rounded-xl bg-red-50 px-3 py-2 text-sm text-red-800">{{ $line }}</p>@endforeach

    @if ($rows->isEmpty())
        <x-empty-state :message="match ($tab) {
            'waiting' => __('No own delivery is waiting to be packed. Choose Own delivery on New order, or on an order\'s page before it is confirmed.'),
            'ready' => __('No packed own delivery is waiting for a rider.'),
            'out' => __('No parcel is out with our own rider.'),
            default => __('No own delivery finished in the last 30 days.'),
        }" />
    @elseif ($tab === 'ready')
        {{-- Tick the parcels, name the rider, give. --}}
        <form method="POST" action="{{ route('own-delivery.give') }}" x-data="{ picked: [], riders: @js($riders), name: '', phone: '' }" class="space-y-3">
            @csrf
            <div class="space-y-2">
                @foreach ($rows as $o)
                    <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-gray-200 bg-white p-4 has-[:checked]:border-primary">
                        <input type="checkbox" name="order_ids[]" value="{{ $o->id }}" x-model="picked" class="mt-1 h-5 w-5 rounded border-gray-300 text-primary">
                        <span class="min-w-0 flex-1">
                            <span class="block text-sm font-medium text-gray-900"><a href="{{ route('orders.show', $o->id) }}" class="font-mono hover:underline">{{ $o->order_no }}</a> · {{ $o->ship_name }}</span>
                            <span class="block text-xs text-gray-500"><span class="font-mono">{{ $o->ship_phone }}</span> · {{ $where($o) }}</span>
                            <span class="block text-xs text-gray-500">{{ trans_choice(':count item|:count items', (int) $o->items, ['count' => (int) $o->items]) }}</span>
                        </span>
                        <span class="shrink-0 text-right"><span class="block text-xs text-gray-500">{{ __('To collect') }}</span><span class="text-lg font-semibold tabular-nums text-gray-900">৳{{ number_format((float) $o->cod_amount) }}</span></span>
                    </label>
                @endforeach
            </div>
            <div class="rounded-xl border border-gray-200 bg-white p-4">
                <p class="mb-2 text-sm font-medium text-gray-700">{{ __('Which rider takes them?') }}</p>
                <div class="mb-3 flex flex-wrap gap-2" x-show="riders.length">
                    <template x-for="r in riders" :key="r.name">
                        <button type="button" @click="name = r.name; phone = r.phone" class="rounded-full border px-3 py-1 text-xs" :class="name === r.name ? 'border-primary bg-primary text-white' : 'border-gray-300 text-gray-700'" x-text="r.name"></button>
                    </template>
                </div>
                <div class="grid gap-2 sm:grid-cols-2">
                    <input name="rider_name" x-model="name" maxlength="100" required placeholder="{{ __('Rider name') }}" class="{{ $input }}">
                    <input name="rider_phone" x-model="phone" inputmode="tel" maxlength="20" placeholder="{{ __('Rider phone') }}" class="{{ $input }}">
                </div>
                <div class="mt-3 flex flex-wrap items-center gap-3">
                    <x-button type="submit" x-bind:disabled="!picked.length || !name.trim()">{{ __('Give to the rider') }}</x-button>
                    <p class="text-xs text-gray-500" x-show="!picked.length">{{ __('Tick the parcels he takes.') }}</p>
                </div>
            </div>
        </form>
    @else
        @if ($tab === 'done' && $total)
            <p class="mb-3 text-sm text-gray-600">{{ __('Last 30 days') }}: {{ trans_choice(':count parcel|:count parcels', (int) $total->n, ['count' => (int) $total->n]) }} · {{ __('cash in') }} <b class="tabular-nums">৳{{ number_format((float) $total->cash) }}</b> · {{ __('paid to riders') }} <b class="tabular-nums">৳{{ number_format((float) $total->cost) }}</b></p>
        @endif
        <div class="space-y-2">
            @foreach ($rows as $o)
                @php($status = $statuses[$o->status_id])
                <div class="flex flex-col gap-3 rounded-xl border border-gray-200 bg-white p-4 sm:flex-row sm:items-center">
                    <div class="min-w-0 flex-1">
                        <p class="text-sm font-medium text-gray-900"><a href="{{ route('orders.show', $o->id) }}" class="font-mono hover:underline">{{ $o->order_no }}</a> · {{ $o->ship_name }}</p>
                        <p class="text-xs text-gray-500"><span class="font-mono">{{ $o->ship_phone }}</span> · {{ $where($o) }}</p>
                        <p class="mt-0.5 text-xs text-gray-500">
                            @if ($tab === 'waiting')
                                {{ __($status['name']) }}
                            @elseif ($tab === 'out')
                                {{ __('With :r', ['r' => trim(($o->own_rider_name ?: __('the rider')).' '.($o->own_rider_phone ?? ''))]) }}@if ($o->own_given_at) · {{ __('since :d', ['d' => \Illuminate\Support\Carbon::parse($o->own_given_at)->format('d M, g:i A')]) }}@endif
                            @else
                                {{ __($status['name']) }} · {{ \Illuminate\Support\Carbon::parse($o->final_at)->format('d M, g:i A') }}@if ($o->own_rider_name) · {{ __('rider :r', ['r' => $o->own_rider_name]) }}@endif @if ($o->done_by) · {{ __('by :n', ['n' => $o->done_by]) }}@endif @if ((float) $o->rider_cost > 0) · {{ __('rider paid ৳:c', ['c' => number_format((float) $o->rider_cost)]) }}@endif
                            @endif
                        </p>
                    </div>
                    <div class="shrink-0 sm:text-right">
                        <p class="text-xs text-gray-500">{{ $tab === 'done' ? __('Cash in') : __('To collect') }}</p>
                        <p class="text-lg font-semibold tabular-nums {{ $tab === 'done' && $status['key'] === 'returned' ? 'text-red-700' : 'text-gray-900' }}">৳{{ number_format((float) ($tab === 'done' ? $o->collected_amount : $o->cod_amount)) }}</p>
                    </div>
                    @if ($tab === 'out')
                        <x-button type="button" size="sm" @click="$dispatch('open-modal', 'own-done-{{ $o->id }}')">{{ __('Rider is back') }}</x-button>
                    @elseif ($tab === 'done' && in_array($status['key'], ['delivered', 'partial_delivered'], true))
                        <form method="POST" action="{{ route('own-delivery.undo', $o->id) }}" id="own-undo-{{ $o->id }}">@csrf
                            <x-button type="button" size="sm" variant="secondary" @click="$dispatch('open-confirm', { id: 'own-undo-confirm', form: 'own-undo-{{ $o->id }}', label: {{ \Illuminate\Support\Js::from($o->order_no.' · ৳'.number_format((float) $o->collected_amount)) }} })">{{ __('Undo') }}</x-button>
                        </form>
                    @endif
                </div>

                @if ($tab === 'out')
                    <x-modal :id="'own-done-'.$o->id" :title="__(':no: what happened?', ['no' => $o->order_no])" persistent>
                        <form method="POST" action="{{ route('own-delivery.finish', $o->id) }}" id="own-done-form-{{ $o->id }}" class="space-y-3" x-data="{ outcome: 'delivered', cash: '{{ (float) $o->cod_amount }}' }">
                            @csrf
                            <input type="hidden" name="outcome" :value="outcome">
                            <div class="grid grid-cols-3 gap-2">
                                @foreach (\App\Services\Courier\OwnDelivery::OUTCOMES as $key => $label)
                                    <button type="button" @click="outcome = '{{ $key }}'; cash = outcome === 'delivered' ? '{{ (float) $o->cod_amount }}' : ''" class="rounded-lg border px-2 py-2 text-sm font-medium"
                                        :class="outcome === '{{ $key }}' ? 'border-primary bg-primary text-white' : 'border-gray-300 text-gray-700'">{{ __($label) }}</button>
                                @endforeach
                            </div>
                            <label class="block text-sm font-medium text-gray-700" x-show="outcome !== 'returned'">{{ __('Cash the rider brought') }}
                                <input name="cash" type="number" step="0.01" min="0" x-model="cash" :disabled="outcome === 'returned'" class="{{ $input }} mt-1 tabular-nums">
                                <span class="mt-1 block text-xs font-normal text-gray-500">{{ __('The order says ৳:a to collect.', ['a' => number_format((float) $o->cod_amount)]) }} <span x-show="outcome === 'partial_delivered'">{{ __('The pieces that came back are received on Returns.') }}</span></span>
                            </label>
                            <div x-show="outcome === 'returned'" x-cloak>
                                <p class="mb-1 text-sm font-medium text-gray-700">{{ __('Why it came back') }}</p>
                                <x-simple-select name="reason_id" :options="$reasons" :value="null" :placeholder="__('Choose a reason')" full-width class="w-full" />
                                <p class="mt-1 text-xs text-gray-500">{{ __('No cash. Receive the pieces on Returns so they go back on the shelf.') }}</p>
                            </div>
                            <label class="block text-sm font-medium text-gray-700">{{ __('Paid to the rider for this trip (optional)') }}
                                <input name="rider_cost" type="number" step="0.01" min="0" class="{{ $input }} mt-1 tabular-nums" placeholder="0">
                                <span class="mt-1 block text-xs font-normal text-gray-500">{{ __('Counted as this order\'s delivery cost in the profit.') }}</span>
                            </label>
                            <label class="block text-sm font-medium text-gray-700">{{ __('Note') }}
                                <input name="note" maxlength="255" class="{{ $input }} mt-1" placeholder="{{ __('Needed when the cash is not the order\'s amount') }}">
                            </label>
                        </form>
                        <x-slot:footer>
                            <x-button type="button" variant="secondary" @click="$dispatch('close-modal', 'own-done-{{ $o->id }}')">{{ __('Cancel') }}</x-button>
                            <x-button type="submit" form="own-done-form-{{ $o->id }}">{{ __('Save') }}</x-button>
                        </x-slot:footer>
                    </x-modal>
                @endif
            @endforeach
        </div>
    @endif
    <div class="mt-4">{{ $rows->links() }}</div>

    <x-confirm-modal id="own-undo-confirm" :verb="__('Undo')" :message="__('The parcel goes back to With the rider and its cash is taken off. Use it only when it was marked by mistake.')" />
</x-layouts.app>
