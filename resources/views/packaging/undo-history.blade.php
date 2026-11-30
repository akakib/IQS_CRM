{{-- Undo pack history (PackagingController::unpackedHistory): boxes opened and put back, the newest first. --}}
<x-layouts.app :heading="__('Undo pack history')">
    @if ($rows->isEmpty())
        <x-empty-state :message="__('No box has been opened yet.')" />
    @else
        <div class="divide-y divide-gray-100 rounded-2xl border border-gray-200 bg-white">
            @foreach ($rows as $r)
                <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 px-4 py-3">
                    <div class="min-w-0">
                        <p class="font-mono text-base font-semibold text-gray-900">{{ $r->order_no }}</p>
                        <p class="text-sm text-gray-500">{{ __('Put back by :n', ['n' => $r->by ?? '-']) }}</p>
                    </div>
                    <div class="text-right">
                        <x-badge color="gray">{{ __(\App\Models\OrderStatus::map()[$r->status_id]['name'] ?? '-') }}</x-badge>
                        <p class="mt-0.5 text-sm tabular-nums text-gray-500">{{ \Illuminate\Support\Carbon::parse($r->unpacked_at)->format('d M, g:i A') }}</p>
                    </div>
                </div>
            @endforeach
        </div>
        <div class="mt-3">{{ $rows->links() }}</div>
    @endif
</x-layouts.app>
