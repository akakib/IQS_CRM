{{-- One sale sent in parts (SplitDelivery): every part links to the first order. One small query, an index on split_of_id.
     <x-split-parts :order="$order" class="mb-3" /> --}}
@props(['order'])

@php
    $splitRoot = $order->split_of_id ?: $order->id;
    $splitParts = \Illuminate\Support\Facades\DB::table('orders')->where(fn ($q) => $q->where('id', $splitRoot)->orWhere('split_of_id', $splitRoot))
        ->orderBy('id')->get(['id', 'order_no', 'status_id', 'split_of_id']);
@endphp

@if ($splitParts->count() > 1)
    <div {{ $attributes->merge(['class' => 'flex flex-wrap items-center gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2 text-sm']) }}>
        <span class="font-medium text-gray-600">{{ __('Sent in parts:') }}</span>
        @foreach ($splitParts as $p)
            <a href="{{ route('orders.show', $p->id) }}" class="rounded-lg border px-2 py-0.5 text-xs {{ $p->id === $order->id ? 'border-primary bg-primary/10 font-semibold text-primary' : 'border-gray-300 text-gray-700 hover:bg-gray-50' }}">
                {{ $p->order_no }} · {{ $p->split_of_id ? __('rest') : __('first') }} · {{ \App\Models\OrderStatus::map()[$p->status_id]['name'] ?? '' }}</a>
        @endforeach
    </div>
@endif
