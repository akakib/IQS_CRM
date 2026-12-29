{{-- A packer's Stock (StockController::index, $simple): two tabs, Out of stock first, then In stock: a photo, the name
     and size, the selling price on the right (no counts: packers see the status only). Who may change stock ($canChange) taps a row to turn it the other way
     (in stock -> out of stock, out -> in); a product with more sizes lists them and asks: all sizes, or only this one. --}}
@php
    $tab = fn (string $key) => request()->fullUrlWithQuery(['show' => $key, 'page' => null]);
    $out = (int) $counts->out_n;
    $in = (int) $counts->all_n - $out; // Pre-order counts here: orders are still taken
@endphp
{{-- Stock status only (owner 2026-11-29): in stock or out, no counts. --}}
<x-layouts.app :heading="__('Stock status')">
    <div class="mb-3 grid grid-cols-2 gap-1 rounded-2xl bg-gray-200/70 p-1">
        <a href="{{ $tab('out') }}" @class(['rounded-xl py-3 text-center text-sm sm:text-base', 'bg-white font-semibold text-red-700 shadow-sm' => $show === 'out', 'text-gray-600' => $show !== 'out'])>{{ __('Out of stock') }}<br><b class="tabular-nums">{{ $out }}</b></a>
        <a href="{{ $tab('in') }}" @class(['rounded-xl py-3 text-center text-sm sm:text-base', 'bg-white font-semibold text-green-700 shadow-sm' => $show === 'in', 'text-gray-600' => $show !== 'in'])>{{ __('In stock') }}<br><b class="tabular-nums">{{ $in }}</b></a>
    </div>

    {{-- Category: picked once, it stays on the next visit until All categories or Clear (owner 2026-12-07). --}}
    <form method="GET" action="{{ route('products.stock') }}" class="mb-3 space-y-2" x-data @select-change="$nextTick(() => $root.submit())">
        <input type="hidden" name="show" value="{{ $show }}">
        <x-simple-select name="category" :options="['' => __('All categories')] + $categories" :value="(string) ($category ?? '')" :searchable="count($categories) > 8" full-width class="w-full" />
        <div class="flex gap-2">
            <input type="search" name="q" value="{{ $list->search }}" placeholder="{{ __('Search name or SKU') }}" class="h-11 min-w-0 flex-1 rounded-xl border border-gray-300 px-3 text-base">
            @if ($list->search !== '' || $category)<a href="{{ route('products.stock', ['show' => $show, 'category' => '']) }}" class="flex h-11 items-center rounded-xl border border-gray-300 px-3 text-sm text-gray-700">{{ __('Clear') }}</a>@endif
        </div>
    </form>

    @if ($variants->isEmpty())
        <x-empty-state :message="$show === 'out' ? __('Nothing is out of stock.') : __('Nothing here.')" />
    @else
        <div class="divide-y divide-gray-100 rounded-2xl border border-gray-200 bg-white"
            x-data="{
                pick: null, busy: false, error: '',
                async change(ids) {
                    this.busy = true; this.error = '';
                    try {
                        const r = await fetch(@js(route('products.availability.update')), { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify({ ids, status: this.pick.out ? 'in_stock' : 'out_of_stock', flash: true }) });
                        if (!r.ok) throw ((await r.json().catch(() => ({}))).message || 0);
                        location.reload();
                    } catch (e) { this.error = typeof e === 'string' ? e : @js(__('Not saved. Try again.')); this.busy = false; }
                },
                // My own request, not decided yet: taken back (the item came in again, or it was a mistake).
                async cancel(ids) {
                    this.busy = true; this.error = '';
                    try {
                        const r = await fetch(@js(route('products.stock.cancel-request')), { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify({ ids }) });
                        if (!r.ok) throw ((await r.json().catch(() => ({}))).message || 0);
                        location.reload();
                    } catch (e) { this.error = typeof e === 'string' ? e : @js(__('Not saved. Try again.')); this.busy = false; }
                },
            }">
            @foreach ($variants as $v)
                @php
                    $size = fn ($n) => $n && $n !== 'Default' ? $n : '';
                    $all = $canChange ? ($sizes[$v->product_id] ?? collect()) : collect();
                @endphp
                <{{ $canChange ? 'button type=button' : 'div' }} @if ($canChange)
                    @click="pick = { id: {{ $v->id }}, name: @js($v->product->name ?? '-'), size: @js($size($v->name)), out: @js($v->availability_status === 'out_of_stock'), pre: @js($v->availability_status === 'backorder'), asked: @js($myAsks[$v->id] ?? null),
                        sizes: @js($all->map(fn ($x) => ['id' => $x->id, 'name' => $size($x->name) ?: '-', 'out' => $x->availability_status === 'out_of_stock', 'pre' => $x->availability_status === 'backorder', 'asked' => isset($myAsks[$x->id])])->values()) }; error = ''"
                    @endif class="flex w-full items-center gap-3 px-3 py-2.5 text-left">
                    <x-product-thumb :src="$v->product?->image_url" size="lg" />
                    <div class="min-w-0 flex-1">
                        <p class="text-base font-medium leading-snug text-gray-900">{{ $v->product->name ?? '-' }}@if ($shown = \App\Support\Units::sizeToShow($v->product->name ?? '', $v->name)) <b class="font-semibold">· {{ $shown }}</b>@endif</p>
                        @if ($v->availability_status === 'backorder')<span class="mt-0.5 inline-block rounded-full bg-amber-100 px-2 py-0.5 text-sm font-semibold text-amber-800">{{ __('Pre-order') }}</span>@endif
                        @if (isset($myAsks[$v->id]))<span class="mt-0.5 inline-block rounded-full bg-red-50 px-2 py-0.5 text-sm font-semibold text-red-700 ring-1 ring-red-200">{{ __('Stock out request sent') }}</span>@endif
                    </div>
                    @if (($price = $v->prices->first()?->effective()) !== null)<span class="shrink-0 text-base font-semibold tabular-nums text-gray-900">৳{{ number_format((float) $price, 0) }}</span>@endif
                </{{ $canChange ? 'button' : 'div' }}>
            @endforeach

            @if ($canChange)
                {{-- The change: the opposite of what the tapped size is now. More sizes: all of them, or only this one. --}}
                <div x-show="pick" x-cloak class="fixed inset-0 z-50 flex items-end justify-center bg-black/40 sm:items-center" @click.self="busy || (pick = null)" @keydown.escape.window="busy || (pick = null)">
                    <div class="w-full max-w-md rounded-t-2xl bg-white p-4 pb-[calc(1rem+env(safe-area-inset-bottom))] sm:rounded-2xl">
                        <p class="text-lg font-semibold text-gray-900"><span x-text="pick?.name"></span> <b x-show="pick?.size" x-text="'· ' + pick?.size"></b></p>
                        <p class="mt-1 text-sm" :class="pick?.pre ? 'text-amber-700' : (pick?.out ? 'text-red-700' : 'text-green-700')" x-text="pick?.pre ? @js(__('Now: Pre-order')) : (pick?.out ? @js(__('Now: Out of stock')) : @js(__('Now: In stock')))"></p>

                        {{-- My request waits for the managers (owner 2026-12-29): cancel it here, in place of asking again. --}}
                        <template x-if="pick && pick.asked">
                            <div class="mt-3">
                                <p class="rounded-xl bg-red-50 px-3 py-2 text-sm text-red-800">{{ __('You asked to mark this out of stock on') }} <b x-text="pick.asked"></b>. {{ __('It still sells until two managers approve.') }}</p>
                                <template x-if="pick.sizes.filter(z => z.asked).length > 1">
                                    <div>
                                        <p class="mt-3 text-base font-medium text-gray-900" x-text="@js(__('Cancel the request for all sizes you asked?')) + ' (' + pick.sizes.filter(z => z.asked).length + ')'"></p>
                                        <div class="mt-2 grid grid-cols-2 gap-2">
                                            <button type="button" :disabled="busy" @click="cancel(pick.sizes.filter(z => z.asked).map(z => z.id))" class="h-12 rounded-xl bg-green-600 text-base font-semibold text-white disabled:opacity-50">{{ __('Yes, all sizes') }}</button>
                                            <button type="button" :disabled="busy" @click="cancel([pick.id])" class="h-12 rounded-xl border-2 border-green-600 text-base font-semibold text-green-700 disabled:opacity-50" x-text="pick.size ? @js(__('No, only')) + ' ' + pick.size : @js(__('No, only this one'))"></button>
                                        </div>
                                    </div>
                                </template>
                                <template x-if="pick.sizes.filter(z => z.asked).length <= 1">
                                    <button type="button" :disabled="busy" @click="cancel([pick.id])" class="mt-3 h-12 w-full rounded-xl bg-green-600 text-base font-semibold text-white disabled:opacity-50">{{ __('Cancel stock out request') }}</button>
                                </template>
                                <p class="mt-2 text-sm text-gray-600">{{ __('Cancel it when the item is back on the shelf, or it was asked by mistake. It stays in stock.') }}</p>
                            </div>
                        </template>
                        <template x-if="pick && !pick.asked && pick.sizes.length > 1">
                            <div class="mt-3">
                                <div class="divide-y divide-gray-100 rounded-xl border border-gray-200">
                                    <template x-for="z in pick.sizes" :key="z.id">
                                        <div class="flex items-center justify-between px-3 py-2 text-base" :class="z.id === pick.id && 'bg-gray-50 font-semibold'">
                                            <span x-text="z.name"></span>
                                            <span class="text-sm font-medium" :class="z.pre ? 'text-amber-700' : (z.out ? 'text-red-700' : 'text-green-700')" x-text="z.pre ? @js(__('Pre-order')) : (z.out ? @js(__('Out of stock')) : @js(__('In stock')))"></span>
                                        </div>
                                    </template>
                                </div>
                                <p class="mt-3 text-base font-medium text-gray-900" x-text="(pick.out ? @js(__('Mark all sizes in stock?')) : @js(match ($approver) { 'owner' => __('Mark all sizes out of stock?'), 'manager' => __('Approve all sizes out of stock?'), default => __('Ask to mark all sizes out of stock?') }))"></p>
                                <div class="mt-2 grid grid-cols-2 gap-2">
                                    <button type="button" :disabled="busy" @click="change(pick.sizes.map(z => z.id))" class="h-12 rounded-xl text-base font-semibold text-white disabled:opacity-50" :class="pick.out ? 'bg-green-600' : 'bg-red-600'">{{ __('Yes, all sizes') }}</button>
                                    <button type="button" :disabled="busy" @click="change([pick.id])" class="h-12 rounded-xl border-2 text-base font-semibold disabled:opacity-50" :class="pick.out ? 'border-green-600 text-green-700' : 'border-red-600 text-red-700'" x-text="pick.size ? @js(__('No, only')) + ' ' + pick.size : @js(__('No, only this one'))"></button>
                                </div>
                            </div>
                        </template>
                        <template x-if="pick && !pick.asked && pick.sizes.length <= 1">
                            <button type="button" :disabled="busy" @click="change([pick.id])" class="mt-3 h-12 w-full rounded-xl text-base font-semibold text-white disabled:opacity-50" :class="pick?.out ? 'bg-green-600' : 'bg-red-600'" x-text="pick?.out ? @js(__('Mark in stock')) : @js(match ($approver) { 'owner' => __('Mark out of stock'), 'manager' => __('Approve out of stock'), default => __('Ask to mark out of stock') })"></button>
                        </template>
                        {{-- Out of stock needs two managers (owner 2026-12-06): say so before the tap. --}}
                        @if ($approver !== 'owner')<p x-show="pick && !pick.out && !pick.asked" class="mt-2 text-sm text-gray-600">{{ $approver ? __('Your yes is one of two: it goes out of stock, here and on the website, when another manager approves too.') : __('A request goes to the managers. It stays in stock and still sells until two of them approve.') }}</p>@endif
                        <p x-show="error" class="mt-2 text-sm text-red-700" x-text="error"></p>
                        <button type="button" :disabled="busy" @click="pick = null" class="mt-2 h-11 w-full rounded-xl border border-gray-300 text-base text-gray-700" x-text="pick?.asked ? @js(__('Close')) : @js(__('Cancel'))"></button>
                    </div>
                </div>
            @endif
        </div>
        <div class="mt-3">{{ $variants->links() }}</div>
    @endif
</x-layouts.app>
