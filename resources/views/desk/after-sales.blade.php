{{-- Exchange and refund after delivery: approve what was asked, mark old pieces that came back (AfterSaleController). --}}
<x-layouts.app :heading="__('Exchange and refund')">
    <p class="mb-4 text-sm text-gray-500">{{ __('Asked from a delivered order (Exchange or refund). Exchange: a new order goes to the person who asked, paid by the exchange. Refund: it waits on Payments, Refunds to be given back or kept as credit.') }}</p>

    <x-tabs :tabs="[
        'waiting' => [__('Waiting for you'), route('after-sales.index', ['tab' => 'waiting']), $counts['waiting']],
        'back' => [__('Pieces to come back'), route('after-sales.index', ['tab' => 'back']), $counts['back']],
        'all' => [__('All'), route('after-sales.index', ['tab' => 'all'])],
    ]" :active="$tab" />

    @if ($rows->isEmpty())
        <x-empty-state :message="$tab === 'waiting' ? __('Nothing is waiting.') : ($tab === 'back' ? __('No pieces are waiting to come back.') : __('No exchange or refund yet.'))" />
    @else
        <div class="space-y-2">
            @foreach ($rows as $r)
                @php $lines = $items[$r->id] ?? collect(); @endphp
                <div class="rounded-xl border border-gray-200 bg-white p-4">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0">
                            <p class="text-sm font-semibold text-gray-900">
                                <a href="{{ route('orders.show', $r->order_id) }}" class="font-mono text-primary hover:underline">{{ $r->order_no }}</a>
                                · {{ $r->kind === 'exchange' ? __('Exchange') : __('Refund ৳:a', ['a' => number_format((float) $r->amount)]) }}
                                <span class="font-normal text-gray-500">· {{ $r->ship_name }}{{ $r->ship_district ? ', '.$r->ship_district : '' }}</span>
                            </p>
                            <p class="mt-1 text-sm text-gray-700">
                                {{ $lines->map(fn ($l) => $l->name_snapshot.' × '.((float) $l->qty + 0))->join(', ') ?: '-' }}@if ($r->refund_delivery), {{ __('delivery charge') }}@endif
                            </p>
                            <p class="mt-1 text-xs text-gray-500">
                                {{ __(\App\Services\Orders\AfterSaleService::REASONS[$r->reason]) }}
                                · {{ $r->item_back === 'back' ? __('old pieces come back') : __('customer keeps them') }}
                                @if ($r->kind === 'exchange') · {{ $r->we_pay_delivery ? __('delivery free for the customer') : __('customer pays delivery') }} · {{ __('worth ৳:a', ['a' => number_format((float) $r->amount)]) }}@endif
                            </p>
                            @if ($r->note)<p class="mt-1 text-sm text-gray-700">“{{ \App\Support\Phone::hideIn($r->note) }}”</p>@endif
                            <p class="mt-1 text-xs text-gray-500">
                                {{ __('Asked by :n', ['n' => $r->asker ?? '-']) }} · {{ \Illuminate\Support\Carbon::parse($r->created_at)->format('d M, g:i A') }}
                                @if ($r->status !== 'pending') · {{ $r->status === 'approved' ? __('Approved by :n', ['n' => $r->decider ?? '-']) : __('Not approved by :n', ['n' => $r->decider ?? '-']) }}@endif
                                @if ($r->exchange_no) · {{ __('new order') }} <a href="{{ route('orders.show', $r->exchange_order_id) }}" class="font-mono text-primary hover:underline">{{ $r->exchange_no }}</a>@if (in_array(\App\Models\OrderStatus::map()[$r->exchange_status_id]['key'] ?? null, ['cancelled', 'returned'], true)) <span class="text-amber-700">({{ __('did not reach the customer') }})</span>@endif @endif
                                @if ($r->received_at) · {{ __('pieces back :d', ['d' => \Illuminate\Support\Carbon::parse($r->received_at)->format('d M')]) }}@endif
                            </p>
                        </div>

                        @if ($r->status === 'pending')
                            <div class="flex w-full gap-2 sm:w-auto">
                                <form method="POST" action="{{ route('after-sales.decide', $r->id) }}" class="flex-1 sm:flex-none">
                                    @csrf
                                    <input type="hidden" name="approve" value="1">
                                    <x-button size="sm" class="w-full">{{ $r->kind === 'exchange' ? __('Approve: make the new order') : __('Approve the refund') }}</x-button>
                                </form>
                                <form method="POST" action="{{ route('after-sales.decide', $r->id) }}" class="flex-1 sm:flex-none">
                                    @csrf
                                    <input type="hidden" name="approve" value="0">
                                    <x-button size="sm" variant="secondary" class="w-full">{{ __('Not approved') }}</x-button>
                                </form>
                            </div>
                        @endif
                    </div>

                    @if ($r->status === 'approved' && $r->item_back === 'back' && ! $r->received_at)
                        <form method="POST" action="{{ route('after-sales.receive', $r->id) }}" class="mt-3 border-t border-gray-100 pt-3">
                            @csrf
                            @if (in_array(\App\Models\OrderStatus::map()[$r->exchange_status_id]['key'] ?? null, ['cancelled', 'returned'], true))
                                <p class="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">{{ __('The new parcel did not reach the customer, so nothing is awaited. Only if the old pieces still came back, count them here: their price is then owed to the customer (Payments, Refunds).') }}</p>
                            @else
                                <p class="text-xs font-medium text-gray-700">{{ __('Old pieces came back? Count them:') }}</p>
                            @endif
                            @foreach ($lines as $l)
                                <div class="mt-2 flex flex-wrap items-center gap-2 text-sm">
                                    <span class="min-w-0 flex-1 text-gray-800">{{ $l->name_snapshot }} <span class="text-xs text-gray-500">× {{ (float) $l->qty + 0 }}</span></span>
                                    <label class="flex items-center gap-1 text-xs text-gray-600">{{ __('Good') }}
                                        <input type="number" name="lines[{{ $l->id }}][good]" value="{{ (float) $l->qty + 0 }}" min="0" max="{{ (float) $l->qty }}" step="any" class="h-8 w-16 rounded-lg border border-gray-300 px-2 text-right text-sm tabular-nums focus:border-primary focus:outline-none">
                                    </label>
                                    <label class="flex items-center gap-1 text-xs text-gray-600">{{ __('Damaged') }}
                                        <input type="number" name="lines[{{ $l->id }}][damaged]" value="0" min="0" max="{{ (float) $l->qty }}" step="any" class="h-8 w-16 rounded-lg border border-gray-300 px-2 text-right text-sm tabular-nums focus:border-primary focus:outline-none">
                                    </label>
                                </div>
                            @endforeach
                            <div class="mt-2 flex justify-end"><x-button size="sm">{{ __('Save: good ones back on the shelf') }}</x-button></div>
                        </form>
                    @elseif ($r->received_at)
                        <p class="mt-2 text-xs text-gray-500">{{ $lines->map(fn ($l) => $l->name_snapshot.': '.__(':g good, :d damaged', ['g' => (float) $l->good_qty + 0, 'd' => (float) $l->damaged_qty + 0]))->join('; ') }}</p>
                    @endif
                </div>
            @endforeach
        </div>
        <div class="mt-4"><x-page-numbers :pages="$rows" /></div>
    @endif
</x-layouts.app>
