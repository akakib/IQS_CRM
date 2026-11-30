{{-- Changes waiting for approval. Needs $order, $amendments, and <x-confirm-modal id="reject-confirm"> on the page. --}}
            @foreach ($amendments as $a)
                <div class="rounded-xl border border-amber-200 bg-amber-50 p-4">
                    <p class="text-sm font-medium text-amber-900">{{ __('Change waiting for approval') }} · {{ $a->reason }}</p>
                    <ul class="mt-1 list-inside list-disc text-sm text-amber-900">
                        @foreach (json_decode($a->changes, true) as $c)
                            <li>{{ match ($c['type']) {
                                'added' => __('Add :i ×:q', ['i' => $c['item'], 'q' => $c['to'] + 0]),
                                'removed' => __('Remove :i', ['i' => $c['item']]),
                                'qty' => __(':i ×:a → ×:b', ['i' => $c['item'], 'a' => $c['from'] + 0, 'b' => $c['to'] + 0]),
                                'price' => __(':i ৳:a → ৳:b', ['i' => $c['item'], 'a' => $c['from'], 'b' => $c['to']]),
                                default => __(':f: :a → :b', ['f' => str_replace(['ship_', '_'], ['', ' '], $c['item']), 'a' => $c['from'], 'b' => $c['to']]),
                            } }}</li>
                        @endforeach
                    </ul>
                    <p class="mt-1 text-xs text-amber-800">{{ __('Total changes by ৳:d · asked by :n', ['d' => $a->amount_diff, 'n' => $a->by]) }}</p>
                    @can('orders.approve')
                        <div class="mt-3 flex gap-2">
                            <form method="POST" action="{{ route('orders.amendments.decide', [$order, $a->id]) }}">@csrf<input type="hidden" name="decision" value="approve"><x-button size="sm">{{ __('Approve') }}</x-button></form>
                            <form method="POST" action="{{ route('orders.amendments.decide', [$order, $a->id]) }}" id="amend-reject-{{ $a->id }}">@csrf<input type="hidden" name="decision" value="reject"><x-button type="button" size="sm" variant="secondary" @click="$dispatch('open-confirm', { id: 'reject-confirm', form: 'amend-reject-{{ $a->id }}', label: {{ \Illuminate\Support\Js::from(__('this change')) }} })">{{ __('Reject') }}</x-button></form>
                        </div>
                    @endcan
                </div>
            @endforeach
