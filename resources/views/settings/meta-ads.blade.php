@php($input = 'w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-primary focus:outline-none')
@php($check = session('metaCheck'))

<x-layouts.app :heading="__('Connections')">
    <x-connections-tabs active="meta" />
    <p class="mb-4 text-sm text-gray-500">{{ __('With a Meta token, each ad account\'s daily spend comes in by itself every 30 minutes (the last 3 days each time). A day typed or imported by hand is never written over.') }}</p>

    <div class="grid gap-6 lg:grid-cols-2">
        <x-card :title="__('Token')">
            @if ($saved)
                <div class="rounded-lg border border-green-200 bg-green-50 p-3 text-sm text-green-800">
                    <p class="font-semibold">{{ __('Token saved') }}</p>
                    <p class="mt-0.5">{{ \Illuminate\Support\Carbon::parse($saved->updated_at)->format('d M Y, h:i A') }}@if ($saved->by_name) · {{ $saved->by_name }}@endif</p>
                </div>
            @elseif ($fromServer)
                <p class="rounded-lg bg-gray-50 px-3 py-2 text-sm text-gray-700">{{ __('A token is set in the server settings. A token pasted here is used instead.') }}</p>
            @else
                <p class="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">{{ __('No token yet: ad spend is not pulled from Meta.') }}</p>
            @endif

            <form method="POST" action="{{ route('settings.meta-ads.save') }}" class="mt-4" x-data="{ busy: false }" @submit="busy = true">
                @csrf
                <label for="meta-token" class="mb-1 block text-sm font-medium text-gray-700">{{ $saved ? __('Paste a new token') : __('Paste the token') }}</label>
                <input id="meta-token" name="token" type="password" autocomplete="off" spellcheck="false" required class="{{ $input }} font-mono">
                @error('token')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                <p class="mt-1 text-xs text-gray-500">{{ __('Kept encrypted and never shown again. Saving checks it with every ad account below.') }}</p>
                <x-button class="mt-3" x-bind:disabled="busy"><span x-text="busy ? @js(__('Saving...')) : @js(__('Save and check'))">{{ __('Save and check') }}</span></x-button>
            </form>

            @if ($saved)
                <form method="POST" action="{{ route('settings.meta-ads.forget') }}" id="meta-token-forget" class="mt-4 border-t border-gray-100 pt-4">
                    @csrf @method('DELETE')
                    <x-button type="button" variant="danger-outline" size="sm" x-data @click="$dispatch('open-confirm', { id: 'meta-token-forget', form: 'meta-token-forget' })">{{ __('Remove token') }}</x-button>
                </form>
            @endif
        </x-card>

        <x-card :title="__('Ad accounts')">
            <div class="divide-y divide-gray-100">
                @forelse ($accounts as $a)
                    @php($r = $check['rows'][$a->id] ?? null)
                    <div class="py-2 text-sm">
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-medium text-gray-800">{{ $a->name }}@unless ($a->is_active) <span class="text-xs font-normal text-gray-400">· {{ __('Stopped') }}</span>@endunless</span>
                            <span class="font-mono text-xs text-gray-500">{{ $a->external_id ?: __('no ID') }}</span>
                        </div>
                        @if ($r)
                            <p class="mt-0.5 break-words text-xs {{ $r['ok'] ? 'text-green-700' : 'text-red-600' }}">{{ $r['ok'] ? __('Reached:') : __('Not reached:') }} {{ $r['text'] }}</p>
                        @endif
                    </div>
                @empty
                    <p class="text-sm text-gray-400">{{ __('No Meta ad accounts yet. Add them on Marketing.') }}</p>
                @endforelse
            </div>
            @if ($check)
                <p class="mt-2 text-xs text-gray-500">{{ __('Checked :t', ['t' => $check['at']]) }}</p>
            @endif
            @if ($saved || $fromServer)
                <form method="POST" action="{{ route('settings.meta-ads.check') }}" class="mt-3" x-data="{ busy: false }" @submit="busy = true">
                    @csrf
                    <x-button variant="secondary" size="sm" x-bind:disabled="busy"><span x-text="busy ? @js(__('Checking...')) : @js(__('Check again'))">{{ __('Check again') }}</span></x-button>
                </form>
            @endif
            <p class="mt-3 text-xs text-gray-500">{{ __('An account ID is changed on Marketing, with Edit beside the account.') }}</p>
        </x-card>
    </div>

    <x-confirm-modal id="meta-token-forget" :verb="__('Remove')" :message="__('Ad spend stops coming from Meta. Days already pulled stay.')" />
</x-layouts.app>
