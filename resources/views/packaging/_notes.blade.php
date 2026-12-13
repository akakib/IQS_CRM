@php $cn = \App\Support\Phone::hideIn($o->customer_note ?? null); $pn = \App\Support\Phone::hideIn($o->packer_note ?? null); @endphp
@if ($cn)<p class="rounded-xl bg-amber-50 px-3 py-2 text-sm font-medium text-amber-900">{{ __('Customer note') }}: {{ $cn }}</p>@endif
@if ($pn)<p class="whitespace-pre-line rounded-xl bg-orange-50 px-3 py-2 text-sm font-medium text-orange-900">{{ __('For packer') }}: {{ $pn }}</p>@endif
