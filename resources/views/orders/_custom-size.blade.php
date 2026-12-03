{{-- Custom size (owner 2026-12-01): the one place that knows how a custom amount turns into the item's own unit in the
     browser, the same sum the server does (App\Support\Units::customQty). Included once by the order form and the
     order edit form; _custom-row draws the inputs on each line. --}}
<script>
window.IqsCustom = {
    units: @js(collect(\App\Support\Units::CUSTOM)->map(fn ($l, $k) => ['key' => $k, 'label' => __($l)])->values()),
    packs: @js(\App\Support\Units::PACKS),
    of: @js(collect(\App\Support\Units::PACK_OF)->map(fn ($k) => ['key' => $k, 'label' => __(\App\Support\Units::CUSTOM[$k])])->values()),
    per: { g: 1, kg: 1000, ml: 1, l: 1000 },
    isPack(u) { return this.packs.includes(u); },
    // Only the units this item can be given in: a weight for a thing with a weight, a volume for a liquid, never both;
    // a thing with no size goes by the piece, the dozen or a pack. So a wrong pick cannot be made.
    measureOf(it) { return this.per[it.unit] ? ((it.unit === 'g' || it.unit === 'kg') ? 'g' : 'ml') : ((it.size_unit === 'g' || it.size_unit === 'ml') && Number(it.size_qty) > 0 ? it.size_unit : null); },
    unitsFor(it) {
        const m = this.measureOf(it), sold = !!this.per[it.unit];
        return this.units.filter(u => (u.key === 'g' || u.key === 'kg') ? m === 'g' : ((u.key === 'ml' || u.key === 'l') ? m === 'ml' : ((u.key === 'pcs' || u.key === 'dozen') ? !sold : true)));
    },
    // What the product says a pack holds, or what was typed for it on this line just now.
    packsOf(it) {
        const p = Object.assign({}, it.packs || {});
        if (this.isPack(it.custom_unit) && Number(it.pack_qty) > 0 && it.pack_of) p[it.custom_unit] = { qty: Number(it.pack_qty), of: it.pack_of };
        return p;
    },
    small(amount, unit, packs) {
        if (unit === 'g' || unit === 'kg') return [amount * this.per[unit], 'g'];
        if (unit === 'ml' || unit === 'l') return [amount * this.per[unit], 'ml'];
        if (unit === 'pcs') return [amount, 'pc'];
        if (unit === 'dozen') return [amount * 12, 'pc'];
        const p = packs[unit];
        return p && Number(p.qty) > 0 && p.of ? this.small(amount * Number(p.qty), p.of, {}) : null;
    },
    // [how many of the item's own unit, or null] and why not.
    work(it) {
        const amount = Number(it.custom_qty) || 0;
        if (!(amount > 0) || !it.custom_unit) return [null, ''];
        const b = this.small(amount, it.custom_unit, this.packsOf(it));
        if (!b) return [null, @js(__('Say how much one of it holds.'))];
        let own, per;
        if (this.per[it.unit]) { own = (it.unit === 'g' || it.unit === 'kg') ? 'g' : 'ml'; per = this.per[it.unit]; }
        else if (b[1] === 'pc') { own = 'pc'; per = 1; }
        else { own = (it.size_unit === 'g' || it.size_unit === 'ml') && Number(it.size_qty) > 0 ? it.size_unit : null; per = Number(it.size_qty); }
        if (!own) return [null, @js(__('This item has no size in grams or ml. Sell it by the piece, or set its size on the product.'))];
        if (own !== b[1]) return [null, b[1] === 'pc' ? @js(__('This item is sold by weight or volume: type the amount in that.')) : @js(__('A weight cannot be taken from a liquid, nor a volume from a weight.'))];
        const q = Math.round(b[0] / per * 1000) / 1000;
        return q > 0 ? [q, ''] : [null, @js(__('The custom amount is too small.'))];
    },
    qty(it) { return this.work(it)[0]; },
    why(it) { return this.work(it)[1]; },
    // The price this amount would be at the listed price: shown beside the box, never forced.
    listed(it) { const q = this.qty(it); return q === null ? null : Math.round(q * Number(it.list ?? it.price ?? 0) * 100) / 100; },
    low(it) { const l = this.listed(it); return l !== null && it.custom_price !== '' && it.custom_price !== null && it.custom_price !== undefined && Number(it.custom_price) < l - 0.5; },
    hint(it) { const l = this.listed(it); return l === null ? '' : @js(__('At the listed price this amount is')) + ' ৳' + l.toLocaleString('en-IN', { maximumFractionDigits: 2 }); },
    price(it) { return Number(it.custom_price) || 0; },
    // The line's name as it will be saved (OrderService::customItem): the custom amount takes the place of a variant that
    // is only a size, so "Dates · 1kg" with 250 g typed reads "Dates · 250 g (custom)" while typing.
    sizeRe: /\d+(?:[.,]\d+)?\s*(?:kgs?|kilo|gms?|grams?|g|ml|ltrs?|litres?|liters?|l|কেজি|গ্রাম|মিলি|লিটার)(?![a-z])/iu,
    name(it) {
        const amount = Number(it.custom_qty) || 0, label = String(it.label || '');
        if (!it.custom || !(amount > 0) || !it.custom_unit) return label;
        const parts = label.split(' · ');
        if (parts.length > 1 && this.sizeRe.test(parts[parts.length - 1])) parts.pop();
        const u = this.units.find(x => x.key === it.custom_unit);
        return parts.join(' · ') + ' · ' + (Math.round(amount * 1000) / 1000) + ' ' + (u ? u.label : it.custom_unit) + ' (' + @js(__('custom')) + ')';
    },
    // Under the name: the SKU and the price this line is sold at (the typed price once there is one).
    sub(it) {
        const sku = String(it.sub || '').split(' · ')[0];
        const p = it.custom_price === '' || it.custom_price === null || it.custom_price === undefined ? null : Number(it.custom_price);
        return p === null ? sku : sku + ' · ৳' + p.toLocaleString('en-IN', { maximumFractionDigits: 2 });
    },
    // Weight for the delivery charge, in grams.
    weight(it) { const q = this.qty(it); if (q === null) return 0; return this.per[it.unit] ? q * this.per[it.unit] : (Number(it.weight_g) || 0) * q; },
    // Ticked for the first time: a unit that fits the item, and what the product already knows about its packs.
    start(it) {
        if (!it.custom) return;
        if (!it.custom_unit) it.custom_unit = this.per[it.unit] ? (it.unit === 'ml' || it.unit === 'l' ? 'ml' : 'g') : (it.size_unit === 'g' ? 'g' : (it.size_unit === 'ml' ? 'ml' : 'pcs'));
        if (it.custom_qty === undefined) it.custom_qty = '';
        if (it.custom_price === undefined) it.custom_price = '';
        this.pick(it, it.custom_unit);
    },
    // Another pack picked: what the product knows of it, or empty to be typed. A number typed for a box is never
    // carried over to a carton.
    pick(it, unit) {
        const same = it.custom_unit === unit;
        it.custom_unit = unit;
        const known = (it.packs || {})[unit];
        it.pack_qty = known ? Number(known.qty) : (same ? (it.pack_qty || '') : '');
        it.pack_of = known ? known.of : (same ? (it.pack_of || 'pcs') : 'pcs');
    },
};
</script>
