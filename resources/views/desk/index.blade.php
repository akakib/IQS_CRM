@php
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Js;

    $tabLabels = ['verify' => __('Verify'), 'call' => __('Call'), 'again' => __('Call again'), 'hold' => __('On hold'), 'preorder' => __('Pre-order'), 'send' => __('Booking failed'), 'packaging' => __('Packaging')]
        + ['courier' => __('With courier'), 'delivered' => __('Delivered'), 'returned' => __('Returned'), 'cancelled' => __('Cancelled')];
    $found = $tab === 'found'; // a search across every stage: one list, each row with its stage
    // Every link on the page keeps the search, the dates and the filters.
    $url = fn (array $q) => route('desk.index', array_filter($q + $keep, fn ($v) => $v !== null));
    $key = $order ? $statuses[$order->status_id]['key'] : null;
    $isMine = $order && $order->moderator_id === auth()->id();
    // Out of stock or pre-order here (before Confirm): the orange box, Edit order ringed, Hold opens on Waiting for stock.
    $stockShort = $order && in_array($key, ['new', 'record_verified', 'no_answer', 'hold'], true) ? app(\App\Services\Orders\OrderService::class)->stockIssues($order) : [];
    $stockOutId = $stockShort ? ($stockOutReasonId ?? null) : null;
    $canEdit = $order && ($statuses[$order->status_id]['edit_policy'] ?? 'locked') !== 'locked';
    // Everything here, the customer takes some items now and the rest later (owner 2026-12-22); with a short item the orange box offers it.
    // Two paid items at least (read from the items already on the page), then one read of the lines for the check and the popup.
    $splitter = app(\App\Services\Orders\SplitDelivery::class);
    $splitAll = $order && $canEdit && ! $stockShort && in_array($key, ['new', 'record_verified', 'no_answer', 'hold'], true) && auth()->user()->can('orders.edit')
        && collect($detail['items'] ?? [])->where('line_total', '>', 0)->count() >= 2 && $splitter->refusal($order) === null
        ? $splitter->lines($order) : null;
    $atLimit = $limit === 0 || $inHand > 0; // a batch at a time: the usual orders plus advance holds not called yet
    $age = fn ($t) => $t ? Carbon::parse($t)->diffForHumans(now(), ['short' => true, 'syntax' => Carbon::DIFF_ABSOLUTE, 'parts' => 1]) : '';
    $money = fn ($v) => '৳'.number_format((float) $v);
    $secondsLeft = fn ($t) => $t ? max(0, (int) now()->diffInSeconds(Carbon::parse($t), false)) : null;
    $noteIcon = ['status' => '●', 'call' => '☎', 'chat' => '✉', 'payment' => '৳', 'assignment' => '👤', 'amendment' => '✎', 'courier' => '🚚', 'verification' => '✓', 'rider' => '🛵'];
    $stock = ['in_stock' => ['green', __('In stock')], 'backorder' => ['amber', __('Pre-order')], 'out_of_stock' => ['red', __('Out of stock')]];
    $guide = [
        'new' => __('Check the record: name, phone, address and items. Then call.'),
        'record_verified' => __('Call the customer and confirm the order.'),
        'no_answer' => __('No response before. Call again.'),
        'hold' => __('On hold. Resume it when the reason is solved.'),
        'confirmed' => __('Confirmed. Send it to packaging: the courier is booked for you.'),
    ];
    $input = 'w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-primary focus:outline-none';
    $showDetailOnPhone = request()->filled('order') && $order && ! $lost;
    // The one order whose timer is running: the open one, or another of mine.
    $armed = $order && $order->action_due_at && $isMine ? $order : $timed;
    $armedSeconds = $armed ? $secondsLeft($armed->action_due_at) : 0;
    $armedIsOpen = $armed && $order && $armed->id === $order->id;
    $canExtend = $armed && ! $armed->timer_extended_at && $extendsLeft > 0;
    // embed=1: one order inside the Order activity popup (no list, no tabs, no header).
    $embed = request()->boolean('embed');
    // back=activity: opened from the Order activity board, so an action goes back to that board.
    $toActivity = ! $embed && request('back') === 'activity' && auth()->user()->can('orders.reassign');
    // The bottom bar's Orders badge: this page already knows how many are in their hand (no second count).
    view()->share('navInHand', (int) $inHand);
@endphp

<x-dynamic-component :component="$embed ? 'layouts.embed' : 'layouts.app'" :heading="__('Order management')">
<div @iqs-pulse.window="follow($event.detail.mine)" x-data="{
        reasonMode: null, reason: null, holdDate: null, stockOut: @js($stockOutId), stockReasons: @js(app(\App\Services\Orders\DeskService::class)->stockReasonIds()),
        // Live list: when the orders in their hand change (one given, taken back, a call due), the tabs and the list
        // update by themselves. Nothing open: the page reloads. An order open (maybe mid-typing): only the list and
        // tabs are swapped, the open order stays as it is.
        mineSeen: null,
        async follow(mine) {
            if (this.mineSeen === null || mine === this.mineSeen) { this.mineSeen = mine; return }
            this.mineSeen = mine;
            const open = window.iqsOpenOrder || null;
            if (! open || ! mine.split(',').includes(String(open))) { location.reload(); return }
            try {
                const html = await (await fetch(location.href, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })).text();
                const doc = new DOMParser().parseFromString(html, 'text/html');
                for (const id of ['desk-tabs', 'desk-list']) {
                    const fresh = doc.getElementById(id), here = document.getElementById(id);
                    if (fresh && here) here.innerHTML = fresh.innerHTML;
                }
            } catch (e) {}
        },
        openReason(mode) { this.reasonMode = mode; this.reason = mode === 'hold' && this.stockOut ? this.stockOut : null },
        // A call saved as Wrong number: Cancel opens with Wrong number picked (only where Cancel is offered).
        wrongNumber(id) { if (document.querySelector('[data-key=x]')) { this.openReason('cancel'); this.reason = id } },
        keys(e) {
            if (e.ctrlKey || e.metaKey || e.altKey || ['INPUT', 'TEXTAREA', 'SELECT'].includes(e.target.tagName)) return;
            // Every shortcut needs Shift, so a stray key press never acts on an order.
            // e.code, not e.key: Shift turns 1 into ! and the code stays Digit1.
            if (!e.shiftKey) return;
            const k = e.code.startsWith('Key') ? e.code.slice(3).toLowerCase() : (e.code.startsWith('Digit') ? e.code.slice(5) : null);
            if (!k) return;
            if (this.reasonMode) {
                const pick = this.$root.querySelector(`[data-reason='${this.reasonMode}-${k}']`);
                if (pick) { pick.click(); e.preventDefault() }
                return;
            }
            if (k === 'j' || k === 'k') {
                const rows = [...this.$root.querySelectorAll('[data-row]')];
                const i = rows.findIndex(r => r.dataset.current === '1');
                const next = rows[k === 'j' ? i + 1 : i - 1];
                if (next) { window.location = next.href; e.preventDefault() }
                return;
            }
            const btn = this.$root.querySelector(`[data-key='${k}']:not([disabled])`);
            if (btn) { btn.click(); e.preventDefault() }
        },
    }" @keydown.window="keys($event)" @desk-cancel-wrong.window="wrongNumber({{ (int) array_search('Wrong number', $reasons['cancel'] ?? []) }})">

    {{-- An action that did not go through says why (the hold limit has its own box with "Ask your manager"). --}}
    @if ($errors->any() && ! $errors->has('hold_limit'))
        <div class="mb-4 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
            @foreach (array_unique($errors->all()) as $message)<p>{{ $message }}</p>@endforeach
        </div>
    @endif
    @unless ($embed)
    {{-- The top of the page, laid out as on the Hisab desk in this app's colours. A phone: Everyone / Mine with Sync
         and the green + (New order) on one row, then search with the dates and Filters beside it; then the box of
         waiting orders with Take next on its right. A computer: the same pieces on one row.
         Search and filters change the page in place (desk-filters.js). --}}
    @php $anyWaiting = $waiting + $advanceWaiting; @endphp
    @php $filtersOn = count(array_intersect_key($keep, ['moderator' => 1, 'channel' => 1, 'source' => 1, 'type' => 1])); @endphp
    <div x-data="deskFilters({ range: @js($range === 'open' ? '' : $range), who: @js($wide && ! $everyone ? 'mine' : ''), base: @js(route('desk.index')) })"
        {{-- The Filters sheet lives in this card: while it is open the card goes over the bottom bar and the top bar. --}}
        :style="sheet ? 'z-index: 60' : ''"
        {{-- relative z-20: an open picker (dates, person, channel, where a new order came from) lies over the boxes and tabs under this card. --}}
        @class(['relative z-20 mb-3 flex-wrap items-center gap-2 rounded-xl border border-gray-200 bg-white p-2 sm:p-3', 'flex' => ! $showDetailOnPhone, 'hidden lg:flex' => $showDetailOnPhone])>
        @if ($wide)
            {{-- A phone: two columns that line up. Everyone / Mine is as wide as the search under it, and the two
                 square buttons beside it are together as wide as the dates and Filters under them. --}}
            <div class="order-1 grid h-10 min-w-0 grid-cols-2 overflow-hidden rounded-lg border border-gray-300 text-center text-sm max-md:flex-1 md:h-9 md:shrink-0">
                <button type="button" @click="setWho('')" class="flex items-center justify-center px-4 font-medium md:px-3" :class="who === 'mine' ? 'text-gray-600 hover:bg-gray-50' : 'bg-primary text-white'">{{ __('Everyone') }}</button>
                <button type="button" @click="setWho('mine')" class="flex items-center justify-center border-l border-gray-300 px-4 font-medium md:px-3" :class="who === 'mine' ? 'bg-primary text-white' : 'text-gray-600 hover:bg-gray-50'">{{ __('Mine') }}</button>
            </div>
        @endif
        {{-- Sync and New order: after Everyone / Mine on a phone (a moderator: after the search), last on a computer. --}}
        <div @class(['flex shrink-0 items-center gap-2 md:order-4', 'order-2 max-md:w-34' => $wide, 'order-4' => ! $wide])>
        @if ($wide)
            <button type="button" @click="sheet = true" class="relative flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-gray-300 text-gray-600 md:hidden" aria-label="{{ __('Filters') }}">
                <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" d="M4 6h16M7 12h10M10 18h4"/></svg>
                <span x-show="n" x-cloak class="absolute -right-1 -top-1 rounded-full bg-primary px-1.5 text-[10px] font-semibold text-white" x-text="n">{{ $filtersOn }}</span>
            </button>
        @endif
        <x-website-sync compact />
        @can('orders.create')
            {{-- New order: first "where from?", so every order counts for its number or page. --}}
            @php $myChannels = app(\App\Services\Work\ChatService::class)->channelsFor(auth()->user()); @endphp
            <div class="relative" x-data="{ pick: false, go(url) { this.pick = false; window.dispatchEvent(new CustomEvent('order-new', { detail: url })) } }" @click.outside="pick = false" @keydown.escape.window="pick = false">
                <x-button type="button" variant="secondary" class="max-sm:w-10 max-sm:border-blue-600 max-sm:bg-blue-600 max-sm:hover:bg-blue-700 max-sm:h-10 max-sm:min-h-0 max-sm:px-0 max-sm:py-0 max-sm:text-lg max-sm:leading-none max-sm:text-white sm:w-auto" data-key="o" aria-label="{{ __('New order') }}"
                    @click="{{ $myChannels->isEmpty() ? 'go('.\Illuminate\Support\Js::from(route('orders.create', ['embed' => 1])).')' : 'pick = ! pick' }}">
                    + <span class="max-sm:hidden">{{ __('New order') }}</span> <kbd class="hidden rounded bg-gray-100 px-1.5 text-[11px] text-gray-500 lg:inline">⇧O</kbd>
                </x-button>
                @if ($myChannels->isNotEmpty())
                    <div x-show="pick" x-cloak x-transition class="absolute right-0 z-40 mt-2 w-64 rounded-xl border border-gray-200 bg-white py-1 shadow-lg sm:w-72">
                        <p class="px-3 pb-1 pt-2 text-xs font-semibold uppercase tracking-wide text-gray-500">{{ __('Where did it come from?') }}</p>
                        @foreach ($myChannels as $c)
                            <button type="button" @click="go(@js(route('orders.create', ['chat_channel' => $c->id, 'embed' => 1])))" class="flex w-full items-center gap-3 px-3 py-2 text-left text-sm hover:bg-gray-50">
                                <x-channel-icon :type="$c->type" class="!h-7 !w-7" /> <span class="min-w-0 truncate text-gray-800">{{ $c->name }}</span>
                            </button>
                        @endforeach
                        <button type="button" @click="go(@js(route('orders.create', ['channel' => 'phone', 'embed' => 1])))" class="flex w-full items-center gap-3 border-t border-gray-100 px-3 py-2 text-left text-sm hover:bg-gray-50">
                            <x-channel-icon type="call" class="!h-7 !w-7" /> <span class="text-gray-800">{{ __('Customer called') }}</span>
                        </button>
                        <button type="button" @click="go(@js(route('orders.create', ['embed' => 1])))" class="flex w-full items-center gap-3 px-3 py-2 text-left text-sm hover:bg-gray-50">
                            <x-channel-icon type="other" class="!h-7 !w-7" /> <span class="text-gray-800">{{ __('Somewhere else') }}</span>
                        </button>
                    </div>
                @endif
            </div>
        @endcan
        </div>
    {{-- Search for everyone (a moderator: their own orders). Owner and managers: everyone's orders or their own,
         dates, who has it, where it came from, and Export; all of it changes the page in place (desk-filters.js).
         A phone, as on the Hisab desk: Everyone / Mine on top, then search with the dates beside it; person, channel
         and Export open from Filters as a sheet. A computer: one row. --}}
        <form method="GET" action="{{ route('desk.index') }}" x-ref="f" @submit.prevent="go()"
            @select-change="if ($event.target.closest('[data-range]')) range = $event.detail; setTimeout(() => go(), 0)"
            @class(['order-3 min-w-0 flex-wrap items-center gap-2 md:flex-1', 'w-full' => $wide, 'flex-1' => ! $wide, 'flex'])>
        <input type="hidden" name="tab" value="{{ $tab }}">
        @if ($wide)
            <input type="hidden" name="who" :value="who">
        @endif
        <input type="search" name="q" value="{{ $term }}" maxlength="60" enterkeyhint="search" placeholder="{{ __('CN, phone, order, name') }}" aria-label="{{ __('Search by name, phone, order number or CN') }}" title="{{ __('Name, phone, order number or CN') }}"
            x-init="if ($el.value) { $el.focus(); $el.setSelectionRange($el.value.length, $el.value.length) }"
            @input.debounce.500ms="go()" @keydown.enter.prevent="go()"
            class="h-10 min-w-0 flex-1 text-ellipsis rounded-lg border border-gray-300 px-3 text-sm placeholder:text-ellipsis focus:border-primary focus:outline-none max-md:px-2.5 max-md:placeholder:text-[13px] md:h-9 md:min-w-40 md:max-w-xs">
        {{-- Dates for everyone: a moderator filters their own orders by day too. --}}
            <div @class(['flex shrink-0 items-center gap-2 md:contents', 'max-md:w-34' => $wide])>
            <span data-range class="min-w-0 max-md:flex-1 max-md:[&>div]:w-full max-md:[&>div>button]:w-full md:shrink-0"><x-simple-select name="range" :options="['' => __('All open'), 'today' => __('Today'), 'yesterday' => __('Yesterday'), '7' => __('7 days'), '30' => __('30 days'), 'custom' => __('Custom dates')]" :value="$range === 'open' ? '' : $range" /></span>
            </div>
            {{-- Custom dates: the two days show as soon as it is picked, no reload. --}}
            <div x-show="range === 'custom'" x-cloak class="grid w-full grid-cols-2 gap-2 md:flex md:w-auto">
                <input type="date" name="from" value="{{ $from->toDateString() }}" @change="go()" class="h-10 min-w-0 rounded-lg border border-gray-300 px-2 text-sm md:h-9" aria-label="{{ __('From') }}">
                <input type="date" name="to" value="{{ $to->toDateString() }}" @change="go()" class="h-10 min-w-0 rounded-lg border border-gray-300 px-2 text-sm md:h-9" aria-label="{{ __('To') }}">
            </div>
        @if ($wide)
            <div x-show="sheet" x-cloak @click="sheet = false" class="fixed inset-0 z-40 bg-black/40 md:hidden"></div>
            {{-- A phone's sheet: an open picker's list sits in the sheet itself (not floating past the screen edge),
                 and the sheet scrolls when it grows tall. --}}
            <div :class="sheet ? 'fixed inset-x-0 bottom-0 z-50 grid max-h-[85dvh] overflow-y-auto rounded-t-2xl bg-white p-5 pb-8 shadow-2xl max-md:[&_.absolute.z-30]:static max-md:[&_.absolute.z-30]:shadow-none' : 'hidden'"
                class="gap-2.5 md:static md:z-auto md:flex md:flex-1 md:items-center md:gap-2 md:rounded-none md:p-0 md:pb-0 md:shadow-none">
                <p class="mb-1 text-sm font-semibold text-gray-800 md:hidden">{{ __('Filters') }}</p>
                <span x-show="who !== 'mine'" class="contents max-md:[&>div>button]:w-full"><x-simple-select name="moderator" :options="['' => __('Anyone')] + $staffOptions" :value="(string) ($staffId ?? '')" /></span>
                {{-- Where an order came from is one list (owner 2026-11-29): Source holds the platforms (Facebook, Google...) and
                     the places an order is taken that are not a platform (Website, Messenger, Phone call...); Medium is Ads or Organic.
                     The list also has any other platform orders already carry (1 small query on an indexed column). --}}
                @php
                    $pf = array_map('__', \App\Models\Order::PLATFORMS);
                    $ch = array_map('__', \App\Models\Order::CHANNELS);
                    $sourceOptions = ['web' => $ch['web']] + array_diff_key($pf, ['direct' => 1, 'other' => 1]) + array_diff_key($ch, ['other' => 1]) + ['direct' => $pf['direct'], 'other' => $pf['other']];
                    foreach (\Illuminate\Support\Facades\DB::table('orders')->whereNotNull('ad_source')->distinct()->limit(50)->pluck('ad_source') as $k) { $sourceOptions[$pf = \App\Models\Order::platformOf($k)] ??= \Illuminate\Support\Str::headline($pf); }
                @endphp
                <span class="contents max-md:[&>div>button]:w-full"><x-simple-select name="source" :options="['' => __('Any source')] + $sourceOptions" :value="$source ?? ''" /></span>
                <span class="contents max-md:[&>div>button]:w-full"><x-simple-select name="type" :options="['' => __('Any medium'), 'ads' => __('Ads'), 'organic' => __('Organic')]" :value="$type ?? ''" /></span>
                <div class="mt-2 flex items-center gap-2 md:ml-auto md:mt-0">
                    @if ($keep)
                        <a href="{{ route('desk.index', ['tab' => $tab]) }}" class="flex h-10 items-center rounded-lg border border-gray-300 px-3 text-sm text-gray-600 hover:bg-gray-50 md:h-9">{{ __('Clear') }}</a>
                    @endif
                    <x-order-export :from="$range === 'open' ? today()->subDays(29)->toDateString() : $from->toDateString()" :to="$to->toDateString()" :staff="$staffId"
                        :people="collect($staffOptions)->map(fn ($name, $id) => (object) ['id' => $id, 'name' => $name])->values()" />
                    <button type="button" @click="sheet = false" class="ml-auto h-10 rounded-lg bg-primary px-4 text-sm font-medium text-white md:hidden">{{ __('Done') }}</button>
                </div>
            </div>
        @elseif ($keep)
            <a href="{{ route('desk.index', ['tab' => $tab]) }}" class="flex h-10 shrink-0 items-center rounded-lg border border-gray-300 px-3 text-sm text-gray-600 hover:bg-gray-50 md:h-9">{{ __('Clear') }}</a>
        @endif
        </form>
    </div>

    {{-- New orders: nobody picks; "Take next" always gives the oldest one. --}}
    {{-- A phone: Take next sits on the right when its label is short, and takes the row under when it is long. --}}
    <div @class(['mb-3 flex-wrap items-center justify-between gap-x-3 gap-y-2.5 rounded-xl border border-gray-200 bg-white p-3 sm:mb-4 sm:p-4', 'flex' => ! $showDetailOnPhone, 'hidden lg:flex' => $showDetailOnPhone])>
        <div class="flex min-w-[11rem] flex-1 items-center gap-3 sm:gap-4" x-data="{ n: {{ $anyWaiting }}, adv: {{ $advanceWaiting }},
                label() { return this.n === 0 ? @js(__('No new orders')) : (this.adv === this.n ? (this.n === 1 ? @js(__('1 order waiting for its advance')) : this.n + ' ' + @js(__('orders waiting for their advance'))) : (this.n === 1 ? @js(__('New order waiting')) : @js(__('New orders waiting')))) } }"
            @iqs-pulse.window="n = $event.detail.waiting; adv = $event.detail.advance_waiting">
            <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl text-base font-bold tabular-nums sm:h-12 sm:w-12 sm:text-lg" :class="n ? 'bg-primary text-white' : 'bg-gray-100 text-gray-400'" x-text="n">{{ $anyWaiting }}</div>
            <div class="min-w-0">
                <p class="truncate text-sm font-semibold text-gray-800" x-text="label()">
                    @if (! $waiting && $advanceWaiting)
                        {{ trans_choice('{1} 1 order waiting for its advance|[2,*] :n orders waiting for their advance', $advanceWaiting, ['n' => $advanceWaiting]) }}
                    @else
                        {{ trans_choice('{0} No new orders|{1} New order waiting|[2,*] New orders waiting', $waiting) }}
                    @endif
                </p>
                <p class="truncate text-xs text-gray-500 sm:whitespace-normal">
                    @if ($waiting) {{ __('Oldest: :t ago', ['t' => $age($oldestWaiting)]) }} · @endif
                    @if ($waiting && $advanceWaiting) {{ __(':n waiting for advance', ['n' => $advanceWaiting]) }} · @endif
                    {{ $limit === 1 ? ($inHand ? __('One order at a time: finish yours to take the next') : __('One order at a time')) : __('You hold :a of :l', ['a' => $inHand, 'l' => $limit]) }}
                    @if ($counts['again']) · {{ __('Call again: :d due now, :n in all', ['d' => $counts['again_due'], 'n' => $counts['again']]) }} @endif
                </p>
            </div>
        </div>
        @if ($canTake)
            <form method="POST" action="{{ route('desk.next') }}" class="max-sm:flex-1" x-data="{ n: {{ $anyWaiting }}, adv: {{ $advanceWaiting }} }" @iqs-pulse.window="n = $event.detail.waiting; adv = $event.detail.advance_waiting">
                @csrf
                {{-- A batch at a time: an advance hold not called yet fills the hand like any other. --}}
                <x-button class="whitespace-nowrap max-sm:w-full" data-key="t" :disabled="! $anyWaiting || $atLimit" x-bind:disabled="!n || {{ $atLimit ? 'true' : 'false' }}">
                    {{ $limit === 0 ? __('Website orders off for you') : ($atLimit ? ($inHand === 1 ? __('Finish this order first') : __('Finish your :n orders first', ['n' => $inHand])) : ($limit === 1 ? __('Take next') : __('Take next :n', ['n' => $limit]))) }} <kbd class="hidden rounded bg-white/20 px-1.5 text-[11px] lg:inline">⇧T</kbd>
                </x-button>
            </form>
        @endif
    </div>

    {{-- Nothing to take and nothing in hand: answer chats and comments instead of waiting. Hides as soon as an order waits. --}}
    @if ($canTake && ! $inHand && ! $embed && ($myChannels ?? app(\App\Services\Work\ChatService::class)->channelsFor(auth()->user()))->isNotEmpty()
        && ! app(\App\Services\Work\ChatService::class)->openSession(auth()->id()))
        <div x-data="{ n: {{ $waiting + $advanceWaiting }} }" @iqs-pulse.window="n = $event.detail.waiting" x-show="n === 0" x-cloak
            class="mb-4 flex flex-col gap-3 rounded-xl border border-green-200 bg-green-50 px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
            <p class="text-sm text-green-900">{{ __('No website orders now. Answer chats and comments meanwhile: it counts as work.') }}</p>
            <button type="button" @click="window.dispatchEvent(new CustomEvent('chat-open'))" class="shrink-0 rounded-lg bg-green-700 px-4 py-2 text-sm font-medium text-white hover:bg-green-800">{{ __('Open Communication') }}</button>
        </div>
    @endif

    <div @class(['hidden lg:block' => $showDetailOnPhone])>
        <x-tabs id="desk-tabs" :tabs="collect($tabLabels)->reject(fn ($label, $t) => $t === 'send' && ! $counts['send'] && $tab !== 'send')->map(fn ($label, $t) => [$label, $url(['tab' => $t]), $t === 'again' ? $counts['again_due'] : $counts[$t]])->all()" :active="$tab" />
    </div>
    @endunless


    @if ($tab === 'preorder' && ! $embed)
        {{-- Pre-order (owner 2026-12-19): what is waiting, per product, then the orders in the order they get the stock. --}}
        @php
            $kg = fn ($g) => rtrim(rtrim(number_format((float) $g / 1000, 2, '.', ','), '0'), '.');
            $num = fn ($n) => rtrim(rtrim(number_format((float) $n, 2, '.', ','), '0'), '.');
        @endphp
        <div @class(['mb-3', 'hidden lg:block' => $showDetailOnPhone])>
            @if ($preCards->isNotEmpty())
                <div class="flex gap-2 overflow-x-auto pb-1">
                    @foreach ($preCards as $c)
                        @php $passed = $c->expected && Carbon::parse($c->expected)->lt(today()); $on = $preProduct === (int) $c->id; @endphp
                        <a href="{{ $url(['tab' => 'preorder', 'product' => $on ? null : $c->id, 'page' => null, 'order' => null]) }}"
                            @class(['flex w-60 shrink-0 gap-2.5 rounded-xl border bg-white p-3 hover:border-primary', 'border-primary ring-2 ring-primary/20' => $on, 'border-gray-200' => ! $on])>
                            <x-product-thumb :src="$c->image_url" size="md" />
                            <span class="min-w-0">
                                <span class="block truncate text-sm font-semibold text-gray-800">{{ $c->name }}</span>
                                <span class="block text-xs text-gray-600">{{ trans_choice('{1} 1 order|[2,*] :n orders', $c->orders, ['n' => $c->orders]) }} · {{ $c->grams > 0 ? $kg($c->grams).' kg' : $num($c->qty).' '.__('pcs') }}@if ($c->out_lines > 0)<span class="text-red-700"> ({{ $c->out_grams > 0 ? __(':k kg stock out', ['k' => $kg($c->out_grams)]) : __('stock out') }})</span>@endif</span>
                                <span @class(['block text-xs', 'font-semibold text-red-700' => $passed, 'text-gray-500' => ! $passed])>
                                    {{ $c->expected ? ($passed ? __('Date passed: :d', ['d' => Carbon::parse($c->expected)->format('d M')]) : __('Expected :d', ['d' => Carbon::parse($c->expected)->format('d M')])) : __('No date set') }}</span>
                                @if ($c->not_told > 0)<span class="block text-xs font-semibold text-red-700">{{ trans_choice('{1} 1 customer not told yet|[2,*] :n customers not told yet', $c->not_told, ['n' => $c->not_told]) }}</span>@endif
                            </span>
                        </a>
                    @endforeach
                </div>
            @endif
            <div class="mt-2 flex flex-wrap items-center gap-1.5 text-xs">
                <span class="text-gray-500">{{ __('Who gets the stock first:') }}</span>
                @foreach (['oldest' => __('First come'), 'least' => __('Least kg'), 'most' => __('Most kg'), 'money' => __('Biggest ৳')] as $k => $label)
                    <a href="{{ $url(['tab' => 'preorder', 'psort' => $k === 'oldest' ? null : $k, 'page' => null, 'order' => null]) }}"
                        @class(['inline-flex h-[30px] items-center rounded-full border px-3 font-medium', 'border-primary bg-primary text-white' => $psort === $k, 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50' => $psort !== $k])>{{ $label }}</a>
                @endforeach
                @if ($preProduct)
                    <a href="{{ $url(['tab' => 'preorder', 'product' => null, 'page' => null, 'order' => null]) }}" class="inline-flex h-[30px] items-center rounded-full border border-gray-300 bg-white px-3 font-medium text-gray-700 hover:bg-gray-50">{{ __('Clear') }}</a>
                @endif
                @if ($arrival && $arrival['rows']->isNotEmpty())
                    @php
                        // Booked parcels a packer set aside first (the courier has them), then the order picked above.
                        $arr = $arrival['rows']->sortBy(fn ($r) => [$r->kind === 'booked' ? 0 : 1, match ($psort) {
                            'least' => $r->need, 'most' => -$r->need, 'money' => -$r->total, default => $r->created_at->timestamp }])->values();
                        $unitLabel = $arrival['unit'] === 'kg' ? 'kg' : __('pcs');
                    @endphp
                    <span x-data="{ open: false }" class="ml-auto">
                        <button type="button" @click="open = true" class="inline-flex h-8 items-center rounded-lg bg-primary px-3 text-xs font-semibold text-white hover:bg-primary-dark">{{ __('Stock arrived') }}</button>
                        <template x-teleport="body">
                        <div x-show="open" x-cloak @keydown.escape.window="open = false" class="fixed inset-0 z-[90] flex items-center justify-center px-3 text-gray-800">
                            <div class="absolute inset-0 bg-black/40" @click="open = false"></div>
                            @php
                                $sizes = $arrival['sizes'];
                                $q3 = fn ($v) => rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
                            @endphp
                            <form method="POST" action="{{ route('desk.stock-arrived', $preProduct) }}" class="relative flex max-h-[90vh] w-full max-w-lg flex-col rounded-xl bg-white p-5 shadow-xl"
                                x-data="{ got: @js($sizes->count() === 1 ? [$sizes->first()->id] : []), qty: {}, ticked: [], inStock: [],
                                    names: @js($sizes->pluck('name', 'id')), waits: @js($sizes->pluck('waiting', 'id')), unit: @js($unitLabel),
                                    rows: @js($arr->map(fn ($r) => ['id' => $r->id, 'needs' => (object) $r->needs, 'blocked' => (bool) $r->also])),
                                    has(r) { return this.got.some(v => r.needs[v]) },
                                    need(r) { return this.got.reduce((a, v) => a + (r.needs[v] || 0), 0) },
                                    short(r) { return Object.keys(r.needs).some(v => ! this.got.includes(+v)) },
                                    used(v) { return this.rows.filter(r => this.ticked.includes(r.id)).reduce((a, r) => a + (r.needs[v] || 0), 0) },
                                    overOf(v) { return this.used(v) > (+this.qty[v] || 0) + 0.0001 },
                                    get over() { return this.got.some(v => this.overOf(v)) },
                                    get ready() { return this.got.length > 0 && this.got.every(v => +this.qty[v] > 0) },
                                    enough(v) { return (+this.qty[v] || 0) + 0.0001 >= (this.waits[v] || 0) },
                                    others(v) { return this.rows.filter(r => r.needs[v] && ! this.ticked.includes(r.id)).length },
                                    gets(r) { return this.ticked.includes(r.id) || this.inStock.some(v => r.needs[v]) },
                                    get goN() { return this.rows.filter(r => this.gets(r) && ! r.blocked && ! this.short(r)).length },
                                    fill() { const left = {}; this.got.forEach(v => left[v] = +this.qty[v] || 0); this.ticked = [];
                                        for (const r of this.rows) { if (! this.has(r) || r.blocked || this.short(r)) continue;
                                            if (this.got.every(v => (r.needs[v] || 0) <= left[v] + 0.0001)) { this.ticked.push(r.id); this.got.forEach(v => left[v] -= (r.needs[v] || 0)) } }
                                        this.inStock = this.inStock.filter(v => this.got.includes(v) && this.enough(v)) },
                                    flipSize(v) { this.got = this.got.includes(v) ? this.got.filter(x => x !== v) : [...this.got, v]; this.fill() },
                                    flipIn(v) { this.inStock = this.inStock.includes(v) ? this.inStock.filter(x => x !== v) : [...this.inStock, v] },
                                    flip(id) { this.ticked = this.ticked.includes(id) ? this.ticked.filter(x => x !== id) : [...this.ticked, id] },
                                    n(v) { return (Math.round(v * 1000) / 1000).toLocaleString('en-IN') } }">
                                @csrf
                                <h3 class="text-sm font-semibold">{{ __('Stock arrived: :p', ['p' => $preCards->firstWhere('id', $preProduct)?->name]) }}</h3>
                                <div class="mt-3 min-h-0 flex-1 overflow-y-auto">
                                    <p class="text-xs font-medium text-gray-600">{{ __('1. Which sizes came, and how much of each? (:u)', ['u' => $unitLabel]) }}</p>
                                    <ul class="mt-1 divide-y divide-gray-100 rounded-lg border border-gray-200 text-sm">
                                        @foreach ($sizes as $s)
                                            <li class="flex items-center gap-2 px-3 py-1.5">
                                                <label class="flex min-w-0 flex-1 cursor-pointer items-center gap-2">
                                                    <input type="checkbox" :checked="got.includes({{ $s->id }})" @change="flipSize({{ $s->id }})" class="rounded border-gray-300 text-primary focus:ring-primary">
                                                    <span class="min-w-0"><span class="block truncate font-medium">{{ $s->name }}</span>
                                                        <span class="block text-xs text-gray-500">{{ $s->waiting > 0 ? __(':n :u waiting', ['n' => $q3($s->waiting), 'u' => $unitLabel]) : __('nobody waits') }}</span></span>
                                                </label>
                                                <input type="number" name="came[{{ $s->id }}]" x-model="qty[{{ $s->id }}]" @input="fill()" :disabled="! got.includes({{ $s->id }})" min="0.001" step="any"
                                                    placeholder="{{ __('How much') }}" aria-label="{{ __('How much of :s came', ['s' => $s->name]) }}"
                                                    class="h-[30px] w-28 shrink-0 rounded-lg border border-gray-300 px-2 text-sm focus:border-primary focus:outline-none disabled:bg-gray-50 disabled:opacity-50">
                                            </li>
                                        @endforeach
                                    </ul>
                                    <p class="mt-1 text-xs text-gray-500">{{ __('A size not ticked did not come: its orders keep waiting.') }}</p>

                                    <p class="mt-3 text-xs font-medium text-gray-600">{{ __('2. Who gets it?') }}</p>
                                    <p x-show="! got.length" class="mt-1 rounded-lg bg-gray-50 px-3 py-2 text-xs text-gray-500">{{ __('Tick the sizes that came first.') }}</p>
                                    <p x-show="got.length" x-cloak class="mt-1 text-xs text-gray-500">{{ __('Ticked by itself in the order picked (:o); a smaller order that still fits is next. Change the ticks if you like.', ['o' => ['oldest' => __('first come'), 'least' => __('least first'), 'most' => __('most first'), 'money' => __('biggest ৳ first')][$psort]]) }}</p>
                                    <ul x-show="got.length" x-cloak class="mt-1 divide-y divide-gray-100 rounded-lg border border-gray-200 text-sm">
                                        @foreach ($arr as $r)
                                            <li x-show="has(rows[{{ $loop->index }}])">
                                                <label class="flex cursor-pointer items-start gap-2.5 px-3 py-2 hover:bg-gray-50">
                                                    <input type="checkbox" name="orders[]" value="{{ $r->id }}" :checked="ticked.includes({{ $r->id }})" :disabled="! has(rows[{{ $loop->index }}])" @change="flip({{ $r->id }})" class="mt-0.5 rounded border-gray-300 text-primary focus:ring-primary">
                                                    <span class="min-w-0 flex-1">
                                                        <span class="flex justify-between gap-2"><span class="truncate font-medium">{{ $r->order_no }} · {{ $r->name }}</span><span class="shrink-0 font-semibold" x-text="n(need(rows[{{ $loop->index }}])) + ' ' + unit"></span></span>
                                                        <span class="block text-xs text-gray-500">
                                                            <span @class(['font-medium', 'text-purple-700' => $r->kind === 'booked', 'text-amber-700' => $r->kind === 'pre', 'text-red-700' => $r->kind === 'out'])>{{ ['booked' => __('Booked, set aside'), 'pre' => __('Pre-order'), 'out' => __('Stock out')][$r->kind] }}</span>
                                                            · {{ trans_choice('{0} today|{1} 1 day|[2,*] :n days', $r->days, ['n' => $r->days]) }} · ৳{{ number_format($r->total) }}
                                                            @if ($r->days >= \App\Services\Orders\StockArrival::CALL_AFTER_DAYS && $r->kind !== 'booked') · <span class="text-orange-700">{{ __('call first') }}</span>@endif
                                                        </span>
                                                        @if ($r->also)<span class="block text-xs font-medium text-red-700">{{ __('Also waits for: :i. Ticked, this stays kept for it and it goes when that comes.', ['i' => implode(', ', $r->also)]) }}</span>@endif
                                                        <span x-show="short(rows[{{ $loop->index }}])" x-cloak class="block text-xs font-medium text-red-700">{{ __('Also waits for a size that did not come. Ticked, what came stays kept for it and it goes when that comes.') }}</span>
                                                    </span>
                                                </label>
                                            </li>
                                        @endforeach
                                    </ul>

                                    <div x-show="got.length" x-cloak class="mt-3">
                                        <p class="text-xs font-medium text-gray-600">{{ __('3. In stock on the website too?') }}</p>
                                        <ul class="mt-1 divide-y divide-gray-100 rounded-lg border border-gray-200 text-sm">
                                            <template x-for="v in got" :key="v">
                                                <li><label class="flex cursor-pointer items-start gap-2 px-3 py-1.5 hover:bg-gray-50">
                                                    <input type="checkbox" name="in_stock[]" :value="v" :checked="inStock.includes(v)" :disabled="! enough(v)" @change="flipIn(v)" class="mt-0.5 rounded disabled:opacity-40 border-gray-300 text-primary focus:ring-primary">
                                                    <span class="min-w-0"><span class="block font-medium" x-text="names[v]"></span>
                                                        <span x-show="! enough(v)" class="block text-xs text-gray-500" x-text="@js(__('Not enough for everyone waiting')) + ' (' + n(waits[v]) + ' ' + unit + '): ' + @js(__('it stays Pre-order.'))"></span>
                                                        <span x-show="inStock.includes(v) && others(v)" class="block text-xs font-medium text-red-700" x-text="others(v) + ' ' + @js(__('more orders waiting for this size get it too, first come.'))"></span></span>
                                                </label></li>
                                            </template>
                                        </ul>
                                        <p class="mt-1 text-xs text-gray-500">{{ __('Not ticked: the size stays Pre-order or Out of stock as it is now. What came goes on the size\'s stock count either way; packing takes it down.') }}</p>
                                    </div>
                                </div>
                                <div x-show="got.length" x-cloak class="mt-3 rounded-lg bg-gray-50 px-3 py-2 text-sm" :class="over && 'bg-red-50 text-red-800'">
                                    <template x-for="v in got" :key="v">
                                        <span class="block" :class="overOf(v) && 'font-medium'" x-text="names[v] + ': ' + @js(__('ticked')) + ' ' + n(used(v)) + ' ' + @js(__('of')) + ' ' + n(+qty[v] || 0) + ' ' + unit"></span>
                                    </template>
                                    <span x-text="goN + ' ' + @js(__('go'))"></span> · <span x-text="(rows.length - goN) + ' ' + @js(__('wait'))"></span>
                                </div>
                                <p x-show="over" x-cloak class="mt-1 text-xs font-medium text-red-700">{{ __('The ticked orders need more than what came.') }}</p>
                                <p class="mt-2 text-xs text-gray-500">{{ __('Ticked orders under 7 days old go to booking, older ones to Call first (the stock is kept for them). The others stay here.') }}</p>
                                <div class="mt-4 flex justify-end gap-2">
                                    <button type="button" @click="open = false" class="h-8 rounded-lg border border-gray-300 px-4 text-sm text-gray-600 hover:bg-gray-50">{{ __('Cancel') }}</button>
                                    <button :disabled="over || ! ready || ! (ticked.length || inStock.length)" class="h-8 rounded-lg bg-primary px-4 text-sm font-semibold text-white hover:bg-primary-dark disabled:opacity-50">{{ __('Release') }}</button>
                                </div>
                            </form>
                        </div>
                        </template>
                    </span>
                @elseif ($tab === 'preorder' && ! $preProduct && auth()->user()->can('orders.approve') && $preCards->isNotEmpty())
                    <span class="ml-auto text-xs text-gray-500">{{ __('Stock came? Pick the item above.') }}</span>
                @endif
            </div>
        </div>
    @endif

    @if ($notYours ?? null)
        <div class="mb-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">{{ __(':no is no longer yours: it was finished or given to someone else.', ['no' => $notYours]) }}</div>
    @endif
    {{-- A new order came to me while this page was open (given automatically, or a call-again came back). --}}
    @php
        // "On an order": any order of theirs open that is not finished. While busy nothing about new orders is shown or said.
        $busy = $order && $isMine && ! ($statuses[$order->status_id]['final'] ?? false);
    @endphp
    <div x-data="{ fresh: null }" x-cloak x-show="fresh"
        @desk-new-order.window="
            const o = $event.detail;
            const typing = ['INPUT', 'TEXTAREA'].includes(document.activeElement?.tagName) && document.activeElement.value;
            if (!@js($busy) && !typing) { window.location.href = @js(route('desk.index')) + '?tab=' + o.tab + '&order=' + o.id } else { fresh = o }"
        class="mb-3 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-green-300 bg-green-50 px-4 py-3 text-sm text-green-900">
        <p><b x-text="fresh?.no"></b> {{ __('is yours now. Open it when you finish this one.') }}</p>
        <span class="flex shrink-0 items-center gap-2">
            <a :href="fresh ? @js(route('desk.index')) + '?tab=' + fresh.tab + '&order=' + fresh.id : '#'" class="rounded-lg bg-primary px-3 py-1.5 text-xs font-semibold text-white hover:bg-primary-dark">{{ __('Open') }}</a>
            <button type="button" @click="fresh = null" class="text-green-700 hover:text-green-900" aria-label="{{ __('Close') }}">&times;</button>
        </span>
    </div>

    @if ($lost)
        <div class="mb-3 flex items-start justify-between gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800" x-data="{ show: true }" x-show="show">
            <p>{{ trans_choice('{1} Time limit passed on :list. It stays with you: finish it now.|[2,*] Time limit passed on :list. They stay with you: finish them now.', count($lost), ['list' => implode(', ', $lost)]) }}</p>
            <button type="button" @click="show = false" class="shrink-0 text-amber-500 hover:text-amber-800" aria-label="{{ __('Close') }}">&times;</button>
        </div>
    @endif

    {{-- Timer watch. Quiet until 2 minutes are left, red in the last 30 seconds; when the time is up the page
         reloads by itself (same tab, same page) and the server records the overrun; the order stays. --}}
    @if ($armed && $armedSeconds > 0)
        <div x-data="{
                start: Date.now(), base: {{ $armedSeconds }}, now: Date.now(), leaving: false, waiting: false,
                // Something typed or a reason popup open: do not throw it away; reload once it is saved or cleared.
                busy() { return [...document.querySelectorAll('main input[type=text], main input:not([type]), main textarea')].some(f => f.offsetParent && f.value.trim()) || !!document.querySelector('[data-reason-popup]:not([style*=none])') },
                init() { setInterval(() => { this.now = Date.now(); if (this.left === 0 && !this.leaving) { if (this.busy()) { this.waiting = true; return } this.leaving = true; setTimeout(() => window.location.reload(), 1200) } }, 1000) },
                get left() { return Math.max(0, this.base - Math.floor((this.now - this.start) / 1000)) },
                get clock() { return Math.floor(this.left / 60) + ':' + String(this.left % 60).padStart(2, '0') },
            }" class="sticky top-[68px] z-20">
            @unless ($armedIsOpen)
                <a x-show="left > 120" href="{{ $url(['tab' => $statuses[$armed->status_id]['key'] === 'new' ? 'verify' : 'call', 'order' => $armed->id]) }}"
                    class="mb-3 flex items-center justify-between gap-3 rounded-xl border border-amber-300 bg-amber-50 px-4 py-2.5 text-sm text-amber-900 shadow-sm hover:bg-amber-100">
                    <span class="min-w-0"><b>{{ __('Timer running: :no', ['no' => $armed->order_no]) }}</b> <span class="hidden sm:inline">{{ __('Finish that one first.') }}</span></span>
                    <span class="flex shrink-0 items-center gap-2">
                        <span class="rounded-full bg-white px-2.5 py-0.5 text-sm font-bold tabular-nums" x-text="clock"></span>
                        <span class="rounded-lg bg-primary px-2.5 py-1 text-xs font-semibold text-white">{{ __('Open') }}</span>
                    </span>
                </a>
            @endunless
            <div x-show="left <= 120" x-cloak class="mb-3 flex flex-wrap items-center justify-between gap-x-4 gap-y-2 rounded-xl border px-4 py-3 text-sm shadow-sm"
                :class="left <= 30 ? 'border-red-300 bg-red-600 text-white' : 'border-red-200 bg-red-50 text-red-800'">
                <p class="min-w-0 flex-1">
                    <template x-if="left > 0"><span><b class="tabular-nums" x-text="clock"></b> {{ __('left on :no. Act now, or it goes back to New.', ['no' => $armed->order_no]) }}</span></template>
                    <template x-if="left === 0 && !waiting"><span>{{ __('Time is up on :no. Taking it back…', ['no' => $armed->order_no]) }}</span></template>
                    <template x-if="left === 0 && waiting"><span>{{ __('Time is up on :no. Finish what you are typing; the page refreshes after.', ['no' => $armed->order_no]) }}</span></template>
                </p>
                <div class="flex shrink-0 items-center gap-2" x-show="left > 0">
                    @unless ($armedIsOpen)
                        <a href="{{ $url(['tab' => $statuses[$armed->status_id]['key'] === 'new' ? 'verify' : 'call', 'order' => $armed->id]) }}" class="rounded-lg border border-current px-3 py-1.5 text-xs font-semibold">{{ __('Open it') }}</a>
                    @endunless
                    @if ($canExtend)
                        <form method="POST" action="{{ route('desk.extend', $armed->id) }}">
                            @csrf
                            <button type="submit" class="rounded-lg bg-white px-3 py-1.5 text-xs font-semibold text-red-700 shadow-sm hover:bg-red-50">{{ __('+:m min', ['m' => $extendMinutes]) }}</button>
                        </form>
                    @endif
                </div>
                @if ($canExtend)
                    <p class="w-full text-[11px] opacity-80" x-show="left > 0">{{ __('Extra time: once per order, :n left today. It is recorded.', ['n' => $extendsLeft]) }}</p>
                @elseif ($armed->timer_extended_at)
                    <p class="w-full text-[11px] opacity-80" x-show="left > 0">{{ __('Extra time was already used on this order.') }}</p>
                @endif
            </div>
        </div>
    @endif

    <div @class(['grid gap-4', 'lg:grid-cols-[300px_minmax(0,1fr)]' => ! $embed])>
        {{-- My orders in this stage --}}
        @unless ($embed)
        <aside id="desk-aside" @class(['min-w-0 lg:block', 'hidden' => $showDetailOnPhone])>
            <div id="desk-list" class="overflow-hidden rounded-xl border border-gray-200 bg-white">
                @php $biggest = ($keep['sort'] ?? null) === 'biggest'; @endphp
                <div class="flex items-center justify-between gap-2 border-b border-gray-100 px-4 py-2.5">
                    <p class="min-w-0 truncate text-[11px] font-semibold uppercase tracking-wide text-gray-500">{{ $found ? trans_choice('{1} 1 order found|[2,*] :n orders found', max(1, $list->total()), ['n' => $list->total()]) : $tabLabels[$tab] }} · {{ $biggest && $tab !== 'preorder' ? __('biggest first') : ($found || in_array($tab, ['delivered', 'returned', 'cancelled'], true) ? __('newest first') : ($tab === 'again' ? __('due first') : ($tab === 'preorder' ? ['oldest' => __('first come'), 'least' => __('least kg first'), 'most' => __('most kg first'), 'money' => __('biggest first')][$psort] : __('oldest first')))) }}@if ($everyone) · {{ __('everyone') }}@endif</p>
                    {{-- Owner and managers: the biggest orders first (by total), and back. --}}
                    @if ($wide && $tab !== 'preorder'){{-- Pre-order has its own order pills above (one job, one button) --}}
                        <a href="{{ $url(['tab' => $found ? null : $tab, 'sort' => $biggest ? null : 'biggest', 'page' => null, 'order' => null]) }}" class="shrink-0 text-xs font-medium text-primary hover:underline">{{ $biggest ? __('Usual order') : __('Biggest first') }}</a>
                    @endif
                </div>
                @php $againPart = null; @endphp
                @forelse ($list as $row)
                    @php
                        $current = $order && $order->id === $row->id;
                        $rowDue = ! $row->next_call_at || Carbon::parse($row->next_call_at)->lte(now());
                    @endphp
                    {{-- Call again in two parts: the calls due now, then the ones still waiting for their time. --}}
                    @if ($tab === 'again' && ! $found && ! $biggest && $againPart !== ($rowDue ? 'now' : 'later'))
                        @php $againPart = $rowDue ? 'now' : 'later'; @endphp
                        <p @class(['border-b border-gray-100 px-4 py-1.5 text-[11px] font-semibold uppercase tracking-wide', 'bg-amber-50 text-amber-800' => $rowDue, 'bg-gray-50 text-gray-500' => ! $rowDue])>
                            {{ $rowDue ? __('Call now') . ' · ' . $counts['again_due'] : __('Later') . ' · ' . ($counts['again'] - $counts['again_due']) }}</p>
                    @endif
                    @if (isset($locked) && $locked->has($row->id))
                        {{-- One at a time: waits until the order before it is done, then opens by itself. --}}
                        <div class="flex items-center justify-between gap-2 border-b border-l-4 border-b-gray-100 border-l-transparent px-4 py-3 opacity-60 last:border-b-0">
                            <span class="min-w-0">
                                <span class="block truncate text-sm font-medium text-gray-800">{{ $row->ship_name }}</span>
                                <span class="block truncate font-mono text-xs text-gray-500">{{ $row->order_no }}</span>
                            </span>
                            <span class="shrink-0 text-right text-xs text-gray-500">{{ __('Opens after :no', ['no' => $working->order_no]) }}</span>
                        </div>
                        @continue
                    @endif
                    <a href="{{ $url(['tab' => $found ? null : $tab, 'page' => $list->currentPage() > 1 ? $list->currentPage() : null, 'order' => $row->id]) }}" data-row data-current="{{ $current ? 1 : 0 }}"
                        @class(['flex items-center justify-between gap-2 border-b border-l-4 border-b-gray-100 px-4 py-3 last:border-b-0 hover:bg-gray-50',
                            'border-l-primary bg-primary-soft/60' => $current, 'border-l-orange-400 bg-orange-50' => ! $current && $row->stock_issue, 'border-l-transparent' => ! $current && ! $row->stock_issue])>
                        <span class="min-w-0">
                            <span class="block truncate text-sm font-medium text-gray-800">{{ $row->ship_name }}</span>
                            <span class="block truncate font-mono text-xs text-gray-500">{{-- Everyone's orders: who has it, in place of where it came from (that is on the order itself). --}}
                                {{ $row->order_no }} · {{ $money($row->grand_total) }} · @if ($everyone)<span class="font-sans {{ $row->moderator_name ? '' : 'text-amber-700' }}">{{ $row->moderator_name ?: (($row->imported_at ?? null) ? __('System') : __('Nobody yet')) }}</span>@else{{ \App\Models\Order::sourceLabel($row) }}@endif</span>
                        </span>
                        <span class="shrink-0 text-right">
                            @if ($found)
                                {{-- Found by a search: which stage the order is in. --}}
                                @if (in_array((int) $row->hold_reason_id, $waitReasons, true) && $statuses[$row->status_id]['key'] === 'hold')
                                    <x-badge :color="(int) $row->hold_reason_id === $preReason ? 'amber' : 'red'">{{ (int) $row->hold_reason_id === $preReason ? __('Pre-order') : __('Stock out') }}</x-badge>
                                @else
                                    <x-badge :color="$statuses[$row->status_id]['color']">{{ __($statuses[$row->status_id]['name']) }}</x-badge>
                                @endif
                            @elseif ($tab === 'preorder')
                                {{-- How much this order waits for, and the date the customer was told (red once it passed). --}}
                                @php $rowPassed = $row->hold_expected_date && Carbon::parse($row->hold_expected_date)->lt(today()); @endphp
                                <span class="block text-xs font-medium text-gray-700">{{ $row->waiting_g > 0 ? rtrim(rtrim(number_format((float) $row->waiting_g / 1000, 2, '.', ''), '0'), '.').' kg' : '' }}</span>
                                <span @class(['block text-[11px]', 'font-semibold text-red-700' => $rowPassed, 'text-gray-500' => ! $rowPassed])>{{ $row->hold_expected_date ? ($rowPassed ? __('Date passed') : Carbon::parse($row->hold_expected_date)->format('d M')) : $age($row->created_at) }}</span>
                            @elseif ($row->action_due_at)
                                <x-countdown :seconds="$secondsLeft($row->action_due_at)" />
                            @elseif ($tab === 'again' && $rowDue)
                                <span class="text-xs font-medium text-red-700">{{ $row->next_call_at ? __('Due :t', ['t' => Carbon::parse($row->next_call_at)->isToday() ? Carbon::parse($row->next_call_at)->format('g:i A') : Carbon::parse($row->next_call_at)->format('d M, g A')]) : ($row->hold_expected_date ? __('Wait ended :d', ['d' => Carbon::parse($row->hold_expected_date)->format('d M')]) : __('Due now')) }}</span>
                            @elseif ($tab === 'again')
                                <span class="text-xs text-amber-700">{{ Carbon::parse($row->next_call_at)->isToday() ? Carbon::parse($row->next_call_at)->format('g:i A') : Carbon::parse($row->next_call_at)->format('d M, g A') }}</span>
                            @elseif ($tab === 'hold' && $row->advance_waiver_requested_at)
                                <x-badge color="amber">{{ __('Waiting for admin') }}</x-badge>
                            @elseif ($tab === 'hold' && $row->waiting_check)
                                <x-badge color="amber">{{ __('Waiting for payment check') }}</x-badge>
                            @elseif ($tab === 'packaging')
                                <span class="flex flex-col items-end gap-1">
                                    <x-badge :color="$statuses[$row->status_id]['color']">{{ $row->booking_state === 'failed' ? __('Booking failed') : ($row->booking_state === 'queued' ? __('Booking…') : __($statuses[$row->status_id]['name'])) }}</x-badge>
                                    @if ($row->packer_name)
                                        <span class="flex items-center gap-1 text-[11px] text-purple-800" title="{{ __('Packaging by :n', ['n' => $row->packer_name]) }}"><x-avatar :name="$row->packer_name" :photo="$row->packer_photo" size="xs" /> {{ $row->packer_name }}</span>
                                    @elseif ($row->booking_state !== 'queued' && $row->booking_state !== 'failed')
                                        <span class="text-[11px] text-gray-400">{{ __('No packer yet') }}</span>
                                    @endif
                                </span>
                            @else
                                <span class="text-xs text-gray-400">{{ $age($row->assigned_at ?? $row->created_at) }}</span>
                            @endif
                            @if ($tab === 'preorder')
                                {{-- Why it waits: a pre-order, or stock out; held for stock while the items are here: say so (Resume it). --}}
                                @if (! $row->stock_issue)<span class="mt-0.5 block text-[11px] font-semibold text-green-700">{{ __('Items in stock now') }}</span>
                                @elseif ((int) $row->hold_reason_id === $preReason)<span class="mt-0.5 block text-[11px] font-medium text-amber-700">{{ __('Pre-order') }}</span>
                                    {{-- Nobody talked to the customer since it became pre-order (owner 2026-12-22): call and tell them the days. --}}
                                    @if ($row->not_told)<span class="mt-0.5 block text-[11px] font-semibold text-red-700">{{ __('Not told yet') }}</span>@endif
                                @else<span class="mt-0.5 block text-[11px] font-medium text-red-700">{{ __('Stock out') }}</span>@endif
                            @endif
                            {{-- Pre-order apart from stock out (owner 2026-12-22): the moderator sees before opening it that the customer must hear the days. --}}
                            @if ($row->stock_issue && ! in_array($tab, ['packaging', 'preorder'], true))
                                @if ($row->stock_out)<span class="mt-0.5 block text-[11px] font-medium text-orange-700">{{ __('Stock out') }}</span>
                                @else<span class="mt-0.5 inline-block rounded bg-amber-100 px-1.5 text-[11px] font-semibold text-amber-800">{{ __('Pre-order item') }}</span>@endif
                            @endif
                            @if ($row->no_response_count && $tab !== 'packaging')<span class="mt-0.5 block text-[11px] text-amber-700">{{ __('Try :n', ['n' => $row->no_response_count + 1]) }}</span>@endif
                        </span>
                    </a>
                @empty
                    <p class="px-4 py-10 text-center text-sm text-gray-400">{{ __('Nothing here.') }}</p>
                @endforelse
            </div>
            <x-page-numbers :pages="$list" class="mt-3" />
            <p class="mt-3 hidden text-[11px] text-gray-400 lg:block">{{ __('Keys (hold Shift): J / K next and previous order · the letter on a button presses it · T take next') }}</p>
        </aside>
        @endunless

        {{-- The open order --}}
        <section id="desk-detail" @class(['min-w-0', 'hidden lg:block' => ! $showDetailOnPhone && ! $embed])>
            @if (! $order)
                <div class="rounded-xl border border-dashed border-gray-300 bg-white p-12 text-center">
                    <p class="text-sm font-medium text-gray-700">{{ __('This list is empty') }}</p>
                    <p class="mt-1 text-sm text-gray-500">{{ ($waiting || $advanceWaiting) && $canTake ? __('Press Take next to get the oldest waiting order.') : __('New orders will show at the top when they arrive.') }}</p>
                </div>
            @else
                @php
                    // Phone back line: the list it came from and where this order sits in it ("Verify · 3 of 10").
                    $pos = $found ? false : $list->getCollection()->search(fn ($r) => $r->id === $order->id);
                    $backLabel = $found ? __('Found') : $tabLabels[$tab].($pos !== false ? ' · '.__(':n of :t', ['n' => ($list->currentPage() - 1) * $list->perPage() + $pos + 1, 't' => $list->total()]) : ' ('.$counts[$tab].')');
                    $backUrl = $url(['tab' => $found ? null : $tab]);
                @endphp
                @if ($toActivity)
                    @php [$backUrl, $backLabel] = [session('orders.activity.url', route('orders.activity')), __('Order activity')]; @endphp
                    {{-- On a phone the bar below (Give to someone) already carries this way back. --}}
                    <a href="{{ $backUrl }}" @class(['mb-3 inline-flex items-center gap-1 rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm font-medium text-primary', 'max-sm:hidden' => $reassign])>&larr; {{ $backLabel }}</a>
                @elseif (! $embed)
                <a href="{{ $backUrl }}" class="mb-3 inline-flex items-center gap-1 rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm font-medium text-primary max-sm:hidden lg:hidden">&larr; {{ $found ? __('Found') : __('My orders').' · '.$tabLabels[$tab] }} ({{ $counts[$tab] }})</a>
                @if (! $reassign)<a href="{{ $backUrl }}" class="mb-2 inline-flex items-center gap-1 text-sm font-medium text-primary sm:hidden">&larr; {{ $backLabel }}</a>@endif
                @endif
                @if ($reassign)
                    @include('desk._reassign', ['order' => $order, 'reassign' => $reassign, 'back' => $embed ? null : [$backUrl, $backLabel]])
                @endif
                <x-order-presence :order="$order" mode="view" />
                <x-courier-mismatch :order="$order" />
                <x-cod-update :order="$order" />
                <x-courier-cancel :order="$order" />
                <x-return-ask :order="$order" mode="banner" />
                <x-advance-wait :order="$order" />
                {{-- Own delivery (owner 2026-12-23): said to everyone; a manager chooses it here before the order has a parcel. --}}
                <x-delivery-by :order="$order" class="mb-3" />
                {{-- Opened from Order activity: where the parcel is, in the courier's words, and its tracking link. --}}
                @if ($embed)<x-parcel-track :order="$order" class="mb-3" />@endif

                <div class="rounded-xl border border-gray-200 bg-white max-sm:rounded-none max-sm:border-0 max-sm:bg-transparent">
                    <div class="p-5 max-sm:p-0">
                        {{-- Phone: fixed lines instead of one wrapping row of chips: order and amount, status and COD, the customer,
                             then who and where (Courier with the CN once booked, Website, Assigned, Packing). Wider screens keep the row below. --}}
                        @php
                            $parcelWord = $detail['parcel']->courier_status ?? null;
                            // Already paid (advance or website gateway): shown with its TrxID on both layouts. One query, the open order only.
                            $paid = \Illuminate\Support\Facades\DB::table('order_payments as p')->join('payment_methods as m', 'm.id', '=', 'p.method_id')
                                ->where('p.order_id', $order->id)->where('p.payment_type', 'advance')->where('p.status', '!=', 'rejected')
                                ->orderBy('p.id')->get(['p.amount', 'p.transaction_id', 'p.status', 'm.name as method', 'p.created_at']);
                            // Delivered, but the courier collected less than the COD (COD changed in the courier's panel, money sent
                            // another way, IQ13388): said in red until a checked payment made after booking covers the gap.
                            $parcelOut = $detail['parcel'] ?? null;
                            $codGap = $parcelOut && $parcelOut->final_at && $parcelOut->collected_amount !== null
                                && \App\Models\OrderStatus::map()[$order->status_id]['key'] === 'delivered'
                                ? round((float) $order->cod_amount - (float) $parcelOut->collected_amount) : 0;
                            $codGapPaid = $codGap >= 1 ? (float) $paid->where('status', 'verified')->where('created_at', '>', $parcelOut->created_at)->sum('amount') : 0;
                        @endphp
                        <div class="rounded-xl border border-gray-200 bg-white p-4 sm:hidden">
                            <div class="flex justify-between gap-3">
                                <div class="min-w-0">
                                    <h2 class="text-xl font-semibold text-gray-900">{{ $order->ship_name }}</h2>
                                    <p class="mt-0.5 text-[13px] text-gray-500">
                                        <span class="font-mono">{{ $order->order_no }}</span> ·
                                        @if ($order->imported_at)<span class="rounded-full bg-gray-100 px-2 py-0.5 text-[11px] font-medium text-gray-600" title="{{ __('Brought in on :d. Nobody here worked on it.', ['d' => \Illuminate\Support\Carbon::parse($order->imported_at)->format('d M Y')]) }}">{{ __('Imported from previous data') }} · {{ __('System') }}</span> ·@endif
                                        @if ($woo = \App\Models\Order::websiteAdminUrl($order))<a href="{{ $woo }}" target="_blank" rel="noopener">{{ \App\Models\Order::sourceLabel($order) }}</a>@else{{ \App\Models\Order::sourceLabel($order) }}@endif
                                        · {{ $age($order->created_at) }}
                                    </p>
                                    {{-- Who has it, as the list row says it: on everyone's order but your own. --}}
                                    @if (! $embed && $order->moderator_id !== auth()->id())
                                        <p class="text-[13px] {{ $order->moderator ? 'text-gray-700' : 'text-orange-700' }}">{{ $order->moderator?->name ?? __('Nobody yet') }}@if ($order->covered_for_id && $order->covered_for_id !== $order->moderator_id) · <span class="text-amber-800">{{ __(':n\'s order', ['n' => \App\Models\User::whereKey($order->covered_for_id)->value('name') ?? '-']) }}</span>@endif</p>
                                    @endif
                                </div>
                                <div class="shrink-0 text-right">
                                    <p class="text-xl font-semibold tabular-nums text-gray-900">{{ $money($order->grand_total) }}</p>
                                    <p class="text-xs font-bold text-gray-500">{{ __('COD :c', ['c' => $money($order->cod_amount)]) }}</p>
                                    @if ($codGap >= 1)<p class="text-xs font-semibold {{ $codGapPaid + 1 > $codGap ? 'text-gray-500' : 'text-red-600' }}">{{ $codGapPaid + 1 > $codGap ? __('Courier collected :a; the rest came by payment', ['a' => $money($parcelOut->collected_amount)]) : __('Courier collected only :a of COD :c. Find where :d went.', ['a' => $money($parcelOut->collected_amount), 'c' => $money($order->cod_amount), 'd' => $money($codGap - $codGapPaid)]) }}</p>@endif
                                    <p class="text-xs font-bold text-gray-500">{{ __('delivery :d', ['d' => $money($order->delivery_charge)]) }}</p>
                                </div>
                            </div>
                            <div class="mt-2 flex flex-wrap items-center gap-1.5">
                                <x-order-status :order="$order" :statuses="$statuses" brief />
                                @if ($order->action_due_at)<x-countdown :seconds="$secondsLeft($order->action_due_at)" />@endif
                                @if ($order->no_response_count)<x-badge color="amber">{{ __('No response ×:n', ['n' => $order->no_response_count]) }}</x-badge>@endif
                                @if ($order->no_response_count && $proofNeed)<span class="text-[11px] {{ $proofDone >= $proofNeed ? 'font-medium text-green-700' : 'text-gray-500' }}">{{ $proofDone >= $proofNeed ? __(':n calls with proof: cancelling as Could not reach customer cuts no point', ['n' => $proofDone]) : __('Call proof :n of :m', ['n' => $proofDone, 'm' => $proofNeed]) }}</span>@endif
                            </div>
                            @if ($order->is_duplicate_flag && ($order->duplicate_of_no ?? null))
                                <p class="mt-1 text-xs text-gray-600">{{ __('of :no: :m', ['no' => $order->duplicate_of_no, 'm' => \App\Services\Orders\DuplicateCheck::label($order->duplicate_items, $order->duplicate_address)]) }}</p>
                            @endif
                            <p class="mt-2 text-sm text-gray-700">{{ collect([$order->ship_address, $order->ship_thana, $order->ship_district])->filter()->join(', ') }}</p>
                            <x-order-paid :payments="$paid" />
                            @php $web = $order->channel === 'web' && $order->external_ref; @endphp
                            @if ($detail['consignment'] || $parcelWord || $web || $order->packer)
                                <dl class="mt-3 grid grid-cols-[4.5rem_minmax(0,1fr)] items-baseline gap-y-2 border-t border-gray-100 pt-3 text-[13px] text-gray-800">
                                    @if ($detail['consignment'] || $parcelWord)
                                        <dt class="text-xs text-gray-400">{{ __('Courier') }}</dt>
                                        <dd>@if ($parcelWord){{ ucfirst((string) ($detail['parcel']->courier ?: __('Courier'))) }}: {{ ucfirst(str_replace('_', ' ', $parcelWord)) }}@endif @if ($detail['consignment'])@if ($parcelWord)· @endif<x-consignment-link :cn="$detail['consignment']" :courier="$detail['parcel']->courier" class="font-semibold !no-underline" />@endif</dd>
                                    @endif
                                    @if ($web)
                                        <dt class="text-xs text-gray-400">{{ __('Website') }}</dt>
                                        <dd><x-website-status :order="$order" :label="false" class="!mt-0 !bg-transparent !p-0 !text-[13px]" /></dd>
                                    @endif
                                    @if ($order->packer)
                                        <dt class="text-xs text-gray-400">{{ __('Packing') }}</dt>
                                        <dd>{{ $order->packer->name }}</dd>
                                    @endif
                                </dl>
                            @endif
                            {{-- Exchange or refund on a phone too (the wider screens have it under the amount). --}}
                            <x-after-sale :order="$order" class="mt-3 border-t border-gray-100 pt-3" />
                            {{-- The courier has it and the customer cancelled: ask for it back (wider screens: under the amount). --}}
                            <x-return-ask :order="$order" mode="button" class="mt-3 border-t border-gray-100 pt-3" />
                        </div>
                        <div class="flex items-start justify-between gap-3 max-sm:hidden">
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-2 text-xs text-gray-500">
                                    <span class="font-mono font-medium text-gray-900">{{ $order->order_no }}</span>
                                    @if ($woo = \App\Models\Order::websiteAdminUrl($order))<a href="{{ $woo }}" target="_blank" rel="noopener" class="hover:text-primary hover:underline">{{ \App\Models\Order::sourceLabel($order) }}</a>@else<span>{{ \App\Models\Order::sourceLabel($order) }}</span>@endif
                                    <span>{{ __(':t ago', ['t' => $age($order->created_at)]) }}</span>
                                    <x-order-status :order="$order" :statuses="$statuses" />
                                    <x-courier-word :status="$detail['parcel']->courier_status ?? null" :courier="$detail['parcel']->courier ?? null" />
                                    {{-- Once booked: the CN, opening the parcel in the Steadfast panel. --}}
                                    @if ($detail['consignment'])<x-consignment-link :cn="$detail['consignment']" :courier="$detail['parcel']->courier" class="font-medium" />@endif
                                    {{-- Who has it (and who packs it): shown to managers and whenever it is not the viewer's own order. --}}
                                    @if (! $embed && ($order->moderator_id !== auth()->id() || auth()->user()->can('orders.reassign')))
                                        <span class="inline-flex items-center gap-1 rounded-full bg-gray-100 py-0.5 pl-0.5 pr-2 text-xs text-gray-700" title="{{ __('Assigned to') }}">
                                            @if ($order->moderator)<x-avatar :name="$order->moderator->name" :photo="$order->moderator->photo_path" size="xs" /> {{ $order->moderator_id === auth()->id() ? __('You') : $order->moderator->name }}@else<span class="px-1.5">{{ __('Nobody') }}</span>@endif
                                        </span>
                                    @endif
                                    @if ($order->covered_for_id && $order->covered_for_id !== $order->moderator_id)
                                        {{-- Covering for someone away: whose order it still is. --}}
                                        <span class="inline-flex items-center rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-900">{{ __(':n\'s order', ['n' => \App\Models\User::whereKey($order->covered_for_id)->value('name') ?? '-']) }}</span>
                                    @endif
                                    @if ($order->packer)
                                            <span class="inline-flex items-center gap-1 rounded-full bg-purple-50 py-0.5 pl-0.5 pr-2 text-xs text-purple-800" title="{{ __('Packaging') }}">
                                                <x-avatar :name="$order->packer->name" :photo="$order->packer->photo_path" size="xs" /> {{ $order->packer->name }}
                                            </span>
                                        @endif
                                    @if ($order->action_due_at)<x-countdown :seconds="$secondsLeft($order->action_due_at)" />@endif
                                    @if ($order->no_response_count)<x-badge color="amber">{{ __('No response ×:n', ['n' => $order->no_response_count]) }}</x-badge>@endif
                                    @if ($order->no_response_count && $proofNeed)<span class="text-[11px] {{ $proofDone >= $proofNeed ? 'font-medium text-green-700' : 'text-gray-500' }}">{{ $proofDone >= $proofNeed ? __(':n calls with proof: cancelling as Could not reach customer cuts no point', ['n' => $proofDone]) : __('Call proof :n of :m', ['n' => $proofDone, 'm' => $proofNeed]) }}</span>@endif
                                    {{-- Wrong item, address or phone: fix it in the popup without leaving this page. --}}
                                    @if ($canEdit && ! $stockShort) {{-- out of stock: Edit order sits in the orange box --}}
                                        <button type="button" @click="$dispatch('open-order-edit')" class="lockable inline-flex items-center gap-1 rounded-lg border border-gray-300 px-2.5 py-1 text-xs font-medium text-gray-700 hover:border-primary hover:text-primary">
                                            <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M16.86 4.49l2.65 2.65M4 20l1-4L16.5 4.5a1.87 1.87 0 012.65 2.65L7.65 18.65 4 20z"/></svg>
                                            {{ __('Edit order') }}
                                        </button>
                                    @endif
                                    @if ($splitAll)
                                        <button type="button" @click="$dispatch('open-order-split')" class="lockable max-sm:hidden inline-flex items-center rounded-lg border border-gray-300 px-2.5 py-1 text-xs font-medium text-gray-700 hover:border-primary hover:text-primary">{{ __('Send part later') }}</button>
                                    @endif
                                </div>
                                <x-website-status :order="$order" />
                                <x-order-paid :payments="$paid" />
                                <h2 class="mt-1 text-xl font-semibold sm:text-2xl text-gray-900">{{ $order->ship_name }}</h2>
                                <p class="text-sm text-gray-600">{{ collect([$order->ship_address, $order->ship_thana, $order->ship_district])->filter()->join(', ') }}</p>
                            </div>
                            <div class="shrink-0 text-right">
                                <p class="text-xl font-semibold tabular-nums text-gray-900 sm:text-2xl">{{ $money($order->grand_total) }}</p>
                                <p class="text-xs font-bold text-gray-500">{{ __('COD :c · delivery :d', ['c' => $money($order->cod_amount), 'd' => $money($order->delivery_charge)]) }}</p>
                                @if ($codGap >= 1)<p class="text-xs font-semibold {{ $codGapPaid + 1 > $codGap ? 'text-gray-500' : 'text-red-600' }}">{{ $codGapPaid + 1 > $codGap ? __('Courier collected :a; the rest came by payment', ['a' => $money($parcelOut->collected_amount)]) : __('Courier collected only :a of COD :c. Find where :d went.', ['a' => $money($parcelOut->collected_amount), 'c' => $money($order->cod_amount), 'd' => $money($codGap - $codGapPaid)]) }}</p>@endif
                                {{-- Booked by mistake, wider screens: beside Give to someone when that bar shows, else here, under the amount. Phone: in the courier box below. --}}
                                @unless ($reassign)<x-take-back :order="$order" class="mt-2 flex justify-end text-left" /><x-return-ask :order="$order" mode="button" class="mt-2 flex justify-end text-left" />@endunless
                                <x-after-sale :order="$order" class="mt-2 text-right" />
                            </div>
                        </div>

                        @php $hasGuide = isset($guide[$key]) || $order->customer_note || $order->holdReason; ob_start(); @endphp
                                @if ($key === 'hold')
                                    <p><b>{{ $order->holdReason->label_en ?? __('On hold') }}</b>@if ($order->hold_expected_date) · {{ __('until :d', ['d' => $order->hold_expected_date->format('d M')]) }}@endif
                                        @if ($detail['heldBy']) · {{ __('held by :n', ['n' => $detail['heldBy']]) }}@endif</p>
                                    @if ($order->hold_note)<p class="text-gray-800">“{{ $order->hold_note }}”</p>@endif
                                @elseif ($key === 'no_answer' && $order->next_call_at && $order->next_call_at->isFuture())
                                    <p>{{ __('Comes back to your Call tab at :t.', ['t' => $order->next_call_at->isToday() ? $order->next_call_at->format('g:i A') : $order->next_call_at->format('d M, g:i A')]) }}</p>
                                @elseif ($key === 'record_verified' && $order->exchange_of_id)
                                    {{-- An exchange waits here only to be given its products: the customer already asked, no call. --}}
                                    <p>{{ \App\Services\Orders\AfterSaleService::hasStandInItem($order->id)
                                        ? __('Exchange of an old order: put the real products on it with Edit order (add them, then remove the old line), then confirm. No call needed.')
                                        : __('Exchange: change the item or size with Edit order, then confirm. No call needed.') }}</p>
                                @elseif (isset($guide[$key]))
                                    <p>{{ $guide[$key] }}</p>
                                @endif
                                @if ($order->customer_note)<p class="text-amber-800">{{ __('Customer note') }}: {{ $order->customer_note }}</p>@endif
                        @php $guideHtml = ob_get_clean(); @endphp
                        @if ($hasGuide)
                            <div class="mt-4 space-y-1 rounded-lg bg-gray-50 px-4 py-3 text-sm text-gray-700 max-sm:hidden">{!! $guideHtml !!}</div>
                        @endif
                        <x-stock-issue :order="$order" :short="$stockShort" :edit="$canEdit" class="!mb-0 mt-3 max-sm:hidden" />
                        <x-split-parts :order="$order" class="mt-3" />
                        @if ($splitAll)
                            <div x-data="{ split: false }" @open-order-split.window="split = true"><x-split-popup :order="$order" :lines="$splitAll" /></div>
                        @endif

                        <div class="mt-4 grid gap-3 max-sm:mt-3 sm:grid-cols-2 2xl:grid-cols-3">
                            <div class="min-w-0 rounded-lg border border-gray-200 sm:col-span-2 sm:p-4 2xl:col-span-1 max-sm:rounded-xl max-sm:bg-white max-sm:p-4">
                                <p class="mb-1 hidden text-[11px] sm:block font-semibold uppercase tracking-wide text-gray-500">{{ __('Phone') }}</p>
                                <p class="mb-2 text-[11px] font-semibold uppercase tracking-wide text-gray-500 sm:hidden">{{ __('Do this now') }}</p>
                                @if ($hasGuide)<div class="mb-3 space-y-1 text-sm text-gray-700 sm:hidden">{!! $guideHtml !!}</div>@endif
                                <x-stock-issue :order="$order" :short="$stockShort" :edit="$canEdit" class="!mb-3 sm:hidden" />
                                <div class="max-sm:rounded-xl max-sm:border max-sm:border-gray-200 max-sm:px-3 max-sm:py-2.5">
                                    <x-phone-dial :phone="$order->ship_phone" :alt="$order->ship_alt_phone" :order-id="$order->id" :name="$order->ship_name" :order-no="$order->order_no"
                                        :talked="$detail['talked']" compact />
                                </div>
                            </div>
                            @php $hasDup = collect($detail['duplicates'])->isNotEmpty(); @endphp
                            <div @class(['rounded-lg border border-gray-200 p-4 max-sm:rounded-xl max-sm:bg-white', 'max-sm:rounded-b-none max-sm:border-b-0 max-sm:pb-2' => $hasDup])>
                                <p class="mb-1 text-[11px] font-semibold uppercase tracking-wide text-gray-500">{{ __('Customer history') }}</p>
                                @php $c = $order->customer; @endphp
                                @if ($c && $c->orders_count > 1)
                                    <p class="text-base font-semibold text-gray-900 max-sm:inline max-sm:text-sm">{{ __(':d delivered · :r returned', ['d' => $c->delivered_count, 'r' => $c->returned_count]) }}<span class="sm:hidden"> ·</span></p>
                                    <p class="mt-1 text-xs max-sm:mt-0 max-sm:inline max-sm:text-sm {{ $c->returned_count > $c->delivered_count ? 'text-red-600' : 'text-green-800' }}">{{ __(':n orders in total', ['n' => $c->orders_count]) }}@if ($c->risk_level && $c->risk_level !== 'normal') · {{ \App\Support\Labels::risk($c->risk_level) }}@endif</p>
                                @else
                                    <p class="text-base font-semibold text-gray-900">{{ __('New customer') }}</p>
                                    <p class="mt-1 text-xs text-gray-500">{{ __('First order with us') }}</p>
                                @endif
                                @if ($s = $detail['steadfast'])
                                    <p class="mt-2 text-sm text-gray-700">{{ __('Steadfast') }}: <x-steadfast-line :provider="$s" /></p>
                                    <x-steadfast-detail :detail="$s['detail'] ?? null" />
                                @elseif ($detail['steadfastMissed'])
                                    <form method="POST" action="{{ route('orders.verify', $order) }}" class="mt-2 flex flex-wrap items-center gap-2 text-sm">
                                        @csrf
                                        <span class="text-amber-700">{{ __('Steadfast: not checked (busy)') }}</span>
                                        <button class="lockable rounded-lg border border-gray-300 px-2.5 py-1 text-xs font-semibold text-gray-700 hover:border-primary hover:text-primary">{{ __('Check again') }}</button>
                                    </form>
                                @endif
                                <x-block-customer :order="$order" />
                            </div>
                            <div @class(['rounded-lg border border-gray-200 p-4 max-sm:-mt-3 max-sm:rounded-t-none max-sm:rounded-b-xl max-sm:border-t-gray-100 max-sm:bg-white max-sm:pt-3', 'max-sm:hidden' => ! $hasDup])>
                                <p class="mb-1 text-[11px] font-semibold uppercase tracking-wide text-gray-500">{{ __('Duplicate check') }}</p>
                                @forelse ($detail['duplicates'] as $d)
                                    <a href="{{ route('orders.show', $d->id) }}" class="block text-sm text-gray-800 hover:text-primary">
                                        <span class="font-mono">{{ $d->order_no }}</span> · {{ $money($d->grand_total) }} · <span style="color: {{ $statuses[$d->status_id]['color'] }}">{{ __($statuses[$d->status_id]['name']) }}</span>
                                        @if ($d->match ?? null)
                                            <span @class(['block text-xs font-medium', 'text-red-700' => $d->match['items'] === 'same' && $d->match['address'] === 'same', 'text-amber-700' => ! ($d->match['items'] === 'same' && $d->match['address'] === 'same')])>{{ ucfirst(\App\Services\Orders\DuplicateCheck::label($d->match['items'], $d->match['address'])) }}</span>
                                        @endif
                                    </a>
                                    @if (($d->mergeable ?? false) && auth()->user()->can('orders.edit'))
                                        <form method="POST" action="{{ route('orders.merge', $order) }}" id="merge-{{ $d->id }}" class="mb-1">@csrf<input type="hidden" name="into" value="{{ $d->id }}">
                                            <button type="button" class="lockable text-xs font-semibold text-primary hover:underline"
                                                @click="$dispatch('open-confirm', { id: 'merge-order', form: 'merge-{{ $d->id }}', label: @js($order->order_no.' → '.$d->order_no) })">{{ __('Merge this order into :no', ['no' => $d->order_no]) }}</button>
                                        </form>
                                    @endif
                                @empty
                                    <p class="text-base font-semibold text-gray-900">{{ __('None') }}</p>
                                @endforelse
                                <p class="mt-1 text-xs text-gray-500">{{ __('Same customer, last 7 days') }}</p>
                            </div>
                        </div>

                        <div class="mt-3 divide-y divide-gray-100 rounded-lg border border-gray-200 max-sm:rounded-xl max-sm:bg-white">
                            <div class="flex items-center justify-between gap-2 px-4 pb-1 pt-3 sm:hidden">
                                <p class="text-[11px] font-semibold uppercase tracking-wide text-gray-500">{{ __('Items (:n)', ['n' => $detail['items']->count()]) }}</p>
                                @if ($canEdit && ! $stockShort)
                                    <button type="button" @click="$dispatch('open-order-edit')" class="lockable inline-flex h-8 items-center gap-1 rounded-lg border border-gray-300 px-2.5 text-xs font-medium text-gray-700">
                                        <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M16.86 4.49l2.65 2.65M4 20l1-4L16.5 4.5a1.87 1.87 0 012.65 2.65L7.65 18.65 4 20z"/></svg>
                                        {{ __('Edit order') }}
                                    </button>
                                @endif
                                @if ($splitAll)
                                    <button type="button" @click="$dispatch('open-order-split')" class="lockable inline-flex h-8 items-center rounded-lg border border-gray-300 px-2.5 text-xs font-medium text-gray-700">{{ __('Send part later') }}</button>
                                @endif
                            </div>
                            @foreach ($detail['items'] as $i)
                                <div class="flex items-center justify-between gap-3 px-4 py-2.5 text-sm">
                                    <span class="flex min-w-0 items-center gap-3"><x-product-thumb :src="$i->image_url" /><span class="min-w-0 text-gray-800">{{ $i->name_snapshot }} @if ($i->custom_unit)<span class="whitespace-nowrap text-xs text-orange-700">{{ __('by :n', ['n' => $i->custom_by_name ?? __('System')]) }}</span>@else<b class="whitespace-nowrap">{{ \App\Support\Units::qty($i->qty, $i->unit) }}</b>@endif</span></span>
                                    <span class="flex shrink-0 items-center gap-3">
                                        <span class="tabular-nums text-gray-600">{{ $money($i->line_total) }}</span>
                                        <span @class(['max-sm:hidden' => $i->availability_status === 'in_stock'])><x-badge :color="$stock[$i->availability_status][0] ?? 'gray'">{{ $stock[$i->availability_status][1] ?? $i->availability_status }}</x-badge></span>
                                    </span>
                                </div>
                            @endforeach
                        </div>

                        @if ($tab === 'packaging' || in_array($key, ['ready_for_packaging', 'packed', 'ready_for_pickup'], true))
                            <div class="mt-3 rounded-lg border border-gray-200 px-4 py-3 text-sm max-sm:rounded-xl max-sm:bg-white">
                                <p class="mb-2 text-[11px] font-semibold uppercase tracking-wide text-gray-500 sm:hidden">{{ __('Delivery') }}</p>
                                @if ($order->booking_state === 'queued')
                                    <p class="flex flex-wrap items-center gap-2 text-gray-700">{{ __('Booking the courier… this takes a few seconds.') }} <button type="button" onclick="location.reload()" class="text-xs font-medium text-primary hover:underline">{{ __('Refresh') }}</button></p>
                                @elseif ($order->booking_state === 'failed')
                                    <p class="font-medium text-red-700">{{ __('Courier booking failed: :e', ['e' => $order->booking_error]) }}</p>
                                @else
                                    <p class="text-gray-700"><x-consignment-link :cn="$detail['consignment']" :courier="$detail['parcel']->courier ?? null" /> · {{ __('in the packaging queue since :t', ['t' => $order->packaging_sent_at?->format('g:i A') ?? '-']) }}</p>
                                    <p class="mt-2 flex items-center gap-2 font-medium text-gray-900">
                                        @if ($order->packer)<x-avatar :name="$order->packer->name" :photo="$order->packer->photo_path" size="sm" />@endif
                                        <span>
                                        @if ($order->packed_at) {{ __('Packed by :n at :t', ['n' => $order->packer->name ?? '-', 't' => $order->packed_at->format('g:i A')]) }}
                                        @elseif (in_array($key, ['packed', 'ready_for_pickup'], true)) {{ __('Packed') }}
                                        @elseif ($order->packer_id) {{ __(':n is packing it, since :t', ['n' => $order->packer->name ?? '-', 't' => $order->packaging_started_at?->format('g:i A')]) }}
                                        @else <span class="text-gray-600">{{ __('Waiting for a packer: the first packer to scan its label takes it.') }}</span> @endif
                                        </span>
                                    </p>
                                @endif
                                <x-take-back :order="$order" class="mt-3 border-t border-gray-100 pt-3 sm:hidden" />
                            </div>
                        @endif
                        {{-- Phone: booked, then held for stock (owner 2026-12-22): Take back booking, as the wide screen shows it beside the amount. --}}
                        @if ($key === 'hold')<x-take-back :order="$order" class="mt-3 sm:hidden" />@endif

                        {{-- Short histories start open. Once the user opens or closes it, that choice sticks (adding a note must not fold it away). --}}
                        <details class="mt-3 rounded-lg border border-gray-200 max-sm:rounded-xl max-sm:bg-white" @if ($detail['notes']->count() <= 4) open @endif
                            x-data="{
                                count: {{ $detail['notes']->count() }}, saving: false, failed: false,
                                async addNote(form) {
                                    if (this.saving) return;
                                    this.saving = true; this.failed = false;
                                    try {
                                        const r = await fetch(form.action, { method: 'POST', headers: { Accept: 'application/json' }, body: new FormData(form) });
                                        if (!r.ok) throw new Error();
                                        const box = document.createElement('div');
                                        box.innerHTML = (await r.json()).html;
                                        const li = box.querySelector('li');
                                        const list = this.$refs.timeline;
                                        if (list.children.length) li.insertAdjacentHTML('afterbegin', '<span class=&quot;absolute left-[11px] top-6 -bottom-0 w-px bg-gray-200&quot; aria-hidden=&quot;true&quot;></span>');
                                        li.classList.add('note-in');
                                        list.prepend(li);
                                        this.count++;
                                        form.reset();
                                    } catch (e) { this.failed = true }
                                    this.saving = false;
                                },
                            }" x-init="const s = localStorage.getItem('iqs_desk_history'); if (s !== null) $el.open = s === '1'">
                            <summary @click="localStorage.setItem('iqs_desk_history', $el.parentElement.open ? '0' : '1')" class="cursor-pointer px-4 py-2.5 text-sm font-medium text-gray-700">{{ __('History') }} <span class="text-gray-400">(<span x-text="count">{{ $detail['notes']->count() }}</span>)</span></summary>
                            <div class="space-y-3 border-t border-gray-100 px-4 py-3">
                                <form method="POST" action="{{ route('orders.notes', $order) }}" class="flex flex-wrap gap-2" x-data="{ type: 'manual' }" @submit.prevent="addNote($el)">
                                    @csrf
                                    <input type="hidden" name="type" :value="type">
                                    <div class="flex shrink-0 gap-1">
                                        @foreach (['manual' => __('Note'), 'packing' => __('For packer')] as $noteKey => $noteLabel)
                                            <button type="button" @click="type = @js($noteKey)" class="rounded-lg border px-2.5 py-1.5 text-xs" :class="type === @js($noteKey) ? 'border-primary bg-primary text-white' : 'border-gray-300 text-gray-600'">{{ $noteLabel }}</button>
                                        @endforeach
                                    </div>
                                    <input name="body" required maxlength="2000" placeholder="{{ __('Add a note') }}" class="{{ $input }}">
                                    <x-button size="sm" variant="secondary">{{ __('Add') }}</x-button>
                                </form>
                                <p x-show="failed" x-cloak class="text-sm text-red-600">{{ __('The note was not saved. Try again.') }}</p>
                                <x-timeline :entries="$detail['notes']" class="pt-2" x-ref="timeline" />
                            </div>
                        </details>

                    {{-- What the old order page had and this view did not (owner 2026-11-30: one order view): a change waiting
                         for a yes, the payments, the next step where this page has no buttons of its own, the time taken. --}}
                    @php
                        $canAct = $isMine || auth()->user()->permissionScope('orders.view') === 'all';
                        $ownButtons = in_array($key, ['new', 'record_verified', 'no_answer', 'hold'], true) || ($key === 'confirmed' && in_array($order->booking_state, ['none', 'failed'], true));
                        $input = 'w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-primary focus:outline-none';
                    @endphp
                    <div class="mt-3 space-y-4">
                        @include('orders._amendments', ['amendments' => $detail['amendments']])
                        @if (! $ownButtons && $detail['targets'])
                            @include('orders._next-step', ['targets' => $detail['targets'], 'reasons' => $detail['stepReasons']])
                        @endif
                        @include('orders._payments', ['payments' => $detail['payments'], 'paymentMethods' => $detail['paymentMethods']])
                        @include('orders._time-taken')
                    </div>
                    <x-confirm-modal id="reject-confirm" :verb="__('Reject')" :message="__('This cannot be undone from here.')" />
                    </div>

                    {{-- Actions for this stage --}}
                    @if ($isMine || auth()->user()->permissionScope('orders.view') === 'all')
                        @php
                            $actions = match (true) {
                                $key === 'new' => [['verify', __('Record OK, call next'), 'v', 'primary'], ['hold', __('Hold'), 'h', 'secondary'], ['cancel', __('Cancel'), 'x', 'danger-outline']],
                                // Waiting for the next try: no second "No response" until that time comes (the customer may still call back, so the rest stay).
                                $key === 'no_answer' && $order->next_call_at && $order->next_call_at->isFuture() => [['confirm', $order->channel === 'web' ? __('Call verified') : __('Confirm'), 'v', 'primary'], ['hold', __('Hold'), 'h', 'secondary'], ['cancel', __('Cancel'), 'x', 'danger-outline']],
                                in_array($key, ['record_verified', 'no_answer'], true) => [['confirm', $order->channel === 'web' ? __('Call verified') : __('Confirm'), 'v', 'primary'], ['no_response', __('No response'), 'n', 'secondary'], ['hold', __('Hold'), 'h', 'secondary'], ['cancel', __('Cancel'), 'x', 'danger-outline']],
                                $key === 'hold' => [match (true) {
                                    $detail['consignment'] && ! $order->taken_back_at => ['back_to_packaging', __('Back to packaging'), 'p', 'primary'],
                                    $detail['resumeTo'] === 'confirmed' => ['back_to_send', __('Send to packaging'), 'p', 'primary'],
                                    default => ['resume', __('Resume, call next'), 'r', 'primary'],
                                }, ['cancel', __('Cancel'), 'x', 'danger-outline']],
                                $key === 'confirmed' && $order->booking_state === 'none' => [['send', __('Send to packaging'), 'p', 'primary'], ['hold', __('Hold'), 'h', 'secondary'], ['cancel', __('Cancel'), 'x', 'danger-outline']],
                                $key === 'confirmed' && $order->booking_state === 'failed' => [['send', __('Try booking again'), 'p', 'primary'], ['cancel', __('Cancel'), 'x', 'danger-outline']],
                                default => [],
                            };
                            if ($key === 'hold' && ! auth()->user()->can('orders.approve') && ! app(\App\Services\Orders\OrderStateMachine::class)->advanceSettled($order)) {
                                $actions = array_values(array_filter($actions, fn ($a) => $a[0] === 'cancel'));
                            }
                            // Waiting for the advance is a call too: the customer did not pick up = No response, as in Call
                            // (not again before the return time; not once the money is in or an admin is asked).
                            $advanceCall = $key === 'hold' && app(\App\Services\Orders\DeskService::class)->isAdvanceHold($order) && ! $order->advance_waiver_requested_at
                                && ! app(\App\Services\Orders\OrderStateMachine::class)->advanceSettled($order);
                            if ($advanceCall && ! ($order->next_call_at && $order->next_call_at->isFuture())) {
                                array_splice($actions, count($actions) - 1, 0, [['no_response', __('No response'), 'n', 'secondary']]);
                            }
                            // The clock is running on another order: this one waits its turn.
                            if ($blocked) {
                                $actions = [];
                            }
                        @endphp
                        @if ($blocked && $timed)
                            <div class="mx-5 mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                                <p>{{ __('Your timer is running on :no. Finish that one first, then this order opens for work.', ['no' => $timed->order_no]) }}</p>
                                <a href="{{ $url(['tab' => $statuses[$timed->status_id]['key'] === 'new' ? 'verify' : 'call', 'order' => $timed->id]) }}" class="shrink-0 rounded-lg bg-primary px-3 py-2 text-sm font-semibold text-white hover:bg-primary-dark">{{ __('Open :no', ['no' => $timed->order_no]) }}</a>
                            </div>
                        @endif
                        @if ($actions)
                            {{-- The form holds only the note; the buttons below belong to it through form="desk-act",
                                 so the bar can stick to the bottom of the card without covering the order on a phone. --}}
                            @error('hold_limit')
                                {{-- At the hold limit: ask the manager for more, with the reason (HoldLimitController). --}}
                                <div class="mx-5 mb-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                                    <p>{{ $message }}</p>
                                    <form method="POST" action="{{ route('hold-limits.ask') }}" class="mt-2 flex flex-wrap gap-2">
                                        @csrf
                                        <input name="reason" required maxlength="300" placeholder="{{ __('Why do you need more holds?') }}" class="{{ $input }} min-w-0 flex-1">
                                        <button class="shrink-0 rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-white hover:bg-primary-dark">{{ __('Ask your manager') }}</button>
                                    </form>
                                </div>
                            @enderror
                            <form id="desk-act" method="POST" action="{{ route('desk.act', $order) }}" class="px-5 pb-4 max-sm:px-0 max-sm:pb-3 max-sm:pt-3">
                                @csrf
                                <input type="hidden" name="lock_version" value="{{ $order->lock_version }}">
                                <input type="hidden" name="tab" value="{{ in_array($tab, \App\Http\Controllers\DeskController::TABS, true) ? $tab : '' }}">{{-- a stage the action can come back to; none from a search or an ended stage --}}
                                @if ($embed)<input type="hidden" name="embed" value="1">@endif @if ($toActivity)<input type="hidden" name="back" value="activity">@endif
                                @if (in_array($key, ['record_verified', 'no_answer'], true) || collect($actions)->contains(fn ($a) => $a[0] === 'no_response'))
                                    <input name="note" maxlength="500" placeholder="{{ __('Call note (optional)') }}" class="{{ $input }}">
                                @endif
                                @if ($detail['openDuplicates']->isNotEmpty())<input type="hidden" name="action" value="confirm">@endif {{-- used when "Confirm anyway" submits the form --}}
                                @error('order')<p class="mt-2 text-sm text-red-600">{{ $message }}</p>@enderror
                                @error('status')<p class="mt-2 text-sm text-red-600">{{ $message }}</p>@enderror
                            </form>
                            {{-- Two buttons (Resume / Cancel and the like): side by side on a phone, Cancel the small one on the left. --}}
                            @php $pair = count($actions) === 2; $wide = $pair ? 'flex-1' : 'w-full'; @endphp
                            <div class="above-nav lockable sticky bottom-0 z-10 flex flex-wrap gap-2 rounded-b-xl border-t border-gray-200 bg-white p-3 sm:p-4 max-sm:rounded-xl max-sm:border">
                                @foreach ($actions as [$action, $label, $k, $variant])
                                    @if ($action === 'confirm' && $detail['openDuplicates']->isNotEmpty())
                                        {{-- The courier is booked right away: a second open order of the same customer is merged first, not shipped twice. --}}
                                        <x-button type="button" :variant="$variant" data-key="{{ $k }}" @click="$dispatch('open-confirm', { id: 'confirm-duplicate', form: 'desk-act' })"
                                            class="whitespace-nowrap {{ $wide }} py-3 text-base xl:w-auto xl:flex-1">
                                            {{ $label }} <kbd class="hidden rounded bg-white/20 px-1.5 text-[11px] uppercase sm:inline">⇧{{ $k }}</kbd>
                                        </x-button>
                                    @elseif ($action === 'confirm' && $order->channel === 'web' && auth()->user()->canSeeField('customer_contact'))
                                        {{-- Call verified: the call panel first (Talked), saving it confirms the order (phone-dial askConfirm). --}}
                                        <x-button type="button" :variant="$variant" data-key="{{ $k }}" @click="$dispatch('call-then-confirm')"
                                            class="whitespace-nowrap {{ $wide }} py-3 text-base xl:w-auto xl:flex-1">
                                            {{ $label }} <kbd class="hidden rounded bg-white/20 px-1.5 text-[11px] uppercase sm:inline">⇧{{ $k }}</kbd>
                                        </x-button>
                                    @elseif ($action === 'no_response' && settings('desk.no_response_proof') && auth()->user()->canSeeField('customer_contact'))
                                        {{-- No response needs the proof of the call: the call panel first (No answer, the recording or screenshot), saving it marks the order (phone-dial askNoResponse). --}}
                                        <x-button type="button" :variant="$variant" data-key="{{ $k }}" data-desk-action="no_response" @click="$dispatch('call-then-no-response')" class="whitespace-nowrap flex-1 py-2.5 sm:py-3 xl:flex-none">
                                            {{ $label }} <kbd class="hidden rounded bg-black/5 px-1.5 text-[11px] uppercase sm:inline">⇧{{ $k }}</kbd>
                                        </x-button>
                                    @elseif (in_array($action, ['hold', 'cancel'], true))
                                        <x-button type="button" :variant="$variant" data-key="{{ $k }}" @click="openReason('{{ $action }}')" class="whitespace-nowrap py-2.5 sm:py-3 xl:flex-none {{ $pair ? 'order-first basis-1/3 xl:order-none xl:basis-auto' : 'flex-1' }}">
                                            {{ $label }} <kbd class="hidden rounded bg-black/5 px-1.5 text-[11px] uppercase sm:inline">⇧{{ $k }}</kbd>
                                        </x-button>
                                    @else
                                        <x-button form="desk-act" name="action" value="{{ $action }}" :variant="$variant" data-key="{{ $k }}"
                                            class="whitespace-nowrap {{ $variant === 'primary' ? $wide.' py-3 text-base xl:w-auto xl:flex-1' : 'flex-1 py-2.5 sm:py-3 xl:flex-none' }}">
                                            {{ $label }} <kbd class="hidden rounded {{ $variant === 'primary' ? 'bg-white/20' : 'bg-black/5' }} px-1.5 text-[11px] uppercase sm:inline">⇧{{ $k }}</kbd>
                                        </x-button>
                                    @endif
                                @endforeach
                            </div>
                        @endif
                    @endif
                </div>

                @if ($order && $detail['duplicates']->contains(fn ($d) => $d->mergeable ?? false))
                    <x-confirm-modal id="merge-order" :verb="__('Merge')" :danger="false"
                        :message="__('The items of this order are added to the other order, which then goes out as one parcel. This order is cancelled as a duplicate.')" />
                @endif
                @if ($order && $detail['openDuplicates']->isNotEmpty())
                    <x-confirm-modal id="confirm-duplicate" :verb="__('Confirm anyway')" :danger="false"
                        :message="__('This customer has another open order (:list). Confirm books the courier right away: merge them first if they go in one parcel.', ['list' => $detail['openDuplicates']->pluck('order_no')->join(', ')])" />
                @endif

                {{-- Hold / Cancel: a reason is required. Number keys pick one. --}}
                @foreach (['hold' => __('Put on hold: why?'), 'cancel' => __('Cancel the order: why?')] as $mode => $title)
                    <div x-show="reasonMode === '{{ $mode }}'" x-cloak data-reason-popup class="fixed inset-0 z-[80] flex items-end justify-center sm:items-center sm:px-4">
                        <div class="absolute inset-0 bg-black/40"></div>
                        <form method="POST" action="{{ route('desk.act', $order) }}" class="relative max-h-[90dvh] w-full max-w-md overflow-y-auto rounded-t-2xl bg-white p-5 shadow-xl sm:rounded-xl">
                            @csrf
                            <input type="hidden" name="action" value="{{ $mode }}">
                            <input type="hidden" name="lock_version" value="{{ $order->lock_version }}">
                            <input type="hidden" name="tab" value="{{ in_array($tab, \App\Http\Controllers\DeskController::TABS, true) ? $tab : '' }}">{{-- a stage the action can come back to; none from a search or an ended stage --}}
                            @if ($embed)<input type="hidden" name="embed" value="1">@endif @if ($toActivity)<input type="hidden" name="back" value="activity">@endif
                            <input type="hidden" name="reason_id" :value="reason">
                            <h3 class="text-sm font-semibold text-gray-800">{{ $title }}</h3>
                            <div class="mt-3 space-y-1.5">
                                @foreach ($reasons[$mode] as $id => $label)
                                    <button type="button" @click="reason = {{ $id }}" data-reason="{{ $mode }}-{{ $loop->iteration }}"
                                        class="flex w-full items-center justify-between rounded-lg border px-3 py-2.5 text-left text-sm"
                                        :class="reason === {{ $id }} ? 'border-primary bg-primary-soft font-medium text-primary' : 'border-gray-200 text-gray-700 hover:bg-gray-50'">
                                        {{ __($label) }} @if ($loop->iteration < 10)<kbd class="rounded bg-gray-100 px-1.5 text-[11px] text-gray-500">⇧{{ $loop->iteration }}</kbd>@endif
                                    </button>
                                @endforeach
                            </div>
                            @if ($mode === 'hold')
                                <div class="mt-3" @date-change="holdDate = $event.detail"><x-date-input name="hold_expected_date" :min="now()->toDateString()" :placeholder="__('Follow-up date (needed)')" full-width />
                                    <p x-show="stockReasons.includes(reason)" x-cloak class="mt-1 text-xs text-gray-500">{{ __('No date needed for stock: it comes back when the stock does.') }}</p></div>
                            @endif
                            @if ($mode === 'hold')
                                <div x-data="{ need: @js($holdNeedsNote ?? []) }">
                                    <div class="mt-3 flex flex-wrap gap-1.5">
                                        @foreach (\App\Services\Orders\DeskService::holdQuickNotes() as $line)
                                            <button type="button" @click="$refs.holdNote.value = @js($line); $refs.holdNote.focus()" class="rounded-full border border-gray-300 px-2.5 py-1 text-xs text-gray-700 hover:border-primary hover:text-primary">{{ $line }}</button>
                                        @endforeach
                                    </div>
                                    <textarea name="note" x-ref="holdNote" :required="need.includes(reason)" minlength="3" maxlength="500" rows="2"
                                        :placeholder="need.includes(reason) ? @js(__('What the customer said (needed for this reason)')) : @js(__('Note (optional)'))" class="{{ $input }} mt-2"></textarea>
                                </div>
                            @else
                                <input name="note" maxlength="500" placeholder="{{ __('Note (optional)') }}" class="{{ $input }} mt-3">
                                {{-- Report as fake (owner 2026-12-04): a manager or owner decides; if fake it is cancelled and nobody loses points. --}}
                                @if (in_array(\App\Models\OrderStatus::map()[$order->status_id]['key'], \App\Http\Controllers\FakeReportController::FROM, true) && ! $order->active_shipment_id)
                                    <div class="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3">
                                        <p class="text-xs text-amber-900">{{ __('Looks fake? Send it to a manager. If they agree, it is cancelled and no points are cut. The note above goes with it.') }}</p>
                                        <button type="submit" formaction="{{ route('fake-reports.ask', $order) }}" formnovalidate class="mt-2 w-full rounded-lg border border-amber-400 bg-white px-4 py-2 text-sm font-medium text-amber-900 hover:bg-amber-100">{{ __('Report as fake') }}</button>
                                    </div>
                                @endif
                            @endif
                            <div class="mt-4 flex gap-2">
                                <button type="button" @click="reasonMode = null" class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">{{ __('Back') }}</button>
                                <button type="submit" :disabled="!reason{{ $mode === 'hold' ? ' || (!holdDate && !stockReasons.includes(reason))' : '' }}" class="flex-1 rounded-lg px-4 py-2 text-sm font-medium text-white disabled:opacity-50 {{ $mode === 'cancel' ? 'bg-red-600 hover:bg-red-700' : 'bg-primary hover:bg-primary-dark' }}">{{ $mode === 'cancel' ? __('Cancel the order') : __('Put on hold') }}</button>
                            </div>
                        </form>
                    </div>
                @endforeach
            @endif
        </section>
    </div>
</div>

<script>window.iqsOpenOrder = {{ ($order ?? null)?->id ?? 'null' }}; window.iqsBusy = @js($busy);</script>
{{-- Edit popup: the full edit form in a large window over this page. It closes
     only with its Close button (a stray click outside must not lose typing).
     After a save the form tells this page, which reloads on the same order. --}}
@if ($order ?? null)
    <template x-teleport="body">
        <div x-data="{ open: false, src: '' }" x-show="open" x-cloak
            @open-order-edit.window="src = @js(route('orders.edit', ['order' => $order->id, 'embed' => 1])); open = true"
            @message.window="if ($event.origin === location.origin && $event.data?.iqsOrderEdited) location.href = @js(route('desk.index', $embed ? ['embed' => 1, 'order' => $order->id] : ['tab' => $tab, 'order' => $order->id] + ($toActivity ? ['back' => 'activity'] : [])))"
            class="fixed inset-0 z-[120] flex items-stretch justify-center bg-black/50 sm:items-center sm:p-6" role="dialog" aria-modal="true">
            <div class="flex h-full w-full max-w-6xl flex-col overflow-hidden bg-white shadow-2xl sm:h-[92vh] sm:rounded-2xl">
                <div class="sticky top-0 z-10 flex shrink-0 items-center justify-between gap-3 border-b border-gray-200 bg-white px-4 py-3 sm:px-6">
                    <h3 class="text-base font-semibold text-gray-900">{{ __('Edit :no', ['no' => $order->order_no]) }}</h3>
                    <button type="button" @click="open = false; src = ''" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50">{{ __('Close') }}</button>
                </div>
                <iframe :src="src" title="{{ __('Edit order') }}" class="min-h-0 w-full flex-1 border-0 bg-gray-50"></iframe>
            </div>
        </div>
    </template>
@endif
</x-dynamic-component>
