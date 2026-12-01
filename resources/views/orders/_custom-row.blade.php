{{-- One line's Custom size inputs (inside the items loop of the order form and the edit form: it = the line, i = its
     place). Any product, any order: another amount than the listed size, in any unit, with the price typed by hand.
     The listed price for that amount is always shown beside it; a lower price turns the box orange and asks for a
     second look, it is never refused. The page's own recharge() is called so the totals follow. --}}
<div class="col-span-12 border-t border-dashed border-gray-200 pt-2">
    <label class="inline-flex items-center gap-2 text-sm font-medium text-gray-700">
        <input type="checkbox" x-model="it.custom" @change="IqsCustom.start(it); recharge()" class="h-4 w-4 shrink-0 rounded border-gray-300 text-primary">
        <span class="whitespace-nowrap">{{ __('Custom size') }}</span>
    </label>
    <p x-show="!it.custom" class="mt-0.5 text-xs text-gray-500">{{ __('Another amount than the listed one, with the price typed by hand.') }}</p>
    <template x-if="it.custom">
        <div class="mt-2 space-y-2">
            <input type="hidden" :name="`items[${i}][custom]`" value="1">
            <input type="hidden" :name="`items[${i}][custom_unit]`" :value="it.custom_unit">
            <input type="hidden" :name="`items[${i}][pack_of]`" :value="IqsCustom.isPack(it.custom_unit) ? it.pack_of : ''">
            <div class="flex flex-wrap items-end gap-2">
                <label class="text-xs text-gray-500">{{ __('Amount') }}
                    <input type="number" step="any" min="0.001" inputmode="decimal" :name="`items[${i}][custom_qty]`" x-model.number="it.custom_qty" @input="recharge()" class="mt-0.5 block h-8 w-24 rounded-lg border border-gray-300 px-2 text-sm focus:border-primary focus:outline-none">
                </label>
                <div class="flex flex-wrap gap-1" role="group" aria-label="{{ __('Unit') }}">
                    <template x-for="u in IqsCustom.unitsFor(it)" :key="u.key">
                        <button type="button" @click="IqsCustom.pick(it, u.key); recharge()" class="h-8 rounded-full border px-2.5 text-xs font-medium"
                            :class="it.custom_unit === u.key ? 'border-primary bg-primary text-white' : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50'" x-text="u.label"></button>
                    </template>
                </div>
            </div>
            {{-- A pack: what one of it holds. Known from the product, or typed here once and remembered on the product. --}}
            <div x-show="IqsCustom.isPack(it.custom_unit)" class="flex flex-wrap items-end gap-2">
                <label class="text-xs text-gray-500"><span x-text="'1 ' + it.custom_unit + ' ' + @js(__('holds'))"></span>
                    <input type="number" step="any" min="0.001" inputmode="decimal" :name="`items[${i}][pack_qty]`" x-model.number="it.pack_qty" @input="recharge()" class="mt-0.5 block h-8 w-24 rounded-lg border border-gray-300 px-2 text-sm focus:border-primary focus:outline-none">
                </label>
                <div class="flex flex-wrap gap-1" role="group" aria-label="{{ __('Holds, in') }}">
                    <template x-for="o in IqsCustom.of" :key="o.key">
                        <button type="button" @click="it.pack_of = o.key; recharge()" class="h-8 rounded-full border px-2.5 text-xs font-medium"
                            :class="it.pack_of === o.key ? 'border-primary bg-primary text-white' : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50'" x-text="o.label"></button>
                    </template>
                </div>
            </div>
            <div class="flex flex-wrap items-end gap-x-3 gap-y-1">
                <label class="text-xs text-gray-500">{{ __('Price of this line') }}
                    <input type="number" step="0.01" min="0" inputmode="decimal" :name="`items[${i}][custom_price]`" x-model.number="it.custom_price" @input="recharge()"
                        :class="IqsCustom.low(it) ? 'border-orange-400 bg-orange-50' : 'border-gray-300'" class="mt-0.5 block h-8 w-28 rounded-lg border px-2 text-sm focus:border-primary focus:outline-none">
                </label>
                <p class="pb-1.5 text-xs" :class="IqsCustom.low(it) ? 'font-medium text-orange-700' : 'text-gray-500'" x-text="IqsCustom.hint(it)"></p>
            </div>
            <p x-show="IqsCustom.low(it)" class="text-xs font-medium text-orange-700">{{ __('Lower than the listed price for this amount. Check the price carefully before you set it.') }}</p>
            <p x-show="IqsCustom.why(it)" class="text-xs font-medium text-red-600" x-text="IqsCustom.why(it)"></p>
            <p class="text-xs text-gray-500">{{ __('Your name stays on this line as the one who set its size and price.') }}</p>
        </div>
    </template>
</div>
