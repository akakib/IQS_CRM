{{-- A product photo, big. Any small product photo marked data-zoom opens here when the photo itself is tapped (not
     its name or the rest of its row); the round button, the dark area or Escape closes it. One per page, in the layout. --}}
<div id="image-zoom" role="dialog" aria-modal="true" aria-label="{{ __('Product photo') }}" style="position:fixed;inset:0;z-index:120;display:none;align-items:center;justify-content:center;padding:16px;background:rgba(0,0,0,.82)">
    <img alt="" style="max-width:100%;max-height:88vh;border-radius:12px;background:#fff;box-shadow:0 10px 40px rgba(0,0,0,.5)">
    <button type="button" aria-label="{{ __('Close') }}" style="position:absolute;top:calc(12px + env(safe-area-inset-top));right:12px;display:flex;width:40px;height:40px;align-items:center;justify-content:center;border-radius:9999px;background:#fff;color:#111827;box-shadow:0 1px 6px rgba(0,0,0,.35)">
        <svg width="20" height="20" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path stroke-linecap="round" d="M6 6l12 12M18 6 6 18"/></svg>
    </button>
</div>
<script>
    (function () {
        var box = document.getElementById('image-zoom'), big = box.querySelector('img');
        // Opening adds a step to the browser history (owner 2026-12-07): the phone's Back closes the photo and leaves
        // the page as it was, instead of leaving the page. The round button, the dark area and Escape step back too.
        var open = false;
        var hide = function () { box.style.display = 'none'; big.removeAttribute('src'); open = false; };
        var close = function () { if (open && history.state && history.state.iqsZoom) { history.back(); } else { hide(); } };
        window.addEventListener('popstate', function () { if (open) { hide(); } });
        // Before anything else on the page hears the tap: the photo's row, link or button must not act as well.
        document.addEventListener('click', function (e) {
            var img = e.target.closest ? e.target.closest('img') : null;
            if (! img || ! img.closest('[data-zoom]') || ! (img.currentSrc || img.src)) { return; }
            e.preventDefault(); e.stopPropagation();
            var src = img.currentSrc || img.src;
            big.src = src; box.style.display = 'flex';
            if (! open) { open = true; history.pushState({ iqsZoom: 1 }, ''); }
            // A website thumbnail (name-150x150.jpg): show the full photo once it has loaded, if there is one.
            var full = src.replace(/-\d{2,4}x\d{2,4}(\.(?:jpe?g|png|webp|gif))(\?.*)?$/i, '$1$2');
            if (full !== src) { var probe = new Image(); probe.onload = function () { if (big.getAttribute('src') === src) { big.src = full; } }; probe.src = full; }
        }, true);
        box.addEventListener('click', function (e) { if (e.target !== big) { close(); } });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && box.style.display !== 'none') { close(); } });
    })();
</script>
