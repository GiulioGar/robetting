/* ROBETTING shared header: "Competizioni" mega menu (click, outside click, Escape, arrow-key navigation) and the mobile hamburger.
   Progressive enhancement: without JS the menu stays closed (hidden attribute) and the links of the other entries keep working.
   Single source of truth for the menu: panel.hidden. aria-expanded is always derived from it (setMenu), so the arrow and the panel cannot disagree. */
(function () {
    'use strict';

    var header = document.querySelector('.rb-hd');
    if (!header) { return; }

    var btn = document.getElementById('rb-mm-button');
    var panel = document.getElementById('rb-mm');
    var toggle = document.getElementById('rb-hd-toggle');
    var desktop = window.matchMedia('(min-width: 992px)');

    /* ---- mega menu ---- */
    function menuLinks() { return panel ? Array.prototype.slice.call(panel.querySelectorAll('a[href]')) : []; }
    function isOpen() { return !!panel && !panel.hidden; }

    function setMenu(open) {
        if (!panel) { return; }
        panel.hidden = !open;
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    function openMenu(focusFirst) {
        setMenu(true);
        if (!desktop.matches) {
            /* mobile accordion: if the expanded list does not fit in the scrollable menu, scroll just enough to show it
               (never past the "Competizioni" row itself) */
            var nav = document.getElementById('rb-hd-nav');
            if (nav) {
                var nb = nav.getBoundingClientRect();
                var over = panel.getBoundingClientRect().bottom - nb.bottom;
                if (over > 0) { nav.scrollTop += Math.min(over, btn.getBoundingClientRect().top - nb.top); }
            }
        }
        if (focusFirst) { focusAt(0); }
    }
    function closeMenu(returnFocus) {
        if (!isOpen()) { return; }
        setMenu(false);
        if (returnFocus) { btn.focus(); }
    }
    function focusAt(i) {
        var links = menuLinks();
        if (!links.length) { return; }
        links[(i + links.length) % links.length].focus();
    }

    if (btn && panel) {
        setMenu(false); /* start from a consistent state */
        btn.addEventListener('click', function () { isOpen() ? closeMenu(false) : openMenu(false); });
        btn.addEventListener('keydown', function (e) {
            if (e.key === 'ArrowDown') { e.preventDefault(); openMenu(true); }
        });
        panel.addEventListener('keydown', function (e) {
            var links = menuLinks();
            var i = links.indexOf(document.activeElement);
            if (e.key === 'ArrowDown') { e.preventDefault(); focusAt(i + 1); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); i <= 0 ? btn.focus() : focusAt(i - 1); }
            else if (e.key === 'Home') { e.preventDefault(); focusAt(0); }
            else if (e.key === 'End') { e.preventDefault(); focusAt(links.length - 1); }
        });
        /* desktop only: keyboard focus leaving the menu closes it (on touch devices focus moves are not a reliable "leave" signal) */
        btn.parentNode.addEventListener('focusout', function (e) {
            if (desktop.matches && isOpen() && e.relatedTarget && !btn.parentNode.contains(e.relatedTarget)) { closeMenu(false); }
        });
        document.addEventListener('click', function (e) {
            if (desktop.matches && isOpen() && !btn.parentNode.contains(e.target)) { closeMenu(false); }
        });
    }

    /* ---- mobile hamburger ---- */
    function setNav(open) {
        header.classList.toggle('is-open', open);
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        toggle.setAttribute('aria-label', open ? 'Chiudi il menu' : 'Apri il menu');
        if (!open) { closeMenu(false); }
    }
    if (toggle) {
        toggle.addEventListener('click', function () { setNav(!header.classList.contains('is-open')); });
        document.addEventListener('click', function (e) {
            if (!desktop.matches && header.classList.contains('is-open') && !header.contains(e.target)) { setNav(false); }
        });
    }

    /* crossing the breakpoint (resize / rotation / devtools) resets both menus: no state carried over from the other layout */
    var onViewport = function () {
        if (toggle) { setNav(false); } else { closeMenu(false); }
    };
    if (desktop.addEventListener) { desktop.addEventListener('change', onViewport); } else if (desktop.addListener) { desktop.addListener(onViewport); }

    /* ---- Escape closes whatever is open (menu first, then the mobile nav) ---- */
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') { return; }
        if (isOpen()) {
            var inside = btn.parentNode.contains(document.activeElement);
            closeMenu(inside);
            e.stopPropagation();
        } else if (toggle && header.classList.contains('is-open')) {
            setNav(false);
            toggle.focus();
        }
    });
})();
