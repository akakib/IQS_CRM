<?php

namespace App\Models;

use App\Services\Orders\DeskService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Status changes go ONLY through OrderStateMachine; item/price/address
 * changes only through OrderEditor. Money columns are never typed.
 */
class Order extends Model
{
    /**
     * Where an order came from: the one list for the order form, filters, reports and exports.
     * A new platform is one line here (the column is a plain string). Chats map onto it by type.
     */
    public const CHANNELS = [
        'web' => 'Website', 'messenger' => 'Messenger', 'whatsapp' => 'WhatsApp', 'comments' => 'Facebook comments',
        'instagram' => 'Instagram', 'tiktok' => 'TikTok', 'telegram' => 'Telegram', 'phone' => 'Phone call',
        'b2b' => 'B2B', 'other' => 'Other',
        // An order from before T5 CRM that Steadfast carried and the website never had (owner 2026-12-01: count it as
        // a Messenger or WhatsApp order; which of the two is not known). Only the import makes these.
        'chat' => 'Messenger / WhatsApp',
    ];

    /** One colour per channel, wherever orders are shown by where they came from (customer page). */
    public const CHANNEL_COLORS = ['web' => '#16a34a', 'messenger' => '#2563eb', 'whatsapp' => '#22c55e', 'comments' => '#6366f1', 'instagram' => '#db2777',
        'tiktok' => '#111827', 'telegram' => '#0ea5e9', 'phone' => '#f59e0b', 'b2b' => '#7c3aed', 'other' => '#9ca3af', 'chat' => '#0084FF'];

    /** The ones staff pick when they make an order by hand (Website orders come from the site). */
    public static function manualChannels(): array
    {
        return array_diff_key(self::CHANNELS, ['web' => true, 'chat' => true]);
    }

    /** "Woo #25288" for a website order (its number on the website), else the channel's name. */
    public static function sourceLabel(object $order): string
    {
        return $order->channel === 'web' && filled($order->external_ref ?? null) ? 'Woo #'.$order->external_ref : self::channelLabel($order->channel);
    }

    /** The website order in the website's admin, for a website order. */
    public static function websiteAdminUrl(object $order): ?string
    {
        $base = $order->channel === 'web' && filled($order->external_ref ?? null) ? rtrim((string) WebsiteAccount::current()?->url, '/') : '';

        return $base !== '' ? $base.'/wp-admin/admin.php?page=wc-orders&action=edit&id='.rawurlencode((string) $order->external_ref) : null;
    }

    /** Where the customer found us: an ad (which one in ad_code) or not. Picked on every order made by hand. */
    /** One key per source and type together: fb_ad is Facebook + Ads, facebook is Facebook + Organic. */
    public const SOURCES = [
        'fb_ad' => 'Facebook Ad', 'ig_ad' => 'Instagram Ad', 'wa_ad' => 'WhatsApp Ad', 'google_ad' => 'Google Ad',
        'facebook' => 'Facebook Organic', 'instagram' => 'Instagram Organic', 'google' => 'Google Organic', 'direct' => 'Direct',
        'organic' => 'Organic', 'repeat' => 'Repeat customer', 'other' => 'Other',
    ];

    /**
     * The Source filter (owner 2026-11-29): the platform alone; Ads or Organic is its own filter, Medium.
     * WhatsApp is here by the owner's word (2026-11-29): an order from a WhatsApp ad.
     * Repeat customer is not here either: it is no platform, so it counts as Organic with the source not known.
     */
    public const PLATFORMS = [
        'facebook' => 'Facebook', 'instagram' => 'Instagram', 'google' => 'Google', 'whatsapp' => 'WhatsApp', 'tiktok' => 'TikTok',
        'direct' => 'Direct', 'other' => 'Other',
    ];

    private const PLATFORM_OF = ['fb_ad' => 'facebook', 'ig_ad' => 'instagram', 'wa_ad' => 'whatsapp', 'organic' => 'other', 'repeat' => 'other'];

    /** The platform of a source key: fb_ad and facebook are both Facebook; tiktok_ad is TikTok. */
    public static function platformOf(string $key): string
    {
        return self::PLATFORM_OF[$key] ?? (str_ends_with($key, '_ad') ? substr($key, 0, -3) : $key);
    }

    /** Every source key of a platform, for a query: facebook is [facebook, facebook_ad, fb_ad]. @return list<string> */
    public static function platformKeys(string $platform): array
    {
        return array_values(array_unique([$platform, $platform.'_ad', ...array_keys(self::PLATFORM_OF, $platform, true)]));
    }

    /** Ads: a key ending in _ad, or Other (a paid order whose platform is not known). Usable on MySQL and SQLite. */
    public const IS_AD_SQL = "(orders.ad_source LIKE '%!_ad' ESCAPE '!' OR orders.ad_source = 'other')";

    /** A link's medium that means somebody paid for the click. */
    private const PAID_MEDIUMS = ['paid', 'cpc', 'ppc', 'paid_social', 'paidsocial', 'paid-social', 'ad', 'ads', 'cpm', 'display'];

    /** An ad platform not in the list still gets its own name: tiktok_ad reads "Tiktok Ad". */
    public static function adSourceLabel(?string $key): string
    {
        return match (true) {
            $key === null => __('Not set'),
            isset(self::SOURCES[$key]) => __(self::SOURCES[$key]),
            str_ends_with($key, '_ad') => Str::headline(substr($key, 0, -3)).' '.__('Ad'),
            default => Str::headline($key).' '.__('Organic'),
        };
    }

    /**
     * A website order's source from its WooCommerce attribution (owner 2026-11-29: an ad on any platform is known).
     * An ad first: a paid medium, a Meta link whose tags carry ids (or an unfilled {{macro}}), or an ad click id in the
     * first page's address. Then the owner's rule, a customer with an earlier order is Repeat. Then where the visit came
     * from, with no ad: Google, Facebook, Instagram, TikTok, Direct, and Organic for the rest.
     *
     * @param  array<string, string>|null  $utm  source, medium, source_type, entry (first page address) as the website sent them
     */
    public static function sourceFromUtm(?array $utm, bool $hasEarlierOrder): string
    {
        $utm = array_map(fn ($v) => strtolower(trim((string) $v)), $utm ?? []);
        $source = $utm['source'] ?? '';
        $entry = $utm['entry'] ?? '';
        $metaIds = (bool) preg_match('/^\d{10,}$/', $source) || str_contains($source.($utm['medium'] ?? ''), '{{');
        $click = match (true) {
            (bool) preg_match('/[?&](gclid|gbraid|wbraid)=/', $entry) => 'google',
            (bool) preg_match('/[?&]ttclid=/', $entry) => 'tiktok',
            (bool) preg_match('/[?&]msclkid=/', $entry) => 'bing',
            default => null,
        };

        if ($metaIds || $click || in_array($utm['medium'] ?? '', self::PAID_MEDIUMS, true)) {
            $from = $metaIds ? 'facebook' : (in_array($utm['medium'] ?? '', self::PAID_MEDIUMS, true) && $source !== '' ? $source : (string) $click);
            $slug = substr(preg_replace('/[^a-z0-9]+/', '', $from), 0, 17);

            return match (true) {
                (bool) preg_match('/instagram|^ig$/', $from) => 'ig_ad',
                (bool) preg_match('/whatsapp|^wa$/', $from) => 'wa_ad',
                (bool) preg_match('/facebook|^fb$|meta|messenger|^msg$|^an$|threads|^th$/', $from) => 'fb_ad',
                (bool) preg_match('/google|adwords|youtube/', $from) => 'google_ad',
                $slug !== '' => $slug.'_ad',
                default => 'other',
            };
        }

        return match (true) {
            $hasEarlierOrder => 'repeat',
            str_contains($source, 'google') => 'google',
            (bool) preg_match('/instagram|^ig$/', $source) => 'instagram',
            (bool) preg_match('/facebook|^fb$|fb\.com|messenger/', $source) => 'facebook',
            str_contains($source, 'tiktok') => 'tiktok',
            ($utm['source_type'] ?? '') === 'typein' || $source === '(direct)' => 'direct',
            default => 'organic',
        };
    }

    public static function channelLabel(?string $key): string
    {
        return __(self::CHANNELS[$key] ?? ucfirst((string) $key));
    }

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'utm' => 'array',
            'subtotal' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'delivery_charge' => 'decimal:2',
            'grand_total' => 'decimal:2',
            'advance_verified' => 'decimal:2',
            'cod_amount' => 'decimal:2',
            'refund_due' => 'decimal:2',
            'edited_after_pack' => 'boolean',
            'is_duplicate_flag' => 'boolean',
            'courier_mismatch_at' => 'datetime',
            'verified_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'website_pushed_at' => 'datetime',
            'pickup_date' => 'date',
            'hold_expected_date' => 'date',
            'had_setback' => 'boolean',
            'queue_since' => 'datetime',
            'assigned_at' => 'datetime',
            'action_due_at' => 'datetime',
            'timer_overran_at' => 'datetime',
            'next_call_at' => 'datetime',
            'timer_extended_at' => 'datetime',
            'packaging_sent_at' => 'datetime',
            'book_after' => 'datetime',
            'taken_back_at' => 'datetime',
            'return_asked_at' => 'datetime',
            'courier_told_at' => 'datetime',
            'advance_waiver_requested_at' => 'datetime',
            'advance_waived_at' => 'datetime',
            'stock_waiver_requested_at' => 'datetime',
            'stock_waived_at' => 'datetime',
            'advance_hold_since' => 'datetime',
            'advance_reminded_at' => 'datetime',
            'hold_date_notified_at' => 'datetime',
            'external_paid_at' => 'datetime',
            'website_unpaid_at' => 'datetime',
            'unpack_needed_at' => 'datetime',
            'unpacked_at' => 'datetime',
            'return_received_at' => 'datetime',
            'booking_claimed_at' => 'datetime',
            'packaging_started_at' => 'datetime',
            'packed_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(OrderStatus::class, 'status_id');
    }

    public function moderator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'moderator_id');
    }

    public function packer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'packer_id');
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(DeliveryZone::class);
    }

    public function holdReason(): BelongsTo
    {
        return $this->belongsTo(StatusReason::class, 'hold_reason_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class)->orderBy('id');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(OrderNote::class)->orderBy('id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(OrderPayment::class)->orderBy('id');
    }

    /**
     * Orders a user may see for orders.view: all, or own. "Own" also includes
     * unclaimed orders still waiting to be taken, so agents can claim them.
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return match ($user->permissionScope('orders.view')) {
            'all' => $query,
            // Their own, and whatever waits for anyone to take (the Desk's one definition: new, record verified, no answer, advance holds).
            'own', 'team' => $query->where(fn ($q) => $q->where('orders.moderator_id', $user->id)
                ->orWhere(fn ($q) => app(DeskService::class)->whereWaiting($q))),
            default => $query->whereRaw('1 = 0'),
        };
    }

    /** RED: edited after packaging, box is wrong. EDITED: edited and repacked. */
    public function packMark(): ?string
    {
        if ($this->packed_version === null) {
            return null;
        }
        if ($this->packed_version < $this->current_version) {
            return 'repack';
        }

        return $this->edited_after_pack ? 'edited' : null;
    }
}
