/* Home "Quota media + VALUE": accessible details popover. The trigger (.rb-q) sits inside the match link, so a tap/click opens the details
   and never follows the link; Enter/Space work from the keyboard; Escape, an outside tap or a scroll closes it. The content is server-rendered
   inside the trigger (.rb-tip__src), so nothing here computes or invents a number. A trigger marked data-rb-tip-hover (the "Cosa significa
   VALUE" help) also opens on mouse hover on devices with a fine pointer; a click then pins it open. */
(function () {
    'use strict';
    var tip = null, current = null, byHover = false;
    var canHover = window.matchMedia ? window.matchMedia('(hover: hover) and (pointer: fine)') : { matches: false };

    function ensure() {
        if (tip) { return tip; }
        tip = document.createElement('div');
        tip.className = 'rb-tip';
        tip.id = 'rb-tip';
        tip.setAttribute('role', 'tooltip');
        tip.hidden = true;
        document.body.appendChild(tip);
        tip.addEventListener('mouseleave', function (e) { if (byHover && !(current && current.contains(e.relatedTarget))) { close(); } });
        return tip;
    }
    function close() {
        if (current) { current.setAttribute('aria-expanded', 'false'); current.removeAttribute('aria-describedby'); }
        current = null;
        byHover = false;
        if (tip) { tip.hidden = true; }
    }
    function open(trigger, hover) {
        var src = trigger.querySelector('.rb-tip__src');
        if (!src) { return; }
        var t = ensure();
        close();
        t.innerHTML = src.innerHTML;
        t.classList.toggle('rb-tip--help', trigger.classList.contains('rb-vh'));
        t.hidden = false;
        var r = trigger.getBoundingClientRect(), w = t.offsetWidth, h = t.offsetHeight, m = 8;
        var left = Math.max(m, Math.min(r.left + r.width / 2 - w / 2, window.innerWidth - w - m));
        var top = r.top - h - 6 >= m ? r.top - h - 6 : Math.min(r.bottom + 6, window.innerHeight - h - m);
        t.style.left = left + 'px';
        t.style.top = Math.max(m, top) + 'px';
        trigger.setAttribute('aria-expanded', 'true');
        trigger.setAttribute('aria-describedby', 'rb-tip');
        current = trigger;
        byHover = !!hover;
    }
    function triggerOf(e) { return e.target.closest ? e.target.closest('[data-rb-tip]') : null; }

    document.addEventListener('click', function (e) {
        var tr = triggerOf(e);
        if (tr) {
            e.preventDefault(); e.stopPropagation();   // the row is a link: opening the details must not navigate
            if (current === tr && byHover) { byHover = false; return; }   // hovered open: the click pins it
            if (current === tr) { close(); } else { open(tr); }
            return;
        }
        if (current && !(tip && tip.contains(e.target))) { close(); }
    }, true);
    document.addEventListener('mouseover', function (e) {
        if (!canHover.matches) { return; }
        var tr = e.target.closest ? e.target.closest('[data-rb-tip-hover]') : null;
        if (tr && current !== tr) { open(tr, true); }
    });
    document.addEventListener('mouseout', function (e) {
        if (!byHover || !current || !current.contains(e.target)) { return; }
        var to = e.relatedTarget;
        if (to && (current.contains(to) || (tip && tip.contains(to)))) { return; }
        close();
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') { close(); return; }
        var tr = triggerOf(e);
        if (tr && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); if (current === tr) { close(); } else { open(tr); } }
    });
    window.addEventListener('scroll', close, { passive: true });
    window.addEventListener('resize', close);
})();
