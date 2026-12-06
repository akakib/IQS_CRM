{{-- The tabs of the Sales report (owner 2026-12-06): each portion on its own, with its own Print / PDF and Excel. My list is apart.
     $active = the open tab; $from / $to / $stage carry over (My list has no dates: the others open on today). --}}
@php
    $keep = array_filter(['from' => $from ?? null, 'to' => $to ?? null, 'stage' => $stage]);
    $by = \App\Services\Reports\SalesReport::periodBy($from ?? today()->toDateString(), $to ?? today()->toDateString());
    $link = fn (string $tab) => route('sales-report.index', $tab === 'all' ? $keep : ['tab' => $tab] + $keep);
@endphp
<x-tabs :active="$active" :tabs="[
    'all' => [__('All sales'), $link('all')],
    'team' => [__('Team'), $link('team')],
    'time' => [['hour' => __('By hour'), 'month' => __('By month')][$by] ?? __('By day'), $link('time')],
    'items' => [__('Top items'), $link('items')],
    'categories' => [__('By category'), $link('categories')],
    'mine' => [__('My list'), route('sales-report.index', ['tab' => 'mine', 'stage' => $stage])],
]" />
