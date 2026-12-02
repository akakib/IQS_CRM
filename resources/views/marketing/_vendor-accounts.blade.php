{{-- A vendor's accounts on the Add / Edit vendor form (owner 2026-12-02): several, each bKash, Nagad, Rocket, Upay,
     a bank or other. $list = the saved ones (or none). Rows with no number are skipped on save. --}}
@php
    $kinds = \App\Http\Controllers\UsdLotController::ACCOUNT_KINDS;
    $rows = collect($list ?? [])->map(fn ($a) => ['id' => $a->id, 'kind' => $a->kind, 'account_no' => $a->account_no, 'bank_name' => $a->bank_name, 'branch_name' => $a->branch_name ?? '',
        'routing_no' => $a->routing_no ?? '', 'swift_code' => $a->swift_code ?? '', 'holder_name' => $a->holder_name])->values();
    $box = 'w-full rounded-lg border border-gray-300 px-2 py-1.5 text-sm focus:border-primary focus:outline-none';
@endphp
<div x-data="{ rows: {{ \Illuminate\Support\Js::from($rows) }}, add() { this.rows.push({ id: null, kind: 'bkash', account_no: '', bank_name: '', branch_name: '', routing_no: '', swift_code: '', holder_name: '' }) } }" class="space-y-2">
    <div class="flex items-center justify-between">
        <p class="text-xs font-medium text-gray-600">{{ __('Their accounts (to pay them)') }}</p>
        <button type="button" @click="add()" class="text-xs font-medium text-primary hover:underline">+ {{ __('Add account') }}</button>
    </div>
    <p x-show="! rows.length" class="text-xs text-gray-400">{{ __('None yet. bKash, Nagad, Rocket, Upay or a bank: add as many as they have.') }}</p>
    <template x-for="(r, i) in rows" :key="i">
        <div class="space-y-1.5 rounded-lg border border-gray-200 p-2">
            <input type="hidden" :name="`accounts[${i}][id]`" :value="r.id ?? ''">
            <input type="hidden" :name="`accounts[${i}][kind]`" :value="r.kind">
            <div class="flex flex-wrap items-center gap-1">
                @foreach ($kinds as $k => $label)
                    <button type="button" @click="r.kind = @js($k)" class="rounded-full border px-2 py-0.5 text-xs" :class="r.kind === @js($k) ? 'border-primary bg-primary text-white' : 'border-gray-300 text-gray-600'">{{ $label }}</button>
                @endforeach
                <button type="button" @click="rows.splice(i, 1)" class="ml-auto text-xs text-red-600 hover:underline">{{ __('Remove') }}</button>
            </div>
            {{-- A bank account: the bank, its branch, the routing number and the SWIFT code (owner 2026-12-02). --}}
            <div x-show="r.kind === 'bank'" class="grid grid-cols-2 gap-1.5">
                <input x-model="r.bank_name" :name="`accounts[${i}][bank_name]`" maxlength="80" placeholder="{{ __('Bank name') }}" class="{{ $box }}">
                <input x-model="r.branch_name" :name="`accounts[${i}][branch_name]`" maxlength="80" placeholder="{{ __('Branch name') }}" class="{{ $box }}">
                <input x-model="r.routing_no" :name="`accounts[${i}][routing_no]`" maxlength="20" inputmode="numeric" placeholder="{{ __('Routing number') }}" class="{{ $box }}">
                <input x-model="r.swift_code" :name="`accounts[${i}][swift_code]`" maxlength="20" placeholder="{{ __('SWIFT code (optional)') }}" class="{{ $box }}">
            </div>
            <div class="grid grid-cols-2 gap-1.5">
                <input x-model="r.account_no" :name="`accounts[${i}][account_no]`" maxlength="40" :inputmode="r.kind === 'bank' || r.kind === 'other' ? 'text' : 'tel'"
                    :placeholder="r.kind === 'bank' ? @js(__('Account number')) : (r.kind === 'other' ? @js(__('Number or ID')) : '01XXXXXXXXX')" class="w-full rounded-lg border border-gray-300 px-2 py-1.5 text-sm focus:border-primary focus:outline-none">
                <input x-model="r.holder_name" :name="`accounts[${i}][holder_name]`" maxlength="120" placeholder="{{ __('Name on it (optional)') }}" class="w-full rounded-lg border border-gray-300 px-2 py-1.5 text-sm focus:border-primary focus:outline-none">
            </div>
        </div>
    </template>
</div>
