{{-- A new device (or 7 days passed): the code from Google Authenticator, or a backup code. --}}
<x-layouts.guest :title="__('Authenticator code')">
    <h2 class="text-lg font-semibold text-gray-900">{{ __('Authenticator code') }}</h2>
    <p class="mt-1 mb-4 text-sm text-gray-600">{{ __('Open Google Authenticator on your phone and type the 6 digits shown for T5 CRM. This device is then remembered for 7 days.') }}</p>
    <form method="POST" action="{{ route('two-factor.verify') }}" x-data="{ busy: false }" @submit="busy = true">
        @csrf
        <x-form.input name="code" :label="__('Code')" required autofocus inputmode="numeric" autocomplete="one-time-code" maxlength="11" placeholder="123456" />
        <button type="submit" :disabled="busy" class="w-full rounded-lg bg-primary px-6 py-2.5 text-sm font-medium text-white hover:bg-primary-dark disabled:opacity-60">{{ __('Continue') }}</button>
    </form>
    <p class="mt-3 text-xs text-gray-500">{{ __('Lost your phone? Type one of your backup codes instead, or ask your manager to reset your authenticator.') }}</p>
    <form method="POST" action="{{ route('logout') }}" class="mt-3 text-center">@csrf<button class="text-sm text-gray-500 underline">{{ __('Log out') }}</button></form>
</x-layouts.guest>
