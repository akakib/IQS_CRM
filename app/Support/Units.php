<?php

namespace App\Support;

/**
 * The units a product is sold in. Counted units (piece, packet, box) are
 * whole things; measured units (gram, kg, ml, litre) are an amount, and the
 * price is per one of that unit.
 */
class Units
{
    /** key => label shown to staff */
    public const LABELS = [
        'pcs' => 'Pcs', 'packet' => 'Packet', 'box' => 'Box',
        'g' => 'Gram', 'kg' => 'KG', 'ml' => 'ML', 'l' => 'Litre',
    ];

    /** Measured units and how many grams one of them weighs for delivery (liquids counted as water). */
    public const GRAMS_PER = ['g' => 1, 'kg' => 1000, 'ml' => 1, 'l' => 1000];

    /**
     * What a custom line may be asked in (owner 2026-12-01): a weight or a volume, pieces, a dozen, or a pack of the
     * product (box, bag, carton...) whose content is set on the product. key => word shown to staff.
     */
    public const CUSTOM = [
        'g' => 'g', 'kg' => 'kg', 'ml' => 'ml', 'l' => 'litre', 'pcs' => 'pcs', 'dozen' => 'dozen',
        'packet' => 'packet', 'box' => 'box', 'carton' => 'carton', 'bottle' => 'bottle', 'jar' => 'jar', 'can' => 'can', 'bag' => 'bag', 'bundle' => 'bundle',
    ];

    /** The packs: how much one holds differs by product (products.packs: unit => [qty, of]). */
    public const PACKS = ['packet', 'box', 'carton', 'bottle', 'jar', 'can', 'bag', 'bundle'];

    /** What a pack may be said to hold. */
    public const PACK_OF = ['pcs', 'g', 'kg', 'ml', 'l'];

    /** "3 kg", "250 g", "1 box", "2 dozen". */
    public static function customLabel(float|string|null $qty, ?string $unit): string
    {
        return rtrim(rtrim(number_format((float) $qty, 3, '.', ''), '0'), '.').' '.(self::CUSTOM[$unit] ?? (string) $unit);
    }

    /**
     * An amount in grams, ml or pieces: [amount, 'g' | 'ml' | 'pc']. Always the small unit, so a kilo and a gram of the
     * same thing add up with no fractions lost. A pack is opened into what the product says it holds.
     *
     * @param  array<string, array{qty: float|int|string, of: string}>  $packs
     * @return array{0: float, 1: string}
     */
    public static function inSmallUnit(float $amount, string $unit, array $packs = []): array
    {
        return match (true) {
            $unit === 'g', $unit === 'kg' => [$amount * self::GRAMS_PER[$unit], 'g'],
            $unit === 'ml', $unit === 'l' => [$amount * self::GRAMS_PER[$unit], 'ml'],
            $unit === 'pcs' => [$amount, 'pc'],
            $unit === 'dozen' => [$amount * 12, 'pc'],
            in_array($unit, self::PACKS, true) && isset($packs[$unit]['qty'], $packs[$unit]['of']) && (float) $packs[$unit]['qty'] > 0 && in_array($packs[$unit]['of'], self::PACK_OF, true) => self::inSmallUnit($amount * (float) $packs[$unit]['qty'], $packs[$unit]['of']),
            in_array($unit, self::PACKS, true) => throw new \InvalidArgumentException(__('Say how much one :u of this product holds.', ['u' => self::CUSTOM[$unit]])),
            default => throw new \InvalidArgumentException(__('Pick a unit for the custom size.')),
        };
    }

    /**
     * How many of the item's own unit a custom amount is: 3 kg of an item listed as 250 g = 12; 100 g of it = 0.4;
     * a box of 24 of an item listed by the piece = 24. The line keeps this number, so stock, cost and weight follow.
     *
     * @param  object  $variant  unit, size_qty, size_unit
     */
    public static function customQty(float $amount, string $unit, object $variant, array $packs = []): float
    {
        [$base, $measure] = self::inSmallUnit($amount, $unit, $packs);
        if (self::measured($variant->unit)) {
            // Sold by weight or volume: one of its unit is so many grams or ml.
            $own = in_array($variant->unit, ['g', 'kg'], true) ? 'g' : 'ml';
            $per = self::GRAMS_PER[$variant->unit];
        } elseif ($measure === 'pc') {
            [$own, $per] = ['pc', 1];
        } else {
            $own = in_array($variant->size_unit ?? null, ['g', 'ml'], true) && (float) ($variant->size_qty ?? 0) > 0 ? $variant->size_unit : null;
            $per = (float) ($variant->size_qty ?? 0);
            if (! $own) {
                throw new \InvalidArgumentException(__('This item has no size in grams or ml. Set its size on the product first, or sell it by the piece.'));
            }
        }
        if ($own !== $measure) {
            throw new \InvalidArgumentException($measure === 'pc' ? __('This item is sold by weight or volume: type the amount in that.') : __('A weight cannot be taken from a liquid, nor a volume from a weight.'));
        }
        $qty = round($base / $per, 3);
        if ($qty <= 0) {
            throw new \InvalidArgumentException(__('The custom amount is too small.'));
        }

        return $qty;
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::LABELS);
    }

    public static function measured(?string $unit): bool
    {
        return isset(self::GRAMS_PER[$unit]);
    }

    /** "×2" for pieces, "×2 packet", "500 g", "1.5 kg", "250 ml". */
    public static function qty(float|string|null $qty, ?string $unit): string
    {
        $n = rtrim(rtrim(number_format((float) $qty, 3, '.', ''), '0'), '.');

        return match (true) {
            self::measured($unit) => $n.' '.$unit,
            $unit === 'packet', $unit === 'box' => '×'.$n.' '.$unit,
            default => '×'.$n,
        };
    }

    /**
     * The size of one item as written in its name ("500g", "3kg", "350 gm", "600ml", "1.5 L", "৫০০ গ্রাম"):
     * [amount, 'g' | 'ml'], kilos and litres turned into grams and ml. The first name that has one wins
     * (the variant's, then the product's). Null when no name says it.
     *
     * @return array{0: float, 1: string}|null
     */
    public static function sizeFromName(?string ...$names): ?array
    {
        foreach ($names as $name) {
            $text = Phone::englishDigits((string) $name);
            if (preg_match('/(\d+(?:[.,]\d+)?)\s*(kgs?|kilo|gms?|grams?|g|ml|ltrs?|litres?|liters?|l|কেজি|গ্রাম|মিলি|লিটার)(?![a-z])/iu', $text, $m)) {
                $qty = (float) str_replace(',', '.', $m[1]);
                $unit = mb_strtolower($m[2]);
                [$times, $as] = match (true) {
                    in_array($unit, ['kg', 'kgs', 'kilo', 'কেজি'], true) => [1000, 'g'],
                    in_array($unit, ['ml', 'মিলি'], true) => [1, 'ml'],
                    in_array($unit, ['l', 'ltr', 'ltrs', 'litre', 'litres', 'liter', 'liters', 'লিটার'], true) => [1000, 'ml'],
                    default => [1, 'g'],
                };
                if ($qty > 0) {
                    return [round($qty * $times, 3), $as];
                }
            }
        }

        return null;
    }

    /**
     * A product's name with its size, the size never written twice (owner 2026-12-18: "Kunafa Bar – 100g · 100g").
     * The size is left off when the product name already says it: the same amount ("100g" in "Bar – 100 gm") or the
     * same words ("Combo" in "Gift Combo", "5 Packs" in "Ramen – 5 Packs").
     */
    public static function itemName(?string $product, ?string $variant): string
    {
        $product = trim((string) $product);

        return ($size = self::sizeToShow($product, $variant)) !== null ? $product.' · '.$size : $product;
    }

    /** The size to write after a product's name, or null when there is none or the name already says it. */
    public static function sizeToShow(?string $product, ?string $variant): ?string
    {
        $variant = trim((string) $variant);
        if ($variant === '' || $variant === 'Default') {
            return null;
        }
        $product = (string) $product;
        $sameWords = (bool) preg_match('/(?<![\p{L}\p{N}])'.preg_quote($variant, '/').'(?![\p{L}\p{N}])/iu', $product);
        $onlyASize = (bool) preg_match('/^\d+(?:[.,]\d+)?\s*[\p{L}]+$/u', Phone::englishDigits($variant));
        $sameSize = $onlyASize && ($size = self::sizeFromName($variant)) !== null && $size == self::sizeFromName($product);

        return $sameWords || $sameSize ? null : $variant;
    }

    /** Grams and ml in the big unit once there is enough: "42.5 kg", "750 g", "3.6 L", "250 ml". */
    public static function amount(float $grams, float $ml = 0): string
    {
        $one = fn (float $n, string $small, string $big) => $n >= 1000
            ? rtrim(rtrim(number_format($n / 1000, 2, '.', ','), '0'), '.').' '.$big
            : rtrim(rtrim(number_format($n, 1, '.', ','), '0'), '.').' '.$small;
        $parts = array_filter([$grams > 0 ? $one($grams, 'g', 'kg') : null, $ml > 0 ? $one($ml, 'ml', 'L') : null]);

        return $parts ? implode(' · ', $parts) : '-';
    }

    /** The size of one piece of an order line ("700 g", "1 kg", "800 ml"), for the packer; null when sold by weight or no size. */
    public static function itemSize(object $item): ?string
    {
        $v = $item->variant ?? null;
        if (self::measured($item->unit ?? null) || ! $v || ! in_array($v->size_unit, ['g', 'ml'], true) || (float) $v->size_qty <= 0) {
            return null;
        }

        return self::amount($v->size_unit === 'g' ? (float) $v->size_qty : 0, $v->size_unit === 'ml' ? (float) $v->size_qty : 0);
    }

    /** Shipping weight of one order line, in grams. */
    public static function weight(float $qty, ?string $unit, ?int $weightEach): int
    {
        return (int) round(self::measured($unit) ? $qty * self::GRAMS_PER[$unit] : ($weightEach ?? 0) * $qty);
    }

    /**
     * One piece in grams: its weight when set, else its size when that is in grams (a "250 g" pack with no weight
     * typed weighs 250 g). 0 = not known. For what waits for stock (kg on the Pre-order tab); delivery keeps weight_g.
     */
    public static function pieceGrams(int|float|string|null $weightG, int|float|string|null $sizeQty, ?string $sizeUnit): float
    {
        return (float) $weightG > 0 ? (float) $weightG : ($sizeUnit === 'g' && (float) $sizeQty > 0 ? (float) $sizeQty : 0.0);
    }

    /** The same for a whole order line, in SQL ($i = order_items alias, $v = product_variants alias). */
    public static function lineGramsSql(string $i, string $v): string
    {
        return "(CASE WHEN COALESCE({$i}.weight_g, 0) > 0 THEN {$i}.weight_g WHEN {$v}.size_unit = 'g' AND {$v}.size_qty > 0 THEN {$i}.qty * {$v}.size_qty ELSE 0 END)";
    }
}
