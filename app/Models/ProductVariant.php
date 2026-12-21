<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Price and availability changes are recorded by ProductService
 * (price_history, availability_events) rather than the generic activity log.
 */
class ProductVariant extends Model
{
    use HasFactory, SoftDeletes;

    public const AVAILABILITY = ['in_stock' => 'In stock', 'backorder' => 'Pre-order', 'out_of_stock' => 'Out of stock'];

    protected $fillable = [
        'product_id', 'sku', 'barcode', 'shelf_code', 'name', 'unit', 'pack_qty', 'weight_g', 'cost_price', 'is_default', 'stock_of_variant_id', 'stock_units',
        'sort_order', 'is_active', 'search_text', 'availability_status', 'backorder_limit_qty',
        'backorder_taken_qty', 'availability_source', 'oos_marked_by', 'oos_marked_at',
        'expected_restock_date', 'oos_review_at', 'preorder_days',
    ];

    /**
     * Delivery days a Pre-order size shows on the website: a number ("15") or a range ("7-10"), days 1 to 90, the
     * first of a range smaller. Refused with the reason in words.
     */
    public static function preorderDaysRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) {
            $v = trim((string) $value);
            if ($v === '') {
                return;
            }
            if (! preg_match('/^(\d+)(?:\s*-\s*(\d+))?$/', $v, $m)) {
                $fail(__('Delivery days: write a number like 15 or a range like 7-10.'));

                return;
            }
            $a = (int) $m[1];
            $b = isset($m[2]) ? (int) $m[2] : null;
            if ($a < 1 || $a > 90 || ($b !== null && ($b < 1 || $b > 90))) {
                $fail(__('Delivery days must be from 1 to 90.'));
            } elseif ($b !== null && $a >= $b) {
                $fail(__('Delivery days: in a range the first number must be smaller, like 7-10.'));
            }
        };
    }

    /** The days a pre-order size takes when none are typed on it: the website shows the same (owner 2026-12-22). */
    public const DEFAULT_PREORDER_DAYS = '8-10';

    /** "7 - 10" is kept as "7-10"; empty is null. */
    public static function cleanPreorderDays(?string $value): ?string
    {
        $v = preg_replace('/\s*-\s*/', '-', trim((string) $value));

        return $v === '' ? null : $v;
    }

    protected function casts(): array
    {
        return [
            'pack_qty' => 'decimal:3',
            'cost_price' => 'decimal:2',
            'backorder_limit_qty' => 'decimal:3',
            'backorder_taken_qty' => 'decimal:3',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            'oos_marked_at' => 'datetime',
            'oos_review_at' => 'datetime',
            'expected_restock_date' => 'date',
            'stock_qty' => 'float',
            'stock_counted_at' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function markedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'oos_marked_by');
    }

    public function prices(): HasMany
    {
        return $this->hasMany(VariantPrice::class, 'variant_id');
    }

    public function isSellable(): bool
    {
        return $this->is_active && $this->availability_status !== 'out_of_stock';
    }

    public function availabilityLabel(): string
    {
        return __(self::AVAILABILITY[$this->availability_status] ?? $this->availability_status);
    }

    public static function searchTextFor(string $productName, string $variantName, string $sku, ?string $barcode = null): string
    {
        return mb_substr(mb_strtolower(trim("{$productName} {$variantName} {$sku} {$barcode}")), 0, 600);
    }
}
