{{-- Needs $order, $canAct, $targets, $reasons, $input. --}}
            {{-- Actions: only the transitions this person may do from the current status. --}}
            @if ($canAct && $targets)
                <x-card :title="__('Next step')" x-data="{ to: null, needsReason: false, reasonType: 'status', reason: '' }">
                    <div class="flex flex-wrap gap-2">
                        @foreach ($targets as $t)
                            <button type="button" @click="to = @js($t['key']); needsReason = @js($t['requires_reason']); reasonType = @js($t['reason_type']); reason = ''"
                                class="rounded-lg border px-3 py-2 text-sm font-medium" style="border-color: {{ $t['color'] }}; color: {{ $t['color'] }}"
                                :style="to === @js($t['key']) ? 'background: {{ $t['color'] }}; color: #fff' : ''">{{ __($t['name']) }}</button>
                        @endforeach
                    </div>
                    <form x-show="to" x-cloak method="POST" action="{{ route('orders.transition', $order) }}" class="mt-4 space-y-2" @select-change="reason = $event.detail ?? ''">
                        @csrf
                        <input type="hidden" name="to" :value="to">
                        <input type="hidden" name="lock_version" value="{{ $order->lock_version }}">
                        {{-- One reason field; each dropdown (cancel / hold / return / other) only sets it. --}}
                        <input type="hidden" name="reason_id" :value="reason">
                        @foreach (['cancel', 'hold', 'return', 'status'] as $type)
                            <div x-show="reasonType === @js($type) && (needsReason || @js($type) !== 'status')">
                                <x-simple-select :options="['' => __('Choose a reason')] + $reasons[$type]" value="" full-width class="w-full" />
                            </div>
                        @endforeach
                        <div x-show="to === 'hold'"><x-date-input name="hold_expected_date" :min="now()->toDateString()" :placeholder="__('Follow-up date')" full-width /></div>
                        <input name="note" maxlength="500" placeholder="{{ __('Note (optional)') }}" class="{{ $input }}">
                        @error('reason_id')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                        @error('status')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                        @error('order')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                        <x-button>{{ __('Save') }}</x-button>
                    </form>
                </x-card>
            @endif
