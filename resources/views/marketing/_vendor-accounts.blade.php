{{-- A vendor's accounts on the Add / Edit vendor form (owner 2026-12-02): several, each bKash, Nagad, Rocket, Upay,
     a bank or other. $list = the saved ones (or none). Rows with no number are skipped on save. --}}
@php
    $kinds = \App\Http\Controllers\UsdLotController::ACCOUNT_KINDS;
    $rows = collect($list ?? [])->map(fn ($a) => ['id' => $a->id, 'kind' => $a->kind, 'account_no' => $a->account_no, 'bank_name' => $a->bank_name, 'holder_name' => $a->holder_name])->values();
@endphp
<div x-data="{ rows: {{ \Illuminate\Support\Js::from($rows) }}, add() { this.rows.push({ id: null, kind: 'bkash', account_no: '', bank_name: '', holder_name: '' }) } }" class="space-y-2">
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
            <input x-show="r.kind === 'bank'" x-model="r.bank_name" :name="`accounts[${i}][bank_name]`" maxlength="80" placeholder="{{ __('Bank and branch') }}" class="w-full rounded-lg border border-gray-300 px-2 py-1.5 text-sm focus:border-primary focus:outline-none">
            <div class="grid grid-cols-2 gap-1.5">
                <input x-model="r.account_no" :name="`accounts[${i}][account_no]`" maxlength="40" :inputmode="r.kind === 'bank' || r.kind === 'other' ? 'text' : 'tel'"
                    :placeholder="r.kind === 'bank' ? @js(__('Account number')) : (r.kind === 'other' ? @js(__('Number or ID')) : '01XXXXXXXXX')" class="w-full rounded-lg border border-gray-300 px-2 py-1.5 text-sm focus:border-primary focus:outline-none">
                <input x-model="r.holder_name" :name="`accounts[${i}][holder_name]`" maxlength="120" placeholder="{{ __('Name on it (optional)') }}" class="w-full rounded-lg border border-gray-300 px-2 py-1.5 text-sm focus:border-primary focus:outline-none">
            </div>
        </div>
    </template>
</div>
