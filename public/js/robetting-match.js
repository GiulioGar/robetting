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
    root.querySelectorAll('.rb-pane > .rb-sec, .rb-split, .rb-h2h, .rb-pt, .rb-bars, .rb-ins, .rb-mq').forEach(function (el) { io.observe(el); });
})();
