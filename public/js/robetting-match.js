/* Match page "Analisi Match": reveal-on-scroll. Cards fade in and their bars grow to the server-rendered value the first time they enter
   the viewport; big percentages count up to the printed number. Nothing is computed here: the final values are already in the HTML, so
   without JS (or with reduced motion) the page is complete and static. */
(function () {
    'use strict';
    var root = document.querySelector('.rb-match');
    if (!root || !('IntersectionObserver' in window)) { return; }
    if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) { return; }

    function countUp(el) {
        var txt = el.textContent, m = txt.match(/^(\D*)(\d+(?:[.,]\d+)?)(.*)$/);
        if (!m) { return; }
        var sep = m[2].indexOf(',') >= 0 ? ',' : '.', dec = (m[2].split(/[.,]/)[1] || '').length, to = parseFloat(m[2].replace(',', '.'));
        var t0 = null, dur = 900;
        function step(t) {
            if (t0 === null) { t0 = t; }
            var k = Math.min(1, (t - t0) / dur), e = 1 - Math.pow(1 - k, 3);
            el.textContent = m[1] + (to * e).toFixed(dec).replace('.', sep) + m[3];
            if (k < 1) { requestAnimationFrame(step); } else { el.textContent = txt; }
        }
        requestAnimationFrame(step);
    }

    root.classList.add('rb-anim');
    var io = new IntersectionObserver(function (entries) {
        entries.forEach(function (en) {
            if (!en.isIntersecting) { return; }
            var el = en.target;
            el.classList.add('is-in');
            if (el.matches('.rb-sec, .rb-mq')) { el.querySelectorAll('[data-count]').forEach(countUp); }
            io.unobserve(el);
        });
    }, { threshold: 0.12 });
    root.querySelectorAll('.rb-pane > .rb-sec, .rb-sec--cs, .rb-split, .rb-h2h, .rb-pt, .rb-bars, .rb-ins, .rb-mq').forEach(function (el) { io.observe(el); });
})();

// Last-5 form pills: floating match card (hover, keyboard focus, tap). The card is a body-level layer filled from the pill's hidden
// .rb-ftip__src (server-rendered, escaped), so the rounded hero/cards never clip it; positioned above the pill, clamped to the viewport.
(function () {
    var card = document.createElement('div');
    card.className = 'rb-ftip'; card.setAttribute('role', 'tooltip');
    document.body.appendChild(card);
    var cur = null, hideT = null;

    function place(el) {
        var r = el.getBoundingClientRect(), w = card.offsetWidth, h = card.offsetHeight;
        var cx = r.left + r.width / 2;
        var x = Math.max(8, Math.min(cx - w / 2, window.innerWidth - w - 8));
        var below = r.top - h - 12 < 8;
        var y = below ? r.bottom + 10 : r.top - h - 10;
        card.classList.toggle('is-below', below);
        card.style.left = x + 'px'; card.style.top = y + 'px';
        card.style.setProperty('--ax', (cx - x) + 'px');
    }
    function show(el) {
        clearTimeout(hideT);
        var src = el.querySelector('.rb-ftip__src');
        if (!src) { return; }
        if (cur !== el) {
            if (cur) { cur.classList.remove('is-tip'); }
            card.innerHTML = src.innerHTML;
            card.className = 'rb-ftip rb-ftip--' + (el.getAttribute('data-r') || (el.className.match(/rb-pill--([VNP])\b/) || [0, 'N'])[1]);
            cur = el; el.classList.add('is-tip');
        }
        place(el);
        requestAnimationFrame(function () { card.classList.add('is-on'); });
    }
    function hide() {
        card.classList.remove('is-on');
        if (cur) { cur.classList.remove('is-tip'); }
        cur = null;
    }
    function pill(t) { return t && t.closest ? t.closest('[data-ftip]') : null; }

    document.addEventListener('mouseover', function (e) { var p = pill(e.target); if (p) { show(p); } });
    document.addEventListener('mouseout', function (e) {
        var p = pill(e.target);
        if (p && !p.contains(e.relatedTarget) && document.activeElement !== p) { hideT = setTimeout(hide, 80); }
    });
    document.addEventListener('focusin', function (e) { var p = pill(e.target); if (p) { show(p); } });
    document.addEventListener('focusout', function (e) { if (pill(e.target)) { hide(); } });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { hide(); } });
    document.addEventListener('pointerdown', function (e) {
        if (e.pointerType !== 'touch') { return; }
        var p = pill(e.target);
        if (p && cur !== p) { show(p); } else { hide(); }
    }, true);
    window.addEventListener('scroll', function () { if (cur) { place(cur); } }, { passive: true });
    window.addEventListener('resize', hide);
})();
