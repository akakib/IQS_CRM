{{-- Shown once, right after setup: ten backup codes for a lost or changed phone. --}}
<x-layouts.guest :title="__('Backup codes')">
    <h2 class="text-lg font-semibold text-gray-900">{{ __('Google Authenticator is on') }}</h2>
    <p class="mt-1 text-sm text-gray-600">{{ __('Keep these backup codes somewhere safe (a photo or on paper). If your phone is lost, each one signs you in once instead of the app\'s code. They are shown only now.') }}</p>
    <div class="my-4 grid grid-cols-2 gap-2 rounded-lg bg-gray-50 p-3 font-mono text-sm font-semibold text-gray-900">
        @foreach ($codes as $code)<span class="select-all text-center">{{ $code }}</span>@endforeach
    </div>
    <a href="{{ auth()->user()->homeUrl() }}" class="block w-full rounded-lg bg-primary px-6 py-2.5 text-center text-sm font-medium text-white hover:bg-primary-dark">{{ __('I saved them, continue') }}</a>
</x-layouts.guest>
