/* ROBETTING home: weekly calendar. Progressive enhancement of the server-rendered strip:
   - the arrows move the 7-day window locally (no reload, the selected date and the URL do not change);
   - "Oggi" resets the initial window locally when today is already selected, otherwise it navigates (?date is dropped = today);
   - the date picker submits on change (a "Vai" button is shown only without JS).
   Day cells are plain links to ?date=YYYY-MM-DD, so the date stays in the URL and the browser history works as before.
   Dates are computed on Y-m-d strings in UTC (no browser timezone, no DST); "today" comes from the server (Europe/Rome). */
(function () {
    'use strict';

    var cal = document.querySelector('[data-rb-cal]');
    if (!cal) { return; }

    var list = cal.querySelector('[data-rb-cal-days]');
    var prev = cal.querySelector('[data-rb-cal-prev]');
    var next = cal.querySelector('[data-rb-cal-next]');
    var todayBtn = cal.querySelector('[data-rb-cal-today]');
    var form = cal.querySelector('[data-rb-cal-form]');
    var input = form ? form.querySelector('input[type="date"]') : null;
    var status = cal.querySelector('[data-rb-cal-status]');

    var baseUrl = cal.getAttribute('data-url');
    var today = cal.getAttribute('data-today');
    var selected = cal.getAttribute('data-selected');
    var initStart = cal.getAttribute('data-init-start');
    var start = cal.getAttribute('data-start');

    var DAY = 86400000;
    var WD = ['Dom', 'Lun', 'Mar', 'Mer', 'Gio', 'Ven', 'Sab'];
    var WD_FULL = ['Domenica', 'Lunedì', 'Martedì', 'Mercoledì', 'Giovedì', 'Venerdì', 'Sabato'];
    var MO = ['gen', 'feb', 'mar', 'apr', 'mag', 'giu', 'lug', 'ago', 'set', 'ott', 'nov', 'dic'];
    var MO_FULL = ['gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];

    function pad(n) { return (n < 10 ? '0' : '') + n; }
    function toMs(ymd) { var p = ymd.split('-'); return Date.UTC(+p[0], +p[1] - 1, +p[2]); }
    function toYmd(ms) { var d = new Date(ms); return d.getUTCFullYear() + '-' + pad(d.getUTCMonth() + 1) + '-' + pad(d.getUTCDate()); }
    function addDays(ymd, n) { return toYmd(toMs(ymd) + n * DAY); }
    function url(ymd) { return baseUrl + (baseUrl.indexOf('?') === -1 ? '?' : '&') + 'date=' + ymd; }

    function dayLink(ymd) {
        var d = new Date(toMs(ymd));
        var isSel = ymd === selected, isTod = ymd === today;
        var full = WD_FULL[d.getUTCDay()] + ' ' + d.getUTCDate() + ' ' + MO_FULL[d.getUTCMonth()] + ' ' + d.getUTCFullYear();

        var a = document.createElement('a');
        a.className = 'rb-cal__day' + (isSel ? ' is-selected' : '') + (isTod ? ' is-today' : '');
        a.href = url(ymd);
        a.setAttribute('aria-label', full + (isTod ? ', oggi' : '') + (isSel ? ', giorno selezionato' : ''));
        if (isSel) { a.setAttribute('aria-current', 'date'); }
        [['rb-cal__dow', isTod ? 'Oggi' : WD[d.getUTCDay()]], ['rb-cal__num', String(d.getUTCDate())], ['rb-cal__mon', MO[d.getUTCMonth()]]].forEach(function (p) {
            var s = document.createElement('span'); s.className = p[0]; s.textContent = p[1]; a.appendChild(s);
        });
        var li = document.createElement('li');
        li.appendChild(a);
        return li;
    }

    function render() {
        while (list.firstChild) { list.removeChild(list.firstChild); }
        for (var i = 0; i < 7; i++) { list.appendChild(dayLink(addDays(start, i))); }
        cal.setAttribute('data-start', start);
        var a = new Date(toMs(start)), b = new Date(toMs(addDays(start, 6)));
        if (status) {
            status.textContent = 'Giorni dal ' + a.getUTCDate() + ' ' + MO_FULL[a.getUTCMonth()] + ' ' + a.getUTCFullYear() +
                ' al ' + b.getUTCDate() + ' ' + MO_FULL[b.getUTCMonth()] + ' ' + b.getUTCFullYear();
        }
    }

    function shift(dir) { start = addDays(start, dir * 7); render(); }

    if (prev) { prev.addEventListener('click', function (e) { e.preventDefault(); shift(-1); }); }
    if (next) { next.addEventListener('click', function (e) { e.preventDefault(); shift(1); }); }
    if (todayBtn) {
        todayBtn.addEventListener('click', function (e) {
            if (selected === today) { e.preventDefault(); start = initStart; render(); }
        });
    }
    if (input && form) {
        input.addEventListener('change', function () { if (input.value) { form.submit(); } });
    }
})();
