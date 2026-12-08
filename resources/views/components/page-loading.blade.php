{{-- Every tap that opens another page or sends a form (owner 2026-12-09): at once the tapped item is marked, the page
     is dimmed and a thin bar runs at the top, until the next page shows, so nobody taps twice wondering if it worked.
     Taps a page handles itself (popups, the dashboard dates, anything that stops the normal load) are left alone.
     A download or a page that never comes: nothing stays dimmed (10 seconds for a link, 45 for a form that may upload a
     file). <x-page-loading /> --}}
<div id="page-loading" aria-hidden="true" class="bg-primary" style="position:fixed;left:0;top:0;z-index:80;height:3px;width:0;opacity:0;pointer-events:none;transition:width .2s ease-out"></div>
<style>
    html.is-loading main { opacity: .55; transition: opacity .15s; }
    [data-loading-tap] { opacity: .6; }
    .app-bottom-nav:has([data-loading-tap]) > :not([data-loading-tap]) { opacity: .45; }
    .app-bottom-nav [data-loading-tap] { opacity: 1; color: var(--color-primary); font-weight: 600; }
</style>
<script>
    (function () {
        var bar = document.getElementById('page-loading'), timer, grow;
        // These answer with a file and the page stays: Excel and print exports, the import sample.
        var files = /(\/export|\/excel|\/sample|download|\.csv|\.xlsx|\.pdf)/i;

        function stop() {
            clearTimeout(timer); clearInterval(grow);
            document.documentElement.classList.remove('is-loading');
            document.querySelectorAll('[data-loading-tap]').forEach(function (el) { el.removeAttribute('data-loading-tap'); });
            bar.style.opacity = '0'; bar.style.width = '0';
        }
        function start(el, wait) {
            stop();
            document.documentElement.classList.add('is-loading');
            if (el) { el.setAttribute('data-loading-tap', ''); }
            var w = 8;
            bar.style.width = w + '%'; bar.style.opacity = '1';
            grow = setInterval(function () { w += (90 - w) * 0.12; bar.style.width = w + '%'; }, 150);
            timer = setTimeout(stop, wait || 10000);
        }
        var samePlace = function (url) { return url.origin === location.origin && /^https?:$/.test(url.protocol); };
        var elsewhere = function (t) { return t && t !== '_self'; };

        document.addEventListener('click', function (e) {
            if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) { return; }
            if (! e.target.closest) { return; }
            var a = e.target.closest('a[href]');
            // A list row that opens its page by script (orders, customers): the row is marked, not a button inside it.
            var row = ! a && e.target.closest('[onclick*="location.href"]');
            if (row && ! e.target.closest('button, input, select, textarea, label')) { start(row); return; }
            if (! a || elsewhere(a.target) || a.hasAttribute('download') || a.hasAttribute('data-no-loading') || a.getAttribute('href').charAt(0) === '#') { return; }
            var url = new URL(a.href, location.href);
            if (! samePlace(url) || files.test(url.pathname) || (url.hash && url.pathname === location.pathname && url.search === location.search)) { return; }
            start(a);
        });
        document.addEventListener('submit', function (e) {
            var f = e.target;
            if (e.defaultPrevented || elsewhere(f.target) || f.hasAttribute('data-no-loading') || files.test(f.action)) { return; }
            start(e.submitter || null, 45000); // a form may upload a file: longer before giving up
        });
        // A form sent by code (a confirm popup's Yes, a picker that sends at once) gets the same.
        var send = HTMLFormElement.prototype.submit;
        HTMLFormElement.prototype.submit = function () {
            if (! elsewhere(this.target) && ! this.hasAttribute('data-no-loading') && ! files.test(this.action)) { start(null, 45000); }
            return send.call(this);
        };
        window.addEventListener('pageshow', stop); // back to a page kept in memory: not dimmed
    })();
</script>
