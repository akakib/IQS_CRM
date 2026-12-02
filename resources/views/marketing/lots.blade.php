@php
    $input = 'w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-primary focus:outline-none';
    $tk = fn ($v) => '৳'.number_format((float) $v);
    $usd = fn ($v) => '$'.number_format((float) $v, 2);
    $vendorOptions = $vendors->where('is_active', true)->pluck('name', 'id')->all();
    // Vendor phone box hidden for now (owner 2026-12-02): set true to show it again. A saved phone is kept as it is.
    $vendorPhone = false;
@endphp

<x-layouts.app :heading="__('USD lots')">
    <p class="mb-4 text-sm text-gray-500">{{ __('Dollars bought for ads. Spend uses the oldest lot first, so each day gets its real taka cost.') }}</p>

    {{-- Where we stand with all vendors together. --}}
    <div class="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div class="rounded-xl border border-gray-200 bg-white p-3"><p class="text-xs text-gray-500">{{ __('We owe vendors') }}</p><p @class(['text-lg font-semibold tabular-nums', 'text-red-700' => $totals['due'] > 0])>{{ $tk($totals['due']) }}</p></div>
        <div class="rounded-xl border border-gray-200 bg-white p-3"><p class="text-xs text-gray-500">{{ __('Our advance with vendors') }}</p><p class="text-lg font-semibold tabular-nums text-blue-700">{{ $tk($totals['advance']) }}</p></div>
        <div class="rounded-xl border border-gray-200 bg-white p-3"><p class="text-xs text-gray-500">{{ __('Dollars not spent yet') }}</p><p class="text-lg font-semibold tabular-nums">{{ $usd($totals['usd_left']) }}</p></div>
        <div class="rounded-xl border border-gray-200 bg-white p-3"><p class="text-xs text-gray-500">{{ __('Bought this month') }}</p><p class="text-lg font-semibold tabular-nums">{{ $usd($totals['usd_month']) }}</p><p class="text-xs text-gray-500">{{ $tk($totals['bdt_month']) }}</p></div>
    </div>

    {{-- One page, one way to add (owner 2026-12-02): the tabs to look, and one "Add transaction" button whose popup asks what it was:
         dollars taken from a vendor, money paid to a vendor, or money a vendor gave back. --}}
    <div x-data="tabs('lots')">
        <div class="flex flex-wrap items-end justify-between gap-2">
            <x-tabs :tabs="['lots' => [__('Lots'), '#lots'], 'vendors' => [__('Vendors'), '#vendors', $vendors->count() ?: null], 'payments' => [__('Latest payments'), '#payments', $payments->count() ?: null]]" active="lots" />
            @can('marketing.create')
                <x-button type="button" size="sm" class="mb-3" @click="$dispatch('open-modal', 'add-transaction')">+ {{ __('Add transaction') }}</x-button>
            @endcan
        </div>
            <section x-show="tab === 'lots'">
            <form method="GET" action="{{ route('usd-lots.index') }}" x-ref="f" @select-change="setTimeout(() => $refs.f.requestSubmit(), 0)" class="mb-3 flex flex-wrap items-center gap-2">
                <x-simple-select name="vendor" :options="['' => __('All vendors')] + $vendors->pluck('name', 'id')->all()" :value="(string) ($filters['vendor'] ?? '')" />
                <x-simple-select name="open" :options="['' => __('All lots'), '1' => __('With dollars left')]" :value="$filters['open'] ? '1' : ''" />
                <x-simple-select name="per_page" :options="[25 => __(':n / page', ['n' => 25]), 50 => __(':n / page', ['n' => 50]), 100 => __(':n / page', ['n' => 100])]" :value="$perPage" />
                @if ($filters['vendor'] || $filters['open'])
                    <a href="{{ route('usd-lots.index') }}" class="rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('Clear') }}</a>
                @endif
            </form>

            @if ($lots->isEmpty())
                <div class="rounded-xl border border-dashed border-gray-300 bg-white p-10 text-center text-sm text-gray-500">{{ __('No lots yet.') }}</div>
            @else
                <x-list.table>
                    <x-slot:head>
                        <th>{{ __('Date') }}</th><th>{{ __('Vendor') }}</th><th class="text-right">{{ __('USD') }}</th><th class="text-right">{{ __('Rate') }}</th>
                        <th class="text-right">{{ __('Taka') }}</th><th class="text-right">{{ __('Left') }}</th><th></th>
                    </x-slot:head>
                    @foreach ($lots as $l)
                        <tr class="border-t border-gray-100 [&_td]:px-4 [&_td]:py-3">
                            <td>{{ date('d M Y', strtotime($l->purchased_on)) }}</td>
                            <td>{{ $l->vendor }}@if ($l->note)<span class="block text-xs text-gray-400">{{ $l->note }}</span>@endif</td>
                            <td class="text-right tabular-nums">{{ $usd($l->usd) }}</td>
                            <td class="text-right tabular-nums">{{ number_format((float) $l->rate, 2) }}</td>
                            <td class="text-right tabular-nums">{{ $tk($l->bdt_total) }}</td>
                            <td @class(['text-right tabular-nums', 'text-gray-400' => (float) $l->usd_remaining <= 0, 'font-medium text-primary' => (float) $l->usd_remaining > 0])>{{ $usd($l->usd_remaining) }}</td>
                            <td class="text-right">@can('marketing.create')@if ((float) $l->usd_remaining >= (float) $l->usd)<form method="POST" action="{{ route('usd-lots.destroy', $l->id) }}" id="lot-del-{{ $l->id }}">@csrf @method('DELETE')<button type="button" @click="$dispatch('open-confirm', { id: 'lot-delete', form: 'lot-del-{{ $l->id }}', label: @js($usd($l->usd).' · '.$l->vendor) })" class="text-xs text-red-600 hover:underline">{{ __('Delete') }}</button></form>@endif @endcan</td>
                        </tr>
                    @endforeach
                </x-list.table>
                <x-list.cards>
                    @foreach ($lots as $l)
                        <div class="rounded-xl border border-gray-200 bg-white p-4">
                            <div class="flex items-center justify-between">
                                <p class="font-medium text-gray-800">{{ $usd($l->usd) }} <span class="text-xs font-normal text-gray-500">@ {{ number_format((float) $l->rate, 2) }}</span></p>
                                <p class="text-sm tabular-nums text-primary">{{ __(':u left', ['u' => $usd($l->usd_remaining)]) }}</p>
                            </div>
                            <p class="mt-1 text-xs text-gray-500">{{ $l->vendor }} · {{ date('d M Y', strtotime($l->purchased_on)) }} · {{ $tk($l->bdt_total) }}</p>
                        </div>
                    @endforeach
                </x-list.cards>
                <div class="mt-4">{{ $lots->links() }}</div>
            @endif
            </section>

            <section x-show="tab === 'vendors'" x-cloak class="space-y-4">
                @can('marketing.create')
                <div class="flex justify-end"><x-button type="button" size="sm" @click="$dispatch('open-modal', 'add-vendor')">+ {{ __('Add vendor') }}</x-button></div>
                @endcan
                <div>
    <div class="grid gap-3 md:grid-cols-2">
        @forelse ($vendors as $v)
            <div class="rounded-xl border border-gray-200 bg-white p-4" x-data="{ edit: false }">
                @can('marketing.create')<form x-show="edit" x-cloak method="POST" action="{{ route('usd-lots.vendors.update', $v->id) }}" class="mb-2 flex flex-wrap items-center gap-1.5">@csrf @method('PUT')
                    <input name="name" value="{{ $v->name }}" maxlength="120" required class="min-w-0 flex-1 rounded-lg border border-gray-300 px-2 py-1 text-sm focus:border-primary focus:outline-none">
                    @if ($vendorPhone)<input name="phone" value="{{ $v->phone }}" inputmode="tel" placeholder="{{ __('Phone (optional)') }}" class="w-32 rounded-lg border border-gray-300 px-2 py-1 text-sm focus:border-primary focus:outline-none">@endif
                    <div class="w-full"><div x-data="{ side: @js($v->opening < 0 ? 'advance' : 'due') }" class="space-y-1.5">
                        <p class="text-xs font-medium text-gray-600">{{ __('Balance before using the app (optional)') }}</p>
                        <input type="hidden" name="opening_side" :value="side">
                        <div class="flex gap-1.5">
                            <button type="button" @click="side = 'due'" class="flex-1 rounded-full border px-2 py-1 text-xs" :class="side === 'due' ? 'border-primary bg-primary text-white' : 'border-gray-300 text-gray-600'">{{ __('We owe them') }}</button>
                            <button type="button" @click="side = 'advance'" class="flex-1 rounded-full border px-2 py-1 text-xs" :class="side === 'advance' ? 'border-primary bg-primary text-white' : 'border-gray-300 text-gray-600'">{{ __('They hold our advance') }}</button>
                        </div>
                        <div class="grid grid-cols-2 gap-1.5">
                            <input type="number" name="opening_amount" min="0" step="0.01" value="{{ abs($v->opening) ?: '' }}" placeholder="{{ __('Amount (৳)') }}" class="w-full rounded-lg border border-gray-300 px-2 py-1 text-sm focus:border-primary focus:outline-none">
                            <x-date-input name="opening_on" :value="$v->opening_on" :max="today()->toDateString()" :placeholder="__('As of')" full-width />
                        </div>
                    </div></div>
                    <div class="w-full">@include('marketing._vendor-accounts', ['list' => $v->accounts])</div>
                    <button class="text-xs font-medium text-primary hover:underline">{{ __('Save') }}</button><button type="button" @click="edit = false" class="text-xs text-gray-500">{{ __('Cancel') }}</button></form>@endcan
                <div class="flex items-center justify-between" x-show="! edit">
                    <p class="font-medium text-gray-800"><a href="{{ route('usd-lots.vendor', $v->id) }}" class="hover:text-primary hover:underline">{{ $v->name }}</a> @can('marketing.create')<button type="button" @click="edit = true" class="ml-1 text-xs font-normal text-primary hover:underline">{{ __('Edit') }}</button>@endcan</p>
                    @if ($v->due > 0)
                        <x-badge :color="$v->next_due && $v->next_due <= today()->toDateString() ? 'red' : 'amber'">{{ __('Due :a', ['a' => $tk($v->due)]) }}</x-badge>
                    @elseif ($v->advance > 0)
                        <x-badge color="blue">{{ __('Advance :a', ['a' => $tk($v->advance)]) }}</x-badge>
                    @else
                        <x-badge color="green">{{ __('Paid up') }}</x-badge>
                    @endif
                </div>
                <p class="mt-1 text-xs text-gray-500">@if ($v->opening){{ __('Opening :o', ['o' => ($v->opening < 0 ? '-' : '').$tk(abs($v->opening))]) }} · @endif{{ __('Bought :b · paid :p', ['b' => $tk($v->bought), 'p' => $tk($v->paid)]) }}@if ($v->next_due) · {{ __('due by :d', ['d' => date('d M', strtotime($v->next_due))]) }}@endif</p>
                @if ($v->accounts->isNotEmpty())
                    <ul class="mt-2 space-y-0.5 text-xs text-gray-700">
                        @foreach ($v->accounts as $a)<li class="select-all">{{ \App\Http\Controllers\UsdLotController::accountLabel($a) }}</li>@endforeach
                    </ul>
                @endif
                <a href="{{ route('usd-lots.vendor', $v->id) }}" class="mt-2 inline-block text-xs font-medium text-primary hover:underline">{{ __('Full ledger') }}</a>
            </div>
        @empty
            <div class="rounded-xl border border-dashed border-gray-300 bg-white p-6 text-sm text-gray-500 md:col-span-2">{{ __('Add a dollar vendor to start.') }}</div>
        @endforelse
    </div>
                </div>
            </section>

            <section x-show="tab === 'payments'" x-cloak>
            @if ($payments->isEmpty())
                <div class="rounded-xl border border-dashed border-gray-300 bg-white p-10 text-center text-sm text-gray-500">{{ __('No payments yet.') }}</div>
            @else
                <div class="space-y-1 rounded-xl border border-gray-200 bg-white p-3 text-sm">
                    @foreach ($payments as $p)
                        <p class="flex items-center justify-between gap-2"><span>{{ date('d M', strtotime($p->paid_on)) }} · {{ $p->vendor }} · @if ((float) $p->amount_bdt < 0)<b class="text-green-700">{{ __('Paid back to us :a', ['a' => $tk(abs($p->amount_bdt))]) }}</b>@else<b>{{ $tk($p->amount_bdt) }}</b>@endif <span class="text-xs text-gray-400">{{ $p->method }} {{ $p->transaction_ref }}</span></span>
                            @can('marketing.create')<form method="POST" action="{{ route('usd-lots.payments.destroy', $p->id) }}" id="pay-del-{{ $p->id }}">@csrf @method('DELETE')<button type="button" @click="$dispatch('open-confirm', { id: 'payment-delete', form: 'pay-del-{{ $p->id }}', label: @js($tk(abs($p->amount_bdt)).' · '.$p->vendor) })" class="text-xs text-red-600 hover:underline">{{ __('Delete') }}</button></form>@endcan</p>
                    @endforeach
                </div>
            @endif
            </section>
    </div>

    @can('marketing.create')
    @php
        // Paid to / received from: the picked vendor's own accounts only. One list per vendor, only the picked one in the page.
                        // Paid to: the picked vendor's own accounts only (owner 2026-12-02). One list per vendor, only the picked one in the page.
                        $byVendor = $accounts->groupBy('vendor_id')->map(fn ($g) => $g->mapWithKeys(fn ($a) => [$a->id => \App\Http\Controllers\UsdLotController::accountLabel($a)])->all());

        $txType = in_array(old('_tx'), ['lot', 'paid', 'received'], true) ? old('_tx') : 'lot';
    @endphp
    <x-modal id="add-transaction" :title="__('Add transaction')" width="max-w-md" :show="$errors->any() && old('_tx')">
        <div x-data="{ type: @js($txType) }" class="space-y-3">
            <p class="text-xs font-medium text-gray-600">{{ __('What happened?') }}</p>
            <div class="grid grid-cols-1 gap-1.5 sm:grid-cols-3">
                @foreach (['lot' => __('Took dollars'), 'paid' => __('Paid the vendor'), 'received' => __('Vendor paid us back')] as $k => $label)
                    <button type="button" @click="type = @js($k)" class="rounded-lg border px-2 py-2 text-sm" :class="type === @js($k) ? 'border-primary bg-primary text-white' : 'border-gray-300 text-gray-700 hover:bg-gray-50'">{{ $label }}</button>
                @endforeach
            </div>
            <p class="text-xs text-gray-500" x-show="type === 'lot'">{{ __('Dollars bought from a vendor and loaded for ads.') }}</p>
            <p class="text-xs text-gray-500" x-show="type === 'paid'" x-cloak>{{ __('Taka we sent to a vendor.') }}</p>
            <p class="text-xs text-gray-500" x-show="type === 'received'" x-cloak>{{ __('Taka a vendor sent back to us (an advance returned).') }}</p>

            <div x-show="type === 'lot'">
                    <form method="POST" action="{{ route('usd-lots.store') }}" class="space-y-2" x-data="{ usd: '', rate: '', paid: '', vendorId: @js((string) (old('_tx') === 'lot' ? old('vendor_id', '') : '')), advances: {{ \Illuminate\Support\Js::from($vendors->mapWithKeys(fn ($v) => [(string) $v->id => round((float) $v->advance, 2)])) }},
                        get total() { return Math.round((+this.usd || 0) * (+this.rate || 0) * 100) / 100 }, get adv() { return this.advances[this.vendorId] || 0 },
                        get owed() { return Math.max(0, Math.round((this.total - (+this.paid || 0) - this.adv) * 100) / 100) } }">
                        <input type="hidden" name="_tx" value="lot">
                        @csrf
                        <div @select-change.stop="vendorId = String($event.detail ?? '')"><x-simple-select name="vendor_id" :options="$vendorOptions" :value="old('_tx') === 'lot' ? old('vendor_id') : null" :placeholder="__('Choose the vendor')" full-width class="w-full" /></div>
                        <p x-show="adv > 0" x-cloak class="rounded-lg bg-blue-50 px-3 py-2 text-xs text-blue-800">{{ __('This vendor holds our advance') }} ৳<span x-text="adv.toLocaleString()"></span>{{ __(': it pays for these dollars first.') }}</p>
                        <x-date-input name="purchased_on" :value="old('purchased_on', today()->toDateString())" :max="today()->toDateString()" :clearable="false" full-width />
                        <div class="grid grid-cols-2 gap-2">
                            <input type="number" name="usd" x-model="usd" step="0.01" min="1" required placeholder="{{ __('USD') }}" class="{{ $input }}">
                            <input type="number" name="rate" x-model="rate" step="0.01" min="50" required placeholder="{{ __('Rate (৳ per $)') }}" class="{{ $input }}">
                        </div>
                        <p class="text-xs text-gray-500" x-show="usd && rate">{{ __('Total') }}: ৳<span x-text="total.toLocaleString()"></span>
                            <span x-show="owed > 0"> · {{ __('left to pay') }} ৳<span x-text="owed.toLocaleString()"></span></span>
                            <span x-show="total > 0 && owed === 0" class="text-green-700"> · {{ __('fully paid') }}</span></p>
                        <input type="number" name="paid_bdt" x-model="paid" step="0.01" min="0" placeholder="{{ __('Paid now (৳)') }}" class="{{ $input }}">
                        <div x-show="paid > 0" class="space-y-2">
                            <x-simple-select name="payment_method_id" :options="['' => __('How it was paid')] + $methods" value="" full-width class="w-full" />
                            <input name="transaction_ref" maxlength="100" placeholder="{{ __('Transaction ID') }}" class="{{ $input }}">
                        </div>
                        <div x-show="!(usd && rate) || owed > 0">
                            <x-date-input name="due_date" :value="old('due_date')" :min="today()->toDateString()" :placeholder="__('Rest due on')" full-width />
                        </div>
                        <input name="note" maxlength="255" placeholder="{{ __('Note (optional)') }}" class="{{ $input }}">
                        <x-button class="w-full">{{ __('Save lot') }}</x-button>
                    </form>
            </div>

            <div x-show="type !== 'lot'" x-cloak>
                <form method="POST" action="{{ route('usd-lots.payments.store') }}" class="space-y-2" x-data="{ vendorId: @js((string) (old('_tx') !== 'lot' ? old('vendor_id', '') : '')), has: {{ \Illuminate\Support\Js::from($byVendor->keys()->map(fn ($k) => (string) $k)->values()) }} }">
                    @csrf
                    <input type="hidden" name="_tx" :value="type">
                    <input type="hidden" name="direction" :value="type === 'received' ? 'in' : 'out'">
                    <div @select-change.stop="vendorId = String($event.detail ?? '')">
                        <x-simple-select name="vendor_id" :options="$vendorOptions" :value="old('_tx') !== 'lot' ? old('vendor_id') : null" :placeholder="__('Choose the vendor')" full-width class="w-full" />
                    </div>
                    @foreach ($byVendor as $vid => $opts)
                        <template x-if="vendorId === @js((string) $vid)">
                            <div><x-simple-select name="vendor_account_id" :options="$opts" :value="(string) old('vendor_id') === (string) $vid ? old('vendor_account_id') : null" :placeholder="__('Which of their accounts')" full-width class="w-full" /></div>
                        </template>
                    @endforeach
                    <p x-show="vendorId && ! has.includes(vendorId)" x-cloak class="text-xs text-gray-500">{{ __('This vendor has no account saved. Add one on the Vendors tab (Edit).') }}</p>
                    @error('vendor_account_id')<p class="text-xs text-red-600">{{ $message }}</p>@enderror
                    <input type="number" name="amount_bdt" step="0.01" min="1" required value="{{ old('amount_bdt') }}" placeholder="{{ __('Amount (৳)') }}" class="{{ $input }}">
                    <x-date-input name="paid_on" :value="old('paid_on', today()->toDateString())" :max="today()->toDateString()" :clearable="false" full-width />
                    <template x-if="type === 'paid'"><div><x-simple-select name="payment_method_id" :options="$methods" :value="old('payment_method_id')" :placeholder="__('Paid from (our account)')" full-width class="w-full" /></div></template>
                    <template x-if="type === 'received'"><div><x-simple-select name="payment_method_id" :options="$methods" :value="old('payment_method_id')" :placeholder="__('Received in (our account)')" full-width class="w-full" /></div></template>
                    <input name="transaction_ref" maxlength="100" value="{{ old('transaction_ref') }}" placeholder="{{ __('Transaction ID') }}" class="{{ $input }}">
                    <input name="note" maxlength="255" value="{{ old('note') }}" placeholder="{{ __('Note (optional)') }}" class="{{ $input }}">
                    <x-button class="w-full"><span x-text="type === 'received' ? @js(__('Save money received')) : @js(__('Save payment'))"></span></x-button>
                </form>
            </div>
        </div>
    </x-modal>
    @endcan

                {{-- Add vendor in a popup (owner 2026-12-02): the tab keeps only the list. Reopens with its errors after a refused save. --}}
                @can('marketing.create')
                <x-modal id="add-vendor" :title="__('Add a vendor')" width="max-w-md" :show="$errors->hasAny(['name', 'phone', 'opening_amount', 'opening_on'])">
                    <form method="POST" action="{{ route('usd-lots.vendors.store') }}" class="space-y-2">
                        @csrf
                        <input name="name" required maxlength="120" placeholder="{{ __('Vendor name') }}" class="{{ $input }}">
                        @if ($vendorPhone)<input name="phone" inputmode="tel" placeholder="{{ __('Phone (optional)') }}" class="{{ $input }}">@endif
                        <div x-data="{ side: @js('due') }" class="space-y-1.5">
                        <p class="text-xs font-medium text-gray-600">{{ __('Balance before using the app (optional)') }}</p>
                        <input type="hidden" name="opening_side" :value="side">
                        <div class="flex gap-1.5">
                            <button type="button" @click="side = 'due'" class="flex-1 rounded-full border px-2 py-1 text-xs" :class="side === 'due' ? 'border-primary bg-primary text-white' : 'border-gray-300 text-gray-600'">{{ __('We owe them') }}</button>
                            <button type="button" @click="side = 'advance'" class="flex-1 rounded-full border px-2 py-1 text-xs" :class="side === 'advance' ? 'border-primary bg-primary text-white' : 'border-gray-300 text-gray-600'">{{ __('They hold our advance') }}</button>
                        </div>
                        <div class="grid grid-cols-2 gap-1.5">
                            <input type="number" name="opening_amount" min="0" step="0.01" value="" placeholder="{{ __('Amount (৳)') }}" class="w-full {{ $input }}">
                            <x-date-input name="opening_on" :value="null" :max="today()->toDateString()" :placeholder="__('As of')" full-width />
                        </div>
                    </div>
                        @include('marketing._vendor-accounts', ['list' => []])
                        <x-button class="w-full">{{ __('Add vendor') }}</x-button>
                    </form>
                </x-modal>
                @endcan
    <x-confirm-modal id="lot-delete" :verb="__('Delete the lot')" :message="__('Only a lot with no dollar used yet can be deleted.')" />
    <x-confirm-modal id="payment-delete" :verb="__('Delete the payment')" :message="__('The vendor due goes back up by this amount.')" />
</x-layouts.app>
