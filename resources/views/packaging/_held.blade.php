{{-- Orders on hold in the shop (reached the packers, then held): the full page and the packer's page. --}}
            @forelse ($heldInShop as $h)
                @php
                    $godown = ($h->reason_key ?? null) === 'in_godown';
                    // How long on hold (owner 2026-12-04): minutes, hours, then days; more than 3 days turns the card red.
                    $mins = ($h->hold_since ?? null) ? (int) \Illuminate\Support\Carbon::parse($h->hold_since)->diffInMinutes(now(), true) : null;
                    $late = $mins !== null && $mins > 3 * 24 * 60;
                    $since = $mins === null ? null : match (true) {
                        $mins < 60 => __(':n min', ['n' => max(1, $mins)]),
                        $mins < 24 * 60 => __(':n h', ['n' => intdiv($mins, 60)]),
                        default => trans_choice(':count day|:count days', intdiv($mins, 24 * 60), ['count' => intdiv($mins, 24 * 60)]),
                    };
                @endphp
                {{-- In godown or shop (owner 2026-12-04): on top, blue (in stock, only to be brought), with the one button. --}}
                <div @class(['rounded-xl border p-4', 'border-2 border-red-500 bg-red-100' => $late, 'border-blue-300 bg-blue-50' => $godown && ! $late, 'border-amber-300 bg-amber-50' => ! $godown && ! $late])>
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div class="min-w-0">
                            <p class="font-mono text-base font-bold text-gray-900">@can('orders.view')<a href="{{ route('orders.show', $h->id) }}" class="underline decoration-dotted underline-offset-4 hover:text-primary">{{ $h->order_no }}</a>@else{{ $h->order_no }}@endcan @if ($h->label)<span class="text-sm font-medium text-gray-600">· {{ __('Label :l', ['l' => $h->label]) }}</span>@endif</p>
                            <p @class(['mt-0.5 text-sm font-medium', 'text-blue-900' => $godown, 'text-amber-900' => ! $godown])>{{ ($h->reason_key ?? null) === 'stock_out' ? __('Stock out') : ($h->reason ? __($h->reason) : __('On hold')) }}@if ($h->hold_expected_date) · {{ __('until :d', ['d' => \Illuminate\Support\Carbon::parse($h->hold_expected_date)->format('d M')]) }}@endif</p>
                            @if ($h->hold_note)<p class="mt-0.5 text-sm text-gray-700">“{{ \App\Support\Phone::hideIn($h->hold_note) }}”</p>@endif
                            {{-- The whole order (owner 2026-12-06): customer, every item, the amount. --}}
                            <p class="mt-1 text-sm text-gray-800"><span class="font-medium">{{ $h->ship_name ?: '-' }}</span>@if ($h->ship_thana || $h->ship_district)<span class="text-gray-500"> · {{ collect([$h->ship_thana, $h->ship_district])->filter()->join(', ') }}</span>@endif</p>
                            @php $its = ($itemsOf ?? collect())->get($h->id, collect()); @endphp
                            <ul class="mt-1 space-y-0.5 text-sm text-gray-700">
                                @foreach ($its->take(5) as $it)
                                    <li>{{ $it->name_snapshot }} <span class="text-gray-500">× {{ (float) $it->qty + 0 }} · ৳{{ number_format((float) $it->line_total) }}</span></li>
                                @endforeach
                                {{-- A big order stays a short card: the rest on the order page. --}}
                                @if ($its->count() > 5)<li class="text-xs font-medium text-gray-500">{{ __('+ :n more items', ['n' => $its->count() - 5]) }}</li>@endif
                            </ul>
                            <p class="mt-0.5 text-xs text-gray-600">{{ __('Total ৳:t · COD ৳:c', ['t' => number_format((float) $h->grand_total), 'c' => number_format((float) $h->cod_amount)]) }}</p>
                            {{-- The item the packer said is missing, and where the manager's decision stands. --}}
                            @foreach (($missingOf ?? collect())->get($h->id, collect()) as $m)
                                <p class="mt-1 text-sm text-gray-800">@if (in_array($m->status, ['elsewhere'], true))<span class="font-semibold text-blue-800">{{ __('Bring') }}:</span>@elseif ($m->status === 'damaged')<span class="font-semibold text-red-700">{{ __('Damaged or wrong') }}:</span>@else<span class="font-semibold text-red-700">{{ __('Missing') }}:</span>@endif {{ $m->line ?: $m->product.($m->variant !== 'Default' ? ' · '.$m->variant : '') }}@if ($m->line_total !== null) <span class="font-medium text-gray-600">· ৳{{ number_format((float) $m->line_total, fmod((float) $m->line_total, 1) == 0 ? 0 : 2) }}</span>@endif
                                    @if (! in_array($m->status, ['elsewhere', 'damaged'], true))<span @class(['ml-1 whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-medium', 'bg-amber-100 text-amber-800' => $m->status === 'open', 'bg-red-100 text-red-800' => $m->status !== 'open' && $m->status !== 'dismissed', 'bg-gray-100 text-gray-700' => $m->status === 'dismissed'])>{{ ['open' => __('Waiting for manager'), 'marked_out_of_stock' => __('Out of stock'), 'marked_pre_order' => __('Pre-order'), 'dismissed' => __('In stock')][$m->status] ?? $m->status }}</span>@endif</p>
                            @endforeach
                        </div>
                        <span class="shrink-0 text-right text-xs text-gray-500">@if ($since)<span @class(['mb-0.5 inline-block whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-semibold', 'bg-red-600 text-white' => $late, 'bg-white text-gray-700 ring-1 ring-gray-200' => ! $late])>{{ __('On hold :t', ['t' => $since]) }}</span><br>@endif{{ $h->ship_district ?: '-' }}@if ($h->moderator)<br>{{ __('by :n', ['n' => $h->moderator]) }}@endif</span>
                    </div>
                    @if ($godown && auth()->user()->can('packaging.create'))
                        <form method="POST" action="{{ route('packaging.brought', $h->id) }}" class="mt-3">
                            @csrf
                            <button class="lockable h-12 w-full rounded-xl bg-blue-600 text-base font-semibold text-white hover:bg-blue-700 lg:w-auto lg:px-8">{{ __('Item brought: pack now') }}</button>
                        </form>
                    @elseif (auth()->user()->can('orders.approve'))
                        {{-- A manager (owner 2026-12-06): back to packing for any reason, once the item is there. --}}
                        <form method="POST" action="{{ route('packaging.resume-held', $h->id) }}" class="mt-3">
                            @csrf
                            <button class="lockable h-8 w-full rounded-lg bg-primary px-4 text-sm font-semibold text-white hover:bg-primary/90 lg:w-auto">{{ __('Back to packing') }}</button>
                        </form>
                    @else
                        <p class="mt-2 text-xs font-semibold text-amber-900">{{ __('Set the parcel aside with its label. Do not send it.') }}</p>
                    @endif
                </div>
            @empty
                <div class="rounded-xl border border-dashed border-gray-300 bg-white p-10 text-center text-sm text-gray-500">{{ __('No order on hold in the shop.') }}</div>
            @endforelse
