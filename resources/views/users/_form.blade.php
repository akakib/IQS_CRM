<div class="max-w-2xl rounded-xl border border-gray-200 bg-white p-6">
    @csrf

    {{-- Photo: shown small and round beside the person's name on order cards. --}}
    <div class="mb-5 flex items-center gap-4" x-data="{ preview: @js($user->photo_path ? asset($user->photo_path) : null), removed: false }">
        <template x-if="preview && !removed"><img :src="preview" alt="" class="h-16 w-16 shrink-0 rounded-full object-cover"></template>
        <template x-if="!preview || removed"><x-avatar :name="$user->name ?: '?'" size="lg" /></template>
        <div class="min-w-0">
            <label class="inline-flex cursor-pointer items-center rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">
                {{ __('Choose photo') }}
                <input type="file" name="photo" accept="image/jpeg,image/png,image/webp" class="hidden"
                    @change="const f = $event.target.files[0]; if (f) { preview = URL.createObjectURL(f); removed = false }">
            </label>
            @if ($user->photo_path)
                <label class="ml-2 inline-flex items-center gap-1.5 text-sm text-gray-600">
                    <input type="checkbox" name="remove_photo" value="1" x-model="removed" class="rounded border-gray-300 text-primary"> {{ __('Remove photo') }}
                </label>
            @endif
            <p class="mt-1 text-xs text-gray-500">{{ __('JPG, PNG or WebP, up to 2 MB. A square face photo looks best.') }}</p>
            @error('photo')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
        </div>
    </div>

    <div class="grid gap-x-4 md:grid-cols-2">
        <x-form.input name="name" :label="__('Name')" :value="$user->name" required maxlength="255" autofocus />
        @php $canChangeLogin = ! $user->exists || auth()->user()->isOwner() || $user->is(auth()->user()); @endphp
        <x-form.input name="email" type="email" :label="__('Email (login)')" :value="$user->email" required maxlength="255" :readonly="! $canChangeLogin" />
        <x-form.input name="phone" :label="__('Phone')" :value="$user->phone" inputmode="numeric" maxlength="11" placeholder="01XXXXXXXXX" />
        <x-form.input name="telegram_user_id" :label="__('Telegram user ID')" :value="$user->telegram_user_id" maxlength="50" />

        {{-- Voice alerts say this instead of the first name: spell it the way it should sound. --}}
        <div class="mb-4 md:col-span-2" x-data="{ v: @js(old('voice_name', $user->voice_name ?? '')) }">
            <label for="voice_name" class="mb-2 block text-sm font-medium text-gray-700">{{ __('Name for voice alerts') }}</label>
            <div class="flex gap-2">
                <input id="voice_name" name="voice_name" x-model="v" maxlength="60" placeholder="{{ __('e.g. Pron-toe') }}"
                    class="w-full min-w-0 rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-primary focus:outline-none">
                <button type="button" class="shrink-0 rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-700 hover:bg-gray-50"
                    @click="window.speechSynthesis && (speechSynthesis.cancel(), speechSynthesis.speak(Object.assign(new SpeechSynthesisUtterance((v.trim() || document.getElementById('name').value.trim().split(' ')[0]) + ', you have a new order.'), { lang: 'en-IN', rate: 0.92 })))">{{ __('Hear it') }}</button>
            </div>
            <p class="mt-1 text-xs text-gray-500">{{ __('Leave empty to use the first name. If it sounds wrong, spell it the way it sounds and press Hear it.') }}</p>
            @error('voice_name')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
        </div>

        <div class="mb-4">
            <label class="mb-2 block text-sm font-medium text-gray-700">{{ __('Employment type') }}</label>
            <x-simple-select name="employment_type" :options="['' => __('Not set')] + $employmentOptions" :value="old('employment_type', $user->employment_type?->value ?? '')" full-width class="w-full" />
            @error('employment_type')
                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
            @enderror
        </div>

        <div class="mb-4">
            <label class="mb-2 block text-sm font-medium text-gray-700">{{ __('Work location') }}</label>
            <x-simple-select name="work_location_id" :options="['' => __('Not set')] + $locationOptions" :value="(string) old('work_location_id', $user->work_location_id ?? '')" full-width class="w-full" />
            @error('work_location_id')
                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
            @enderror
        </div>
    </div>

    {{-- Own desk rules. Empty = the shop-wide number from Settings, shown as the placeholder. --}}
    <div class="mt-2 border-t border-gray-100 pt-4">
        <p class="text-sm font-semibold text-gray-800">{{ __('Order desk') }}</p>
        <p class="mb-3 text-xs text-gray-500">{{ __('Leave a box empty to use the shop setting. Website orders 0 = this person gets no website orders (for example chat only).') }}</p>
        <div class="grid gap-x-4 grid-cols-2 md:grid-cols-4">
            <x-form.input name="desk_limit" type="number" min="0" max="50" :label="__('Orders at a time')" :value="$user->desk_limit" :placeholder="__('Shop: :n', ['n' => settings('desk.active_limit')])" />
            <x-form.input name="desk_hold_limit" type="number" min="0" max="50" :label="__('Holds at a time')" :value="$user->desk_hold_limit" :placeholder="__('Shop: :n', ['n' => settings('desk.hold_limit')])" />
            <x-form.input name="desk_timer_minutes" type="number" min="1" max="240" :label="__('Time limit (min)')" :value="$user->desk_timer_minutes" :placeholder="__('Shop: :n', ['n' => settings('desk.action_timer_minutes')])" />
            <x-form.input name="desk_extend_minutes" type="number" min="1" max="60" :label="__('Extra time (min)')" :value="$user->desk_extend_minutes" :placeholder="__('Shop: :n', ['n' => settings('desk.extend_minutes')])" />
            <x-form.input name="desk_extend_daily_limit" type="number" min="0" max="100" :label="__('Extra times a day')" :value="$user->desk_extend_daily_limit" :placeholder="__('Shop: :n', ['n' => settings('desk.extend_daily_limit')])" />
        </div>
        <div class="mb-4 md:w-1/2">
            <label class="mb-2 block text-sm font-medium text-gray-700">{{ __('Voice alerts') }}</label>
            <x-simple-select name="desk_voice" :options="['' => settings('desk.voice_alerts') ? __('Shop setting (on)') : __('Shop setting (off)'), '1' => __('On'), '0' => __('Off')]"
                :value="old('desk_voice', $user->desk_voice === null ? '' : (string) (int) $user->desk_voice)" full-width class="w-full" />
            @error('desk_voice')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
        </div>
    </div>

    {{-- Pay for the Scorecard. Hidden from roles that may not see salaries. --}}
    @if (auth()->user()->canSeeField('salary'))
        @php($salaryNow = $user->exists ? \Illuminate\Support\Facades\DB::table('staff_salaries')->where('user_id', $user->id)->orderByDesc('from_month')->first(['monthly_salary', 'from_month']) : null)
        <div class="mt-2 border-t border-gray-100 pt-4">
            <p class="text-sm font-semibold text-gray-800">{{ __('Pay') }}</p>
            <p class="mb-3 text-xs text-gray-500">{{ __('Fixed monthly salary. A change counts from the month you pick; earlier months keep their amount. The month-end bonus is set on the Scorecard.') }}</p>
            <div class="grid gap-3 md:grid-cols-2">
                <div>
                    <x-form.input name="monthly_salary" type="number" min="0" step="1" :label="__('Monthly salary (৳)')" :value="$salaryNow ? $salaryNow->monthly_salary + 0 : null" />
                    @if ($salaryNow)<p class="-mt-2 text-xs text-gray-500">{{ __('Since :m', ['m' => \Illuminate\Support\Carbon::parse($salaryNow->from_month)->format('F Y')]) }}</p>@endif
                </div>
                <div>
                    <p class="mb-1 text-sm font-medium text-gray-700">{{ __('A change counts from') }}</p>
                    <x-simple-select name="salary_from" :value="today()->format('Y-m')" full-width class="w-full"
                        :options="collect(range(-3, 2))->mapWithKeys(fn ($i) => [today()->startOfMonth()->addMonths($i)->format('Y-m') => today()->startOfMonth()->addMonths($i)->format('F Y')])->all()" />
                </div>
            </div>
        </div>
    @endif

    {{-- Which chats this person answers: only these show in their Communication window. --}}
    @php($chatChannels = \App\Models\ChatChannel::where('is_active', true)->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'type']))
    @if ($chatChannels->isNotEmpty())
        @php($mine = old('chat_channels', $user->exists ? $user->chatChannels()->pluck('chat_channels.id')->all() : []))
        <div class="mt-2 border-t border-gray-100 pt-4">
            <p class="text-sm font-semibold text-gray-800">{{ __('Communication channels') }}</p>
            <p class="mb-3 text-xs text-gray-500">{{ __('The chats this person answers. Only these show in their Communication window.') }}</p>
            <input type="hidden" name="chat_channels_shown" value="1">
            <div class="flex flex-wrap gap-2">
                @foreach ($chatChannels as $c)
                    <label class="flex cursor-pointer items-center gap-2 rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-700 has-[:checked]:border-primary has-[:checked]:bg-primary-soft has-[:checked]:text-primary">
                        <input type="checkbox" name="chat_channels[]" value="{{ $c->id }}" @checked(in_array($c->id, array_map('intval', (array) $mine), true)) class="rounded border-gray-300 text-primary focus:ring-primary">
                        <x-channel-icon :type="$c->type" size="xs" title="{{ __(\App\Models\ChatChannel::TYPES[$c->type] ?? 'Other') }}" />
                        {{ $c->name }}
                    </label>
                @endforeach
            </div>
        </div>
    @endif

    @if ($canChangeLogin)
    <div class="mt-2 border-t border-gray-100 pt-4">
        <p class="mb-3 text-sm font-semibold text-gray-800">{{ $user->exists ? __('Reset password') : __('Password') }}</p>
        @if ($user->exists)
            <p class="mb-3 text-xs text-gray-500">{{ __('Leave empty to keep the current password. A new password logs them out everywhere.') }}</p>
        @endif
        <div class="grid gap-x-4 md:grid-cols-2">
            <x-form.input name="password" type="password" :label="__('New password')" autocomplete="new-password" :required="! $user->exists" />
            <x-form.input name="password_confirmation" type="password" :label="__('Confirm password')" autocomplete="new-password" :required="! $user->exists" />
        </div>
    </div>
    @else
        <p class="mt-2 border-t border-gray-100 pt-4 text-xs text-gray-500">{{ __('Only the Super Admin changes the login email or password of someone else.') }}</p>
    @endif

    <div class="flex items-center gap-2">
        <button type="submit" class="rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white hover:bg-primary-dark">{{ __('Save') }}</button>
        <a href="{{ route('users.index') }}" class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('Cancel') }}</a>
    </div>
</div>
