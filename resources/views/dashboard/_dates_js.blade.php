{{-- Date chips without a page load (owner 2026-12-08: taps felt dead in the phone app, which shows no loading bar).
     A tap turns the chip green and dims the cards at once; the same dashboard page is fetched and only #dash-money is
     put in place, so the numbers are exactly the page's. A pick seen in the last minute shows at once and is checked
     again behind it (which also keeps the pick in the session). Anything wrong: the normal page load, never stuck. --}}
<script>
    (function () {
        var ON = ['border-primary', 'bg-primary', 'text-white'], OFF = ['border-gray-300', 'bg-white', 'text-gray-700', 'hover:bg-gray-50'];
        var cache = {}, seq = 0, FRESH = 60000;
        var box = function () { return document.getElementById('dash-money'); };

        function mark(link) {
            var el = box();
            el.querySelectorAll('[data-dash-pick]:not([data-dash-clear]), [data-dash-custom]').forEach(function (c) {
                var on = c === link;
                c.classList.remove.apply(c.classList, on ? OFF : ON);
                c.classList.add.apply(c.classList, on ? ON : OFF);
            });
            var cards = el.querySelector('[data-dash-cards]');
            if (cards) { cards.style.opacity = '.5'; cards.setAttribute('aria-busy', 'true'); }
        }

        function put(html) {
            var next = new DOMParser().parseFromString(html, 'text/html').getElementById('dash-money');
            if (! next) { return false; }
            // What is on screen now is not pulled away (a page that shrinks under the finger can leave the iPhone app's
            // bottom bar floating), but only that much is kept: never the old full height, or a short pick after a long
            // one left a long empty page below (owner 2026-12-09).
            var old = box();
            next.style.minHeight = Math.max(0, Math.min(old.offsetHeight, Math.ceil(window.innerHeight - old.getBoundingClientRect().top))) + 'px';
            old.replaceWith(document.adoptNode(next)); // Alpine starts the new parts by itself
            return true;
        }

        function load(url, push) {
            var mine = ++seq, hit = cache[url];
            if (hit && Date.now() - hit.at < FRESH && put(hit.html)) {
                if (push) { history.pushState({ dash: 1 }, '', url); }
                push = false; // shown; the fetch below only refreshes it
            }
            fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'text/html' } })
                .then(function (res) {
                    if (! res.ok || res.redirected) { throw new Error('page'); }
                    return res.text();
                })
                .then(function (html) {
                    cache[url] = { html: html, at: Date.now() };
                    if (mine !== seq || (hit && hit.html === html && ! push)) { return; } // a later tap wins; nothing changed
                    if (! put(html)) { throw new Error('page'); }
                    if (push) { history.pushState({ dash: 1 }, '', url); }
                })
                .catch(function () { if (mine === seq) { window.location.href = url; } });
        }

        document.addEventListener('click', function (e) {
            var a = e.target.closest('#dash-money a[data-dash-pick]');
            if (! a || e.metaKey || e.ctrlKey || e.shiftKey || e.button !== 0) { return; }
            e.preventDefault();
            if (a.hasAttribute('data-dash-clear')) { cache = {}; }
            mark(a.hasAttribute('data-dash-clear') ? box().querySelector('[data-dash-pick]') : a);
            load(a.href, true);
        });
        document.addEventListener('submit', function (e) {
            var form = e.target.closest('#dash-money form[data-dash-form]');
            if (! form) { return; }
            e.preventDefault();
            mark(box().querySelector('[data-dash-custom]'));
            load(form.action + '?' + new URLSearchParams(new FormData(form)).toString(), true);
        });
        window.addEventListener('popstate', function () { load(location.href, false); });
    })();
</script>
