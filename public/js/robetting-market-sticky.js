/* Home: keeps the reading position when the statistical market / threshold changes.
   The selector links stay plain GET links (URL, history and calendar behaviour unchanged). Before navigating we remember
   which match row is just under the sticky selector and how far below it; after the reload we scroll that row back to the same offset.
   Nothing is stored for back/forward or reloads, and a stored position expires after a few seconds. */
(function () {
    'use strict';
    var KEY = 'rb-home-mk-anchor';
    var box = document.querySelector('[data-testid="home-market-selector"]');
    if (!box) { return; }

    function store(v) { try { if (v === null) { sessionStorage.removeItem(KEY); } else { sessionStorage.setItem(KEY, JSON.stringify(v)); } } catch (e) { /* storage unavailable: no restore */ } }
    function load() { try { var r = sessionStorage.getItem(KEY); return r ? JSON.parse(r) : null; } catch (e) { return null; } }
    function dateOf(url) { try { return new URL(url, location.href).searchParams.get('date') || ''; } catch (e) { return ''; } }

    function anchor() {
        var bottom = box.getBoundingClientRect().bottom;
        var rows = document.querySelectorAll('.rb-home__grid [data-testid="home-match"]');
        for (var i = 0; i < rows.length; i++) {
            var r = rows[i].getBoundingClientRect();
            if (r.bottom > bottom + 4) {   // first row not hidden behind the selector (may be partly under it)
                return { href: rows[i].getAttribute('href'), offset: r.top };   // distance from the viewport top: independent of whether the selector is stuck or not
            }
        }
        return null;
    }

    box.addEventListener('click', function (e) {
        var a = e.target.closest ? e.target.closest('a[href]') : null;
        if (!a || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) { return; }
        var an = anchor();
        store(an ? { href: an.href, offset: an.offset, date: dateOf(a.href), t: Date.now(), y: window.pageYOffset } : { date: dateOf(a.href), t: Date.now(), y: window.pageYOffset });
    });

    var nav = (performance.getEntriesByType && performance.getEntriesByType('navigation')[0]) || null;
    var saved = load();
    store(null);
    if (!saved || Date.now() - saved.t > 15000 || (nav && nav.type !== 'navigate') || saved.date !== dateOf(location.href)) { return; }

    var target = null;
    if (saved.href) {
        var rows = document.querySelectorAll('.rb-home__grid [data-testid="home-match"]');
        for (var i = 0; i < rows.length; i++) { if (rows[i].getAttribute('href') === saved.href) { target = rows[i]; break; } }
        if (target) {   // rows inside a collapsed "Altre competizioni" group are not rendered open after a reload
            for (var p = target.parentElement; p; p = p.parentElement) { if (p.tagName === 'DETAILS' && !p.open) { target = null; break; } }
        }
    }
    var y = target
        ? window.pageYOffset + target.getBoundingClientRect().top - saved.offset
        : saved.y;
    if (typeof y === 'number' && isFinite(y)) { window.scrollTo(0, Math.max(0, y)); }
})();
