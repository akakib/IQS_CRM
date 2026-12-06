<x-layouts.app :heading="__('Missing-item reports')">
    <p class="mb-4 text-sm text-gray-500">{{ __('A packer said this item is out of stock, or someone asked to mark it out of stock. Out of stock needs a yes from two managers, or the owner alone; then it goes out of stock here and on the website, until then it still sells. Pre-order: it is coming. In stock: it is there; the request is closed and the orders held for it go back to packing by themselves.') }}</p>
    @php $approver = \App\Services\Packaging\StockIssueService::approves(auth()->user()); $owner = auth()->user()->isOwner(); @endphp

    @if ($reports->isEmpty())
        <x-empty-state :message="__('No open reports.')" />
    @endif

    <div class="space-y-3">
        @foreach ($reports as $r)
            <div class="rounded-xl border border-red-200 bg-white p-4" x-data="{ d: null }">
                <p class="flex items-center gap-3 font-medium text-gray-800"><x-product-thumb :src="$r->image_url" /><span>{{ $r->title }} <span class="font-mono text-xs text-gray-400">{{ $r->sku }} {{ $r->shelf_code ? '· '.$r->shelf_code : '' }}</span></span></p>
                <p class="text-xs text-gray-500">@if ($r->asked)<span class="font-medium text-red-700">{{ __('Stock out request') }}</span> · @endif{{ __('Reported by :n', ['n' => $r->reporter ?? '-']) }} · {{ \Illuminate\Support\Carbon::parse($r->created_at)->diffForHumans() }}{{ $r->order_no ? ' · '.$r->order_no : '' }}{{ $r->note ? ' · '.$r->note : '' }}</p>
                @if ($r->approved_by)
                    <p class="mt-2 inline-flex items-center rounded-full bg-amber-50 px-2.5 py-0.5 text-xs font-medium text-amber-800 ring-1 ring-amber-200">{{ __('Out of stock: 1 of 2 approved (:n)', ['n' => $r->approver ?? '-']) }}{{ (int) $r->approved_by === auth()->id() ? ' · '.__('waiting for another manager') : '' }}</p>
                @endif
                @can('products.availability')
                    <form method="POST" action="{{ route('packaging.issues.resolve', $r->id) }}" id="stock-issue-{{ $r->id }}" class="mt-3 flex flex-wrap items-center gap-2">
                        @csrf
                        <input type="hidden" name="decision" :value="d">
                        @foreach (array_filter(['out_of_stock' => $approver && (int) $r->approved_by !== auth()->id() ? ($owner ? __('Out of stock') : ($r->approved_by ? __('Out of stock (2nd yes)') : __('Out of stock (1st yes)'))) : null, 'backorder' => __('Pre-order'), 'dismiss' => __('In stock')]) as $key => $label)
                            <button type="button" @click="d = @js($key)" class="rounded-full border px-3 py-1 text-xs" :class="d === @js($key) ? 'border-primary bg-primary text-white' : 'border-gray-300 text-gray-600'">{{ $label }}</button>
                        @endforeach
                        <div x-show="d && d !== 'dismiss'"><x-date-input name="expected_restock_date" :min="now()->toDateString()" :placeholder="__('Expected date')" size="sm" /></div>
                        <x-button type="button" size="sm" x-bind:disabled="!d"
                            @click="d === 'dismiss' || (d === 'out_of_stock' && {{ $r->approved_by || $owner ? 'false' : 'true' }}) ? $el.closest('form').submit() : $dispatch('open-confirm', { id: 'stock-issue-confirm', form: 'stock-issue-{{ $r->id }}', label: {{ \Illuminate\Support\Js::from($r->product) }}, verb: d === 'backorder' ? {{ \Illuminate\Support\Js::from(__('Pre-order')) }} : {{ \Illuminate\Support\Js::from(__('Out of stock')) }} })">{{ __('Save') }}</x-button>
                    </form>
                @endcan
            </div>
        @endforeach
    </div>
    <x-confirm-modal id="stock-issue-confirm" :verb="__('Out of stock')" :message="__('Confirmed and booked orders with this item move to Hold. Orders not confirmed yet get the orange Stock out flag.')" />
</x-layouts.app>
