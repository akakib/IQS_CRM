{{-- Report as fake: orders a moderator reported as fake, for a manager or owner to decide (FakeReportController). --}}
<x-layouts.app :heading="__('Reported as fake')">
    <p class="mb-4 text-sm text-gray-500">{{ __('A moderator thinks these orders are fake. Fake: the order is cancelled and nobody loses points. Not fake: it goes back to its moderator.') }}</p>

    <x-card :title="__('Waiting for you')" class="mb-5">
        @forelse ($pending as $r)
            <div class="flex flex-wrap items-start justify-between gap-3 border-b border-gray-100 py-3 last:border-0">
                <div class="min-w-0">
                    <p class="text-sm font-semibold text-gray-900"><a href="{{ route('orders.show', $r->order_id) }}" class="font-mono text-primary hover:underline">{{ $r->order_no }}</a>
                        <span class="font-normal text-gray-500">· ৳{{ number_format((float) $r->grand_total) }} · {{ $r->ship_name }}{{ $r->ship_district ? ', '.$r->ship_district : '' }}</span></p>
                    @if ($r->note)<p class="mt-1 text-sm text-gray-700">“{{ \App\Support\Phone::hideIn($r->note) }}”</p>@endif
                    <p class="mt-1 text-xs text-gray-500">{{ __('Reported by :n', ['n' => $r->reporter ?? '-']) }} · {{ \Illuminate\Support\Carbon::parse($r->created_at)->format('d M, g:i A') }}</p>
                </div>
                <div class="flex w-full gap-2 sm:w-auto">
                    <form method="POST" action="{{ route('fake-reports.decide', $r->id) }}" id="fake-yes-{{ $r->id }}" class="flex-1 sm:flex-none">
                        @csrf
                        <input type="hidden" name="approve" value="1">
                        <x-button type="button" size="sm" variant="danger" class="w-full"
                            @click="$dispatch('open-confirm', { id: 'fake-confirm', form: 'fake-yes-{{ $r->id }}', label: {{ \Illuminate\Support\Js::from($r->order_no) }} })">{{ __('Fake: cancel it') }}</x-button>
                    </form>
                    <form method="POST" action="{{ route('fake-reports.decide', $r->id) }}" class="flex-1 sm:flex-none">
                        @csrf
                        <input type="hidden" name="approve" value="0">
                        <x-button size="sm" variant="secondary" class="w-full">{{ __('Not fake') }}</x-button>
                    </form>
                </div>
            </div>
        @empty
            <p class="py-4 text-center text-sm text-gray-500">{{ __('No order is waiting.') }}</p>
        @endforelse
    </x-card>

    @if ($recent->isNotEmpty())
        <x-card :title="__('Answered')">
            @foreach ($recent as $r)
                <p class="border-b border-gray-100 py-2 text-sm text-gray-700 last:border-0">
                    <a href="{{ route('orders.show', $r->order_id) }}" class="font-mono font-semibold text-primary hover:underline">{{ $r->order_no }}</a> · {{ $r->status === 'approved' ? __('Cancelled as fake') : __('Not fake') }}
                    <span class="text-gray-500">· {{ __('by :n', ['n' => $r->decider ?? '-']) }} · {{ \Illuminate\Support\Carbon::parse($r->decided_at)->format('d M, g:i A') }}</span>
                </p>
            @endforeach
        </x-card>
    @endif
    <x-confirm-modal id="fake-confirm" :verb="__('Cancel as fake')" :message="__('The order is cancelled as a fake order. Nobody loses points for it.')" />
</x-layouts.app>
