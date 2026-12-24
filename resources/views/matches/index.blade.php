@extends('layouts.app')

@section('title', 'Partite · ' . $date->format('d/m/Y') . ' · Robetting')
@section('main_class', 'rb-container')

@section('content')

@php
    $pct = fn(?float $p) => $p === null ? '–' : number_format($p, 0) . '%';
    $crest = function (string $name) {
        $words = preg_split('/[\s\-\.\']+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY);
        $skip = ['fc', 'ac', 'as', 'ss', 'us', 'cf', 'sc', 'rc', 'afc', 'de', 'di', 'la', 'le', 'del', '1.'];
        $kept = array_values(array_filter($words, fn ($w) => ! in_array(mb_strtolower($w), $skip, true)));
        $words = $kept ?: $words;
        $ini = count($words) > 1 ? mb_substr($words[0], 0, 1) . mb_substr($words[1], 0, 1) : mb_substr($words[0] ?? '?', 0, 3);
        return mb_strtoupper($ini);
    };
    // Logo from the API-Football media CDN using ids already stored locally; initials stay underneath when an id is missing or the image fails.
    $logo = function (string $kind, ?string $externalId, string $name) use ($crest) {
        $img = $externalId !== null
            ? '<img src="https://media.api-sports.io/football/' . $kind . '/' . e($externalId) . '.png" alt="" loading="lazy" referrerpolicy="no-referrer" onload="this.parentNode.classList.add(\'ok\')" onerror="this.remove()">'
            : '';
        return new \Illuminate\Support\HtmlString('<span class="rb-lg" aria-hidden="true">' . e($crest($name)) . $img . '</span>');
    };
    $dateIt = $date->copy()->locale('it');
    $statusLabel = fn (string $s) => match ($s) {
        'finished'  => 'Terminata',
        'live'      => 'Live',
        'scheduled' => 'Programmata',
        'postponed' => 'Rinviata',
        'suspended' => 'Sospesa',
        'cancelled' => 'Annullata',
        'abandoned' => 'Abbandonata',
        'interrupted' => 'Interrotta',
        'tbd'       => 'Da definire',
        default     => $s,
    };
    $liveLabel = fn ($live) => match ($live) { '1H' => '1° tempo', 'HT' => 'Intervallo', '2H' => '2° tempo', 'ET' => 'Supplementari', 'P' => 'Rigori', default => null };
    $totalMatches = $matchesByCompetition->sum(fn ($g) => $g->count());
    // Weekly calendar: 7 days = two before, today, four after. A date outside that window (direct URL / date picker) gets the same
    // shape around itself (two before, four after), so the selected day is always inside the window.
    $selectedYmd = $date->format('Y-m-d');
    // Market selection survives calendar navigation: non-default market / threshold are appended to every home link.
    $mkParams = array_filter([
        'mercato' => $market['key'] !== 'goal' ? $market['key'] : null,
        'soglia'  => $market['btts'] ? \App\Http\Controllers\MatchController::BTTS_OPTION : ($market['line'] !== $market['default_line'] ? number_format($market['line'], 1, '.', '') : null),
    ]);
    $mkBttsUrl = route('home', array_filter(['date' => $selectedYmd, 'soglia' => \App\Http\Controllers\MatchController::BTTS_OPTION]));
    $mkUrl = function (string $key, float $line, float $default) use ($selectedYmd) {
        return route('home', array_filter(['date' => $selectedYmd, 'mercato' => $key !== 'goal' ? $key : null, 'soglia' => $line !== $default ? number_format($line, 1, '.', '') : null]));
    };
    $todayStart  = \Carbon\Carbon::createFromFormat('!Y-m-d', $todayDate, $date->getTimezone());
    $initStart   = $todayStart->copy()->subDays(2);
    $calStart    = ($selectedYmd >= $initStart->format('Y-m-d') && $selectedYmd <= $todayStart->copy()->addDays(4)->format('Y-m-d')) ? $initStart : $date->copy()->startOfDay()->subDays(2);
    $calDays     = collect(range(0, 6))->map(fn ($i) => $calStart->copy()->addDays($i)->locale('it'));
@endphp

<style>
    .rb-home { --rb-green: #14392b; --rb-green-2: #1f8f5f; --rb-line: #dfe8e3; --rb-soft: #f1f6f3; }
    .rb-home__grid { display: grid; grid-template-columns: minmax(0, 1fr); gap: 24px; align-items: start; }
    @media (min-width: 992px) { .rb-home__grid { grid-template-columns: minmax(0, 7fr) minmax(0, 3fr); } }
    .rb-home__title { margin: 0 0 1rem; }
    .rb-home__title h1 { font-size: 1.4rem; font-weight: 700; line-height: 1.2; margin: 0; color: var(--rbp-text); }
    .rb-home__sub { color: var(--rbp-muted); font-size: .82rem; margin-top: .25rem; }
    .rb-group { container-type: inline-size; background: #fff; border: 1px solid var(--rb-line); border-radius: .75rem; margin-bottom: 1rem; box-shadow: 0 1px 2px rgba(20,57,43,.05); overflow: hidden; }
    .rb-group__head { display: flex; align-items: center; gap: .6rem; padding: .45rem 1rem; background: #fff; border-bottom: 1px solid var(--rb-line); }
    .rb-group__head::before { content: ""; flex: 0 0 auto; width: 4px; height: 18px; border-radius: 2px; background: #16804A; margin-right: -.1rem; }
    .rb-group__head a { color: var(--rb-green); font-weight: 600; font-size: .92rem; line-height: 1.2; text-decoration: none; }
    .rb-group__head a:hover { text-decoration: underline; }
    .rb-group__count { margin-left: auto; font-size: .75rem; color: #7b8c84; white-space: nowrap; }
    .rb-lg { position: relative; display: inline-flex; align-items: center; justify-content: center; flex: 0 0 auto; width: 1.9rem; height: 1.9rem; border-radius: 50%; background: var(--rb-soft); border: 1px solid var(--rb-line); font-size: .62rem; font-weight: 700; color: var(--rb-green); overflow: hidden; }
    .rb-lg img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: contain; padding: 3px; opacity: 0; }
    .rb-lg.ok { color: transparent; background: #fff; } .rb-lg.ok img { opacity: 1; }
    .rb-group__head .rb-lg { width: 1.45rem; height: 1.45rem; }
    /* Match card (phase 4.4, Concept E): when | teams | [score] | 1X2 | GOAL panel | chevron. Column widths are variables so the shared header (.rb-cols) aligns exactly. */
    .rb-row, .rb-cols { --rb-pad: 1rem; --rb-gap: 1rem; --rb-x12: 14.5rem; --rb-goal: 8.5rem; --rb-mgap: 1rem; --rb-teams: 16rem; }
    .rb-row { display: grid; grid-template-columns: 4rem minmax(0, 1fr) auto 1rem; align-items: center; gap: .4rem var(--rb-gap); min-height: 3.4rem; padding: .45rem var(--rb-pad); border-top: 1px solid var(--rb-line); color: inherit; text-decoration: none; background: #fff; transition: background-color .12s ease, box-shadow .12s ease; }
    .rb-row:first-of-type { border-top: 0; }
    .rb-cols + .rb-row { border-top: 1px solid var(--rb-line); }
    .rb-row:hover { background: #f3f8f5; box-shadow: inset 3px 0 0 rgba(22,128,74,.35); }
    .rb-row:focus-visible { outline: 2px solid var(--rbp-green-stat); outline-offset: -2px; background: #f3f8f5; }
    .rb-cols { display: flex; justify-content: flex-end; gap: var(--rb-mgap); padding: .55rem calc(var(--rb-pad) + 1rem + var(--rb-gap)) .5rem var(--rb-pad); background: #fff; font-size: .6rem; font-weight: 600; letter-spacing: .07em; text-transform: uppercase; color: #7b8c84; }
    .rb-cols span { text-align: center; white-space: nowrap; }
    .rb-cols { align-items: flex-start; }
    .rb-cols__x12, .rb-cols__market { display: flex; flex-direction: column; align-items: center; gap: .25rem; }
    .rb-cols__flags { display: flex; flex-wrap: wrap; justify-content: center; gap: .25rem; letter-spacing: 0; text-transform: none; }
    .rb-flag--common { display: none; }
    .rb-mkt__tag--limited { background: #fdecc8; border-color: #f0d28a; color: #7a5200; }
    .rb-cols__x12 { width: var(--rb-x12); } .rb-cols__market { width: var(--rb-goal); }
    .rb-row__time { font-weight: 500; color: #5b6f66; font-size: .8rem; font-variant-numeric: tabular-nums; }
    .rb-pill { display: inline-flex; align-items: center; gap: .3rem; margin-top: .2rem; padding: 0 .5rem; border-radius: 999px; font-size: .68rem; font-weight: 600; background: #e3ebe7; color: #2c4a3d; white-space: nowrap; }
    .rb-pill--live { background: #fdeceb; color: #b3261e; } .rb-pill--live::before { content: ""; width: .45rem; height: .45rem; border-radius: 50%; background: #d93025; flex: 0 0 auto; }
    .rb-pill--finished { background: #eef2f0; color: #4b6258; } .rb-pill--warn { background: #fdecc8; color: #7a5200; }
    /* teams and score share ONE grid: each crest is centred on its own name, and a score follows its team row even when a name wraps */
    .rb-row__match { display: grid; grid-template-columns: minmax(0, 1fr) auto; column-gap: 1rem; row-gap: .5rem; align-items: center; min-width: 0; }
    .rb-row__team { grid-column: 1; display: flex; align-items: center; gap: .65rem; min-width: 0; min-height: 1.5rem; font-size: .875rem; font-weight: 500; color: var(--rbp-text); }
    .rb-row__team .rb-lg { flex: 0 0 auto; }
    .rb-row__team span.n { min-width: 0; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; line-height: 1.2; }   /* a team name never wraps: one line, ellipsis when it cannot fit (full name in title) */
    .rb-row .rb-lg { width: 1.4rem; height: 1.4rem; }
    .rb-row__sc { grid-column: 2; min-width: 1.6rem; text-align: center; font-weight: 700; font-size: .95rem; font-variant-numeric: tabular-nums; }
    .rb-row__sc.is-live { color: #b3261e; }
    /* finished: central result block */
    .rb-result { grid-column: 2; grid-row: 1 / span 2; align-self: stretch; display: flex; align-items: center; justify-content: center; gap: .35rem; min-width: 3rem; padding: .1rem .5rem; border-radius: .7rem; color: #1f2d27; font-size: 1rem; font-weight: 600; line-height: 1; font-variant-numeric: tabular-nums; letter-spacing: -.01em; }
    .rb-result { flex-direction: column; gap: .15rem; }
    .rb-result__main { display: flex; align-items: center; justify-content: center; gap: .35rem; }
    .rb-result__ht { font-size: .7rem; font-weight: 500; line-height: 1; letter-spacing: 0; color: #8a9a92; white-space: nowrap; font-variant-numeric: tabular-nums; }
    .rb-result__sep { color: #8a9a92; font-weight: 500; }
    .rb-result--na { color: #8a9a92; }
    .rb-row__vs { color: #8a9a92; font-weight: 500; font-size: .85rem; }
    .rb-row__chev { color: #9aaba3; justify-self: end; transition: color .12s ease, transform .12s ease; }
    .rb-row:hover .rb-row__chev { color: var(--rbp-green-stat); transform: translateX(2px); }
    .rb-row__markets { display: flex; gap: var(--rb-mgap); align-items: stretch; justify-content: flex-end; }
    /* 1X2: three independent columns, one 5px bar each; green marks the highest probability (not a recommendation), the boxed cell is the actual outcome */
    .rb-mkt { position: relative; display: flex; flex-direction: column; gap: .35rem; min-width: 0; }
    .rb-mkt--x12 { width: var(--rb-x12); }
    /* desktop/tablet: the column titles live in .rb-cols; per-match head keeps only the tags (Pre-match / Sperimentale), floated above the cells */
    .rb-mkt__head { position: absolute; top: -.9rem; left: 0; display: flex; align-items: center; gap: .3rem; }
    .rb-mkt__name, .rb-panel__label, .rb-panel__head { display: none; }
    .rb-mkt__name { font-size: .66rem; font-weight: 600; letter-spacing: .07em; text-transform: uppercase; color: #7b8c84; }
    .rb-mkt__tag { padding: 0 .35rem; border-radius: .25rem; background: var(--rb-soft); border: 1px solid var(--rb-line); font-size: .62rem; font-weight: 600; color: #35574a; white-space: nowrap; }
    .rb-mkt__tag--exp { background: #fff7e0; border-color: #f0dca0; color: #7a5200; }
    .rb-mkt__cells { display: grid; grid-auto-flow: column; grid-auto-columns: minmax(0, 1fr); gap: 1rem; }
    .rb-cell { display: flex; flex-direction: column; align-items: stretch; gap: .15rem; padding: .2rem .3rem .3rem; border-radius: .4rem; border: 1px solid transparent; line-height: 1.1; text-align: center; }
    .rb-cell__l { font-size: .64rem; font-weight: 600; color: #7b8c84; }
    .rb-cell__v { font-size: 1.05rem; font-weight: 600; color: #3b4f47; font-variant-numeric: tabular-nums; letter-spacing: -.01em; }
    .rb-cell__bar { display: block; height: 5px; border-radius: 3px; background: #e6ece9; overflow: hidden; }
    .rb-cell__bar i { display: block; height: 100%; background: #d3dbd7; border-radius: 3px; }
    .rb-cell--top .rb-cell__v { color: #1f2d27; font-weight: 700; } .rb-cell--top .rb-cell__bar i { background: #6b7d75; }
    .rb-cell--actual { border-color: #16804A; background: #f3faf6; }
    /* Market panel (GOAL today; same structure - label, two/three options, proportional bar - for the future statistical markets) */
    .rb-panel { position: relative; display: flex; flex-direction: column; justify-content: center; gap: .4rem; width: var(--rb-goal); padding: .2rem 0 .2rem var(--rb-mgap); border-left: 1px solid var(--rb-line); background: transparent; min-width: 0; }
    .rb-panel__head { align-items: center; flex-wrap: wrap; gap: .2rem .4rem; }
    .rb-panel__label { font-size: .66rem; font-weight: 700; letter-spacing: .07em; text-transform: uppercase; color: #2f5a49; }
    .rb-panel .rb-mkt__tag { background: #fff; }
    .rb-panel__duo { display: grid; grid-template-columns: 1fr 1fr; gap: .35rem; }
    .rb-opt { display: flex; flex-direction: column; align-items: center; gap: .15rem; padding: .15rem .2rem .2rem; border-radius: .4rem; border: 1px solid transparent; line-height: 1.1; }
    .rb-opt__l { font-size: .64rem; font-weight: 600; color: #5b6f66; }
    .rb-opt__v { font-size: 1.05rem; font-weight: 600; color: #3b4f47; font-variant-numeric: tabular-nums; letter-spacing: -.01em; }
    .rb-opt--top .rb-opt__v { color: #1f2d27; font-weight: 700; }
    .rb-opt--actual { border-color: #16804A; background: #fff; }
    .rb-panel__bar { display: flex; gap: 2px; height: 5px; }
    .rb-panel__bar i { display: block; height: 100%; min-width: 3px; border-radius: 3px; background: #d3dbd7; } .rb-panel__bar i.is-top { background: #6b7d75; }
    .rb-panel__flags { position: absolute; top: -.9rem; right: 0; display: flex; gap: .25rem; white-space: nowrap; }
    .rb-panel--na .rb-panel__head { display: flex; }
    .rb-mkt--na { justify-content: center; }
    /* Experimental "Quota media + VALUE" (flag value-comparison.enabled). Every column (1X2 cell / Over-Under option) has the SAME structure and metrics:
       label, %, bar, mean odd, reserved VALUE slot. The meaning of the odd is stated once in the shared header (desktop) or once per card (phones). */
    .rb-row.rb-row--cmp { min-height: 0; padding-top: .4rem; padding-bottom: .45rem; }
    .rb-has-cmp .rb-mkt--x12, .rb-has-cmp .rb-panel { justify-content: flex-start; }
    .rb-has-cmp .rb-mkt--x12 { gap: 0; }
    .rb-has-cmp .rb-mkt__cells { grid-auto-columns: minmax(0, 1fr); }
    .rb-has-cmp .rb-cell, .rb-has-cmp .rb-opt { gap: .1rem; padding: .15rem .3rem .2rem; line-height: 1.1; }
    .rb-has-cmp .rb-cell__v, .rb-has-cmp .rb-opt__v { line-height: 1.05; }
    .rb-has-cmp .rb-opt__l { color: #7b8c84; }
    .rb-has-cmp .rb-panel--cmp { padding: 0 0 0 var(--rb-mgap); gap: 0; background: transparent; }
    .rb-panel--cmp .rb-panel__bar { display: none; }
    .rb-panel--cmp .rb-panel__duo { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .2rem; }
    .rb-panel--cmp .rb-opt { align-items: stretch; border-color: transparent; } .rb-panel--cmp .rb-opt > span { text-align: center; }
    .rb-opt--top .rb-cell__bar i { background: #6b7d75; }
    .rb-cell--value, .rb-opt--value { background: transparent; border-color: transparent; }   /* discreet: no tinted cell, only the small VALUE mark (same for 1X2 and Over/Under) */
    .rb-q { display: flex; flex-direction: column; align-items: center; align-self: stretch; gap: .05rem; border-radius: .3rem; cursor: pointer; min-width: 0; }
    .rb-q:focus-visible { outline: 2px solid #16804A; outline-offset: 1px; }
    .rb-q__odd { font-size: .76rem; font-weight: 700; line-height: 1.1; color: #2c3f37; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .rb-q__slot { display: flex; align-items: center; justify-content: center; width: 100%; height: 14px; }
    .rb-value { display: inline-flex; align-items: center; justify-content: center; gap: 3px; height: 14px; padding: 0; background: none; color: #4f7a64; font-size: 9.5px; font-weight: 500; letter-spacing: .02em; line-height: 14px; max-width: 100%; white-space: nowrap; }
    .rb-value img { display: block; flex: none; width: 12px; height: 12px; opacity: .8; }
    .rb-cmp-note { display: none; }
    .rb-cols__label small { font-size: inherit; font-weight: 500; letter-spacing: .04em; opacity: .85; }
    .rb-tip { position: fixed; z-index: 1100; width: min(19rem, calc(100vw - 1rem)); padding: .6rem .75rem; border-radius: .6rem; background: #14392b; color: #eaf3ee; font-size: .78rem; line-height: 1.35; box-shadow: 0 8px 24px rgba(10,30,22,.28); }
    .rb-tip[hidden] { display: none; }
    .rb-tip strong { display: block; margin-bottom: .3rem; font-size: .82rem; }
    .rb-tip dl { display: grid; grid-template-columns: 1fr auto; gap: .15rem .75rem; margin: 0 0 .45rem; }
    .rb-tip dt { font-weight: 400; color: #b9d3c6; } .rb-tip dd { margin: 0; font-weight: 700; text-align: right; font-variant-numeric: tabular-nums; }
    .rb-tip p { margin: 0; font-size: .7rem; color: #b9d3c6; }
    /* "Cosa significa VALUE" help: small round trigger next to "quota media" (desktop header) or in the competition head (phones) */
    .rb-vh { display: inline-flex; align-items: center; gap: .25rem; margin-left: .3rem; vertical-align: -1px; color: #7b8c84; cursor: help; border-radius: 999px; letter-spacing: 0; text-transform: none; transition: color .12s ease; }
    .rb-vh:hover, .rb-vh[aria-expanded="true"] { color: #16804A; }
    .rb-vh:focus-visible { outline: 2px solid #16804A; outline-offset: 2px; }
    .rb-vh--phone { display: none; flex: none; white-space: nowrap; margin-left: .25rem; padding: .12rem .45rem; border: 1px solid #d5e3dc; font-size: .68rem; font-weight: 600; cursor: pointer; }
    @container (max-width: 46rem) { .rb-vh--phone { display: inline-flex; } }
    .rb-tip--help { width: min(21rem, calc(100vw - 1rem)); padding: .75rem .85rem .8rem; display: grid; gap: .55rem; }
    .rb-tip--help .rb-vh__title { display: flex; align-items: center; gap: .4rem; color: #fff; font-size: .86rem; font-weight: 700; }
    .rb-tip--help .rb-vh__text { color: #d6e7de; font-size: .76rem; line-height: 1.45; }
    .rb-tip--help .rb-vh__text b { color: #fff; }
    .rb-tip--help .rb-vh__ex { display: grid; gap: .3rem; padding: .45rem .55rem; border-radius: .45rem; background: rgba(255,255,255,.07); }
    .rb-tip--help .rb-vh__ex-lbl { font-size: .6rem; font-weight: 600; letter-spacing: .07em; text-transform: uppercase; color: #8fb3a2; }
    .rb-tip--help .rb-vh__ex-row { display: flex; align-items: center; justify-content: space-between; gap: .35rem; }
    .rb-tip--help .rb-vh__ex-row > span { display: grid; text-align: center; }
    .rb-tip--help .rb-vh__ex-row small { font-size: .6rem; color: #8fb3a2; white-space: nowrap; }
    .rb-tip--help .rb-vh__ex-row b { color: #fff; font-size: .86rem; font-variant-numeric: tabular-nums; }
    .rb-tip--help .rb-vh__ex-row i { font-style: normal; color: #8fb3a2; font-size: .7rem; }
    .rb-tip--help .rb-vh__ex-row .is-value b { color: #7fe0a8; }
    .rb-tip--help .rb-vh__warn { padding-left: .55rem; border-left: 3px solid #f2c200; color: #d6e7de; font-size: .72rem; line-height: 1.4; }
    .rb-tip--help .rb-vh__warn b { color: #fff; }
    .rb-mk { display: grid; gap: .45rem; margin: 0 0 1rem; padding: .55rem .85rem .6rem; background: #fff; border: 1px solid #cfdcd5; border-radius: .75rem; box-shadow: 0 1px 3px rgba(20,57,43,.08); }
    .rb-mk__row { display: flex; flex-wrap: wrap; align-items: center; gap: .45rem .9rem; min-width: 0; }
    .rb-mk__title { margin: 0; font-size: .88rem; font-weight: 700; line-height: 1.2; color: var(--rb-green); }
    .rb-mk__lbl { font-size: .7rem; font-weight: 600; letter-spacing: .07em; text-transform: uppercase; color: #6b7d75; }
    .rb-mk__seg, .rb-mk__chips { display: flex; gap: .4rem; min-width: 0; }
    .rb-mk__seg { flex-wrap: wrap; }
    .rb-mk__chips { flex-wrap: nowrap; }
    .rb-mk__btn, .rb-mk__chip { display: inline-block; border: 1px solid #cfdcd5; background: #fff; color: #2c4a3d; font-weight: 600; line-height: 1.2; text-decoration: none; transition: background-color .12s ease, border-color .12s ease, color .12s ease; }
    .rb-mk__btn { padding: .26rem .7rem; border-radius: .5rem; font-size: .8rem; }
    .rb-mk__chip { min-width: 2.2rem; padding: .18rem .4rem; border-radius: .45rem; font-size: .74rem; text-align: center; font-variant-numeric: tabular-nums; }
    .rb-mk__chip--gg { margin-left: .35rem; }   /* not a threshold: a small gap separates it from the Over/Under lines */
    .rb-mk__btn:hover, .rb-mk__chip:hover { background: #f3f8f5; border-color: #9fbbad; color: #14392b; }
    .rb-mk__btn.is-active, .rb-mk__chip.is-active { background: #14392b; border-color: #14392b; color: #fff; }
    .rb-mk__btn:focus-visible, .rb-mk__chip:focus-visible { outline: 2px solid var(--rbp-green-stat); outline-offset: 2px; }
    /* Sticky just under the (sticky) site header, inside the left column only: opaque, discreet shadow, below the header's z-index. */
    .rb-mk { position: sticky; top: calc(var(--rbp-header-h, 76px) + .5rem); z-index: 20; box-shadow: 0 2px 8px rgba(20,57,43,.14); }
    .rb-panel__nd { font-size: .78rem; color: #7b8c84; text-align: center; }
    .rb-row__na { display: flex; flex-direction: column; align-items: flex-end; font-size: .85rem; color: var(--rb-green); }
    .rb-row__na small { font-size: .7rem; color: #7b8c84; font-weight: 400; }
    .rb-row__markets--final { width: 20rem; }
    /* Finished, GOAL: real outcomes only (Esito, Entrambe segnano, U/O at the selected threshold), grouped right after the result */
    .rb-out { display: flex; gap: 2rem; width: 100%; }
    .rb-out__x12 { flex: none; display: flex; justify-content: center; width: 3rem; }
    .rb-out__goal { flex: none; display: grid; grid-template-columns: 7.5rem 4rem; gap: 1.25rem; min-width: 0; }   /* fixed widths: the divider lines up on every row */
    .rb-out__cell { display: flex; flex-direction: column; align-items: center; gap: .15rem; min-width: 0; line-height: 1.1; text-align: center; }
    .rb-out__cell small { font-size: .58rem; font-weight: 600; letter-spacing: .05em; text-transform: uppercase; color: #7b8c84; white-space: nowrap; }
    .rb-out__cell b { font-size: .9rem; font-weight: 600; color: #1f2d27; }
    /* Finished, statistical families: head-to-head. Dark centre badge (market icon + total); home bar grows to the left, away bar
       to the right, each as long as its share of the total; the leading side's value is bold. Bars grow from the centre on load. */
    .rb-duel { display: flex; align-items: center; gap: .5rem; width: 100%; max-width: 24rem; }
    .rb-duel__n { flex: none; min-width: 1.4rem; font-size: .85rem; font-weight: 500; color: #7b8c84; text-align: center; font-variant-numeric: tabular-nums; }
    .rb-duel__n.is-lead { font-weight: 700; color: #1f2d27; }
    .rb-duel__track { flex: 1 1 0; display: flex; height: 8px; min-width: 2rem; border-radius: 4px; background: #eef2f0; overflow: hidden; }
    .rb-duel__track--home { justify-content: flex-end; }
    .rb-duel__track i { display: block; height: 100%; min-width: 4px; }
    .rb-duel__track .is-home { border-radius: 4px 0 0 4px; background: linear-gradient(to left, #14733f, #4fb882); transform-origin: right center; }
    .rb-duel__track .is-away { border-radius: 0 4px 4px 0; background: linear-gradient(to right, #3f5d72, #8aa9bd); transform-origin: left center; }
    .rb-duel__total { flex: none; display: inline-flex; align-items: center; justify-content: center; gap: .3rem; min-width: 3.2rem; height: 1.6rem; padding: 0 .6rem; border-radius: 999px; background: #14392b; color: #fff; box-shadow: 0 1px 3px rgba(20,57,43,.25), inset 0 0 0 1px rgba(255,255,255,.08); }
    .rb-duel__total svg { flex: none; opacity: .85; }
    .rb-duel__total b { font-size: .9rem; font-weight: 700; line-height: 1; font-variant-numeric: tabular-nums; }
    .rb-duel.is-empty .rb-duel__total { background: #7b8c84; }
    @keyframes rb-duel-grow { from { transform: scaleX(0); } }
    @media (prefers-reduced-motion: no-preference) { .rb-duel__track i { animation: rb-duel-grow .7s cubic-bezier(.2, .7, .2, 1) both; } }
    /* Finished: winner in bold, loser lighter (draws unchanged) */
    .rb-row__team.is-win { font-weight: 700; color: #1f2d27; }
    .rb-row__team.is-loss { color: #7b8c84; }
    /* Finished: goal / red-card timeline (home above the axis, away below; HT tick; dots pop in order) */
    .rb-tl { position: relative; flex: 1 1 9rem; max-width: 17rem; min-width: 7rem; height: 2rem; margin-right: auto; }
    .rb-tl__axis { position: absolute; left: 0; right: 0; top: 50%; height: 2px; margin-top: -1px; border-radius: 1px; background: #dfe6e2; }
    .rb-tl__axis::before, .rb-tl__axis::after { content: ""; position: absolute; top: -3px; width: 2px; height: 8px; border-radius: 1px; background: #c3cdc8; }
    .rb-tl__axis::before { left: 0; } .rb-tl__axis::after { right: 0; }
    .rb-tl__ht { position: absolute; top: 50%; width: 1px; height: 12px; margin: -6px 0 0; background: #b5c1bb; }
    .rb-tl__ht--et { background: #d3dbd7; }
    .rb-tl__mk { position: absolute; width: 9px; height: 9px; margin-left: -4.5px; border-radius: 50%; box-shadow: 0 0 0 2px #fff; }
    .rb-tl__mk--home { top: calc(50% - 13px); } .rb-tl__mk--away { top: calc(50% + 4px); }
    .rb-tl__mk--home.rb-tl__mk--goal { background: radial-gradient(circle at 35% 35%, #5cc08c, #14733f); }
    .rb-tl__mk--away.rb-tl__mk--goal { background: radial-gradient(circle at 35% 35%, #9bb7c9, #3f5d72); }
    .rb-tl__mk--red { width: 6px; height: 9px; margin-left: -3px; border-radius: 1.5px; background: #d93025; }
    @keyframes rb-tl-pop { from { opacity: 0; transform: scale(0); } 70% { transform: scale(1.25); } }
    @media (prefers-reduced-motion: no-preference) { .rb-tl__mk { animation: rb-tl-pop .35s ease-out both; animation-delay: calc(.25s + var(--i, 0) * .09s); } }
    .rb-tl__mk--home.is-lane1 { top: calc(50% - 24px); } .rb-tl__mk--away.is-lane1 { top: calc(50% + 15px); }
    /* no usable events: the same axis with each half's goals as numbered chips (home above, away below); zeros are left empty */
    .rb-tl--halves:has(.rb-tl__tag) .rb-tl__axis { right: 5.2rem; }
    .rb-tl__cnt { position: absolute; display: inline-flex; align-items: center; justify-content: center; min-width: 15px; height: 15px; padding: 0 3px; border-radius: 8px; transform: translateX(-50%); color: #fff; font-size: .62rem; font-weight: 700; line-height: 1; box-shadow: 0 0 0 2px #fff; font-variant-numeric: tabular-nums; }
    .rb-tl__cnt--home { bottom: 5px; background: radial-gradient(circle at 35% 35%, #5cc08c, #14733f); } .rb-tl__cnt--away { top: 5px; background: radial-gradient(circle at 35% 35%, #9bb7c9, #3f5d72); }
    @media (prefers-reduced-motion: no-preference) { .rb-tl__cnt { animation: rb-tl-pop .35s ease-out both; animation-delay: calc(.25s + var(--i, 0) * .15s); } }
    .rb-tl__tag { position: absolute; right: 0; top: 50%; transform: translateY(-50%); padding: .12rem .5rem; border-radius: 999px; background: #14392b; color: #fff; font-size: .6rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; white-space: nowrap; }
    /* Timeline tooltip: dark card above the mark (icon + minute · type in bold, then player · team); edge marks align to the side */
    .rb-tl__mk, .rb-tl__cnt { cursor: default; }
    .rb-tl__mk:hover { box-shadow: 0 0 0 2px #fff, 0 0 0 4px rgba(20,57,43,.18); }
    .rb-tl__tip { position: absolute; left: 50%; bottom: calc(100% + 9px); z-index: 6; display: grid; gap: .15rem; width: max-content; max-width: 14rem; padding: .4rem .6rem .45rem; border-radius: .5rem; background: #14392b; color: #b9d3c6; font-size: .68rem; font-weight: 500; line-height: 1.25; letter-spacing: 0; text-align: left; white-space: nowrap; box-shadow: 0 6px 18px rgba(10,30,22,.28); opacity: 0; transform: translate(-50%, 4px); transition: opacity .14s ease, transform .14s ease; pointer-events: none; }
    .rb-tl__tip b { display: flex; align-items: center; gap: .35rem; color: #fff; font-size: .72rem; font-weight: 700; }
    .rb-tl__tip::after { content: ""; position: absolute; left: 50%; top: 100%; margin-left: -5px; border: 5px solid transparent; border-top-color: #14392b; }
    .rb-tl__ic { flex: none; width: 8px; height: 8px; border-radius: 50%; background: #5cc08c; }
    .rb-tl__mk--away .rb-tl__ic, .rb-tl__cnt--away .rb-tl__ic { background: #9bb7c9; }
    .rb-tl__mk--red .rb-tl__ic { width: 6px; height: 9px; border-radius: 1.5px; background: #ff5a4f; }
    .rb-tl__mk:hover .rb-tl__tip, .rb-tl__cnt:hover .rb-tl__tip { opacity: 1; transform: translate(-50%, 0); }
    .rb-tl__mk.is-start .rb-tl__tip { left: -8px; transform: translate(0, 4px); } .rb-tl__mk.is-start .rb-tl__tip::after { left: 12px; }
    .rb-tl__mk.is-end .rb-tl__tip { left: auto; right: -8px; transform: translate(0, 4px); } .rb-tl__mk.is-end .rb-tl__tip::after { left: auto; right: 7px; }
    .rb-tl__mk.is-start:hover .rb-tl__tip, .rb-tl__mk.is-end:hover .rb-tl__tip { transform: translate(0, 0); }
    .rb-row:has(.rb-tl__mk:hover, .rb-tl__cnt:hover) { position: relative; z-index: 3; }   /* the tooltip may overlap the row above */
    .rb-row__na--final { align-items: flex-end; }
    /* Finished matches: dense rows (~70px), 22px crests, 14px names. .rb-row.rb-row--finished beats the generic/container .rb-row rules. */
    .rb-row.rb-row--finished { min-height: 0; padding: .4rem var(--rb-pad); gap: .25rem var(--rb-gap); }
    .rb-row--finished .rb-row__match { row-gap: .2rem; }
    .rb-row--finished .rb-row__team { gap: .5rem; min-height: 1.4rem; font-size: .875rem; }
    .rb-row--finished .rb-row__team .rb-lg { width: 22px; height: 22px; font-size: .5rem; }
    .rb-home__empty { background: #fff; border: 1px dashed #bcd0c6; border-radius: .75rem; padding: 1.5rem 1.25rem; text-align: center; }
    .rb-side { background: #fff; border: 1px solid var(--rb-line); border-radius: .75rem; padding: .9rem 1rem; margin-bottom: 1rem; box-shadow: 0 1px 2px rgba(20,57,43,.05); }
    .rb-side h2 { font-size: 1rem; font-weight: 600; margin: 0 0 .6rem; color: var(--rb-green); display: flex; align-items: center; gap: .55rem; }
    .rb-side h2 img { width: 2.4rem; height: 2.4rem; object-fit: cover; object-position: 50% 14%; border-radius: 50%; background: #e9f1ed; }
    .rb-side__empty { font-size: .875rem; color: #5b6f66; background: var(--rb-soft); border-radius: .5rem; padding: .75rem .85rem; }
    .rb-side ul { list-style: none; margin: 0; padding: 0; font-size: .875rem; } .rb-side li { padding: .3rem 0; border-bottom: 1px solid var(--rb-line); } .rb-side li:last-child { border-bottom: 0; }
    .rb-side li a { color: var(--rb-green); text-decoration: none; } .rb-side li a:hover { text-decoration: underline; }
    @media (min-width: 992px) { .rb-home aside.rb-home__aside { position: sticky; top: .75rem; align-self: flex-start; } }
    .rb-home__aside .rb-side:first-child { margin-top: 0; }
    /* Odds observatory (Fase 6A.3): ultra compact table in the sidebar; rows scroll inside it (manual only), header/filters/notes stay outside the scroll. */
    /* The sidebar with the box stays sticky only when the viewport is tall enough to show it whole; otherwise it scrolls with the page so nothing is unreachable. */
    @media (min-width: 992px) and (max-height: 799.98px) { .rb-home aside.rb-home__aside--tall { position: static; } }
    .rb-obs { container: obs / inline-size; --obs-bg: #092B24; --obs-card: #12392E; --obs-line: #285044; --obs-text: #eaf5ef; --obs-muted: #9bb9ad; --obs-accent: #5fd0a0; --w3: 2.45rem; --w2: 3.1rem; --og: .15rem;
        background: var(--obs-bg); color: var(--obs-text); border: 1px solid var(--obs-line); border-radius: .75rem; padding: .65rem .6rem .6rem; margin-bottom: .85rem; }
    .rb-obs__head { display: flex; align-items: baseline; justify-content: space-between; gap: .5rem; margin-bottom: .4rem; }
    .rb-obs__head h2 { margin: 0; font-size: .95rem; font-weight: 700; color: #fff; }
    .rb-obs__head p { margin: 0; font-size: .58rem; letter-spacing: .1em; text-transform: uppercase; color: var(--obs-accent); font-weight: 600; white-space: nowrap; }
    .rb-obs__ctl { display: grid; gap: .3rem; margin-bottom: .3rem; }
    .rb-obs__ctl[hidden] { display: none; }
    .rb-obs__select { width: 100%; min-width: 0; font: inherit; font-size: .72rem; font-weight: 600; color: #fff; background: var(--obs-card); color-scheme: dark; border: 1px solid var(--obs-line); border-radius: .5rem; padding: .3rem .45rem; }
    .rb-obs__tabs { display: flex; gap: .25rem; padding: .15rem; background: var(--obs-card); border: 1px solid var(--obs-line); border-radius: .5rem; }
    .rb-obs__tab { flex: 1 1 0; min-width: 0; border: 0; background: transparent; color: var(--obs-muted); font: inherit; font-size: .72rem; font-weight: 600; padding: .26rem .2rem; border-radius: .38rem; cursor: pointer; }
    .rb-obs__tab:hover { color: #fff; }
    .rb-obs__tab.is-on { background: var(--obs-bg); color: #fff; box-shadow: inset 0 0 0 1px var(--obs-line); }
    .rb-obs__tab:focus-visible, .rb-obs__select:focus-visible, .rb-obs__fixture:focus-visible, .rb-obs__list:focus-visible { outline: 2px solid var(--obs-accent); outline-offset: 2px; }
    .rb-obs__scroll { position: relative; }
    .rb-obs__list { max-height: 21.6rem; overflow-y: auto; overscroll-behavior: auto; scrollbar-width: thin; scrollbar-color: var(--obs-line) transparent; scrollbar-gutter: stable; border-radius: .4rem; }
    .rb-obs__scroll:not(.is-end):has([data-obs-more]:not([hidden]))::after { content: ""; position: absolute; left: 0; right: 0; bottom: 1.15rem; height: 1.4rem; pointer-events: none; background: linear-gradient(to bottom, rgba(9,43,36,0), var(--obs-bg)); }
    .rb-obs__cols { position: sticky; top: 0; z-index: 2; display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: end; column-gap: .4rem; padding: .15rem .3rem .2rem; background: var(--obs-bg); border-bottom: 1px solid var(--obs-line); font-size: .56rem; letter-spacing: .08em; text-transform: uppercase; font-weight: 600; color: var(--obs-muted); }
    .rb-obs:not(.is-js) .rb-obs__cols { display: none; }
    .rb-obs__colset { display: none; gap: var(--og); text-align: center; letter-spacing: .02em; }
    .rb-obs__colset i { font-style: normal; min-width: 0; white-space: nowrap; }
    .rb-obs[data-market="1x2"] [data-obs-cols="1x2"] { display: grid; grid-template-columns: repeat(3, var(--w3)); }
    .rb-obs[data-market="ou25"] [data-obs-cols="ou25"] { display: grid; grid-template-columns: repeat(2, var(--w2)); }
    .rb-obs__ev { display: grid; grid-template-columns: minmax(0, 1fr) auto; column-gap: .4rem; row-gap: .05rem; min-width: 0; padding: .22rem .3rem .26rem; border-bottom: 1px solid var(--obs-line); }
    .rb-obs__ev[hidden] { display: none; }
    .rb-obs__meta { grid-column: 1 / -1; display: flex; align-items: baseline; gap: .25rem; min-width: 0; font-size: .58rem; line-height: 1.25; color: var(--obs-muted); }
    .rb-obs__comp { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; text-transform: uppercase; letter-spacing: .05em; font-weight: 600; }
    .rb-obs__meta time { flex: none; white-space: nowrap; }
    .rb-obs__meta time b { color: #fff; font-weight: 700; font-variant-numeric: tabular-nums; }
    .rb-obs__fixture { grid-column: 1; grid-row: 2; display: flex; align-items: center; gap: .25rem; min-width: 0; color: inherit; text-decoration: none; border-radius: .3rem; }
    .rb-obs__fixture:hover .rb-obs__name { text-decoration: underline; text-underline-offset: 2px; }
    .rb-obs__team { flex: 1 1 0; min-width: 0; display: flex; align-items: center; gap: .25rem; }
    .rb-obs__team .rb-lg { width: 19px; height: 19px; font-size: .5rem; background: #1b4a3b; border-color: var(--obs-line); color: #cfeadd; }
    .rb-obs__team .rb-lg.ok { background: #fff; }
    .rb-obs__dash { flex: none; color: var(--obs-muted); font-size: .7rem; }
    .rb-obs__name { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: .7rem; font-weight: 600; line-height: 1.2; color: #fff; }
    .rb-obs__mkt { display: contents; }
    .rb-obs.is-js[data-market="1x2"] [data-obs-panel="ou25"], .rb-obs.is-js[data-market="ou25"] [data-obs-panel="1x2"] { display: none; }
    .rb-obs__odds { grid-column: 2; grid-row: 2 / span 2; align-self: center; display: grid; align-items: center; gap: var(--og); }
    .rb-obs__odds--3 { grid-template-columns: repeat(3, var(--w3)); } .rb-obs__odds--2 { grid-template-columns: repeat(2, var(--w2)); }
    .rb-obs__odd { display: block; text-align: center; background: var(--obs-card); border-radius: .3rem; padding: .07rem 0; min-width: 0; white-space: nowrap; font-size: .78rem; line-height: 1.2; }
    .rb-obs__odd strong { font-size: .78rem; line-height: 1.2; font-weight: 700; font-variant-numeric: tabular-nums; color: #fff; }
    .rb-obs__odd small { display: none; font-size: .54rem; color: var(--obs-muted); margin-right: .2rem; }
    .rb-obs__nil { grid-column: 1 / -1; text-align: center; color: var(--obs-muted); font-size: .8rem; }
    .rb-obs__src { grid-column: 1; grid-row: 3; align-self: center; min-width: 0; font-size: .58rem; line-height: 1.3; color: var(--obs-muted); overflow-wrap: break-word; }
    .rb-obs__src b { color: var(--obs-text); font-weight: 600; }
    .rb-obs__na { font-style: italic; }
    /* Without JS both markets are shown one under the other, labelled inline. */
    .rb-obs:not(.is-js) .rb-obs__mkt { display: block; grid-column: 1 / -1; margin-top: .15rem; }
    .rb-obs:not(.is-js) .rb-obs__odds { justify-content: end; } .rb-obs:not(.is-js) .rb-obs__odd small { display: inline; }
    .rb-obs:not(.is-js) .rb-obs__odds--3, .rb-obs:not(.is-js) .rb-obs__odds--2 { grid-template-columns: repeat(auto-fit, minmax(3rem, max-content)); }
    .rb-obs__empty { font-size: .8rem; color: var(--obs-muted); background: var(--obs-card); border: 1px dashed var(--obs-line); border-radius: .5rem; padding: .7rem; text-align: center; }
    .rb-obs__more { text-align: center; font-size: .62rem; font-weight: 600; color: var(--obs-muted); padding-top: .2rem; }
    .rb-obs__more [data-obs-more] { color: var(--obs-accent); }
    .rb-obs__foot { margin-top: .4rem; padding-top: .35rem; border-top: 1px solid var(--obs-line); }
    .rb-obs__foot p { margin: 0 0 .15rem; font-size: .56rem; line-height: 1.3; color: var(--obs-muted); } .rb-obs__foot p:last-child { margin-bottom: 0; }
    .rb-obs__legal strong { display: inline-block; margin-right: .3rem; padding: 0 .3rem; border: 1px solid var(--obs-muted); border-radius: .3rem; color: var(--obs-text); font-size: .58rem; }
    /* Narrow box: the match takes the full row and the quotes move beside the source line below it (only when the names would otherwise be unreadable). */
    @container obs (max-width: 19.5rem) {
        .rb-obs__scroll { --w3: 2rem; --w2: 2.8rem; --og: .12rem; }
        .rb-obs__odd { padding: .02rem 0; } .rb-obs__odd strong { font-size: .76rem; line-height: 1.15; }
        .rb-obs__fixture { grid-column: 1 / -1; }
        .rb-obs__odds { grid-column: 2; grid-row: 3; }
    }
    @media (max-width: 359.98px) { .rb-obs { padding: .6rem .45rem .55rem; } .rb-obs__head p { font-size: .52rem; letter-spacing: .05em; } }
    .rb-other { background: #fff; border: 1px solid var(--rb-line); border-radius: .75rem; margin-bottom: 1rem; box-shadow: 0 1px 2px rgba(20,57,43,.05); overflow: hidden; }
    .rb-other__summary, .rb-country__summary { display: flex; align-items: center; gap: .6rem; cursor: pointer; list-style: none; user-select: none; }
    .rb-other__summary::-webkit-details-marker, .rb-country__summary::-webkit-details-marker { display: none; }
    .rb-other__summary { padding: .8rem .9rem; background: var(--rb-soft); color: var(--rbp-green); }
    .rb-other__globe { flex: 0 0 auto; color: var(--rbp-green-stat); }
    .rb-other__title { font-weight: 700; }
    .rb-other__meta { margin-left: auto; font-size: .78rem; color: var(--rbp-muted); text-align: right; }
    .rb-chev { flex: 0 0 auto; color: var(--rbp-muted); transition: transform .15s ease; }
    details[open] > summary > .rb-chev { transform: rotate(180deg); }
    .rb-other__summary:hover, .rb-country__summary:hover { background: #e9f1ed; }
    .rb-other__summary:focus-visible, .rb-country__summary:focus-visible { outline: 2px solid var(--rbp-green-stat); outline-offset: -2px; }
    .rb-other__body { border-top: 1px solid var(--rb-line); }
    .rb-country { border-bottom: 1px solid var(--rb-line); }
    .rb-country:last-child { border-bottom: 0; }
    .rb-country__summary { padding: .65rem .9rem; font-weight: 600; color: var(--rbp-text); }
    .rb-flag { flex: 0 0 auto; width: 22px; height: 16px; object-fit: cover; border-radius: 2px; box-shadow: 0 0 0 1px var(--rb-line); }
    .rb-country__count { margin-left: auto; font-size: .78rem; font-weight: 500; color: var(--rbp-muted); }
    .rb-country__body { padding: .75rem .75rem 0; background: #fbfcfc; }
    @media (max-width: 575.98px) {
        .rb-other__summary { flex-wrap: wrap; row-gap: .1rem; }
        .rb-other__meta { order: 3; flex: 1 0 100%; margin-left: calc(22px + .6rem); text-align: left; }
        .rb-other__summary .rb-chev { margin-left: auto; }
        .rb-country__body { padding: .6rem .5rem 0; }
    }
    @media (max-width: 575.98px) { .rb-home__title h1 { font-size: 1.45rem; } }
    @media (max-width: 575.98px) {   /* market selector on phones: thresholds in six fixed slots, so the height never changes with the market */
        .rb-mk { padding: .4rem .55rem .45rem; gap: .3rem; top: calc(var(--rbp-header-h, 64px) + .25rem); margin-bottom: .75rem; }
        .rb-mk__row { gap: .3rem .5rem; }
        .rb-mk__title { position: absolute; width: 1px; height: 1px; margin: -1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }   /* compact sticky: the heading stays for assistive tech only */
        .rb-mk__row--lines { display: grid; gap: .15rem; }
        .rb-mk__lbl { font-size: .6rem; line-height: 1.1; }
        .rb-mk__chips { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: .25rem; }
        .rb-mk__chip { min-width: 0; padding: .22rem .1rem; font-size: .78rem; }
        .rb-mk__chip--gg { margin-left: 0; }
        .rb-mk__seg { gap: .3rem; }
        .rb-mk__btn { padding: .28rem .6rem; font-size: .8rem; }
    }
    /* Card layout follows the width of the competition card (container query), not the viewport: the home has a sidebar. */
    @container (max-width: 56rem) {   /* intermediate: same row, tighter (header and rows share the same variables) */
        .rb-row, .rb-cols { --rb-pad: .85rem; --rb-gap: .8rem; --rb-x12: 13rem; --rb-goal: 8rem; --rb-mgap: .8rem; --rb-teams: 14.5rem; }
        .rb-row__markets--final { width: 18.5rem; }
        
        .rb-mkt__cells { gap: .4rem; } 
    }
    @container (max-width: 46rem) {   /* smartphone: when on top, teams + score, probabilities underneath with LOCAL labels */
        .rb-cols { display: none; }
        .rb-flag--common { display: inline-block; }
        .rb-row { grid-template-columns: minmax(0, 1fr) .9rem; grid-template-areas: "when chev" "match chev" "markets markets"; gap: .5rem .6rem; padding: .7rem .75rem .85rem; min-height: 0; }
        .rb-row__when { grid-area: when; display: flex; align-items: center; gap: .5rem; }
        .rb-row__when .rb-pill { margin-top: 0; }
        .rb-row__match { grid-area: match; } .rb-row__chev { grid-area: chev; align-self: center; }
        .rb-row__markets--final { width: auto; }
        .rb-row__match { column-gap: .6rem; } .rb-row__team { gap: .45rem; font-size: .92rem; } .rb-row .rb-lg { width: 1.6rem; height: 1.6rem; }
        .rb-result { min-width: 2.4rem; padding: .1rem .2rem; }
        .rb-row.rb-row--finished { padding: .5rem .75rem .55rem; gap: .3rem .6rem; }
        
        .rb-row__markets { grid-area: markets; gap: .5rem; justify-content: stretch; }
        .rb-row__markets--final { flex-wrap: wrap; row-gap: .35rem; } .rb-row__markets--final > .rb-tl { flex: 1 1 100%; max-width: none; margin-right: 0; }   /* phones: timeline on its own line above the statistics */
        .rb-mkt--x12 { flex: 3 1 0; width: auto; } .rb-panel { flex: 2 1 0; width: auto; padding: .1rem 0 .1rem .5rem; gap: .3rem; }
        .rb-mkt__head { position: static; flex-wrap: wrap; }
        .rb-panel__flags { position: static; flex-wrap: wrap; white-space: normal; }
        .rb-panel__flags .rb-mkt__tag { white-space: normal; max-width: 100%; }
        .rb-mkt__name, .rb-panel__label { display: inline; } .rb-panel__head { display: flex; } .rb-panel__head .rb-mkt__tag { display: none; }   /* one Pre-match tag per card on phones (the market flags stay) */
        .rb-mkt__cells { gap: .3rem; } .rb-cell { padding: .15rem .1rem .25rem; } .rb-cell__v, .rb-opt__v { font-size: 1rem; }
        .rb-panel__duo { gap: .2rem; } .rb-opt { padding: .1rem .1rem .15rem; }
        .rb-row__na { flex-direction: row; gap: .5rem; align-items: baseline; }
    }
    @container (max-width: 46rem) {   /* phones, finished matches: compact time line and a one-line statistical total (label+total | verdict | split over its bar) */
        .rb-row.rb-row--finished { padding: .4rem .75rem .45rem; gap: .25rem .6rem; }
        .rb-row--finished .rb-row__when { gap: .4rem; line-height: 1.1; }
        .rb-row--finished .rb-row__time { font-size: .78rem; }
        .rb-row--finished .rb-pill { font-size: .62rem; line-height: 1.35; }
    }
    /* Desktop/tablet: a floating tag (Pre-match / market flags) needs room above the cells now that rows are tighter */
    @container (min-width: 46.0625rem) { .rb-row:has(.rb-mkt__head > .rb-mkt__tag:not(.rb-flag--common), .rb-panel__flags > *) { padding-top: 1rem; } }
    /* Desktop/tablet: fixed teams column (result right after the names) and market columns that take all the remaining width
       (1X2 : GOAL = 3 : 2), so there is no empty gap between the match and its numbers. The shared header uses the same grid. */
    @container (min-width: 46.0625rem) {
        .rb-row { grid-template-columns: 4rem var(--rb-teams) minmax(0, 1fr) 1rem; }
        .rb-cols { display: grid; grid-template-columns: 4rem var(--rb-teams) minmax(0, 1fr) 1rem; column-gap: var(--rb-gap); padding: .55rem var(--rb-pad) .5rem; }
        .rb-cols__mk { grid-column: 3; display: flex; gap: var(--rb-mgap); min-width: 0; }
        .rb-cols__x12 { width: auto; flex: 3 1 0; min-width: 0; } .rb-cols__market { width: auto; flex: 2 1 0; min-width: 0; padding-left: var(--rb-mgap); }
        .rb-row__markets { justify-content: stretch; min-width: 0; }
        .rb-mkt--x12 { width: auto; flex: 3 1 0; } .rb-panel { width: auto; flex: 2 1 0; }
        .rb-row__markets--final { width: auto; }
        .rb-row__na { margin-left: auto; }
        /* finished: statistics aligned right, a thin divider sets them off from the real result */
        .rb-row__markets--final { align-self: stretch; align-items: center; justify-content: flex-end; gap: 1.5rem; }
        .rb-row__markets--final > .rb-tl { margin-left: .25rem; }
        .rb-row__markets--final > .rb-duel, .rb-row__markets--final > .rb-out { width: auto; padding-left: 1.75rem; border-left: 1px solid var(--rb-line); }   /* right-aligned statistics, set off by the divider */
        .rb-row__markets--final > .rb-duel { flex: 0 1 24rem; }
    }
    /* Narrow one-line cards (home with sidebar around 1200px, or groups nested in "Altre competizioni"): the real outcomes tighten,
       otherwise the goal timeline would slide under the result. */
    @container (min-width: 46.0625rem) and (max-width: 52rem) {
        .rb-row__markets--final { gap: .75rem; }
        .rb-row__markets--final > .rb-tl { min-width: 6rem; }
        .rb-row__markets--final > .rb-out { gap: 1rem; padding-left: 1rem; }
        .rb-row__markets--final .rb-out__goal { grid-template-columns: 6.9rem 3rem; gap: .75rem; }
    }
    @container (max-width: 46rem) { .rb-row--cmp .rb-cmp-note { display: block; margin-left: auto; padding-right: .1rem; font-size: .62rem; font-weight: 500; color: #7b8c84; white-space: nowrap; } }   /* phones: the shared header is hidden, the note says it once per card */
    @container (max-width: 24rem) {   /* narrow phones (390 / 320): the two blocks share the row almost evenly and VALUE tightens so no column grows */
        .rb-has-cmp .rb-mkt--x12 { flex: 5 1 0; } .rb-has-cmp .rb-panel { flex: 4 1 0; }
        .rb-has-cmp .rb-mkt__cells { gap: .2rem; } .rb-has-cmp .rb-cell, .rb-has-cmp .rb-opt { padding-left: .1rem; padding-right: .1rem; }
        .rb-q__odd { font-size: .72rem; }
        .rb-value { font-size: 10px; letter-spacing: 0; }
    }
    @container (max-width: 20rem) {   /* 320px */
        .rb-has-cmp .rb-cell, .rb-has-cmp .rb-opt { padding-left: .05rem; padding-right: .05rem; }
        .rb-value { font-size: 10px; }
    }
</style>

<div class="rb-home" data-testid="home-dashboard">

<div class="rb-home__grid">
<div data-testid="home-main">

<header class="rb-home__title" data-testid="home-header">
    <h1>Partite del giorno</h1>
    <div class="rb-home__sub"><time datetime="{{ $date->format('Y-m-d') }}">{{ ucfirst($dateIt->translatedFormat('l j F Y')) }}</time>@if($totalMatches > 0) · {{ $totalMatches }} {{ $totalMatches === 1 ? 'partita' : 'partite' }}@endif</div>
</header>

<nav class="rb-cal" aria-label="Calendario partite" data-rb-cal data-url="{{ route('home', $mkParams) }}" data-today="{{ $todayDate }}" data-selected="{{ $selectedYmd }}" data-start="{{ $calStart->format('Y-m-d') }}" data-init-start="{{ $initStart->format('Y-m-d') }}" data-testid="home-calendar">
    <div class="rb-cal__strip">
        <a class="rb-cal__arrow" href="{{ route('home', $mkParams + ['date' => $date->copy()->subDays(7)->format('Y-m-d')]) }}" data-rb-cal-prev aria-label="Giorni precedenti (7 giorni indietro)" title="Giorni precedenti"><svg width="14" height="14" viewBox="0 0 14 14" aria-hidden="true" focusable="false"><path d="M9 2.5 4.5 7 9 11.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></a>
        <ul class="rb-cal__days" data-rb-cal-days>
            @foreach($calDays as $d)
            @php $ymd = $d->format('Y-m-d'); $isSel = $ymd === $selectedYmd; $isTod = $ymd === $todayDate; @endphp
            <li>
                <a class="rb-cal__day{{ $isSel ? ' is-selected' : '' }}{{ $isTod ? ' is-today' : '' }}" href="{{ route('home', $mkParams + ['date' => $ymd]) }}"
                   aria-label="{{ ucfirst($d->translatedFormat('l j F Y')) }}{{ $isTod ? ', oggi' : '' }}{{ $isSel ? ', giorno selezionato' : '' }}"{!! $isSel ? ' aria-current="date"' : '' !!}>
                    <span class="rb-cal__dow">{{ $isTod ? 'Oggi' : ucfirst($d->isoFormat('ddd')) }}</span>
                    <span class="rb-cal__num">{{ $d->format('j') }}</span>
                    <span class="rb-cal__mon">{{ $d->isoFormat('MMM') }}</span>
                </a>
            </li>
            @endforeach
        </ul>
        <a class="rb-cal__arrow" href="{{ route('home', $mkParams + ['date' => $date->copy()->addDays(7)->format('Y-m-d')]) }}" data-rb-cal-next aria-label="Giorni successivi (7 giorni avanti)" title="Giorni successivi"><svg width="14" height="14" viewBox="0 0 14 14" aria-hidden="true" focusable="false"><path d="M5 2.5 9.5 7 5 11.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></a>
    </div>
    <div class="rb-cal__tools">
        <a class="rb-cal__today" href="{{ route('home', $mkParams) }}" data-rb-cal-today>Oggi</a>
        <form method="get" action="{{ route('home') }}" class="rb-cal__picker" data-rb-cal-form>
            <label class="visually-hidden" for="rb-cal-date">Scegli una data</label>
            <input type="date" id="rb-cal-date" name="date" value="{{ $selectedYmd }}" class="rb-cal__input">
            @foreach($mkParams as $mkName => $mkValue)<input type="hidden" name="{{ $mkName }}" value="{{ $mkValue }}">@endforeach
            <noscript><button type="submit" class="rb-cal__go">Vai</button></noscript>
        </form>
    </div>
    <span class="visually-hidden" role="status" aria-live="polite" data-rb-cal-status></span>
</nav>

<section class="rb-mk" aria-labelledby="rb-mk-title" data-testid="home-market-selector">
    <div class="rb-mk__row rb-mk__row--market">
        <h2 class="rb-mk__title" id="rb-mk-title">Mercati statistici</h2>
        <nav class="rb-mk__seg" aria-labelledby="rb-mk-title">
            @foreach($market['options'] as $mkKey => $mkOpt)
            <a class="rb-mk__btn{{ $mkKey === $market['key'] ? ' is-active' : '' }}" href="{{ $mkUrl($mkKey, $mkOpt['default_line'], $mkOpt['default_line']) }}" data-market-option="{{ $mkKey }}"@if($mkKey === $market['key']) aria-current="true"@endif>{{ $mkOpt['label'] }}</a>
            @endforeach
        </nav>
    </div>
    <div class="rb-mk__row rb-mk__row--lines">
        <span class="rb-mk__lbl" id="rb-mk-lbl2">Soglia Over/Under</span>
        <nav class="rb-mk__chips" aria-labelledby="rb-mk-lbl2">
            @foreach($market['lines'] as $mkLineOpt)
            @php $mkLineOn = ! $market['btts'] && $mkLineOpt === $market['line']; @endphp
            <a class="rb-mk__chip{{ $mkLineOn ? ' is-active' : '' }}" href="{{ $mkUrl($market['key'], $mkLineOpt, $market['default_line']) }}" data-line-option="{{ number_format($mkLineOpt, 1, '.', '') }}"@if($mkLineOn) aria-current="true"@endif>{{ number_format($mkLineOpt, 1, '.', '') }}</a>
            @endforeach
            @if($market['family'] === null)
            <a class="rb-mk__chip rb-mk__chip--gg{{ $market['btts'] ? ' is-active' : '' }}" href="{{ $mkBttsUrl }}" data-line-option="{{ \App\Http\Controllers\MatchController::BTTS_OPTION }}" title="Entrambe le squadre segnano (Goal / No goal)"@if($market['btts']) aria-current="true"@endif>G/G</a>
            @endif
        </nav>
    </div>
</section>

@if($matchesByCompetition->isEmpty())
<div class="rb-home__empty" data-testid="home-empty">
    <p class="fw-semibold mb-1">Nessuna partita in programma per questo giorno.</p>
    @if($nearestPrev || $nearestNext)
    <p class="text-muted small mb-2">Giorni più vicini con partite:</p>
    <div class="d-flex justify-content-center flex-wrap gap-2">
        @if($nearestPrev)<a class="btn btn-sm btn-outline-success" href="{{ route('home', $mkParams + ['date' => $nearestPrev]) }}">&laquo; {{ \Carbon\Carbon::parse($nearestPrev)->format('d/m/Y') }}</a>@endif
        @if($nearestNext)<a class="btn btn-sm btn-outline-success" href="{{ route('home', $mkParams + ['date' => $nearestNext]) }}">{{ \Carbon\Carbon::parse($nearestNext)->format('d/m/Y') }} &raquo;</a>@endif
    </div>
    @endif
</div>
@else
    {{-- Main competitions: always expanded, fixed order (header menu order), only those with matches on the selected date. --}}
    @foreach($homeMain as $entry)
        @include('matches.partials.home-competition-group', ['comp' => $entry['competition'], 'dayMatches' => $entry['matches'], 'competitionName' => $entry['competition']->name])
    @endforeach

    {{-- Other competitions, grouped by country: collapsed when at least one main competition plays that day; fully open (block and countries)
         when none does, so the day never looks empty. --}}
    @php $otherOpen = count($homeMain) === 0; @endphp
    @if($homeOther['matchCount'] > 0)
    <details class="rb-other" data-testid="home-other"@if($otherOpen) open @endif>
        <summary class="rb-other__summary">
            <svg class="rb-other__globe" width="22" height="22" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9.2" fill="none" stroke="currentColor" stroke-width="1.6"/><path d="M2.8 12h18.4M12 2.8c2.6 2.7 3.9 5.8 3.9 9.2s-1.3 6.5-3.9 9.2c-2.6-2.7-3.9-5.8-3.9-9.2S9.4 5.5 12 2.8z" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/></svg>
            <span class="rb-other__title">Altre competizioni</span>
            <span class="rb-other__meta" data-testid="home-other-counts">{{ $homeOther['countryCount'] }} {{ $homeOther['countryCount'] === 1 ? 'nazione' : 'nazioni' }} · {{ $homeOther['competitionCount'] }} {{ $homeOther['competitionCount'] === 1 ? 'competizione' : 'competizioni' }} · {{ $homeOther['matchCount'] }} {{ $homeOther['matchCount'] === 1 ? 'partita' : 'partite' }}</span>
            <svg class="rb-chev" width="14" height="14" viewBox="0 0 14 14" aria-hidden="true" focusable="false"><path d="M3 5l4 4 4-4" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
        </summary>
        <div class="rb-other__body">
            @foreach($homeOther['countries'] as $country)
            <details class="rb-country" data-testid="home-country" data-country="{{ \Illuminate\Support\Str::slug($country['name']) }}"@if($otherOpen) open @endif>
                <summary class="rb-country__summary">
                    @if($country['flag'])<img class="rb-flag" src="{{ $country['flag'] }}" alt="" width="22" height="16" loading="lazy" referrerpolicy="no-referrer" onerror="this.remove()">@endif
                    <span class="rb-country__name">{{ $country['name'] }}</span>
                    <span class="rb-country__count">{{ $country['matchCount'] }} {{ $country['matchCount'] === 1 ? 'partita' : 'partite' }}</span>
                    <svg class="rb-chev" width="14" height="14" viewBox="0 0 14 14" aria-hidden="true" focusable="false"><path d="M3 5l4 4 4-4" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </summary>
                <div class="rb-country__body">
                    @foreach($country['competitions'] as $entry)
                        @include('matches.partials.home-competition-group', ['comp' => $entry['competition'], 'dayMatches' => $entry['matches'], 'competitionName' => $entry['competition']->name])
                    @endforeach
                </div>
            </details>
            @endforeach
        </div>
    </details>
    @endif
@endif

</div>{{-- /home-main --}}

<aside class="rb-home__aside{{ ($oddsObservatory ?? null) !== null ? ' rb-home__aside--tall' : '' }}" data-testid="home-sidebar">
    <section class="rb-side" data-testid="home-tips">
        <h2><img src="{{ asset('images/robetting.png') }}" alt="" width="40" height="40">Ultimi consigli ROBETTING</h2>
        {{-- No tips/analyses store exists yet: honest empty state (no generated or invented content). --}}
        <div class="rb-side__empty" data-testid="home-tips-empty">Nessun consiglio pubblicato al momento. Le analisi disponibili sono nelle pagine delle singole partite.</div>
    </section>
    @if(($oddsObservatory ?? null) !== null)
        @include('matches.partials.home-odds-observatory')
    @endif
</aside>
</div>{{-- /grid --}}

@if(app()->isLocal())
<div class="mt-2 text-end">
    <a href="{{ route('admin.api-football.dashboard') }}" class="text-muted small">Admin API-Football</a>
</div>
@endif

</div>{{-- /rb-home --}}

<script src="{{ asset('js/robetting-calendar.js') }}?v={{ @filemtime(public_path('js/robetting-calendar.js')) }}" defer></script>
<script src="{{ asset('js/robetting-market-sticky.js') }}?v={{ @filemtime(public_path('js/robetting-market-sticky.js')) }}" defer></script>
@if(($oddsObservatory ?? null) !== null || ! empty($valueComparison))
<script src="{{ asset('js/robetting-value-tip.js') }}?v={{ @filemtime(public_path('js/robetting-value-tip.js')) }}" defer></script>
@endif
@if(($oddsObservatory ?? null) !== null)
<script src="{{ asset('js/robetting-odds.js') }}?v={{ @filemtime(public_path('js/robetting-odds.js')) }}" defer></script>
@endif

@endsection
