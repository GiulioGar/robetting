/* ROBETTING home: "Osservatorio Quote" controls (competition filter, 1X2 / Over-Under 2.5 selector, scroll indicator).
   Progressive enhancement of the server-rendered box: every event and both markets are already in the HTML (without JS both markets are shown,
   one under the other, and the list just scrolls). Nothing is requested: filtering and switching only show/hide what is on the page.
   The competition filter and the market are independent: changing the market keeps the selected competition. No automatic scrolling. */
(function () {
    'use strict';

    var root = document.querySelector('[data-obs]');
    if (!root) { return; }
    var ctl = root.querySelector('[data-obs-ctl]');
    var scrollBox = root.querySelector('[data-obs-scroll]');
    var list = scrollBox && scrollBox.querySelector('[data-obs-list]');
    if (!ctl || !list) { return; }

    var tabsBox = ctl.querySelector('[data-obs-tabs]');
    var tabs = Array.prototype.slice.call(tabsBox.querySelectorAll('[data-obs-tab]'));
    var filter = ctl.querySelector('[data-obs-filter]');
    var events = Array.prototype.slice.call(list.querySelectorAll('[data-comp]'));
    var count = scrollBox.querySelector('[data-obs-count]');
    var more = scrollBox.querySelector('[data-obs-more]');

    // "N eventi" and the "scroll for more" hint follow what is currently visible; the hint exists only while rows are hidden below the fold.
    function refresh() {
        var shown = events.filter(function (e) { return !e.hidden; }).length;
        if (count) { count.textContent = shown + (shown === 1 ? ' evento' : ' eventi'); }
        var overflow = list.scrollHeight > list.clientHeight + 2;
        var end = !overflow || list.scrollTop + list.clientHeight >= list.scrollHeight - 4;
        scrollBox.classList.toggle('is-end', end);
        if (more) { more.hidden = end; }
    }

    function applyFilter() {
        var v = filter.value;
        events.forEach(function (e) { e.hidden = v !== '' && e.getAttribute('data-comp') !== v; });
        list.scrollTop = 0;
        refresh();
    }

    function select(key, focus) {
        root.setAttribute('data-market', key);
        tabs.forEach(function (t) {
            var on = t.getAttribute('data-obs-tab') === key;
            t.classList.toggle('is-on', on);
            t.setAttribute('aria-selected', on ? 'true' : 'false');
            t.tabIndex = on ? 0 : -1;
            if (on && focus) { t.focus(); }
        });
        list.setAttribute('aria-labelledby', 'rb-obs-t-' + key);
        list.removeAttribute('aria-label');
        refresh();   // the row height can differ between markets (e.g. a "not available" note)
    }

    tabs.forEach(function (t, i) {
        t.addEventListener('click', function () { select(t.getAttribute('data-obs-tab'), false); });
        t.addEventListener('keydown', function (ev) {
            var j = null;
            if (ev.key === 'ArrowRight') { j = (i + 1) % tabs.length; }
            else if (ev.key === 'ArrowLeft') { j = (i - 1 + tabs.length) % tabs.length; }
            else if (ev.key === 'Home') { j = 0; }
            else if (ev.key === 'End') { j = tabs.length - 1; }
            if (j !== null) { ev.preventDefault(); select(tabs[j].getAttribute('data-obs-tab'), true); }
        });
    });

    filter.addEventListener('change', applyFilter);
    list.addEventListener('scroll', refresh, { passive: true });
    window.addEventListener('resize', refresh);

    ctl.hidden = false;
    root.classList.add('is-js');
    select('1x2', false);
    applyFilter();
})();
