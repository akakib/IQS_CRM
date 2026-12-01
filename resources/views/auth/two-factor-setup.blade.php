{{-- First sign-in after Google Authenticator was turned on: scan the QR with the app, type its code once. --}}
<x-layouts.guest :title="__('Set up Google Authenticator')">
    <h2 class="text-lg font-semibold text-gray-900">{{ __('Set up Google Authenticator') }}</h2>
    <ol class="mt-2 list-decimal space-y-1 pl-5 text-sm text-gray-600">
        <li>{{ __('Install Google Authenticator on your phone (Play Store or App Store).') }}</li>
        <li>{{ __('In the app tap +, then Scan a QR code, and scan this one.') }}</li>
        <li>{{ __('Type the 6 digits the app shows for T5 CRM.') }}</li>
    </ol>
    <div x-data="{ svg: '' }" x-init="svg = await window.iqsQrSvg(@js($uri))" class="mx-auto my-4 size-52 rounded-lg border border-gray-200 bg-white p-2">
        <div x-html="svg" class="size-full [&_svg]:size-full"></div>
    </div>
    <p class="text-center text-xs text-gray-500">{{ __('Setting it up on this same phone? In the app choose Enter a setup key and type:') }}</p>
    <p class="mt-1 select-all break-all text-center font-mono text-sm font-semibold tracking-wider text-gray-900">{{ $secret }}</p>

    <form method="POST" action="{{ route('two-factor.confirm') }}" class="mt-5" x-data="{ busy: false }" @submit="busy = true">
        @csrf
        <x-form.input name="code" :label="__('6-digit code')" required autofocus inputmode="numeric" autocomplete="one-time-code" maxlength="7" placeholder="123456" />
        <button type="submit" :disabled="busy" class="w-full rounded-lg bg-primary px-6 py-2.5 text-sm font-medium text-white hover:bg-primary-dark disabled:opacity-60">{{ __('Turn on') }}</button>
    </form>
    <form method="POST" action="{{ route('logout') }}" class="mt-3 text-center">@csrf<button class="text-sm text-gray-500 underline">{{ __('Log out') }}</button></form>
</x-layouts.guest>
