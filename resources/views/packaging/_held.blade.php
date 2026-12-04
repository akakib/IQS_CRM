{{-- Orders on hold in the shop (reached the packers, then held): the full page and the packer's page. --}}
            @forelse ($heldInShop as $h)
                <div class="rounded-xl border border-amber-300 bg-amber-50 p-4">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div class="min-w-0">
                            <p class="font-mono text-base font-bold text-gray-900">{{ $h->order_no }} @if ($h->label)<span class="text-sm font-medium text-gray-600">· {{ __('Label :l', ['l' => $h->label]) }}</span>@endif</p>
                            <p class="mt-0.5 text-sm font-medium text-amber-900">{{ $h->reason ? __($h->reason) : __('On hold') }}@if ($h->hold_expected_date) · {{ __('until :d', ['d' => \Illuminate\Support\Carbon::parse($h->hold_expected_date)->format('d M')]) }}@endif</p>
                            @if ($h->hold_note)<p class="mt-0.5 text-sm text-gray-700">“{{ \App\Support\Phone::hideIn($h->hold_note) }}”</p>@endif
                            {{-- The item the packer said is missing, and where the manager's decision stands. --}}
                            @foreach (($missingOf ?? collect())->get($h->id, collect()) as $m)
                                <p class="mt-1 text-sm text-gray-800"><span class="font-semibold text-red-700">{{ __('Missing') }}:</span> {{ $m->line ?: $m->product.($m->variant !== 'Default' ? ' · '.$m->variant : '') }}@if ($m->line_total !== null) <span class="font-medium text-gray-600">· ৳{{ number_format((float) $m->line_total, fmod((float) $m->line_total, 1) == 0 ? 0 : 2) }}</span>@endif
                                    {{-- The listed size a custom line came from: managers only, faint (owner 2026-12-04); the packer sees the amount only. --}}
                                    @if (($canManage ?? false) && ($from = \App\Support\Units::customFrom($m->custom_unit, $m->variant)))<span class="whitespace-nowrap text-xs text-gray-400">{{ __('from :s', ['s' => $from]) }}</span>@endif
                                    <span @class(['ml-1 whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-medium', 'bg-amber-100 text-amber-800' => $m->status === 'open', 'bg-red-100 text-red-800' => $m->status !== 'open' && $m->status !== 'dismissed', 'bg-gray-100 text-gray-700' => $m->status === 'dismissed'])>{{ ['open' => __('Waiting for manager'), 'marked_out_of_stock' => __('Out of stock'), 'marked_pre_order' => __('Pre-order'), 'dismissed' => __('Manager: it is there')][$m->status] ?? $m->status }}</span></p>
                            @endforeach
                        </div>
                        <span class="shrink-0 text-right text-xs text-gray-500">{{ $h->ship_district ?: '-' }}@if ($h->moderator)<br>{{ __('by :n', ['n' => $h->moderator]) }}@endif</span>
                    </div>
                    <p class="mt-2 text-xs font-semibold text-amber-900">{{ __('Set the parcel aside with its label. Do not send it.') }}</p>
                </div>
            @empty
                <div class="rounded-xl border border-dashed border-gray-300 bg-white p-10 text-center text-sm text-gray-500">{{ __('No order on hold in the shop.') }}</div>
            @endforelse
