{{-- The app opened from the Home screen (iPhone and Android): pull the page down from its top to load it again, as a
     browser does by itself. Not while typing, not inside a popup or a list that is scrolled, and not on a sideways swipe. --}}
<div id="pull-refresh" aria-hidden="true" class="text-primary" style="position:fixed;left:50%;top:0;z-index:60;display:none;width:36px;height:36px;margin-left:-18px;border-radius:9999px;background:#fff;box-shadow:0 1px 6px rgba(0,0,0,.25);align-items:center;justify-content:center">
    <svg width="20" height="20" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M20 12a8 8 0 1 1-2.6-5.9M20 4v5h-5"/></svg>
</div>
<style>@keyframes pull-refresh-spin { to { rotate: 360deg } }</style>
<script>
    (function () {
        var standalone = window.navigator.standalone === true || window.matchMedia('(display-mode: standalone)').matches;
        if (! standalone || ! ('ontouchstart' in window)) { return; }
        document.documentElement.style.overscrollBehaviorY = 'contain'; // ours, not the phone's own as well
        var dot = document.getElementById('pull-refresh'), icon = dot.firstElementChild, startX = 0, startY = 0, pull = 0, on = false, busy = false, NEED = 64;
        var hide = function () { on = false; pull = 0; dot.style.display = 'none'; };
        document.addEventListener('touchstart', function (e) {
            var t = e.target, a = document.activeElement;
            if (busy || e.touches.length !== 1 || window.scrollY > 0 || (a && /^(INPUT|TEXTAREA|SELECT)$/.test(a.tagName))) { return; }
            for (var n = t; n && n !== document.body; n = n.parentElement) {
                if (n.scrollTop > 0 || getComputedStyle(n).position === 'fixed') { return; }
            }
            on = true; pull = 0; startX = e.touches[0].clientX; startY = e.touches[0].clientY;
        }, { passive: true });
        document.addEventListener('touchmove', function (e) {
            if (! on) { return; }
            var dx = e.touches[0].clientX - startX, dy = e.touches[0].clientY - startY;
            if (window.scrollY > 0 || (! pull && Math.abs(dx) > Math.abs(dy))) { hide(); return; }
            pull = Math.max(0, Math.min(dy * 0.5, 96));
            dot.style.display = pull > 8 ? 'flex' : 'none';
            dot.style.transform = 'translateY(' + (pull - 20) + 'px)';
            dot.style.opacity = Math.min(1, pull / NEED);
            icon.style.rotate = (pull * 4) + 'deg';
        }, { passive: true });
        var end = function () {
            if (! on) { return; }
            if (pull < NEED) { hide(); return; }
            on = false; busy = true;
            dot.style.transform = 'translateY(44px)';
            icon.style.animation = 'pull-refresh-spin .7s linear infinite';
            window.location.reload();
        };
        document.addEventListener('touchend', end, { passive: true });
        document.addEventListener('touchcancel', hide, { passive: true });
    })();
</script>
