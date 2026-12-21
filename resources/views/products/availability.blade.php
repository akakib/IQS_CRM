@php
    $tabs = [
        'out_of_stock' => [__('Out of stock'), request()->fullUrlWithQuery(['status' => 'out_of_stock', 'page' => null]), $counts['out_of_stock'] ?? 0],
        'backorder' => [__('Pre-order'), request()->fullUrlWithQuery(['status' => 'backorder', 'page' => null]), $counts['backorder'] ?? 0],
        'review' => [__('Review due'), request()->fullUrlWithQuery(['status' => 'review', 'page' => null]), $reviewDue],
        'in_stock' => [__('In stock'), request()->fullUrlWithQuery(['status' => 'in_stock', 'page' => null]), $counts['in_stock'] ?? 0],
    ];
    $color = ['in_stock' => 'green', 'backorder' => 'amber', 'out_of_stock' => 'red'];
@endphp

<x-layouts.app :heading="__('Stock status')">
    <x-products.subnav active="availability" />

    <p class="mb-3 text-sm text-gray-500">{{ __('Out of stock hides the item from order entry and the website. Pre-order stays sellable (the website shows it as pre-order, with its delivery days) and orders wait until stock arrives.') }}</p>

    <x-tabs :tabs="$tabs" :active="$status" />

    <x-list.filter-bar :list="$list" :action="route('products.availability')" :placeholder="__('Search name or SKU')" :results="$variants" :noun="[__('item'), __('items')]">
        <input type="hidden" name="status" value="{{ $status }}">
    </x-list.filter-bar>

    @if ($variants->isEmpty())
        <x-empty-state :message="__('Nothing here.')" />
    @else
        <x-list.selectable :ids="$variants->pluck('id')" persist="availability">
            <x-list.table>
                <x-slot:head>
                    <th class="w-8"></th>
                    <th>{{ __('Product') }}</th>
                    <th>SKU</th>
                    <th>{{ __('Status') }}</th>
                    <th><x-list.sort :list="$list" column="expected_restock_date">{{ __('Expected') }}</x-list.sort></th>
                    @if ($status === 'backorder')<th>{{ __('Delivery days') }}</th>@endif
                    <th><x-list.sort :list="$list" column="oos_marked_at">{{ __('Marked') }}</x-list.sort></th>
                    <th>{{ __('Last change') }}</th>
                </x-slot:head>
                @foreach ($variants as $v)
                    <tr>
                        <td><x-list.check :id="$v->id" /></td>
                        <td class="font-medium text-gray-800"><span class="flex items-center gap-3"><x-product-thumb :src="$v->product?->image_url" /><span>{{ \App\Support\Units::itemName($v->product?->name, $v->name) }}</span></span></td>
                        <td class="font-mono text-xs text-gray-600">{{ $v->sku }}</td>
                        <td><x-badge :color="$color[$v->availability_status]">{{ $v->availabilityLabel() }}</x-badge></td>
                        <td @class(['text-gray-600', 'font-medium text-red-600' => $v->expected_restock_date?->isPast()])>{{ $v->expected_restock_date?->format('d M Y') ?? '-' }}</td>
                        @if ($status === 'backorder')<td class="text-gray-600">{{ $v->preorder_days ?? __(':d (default)', ['d' => \App\Models\ProductVariant::DEFAULT_PREORDER_DAYS]) }}</td>@endif
                        <td class="text-xs text-gray-500">{{ $v->oos_marked_at ? $v->oos_marked_at->format('d M, g:i A').' · '.($v->markedBy?->name ?? '') : '-' }}</td>
                        @php $lc = $last[$v->id] ?? null; @endphp
                        <td class="text-xs text-gray-500">@if ($lc){{ $lc['why'] }} · {{ $lc['who'] ?? '-' }}<br>{{ $lc['at']->format('d M, g:i A') }}@else-@endif</td>
                    </tr>
                @endforeach
            </x-list.table>
            <x-list.cards>
                @foreach ($variants as $v)
                    <x-record-card :title="\App\Support\Units::itemName($v->product?->name, $v->name)" :subtitle="$v->sku" :image="$v->product?->image_url">
                        <x-slot:badge><div class="flex items-center gap-2"><x-badge :color="$color[$v->availability_status]">{{ $v->availabilityLabel() }}</x-badge><x-list.check :id="$v->id" /></div></x-slot:badge>
                        @php $lc = $last[$v->id] ?? null; @endphp
                        <x-slot:footer>{{ $v->availability_status === 'backorder' ? __('Delivery :d days', ['d' => $v->preorder_days ?? \App\Models\ProductVariant::DEFAULT_PREORDER_DAYS]).' · ' : '' }}{{ $v->expected_restock_date ? __('Expected :d', ['d' => $v->expected_restock_date->format('d M Y')]).' · ' : '' }}{{ $lc ? __('Last change: :w · :p · :t', ['w' => $lc['why'], 'p' => $lc['who'] ?? '-', 't' => $lc['at']->format('d M, g:i A')]) : '' }}</x-slot:footer>
                    </x-record-card>
                @endforeach
            </x-list.cards>

            <x-slot:actions>
                <form method="POST" action="{{ route('products.availability.update') }}" class="flex flex-wrap items-center gap-2" x-data="{ s: @js(old('status')) }">
                    @csrf
                    <x-list.selected-inputs />
                    <input type="hidden" name="status" :value="s">
                    @foreach (['in_stock' => __('In stock'), 'backorder' => __('Pre-order'), 'out_of_stock' => __('Out of stock')] as $key => $label)
                        <button type="button" @click="s = @js($key)" class="rounded-lg px-2.5 py-1 text-xs" :class="s === @js($key) ? 'bg-white text-gray-900' : 'bg-white/10'">{{ $label }}</button>
                    @endforeach
                    <div x-show="s && s !== 'in_stock'" class="text-gray-900"><x-date-input name="expected_restock_date" :min="now()->toDateString()" :placeholder="__('Expected restock date')" size="sm" /></div>
                    <label x-show="s === 'backorder'" class="flex items-center gap-1.5 text-xs">{{ __('Delivery days (website)') }}
                        <input type="text" name="preorder_days" value="{{ old('preorder_days') }}" maxlength="10" placeholder="7-10" class="h-[30px] w-20 rounded-lg border border-gray-300 bg-white px-2 text-sm text-gray-900 placeholder:text-gray-400 focus:border-primary focus:outline-none">
                    </label>
                    <button type="submit" :disabled="!s" class="rounded-lg bg-green-700 px-3 py-1.5 text-xs font-medium hover:bg-green-600 disabled:opacity-40">{{ __('Apply') }}</button>
                </form>
            </x-slot:actions>
        </x-list.selectable>
        <div class="mt-4">{{ $variants->links() }}</div>
    @endif
</x-layouts.app>
