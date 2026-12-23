/* Home: keeps the reading position when the statistical market / threshold changes.
   The selector links stay plain GET links (URL, history and calendar behaviour unchanged). Before navigating we remember
   which match row is just under the sticky selector and its distance from the top of the viewport, plus which
   "Altre competizioni" / national groups are open; after the reload the groups are reopened first and the row is scrolled back.
   Nothing is restored when the day changes, and a stored position expires after a few seconds.
   Back/forward: the open groups and scroll of each URL are saved when the page is left and reapplied when it is shown again. */
(function () {
    'use strict';
    var KEY = 'rb-home-mk-anchor';
    var box = document.querySelector('[data-testid="home-market-selector"]');
    if (!box) { return; }

    function put(k, v) { try { if (v === null) { sessionStorage.removeItem(k); } else { sessionStorage.setItem(k, JSON.stringify(v)); } } catch (e) { /* storage unavailable: no restore */ } }
    function get(k) { try { var r = sessionStorage.getItem(k); return r ? JSON.parse(r) : null; } catch (e) { return null; } }
    function dateOf(url) { try { return new URL(url, location.href).searchParams.get('date') || ''; } catch (e) { return ''; } }

    var other = document.querySelector('details.rb-other');
    function groups() {   // open state of "Altre competizioni" and of the national groups (stable key: data-country = slug of the country)
        var g = { other: !!(other && other.open), c: [] };
        if (other) {
            var cs = other.querySelectorAll('details.rb-country[data-country]');
            for (var i = 0; i < cs.length; i++) { if (cs[i].open) { g.c.push(cs[i].getAttribute('data-country')); } }
        }
        return g;
    }
    function reopen(g) {   // exact state, closed groups included: on days without main competitions the server renders every group open
        if (!g || !other) { return; }
        other.open = !!g.other;
        var cs = other.querySelectorAll('details.rb-country[data-country]');
        for (var i = 0; i < cs.length; i++) { cs[i].open = !!g.c && g.c.indexOf(cs[i].getAttribute('data-country')) !== -1; }
    }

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

    var leftY = null;   // scroll when the page was left through a selector link
    // Page restored from the back/forward cache: some browsers re-clamp the scroll after the restore; put it back where it was left.
    window.addEventListener('pageshow', function (e) { if (e.persisted && leftY !== null) { window.scrollTo(0, leftY); setTimeout(function () { window.scrollTo(0, leftY); }, 50); } });

    box.addEventListener('click', function (e) {
        var a = e.target.closest ? e.target.closest('a[href]') : null;
        if (!a || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) { return; }
        var an = anchor();
        remember();
        leftY = window.pageYOffset;
        put(KEY, { href: an ? an.href : null, offset: an ? an.offset : 0, date: dateOf(a.href), t: Date.now(), y: window.pageYOffset, g: groups() });
    });

    // Back/forward: keep the open groups + scroll of THIS url up to date while the page is being read (pagehide reports an unreliable scroll).
    var PAGE = 'rb-home-view:' + location.pathname + location.search;
    var timer = null;
    function remember() { put(PAGE, { g: groups(), y: window.pageYOffset }); }
    function later() { clearTimeout(timer); timer = setTimeout(remember, 150); }
    window.addEventListener('scroll', later, { passive: true });
    document.addEventListener('toggle', later, true);

    var nav = (performance.getEntriesByType && performance.getEntriesByType('navigation')[0]) || null;
    var navType = nav ? nav.type : 'navigate';

    if (navType === 'back_forward') {
        var view = get(PAGE);
        if (view) {
            reopen(view.g);
            window.addEventListener('load', function () { if (typeof view.y === 'number') { window.scrollTo(0, view.y); } });
        }
        put(KEY, null);
        return;
    }

    var saved = get(KEY);
    put(KEY, null);
    if (!saved || Date.now() - saved.t > 15000 || navType !== 'navigate' || saved.date !== dateOf(location.href)) { return; }   // a different day never inherits the open groups

    reopen(saved.g);   // before measuring: the anchored row may sit inside a group that is closed by default

    var target = null;
    if (saved.href) {
        var rows = document.querySelectorAll('.rb-home__grid [data-testid="home-match"]');
        for (var i = 0; i < rows.length; i++) { if (rows[i].getAttribute('href') === saved.href) { target = rows[i]; break; } }
        if (target) {   // still hidden in a closed group: fall back to the saved scroll position
            for (var p = target.parentElement; p; p = p.parentElement) { if (p.tagName === 'DETAILS' && !p.open) { target = null; break; } }
        }
    }
    var y = target ? window.pageYOffset + target.getBoundingClientRect().top - saved.offset : saved.y;
    if (typeof y === 'number' && isFinite(y)) { window.scrollTo(0, Math.max(0, y)); }
})();
