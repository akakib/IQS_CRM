{{-- Packaging | Handover tabs on a computer (owner 2026-11-29, the Hisab Accounts tab look). The small number:
     Packaging = what is waiting (to pack + ongoing), Handover = parcels waiting for the rider. 2 small count queries. --}}
@props(['active'])
@php
    $user = auth()->user();
    ['sql' => $inQueue] = app(\App\Services\Packaging\PackingQueue::class)->sql($user);
    $packN = \Illuminate\Support\Facades\DB::table('orders as o')->whereRaw($inQueue)->count();
    $handN = \Illuminate\Support\Facades\DB::table('orders')->whereIn('status_id', \App\Models\OrderStatus::idsFor(['packed', 'ready_for_pickup']))->count();
    $tabs = [['packaging', __('Packaging'), route('packaging.index'), (int) $packN], ['handover', __('Handover'), route('handover.index'), $handN]];
@endphp
<div class="mb-4 hidden items-center gap-1 border-b border-gray-200 lg:flex">
    @foreach ($tabs as [$key, $label, $url, $n])
        <a href="{{ $url }}" @class(['-mb-px whitespace-nowrap border-b-2 px-3 py-2 text-sm font-medium transition-colors',
            'border-primary text-primary' => $active === $key, 'border-transparent text-gray-500 hover:text-gray-700' => $active !== $key])>{{ $label }}<sup class="ml-0.5 text-[11px] font-semibold tabular-nums">{{ $n }}</sup></a>
    @endforeach
</div>
