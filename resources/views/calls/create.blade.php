<x-layouts.app :heading="__('New call list')">
    <div class="mx-auto max-w-2xl">
        <a href="{{ route('calls.lists') }}" class="mb-3 inline-block text-sm text-primary hover:underline">{{ __('Back to call lists') }}</a>

        <form method="POST" action="{{ route('calls.lists.store') }}" class="space-y-4 rounded-2xl border border-gray-200 bg-white p-4 sm:p-5">
                @csrf
                <div>
                    <label class="block text-xs font-medium text-gray-700">{{ __('Customers from') }}</label>
                    <x-simple-select name="import_id" :options="$imports" :value="old('import_id', array_key_first($imports))" full-width searchable class="mt-1 w-full" />
                    @error('import_id')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                </div>
                <div class="grid gap-4 sm:grid-cols-3">
                    <div>
                        <label class="block text-xs font-medium text-gray-700">{{ __('Which orders') }}</label>
                        <x-simple-select name="status" :options="['' => __('All'), 'delivered' => __('Delivered'), 'returned' => __('Returned'), 'cancelled' => __('Cancelled'), 'refunded' => __('Refunded')]" :value="old('status', 'delivered')" full-width class="mt-1 w-full" />
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-700">{{ __('Ordered from (optional)') }}</label>
                        <input type="date" name="from" value="{{ old('from') }}" class="mt-1 w-full rounded-xl border border-gray-300 px-3 py-2 text-base focus:border-primary focus:outline-none">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-700">{{ __('Ordered to (optional)') }}</label>
                        <input type="date" name="to" value="{{ old('to') }}" class="mt-1 w-full rounded-xl border border-gray-300 px-3 py-2 text-base focus:border-primary focus:outline-none">
                        @error('to')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                    </div>
                </div>
                <div class="grid gap-4 sm:grid-cols-3">
                    <div>
                        <label class="block text-xs font-medium text-gray-700">{{ __('Order amount from ৳ (optional)') }}</label>
                        <input type="number" name="amount_min" min="0" step="1" inputmode="numeric" value="{{ old('amount_min') }}" placeholder="0" class="mt-1 w-full rounded-xl border border-gray-300 px-3 py-2 text-base focus:border-primary focus:outline-none">
                        @error('amount_min')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-700">{{ __('Order amount to ৳ (optional)') }}</label>
                        <input type="number" name="amount_max" min="0" step="1" inputmode="numeric" value="{{ old('amount_max') }}" placeholder="{{ __('Any') }}" class="mt-1 w-full rounded-xl border border-gray-300 px-3 py-2 text-base focus:border-primary focus:outline-none">
                        @error('amount_max')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-700">{{ __('Who is called first') }}</label>
                        <x-simple-select name="sort" :options="collect(\App\Services\Calls\CallListService::FILL_ORDER)->map(fn ($l) => __($l))->all()" :value="old('sort', 'latest')" full-width class="mt-1 w-full" />
                    </div>
                </div>
                <p class="-mt-2 text-xs text-gray-500">{{ __('One line per customer (not per order). The amount is of one order. Anyone who asked not to be called is left out.') }}</p>

                @include('calls._form', ['list' => null, 'callers' => $callers, 'assigned' => []])

                <x-button class="w-full sm:w-auto">{{ __('Make the list') }}</x-button>
            </form>
    </div>
</x-layouts.app>
