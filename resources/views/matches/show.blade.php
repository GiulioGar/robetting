@extends('layouts.app')

@section('title', $match->homeTeam->name . ' - ' . $match->awayTeam->name . ' · ' . $match->competition->name)

@section('content')

@php
    $pct = fn(?float $p) => $p === null ? '–' : number_format($p, 1) . '%';
    $avg = fn(?float $v) => $v === null ? '–' : number_format($v, 2);
    // Recent-form indicator under a team name (results of the last 5 official matches; no opponent strength).
    $formBadge = function (?array $f, string $side) {
        if ($f === null) { return ''; }
        $tip = 'Forma basata sui risultati delle ultime 5 partite ufficiali. Non considera la forza degli avversari.';
        if (! $f['available']) {
            return new \Illuminate\Support\HtmlString('<div class="rb-hero__form fw-normal" data-form="' . $side . '" data-form-level="n.d." title="' . e($tip) . '">Forma n.d.</div>');
        }
        return new \Illuminate\Support\HtmlString('<div class="rb-hero__form fw-normal" data-form="' . $side . '" data-form-level="' . e($f['level']) . '" title="' . e($tip) . '">Forma: <span class="fw-semibold">' . e($f['level']) . '</span> · ' . (int) $f['points'] . '/15</div>');
    };
    // Model fair odds (1/p) under a probability: secondary to the percentage, never a bookmaker price.
    $fairSpan = function (?float $p) {
        $f = \App\Support\FairOdds::fromProbability($p);
        return new \Illuminate\Support\HtmlString('<span class="d-block text-muted small fw-normal" data-fair-odds>q. equa ' . ($f === null ? '–' : number_format($f, 2)) . '</span>');
    };
    // Accessible match detail for W/D/L badges: focusable link; a dependency-free tooltip (script at the end) shows it on hover/focus/tap.
    // $row = structured match row from MatchController::matchRows (date, competition, phase_label, home/away, scores, venue, result).
    $badgePop = function (?array $row) {
        if ($row === null) { return ''; }
        $verdict = ['W' => 'Vittoria', 'D' => 'Pareggio', 'L' => 'Sconfitta'][$row['result']] ?? '';
        $mine = fn (string $name, bool $isMine) => $isMine ? '<strong>' . e($name) . '</strong>' : e($name);
        $title = $row['date']->format('d/m/Y') . ' · ' . ($row['competition'] ?? '?') . ($row['phase_label'] ? ' · ' . $row['phase_label'] : '');
        $body = '<div class="text-center">' . $mine($row['home'], $row['venue'] === 'C')
            . ' <span class="badge text-bg-dark">' . $row['home_score'] . ' - ' . $row['away_score'] . '</span> '
            . $mine($row['away'], $row['venue'] === 'T') . '</div>'
            . '<div class="small text-muted text-center mt-1">' . ($row['venue'] === 'C' ? 'In casa' : 'In trasferta') . ' · ' . $verdict . '</div>';
        $plain = $title . ' · ' . $row['home'] . ' ' . $row['home_score'] . '-' . $row['away_score'] . ' ' . $row['away'];

        return new \Illuminate\Support\HtmlString(
            'tabindex="0" role="button" data-tip-title="' . e($title) . '" data-tip-body="' . e($body) . '" aria-label="' . e($plain) . '"'
        );
    };
    // Sample size + date range of the matches behind a statistic (pre-match view only; $sampleInfo is absent otherwise).
    $sampleTxt = fn(?array $i) => $i === null ? '' : $i['n'] . ' partit' . ($i['n'] === 1 ? 'a' : 'e')
        . ($i['first'] !== null ? ', dal ' . $i['first']->format('d/m/Y') . ' al ' . $i['last']->format('d/m/Y') : '');
    $badgeClass = fn(string $r) => match ($r) {
        'W'     => 'success',
        'D'     => 'secondary',
        'L'     => 'danger',
        default => 'light',
    };
    $statusBadge = match ($match->status) {
        'finished'  => ['success', 'Terminata'],
        'live'      => ['danger', 'Live'],
        'scheduled' => ['secondary', 'Programmata'],
        'postponed' => ['warning', 'Rinviata'],
        'suspended' => ['warning', 'Sospesa'],
        'cancelled' => ['dark', 'Annullata'],
        default     => ['secondary', $match->status],
    };
    $kickoffRome = $match->kickoff_at?->copy()->setTimezone('Europe/Rome');
    $hasFt   = $match->home_score_ft !== null && $match->away_score_ft !== null;
    $hasHt   = $match->home_score_ht !== null && $match->away_score_ht !== null;
    $hasLive = $match->status === 'live'
        && $match->current_home_score !== null
        && $match->current_away_score !== null;
    $liveStatusLabel = match($match->live_status) {
        '1H'    => '1° tempo',
        'HT'    => 'Intervallo',
        '2H'    => '2° tempo',
        'ET'    => 'Supplementari',
        'P'     => 'Rigori',
        default => $match->live_status ?? 'Live',
    };
@endphp

{{-- A. Breadcrumb + banner + horizontal navigation (Step 138 layout) --}}
<style>
    .rb-match { --rb-green: #14392b; --rb-green-2: #1f8f5f; --rb-line: #dfe8e3; --rb-soft: #f1f6f3; }
    .rb-crumbs { font-size: .8125rem; color: #5b6f66; margin: -.5rem 0 .75rem; }
    .rb-crumbs a { color: inherit; text-decoration: none; }
    .rb-crumbs a:hover { text-decoration: underline; }
    .rb-crumbs span.sep { margin: 0 .35rem; opacity: .6; }
    /* Banner: graphic stadium atmosphere (no photo): floodlights + pitch stripes in CSS only */
    .rb-hero { position: relative; overflow: hidden; color: #f1f6f3; border-radius: .9rem; padding: 1rem 1.25rem 1.1rem;
        background:
            radial-gradient(ellipse 22% 55% at 12% 0%, rgba(255,255,255,.28), transparent 70%),
            radial-gradient(ellipse 22% 55% at 88% 0%, rgba(255,255,255,.22), transparent 70%),
            repeating-linear-gradient(90deg, rgba(255,255,255,.035) 0 60px, rgba(0,0,0,.035) 60px 120px),
            linear-gradient(180deg, #0f3d2c 0%, #14392b 55%, #0a271c 100%); }
    .rb-hero a { color: inherit; text-decoration: none; }
    .rb-hero a:hover { text-decoration: underline; }
    .rb-hero__league { display: inline-flex; align-items: center; gap: .5rem; padding: .25rem .8rem; border: 1px solid rgba(255,255,255,.3); border-radius: .6rem; background: rgba(0,0,0,.25); font-size: .875rem; }
    .rb-hero__league img { width: 1.25rem; height: 1.25rem; object-fit: contain; background: #fff; border-radius: 50%; padding: 1px; }
    .rb-hero__status { display: inline-block; padding: .05rem .6rem; border-radius: 999px; background: rgba(255,255,255,.16); color: #fff; font-size: .75rem; font-weight: 600; }
    .rb-hero__status--live { background: #c0392b; }
    .rb-hero__grid { display: grid; grid-template-columns: minmax(0,1fr) minmax(0,1.5fr) minmax(0,1fr); align-items: center; gap: 1rem; padding-top: .75rem; }
    .rb-hero__side { text-align: center; }
    .rb-logo { position: relative; display: inline-flex; align-items: center; justify-content: center; width: 5.75rem; height: 5.75rem; border-radius: 50%; background: rgba(255,255,255,.1); border: 1px solid rgba(255,255,255,.25); overflow: hidden; font-weight: 700; font-size: 1.15rem; letter-spacing: .02em; }
    .rb-logo img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: contain; padding: .35rem; background: #fff; }
    .rb-pills { display: inline-flex; gap: .25rem; margin-top: .6rem; }
    .rb-pill { width: 1.45rem; height: 1.45rem; border-radius: .3rem; display: inline-flex; align-items: center; justify-content: center; font-size: .72rem; font-weight: 700; color: #fff; background: #6c7a73; }
    .rb-pill--V { background: #1f9d5c; } .rb-pill--N { background: #7b8a83; } .rb-pill--P { background: #d6453a; }
    .rb-hero__cap { font-size: .75rem; color: #b9cfc4; margin-top: .25rem; }
    .rb-hero__form { font-size: .75rem; color: #b9cfc4; margin-top: .1rem; }
    .rb-hero__center { text-align: center; }
    .rb-hero__title { font-size: 2.2rem; font-weight: 700; margin: .45rem 0 .1rem; line-height: 1.15; overflow-wrap: anywhere; }
    .rb-hero__title .vs { font-size: 1.1rem; font-weight: 500; opacity: .75; margin: 0 .35rem; }
    .rb-hero__score-main { font-size: 2.3rem; font-weight: 700; line-height: 1.1; white-space: nowrap; }
    .rb-hero__score-sub { font-size: .8125rem; color: #b9cfc4; }
    .rb-hero__info { font-size: .9rem; color: #dbe8e1; margin-top: .35rem; }
    .rb-hero__info div + div { margin-top: .1rem; }
    /* Horizontal navigation */
    .rb-tabs { display: flex; gap: .35rem; margin: 1rem 0; padding: .35rem; background: #fff; border: 1px solid var(--rb-line); border-radius: .75rem; overflow-x: auto; list-style: none; -webkit-overflow-scrolling: touch; }
    .rb-tabs button { white-space: nowrap; border: 0; background: transparent; padding: .5rem 1.1rem; border-radius: .55rem; font-weight: 500; color: #2c4a3d; flex: 1 0 auto; }
    .rb-tabs button:hover { background: var(--rb-soft); }
    .rb-tabs button.is-active { background: var(--rb-green); color: #fff; box-shadow: inset 0 -3px 0 var(--rb-green-2); }
    .rb-js .rb-pane { display: none; }
    .rb-js .rb-pane.is-active { display: block; }
    /* Panels and cards (scoped to the Match page) */
    .rb-match .rb-pane > .mt-4, .rb-match .rb-pane > .mt-3, .rb-match .rb-pane > .rb-panel { background: #fff; border: 1px solid var(--rb-line); border-radius: .75rem; padding: 1rem 1.1rem; margin-top: 1rem !important; box-shadow: 0 1px 2px rgba(20,57,43,.05); }
    .rb-match .rb-pane > .mt-4 > h2.fs-5, .rb-match .rb-pane > .mt-3 > h2.fs-5 { border-left: 4px solid var(--rb-green-2); padding-left: .65rem; }
    .rb-match .card { border-color: var(--rb-line); border-radius: .6rem; }
    .rb-match .card-header { background: var(--rb-soft); border-bottom-color: var(--rb-line); color: var(--rb-green); }
    .rb-match .table-light, .rb-match .table-light > tr > *, .rb-match thead.table-light th { --bs-table-bg: var(--rb-soft); background-color: var(--rb-soft); }
    .rb-match .rb-pane > .rb-panel > h2 { border-left: 4px solid var(--rb-green-2); padding-left: .65rem; }
    /* Prediction tiles */
    .rb-tile { border-radius: .6rem; padding: .6rem .4rem; background: #eef1ef; overflow-wrap: anywhere; }
    .rb-tile--home { background: #dff3e6; } .rb-tile--away { background: #fde4e2; }
    .rb-tile .rb-tile__pct { font-size: 1.9rem; font-weight: 700; line-height: 1.15; }
    .rb-tile--home .rb-tile__pct { color: #146c3c; } .rb-tile--away .rb-tile__pct { color: #a32a22; }
    .rb-tile--top { outline: 2px solid var(--rb-green-2); }
    .rb-strip { border: 1px solid var(--rb-line); border-radius: .6rem; background: #fafcfb; }
    .rb-strip__cell + .rb-strip__cell { border-left: 1px solid var(--rb-line); }
    .rb-strip .rb-pills { margin-top: 0; } .rb-strip .rb-pill { width: 1.2rem; height: 1.2rem; font-size: .62rem; }
    /* Statistical families (CORNER / SoT / FALLI / GIALLI): expected values, balanced lines, collapsible detail */
    .rb-exp { background: var(--rb-soft); border: 1px solid var(--rb-line); border-radius: .6rem; padding: .55rem .3rem; height: 100%; }
    .rb-exp--total { background: #e3f1e9; border-color: #bfdccb; }
    .rb-exp__n { overflow-wrap: anywhere; line-height: 1.15; min-height: 2.2em; display: flex; align-items: center; justify-content: center; }
    .rb-exp__v { font-size: 1.9rem; font-weight: 700; line-height: 1.15; color: var(--rb-green); }
    .rb-hl__row { display: grid; grid-template-columns: 3rem 1fr auto; align-items: center; gap: .6rem; margin-bottom: .45rem; }
    .rb-hl__line { font-weight: 600; text-align: center; background: var(--rb-soft); border-radius: .4rem; padding: .15rem 0; }
    .rb-hl__bar { display: flex; height: 1.7rem; border-radius: .4rem; overflow: hidden; font-size: .78rem; font-weight: 600; line-height: 1.7rem; }
    .rb-hl__bar .o { background: #bfe3cd; color: #0f5132; padding-left: .5rem; white-space: nowrap; overflow: hidden; }
    .rb-hl__bar .u { flex: 1 1 0; background: #f6d4d1; color: #8a2b24; text-align: right; padding-right: .5rem; white-space: nowrap; overflow: hidden; }
    .rb-more > summary { cursor: pointer; font-weight: 600; font-size: .9rem; color: var(--rb-green); padding: .45rem .75rem; border: 1px solid var(--rb-line); border-radius: .5rem; background: #fafcfb; list-style: none; }
    .rb-more > summary::before { content: '▸'; display: inline-block; margin-right: .5rem; transition: transform .15s; }
    .rb-more[open] > summary::before { transform: rotate(90deg); }
    .rb-more > summary::-webkit-details-marker { display: none; }
    /* Statistical overview: one compact row per family */
    .rb-ov__row { display: grid; grid-template-columns: 8.5rem minmax(0, 1.3fr) minmax(0, 1fr) auto; align-items: center; gap: .4rem .9rem; padding: .6rem .25rem; border-top: 1px solid var(--rb-line); }
    .rb-ov__row:first-of-type { border-top: 0; }
    .rb-ov__name { font-weight: 600; color: var(--rb-green); }
    .rb-ov__exp { display: flex; flex-wrap: wrap; gap: .15rem .9rem; align-items: baseline; font-size: .9rem; }
    .rb-ov__exp b { font-size: 1.05rem; }
    .rb-ov__exp--wide { grid-column: 2 / 4; font-size: .85rem; display: block; }
    .rb-ov__exp--wide b { font-size: inherit; }
    .rb-ov__row--unsupported .rb-ov__name, .rb-ov__row--insufficient .rb-ov__name { color: #5b6f66; }
    .rb-ov__go a { font-size: .85rem; white-space: nowrap; }
    .rb-ov__line b, .rb-ov__line small { white-space: nowrap; }
    /* Goal strip as a 2x2 grid (BTTS | O/U 2.5, goals | clean sheet): wide enough for the Goal/NoGoal and Over/Under tiles */
    @media (min-width: 768px) {
        .rb-strip--2x2 .rb-strip__cell { border-left: 0 !important; }
        .rb-strip--2x2 .rb-strip__cell:nth-child(odd) { border-right: 1px solid var(--rb-line); }
        .rb-strip--2x2 .rb-strip__cell:nth-child(n+3) { border-top: 1px solid var(--rb-line); }
    }
    /* Sidebar: aligned with the first main panel; on large screens it follows the scroll so the right column is never an empty strip */
    .rb-match aside.rb-side { margin-top: 1rem; }
    @media (min-width: 992px) {
        .rb-match aside.rb-side { position: sticky; top: .75rem; align-self: flex-start; max-height: calc(100vh - 1.5rem); overflow-y: auto; scrollbar-width: thin; }
    }
    @media (max-width: 767.98px) {
        .rb-ov__row { grid-template-columns: 1fr auto; }
        .rb-ov__exp, .rb-ov__line, .rb-ov__exp--wide { grid-column: 1 / -1; }
        .rb-ov__go { grid-column: 2; grid-row: 1; }
    }
    .rb-match .card { overflow-x: auto; }
    .rb-match .card table { font-size: .875rem; }
    @media (max-width: 575.98px) {
        .rb-exp__v { font-size: 1.5rem; }
        .rb-hl__row { grid-template-columns: 2.4rem 1fr; } .rb-hl__q { grid-column: 1 / -1; text-align: right; margin-top: -.2rem; }
        .rb-hl__bar { font-size: .72rem; }
    }
    .rb-mini { display: inline-flex; width: 1.6rem; height: 1.6rem; border-radius: 50%; border: 1px solid var(--rb-line); background: var(--rb-soft); align-items: center; justify-content: center; font-size: .6rem; font-weight: 700; color: var(--rb-green); overflow: hidden; position: relative; vertical-align: middle; }
    .rb-mini img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: contain; padding: 2px; background: #fff; }
    .rb-bar { height: .55rem; border-radius: 999px; background: #e3ebe7; overflow: hidden; }
    .rb-bar > span { display: block; height: 100%; background: var(--rb-green-2); border-radius: 999px; }
    .rb-yes { background: #dff3e6; border-radius: .5rem; } .rb-no { background: #eef1ef; border-radius: .5rem; }
    /* Sidebar */
    .rb-side .rb-sidecard { background: #fff; border: 1px solid var(--rb-line); border-radius: .75rem; padding: .9rem 1rem; margin-bottom: 1rem; box-shadow: 0 1px 2px rgba(20,57,43,.05); }
    .rb-side h3 { font-size: 1rem; font-weight: 600; margin: 0 0 .6rem; color: var(--rb-green); border-left: 4px solid var(--rb-green-2); padding-left: .55rem; }
    .rb-side table { font-size: .875rem; margin-bottom: 0; }
    .rb-side tr.is-focus > * { background: #dff3e6; font-weight: 600; }
    .rb-side dl { margin: 0; font-size: .875rem; } .rb-side dl > div { display: flex; justify-content: space-between; gap: 1rem; padding: .3rem 0; border-bottom: 1px solid var(--rb-line); } .rb-side dl > div:last-child { border-bottom: 0; } .rb-side dt { font-weight: 400; color: #5b6f66; } .rb-side dd { margin: 0; text-align: right; }
    .rb-side a.more { font-size: .875rem; }
    @media (max-width: 575.98px) {
        .rb-hero { padding: .85rem .75rem; }
        .rb-hero__grid { grid-template-columns: 1fr; gap: .6rem; }
        .rb-hero__center { order: -1; } .rb-hero__side { display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: .5rem .9rem; text-align: left; }
        .rb-hero__side .rb-logo { width: 3.25rem; height: 3.25rem; font-size: .9rem; }
        .rb-hero__side .rb-pills { margin-top: 0; }
        .rb-hero__title { font-size: 1.35rem; }
        .rb-hero__score-main { font-size: 1.8rem; }
        .rb-tile .rb-tile__pct { font-size: 1.45rem; }
        .rb-strip__cell + .rb-strip__cell { border-left: 0; border-top: 1px solid var(--rb-line); }
    }
</style>
@php
    $crest = function (string $name) {
        $words = preg_split('/[\s\-\.\']+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY);
        $skip = ['fc', 'ac', 'as', 'ss', 'us', 'cf', 'sc', 'rc', 'afc', 'de', 'di', 'la', 'le', 'del', '1.'];
        $kept = array_values(array_filter($words, fn ($w) => ! in_array(mb_strtolower($w), $skip, true)));
        $words = $kept ?: $words;
        $ini = count($words) > 1
            ? mb_substr($words[0], 0, 1) . mb_substr($words[1], 0, 1)
            : mb_substr($words[0] ?? '?', 0, 3);
        return mb_strtoupper($ini);
    };
    $pl = $pageLayout ?? ['logos' => [], 'standings' => null];
    // Logo (API-Football media CDN, id from *_external_ids): initials stay underneath and show when the image is missing/blocked.
    $logo = function (string $kind, ?string $externalId, string $name, string $cls = 'rb-logo') use ($crest) {
        $img = $externalId !== null
            ? '<img src="https://media.api-sports.io/football/' . $kind . '/' . e($externalId) . '.png" alt="" loading="lazy" referrerpolicy="no-referrer" onerror="this.remove()">'
            : '';
        return new \Illuminate\Support\HtmlString('<span class="' . $cls . '" aria-hidden="true">' . e($crest($name)) . $img . '</span>');
    };
    $formPills = function (?array $f) {
        $res = $f['results'] ?? [];
        if (! ($f['available'] ?? false) || $res === []) { return ''; }
        $h = '<div class="rb-pills" aria-label="Ultime 5 partite">';
        foreach ($res as $r) { $h .= '<span class="rb-pill rb-pill--' . e($r) . '">' . e($r) . '</span>'; }
        return new \Illuminate\Support\HtmlString($h . '</div>');
    };
    $kickoffIt = $kickoffRome?->copy()->locale('it');
    $standingRow = function (int $teamId) use ($pl) {
        foreach (($pl['standings']['rows'] ?? []) as $r) { if ($r['team_id'] === $teamId) { return $r; } }
        return null;
    };
@endphp
<div class="rb-match">
<nav class="rb-crumbs" aria-label="breadcrumb">
    <a href="{{ route('home') }}">Home</a><span class="sep">›</span><a href="{{ route('competitions.show', ['competition' => $match->competition->slug]) }}">{{ $match->competition->name }}</a><span class="sep">›</span><span>{{ $match->homeTeam->name }} - {{ $match->awayTeam->name }}</span>
</nav>
<div class="mb-3 rb-hero" data-testid="match-header">
    <div class="text-center">
        <a class="rb-hero__league" href="{{ route('competitions.seasons.show', ['competition' => $match->competition->slug, 'season' => $match->season->year_start]) }}">
            {{ $logo('leagues', $pl['logos']['competition'] ?? null, $match->competition->name, 'rb-mini') }}
            <span>{{ $match->competition->name }}</span>
            <span style="opacity:.6">·</span>
            <span>{{ $match->season->name }}@if($match->matchday) · Giornata {{ $match->matchday }}@elseif($match->round) · {{ $match->round }}@endif</span>
        </a>
    </div>
    <div class="rb-hero__grid">
        <div class="rb-hero__side" data-side="home">
            {{ $logo('teams', $pl['logos']['home'] ?? null, $match->homeTeam->name) }}
            <div>
                {{ $formPills($formLevels['home'] ?? null) }}
                @if(($formLevels['home']['available'] ?? false) && !empty($formLevels['home']['results']))<div class="rb-hero__cap">Ultime 5 partite</div>@endif
                {{ $formBadge($formLevels['home'] ?? null, 'home') }}
            </div>
        </div>
        <div class="rb-hero__center">
            <span class="rb-hero__status {{ $match->status === 'live' ? 'rb-hero__status--live' : '' }}" data-testid="match-status">{{ $statusBadge[1] }}</span>
            <h1 class="rb-hero__title"><a href="{{ route('teams.show', $match->home_team_id) }}">{{ $match->homeTeam->name }}</a><span class="vs">vs</span><a href="{{ route('teams.show', $match->away_team_id) }}">{{ $match->awayTeam->name }}</a></h1>
            @if($match->status === 'live')
                @if($hasLive)
                    <div class="rb-hero__score-main">{{ $match->current_home_score }} – {{ $match->current_away_score }}</div>
                    <div class="rb-hero__score-sub">
                        {{ $liveStatusLabel }}@if($match->live_minute !== null) · {{ $match->live_minute }}'@endif
                    </div>
                @else
                    <div class="rb-hero__score-main">Live</div>
                @endif
            @elseif($hasFt)
                <div class="rb-hero__score-main">{{ $match->home_score_ft }} – {{ $match->away_score_ft }}</div>
            @endif
            @if($hasHt)
                <div class="rb-hero__score-sub">HT {{ $match->home_score_ht }} – {{ $match->away_score_ht }}</div>
            @endif
            <div class="rb-hero__info">
                @if($kickoffIt)<div>{{ ucfirst($kickoffIt->translatedFormat('l j F Y')) }}</div><div>{{ $kickoffIt->format('H:i') }}</div>@else<div>–</div>@endif
                @if($match->venue_name)<div>{{ $match->venue_name }}</div>@endif
            </div>
        </div>
        <div class="rb-hero__side" data-side="away">
            {{ $logo('teams', $pl['logos']['away'] ?? null, $match->awayTeam->name) }}
            <div>
                {{ $formPills($formLevels['away'] ?? null) }}
                @if(($formLevels['away']['available'] ?? false) && !empty($formLevels['away']['results']))<div class="rb-hero__cap">Ultime 5 partite</div>@endif
                {{ $formBadge($formLevels['away'] ?? null, 'away') }}
            </div>
        </div>
    </div>
</div>

<ul class="rb-tabs" role="tablist" aria-label="Sezioni della partita" data-testid="match-tabs">
    <li class="flex-fill d-flex" role="presentation"><button type="button" role="tab" aria-selected="true" class="is-active" data-rb-tab="analisi">Analisi Match</button></li>
    @if($matchViewMode === 'pre_match')
    <li class="flex-fill d-flex" role="presentation"><button type="button" role="tab" aria-selected="false" data-rb-tab="confronto">Confronto Squadre</button></li>
    <li class="flex-fill d-flex" role="presentation"><button type="button" role="tab" aria-selected="false" data-rb-tab="dettagli">Statistiche Dettagliate</button></li>
    <li class="flex-fill d-flex" role="presentation"><button type="button" role="tab" aria-selected="false" data-rb-tab="h2h">H2H</button></li>
    @endif
    <li class="flex-fill d-flex" role="presentation"><button type="button" role="tab" aria-selected="false" data-rb-tab="quote">Quote e Valore</button></li>
</ul>

<div class="row gx-4">
<div class="col-12 col-lg-8" data-testid="match-main">
<div class="rb-pane is-active" data-pane="analisi">

{{-- A2. Pronostico Robetting (pre-match only) --}}
@if($publicPrediction !== null)
@php
    $pp = $publicPrediction;
    $ppOutcomes = [
        ['label' => '1', 'prob' => $pp['probability_home'], 'odds' => $pp['fair_odds_home']],
        ['label' => 'X', 'prob' => $pp['probability_draw'], 'odds' => $pp['fair_odds_draw']],
        ['label' => '2', 'prob' => $pp['probability_away'], 'odds' => $pp['fair_odds_away']],
    ];
    $ppMax = max($pp['probability_home'], $pp['probability_draw'], $pp['probability_away']);
@endphp
<div class="mt-3" data-testid="public-prediction">
    <h2 class="fs-5 fw-semibold mb-1">Pronostico Robetting <span class="text-muted fw-normal fs-6">· 1X2</span></h2>
    <p class="text-muted small mb-3">Esito finale 1X2 con quote eque Robetting (non quote bookmaker).</p>
    <div class="rb-summary-body">
        <div class="p-0">
            <div class="row text-center g-2">
                @foreach($ppOutcomes as $o)
                @php $isTop = $o['prob'] === $ppMax; @endphp
                <div class="col-4" data-outcome="{{ $o['label'] }}">
                    <div class="rb-tile rb-tile--{{ ['1' => 'home', 'X' => 'draw', '2' => 'away'][$o['label']] }} {{ $isTop ? 'rb-tile--top' : '' }}">
                        <div class="small fw-semibold">{{ ['1' => 'Vittoria ' . $match->homeTeam->name, 'X' => 'Pareggio', '2' => 'Vittoria ' . $match->awayTeam->name][$o['label']] }} <span class="text-muted fw-normal">({{ $o['label'] }})</span></div>
                        <div class="rb-tile__pct">{{ $pct($o['prob'] * 100) }}</div>
                        <div class="text-muted small">
                            Quota equa {{ $o['odds'] !== null ? number_format($o['odds'], 2) : '–' }}
                        </div>
                    </div>
                </div>
                @endforeach
            </div>
            @php $dc = \App\Support\FairOdds::doubleChance($pp['probability_home'], $pp['probability_draw'], $pp['probability_away']); @endphp
            @if($dc !== null)
            <div class="row text-center g-2 mt-1" data-testid="double-chance">
                @foreach($dc as $dcLabel => $dcProb)
                <div class="col-4" data-double-chance="{{ $dcLabel }}">
                    <div class="rounded py-1 bg-body-tertiary">
                        <div class="text-muted small">{{ $dcLabel }}</div>
                        <div class="fs-5 fw-semibold">{{ $pct($dcProb * 100) }}</div>
                        {{ $fairSpan($dcProb) }}
                    </div>
                </div>
                @endforeach
            </div>
            @endif
            @php
                $stH = $standingRow((int) $match->home_team_id);
                $stA = $standingRow((int) $match->away_team_id);
                $avgPts = fn (?array $r) => $r !== null && $r['played'] > 0 ? number_format($r['points'] / $r['played'], 2, ',', '') : '–';
            @endphp
            @if($stH !== null && $stA !== null)
            <div class="rb-strip row g-0 text-center mt-3" data-testid="summary-standing-strip">
                <div class="col-12 col-md-4 rb-strip__cell p-2">
                    <div class="small fw-semibold mb-1">Punti in classifica</div>
                    <div class="d-flex justify-content-center align-items-center gap-3">
                        {{ $logo('teams', $pl['logos']['home'] ?? null, $match->homeTeam->name, 'rb-mini') }}<strong class="fs-5" data-strip="points-home">{{ $stH['points'] }}</strong>
                        <strong class="fs-5" data-strip="points-away">{{ $stA['points'] }}</strong>{{ $logo('teams', $pl['logos']['away'] ?? null, $match->awayTeam->name, 'rb-mini') }}
                    </div>
                </div>
                <div class="col-12 col-md-4 rb-strip__cell p-2">
                    <div class="small fw-semibold mb-1">Stato di forma (ultime 5)</div>
                    <div class="d-flex justify-content-center align-items-center gap-3 flex-wrap">
                        <span class="d-inline-flex align-items-center gap-1">{{ $logo('teams', $pl['logos']['home'] ?? null, $match->homeTeam->name, 'rb-mini') }}{{ $formPills($formLevels['home'] ?? null) ?: '–' }}</span>
                        <span class="d-inline-flex align-items-center gap-1">{{ $formPills($formLevels['away'] ?? null) ?: '–' }}{{ $logo('teams', $pl['logos']['away'] ?? null, $match->awayTeam->name, 'rb-mini') }}</span>
                    </div>
                </div>
                <div class="col-12 col-md-4 rb-strip__cell p-2">
                    <div class="small fw-semibold mb-1">Media punti</div>
                    <div class="d-flex justify-content-center align-items-center gap-3">
                        {{ $logo('teams', $pl['logos']['home'] ?? null, $match->homeTeam->name, 'rb-mini') }}<strong class="fs-5" data-strip="avg-home">{{ $avgPts($stH) }}</strong>
                        <strong class="fs-5" data-strip="avg-away">{{ $avgPts($stA) }}</strong>{{ $logo('teams', $pl['logos']['away'] ?? null, $match->awayTeam->name, 'rb-mini') }}
                    </div>
                </div>
            </div>
            <div class="text-muted small mt-1">Classifica del campionato prima di questa partita.</div>
            @endif
            <div class="small mt-2 d-flex flex-wrap justify-content-between gap-2" data-testid="summary-links">
                <span class="text-muted">Quote eque Robetting: non sono quote bookmaker.</span>
                <a href="#confronto-bookmaker" data-rb-go="quote">{{ !empty($goalComparison) ? 'Confronta con le quote bookmaker' : 'Vai a Quote e Valore' }} →</a>
            </div>
            @if($pp['fallback_used'])
            @php
                $fbr = $pp['fallback_reason'] ?? [];
                $fbWhat = [];
                if (!empty($fbr['latent_missing_home']) || !empty($fbr['latent_missing_away'])) $fbWhat[] = 'forza dinamica (Latent)';
                if (!empty($fbr['structural_missing_home']) || !empty($fbr['structural_missing_away'])) $fbWhat[] = 'dati strutturali';
                $fbTeams = [];
                if (!empty($fbr['latent_missing_home']) || !empty($fbr['structural_missing_home'])) $fbTeams[] = $match->homeTeam->name;
                if (!empty($fbr['latent_missing_away']) || !empty($fbr['structural_missing_away'])) $fbTeams[] = $match->awayTeam->name;
            @endphp
            <div class="small text-muted mt-2" data-testid="public-prediction-fallback-note">
                Stima calcolata con il modello di riserva FULL59, non con il modello principale.
                @if($fbWhat && $fbTeams)
                    Mancano {{ implode(' e ', $fbWhat) }} per {{ implode(', ', array_unique($fbTeams)) }}.
                @endif
            </div>
            @endif
            <div class="small text-muted mt-2" data-testid="public-prediction-model">
                Modello: {{ $pp['fallback_used'] ? 'FULL59 (modello di riserva)' : 'Candidate47 (Latent + Structural)' }}
                · stima calcolata al caricamento della pagina con i soli dati precedenti al calcio d'inizio.
            </div>
            @if($showPredictionDiagnostics ?? false)
            <div class="small text-muted mt-2" data-testid="public-prediction-diagnostics">
                Modello: {{ strtoupper($pp['model_used']) }}
                @if($pp['fallback_used'])
                    · fallback Candidate47:
                    @php
                        $fr = $pp['fallback_reason'] ?? null;
                        $missingParts = [];
                        if ($fr && array_key_exists('experimental_artifacts_missing', $fr)) {
                            $missingParts[] = 'artifact sperimentali mancanti: ' . implode(', ', $fr['experimental_artifacts_missing']);
                        } elseif ($fr && array_key_exists('latent_missing_home', $fr)) {
                            $missingHome = $fr['latent_missing_home'] || $fr['structural_missing_home'];
                            $missingAway = $fr['latent_missing_away'] || $fr['structural_missing_away'];
                            $what = [];
                            if ($fr['latent_missing_home'] || $fr['latent_missing_away']) $what[] = 'Latent';
                            if ($fr['structural_missing_home'] || $fr['structural_missing_away']) $what[] = 'Structural';
                            $teams = [];
                            if ($missingHome) $teams[] = $match->homeTeam->name;
                            if ($missingAway) $teams[] = $match->awayTeam->name;
                            if ($what) {
                                $missingParts[] = implode(' + ', $what) . ' mancanti per ' . implode(', ', array_unique($teams));
                            }
                        }
                    @endphp
                    {{ $missingParts ? implode('; ', $missingParts) : 'motivo non disponibile' }}
                @endif
                @if(!empty($pp['experimental_profile']))
                    @php $ep = $pp['experimental_profile']; @endphp
                    <div data-testid="public-prediction-experimental-profile">
                        Profilo sperimentale: Recent={{ $ep['recent_window_mode'] }} · Elo={{ $ep['elo_mode'] }} ·
                        Candidate47={{ $ep['cand47_artifact'] }} · Latent={{ $ep['latent_snapshot'] }} ·
                        Structural={{ $ep['structural_snapshot'] }}
                    </div>
                @endif
            </div>
            @endif
        </div>
    </div>
</div>
@endif

@includeWhen($matchViewMode === 'pre_match', 'matches.partials.stats-overview')

{{-- Probabilità GOAL Robetting — Bivariate Poisson from the same Candidate47 lambdas as the box above. Derived, not stored. --}}
@if(!empty($goalMarkets))
@php $gm = $goalMarkets; @endphp
<div class="mt-4" id="fam-goal" data-testid="goal-markets">
    <h2 class="fs-5 fw-semibold mb-3">Probabilità GOAL Robetting <span class="text-muted fw-normal fs-6">· Analisi Gol</span></h2>
    @php
        // Top strip: reuses the already-computed GOAL markets (same $goalMarkets as the tables below) and the existing season
        // analytics; nothing is recalculated here.
        $sumOu = $gm['total_goals']['2.5'] ?? null;
        $sumBtts = $gm['btts'] ?? null;
        $gfga = function (?array $a) {
            $a = $a['summary'] ?? null;
            if ($a === null || ($a['matches_played'] ?? 0) < 1 || $a['avg_goals_for'] === null) { return null; }
            return ['gf' => $a['avg_goals_for'], 'ga' => $a['avg_goals_against'], 'cs' => round($a['clean_sheets'] / $a['matches_played'] * 100)];
        };
        $gfgaH = $gfga($homeSeasonAnalytics ?? null);
        $gfgaA = $gfga($awaySeasonAnalytics ?? null);
        $n2 = fn ($v) => number_format((float) $v, 2, ',', '');
    @endphp
    <div class="rb-strip rb-strip--2x2 row g-0 text-center mb-3" data-testid="summary-goal-ou">
        @if($sumBtts !== null)
        <div class="col-12 col-md-6 rb-strip__cell p-2" data-testid="goal-btts">
            <div class="small fw-semibold mb-1">Entrambe segnano (BTTS)</div>
            <div class="row g-2">
                <div class="col-6" data-summary="goal"><div class="rb-yes py-1"><div class="small">Goal</div><div class="fs-5 fw-bold" data-btts="yes">{{ $pct($sumBtts['yes'] * 100) }}</div>{{ $fairSpan($sumBtts['yes']) }}</div></div>
                <div class="col-6" data-summary="nogoal"><div class="rb-no py-1"><div class="small">NoGoal</div><div class="fs-5 fw-bold" data-btts="no">{{ $pct($sumBtts['no'] * 100) }}</div>{{ $fairSpan($sumBtts['no']) }}</div></div>
            </div>
        </div>
        @endif
        @if($sumOu !== null)
        <div class="col-12 col-md-6 rb-strip__cell p-2">
            <div class="small fw-semibold mb-1">Over/Under 2,5</div>
            <div class="row g-2">
                <div class="col-6" data-summary="over25"><div class="rb-yes py-1"><div class="small">Over</div><div class="fs-5 fw-bold">{{ $pct($sumOu['over'] * 100) }}</div>{{ $fairSpan($sumOu['over']) }}</div></div>
                <div class="col-6" data-summary="under25"><div class="rb-no py-1"><div class="small">Under</div><div class="fs-5 fw-bold">{{ $pct($sumOu['under'] * 100) }}</div>{{ $fairSpan($sumOu['under']) }}</div></div>
            </div>
        </div>
        @endif
        @if($gfgaH !== null && $gfgaA !== null)
        <div class="col-12 col-md-6 rb-strip__cell p-2" data-testid="summary-goals-avg">
            <div class="small fw-semibold mb-1">Gol fatti / subiti (media)</div>
            <div class="small d-flex justify-content-around align-items-center">
                <span>{{ $logo('teams', $pl['logos']['home'] ?? null, $match->homeTeam->name, 'rb-mini') }}<div class="fw-bold">{{ $n2($gfgaH['gf']) }} / {{ $n2($gfgaH['ga']) }}</div></span>
                <span>{{ $logo('teams', $pl['logos']['away'] ?? null, $match->awayTeam->name, 'rb-mini') }}<div class="fw-bold">{{ $n2($gfgaA['gf']) }} / {{ $n2($gfgaA['ga']) }}</div></span>
            </div>
        </div>
        <div class="col-12 col-md-6 rb-strip__cell p-2" data-testid="summary-clean-sheet">
            <div class="small fw-semibold mb-1">Clean sheet</div>
            <div class="small d-flex justify-content-around align-items-center">
                <span>{{ $logo('teams', $pl['logos']['home'] ?? null, $match->homeTeam->name, 'rb-mini') }}<div class="fw-bold">{{ $gfgaH['cs'] }}%</div></span>
                <span>{{ $logo('teams', $pl['logos']['away'] ?? null, $match->awayTeam->name, 'rb-mini') }}<div class="fw-bold">{{ $gfgaA['cs'] }}%</div></span>
            </div>
        </div>
        @endif
    </div>
    @if($gfgaH !== null && $gfgaA !== null)<div class="text-muted small mb-3" style="margin-top:-.5rem">Medie e clean sheet: partite della stagione in corso nella competizione, prima del calcio d'inizio.</div>@endif
    <details class="rb-more mt-2" data-testid="goal-more"><summary>Tutte le linee Over/Under, Multigol e Team Goals</summary>
    <div class="row g-3 mt-1">
        <div class="col-12 col-xl-6" data-testid="goal-over-under">
            <div class="card h-100">
                <div class="card-header py-2 small fw-semibold">Over/Under gol totali</div>
                <table class="table table-sm align-middle mb-0 text-center">
                    <thead class="table-light"><tr><th class="text-start ps-3">Linea</th><th>Over</th><th class="pe-3">Under</th></tr></thead>
                    <tbody>
                    @foreach($gm['total_goals'] as $line => $p)
                        <tr data-line="{{ $line }}"><td class="text-start ps-3">{{ $line }}</td><td>{{ $pct($p['over'] * 100) }}{{ $fairSpan($p['over']) }}</td><td class="pe-3">{{ $pct($p['under'] * 100) }}{{ $fairSpan($p['under']) }}</td></tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
        <div class="col-12 col-xl-6">
            <div class="row g-3">
                <div class="col-12" data-testid="goal-multigol">
                    <div class="card">
                        <div class="card-header py-2 small fw-semibold">Multigol</div>
                        <div class="card-body p-2">
                            <div class="d-flex flex-column gap-2">
                                @foreach($gm['multigol'] as $range => $p)
                                <div class="row g-2 align-items-center" data-multigol="{{ $range }}">
                                    <div class="col-3 col-sm-2 small text-nowrap">{{ str_replace('-', '–', $range) }} gol</div>
                                    <div class="col-3 col-sm-2 fw-semibold">{{ $pct($p * 100) }}</div>
                                    <div class="col-6 col-sm-5"><div class="rb-bar" role="img" aria-label="{{ $pct($p * 100) }}"><span style="width: {{ min(100, max(0, round($p * 100))) }}%"></span></div></div>
                                    <div class="col-12 col-sm-3 text-sm-end">{{ $fairSpan($p) }}</div>
                                </div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-12" data-testid="goal-team-goals">
            <div class="card">
                <div class="card-header py-2 small fw-semibold">Team Goals</div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0 text-center">
                        <thead class="table-light">
                            <tr><th class="text-start ps-3" rowspan="2">Linea</th><th colspan="2" class="border-bottom-0">{{ $match->homeTeam->name }}</th><th colspan="2" class="pe-3 border-bottom-0">{{ $match->awayTeam->name }}</th></tr>
                            <tr><th>Over</th><th>Under</th><th>Over</th><th class="pe-3">Under</th></tr>
                        </thead>
                        <tbody>
                        @foreach($gm['team_goals']['home'] as $line => $h)
                            @php $a = $gm['team_goals']['away'][$line]; @endphp
                            <tr data-line="{{ $line }}">
                                <td class="text-start ps-3">{{ $line }}</td>
                                <td>{{ $pct($h['over'] * 100) }}{{ $fairSpan($h['over']) }}</td><td>{{ $pct($h['under'] * 100) }}{{ $fairSpan($h['under']) }}</td>
                                <td>{{ $pct($a['over'] * 100) }}{{ $fairSpan($a['over']) }}</td><td class="pe-3">{{ $pct($a['under'] * 100) }}{{ $fairSpan($a['under']) }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    </details>
</div>
@endif

{{-- Analisi CORNER — EXPERIMENTAL negative-binomial + copula model (CornerModelService, versioned artifact). Derived live, not stored.
     Information only: no odds comparison, no recommendation. Hidden when null (not pre-match / unsupported competition). --}}
@if(!empty($cornerAnalysis))
@php
    $ca = $cornerAnalysis;
    $dec = fn(?float $v) => $v === null ? 'n.d.' : number_format($v, 1, ',', '');
@endphp
<div class="mt-4" id="fam-corner" data-testid="corner-analysis">
    <h2 class="fs-5 fw-semibold mb-1">Analisi corner <span class="text-muted fw-normal fs-6">· Sperimentale</span></h2>
    @if(empty($ca['available']))
        <p class="text-muted small mb-0" data-testid="corner-unavailable">Dati insufficienti per l'analisi dei corner di questa partita.</p>
    @else
        @php $f = $ca['features']; @endphp
        @include('matches.partials.market-summary', ['k' => 'corner', 'label' => 'corner attesi', 'muHome' => $ca['mu_home'], 'muAway' => $ca['mu_away'], 'muTotal' => $ca['expected_total'], 'dec' => $dec, 'scope' => $ca['scope'] ?? null,
            'rows' => collect($ca['over'])->map(fn ($p, $line) => ['over' => $p, 'under' => $ca['under'][$line]])->all()])
        <details class="rb-more mt-3" data-testid="corner-more"><summary>Tutte le linee e medie storiche</summary>
        <div class="row g-3 mt-1">
            <div class="col-12" data-testid="corner-over-under">
                <div class="card h-100">
                    <div class="card-header py-2 small fw-semibold">Over/Under corner totali</div>
                    <table class="table table-sm align-middle mb-0 text-center">
                        <thead class="table-light"><tr><th class="text-start ps-3">Linea</th><th>Over</th><th class="pe-3">Under</th></tr></thead>
                        <tbody>
                        @foreach($ca['over'] as $line => $p)
                            <tr data-line="{{ $line }}"><td class="text-start ps-3">{{ $line }}</td><td>{{ $pct($p * 100) }}{{ $fairSpan($p) }}</td><td class="pe-3">{{ $pct($ca['under'][$line] * 100) }}{{ $fairSpan($ca['under'][$line]) }}</td></tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
            @if(!empty($ca['team_lines']['home']) && !empty($ca['team_lines']['away']))
            <div class="col-12" data-testid="corner-team-lines">
                <div class="card">
                    <div class="card-header py-2 small fw-semibold">Over/Under corner per squadra</div>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0 text-center">
                            <thead class="table-light"><tr><th class="text-start ps-3">Squadra</th><th>Linea</th><th>Over</th><th class="pe-3">Under</th></tr></thead>
                            <tbody>
                            @foreach(['home' => $match->homeTeam->name, 'away' => $match->awayTeam->name] as $side => $teamName)
                                @foreach($ca['team_lines'][$side] as $line => $p)
                                    <tr data-team="{{ $side }}" data-line="{{ $line }}">
                                        <td class="text-start ps-3">{{ $loop->first ? $teamName : '' }}</td>
                                        <td>{{ $line }}</td>
                                        <td>{{ $pct($p['over'] * 100) }}{{ $fairSpan($p['over']) }}</td>
                                        <td class="pe-3">{{ $pct($p['under'] * 100) }}{{ $fairSpan($p['under']) }}</td>
                                    </tr>
                                @endforeach
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            @endif
            <div class="col-12" data-testid="corner-history">
                <div class="card">
                    <div class="card-header py-2 small fw-semibold">Medie storiche corner (ultime 10 partite)</div>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0 text-center">
                            <thead class="table-light"><tr><th class="text-start ps-3">Squadra</th><th>Fatti</th><th>Concessi</th><th class="pe-3">Partite con dati</th></tr></thead>
                            <tbody>
                                <tr data-team="home"><td class="text-start ps-3">{{ $match->homeTeam->name }}</td><td>{{ $dec($f['h_for10'] ?? null) }}</td><td>{{ $dec($f['h_ag10'] ?? null) }}</td><td class="pe-3">{{ $f['h_n10'] ?? 0 }}</td></tr>
                                <tr data-team="away"><td class="text-start ps-3">{{ $match->awayTeam->name }}</td><td>{{ $dec($f['a_for10'] ?? null) }}</td><td>{{ $dec($f['a_ag10'] ?? null) }}</td><td class="pe-3">{{ $f['a_n10'] ?? 0 }}</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
        </details>
        @if(min((int) ($f['h_n10'] ?? 0), (int) ($f['a_n10'] ?? 0)) < 5)
            <p class="text-muted small mt-2 mb-0" data-testid="corner-limited-history">Storico limitato: le medie si basano su meno di 5 partite con dati per almeno una delle due squadre, la stima è meno affidabile.</p>
        @endif
        <p class="text-muted small mt-2 mb-0">Modello sperimentale: stima statistica basata sullo storico dei corner, solo a scopo informativo.</p>
    @endif
</div>
@endif

{{-- Analisi tiri in porta — EXPERIMENTAL direct negative-binomial model (SotModelService, versioned artifact), independent home/away NB, totals by
     convolution. Derived live, not stored. Information only. Hidden when null (not pre-match / unsupported competition). --}}
@if(!empty($sotAnalysis))
@php
    $sa = $sotAnalysis;
    $sdec = fn(?float $v) => $v === null ? 'n.d.' : number_format($v, 1, ',', '');
@endphp
<div class="mt-4" id="fam-sot" data-testid="sot-analysis">
    <h2 class="fs-5 fw-semibold mb-1">Analisi tiri in porta <span class="text-muted fw-normal fs-6">· Sperimentale</span></h2>
    @if(empty($sa['available']))
        <p class="text-muted small mb-0" data-testid="sot-unavailable">Dati insufficienti per l'analisi dei tiri in porta di questa partita.</p>
    @else
        @php $sf = $sa['features']; $sLimited = min((int) ($sf['h_n10'] ?? 0), (int) ($sf['a_n10'] ?? 0)) < 5; @endphp
        @include('matches.partials.market-summary', ['k' => 'sot', 'label' => 'tiri in porta attesi', 'muHome' => $sa['mu_home'], 'muAway' => $sa['mu_away'], 'muTotal' => $sa['expected_total'], 'dec' => $sdec, 'scope' => $sa['scope'] ?? null, 'rows' => $sa['total_lines']])
        <details class="rb-more mt-3" data-testid="sot-more"><summary>Tutte le linee e medie storiche</summary>
        <div class="row g-3 mt-1">
            <div class="col-12" data-testid="sot-total-over-under">
                <div class="card h-100">
                    <div class="card-header py-2 small fw-semibold">Over/Under tiri in porta totali</div>
                    <table class="table table-sm align-middle mb-0 text-center">
                        <thead class="table-light"><tr><th class="text-start ps-3">Linea</th><th>Over</th><th class="pe-3">Under</th></tr></thead>
                        <tbody>
                        @foreach($sa['total_lines'] as $line => $p)
                            <tr data-line="{{ $line }}"><td class="text-start ps-3">{{ $line }}</td><td>{{ $pct($p['over'] * 100) }}{{ $fairSpan($p['over']) }}</td><td class="pe-3">{{ $pct($p['under'] * 100) }}{{ $fairSpan($p['under']) }}</td></tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="col-12" data-testid="sot-team-lines">
                <div class="card">
                    <div class="card-header py-2 small fw-semibold">Over/Under tiri in porta per squadra</div>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0 text-center">
                            <thead class="table-light">
                                <tr><th class="text-start ps-3" rowspan="2">Linea</th><th colspan="2">{{ $match->homeTeam->name }}</th><th colspan="2" class="pe-3">{{ $match->awayTeam->name }}</th></tr>
                                <tr><th>Over</th><th>Under</th><th>Over</th><th class="pe-3">Under</th></tr>
                            </thead>
                            <tbody>
                            @foreach($sa['team_lines']['home'] as $line => $h)
                                @php $aw = $sa['team_lines']['away'][$line]; @endphp
                                <tr data-line="{{ $line }}">
                                    <td class="text-start ps-3">{{ $line }}</td>
                                    <td data-sot-side="home" data-sot-dir="over">{{ $pct($h['over'] * 100) }}{{ $fairSpan($h['over']) }}</td>
                                    <td data-sot-side="home" data-sot-dir="under">{{ $pct($h['under'] * 100) }}{{ $fairSpan($h['under']) }}</td>
                                    <td data-sot-side="away" data-sot-dir="over">{{ $pct($aw['over'] * 100) }}{{ $fairSpan($aw['over']) }}</td>
                                    <td class="pe-3" data-sot-side="away" data-sot-dir="under">{{ $pct($aw['under'] * 100) }}{{ $fairSpan($aw['under']) }}</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <div class="col-12" data-testid="sot-history">
                <div class="card">
                    <div class="card-header py-2 small fw-semibold">Medie storiche tiri in porta (ultime 10 partite)</div>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0 text-center">
                            <thead class="table-light"><tr><th class="text-start ps-3">Squadra</th><th>Fatti</th><th>Concessi</th><th class="pe-3">Partite con dati</th></tr></thead>
                            <tbody>
                                <tr data-team="home"><td class="text-start ps-3">{{ $match->homeTeam->name }}</td><td>{{ $sdec($sf['h_tf10'] ?? null) }}</td><td>{{ $sdec($sf['h_ta10'] ?? null) }}</td><td class="pe-3">{{ $sf['h_n10'] ?? 0 }}</td></tr>
                                <tr data-team="away"><td class="text-start ps-3">{{ $match->awayTeam->name }}</td><td>{{ $sdec($sf['a_tf10'] ?? null) }}</td><td>{{ $sdec($sf['a_ta10'] ?? null) }}</td><td class="pe-3">{{ $sf['a_n10'] ?? 0 }}</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
        </details>
        @if($sLimited)
            <p class="text-muted small mt-2 mb-0" data-testid="sot-limited-history">Storico limitato: le medie si basano su meno di 5 partite con dati per almeno una delle due squadre, la stima è meno affidabile.</p>
        @endif
        <p class="text-muted small mt-2 mb-0" data-testid="sot-note">Modello sperimentale, solo a scopo informativo: le probabilità sono stime statistiche. Le quote eque derivano dalle probabilità del modello e non sono quote bookmaker.</p>
    @endif
</div>
@endif

{{-- Analisi falli — EXPERIMENTAL direct negative-binomial model (FoulsModelService, versioned artifact), independent home/away NB, totals by
     convolution. Derived live, not stored. Information only. Hidden when null (not pre-match / unsupported competition). --}}
@if(!empty($foulsAnalysis))
@php
    $fa = $foulsAnalysis;
    $fdec = fn(?float $v) => $v === null ? 'n.d.' : number_format($v, 1, ',', '');
@endphp
<div class="mt-4" id="fam-fouls" data-testid="fouls-analysis">
    <h2 class="fs-5 fw-semibold mb-1">Analisi falli <span class="text-muted fw-normal fs-6">· Sperimentale</span></h2>
    @if(empty($fa['available']))
        <p class="text-muted small mb-0" data-testid="fouls-unavailable">Dati insufficienti per l'analisi dei falli di questa partita.</p>
    @else
        @php $fh = $fa['history']; $fLimited = min((int) $fh['home_team']['matches_10'], (int) $fh['away_team']['matches_10']) < 5; @endphp
        @include('matches.partials.market-summary', ['k' => 'fouls', 'label' => 'falli attesi', 'muHome' => $fa['mu_home'], 'muAway' => $fa['mu_away'], 'muTotal' => $fa['expected_total'], 'dec' => $fdec, 'scope' => $fa['scope'] ?? null, 'rows' => $fa['total_lines']])
        <details class="rb-more mt-3" data-testid="fouls-more"><summary>Tutte le linee e medie storiche</summary>
        <div class="row g-3 mt-1">
            <div class="col-12" data-testid="fouls-total-over-under">
                <div class="card h-100">
                    <div class="card-header py-2 small fw-semibold">Over/Under falli totali</div>
                    <table class="table table-sm align-middle mb-0 text-center">
                        <thead class="table-light"><tr><th class="text-start ps-3">Linea</th><th>Over</th><th class="pe-3">Under</th></tr></thead>
                        <tbody>
                        @foreach($fa['total_lines'] as $line => $p)
                            <tr data-line="{{ $line }}"><td class="text-start ps-3">{{ $line }}</td><td>{{ $pct($p['over'] * 100) }}{{ $fairSpan($p['over']) }}</td><td class="pe-3">{{ $pct($p['under'] * 100) }}{{ $fairSpan($p['under']) }}</td></tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="col-12" data-testid="fouls-team-lines">
                <div class="card">
                    <div class="card-header py-2 small fw-semibold">Over/Under falli per squadra</div>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0 text-center">
                            <thead class="table-light">
                                <tr><th class="text-start ps-3" rowspan="2">Linea</th><th colspan="2">{{ $match->homeTeam->name }}</th><th colspan="2" class="pe-3">{{ $match->awayTeam->name }}</th></tr>
                                <tr><th>Over</th><th>Under</th><th>Over</th><th class="pe-3">Under</th></tr>
                            </thead>
                            <tbody>
                            @foreach($fa['team_lines']['home'] as $line => $h)
                                @php $aw = $fa['team_lines']['away'][$line]; @endphp
                                <tr data-line="{{ $line }}">
                                    <td class="text-start ps-3">{{ $line }}</td>
                                    <td data-fouls-side="home" data-fouls-dir="over">{{ $pct($h['over'] * 100) }}{{ $fairSpan($h['over']) }}</td>
                                    <td data-fouls-side="home" data-fouls-dir="under">{{ $pct($h['under'] * 100) }}{{ $fairSpan($h['under']) }}</td>
                                    <td data-fouls-side="away" data-fouls-dir="over">{{ $pct($aw['over'] * 100) }}{{ $fairSpan($aw['over']) }}</td>
                                    <td class="pe-3" data-fouls-side="away" data-fouls-dir="under">{{ $pct($aw['under'] * 100) }}{{ $fairSpan($aw['under']) }}</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <div class="col-12" data-testid="fouls-history">
                <div class="card">
                    <div class="card-header py-2 small fw-semibold">Medie storiche falli (ultime 5 e 10 partite)</div>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0 text-center">
                            <thead class="table-light">
                                <tr><th class="text-start ps-3" rowspan="2">Squadra</th><th colspan="3">Ultime 5</th><th colspan="3" class="pe-3">Ultime 10</th></tr>
                                <tr><th>Commessi</th><th>Subiti</th><th>Partite con dati</th><th>Commessi</th><th>Subiti</th><th class="pe-3">Partite con dati</th></tr>
                            </thead>
                            <tbody>
                            @foreach(['home' => 'home_team', 'away' => 'away_team'] as $fSide => $fKey)
                                @php $ft = $fh[$fKey]; @endphp
                                <tr data-team="{{ $fSide }}"><td class="text-start ps-3">{{ $fSide === 'home' ? $match->homeTeam->name : $match->awayTeam->name }}</td><td>{{ $fdec($ft['committed_5']) }}</td><td>{{ $fdec($ft['suffered_5']) }}</td><td>{{ $ft['matches_5'] }}</td><td>{{ $fdec($ft['committed_10']) }}</td><td>{{ $fdec($ft['suffered_10']) }}</td><td class="pe-3">{{ $ft['matches_10'] }}</td></tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
        </details>
        <p class="text-muted small mt-2 mb-0" data-testid="fouls-league-mean">Media della competizione in stagione (partite con dati: {{ $fh['league']['matches'] }}): casa {{ $fdec($fh['league']['home_mean']) }}, trasferta {{ $fdec($fh['league']['away_mean']) }}.</p>
        @if($fLimited)
            <p class="text-muted small mt-2 mb-0" data-testid="fouls-limited-history">Storico limitato: le medie si basano su meno di 5 partite con dati per almeno una delle due squadre, la stima è meno affidabile.</p>
        @endif
        <p class="text-muted small mt-2 mb-0" data-testid="fouls-note">Modello sperimentale, solo a scopo informativo: le probabilità sono stime statistiche. Le quote eque derivano dalle probabilità del modello e non sono quote bookmaker.</p>
    @endif
</div>
@endif

{{-- Analisi cartellini gialli — EXPERIMENTAL Poisson-regression mean + binomial (under-dispersed) distribution (YellowsModelService, versioned artifact),
     independent home/away, totals by exact convolution. Player yellow cards only (no staff, reds or booking points). Derived live, not stored.
     Information only. Hidden when null (not pre-match / unsupported competition). --}}
@if(!empty($yellowsAnalysis))
@php
    $ya = $yellowsAnalysis;
    $ydec = fn(?float $v) => $v === null ? 'n.d.' : number_format($v, 1, ',', '');
@endphp
<div class="mt-4" id="fam-yellows" data-testid="yellows-analysis">
    <h2 class="fs-5 fw-semibold mb-1">Analisi cartellini gialli <span class="text-muted fw-normal fs-6">· Sperimentale</span></h2>
    <p class="small text-muted mb-2" data-testid="yellows-scope">Ammonizioni (cartellini gialli) ai giocatori: non sono inclusi cartellini allo staff, cartellini rossi e punti ammonizione.</p>
    @if(empty($ya['available']))
        <p class="text-muted small mb-0" data-testid="yellows-unavailable">Dati insufficienti per l'analisi dei cartellini gialli di questa partita.</p>
    @else
        @php
            $yh = $ya['history'];
            $yLimited = min((int) $yh['home_team']['matches_10'], (int) $yh['away_team']['matches_10']) < 5;
            $yExcluded = (int) ($yh['home_team']['excluded_10']['disputed'] ?? 0) + (int) ($yh['home_team']['excluded_10']['missing'] ?? 0)
                + (int) ($yh['away_team']['excluded_10']['disputed'] ?? 0) + (int) ($yh['away_team']['excluded_10']['missing'] ?? 0);
        @endphp
        @include('matches.partials.market-summary', ['k' => 'yellows', 'label' => 'gialli attesi', 'muHome' => $ya['mu_home'], 'muAway' => $ya['mu_away'], 'muTotal' => $ya['expected_total'], 'dec' => $ydec, 'scope' => $ya['scope'] ?? null, 'rows' => $ya['total_lines']])
        <details class="rb-more mt-3" data-testid="yellows-more"><summary>Tutte le linee e medie storiche</summary>
        <div class="row g-3 mt-1">
            <div class="col-12" data-testid="yellows-total-over-under">
                <div class="card h-100">
                    <div class="card-header py-2 small fw-semibold">Over/Under gialli totali</div>
                    <table class="table table-sm align-middle mb-0 text-center">
                        <thead class="table-light"><tr><th class="text-start ps-3">Linea</th><th>Over</th><th class="pe-3">Under</th></tr></thead>
                        <tbody>
                        @foreach($ya['total_lines'] as $line => $p)
                            <tr data-line="{{ $line }}"><td class="text-start ps-3">{{ $line }}</td><td>{{ $pct($p['over'] * 100) }}{{ $fairSpan($p['over']) }}</td><td class="pe-3">{{ $pct($p['under'] * 100) }}{{ $fairSpan($p['under']) }}</td></tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="col-12" data-testid="yellows-team-lines">
                <div class="card">
                    <div class="card-header py-2 small fw-semibold">Over/Under gialli per squadra</div>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0 text-center">
                            <thead class="table-light">
                                <tr><th class="text-start ps-3" rowspan="2">Linea</th><th colspan="2">{{ $match->homeTeam->name }}</th><th colspan="2" class="pe-3">{{ $match->awayTeam->name }}</th></tr>
                                <tr><th>Over</th><th>Under</th><th>Over</th><th class="pe-3">Under</th></tr>
                            </thead>
                            <tbody>
                            @foreach($ya['team_lines']['home'] as $line => $h)
                                @php $aw = $ya['team_lines']['away'][$line]; @endphp
                                <tr data-line="{{ $line }}">
                                    <td class="text-start ps-3">{{ $line }}</td>
                                    <td data-yellows-side="home" data-yellows-dir="over">{{ $pct($h['over'] * 100) }}{{ $fairSpan($h['over']) }}</td>
                                    <td data-yellows-side="home" data-yellows-dir="under">{{ $pct($h['under'] * 100) }}{{ $fairSpan($h['under']) }}</td>
                                    <td data-yellows-side="away" data-yellows-dir="over">{{ $pct($aw['over'] * 100) }}{{ $fairSpan($aw['over']) }}</td>
                                    <td class="pe-3" data-yellows-side="away" data-yellows-dir="under">{{ $pct($aw['under'] * 100) }}{{ $fairSpan($aw['under']) }}</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <div class="col-12" data-testid="yellows-history">
                <div class="card">
                    <div class="card-header py-2 small fw-semibold">Medie storiche cartellini gialli e falli (ultime 5 e 10 partite)</div>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0 text-center">
                            <thead class="table-light">
                                <tr><th class="text-start ps-3">Squadra</th><th>Finestra</th><th>Gialli ricevuti</th><th>Gialli provocati</th><th>Partite con gialli validi</th><th>Falli commessi</th><th>Falli subiti</th><th class="pe-3">Partite con falli</th></tr>
                            </thead>
                            <tbody>
                            @foreach(['home' => 'home_team', 'away' => 'away_team'] as $ySide => $yKey)
                                @php $yt = $yh[$yKey]; $yName = $ySide === 'home' ? $match->homeTeam->name : $match->awayTeam->name; @endphp
                                <tr data-team="{{ $ySide }}" data-window="5"><td class="text-start ps-3">{{ $yName }}</td><td>Ultime 5</td><td>{{ $ydec($yt['received_5']) }}</td><td>{{ $ydec($yt['provoked_5']) }}</td><td>{{ $yt['matches_5'] }}</td><td>{{ $ydec($yt['fouls_committed_5']) }}</td><td>{{ $ydec($yt['fouls_suffered_5']) }}</td><td class="pe-3">{{ $yt['fouls_matches_5'] ?? 'n.d.' }}</td></tr>
                                <tr data-team="{{ $ySide }}" data-window="10"><td class="text-start ps-3">{{ $yName }}</td><td>Ultime 10</td><td>{{ $ydec($yt['received_10']) }}</td><td>{{ $ydec($yt['provoked_10']) }}</td><td>{{ $yt['matches_10'] }}</td><td>{{ $ydec($yt['fouls_committed_10']) }}</td><td>{{ $ydec($yt['fouls_suffered_10']) }}</td><td class="pe-3">{{ $yt['fouls_matches_10'] ?? 'n.d.' }}</td></tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
        </details>
        <p class="text-muted small mt-2 mb-0" data-testid="yellows-league-mean">Media della competizione in stagione (partite con gialli validi: {{ $yh['league']['matches'] }}): casa {{ $ydec($yh['league']['home_mean']) }}, trasferta {{ $ydec($yh['league']['away_mean']) }}.</p>
        @if($yLimited)
            <p class="text-muted small mt-2 mb-0" data-testid="yellows-limited-history">Storico limitato: le medie si basano su meno di 5 partite con gialli validi per almeno una delle due squadre, la stima è meno affidabile.</p>
        @endif
        @if($yExcluded > 0)
            <p class="text-muted small mt-2 mb-0" data-testid="yellows-excluded">Nelle ultime 10 partite delle due squadre {{ $yExcluded }} partite sono escluse perché con dati dei cartellini dubbi o mancanti.</p>
        @endif
        <p class="text-muted small mt-2 mb-0" data-testid="yellows-note">Modello sperimentale, solo a scopo informativo: considera i gialli attribuiti ai giocatori (esclusi cartellini allo staff, rossi e punti ammonizione) e le probabilità sono stime statistiche. Le quote eque derivano dalle probabilità del modello e non sono quote bookmaker.</p>
    @endif
</div>
@endif

<!-- Quote bookmaker: from here on, bookmaker data (tab "Quote e Valore") -->
</div>{{-- /pane analisi --}}
<div class="rb-pane" data-pane="quote">
{{-- Mercato 1X2 (Odds V1) — raw market information only. Certified pre-match snapshots,
     latest per bookmaker. NOT a value signal: no edge/ROI/stake/recommendation here. --}}
<div class="mt-4" id="mercato-1x2" data-testid="market-1x2">
    <h2 class="fs-5 fw-semibold mb-3">Mercato 1X2
        @if($matchViewMode !== 'pre_match')<span class="text-muted small fw-normal">(ultimo snapshot pre-match, dato storico)</span>@endif
    </h2>
    @if(empty($marketOdds['bookmakers']))
        <p class="text-muted">Quote di mercato non ancora disponibili.</p>
    @else
        @php
            $mk = $marketOdds;
            $fmtOdd = fn(float $o) => number_format($o, 2);
            $bestLabels = ['home' => '1', 'draw' => 'X', 'away' => '2'];
        @endphp
        <div class="card">
            <details data-testid="market-1x2-bookmakers">
            <summary class="small text-muted px-3 py-2">Quote per bookmaker ({{ count($mk['bookmakers']) }} bookmaker, 1X2 pre-match)</summary>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-3">Bookmaker</th>
                            <th class="text-end">1</th>
                            <th class="text-end">X</th>
                            <th class="text-end">2</th>
                            <th class="text-end pe-3">Aggiornamento</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($mk['bookmakers'] as $b)
                        <tr data-bookmaker="{{ $b['bookmaker_id'] }}">
                            <td class="ps-3">{{ $b['name'] }}
                                <span class="text-muted small" title="Overround grezzo: somma(1/quota) - 1">· overround {{ number_format($b['overround'] * 100, 1) }}%</span>
                            </td>
                            <td class="text-end">{{ $fmtOdd($b['home']) }}</td>
                            <td class="text-end">{{ $fmtOdd($b['draw']) }}</td>
                            <td class="text-end">{{ $fmtOdd($b['away']) }}</td>
                            <td class="text-end pe-3 text-muted small">
                                {{ ($b['provider_updated_at'] ?? $b['fetched_at'])->copy()->setTimezone('Europe/Rome')->format('d/m H:i') }}
                                @if($b['provider_updated_at'] !== null)<span title="rilevato {{ $b['fetched_at']->copy()->setTimezone('Europe/Rome')->format('d/m H:i') }}">(provider)</span>@endif
                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            </details>
            <div class="card-body border-top small" data-testid="market-best">
                <div class="fw-semibold mb-1">Migliore quota disponibile <span class="text-muted fw-normal">(informazione di mercato, non un segnale value)</span></div>
                <div class="row g-2">
                    @foreach($bestLabels as $key => $label)
                    <div class="col-4" data-best="{{ $key }}">
                        {{ $label }}:
                        @if($mk['best'][$key] !== null)
                            <strong>{{ $fmtOdd($mk['best'][$key]['odd']) }}</strong>
                            <span class="text-muted">{{ implode(', ', $mk['best'][$key]['bookmakers']) }}</span>
                        @else
                            –
                        @endif
                    </div>
                    @endforeach
                </div>
                @if($publicPrediction !== null)
                <div class="fw-semibold mt-3 mb-1">Robetting <span class="text-muted fw-normal">(Candidate47, probabilità e quota equa)</span></div>
                <div class="row g-2" data-testid="market-robetting">
                    @foreach([['1', $publicPrediction['probability_home'], $publicPrediction['fair_odds_home']], ['X', $publicPrediction['probability_draw'], $publicPrediction['fair_odds_draw']], ['2', $publicPrediction['probability_away'], $publicPrediction['fair_odds_away']]] as [$lbl, $prob, $fair])
                    <div class="col-4">{{ $lbl }}: <strong>{{ number_format($prob * 100, 1) }}%</strong> <span class="text-muted">quota equa {{ $fair !== null ? number_format($fair, 2) : '–' }}</span></div>
                    @endforeach
                </div>
                @endif
            </div>
            @if(!empty($marketComparison))
            @php $mc = $marketComparison; @endphp
            <div class="card-body border-top small" data-testid="market-comparison">
                <div class="fw-semibold mb-1">Confronto Robetting vs mercato
                    <span class="badge text-bg-secondary fw-normal">diagnostica</span>
                </div>
                <div class="text-muted mb-2">
                    @if($mc['source'] === 'official')
                        Prediction ufficiale del {{ $mc['generated_at']->copy()->setTimezone('Europe/Rome')->format('d/m/Y H:i') }}; mercato al momento della prediction
                    @else
                        Mercato attuale
                    @endif
                    · consenso fair (mediana su {{ $mc['bookmaker_count'] }} bookmaker, ultima quota {{ $mc['latest_fetched_at']->copy()->setTimezone('Europe/Rome')->format('d/m H:i') }})
                </div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-2">
                        <thead class="table-light">
                            <tr>
                                <th>Esito</th>
                                <th class="text-end">P Robetting</th>
                                <th class="text-end">P mercato fair</th>
                                <th class="text-end">Differenza</th>
                                <th class="text-end">Miglior quota</th>
                                <th class="text-end">EV teorico</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach(['home' => '1', 'draw' => 'X', 'away' => '2'] as $key => $lbl)
                            @php $r = $mc['rows'][$key]; @endphp
                            <tr data-outcome="{{ $key }}">
                                <td>{{ $lbl }}</td>
                                <td class="text-end">{{ number_format($r['model_probability'] * 100, 1) }}%</td>
                                <td class="text-end">{{ number_format($r['market_fair_probability'] * 100, 1) }}%</td>
                                <td class="text-end">{{ sprintf('%+.1f', $r['probability_edge'] * 100) }} pp</td>
                                <td class="text-end">{{ $r['best_odd'] !== null ? number_format($r['best_odd'], 2) : '–' }}
                                    <span class="text-muted">{{ implode(', ', $r['best_bookmakers']) }}</span></td>
                                <td class="text-end">{{ $r['theoretical_ev'] !== null ? sprintf('%+.1f', $r['theoretical_ev'] * 100) . '%' : '–' }}</td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="text-muted">Dati diagnostici, non raccomandazione di scommessa.</div>
            </div>
            @endif
        </div>
    @endif
</div>

{{-- Confronto GOAL Robetting vs bookmaker — diagnostic only (GoalMarketComparator::compare, as of now()).
     Summary (Over/Under 2.5 and 3.5, BTTS) first, every other quoted market in "Tutti i mercati".
     No recommendation, stake or EV threshold: quotes are stored observations, not live prices. --}}
@if(!empty($goalComparison))
@php
    $gc = $goalComparison;
    $gcRows = array_values(array_filter($gc['markets'], fn($e) => $e['status'] === 'ok'));
    $gcRome = fn($t) => $t->copy()->setTimezone('Europe/Rome');
@endphp
<div class="mt-4" id="confronto-bookmaker" data-testid="goal-comparison">
    <h2 class="fs-5 fw-semibold mb-3">Confronto GOAL con bookmaker</h2>
    @if(count($gcRows) === 0)
        <p class="text-muted small mb-0" data-testid="goal-comparison-empty">
            @if($goalOddsInScope ?? true)
                Quote GOAL dei bookmaker non ancora disponibili per questa partita.
            @else
                Le quote GOAL dei bookmaker non sono raccolte per questa competizione.
            @endif
        </p>
    @else
    @php
        $gcAllSections = [
            'total_goals'     => 'Gol totali',
            'btts'            => 'Entrambe segnano (BTTS)',
            'team_goals_home' => 'Team Goals · ' . $match->homeTeam->name,
            'team_goals_away' => 'Team Goals · ' . $match->awayTeam->name,
        ];
        $gcSummarySections = array_intersect_key($gcAllSections, ['total_goals' => 1, 'btts' => 1]);
        $gcSummary = array_values(array_filter($gcRows, fn($e) =>
            ($e['market'] === 'btts')
            || ($e['market'] === 'total_goals' && in_array(number_format($e['line'], 1), ['2.5', '3.5'], true))));
        $gcLabel = fn($e) => match ($e['selection']) {
            'over'  => 'Over ' . number_format($e['line'], 1),
            'under' => 'Under ' . number_format($e['line'], 1),
            'yes'   => 'Sì',
            'no'    => 'No',
        };
        $gcLatest = collect($gcRows)->map(fn($e) => $e['latest_fetched_at'])->max();
        $gcOldest = collect($gcRows)->map(fn($e) => $e['oldest_fetched_at'])->min();
        $gcMinBm  = collect($gcRows)->min('bookmaker_count');
        $gcMaxBm  = collect($gcRows)->max('bookmaker_count');
    @endphp
    <div class="card">
        <div data-testid="goal-comparison-summary">
            @if(count($gcSummary) > 0)
            @include('matches.partials.goal-comparison-table', ['rows' => $gcSummary, 'sections' => $gcSummarySections, 'detail' => false, 'label' => $gcLabel, 'pct' => $pct, 'rome' => $gcRome])
            @else
            <p class="text-muted small p-3 mb-0">Nessuna quota per Over/Under 2.5, 3.5 e BTTS: gli altri mercati quotati sono in «Tutti i mercati».</p>
            @endif
        </div>
        <details class="border-top" data-testid="goal-comparison-all">
            <summary class="px-3 py-2 small fw-semibold">Tutti i mercati <span class="text-muted fw-normal">({{ count($gcRows) }} selezioni quotate: consenso, quota equa, bookmaker e orario)</span></summary>
            @include('matches.partials.goal-comparison-table', ['rows' => $gcRows, 'sections' => $gcAllSections, 'detail' => true, 'label' => $gcLabel, 'pct' => $pct, 'rome' => $gcRome])
        </details>
        <div class="card-body border-top small text-muted" data-testid="goal-comparison-meta">
            Bookmaker per mercato: {{ $gcMinBm === $gcMaxBm ? $gcMaxBm : $gcMinBm . '–' . $gcMaxBm }}.
            Quote rilevate
            @if($gcLatest->eq($gcOldest))
                il {{ $gcRome($gcLatest)->format('d/m H:i') }}
            @else
                tra il {{ $gcRome($gcOldest)->format('d/m H:i') }} e il {{ $gcRome($gcLatest)->format('d/m H:i') }}
            @endif
            (ora di Roma; ultima rilevazione {{ $gcRome($gcLatest)->locale('it')->diffForHumans() }}).
            Sono osservazioni salvate, non quote in tempo reale: potrebbero essere cambiate o non più disponibili.
            Confronto diagnostico, non un consiglio di scommessa.
        </div>
    </div>
    @endif
</div>
@endif

</div>{{-- /pane quote --}}
{{-- Step 1C.1 — B/C/D (real match data: statistics/events/lineups) belong
     semantically to the played match, never to a pre-match preview. Data/
     queries unchanged — only not rendered for 'pre_match'. --}}
@unless($matchViewMode === 'pre_match')
<div class="rb-pane is-active" data-pane="analisi">

{{-- B. Match statistics --}}
<div class="mt-4">
    <h2 class="fs-5 fw-semibold mb-3">Statistiche match</h2>
    @if($matchStatistic === null)
        @if(in_array($match->status, ['finished', 'live'], true))
        <p class="text-muted">Statistiche in aggiornamento.</p>
        @else
        <p class="text-muted">Statistiche non disponibili per questa partita.</p>
        @endif
    @else
    @php
        $rows = [
            ['label' => 'Tiri',              'home' => $matchStatistic->home_shots,           'away' => $matchStatistic->away_shots],
            ['label' => 'Tiri in porta',     'home' => $matchStatistic->home_shots_on_target, 'away' => $matchStatistic->away_shots_on_target],
            ['label' => 'Corner',            'home' => $matchStatistic->home_corners,         'away' => $matchStatistic->away_corners],
            ['label' => 'Falli',             'home' => $matchStatistic->home_fouls,           'away' => $matchStatistic->away_fouls],
            ['label' => 'Cartellini gialli', 'home' => $matchStatistic->home_yellow_cards,    'away' => $matchStatistic->away_yellow_cards],
            ['label' => 'Cartellini rossi',  'home' => $matchStatistic->home_red_cards,       'away' => $matchStatistic->away_red_cards],
        ];
    @endphp
    <div class="card">
        <div class="table-responsive">
            <table class="table table-sm mb-0 text-center align-middle">
                <thead class="table-light">
                    <tr>
                        <th class="text-start ps-3">&nbsp;</th>
                        <th>Casa</th>
                        <th>Trasferta</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($rows as $row)
                    <tr>
                        <td class="text-start ps-3 text-muted">{{ $row['label'] }}</td>
                        <td>{{ $row['home'] ?? '–' }}</td>
                        <td>{{ $row['away'] ?? '–' }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
    @endif
</div>

{{-- C. Match Events --}}
@if($matchEvents->isNotEmpty())
<div class="mt-4">
    <h2 class="fs-5 fw-semibold mb-3">Eventi partita</h2>
    <div class="card">
        <div class="card-body p-0">
            @foreach($matchEvents as $event)
            @php
                $isHome    = $event->team_id === $match->home_team_id;
                $minLabel  = ($event->minute_label ?? $event->minute) . "'";
                $eventIcon = match($event->event_type) {
                    'goal'           => '<span class="badge bg-success">GOL</span>',
                    'own_goal'       => '<span class="badge bg-secondary">AUTOGOL</span>',
                    'missed_penalty' => '<span class="badge bg-secondary">RIG. SBAG.</span>',
                    'yellow_card'    => '<span class="badge bg-warning text-dark">&#9646;</span>',
                    'yellow_red_card'=> '<span class="badge bg-warning text-dark">&#9646;</span><span class="badge bg-danger ms-1">&#9646;</span>',
                    'red_card'       => '<span class="badge bg-danger">&#9646;</span>',
                    'substitution'   => '<span class="text-muted small">&#8593;&#8595;</span>',
                    'var'            => '<span class="badge bg-info text-dark">VAR</span>',
                    default          => '',
                };
            @endphp
            <div class="d-flex align-items-center px-2 py-1 {{ !$loop->last ? 'border-bottom' : '' }}">
                {{-- Home side --}}
                <div class="flex-fill text-end pe-2 small">
                    @if($isHome)
                        @if($event->event_type === 'goal')
                            {!! $eventIcon !!}
                            <span class="fw-semibold">{{ $event->player_name ?? '–' }}</span>
                            @if($event->related_player_name)
                                <span class="text-muted">({{ $event->related_player_name }})</span>
                            @endif
                        @elseif($event->event_type === 'substitution')
                            <span class="text-success small">&#8593; {{ $event->related_player_name ?? '–' }}</span>
                            <span class="text-danger small ms-1">&#8595; {{ $event->player_name ?? '–' }}</span>
                        @elseif($event->event_type === 'own_goal')
                            {!! $eventIcon !!} {{ $event->player_name ?? '–' }}
                        @elseif($event->event_type === 'missed_penalty')
                            {!! $eventIcon !!} {{ $event->player_name ?? '–' }}
                        @elseif($event->event_type === 'var')
                            {!! $eventIcon !!}
                            @if(!empty($event->detail['api_detail']))
                                <span class="text-muted small">{{ $event->detail['api_detail'] }}</span>
                            @endif
                        @else
                            {!! $eventIcon !!} {{ $event->player_name ?? '–' }}
                        @endif
                    @endif
                </div>
                {{-- Minute --}}
                <div class="text-muted small text-center fw-semibold" style="width:48px;flex-shrink:0">{{ $minLabel }}</div>
                {{-- Away side --}}
                <div class="flex-fill text-start ps-2 small">
                    @if(!$isHome)
                        @if($event->event_type === 'goal')
                            {!! $eventIcon !!}
                            <span class="fw-semibold">{{ $event->player_name ?? '–' }}</span>
                            @if($event->related_player_name)
                                <span class="text-muted">({{ $event->related_player_name }})</span>
                            @endif
                        @elseif($event->event_type === 'substitution')
                            <span class="text-success small">&#8593; {{ $event->related_player_name ?? '–' }}</span>
                            <span class="text-danger small ms-1">&#8595; {{ $event->player_name ?? '–' }}</span>
                        @elseif($event->event_type === 'own_goal')
                            {!! $eventIcon !!} {{ $event->player_name ?? '–' }}
                        @elseif($event->event_type === 'missed_penalty')
                            {!! $eventIcon !!} {{ $event->player_name ?? '–' }}
                        @elseif($event->event_type === 'var')
                            {!! $eventIcon !!}
                            @if(!empty($event->detail['api_detail']))
                                <span class="text-muted small">{{ $event->detail['api_detail'] }}</span>
                            @endif
                        @else
                            {!! $eventIcon !!} {{ $event->player_name ?? '–' }}
                        @endif
                    @endif
                </div>
            </div>
            @endforeach
        </div>
    </div>
</div>
@endif

{{-- D. Formazioni --}}
@if($lineups->isNotEmpty())
<div class="mt-4">
    <h2 class="fs-5 fw-semibold mb-3">Formazioni</h2>
    <div class="row g-3">
        @foreach([$match->home_team_id, $match->away_team_id] as $teamId)
        @php
            $isHome   = $teamId === $match->home_team_id;
            $teamName = $isHome ? $match->homeTeam->name : $match->awayTeam->name;
            $lineup   = $lineups->get($teamId);
            $starters = $lineup
                ? $lineup->players->where('is_starter', true)->sortBy(fn($p) => $p->shirt_number ?? PHP_INT_MAX)->values()
                : collect();
            $bench    = $lineup
                ? $lineup->players->where('is_starter', false)->sortBy(fn($p) => $p->shirt_number ?? PHP_INT_MAX)->values()
                : collect();
        @endphp
        <div class="col-md-6">
            <div class="card h-100">
                <div class="card-body p-3">
                    @if($lineup === null)
                        <div class="fw-semibold mb-1">{{ $teamName }}</div>
                        <p class="text-muted small mb-0">Formazione non ancora disponibile.</p>
                    @else
                        <div class="mb-1">
                            <span class="fw-semibold">{{ $teamName }}</span>
                            @if($lineup->formation)
                                <span class="badge bg-secondary ms-2">{{ $lineup->formation }}</span>
                            @endif
                        </div>
                        @if($lineup->coach_name)
                            <div class="text-muted small mb-2">Allenatore: {{ $lineup->coach_name }}</div>
                        @endif

                        @php
                            $gridStarters = $starters->filter(function($p) {
                                if (empty($p->grid) || !str_contains($p->grid, ':')) { return false; }
                                [$gr, $gc] = explode(':', $p->grid, 2);
                                return is_numeric($gr) && is_numeric($gc) && (int)$gr > 0 && (int)$gc > 0;
                            });

                            if ($gridStarters->isNotEmpty()) {
                                $parsedGrid = $gridStarters->map(function($p) {
                                    [$gr, $gc] = explode(':', $p->grid, 2);
                                    $parts = explode(' ', trim($p->player_name));
                                    $sn    = count($parts) > 1 ? end($parts) : $parts[0];
                                    $sn    = mb_strlen($sn) > 8 ? mb_substr($sn, 0, 7) . '.' : $sn;
                                    $lbl   = $p->shirt_number ?? implode('', array_map(
                                        fn($w) => mb_strtoupper(mb_substr($w, 0, 1)),
                                        array_filter(explode(' ', trim($p->player_name)))
                                    ));
                                    return ['player' => $p, 'row' => (int)$gr, 'col' => (int)$gc, 'shortName' => $sn, 'label' => (string)$lbl];
                                })->values();

                                $Rmax    = $parsedGrid->max('row');
                                $rowNr   = $parsedGrid->groupBy('row')->map(fn($g) => $g->max('col'));
                                $pitched = $parsedGrid->map(function($pd) use ($Rmax, $rowNr) {
                                    $Nr = $rowNr[$pd['row']];
                                    return array_merge($pd, [
                                        'x' => round($pd['col'] / ($Nr + 1) * 100, 1),
                                        'y' => round(($Rmax - $pd['row'] + 1) / ($Rmax + 1) * 100, 1),
                                    ]);
                                });
                                $hasPitch = true;
                            } else {
                                $hasPitch = false;
                                $pitched  = collect();
                            }
                        @endphp

                        @if($hasPitch)
                        <div class="lineup-pitch" style="position:relative;width:100%;aspect-ratio:3/4;background:#2d6a4f;border:2px solid rgba(255,255,255,0.6);border-radius:6px;overflow:hidden;margin-top:8px;margin-bottom:10px">
                            <svg style="position:absolute;inset:0;width:100%;height:100%" viewBox="0 0 300 400" preserveAspectRatio="none" aria-hidden="true">
                                <line x1="0" y1="200" x2="300" y2="200" stroke="rgba(255,255,255,0.4)" stroke-width="1.5"/>
                                <circle cx="150" cy="200" r="38" fill="none" stroke="rgba(255,255,255,0.4)" stroke-width="1.5"/>
                                <circle cx="150" cy="200" r="3" fill="rgba(255,255,255,0.45)"/>
                                <rect x="80" y="0" width="140" height="64" fill="none" stroke="rgba(255,255,255,0.35)" stroke-width="1.5"/>
                                <rect x="80" y="336" width="140" height="64" fill="none" stroke="rgba(255,255,255,0.35)" stroke-width="1.5"/>
                                <rect x="110" y="0" width="80" height="26" fill="none" stroke="rgba(255,255,255,0.25)" stroke-width="1"/>
                                <rect x="110" y="374" width="80" height="26" fill="none" stroke="rgba(255,255,255,0.25)" stroke-width="1"/>
                            </svg>
                            @foreach($pitched as $pd)
                            <div style="position:absolute;left:{{ $pd['x'] }}%;top:{{ $pd['y'] }}%;transform:translate(-50%,-50%);text-align:center;width:40px;z-index:1"
                                 title="{{ $pd['player']->player_name }}">
                                <div style="width:26px;height:26px;background:#fff;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:10px;font-weight:700;color:#1a1a1a;margin:0 auto;line-height:1">{{ $pd['label'] }}</div>
                                <div style="font-size:8px;color:#fff;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:40px;margin-top:1px;text-shadow:0 1px 2px rgba(0,0,0,0.85)">{{ $pd['shortName'] }}</div>
                            </div>
                            @endforeach
                        </div>
                        @endif

                        @if($starters->isNotEmpty())
                        <div class="small fw-semibold text-uppercase text-muted mt-2 mb-1">Titolari</div>
                        <table class="table table-sm table-borderless mb-0">
                            <tbody>
                                @foreach($starters as $player)
                                <tr>
                                    <td class="text-muted ps-0 text-end pe-2" style="width:28px">{{ $player->shirt_number ?? '–' }}</td>
                                    <td class="px-1">{{ $player->player_name }}</td>
                                    <td class="text-muted pe-0 text-end">{{ $player->position ?? '–' }}</td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                        @endif

                        @if($bench->isNotEmpty())
                        <div class="small fw-semibold text-uppercase text-muted mt-3 mb-1">Panchina</div>
                        <table class="table table-sm table-borderless mb-0">
                            <tbody>
                                @foreach($bench as $player)
                                <tr>
                                    <td class="text-muted ps-0 text-end pe-2" style="width:28px">{{ $player->shirt_number ?? '–' }}</td>
                                    <td class="px-1">{{ $player->player_name }}</td>
                                    <td class="text-muted pe-0 text-end">{{ $player->position ?? '–' }}</td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                        @endif
                    @endif
                </div>
            </div>
        </div>
        @endforeach
    </div>
</div>
@endif

</div>{{-- /pane analisi (finita/live) --}}
@endunless

{{-- Step 1B.2: everything from here to the end of the page is pre-match
     analytics (E1-E12 + forma/split/trend/H2H) — controller only computes
     these for $matchViewMode === 'pre_match' (see MatchController::show()),
     so this single guard just mirrors that at render time; none of these
     variables exist for 'finished'/'other' and must never be referenced
     outside this block. --}}
@if($matchViewMode === 'pre_match')

<style>
    /* W/D/L badges are <a tabindex=0 role=button>: focusable on iOS/Safari taps; the tooltip is positioned by the page script (end of file). */
    a.badge.match-badge { cursor: pointer; text-decoration: none; color: var(--bs-badge-color); }
    a.badge.match-badge:hover, a.badge.match-badge:focus { color: var(--bs-badge-color); filter: brightness(.92); outline: 0; }
    .match-tip { position: fixed; z-index: 2000; max-width: 260px; padding: .5rem .7rem; background: var(--bs-body-bg); color: var(--bs-body-color);
                 border: 1px solid var(--bs-border-color); border-radius: .5rem; box-shadow: 0 .5rem 1rem rgba(0,0,0,.18); font-size: .85rem; line-height: 1.35; pointer-events: none; }
    .match-tip[hidden] { display: none; }
    .match-tip .match-tip-title { font-size: .75rem; color: var(--bs-secondary-color); margin-bottom: .25rem; text-align: center; }
    /* Totale | Competizione: pure CSS (radio + :has), no JS; without :has support both scopes are simply shown. */
    .stats-scope-root:has(#scope-total:checked) [data-scope-panel="competition"] { display: none; }
    .stats-scope-root:has(#scope-competition:checked) [data-scope-panel="total"] { display: none; }
</style>
<div class="rb-pane" id="pane-confronto" data-pane="confronto">
<div class="stats-scope-root" data-testid="stats-scope-root">
<div class="mt-5 mb-1 pt-3 border-top d-flex flex-wrap align-items-center justify-content-between gap-2">
    <span class="text-muted small text-uppercase fw-semibold">Confronto squadre</span>
    <div class="btn-group btn-group-sm" role="group" aria-label="Ambito delle statistiche" data-testid="scope-selector">
        <input type="radio" class="btn-check" name="stats-scope" id="scope-total" autocomplete="off" checked>
        <label class="btn btn-outline-secondary" for="scope-total">Totale</label>
        <input type="radio" class="btn-check" name="stats-scope" id="scope-competition" autocomplete="off">
        <label class="btn btn-outline-secondary" for="scope-competition">Competizione</label>
    </div>
</div>
<p class="text-muted small mb-0">Totale: tutte le partite disponibili nel database. Competizione: solo {{ $match->competition->name }} {{ $match->season->name }}@if($uefaPhaseLabel ?? null), {{ $uefaPhaseLabel }}@endif.</p>

<div data-scope-panel="total" data-testid="scope-panel-total">
@include('matches.partials.scope-stats', ['sc' => $scopes['total']])
</div>
<div data-scope-panel="competition" data-testid="scope-panel-competition">
@include('matches.partials.scope-stats', ['sc' => $scopes['competition']])
</div>
</div>{{-- /stats-scope-root --}}
</div>{{-- /pane confronto --}}

@endif

@if($matchViewMode === 'pre_match')
<div class="rb-pane" data-pane="dettagli">

{{-- Disponibilità rosa (Availability V1) — display only, does not affect the prediction.
     Data only from a PRE-MATCH-certified injuries snapshot (TeamAvailabilityCalculator). --}}
<div class="mt-4" id="disponibilita-rosa">
    <h2 class="fs-5 fw-semibold mb-3">Disponibilità rosa</h2>
    @php
        $avFmt = fn(?float $v) => $v === null ? 'n/d' : number_format($v, 4);
    @endphp
    <div class="row g-3">
        @foreach([['label' => $match->homeTeam->name, 'av' => $homeAvailability, 'side' => 'home'], ['label' => $match->awayTeam->name, 'av' => $awayAvailability, 'side' => 'away']] as $blk)
        @php $av = $blk['av']; @endphp
        <div class="col-12" data-availability="{{ $blk['side'] }}">
            <div class="card h-100">
                <div class="card-header fw-semibold">{{ $blk['label'] }}</div>
                <div class="card-body small">
                    @if(! $av['injuries_covered'])
                        <p class="text-muted mb-0">Dato non ancora disponibile.</p>
                    @elseif($av['forced_absent_count'] === 0)
                        <p class="mb-0">Nessuna assenza forzata rilevata.</p>
                    @else
                        <div class="mb-2">
                            <div>Assenti forzati: <strong>{{ $av['forced_absent_count'] }}</strong></div>
                            <div>Assenza pesata: <strong>{{ $avFmt($av['weighted_absence']) }}</strong>
                                @if($av['is_complete'])
                                    <span class="text-muted">(calcolo completo)</span>
                                @else
                                    <span class="text-muted">(calcolo incompleto: {{ $av['weighted_player_count'] }} su {{ $av['forced_absent_count'] }} assenti pesabili; parziale noto {{ $avFmt($av['known_weighted_absence']) }})</span>
                                @endif
                            </div>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th>Giocatore</th>
                                        <th>Motivo</th>
                                        <th class="text-end">Quota minuti</th>
                                        <th class="text-end">Quota valore</th>
                                        <th class="text-end">Peso assenza</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($av['absentees'] as $a)
                                    <tr>
                                        <td>{{ $availabilityPlayerNames[$a['player_id']] ?? ('Player #' . $a['player_id']) }}</td>
                                        <td>{{ $a['reason'] ?? '–' }}</td>
                                        <td class="text-end">{{ $avFmt($a['available_minutes_share']) }}@if($a['u_null_cause'])<div class="text-muted">{{ $a['u_null_cause'] }}</div>@endif</td>
                                        <td class="text-end">{{ $avFmt($a['market_value_share_top25']) }}@if($a['v_null_cause'])<div class="text-muted">{{ $a['v_null_cause'] }}</div>@endif</td>
                                        <td class="text-end">{{ $avFmt($a['player_absence_weight']) }}</td>
                                    </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </div>
        </div>
        @endforeach
    </div>
</div>

</div>{{-- /pane dettagli --}}
<div class="rb-pane" data-pane="h2h">
{{-- G. H2H --}}
<div class="mt-4">
    <h2 class="fs-5 fw-semibold mb-3">Precedenti <span class="text-muted small fw-normal">(stessa competition, prima del match)</span></h2>
    @if($headToHead['total_h2h'] === 0)
    <p class="text-muted">Nessun precedente disponibile.</p>
    @else
    <div class="card mb-3">
        <div class="card-body p-3">
            <div class="row text-center">
                <div class="col-4">
                    <div class="fw-bold fs-5">{{ $headToHead['target_home_team_wins'] }}</div>
                    <div class="text-muted small">{{ $match->homeTeam->name }}</div>
                </div>
                <div class="col-4">
                    <div class="fw-bold fs-5">{{ $headToHead['draws'] }}</div>
                    <div class="text-muted small">Pareggi</div>
                </div>
                <div class="col-4">
                    <div class="fw-bold fs-5">{{ $headToHead['target_away_team_wins'] }}</div>
                    <div class="text-muted small">{{ $match->awayTeam->name }}</div>
                </div>
            </div>
            <hr>
            <div class="row text-center">
                <div class="col-4">
                    <div class="fw-bold">{{ $pct($headToHead['btts']['percentage']) }}</div>
                    <div class="text-muted small">GG ({{ $headToHead['btts']['count'] }}/{{ $headToHead['btts']['total'] }})</div>
                </div>
                <div class="col-4">
                    <div class="fw-bold">{{ $pct($headToHead['over_2_5']['percentage']) }}</div>
                    <div class="text-muted small">Over 2.5 ({{ $headToHead['over_2_5']['count'] }}/{{ $headToHead['over_2_5']['total'] }})</div>
                </div>
                <div class="col-4">
                    <div class="fw-bold">{{ $avg($headToHead['avg_total_goals']) }}</div>
                    <div class="text-muted small">Media gol</div>
                </div>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="table-responsive">
            <table class="table table-sm mb-0 align-middle">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Data</th>
                        <th class="text-end">Casa</th>
                        <th class="text-center" style="width:90px">Risultato</th>
                        <th>Trasferta</th>
                        <th class="pe-3">Stagione</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($h2hMatches as $h)
                    @php $hKickoff = $h->kickoff_at?->copy()->setTimezone('Europe/Rome'); @endphp
                    <tr>
                        <td class="ps-3 text-muted small text-nowrap">{{ $hKickoff?->format('d/m/Y') ?? '–' }}</td>
                        <td class="text-end fw-semibold">{{ $h->homeTeam->name }}</td>
                        <td class="text-center fw-bold">
                            <a href="{{ route('matches.show', $h->id) }}" class="link-body-emphasis text-decoration-none">{{ $h->home_score_ft }} – {{ $h->away_score_ft }}</a>
                        </td>
                        <td class="fw-semibold">{{ $h->awayTeam->name }}</td>
                        <td class="pe-3 text-muted small">{{ $h->season->name }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
    @endif
</div>

</div>{{-- /pane h2h --}}
@endif

@if($matchViewMode === 'pre_match')

{{-- Step 1C — DATI ANALISI / VERIFICA: blocchi tecnici/diagnostici (E1-E12),
     stessi dati/calculator di prima, solo spostati sotto la parte Portale.
     Non eliminati: restano tutti disponibili per verificare coerenza del
     modello. --}}
<div class="rb-pane" data-pane="dettagli">
<details open class="mt-3 pt-3 border-top" data-testid="analysis-details">
<summary class="text-muted small text-uppercase fw-semibold mb-2">Statistiche approfondite · Dati analisi / verifica (E1–E12)</summary>

{{-- E1. Carico recente --}}
<div class="mt-4">
    <h2 class="fs-5 fw-semibold mb-3">Carico recente <span class="text-muted small fw-normal">(tutte le competizioni, prima del match)</span></h2>
    <div class="row g-3">
        @foreach([
            ['label' => $match->homeTeam->name, 'load' => $homeScheduleLoad],
            ['label' => $match->awayTeam->name, 'load' => $awayScheduleLoad],
        ] as $block)
        <div class="col-md-6">
            <div class="card h-100">
                <div class="card-body p-3">
                    <div class="text-muted small fw-semibold mb-3">{{ $block['label'] }}</div>
                    <div class="row text-center small">
                        <div class="col-3">
                            <div class="fw-bold fs-5">{{ $block['load']['rest_days'] ?? '—' }}</div>
                            <div class="text-muted">Riposo (gg)</div>
                        </div>
                        <div class="col-3">
                            <div class="fw-bold fs-5">{{ $block['load']['matches_last_7_days'] }}</div>
                            <div class="text-muted">Ultime 7 gg</div>
                        </div>
                        <div class="col-3">
                            <div class="fw-bold fs-5">{{ $block['load']['matches_last_14_days'] }}</div>
                            <div class="text-muted">Ultime 14 gg</div>
                        </div>
                        <div class="col-3">
                            <div class="fw-bold fs-5">{{ $block['load']['matches_last_30_days'] }}</div>
                            <div class="text-muted">Ultime 30 gg</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        @endforeach
    </div>
</div>

{{-- E2. Utilizzo recente giocatori --}}
<div class="mt-4">
    <h2 class="fs-5 fw-semibold mb-3">Utilizzo recente giocatori <span class="text-muted small fw-normal">(top 8 per 30gg, prima del match)</span></h2>
    <div class="row g-3">
        @foreach([
            ['label' => $match->homeTeam->name, 'players' => $homeTopPlayers],
            ['label' => $match->awayTeam->name, 'players' => $awayTopPlayers],
        ] as $block)
        <div class="col-md-6">
            <div class="card h-100">
                <div class="card-body p-0">
                    <div class="px-3 pt-3 pb-2 small fw-semibold text-muted">{{ $block['label'] }}</div>
                    @if(empty($block['players']))
                        <p class="px-3 pb-3 text-muted small mb-0">Dati giocatori non disponibili.</p>
                    @else
                    <div class="table-responsive">
                        <table class="table table-sm mb-0 small">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-3">Giocatore</th>
                                    <th class="text-center">7gg</th>
                                    <th class="text-center">14gg</th>
                                    <th class="text-center">30gg</th>
                                    <th class="text-center">Ult.5</th>
                                    <th class="text-center">Pres.</th>
                                    <th class="text-center pe-3">Tit.</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($block['players'] as $p)
                                <tr>
                                    <td class="ps-3">{{ $p['name'] }}</td>
                                    <td class="text-center">{{ $p['minutes_last_7_days'] !== null ? $p['minutes_last_7_days']."'" : '—' }}</td>
                                    <td class="text-center">{{ $p['minutes_last_14_days'] !== null ? $p['minutes_last_14_days']."'" : '—' }}</td>
                                    <td class="text-center">{{ $p['minutes_last_30_days'] !== null ? $p['minutes_last_30_days']."'" : '—' }}</td>
                                    <td class="text-center">{{ $p['minutes_last_5_matches'] !== null ? $p['minutes_last_5_matches']."'" : '—' }}</td>
                                    <td class="text-center">{{ $p['appearances_last_5_matches'] }}</td>
                                    <td class="text-center pe-3">{{ $p['starts_last_5_matches'] }}</td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @endif
                </div>
            </div>
        </div>
        @endforeach
    </div>
</div>

{{-- E3. Profilo età recente --}}
<div class="mt-4">
    <h2 class="fs-5 fw-semibold mb-3">Profilo età recente <span class="text-muted small fw-normal">(ultimi 5 match, età al calcio d'inizio)</span></h2>
    <div class="row g-3">
        @foreach([
            ['label' => $match->homeTeam->name, 'age' => $homeAgeProfile],
            ['label' => $match->awayTeam->name, 'age' => $awayAgeProfile],
        ] as $block)
        <div class="col-md-6">
            <div class="card h-100">
                <div class="card-body">
                    <div class="fw-semibold text-muted small mb-2">{{ $block['label'] }}</div>
                    @php $ap = $block['age']; @endphp
                    @if($ap['players_with_birth_date_count'] === 0)
                        <p class="text-muted small mb-0">Dati anagrafici non disponibili.</p>
                    @else
                    <table class="table table-sm table-borderless mb-0 small">
                        <tbody>
                            <tr>
                                <td class="text-muted ps-0">Età media utilizzati</td>
                                <td class="fw-semibold text-end pe-0">
                                    {{ $ap['average_age_used_last_5'] !== null ? number_format($ap['average_age_used_last_5'], 1) : '—' }}
                                </td>
                            </tr>
                            <tr>
                                <td class="text-muted ps-0">Età media pesata minuti</td>
                                <td class="fw-semibold text-end pe-0">
                                    {{ $ap['weighted_average_age_last_5'] !== null ? number_format($ap['weighted_average_age_last_5'], 1) : '—' }}
                                </td>
                            </tr>
                            <tr>
                                <td class="text-muted ps-0">Età media titolari</td>
                                <td class="fw-semibold text-end pe-0">
                                    {{ $ap['average_starter_age_last_5'] !== null ? number_format($ap['average_starter_age_last_5'], 1) : '—' }}
                                </td>
                            </tr>
                            <tr>
                                <td class="text-muted ps-0">Copertura dati</td>
                                <td class="fw-semibold text-end pe-0">
                                    {{ $ap['players_with_birth_date_count'] }}/{{ $ap['players_used_count'] }}
                                    @if($ap['birth_date_coverage_percentage'] !== null)
                                        ({{ number_format($ap['birth_date_coverage_percentage'], 0) }}%)
                                    @endif
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    @endif
                </div>
            </div>
        </div>
        @endforeach
    </div>
</div>

{{-- E4. Continuità titolari --}}
<div class="mt-4">
    <h2 class="fs-5 fw-semibold mb-3">Continuità titolari <span class="text-muted small fw-normal">(ultimi 5 match, solo titolari)</span></h2>
    <div class="row g-3">
        @foreach([
            ['label' => $match->homeTeam->name, 'sc' => $homeStarterContinuity],
            ['label' => $match->awayTeam->name, 'sc' => $awayStarterContinuity],
        ] as $block)
        <div class="col-md-6">
            <div class="card h-100">
                <div class="card-body">
                    <div class="fw-semibold text-muted small mb-2">{{ $block['label'] }}</div>
                    @php $sc = $block['sc']; @endphp
                    @if($sc['matches_considered'] === 0)
                        <p class="text-muted small mb-0">Dati lineup non disponibili.</p>
                    @else
                    <table class="table table-sm table-borderless mb-0 small">
                        <tbody>
                            <tr>
                                <td class="text-muted ps-0">Titolari confermati in media</td>
                                <td class="fw-semibold text-end pe-0">
                                    {{ $sc['average_starters_retained'] !== null ? number_format($sc['average_starters_retained'], 1) : '—' }}
                                </td>
                            </tr>
                            <tr>
                                <td class="text-muted ps-0">Cambi medi nell'XI</td>
                                <td class="fw-semibold text-end pe-0">
                                    {{ $sc['average_starters_changed'] !== null ? number_format($sc['average_starters_changed'], 1) : '—' }}
                                </td>
                            </tr>
                            <tr>
                                <td class="text-muted ps-0">Titolari ≥4/5 volte</td>
                                <td class="fw-semibold text-end pe-0">{{ $sc['players_started_4_of_last_5'] }}</td>
                            </tr>
                            <tr>
                                <td class="text-muted ps-0">Sempre titolari (5/5)</td>
                                <td class="fw-semibold text-end pe-0">{{ $sc['players_started_5_of_last_5'] }}</td>
                            </tr>
                            <tr>
                                <td class="text-muted ps-0">Titolari diversi usati</td>
                                <td class="fw-semibold text-end pe-0">{{ $sc['distinct_starters_last_5'] }}</td>
                            </tr>
                            <tr>
                                <td class="text-muted ps-0">Copertura lineup</td>
                                <td class="fw-semibold text-end pe-0">
                                    {{ $sc['matches_with_complete_starting_xi'] }}/{{ $sc['matches_considered'] }}
                                    @if($sc['lineup_coverage_percentage'] !== null)
                                        ({{ number_format($sc['lineup_coverage_percentage'], 0) }}%)
                                    @endif
                                </td>
                            </tr>
                            <tr>
                                <td class="text-muted ps-0">Transizioni complete analizzate</td>
                                <td class="fw-semibold text-end pe-0">{{ $sc['complete_transitions_count'] }}</td>
                            </tr>
                        </tbody>
                    </table>
                    @endif
                </div>
            </div>
        </div>
        @endforeach
    </div>
</div>

{{-- E5. Impatto indisponibili --}}
<div class="mt-4">
    <h2 class="fs-5 fw-semibold mb-3">Impatto indisponibili <span class="text-muted small fw-normal">(snapshot pre-match)</span></h2>
    <div class="row g-3">
        @foreach([
            ['label' => $match->homeTeam->name, 'ai' => $homeAbsenceImpact],
            ['label' => $match->awayTeam->name, 'ai' => $awayAbsenceImpact],
        ] as $block)
        <div class="col-md-6">
            <div class="card h-100">
                <div class="card-body">
                    <div class="fw-semibold text-muted small mb-2">{{ $block['label'] }}</div>
                    @php $ai = $block['ai']; @endphp
                    @if($ai['absences_count'] === 0)
                        <p class="text-muted small mb-0">Nessuna indisponibilità registrata.</p>
                    @elseif($ai['absent_players_with_stats_count'] === 0)
                        <table class="table table-sm table-borderless mb-0 small">
                            <tbody>
                                <tr>
                                    <td class="text-muted ps-0">Assenti</td>
                                    <td class="fw-semibold text-end pe-0">{{ $ai['absences_count'] }}</td>
                                </tr>
                                <tr>
                                    <td class="text-muted ps-0">Impatto recente</td>
                                    <td class="fw-semibold text-end pe-0 text-warning">non calcolabile</td>
                                </tr>
                                <tr>
                                    <td class="text-muted ps-0">Copertura dati</td>
                                    <td class="fw-semibold text-end pe-0">0/{{ $ai['absences_count'] }} (0%)</td>
                                </tr>
                            </tbody>
                        </table>
                    @else
                        <table class="table table-sm table-borderless mb-0 small">
                            <tbody>
                                <tr>
                                    <td class="text-muted ps-0">Assenti</td>
                                    <td class="fw-semibold text-end pe-0">{{ $ai['absences_count'] }}</td>
                                </tr>
                                <tr>
                                    <td class="text-muted ps-0">Minuti persi ultimi 30 gg</td>
                                    <td class="fw-semibold text-end pe-0">
                                        {{ $ai['absent_minutes_last_30_days'] !== null ? $ai['absent_minutes_last_30_days'] . "'" : '—' }}
                                    </td>
                                </tr>
                                <tr>
                                    <td class="text-muted ps-0">Peso sui minuti squadra</td>
                                    <td class="fw-semibold text-end pe-0">
                                        {{ $ai['absent_minutes_share_percentage'] !== null ? number_format($ai['absent_minutes_share_percentage'], 1) . '%' : '—' }}
                                    </td>
                                </tr>
                                <tr>
                                    <td class="text-muted ps-0">Presenze ultime 5 degli assenti</td>
                                    <td class="fw-semibold text-end pe-0">{{ $ai['absent_appearances_last_5'] }}</td>
                                </tr>
                                <tr>
                                    <td class="text-muted ps-0">Titolarità ultime 5 degli assenti</td>
                                    <td class="fw-semibold text-end pe-0">{{ $ai['absent_starts_last_5'] }}</td>
                                </tr>
                                <tr>
                                    <td class="text-muted ps-0">Assenti molto utilizzati</td>
                                    <td class="fw-semibold text-end pe-0">{{ $ai['heavily_used_absences_count'] }}</td>
                                </tr>
                                <tr>
                                    <td class="text-muted ps-0">Copertura dati</td>
                                    <td class="fw-semibold text-end pe-0">
                                        {{ $ai['absent_players_with_stats_count'] }}/{{ $ai['absences_count'] }}
                                        @if($ai['absence_stats_coverage_percentage'] !== null)
                                            ({{ number_format($ai['absence_stats_coverage_percentage'], 0) }}%)
                                        @endif
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    @endif
                </div>
            </div>
        </div>
        @endforeach
    </div>
</div>

{{-- E6. Forza dinamica Elo --}}
<div class="mt-4">
    <h2 class="fs-5 fw-semibold mb-3">Forza dinamica Elo <span class="text-muted small fw-normal">(pre-match, tutte le competizioni)</span></h2>
    @php
        $absDiff  = abs($eloData['elo_difference']);
        $eloLabel = match(true) {
            $absDiff < 25  => 'Molto equilibrata',
            $absDiff < 75  => 'Leggero vantaggio',
            $absDiff < 150 => 'Vantaggio chiaro',
            default        => 'Forte differenza',
        };
        $diffSign = $eloData['elo_difference'] >= 0 ? '+' : '';
    @endphp
    <div class="row g-3">
        @foreach([
            ['label' => $match->homeTeam->name, 'elo' => $eloData['home_elo']],
            ['label' => $match->awayTeam->name, 'elo' => $eloData['away_elo']],
        ] as $block)
        <div class="col-md-6">
            <div class="card h-100">
                <div class="card-body">
                    <div class="fw-semibold text-muted small mb-1">{{ $block['label'] }}</div>
                    <div class="fs-4 fw-bold">{{ number_format($block['elo'], 1) }}</div>
                    <div class="text-muted small">Rating Elo</div>
                </div>
            </div>
        </div>
        @endforeach
    </div>
    <div class="card mt-3">
        <div class="card-body p-3">
            <div class="row text-center small">
                <div class="col-6">
                    <div class="text-muted">Differenza Elo</div>
                    <div class="fw-semibold">{{ $diffSign }}{{ number_format($eloData['elo_difference'], 1) }}</div>
                </div>
                <div class="col-6">
                    <div class="text-muted">Equilibrio</div>
                    <div class="fw-semibold">{{ $eloLabel }}</div>
                </div>
            </div>
        </div>
    </div>
</div>

{{-- E7. Confronto forza squadre --}}
<div class="mt-4">
    <h2 class="fs-5 fw-semibold mb-3">Confronto forza squadre <span class="text-muted small fw-normal">(analytics)</span></h2>

    <div class="row g-3">
        @foreach([
            ['label' => $match->homeTeam->name, 'structural' => $strengthComparison['home_structural'], 'elo' => $strengthComparison['home_elo']],
            ['label' => $match->awayTeam->name, 'structural' => $strengthComparison['away_structural'], 'elo' => $strengthComparison['away_elo']],
        ] as $block)
        <div class="col-md-6">
            <div class="card h-100">
                <div class="card-body">
                    <div class="fw-semibold text-muted small mb-2">{{ $block['label'] }}</div>
                    <table class="table table-sm table-borderless mb-0 small">
                        <tbody>
                            <tr>
                                <td class="text-muted ps-0">Structural Rating</td>
                                <td class="fw-semibold text-end pe-0">
                                    @if($block['structural']['structural_rating'] !== null)
                                        {{ number_format($block['structural']['structural_rating'], 1) }}
                                    @else
                                        <span class="text-muted">N/D</span>
                                    @endif
                                </td>
                            </tr>
                            <tr>
                                <td class="text-muted ps-0">Elo dinamico</td>
                                <td class="fw-semibold text-end pe-0">{{ number_format($block['elo'], 1) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        @endforeach
    </div>

    <div class="card mt-3">
        <div class="card-body p-3">
            @php
                $sc_sd = $strengthComparison['structural_rating_diff'];
                $sc_ed = $strengthComparison['elo_diff'];
                $sc_eSign  = $sc_ed >= 0 ? '+' : '';
                $sc_eLabel = $sc_ed > 0 ? 'HOME' : ($sc_ed < 0 ? 'AWAY' : 'EVEN');
            @endphp
            <div class="row text-center small">
                <div class="col-4">
                    <div class="text-muted">Differenza Structural</div>
                    @if($sc_sd !== null)
                        @php $sc_sSign = $sc_sd >= 0 ? '+' : ''; $sc_sLabel = $sc_sd > 0 ? 'HOME' : ($sc_sd < 0 ? 'AWAY' : 'EVEN'); @endphp
                        <div class="fw-semibold">{{ $sc_sSign }}{{ number_format($sc_sd, 1) }} {{ $sc_sLabel }}</div>
                    @else
                        <div class="fw-semibold text-muted">N/D</div>
                    @endif
                </div>
                <div class="col-4">
                    <div class="text-muted">Differenza Elo</div>
                    <div class="fw-semibold">{{ $sc_eSign }}{{ number_format($sc_ed, 1) }} {{ $sc_eLabel }}</div>
                </div>
                <div class="col-4">
                    <div class="text-muted">Segnali</div>
                    @if($strengthComparison['signals_agree'] === true)
                        <div class="fw-semibold">CONCORDI</div>
                    @elseif($strengthComparison['signals_agree'] === false)
                        <div class="fw-semibold">DIVERGENTI</div>
                    @else
                        <div class="fw-semibold text-muted">NON VALUTABILE</div>
                    @endif
                </div>
            </div>
        </div>
    </div>
</div>

{{-- E8. Prestazione recente --}}
<div class="mt-4">
    @php
        $rtpDiff = fn(?float $v) => $v === null ? 'N/D' : ($v > 0 ? '+' : '') . number_format($v, 2);
        $rtpFrac = fn(int $num, int $den) => $den > 0 ? $num . ' / ' . $den : 'N/D';
        $rtpAvg  = fn(?float $v) => $v === null ? 'N/D' : number_format($v, 2);
    @endphp
    <h2 class="fs-5 fw-semibold mb-3">Prestazione recente <span class="text-muted small fw-normal">(analytics)</span></h2>
    <ul class="nav nav-tabs mb-0" id="rtpTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active small" id="rtp-5-tab" data-bs-toggle="tab" data-bs-target="#rtp-5" type="button" role="tab">Ultime 5</button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link small" id="rtp-10-tab" data-bs-toggle="tab" data-bs-target="#rtp-10" type="button" role="tab">Ultime 10</button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link small" id="rtp-venue-tab" data-bs-toggle="tab" data-bs-target="#rtp-venue" type="button" role="tab">Sede del match</button>
        </li>
    </ul>
    <div class="tab-content border border-top-0 rounded-bottom p-3" id="rtpTabContent">
        @foreach([
            ['id' => 'rtp-5',  'active' => true,  'hs' => $homeLast5Analytics['summary'],  'ht' => $homeLast5Analytics['technical'],  'as' => $awayLast5Analytics['summary'],  'at' => $awayLast5Analytics['technical']],
            ['id' => 'rtp-10', 'active' => false, 'hs' => $homeLast10Analytics['summary'], 'ht' => $homeLast10Analytics['technical'], 'as' => $awayLast10Analytics['summary'], 'at' => $awayLast10Analytics['technical']],
        ] as $rtpPanel)
        <div class="tab-pane fade {{ $rtpPanel['active'] ? 'show active' : '' }}" id="{{ $rtpPanel['id'] }}" role="tabpanel">
            @php $hs = $rtpPanel['hs']; $ht = $rtpPanel['ht']; $as = $rtpPanel['as']; $at = $rtpPanel['at']; @endphp
            @if($hs['matches_played'] === 0 && $as['matches_played'] === 0)
                <p class="text-muted mb-0">Dati precedenti non disponibili.</p>
            @else
            <div class="table-responsive">
                <table class="table table-sm mb-0 text-center align-middle">
                    <thead class="table-light">
                        <tr>
                            <th class="text-start">&nbsp;</th>
                            <th>{{ $match->homeTeam->name }} <span class="text-muted fw-normal small">({{ $hs['matches_played'] }} PG)</span></th>
                            <th>{{ $match->awayTeam->name }} <span class="text-muted fw-normal small">({{ $as['matches_played'] }} PG)</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="table-light"><td class="text-start fw-semibold small text-muted" colspan="3">Gol</td></tr>
                        <tr><td class="text-start text-muted">Media GF</td><td>{{ $rtpAvg($hs['avg_goals_for']) }}</td><td>{{ $rtpAvg($as['avg_goals_for']) }}</td></tr>
                        <tr><td class="text-start text-muted">Media GS</td><td>{{ $rtpAvg($hs['avg_goals_against']) }}</td><td>{{ $rtpAvg($as['avg_goals_against']) }}</td></tr>
                        <tr><td class="text-start text-muted">Diff. reti/partita</td><td>{{ $rtpDiff($hs['goal_diff_per_match']) }}</td><td>{{ $rtpDiff($as['goal_diff_per_match']) }}</td></tr>
                        <tr class="table-light"><td class="text-start fw-semibold small text-muted" colspan="3">Tiri</td></tr>
                        <tr><td class="text-start text-muted">Media tiri fatti</td><td>{{ $rtpAvg($ht['avg_shots_for']) }}</td><td>{{ $rtpAvg($at['avg_shots_for']) }}</td></tr>
                        <tr><td class="text-start text-muted">Media tiri subiti</td><td>{{ $rtpAvg($ht['avg_shots_against']) }}</td><td>{{ $rtpAvg($at['avg_shots_against']) }}</td></tr>
                        <tr><td class="text-start text-muted">Diff. tiri/partita</td><td>{{ $rtpDiff($ht['avg_shot_diff']) }}</td><td>{{ $rtpDiff($at['avg_shot_diff']) }}</td></tr>
                        <tr class="table-light"><td class="text-start fw-semibold small text-muted" colspan="3">Tiri in porta</td></tr>
                        <tr><td class="text-start text-muted">Media TiP fatti</td><td>{{ $rtpAvg($ht['avg_shots_on_target_for']) }}</td><td>{{ $rtpAvg($at['avg_shots_on_target_for']) }}</td></tr>
                        <tr><td class="text-start text-muted">Media TiP subiti</td><td>{{ $rtpAvg($ht['avg_shots_on_target_against']) }}</td><td>{{ $rtpAvg($at['avg_shots_on_target_against']) }}</td></tr>
                        <tr><td class="text-start text-muted">Diff. TiP/partita</td><td>{{ $rtpDiff($ht['avg_shots_on_target_diff']) }}</td><td>{{ $rtpDiff($at['avg_shots_on_target_diff']) }}</td></tr>
                        <tr class="table-light"><td class="text-start fw-semibold small text-muted" colspan="3">Esiti</td></tr>
                        <tr><td class="text-start text-muted">Clean sheet</td><td>{{ $rtpFrac($hs['clean_sheets'], $hs['matches_played']) }}</td><td>{{ $rtpFrac($as['clean_sheets'], $as['matches_played']) }}</td></tr>
                        <tr><td class="text-start text-muted">Zero gol segnati</td><td>{{ $rtpFrac($hs['failed_to_score'], $hs['matches_played']) }}</td><td>{{ $rtpFrac($as['failed_to_score'], $as['matches_played']) }}</td></tr>
                    </tbody>
                </table>
            </div>
            @endif
        </div>
        @endforeach
        <div class="tab-pane fade" id="rtp-venue" role="tabpanel">
            @php
                $hVs = $homeRecentHomeAnalytics['summary'];
                $hVt = $homeRecentHomeAnalytics['technical'];
                $aVs = $awayRecentAwayAnalytics['summary'];
                $aVt = $awayRecentAwayAnalytics['technical'];
            @endphp
            @if($hVs['matches_played'] === 0 && $aVs['matches_played'] === 0)
                <p class="text-muted mb-0">Dati precedenti non disponibili.</p>
            @else
            <div class="table-responsive">
                <table class="table table-sm mb-0 text-center align-middle">
                    <thead class="table-light">
                        <tr>
                            <th class="text-start">&nbsp;</th>
                            <th>{{ $match->homeTeam->name }} <span class="text-muted fw-normal small">({{ $hVs['matches_played'] }} in casa)</span></th>
                            <th>{{ $match->awayTeam->name }} <span class="text-muted fw-normal small">({{ $aVs['matches_played'] }} in trasf.)</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="table-light"><td class="text-start fw-semibold small text-muted" colspan="3">Gol</td></tr>
                        <tr><td class="text-start text-muted">Media GF</td><td>{{ $rtpAvg($hVs['avg_goals_for']) }}</td><td>{{ $rtpAvg($aVs['avg_goals_for']) }}</td></tr>
                        <tr><td class="text-start text-muted">Media GS</td><td>{{ $rtpAvg($hVs['avg_goals_against']) }}</td><td>{{ $rtpAvg($aVs['avg_goals_against']) }}</td></tr>
                        <tr><td class="text-start text-muted">Diff. reti/partita</td><td>{{ $rtpDiff($hVs['goal_diff_per_match']) }}</td><td>{{ $rtpDiff($aVs['goal_diff_per_match']) }}</td></tr>
                        <tr class="table-light"><td class="text-start fw-semibold small text-muted" colspan="3">Tiri</td></tr>
                        <tr><td class="text-start text-muted">Media tiri fatti</td><td>{{ $rtpAvg($hVt['avg_shots_for']) }}</td><td>{{ $rtpAvg($aVt['avg_shots_for']) }}</td></tr>
                        <tr><td class="text-start text-muted">Media tiri subiti</td><td>{{ $rtpAvg($hVt['avg_shots_against']) }}</td><td>{{ $rtpAvg($aVt['avg_shots_against']) }}</td></tr>
                        <tr><td class="text-start text-muted">Diff. tiri/partita</td><td>{{ $rtpDiff($hVt['avg_shot_diff']) }}</td><td>{{ $rtpDiff($aVt['avg_shot_diff']) }}</td></tr>
                        <tr class="table-light"><td class="text-start fw-semibold small text-muted" colspan="3">Tiri in porta</td></tr>
                        <tr><td class="text-start text-muted">Media TiP fatti</td><td>{{ $rtpAvg($hVt['avg_shots_on_target_for']) }}</td><td>{{ $rtpAvg($aVt['avg_shots_on_target_for']) }}</td></tr>
                        <tr><td class="text-start text-muted">Media TiP subiti</td><td>{{ $rtpAvg($hVt['avg_shots_on_target_against']) }}</td><td>{{ $rtpAvg($aVt['avg_shots_on_target_against']) }}</td></tr>
                        <tr><td class="text-start text-muted">Diff. TiP/partita</td><td>{{ $rtpDiff($hVt['avg_shots_on_target_diff']) }}</td><td>{{ $rtpDiff($aVt['avg_shots_on_target_diff']) }}</td></tr>
                        <tr class="table-light"><td class="text-start fw-semibold small text-muted" colspan="3">Esiti</td></tr>
                        <tr><td class="text-start text-muted">Clean sheet</td><td>{{ $rtpFrac($hVs['clean_sheets'], $hVs['matches_played']) }}</td><td>{{ $rtpFrac($aVs['clean_sheets'], $aVs['matches_played']) }}</td></tr>
                        <tr><td class="text-start text-muted">Zero gol segnati</td><td>{{ $rtpFrac($hVs['failed_to_score'], $hVs['matches_played']) }}</td><td>{{ $rtpFrac($aVs['failed_to_score'], $aVs['matches_played']) }}</td></tr>
                    </tbody>
                </table>
            </div>
            @endif
        </div>
    </div>
</div>

{{-- E9. Qualità avversari recenti --}}
<div class="mt-4" id="opponent-quality-section">
    <h2 class="fs-5 fw-semibold mb-3">Qualità avversari recenti <span class="text-muted small fw-normal">(analytics)</span></h2>
    <ul class="nav nav-tabs mb-0" id="oqTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active small" id="oq-5-tab" data-bs-toggle="tab" data-bs-target="#oq-5" type="button" role="tab">Ultime 5</button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link small" id="oq-10-tab" data-bs-toggle="tab" data-bs-target="#oq-10" type="button" role="tab">Ultime 10</button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link small" id="oq-venue-tab" data-bs-toggle="tab" data-bs-target="#oq-venue" type="button" role="tab">Sede del match</button>
        </li>
    </ul>
    <div class="tab-content border border-top-0 rounded-bottom p-3" id="oqTabContent">

        @foreach([
            ['id' => 'oq-5',  'active' => true,  'hoq' => $homeOpponentQuality['last5'],  'aoq' => $awayOpponentQuality['last5']],
            ['id' => 'oq-10', 'active' => false, 'hoq' => $homeOpponentQuality['last10'], 'aoq' => $awayOpponentQuality['last10']],
        ] as $oqPanel)
        @php $hoq = $oqPanel['hoq']; $aoq = $oqPanel['aoq']; @endphp
        <div class="tab-pane fade {{ $oqPanel['active'] ? 'show active' : '' }}" id="{{ $oqPanel['id'] }}" role="tabpanel">
            @if($hoq['matches_considered'] === 0 && $aoq['matches_considered'] === 0)
                <p class="text-muted mb-0">Dati precedenti non disponibili.</p>
            @else
            <div class="table-responsive">
                <table class="table table-sm mb-0 text-center align-middle">
                    <thead class="table-light">
                        <tr>
                            <th class="text-start">&nbsp;</th>
                            <th>{{ $match->homeTeam->name }} <span class="text-muted fw-normal small">({{ $hoq['matches_considered'] }} PG)</span></th>
                            <th>{{ $match->awayTeam->name }} <span class="text-muted fw-normal small">({{ $aoq['matches_considered'] }} PG)</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="table-light"><td class="text-start fw-semibold small text-muted" colspan="3">Elo avversari</td></tr>
                        <tr>
                            <td class="text-start text-muted">Elo medio avversari</td>
                            <td>{{ $hoq['average_opponent_elo'] !== null ? number_format($hoq['average_opponent_elo'], 1) : 'N/D' }}</td>
                            <td>{{ $aoq['average_opponent_elo'] !== null ? number_format($aoq['average_opponent_elo'], 1) : 'N/D' }}</td>
                        </tr>
                        <tr>
                            <td class="text-start text-muted">Elo mediano avversari</td>
                            <td>{{ $hoq['median_opponent_elo'] !== null ? number_format($hoq['median_opponent_elo'], 1) : 'N/D' }}</td>
                            <td>{{ $aoq['median_opponent_elo'] !== null ? number_format($aoq['median_opponent_elo'], 1) : 'N/D' }}</td>
                        </tr>
                        <tr class="table-light"><td class="text-start fw-semibold small text-muted" colspan="3">Structural avversari</td></tr>
                        <tr>
                            <td class="text-start text-muted">Structural media avversari</td>
                            <td>{{ $hoq['average_opponent_structural'] !== null ? number_format($hoq['average_opponent_structural'], 1) : 'N/D' }}</td>
                            <td>{{ $aoq['average_opponent_structural'] !== null ? number_format($aoq['average_opponent_structural'], 1) : 'N/D' }}</td>
                        </tr>
                        <tr>
                            <td class="text-start text-muted">Structural mediana avversari</td>
                            <td>{{ $hoq['median_opponent_structural'] !== null ? number_format($hoq['median_opponent_structural'], 1) : 'N/D' }}</td>
                            <td>{{ $aoq['median_opponent_structural'] !== null ? number_format($aoq['median_opponent_structural'], 1) : 'N/D' }}</td>
                        </tr>
                        <tr>
                            <td class="text-start text-muted">Coverage Structural</td>
                            <td>{{ $hoq['structural_matches_available'] }} / {{ $hoq['matches_considered'] }}</td>
                            <td>{{ $aoq['structural_matches_available'] }} / {{ $aoq['matches_considered'] }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            @endif
        </div>
        @endforeach

        <div class="tab-pane fade" id="oq-venue" role="tabpanel">
            @php
                $hoqV = $homeOpponentQuality['venue'];
                $aoqV = $awayOpponentQuality['venue'];
            @endphp
            @if($hoqV['matches_considered'] === 0 && $aoqV['matches_considered'] === 0)
                <p class="text-muted mb-0">Dati precedenti non disponibili.</p>
            @else
            <div class="table-responsive">
                <table class="table table-sm mb-0 text-center align-middle">
                    <thead class="table-light">
                        <tr>
                            <th class="text-start">&nbsp;</th>
                            <th>{{ $match->homeTeam->name }} <span class="text-muted fw-normal small">({{ $hoqV['matches_considered'] }} in casa)</span></th>
                            <th>{{ $match->awayTeam->name }} <span class="text-muted fw-normal small">({{ $aoqV['matches_considered'] }} in trasferta)</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="table-light"><td class="text-start fw-semibold small text-muted" colspan="3">Elo avversari</td></tr>
                        <tr>
                            <td class="text-start text-muted">Elo medio avversari</td>
                            <td>{{ $hoqV['average_opponent_elo'] !== null ? number_format($hoqV['average_opponent_elo'], 1) : 'N/D' }}</td>
                            <td>{{ $aoqV['average_opponent_elo'] !== null ? number_format($aoqV['average_opponent_elo'], 1) : 'N/D' }}</td>
                        </tr>
                        <tr>
                            <td class="text-start text-muted">Elo mediano avversari</td>
                            <td>{{ $hoqV['median_opponent_elo'] !== null ? number_format($hoqV['median_opponent_elo'], 1) : 'N/D' }}</td>
                            <td>{{ $aoqV['median_opponent_elo'] !== null ? number_format($aoqV['median_opponent_elo'], 1) : 'N/D' }}</td>
                        </tr>
                        <tr class="table-light"><td class="text-start fw-semibold small text-muted" colspan="3">Structural avversari</td></tr>
                        <tr>
                            <td class="text-start text-muted">Structural media avversari</td>
                            <td>{{ $hoqV['average_opponent_structural'] !== null ? number_format($hoqV['average_opponent_structural'], 1) : 'N/D' }}</td>
                            <td>{{ $aoqV['average_opponent_structural'] !== null ? number_format($aoqV['average_opponent_structural'], 1) : 'N/D' }}</td>
                        </tr>
                        <tr>
                            <td class="text-start text-muted">Structural mediana avversari</td>
                            <td>{{ $hoqV['median_opponent_structural'] !== null ? number_format($hoqV['median_opponent_structural'], 1) : 'N/D' }}</td>
                            <td>{{ $aoqV['median_opponent_structural'] !== null ? number_format($aoqV['median_opponent_structural'], 1) : 'N/D' }}</td>
                        </tr>
                        <tr>
                            <td class="text-start text-muted">Coverage Structural</td>
                            <td>{{ $hoqV['structural_matches_available'] }} / {{ $hoqV['matches_considered'] }}</td>
                            <td>{{ $aoqV['structural_matches_available'] }} / {{ $aoqV['matches_considered'] }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            @endif
        </div>

    </div>
</div>

{{-- E10. Performance corretta per qualità avversari --}}
<div class="mt-4" id="adjusted-performance-section">
    @php
        $apFmt = fn(?float $v) => $v === null ? 'N/D' : ($v > 0 ? '+' : '') . number_format($v, 2);
        $apCov = fn(int $n, int $total) => $total === 0 ? 'N/D' : $n . ' / ' . $total;
    @endphp
    <h2 class="fs-5 fw-semibold mb-3">Performance corretta per qualità avversari <span class="text-muted small fw-normal">(analytics)</span></h2>
    <ul class="nav nav-tabs mb-0" id="apTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active small" id="ap-5-tab" data-bs-toggle="tab" data-bs-target="#ap-5" type="button" role="tab">Ultime 5</button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link small" id="ap-10-tab" data-bs-toggle="tab" data-bs-target="#ap-10" type="button" role="tab">Ultime 10</button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link small" id="ap-venue-tab" data-bs-toggle="tab" data-bs-target="#ap-venue" type="button" role="tab">Sede del match</button>
        </li>
    </ul>
    <div class="tab-content border border-top-0 rounded-bottom p-3" id="apTabContent">

        @foreach([
            ['id' => 'ap-5',  'active' => true,  'hap' => $homeAdjustedPerformance['last5'],  'aap' => $awayAdjustedPerformance['last5']],
            ['id' => 'ap-10', 'active' => false, 'hap' => $homeAdjustedPerformance['last10'], 'aap' => $awayAdjustedPerformance['last10']],
        ] as $apPanel)
        @php $hap = $apPanel['hap']; $aap = $apPanel['aap']; @endphp
        <div class="tab-pane fade {{ $apPanel['active'] ? 'show active' : '' }}" id="{{ $apPanel['id'] }}" role="tabpanel">
            @if($hap['matches_considered'] === 0 && $aap['matches_considered'] === 0)
                <p class="text-muted mb-0">Dati precedenti non disponibili.</p>
            @else
            <div class="table-responsive">
                <table class="table table-sm mb-0 text-center align-middle">
                    <thead class="table-light">
                        <tr>
                            <th class="text-start">&nbsp;</th>
                            <th>{{ $match->homeTeam->name }} <span class="text-muted fw-normal small">({{ $hap['matches_considered'] }} PG)</span></th>
                            <th>{{ $match->awayTeam->name }} <span class="text-muted fw-normal small">({{ $aap['matches_considered'] }} PG)</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="table-light"><td class="text-start fw-semibold small text-muted" colspan="3">Differenziale gol</td></tr>
                        <tr><td class="text-start text-muted ps-3">· grezzo</td><td>{{ $apFmt($hap['goal_diff_raw_avg']) }}</td><td>{{ $apFmt($aap['goal_diff_raw_avg']) }}</td></tr>
                        <tr><td class="text-start text-muted ps-3">· corretto</td><td>{{ $apFmt($hap['goal_diff_adjusted_avg']) }}</td><td>{{ $apFmt($aap['goal_diff_adjusted_avg']) }}</td></tr>
                        <tr><td class="text-start text-muted ps-3">· correzione media</td><td>{{ $apFmt($hap['goal_diff_avg_adjustment']) }}</td><td>{{ $apFmt($aap['goal_diff_avg_adjustment']) }}</td></tr>
                        <tr class="table-light"><td class="text-start fw-semibold small text-muted" colspan="3">Differenziale tiri</td></tr>
                        <tr><td class="text-start text-muted ps-3">· grezzo</td><td>{{ $apFmt($hap['shot_diff_raw_avg']) }}</td><td>{{ $apFmt($aap['shot_diff_raw_avg']) }}</td></tr>
                        <tr><td class="text-start text-muted ps-3">· corretto</td><td>{{ $apFmt($hap['shot_diff_adjusted_avg']) }}</td><td>{{ $apFmt($aap['shot_diff_adjusted_avg']) }}</td></tr>
                        <tr><td class="text-start text-muted ps-3">· correzione media</td><td>{{ $apFmt($hap['shot_diff_avg_adjustment']) }}</td><td>{{ $apFmt($aap['shot_diff_avg_adjustment']) }}</td></tr>
                        <tr class="table-light"><td class="text-start fw-semibold small text-muted" colspan="3">Differenziale tiri in porta</td></tr>
                        <tr><td class="text-start text-muted ps-3">· grezzo</td><td>{{ $apFmt($hap['sot_diff_raw_avg']) }}</td><td>{{ $apFmt($aap['sot_diff_raw_avg']) }}</td></tr>
                        <tr><td class="text-start text-muted ps-3">· corretto</td><td>{{ $apFmt($hap['sot_diff_adjusted_avg']) }}</td><td>{{ $apFmt($aap['sot_diff_adjusted_avg']) }}</td></tr>
                        <tr><td class="text-start text-muted ps-3">· correzione media</td><td>{{ $apFmt($hap['sot_diff_avg_adjustment']) }}</td><td>{{ $apFmt($aap['sot_diff_avg_adjustment']) }}</td></tr>
                        <tr class="table-light"><td class="text-start fw-semibold small text-muted" colspan="3">Copertura statistiche</td></tr>
                        <tr><td class="text-start text-muted ps-3">Copertura gol</td><td>{{ $apCov($hap['goal_diff_coverage'], $hap['matches_considered']) }}</td><td>{{ $apCov($aap['goal_diff_coverage'], $aap['matches_considered']) }}</td></tr>
                        <tr><td class="text-start text-muted ps-3">Copertura tiri</td><td>{{ $apCov($hap['shot_diff_coverage'], $hap['matches_considered']) }}</td><td>{{ $apCov($aap['shot_diff_coverage'], $aap['matches_considered']) }}</td></tr>
                        <tr><td class="text-start text-muted ps-3">Copertura SoT</td><td>{{ $apCov($hap['sot_diff_coverage'], $hap['matches_considered']) }}</td><td>{{ $apCov($aap['sot_diff_coverage'], $aap['matches_considered']) }}</td></tr>
                    </tbody>
                </table>
            </div>
            @endif
        </div>
        @endforeach

        <div class="tab-pane fade" id="ap-venue" role="tabpanel">
            @php
                $hapV = $homeAdjustedPerformance['venue'];
                $aapV = $awayAdjustedPerformance['venue'];
            @endphp
            @if($hapV['matches_considered'] === 0 && $aapV['matches_considered'] === 0)
                <p class="text-muted mb-0">Dati precedenti non disponibili.</p>
            @else
            <div class="table-responsive">
                <table class="table table-sm mb-0 text-center align-middle">
                    <thead class="table-light">
                        <tr>
                            <th class="text-start">&nbsp;</th>
                            <th>{{ $match->homeTeam->name }} <span class="text-muted fw-normal small">({{ $hapV['matches_considered'] }} in casa)</span></th>
                            <th>{{ $match->awayTeam->name }} <span class="text-muted fw-normal small">({{ $aapV['matches_considered'] }} in trasferta)</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="table-light"><td class="text-start fw-semibold small text-muted" colspan="3">Differenziale gol</td></tr>
                        <tr><td class="text-start text-muted ps-3">· grezzo</td><td>{{ $apFmt($hapV['goal_diff_raw_avg']) }}</td><td>{{ $apFmt($aapV['goal_diff_raw_avg']) }}</td></tr>
                        <tr><td class="text-start text-muted ps-3">· corretto</td><td>{{ $apFmt($hapV['goal_diff_adjusted_avg']) }}</td><td>{{ $apFmt($aapV['goal_diff_adjusted_avg']) }}</td></tr>
                        <tr><td class="text-start text-muted ps-3">· correzione media</td><td>{{ $apFmt($hapV['goal_diff_avg_adjustment']) }}</td><td>{{ $apFmt($aapV['goal_diff_avg_adjustment']) }}</td></tr>
                        <tr class="table-light"><td class="text-start fw-semibold small text-muted" colspan="3">Differenziale tiri</td></tr>
                        <tr><td class="text-start text-muted ps-3">· grezzo</td><td>{{ $apFmt($hapV['shot_diff_raw_avg']) }}</td><td>{{ $apFmt($aapV['shot_diff_raw_avg']) }}</td></tr>
                        <tr><td class="text-start text-muted ps-3">· corretto</td><td>{{ $apFmt($hapV['shot_diff_adjusted_avg']) }}</td><td>{{ $apFmt($aapV['shot_diff_adjusted_avg']) }}</td></tr>
                        <tr><td class="text-start text-muted ps-3">· correzione media</td><td>{{ $apFmt($hapV['shot_diff_avg_adjustment']) }}</td><td>{{ $apFmt($aapV['shot_diff_avg_adjustment']) }}</td></tr>
                        <tr class="table-light"><td class="text-start fw-semibold small text-muted" colspan="3">Differenziale tiri in porta</td></tr>
                        <tr><td class="text-start text-muted ps-3">· grezzo</td><td>{{ $apFmt($hapV['sot_diff_raw_avg']) }}</td><td>{{ $apFmt($aapV['sot_diff_raw_avg']) }}</td></tr>
                        <tr><td class="text-start text-muted ps-3">· corretto</td><td>{{ $apFmt($hapV['sot_diff_adjusted_avg']) }}</td><td>{{ $apFmt($aapV['sot_diff_adjusted_avg']) }}</td></tr>
                        <tr><td class="text-start text-muted ps-3">· correzione media</td><td>{{ $apFmt($hapV['sot_diff_avg_adjustment']) }}</td><td>{{ $apFmt($aapV['sot_diff_avg_adjustment']) }}</td></tr>
                        <tr class="table-light"><td class="text-start fw-semibold small text-muted" colspan="3">Copertura statistiche</td></tr>
                        <tr><td class="text-start text-muted ps-3">Copertura gol</td><td>{{ $apCov($hapV['goal_diff_coverage'], $hapV['matches_considered']) }}</td><td>{{ $apCov($aapV['goal_diff_coverage'], $aapV['matches_considered']) }}</td></tr>
                        <tr><td class="text-start text-muted ps-3">Copertura tiri</td><td>{{ $apCov($hapV['shot_diff_coverage'], $hapV['matches_considered']) }}</td><td>{{ $apCov($aapV['shot_diff_coverage'], $aapV['matches_considered']) }}</td></tr>
                        <tr><td class="text-start text-muted ps-3">Copertura SoT</td><td>{{ $apCov($hapV['sot_diff_coverage'], $hapV['matches_considered']) }}</td><td>{{ $apCov($aapV['sot_diff_coverage'], $aapV['matches_considered']) }}</td></tr>
                    </tbody>
                </table>
            </div>
            @endif
        </div>

    </div>
</div>

{{-- E11. Contesto campionato --}}
<div class="mt-4" id="league-context-section">
    @php
        $lcFmt  = fn(?float $v, int $dec = 2) => $v === null ? 'N/D' : number_format($v, $dec);
        $lcPct  = fn(?float $v) => $v === null ? 'N/D' : number_format($v * 100, 1) . '%';
    @endphp
    <h2 class="fs-5 fw-semibold mb-3">Contesto campionato <span class="text-muted small fw-normal">(analytics)</span></h2>
    @if($leagueContext['matches_considered'] === 0)
        <div class="card"><div class="card-body text-muted small">Dati campionato precedenti non disponibili.</div></div>
    @else
    <div class="card">
        <div class="table-responsive">
            <table class="table table-sm mb-0 align-middle">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Metrica</th>
                        <th class="pe-3 text-end">Valore</th>
                    </tr>
                </thead>
                <tbody>
                    <tr><td class="ps-3 text-muted small" colspan="2"><strong>Partite campionato (stagione in corso, ante partita)</strong></td></tr>
                    <tr>
                        <td class="ps-3">Partite considerate</td>
                        <td class="pe-3 text-end">{{ $leagueContext['matches_considered'] }}</td>
                    </tr>

                    <tr class="table-light"><td class="ps-3 fw-semibold small text-muted" colspan="2">Ambiente gol</td></tr>
                    <tr>
                        <td class="ps-3">Media gol / partita</td>
                        <td class="pe-3 text-end">{{ $lcFmt($leagueContext['avg_goals_per_match']) }}</td>
                    </tr>
                    <tr>
                        <td class="ps-3">Media gol casa</td>
                        <td class="pe-3 text-end">{{ $lcFmt($leagueContext['avg_home_goals']) }}</td>
                    </tr>
                    <tr>
                        <td class="ps-3">Media gol trasferta</td>
                        <td class="pe-3 text-end">{{ $lcFmt($leagueContext['avg_away_goals']) }}</td>
                    </tr>
                    <tr>
                        <td class="ps-3">Differenziale casa/trasferta</td>
                        <td class="pe-3 text-end">{{ $lcFmt($leagueContext['home_vs_away_goal_diff']) }}</td>
                    </tr>

                    <tr class="table-light"><td class="ps-3 fw-semibold small text-muted" colspan="2">Baseline risultati</td></tr>
                    <tr>
                        <td class="ps-3">Vittorie casa</td>
                        <td class="pe-3 text-end">{{ $lcPct($leagueContext['home_win_rate']) }}</td>
                    </tr>
                    <tr>
                        <td class="ps-3">Pareggi</td>
                        <td class="pe-3 text-end">{{ $lcPct($leagueContext['draw_rate']) }}</td>
                    </tr>
                    <tr>
                        <td class="ps-3">Vittorie trasferta</td>
                        <td class="pe-3 text-end">{{ $lcPct($leagueContext['away_win_rate']) }}</td>
                    </tr>

                    @if($leagueContext['avg_home_shots'] !== null || $leagueContext['avg_away_shots'] !== null)
                    <tr class="table-light"><td class="ps-3 fw-semibold small text-muted" colspan="2">Tiri <span class="fw-normal">({{ $leagueContext['shots_coverage'] }} / {{ $leagueContext['matches_considered'] }} partite)</span></td></tr>
                    <tr>
                        <td class="ps-3">Media tiri casa</td>
                        <td class="pe-3 text-end">{{ $lcFmt($leagueContext['avg_home_shots']) }}</td>
                    </tr>
                    <tr>
                        <td class="ps-3">Media tiri trasferta</td>
                        <td class="pe-3 text-end">{{ $lcFmt($leagueContext['avg_away_shots']) }}</td>
                    </tr>
                    @endif
                    @if($leagueContext['avg_home_shots_on_target'] !== null || $leagueContext['avg_away_shots_on_target'] !== null)
                    <tr class="table-light"><td class="ps-3 fw-semibold small text-muted" colspan="2">Tiri in porta <span class="fw-normal">({{ $leagueContext['shots_on_target_coverage'] }} / {{ $leagueContext['matches_considered'] }} partite)</span></td></tr>
                    <tr>
                        <td class="ps-3">Media SoT casa</td>
                        <td class="pe-3 text-end">{{ $lcFmt($leagueContext['avg_home_shots_on_target']) }}</td>
                    </tr>
                    <tr>
                        <td class="ps-3">Media SoT trasferta</td>
                        <td class="pe-3 text-end">{{ $lcFmt($leagueContext['avg_away_shots_on_target']) }}</td>
                    </tr>
                    @endif
                </tbody>
            </table>
        </div>
    </div>
    @endif
</div>

{{-- E12. Forma recente ponderata (time decay) --}}
<div class="mt-4" id="time-decay-section">
    @php
        $tdFmt = fn(?float $v) => $v === null ? 'N/D' : ($v > 0 ? '+' : '') . number_format($v, 2);
        $tdBlocks = [
            ['label' => $match->homeTeam->name, 'td' => $homeTimeDecay],
            ['label' => $match->awayTeam->name, 'td' => $awayTimeDecay],
        ];
    @endphp
    <h2 class="fs-5 fw-semibold mb-3">Forma recente ponderata <span class="text-muted small fw-normal">(E12 · half-life {{ $homeTimeDecay['half_life_days'] }}gg · max {{ $homeTimeDecay['max_horizon_days'] }}gg)</span></h2>
    <div class="row g-3">
        @foreach($tdBlocks as $block)
        @php $td = $block['td']; @endphp
        <div class="col-md-6">
            <div class="card h-100">
                <div class="card-header py-2 small fw-semibold">{{ $block['label'] }}</div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0 align-middle">
                        <tbody>
                            <tr class="table-light">
                                <td class="ps-3 text-muted small fw-semibold" colspan="3">Partite considerate</td>
                            </tr>
                            <tr>
                                <td class="ps-3">Partite nel range</td>
                                <td class="pe-3 text-end" colspan="2">{{ $td['matches_considered'] }}</td>
                            </tr>
                            <tr>
                                <td class="ps-3">Peso effettivo totale</td>
                                <td class="pe-3 text-end" colspan="2">{{ number_format($td['effective_weight_sum'], 3) }}</td>
                            </tr>

                            <tr class="table-light">
                                <td class="ps-3 text-muted small fw-semibold">Metrica</td>
                                <td class="text-end text-muted small fw-semibold">Raw</td>
                                <td class="pe-3 text-end text-muted small fw-semibold">Adj (E10)</td>
                            </tr>
                            <tr>
                                <td class="ps-3">
                                    Diff gol ponderata
                                    <span class="text-muted small">({{ $td['goal_matches_available'] }} match)</span>
                                </td>
                                <td class="text-end">{{ $tdFmt($td['weighted_goal_diff']) }}</td>
                                <td class="pe-3 text-end text-muted">{{ $tdFmt($td['weighted_adjusted_goal_diff']) }}</td>
                            </tr>
                            <tr>
                                <td class="ps-3">
                                    Diff tiri ponderata
                                    <span class="text-muted small">({{ $td['shot_matches_available'] }} match)</span>
                                </td>
                                <td class="text-end">{{ $tdFmt($td['weighted_shot_diff']) }}</td>
                                <td class="pe-3 text-end text-muted">{{ $tdFmt($td['weighted_adjusted_shot_diff']) }}</td>
                            </tr>
                            <tr>
                                <td class="ps-3">
                                    Diff SoT ponderata
                                    <span class="text-muted small">({{ $td['sot_matches_available'] }} match)</span>
                                </td>
                                <td class="text-end">{{ $tdFmt($td['weighted_sot_diff']) }}</td>
                                <td class="pe-3 text-end text-muted">{{ $tdFmt($td['weighted_adjusted_sot_diff']) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        @endforeach
    </div>
</div>

</details>
</div>{{-- /pane dettagli --}}

@endif

</div>{{-- /match-main --}}

{{-- Sidebar (Step 138): only data already stored; sections without data are omitted. Squalificati/città/capienza: no data source yet. --}}
<aside class="col-12 col-lg-4 rb-side" data-testid="match-sidebar">

@if(!empty($pl['standings']))
@php $stRows = $pl['standings']['rows']; $stPrev = 0; @endphp
<section class="rb-sidecard" data-testid="side-standings">
    <h3>Classifica {{ $match->competition->name }}</h3>
    <div class="table-responsive">
    <table class="table table-sm align-middle">
        <thead><tr class="text-muted"><th>#</th><th>Squadra</th><th class="text-end">PG</th><th class="text-end">Pt</th></tr></thead>
        <tbody>
        @foreach($stRows as $r)
            @if($r['position'] - $stPrev > 1)<tr><td colspan="4" class="text-center text-muted py-0">…</td></tr>@endif
            @php $stPrev = $r['position']; @endphp
            <tr class="{{ in_array($r['team_id'], $pl['standings']['focus'], true) ? 'is-focus' : '' }}">
                <td>{{ $r['position'] }}</td>
                <td><a href="{{ route('teams.show', $r['team_id']) }}" class="link-body-emphasis text-decoration-none">{{ $r['name'] }}</a></td>
                <td class="text-end">{{ $r['played'] }}</td>
                <td class="text-end fw-semibold">{{ $r['points'] }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    </div>
    <div class="text-muted small mt-1">Prima di questa partita.</div>
    <a class="more" href="{{ route('competitions.seasons.show', ['competition' => $match->competition->slug, 'season' => $match->season->year_start]) }}">Classifica completa →</a>
</section>
@endif

{{-- Without a standings table (cups, UEFA phases) the form card takes its place, so the column never starts with a gap. --}}
@if(empty($pl['standings']) && (($formLevels['home']['available'] ?? false) || ($formLevels['away']['available'] ?? false)))
<section class="rb-sidecard" data-testid="side-form">
    <h3>Forma recente</h3>
    @foreach([['name' => $match->homeTeam->name, 'f' => $formLevels['home'] ?? null], ['name' => $match->awayTeam->name, 'f' => $formLevels['away'] ?? null]] as $fr)
    <div class="d-flex justify-content-between align-items-center gap-2 py-2 {{ $loop->first ? 'border-bottom' : '' }}">
        <div class="small fw-semibold">{{ $fr['name'] }}</div>
        @if($fr['f']['available'] ?? false)
        <div class="text-end"><span class="d-inline-flex gap-1 align-middle">{{ $formPills($fr['f']) }}</span><div class="small text-muted">{{ $fr['f']['level'] }} · {{ (int) $fr['f']['points'] }}/15</div></div>
        @else
        <span class="small text-muted">n.d.</span>
        @endif
    </div>
    @endforeach
    <div class="text-muted small mt-1">Ultime 5 partite ufficiali.</div>
</section>
@endif

@if($matchViewMode === 'pre_match' && isset($homeAvailability, $awayAvailability))
<section class="rb-sidecard" data-testid="side-absences">
    <h3>Infortunati e indisponibili</h3>
    @foreach([['name' => $match->homeTeam->name, 'av' => $homeAvailability], ['name' => $match->awayTeam->name, 'av' => $awayAvailability]] as $blk)
    @php $av = $blk['av']; @endphp
    <div class="{{ $loop->first ? '' : 'mt-2' }}">
        <div class="small fw-semibold">{{ $blk['name'] }}</div>
        @if(! $av['injuries_covered'])
            <div class="small text-muted">Dato non ancora disponibile.</div>
        @elseif($av['forced_absent_count'] === 0)
            <div class="small text-muted">Nessuna assenza rilevata.</div>
        @else
            <ul class="list-unstyled small mb-0">
                @foreach(array_slice($av['absentees'], 0, 6) as $a)
                <li class="d-flex justify-content-between gap-2 border-bottom py-1"><span>{{ $availabilityPlayerNames[$a['player_id']] ?? ('Giocatore #' . $a['player_id']) }}</span><span class="text-muted text-end">{{ $a['reason'] ?? '–' }}</span></li>
                @endforeach
            </ul>
            @if(count($av['absentees']) > 6)<div class="small text-muted">+ {{ count($av['absentees']) - 6 }} altri</div>@endif
        @endif
    </div>
    @endforeach
    <a class="more d-inline-block mt-2" href="#disponibilita-rosa" data-rb-go="dettagli">Dettagli disponibilità →</a>
</section>
@endif

<section class="rb-sidecard" data-testid="side-info">
    <h3>Info partita</h3>
    <dl>
        <div><dt>Competizione</dt><dd>{{ $match->competition->name }}</dd></div>
        <div><dt>Stagione</dt><dd>{{ $match->season->name }}</dd></div>
        @if($match->matchday)<div><dt>Giornata</dt><dd>{{ $match->matchday }}</dd></div>@elseif($match->round)<div><dt>Turno</dt><dd>{{ $match->round }}</dd></div>@endif
        @if($kickoffIt)<div><dt>Data</dt><dd>{{ ucfirst($kickoffIt->translatedFormat('l j F Y')) }}</dd></div><div><dt>Orario</dt><dd>{{ $kickoffIt->format('H:i') }}</dd></div>@endif
        @if($match->venue_name)<div><dt>Stadio</dt><dd>{{ $match->venue_name }}</dd></div>@endif
        <div><dt>Stato</dt><dd>{{ $statusBadge[1] }}</dd></div>
    </dl>
</section>

@if($matchViewMode === 'pre_match' && isset($h2hMatches) && count($h2hMatches) > 0)
<section class="rb-sidecard" data-testid="side-h2h">
    <h3>Confronto diretto <span class="text-muted fw-normal small">(ultime {{ min(5, count($h2hMatches)) }})</span></h3>
    <table class="table table-sm align-middle">
        <tbody>
        @foreach(collect($h2hMatches)->take(5) as $h)
            <tr>
                <td class="text-muted text-nowrap">{{ $h->kickoff_at?->copy()->setTimezone('Europe/Rome')->format('d/m/Y') ?? '–' }}</td>
                <td>{{ $h->homeTeam->name }} - {{ $h->awayTeam->name }}</td>
                <td class="text-end fw-semibold text-nowrap"><a href="{{ route('matches.show', $h->id) }}" class="link-body-emphasis text-decoration-none">{{ $h->home_score_ft }} - {{ $h->away_score_ft }}</a></td>
            </tr>
        @endforeach
        </tbody>
    </table>
    <a class="more" href="#h2h" data-rb-go="h2h">Tutti i precedenti →</a>
</section>
@endif

</aside>
</div>{{-- /row --}}
</div>{{-- /rb-match --}}

<script>
// W/D/L badge details: dependency-free tooltip (hover, keyboard focus, tap). Content comes from the badge's data-tip-* attributes,
// built server-side with escaped team names. Positioned with fixed coordinates and clamped inside the viewport.
(function () {
    var tip = document.createElement('div');
    tip.className = 'match-tip'; tip.setAttribute('role', 'tooltip'); tip.hidden = true;
    var title = document.createElement('div'); title.className = 'match-tip-title';
    var body = document.createElement('div');
    tip.appendChild(title); tip.appendChild(body); document.body.appendChild(tip);
    var current = null;

    function place(el) {
        var r = el.getBoundingClientRect();
        tip.style.left = '0px'; tip.style.top = '0px';
        var w = tip.offsetWidth, h = tip.offsetHeight;
        var x = Math.max(8, Math.min(r.left + r.width / 2 - w / 2, window.innerWidth - w - 8));
        var y = r.top - h - 8; if (y < 8) { y = r.bottom + 8; }
        tip.style.left = x + 'px'; tip.style.top = y + 'px';
    }
    function show(el) {
        current = el;
        title.textContent = el.getAttribute('data-tip-title') || '';
        body.innerHTML = el.getAttribute('data-tip-body') || '';
        tip.hidden = false; place(el);
    }
    function hide() { tip.hidden = true; current = null; }
    function badge(t) { return t && t.closest ? t.closest('.match-badge[data-tip-body]') : null; }

    document.addEventListener('mouseover', function (e) { var b = badge(e.target); if (b) { show(b); } });
    document.addEventListener('mouseout', function (e) { var b = badge(e.target); if (b && document.activeElement !== b) { hide(); } });
    document.addEventListener('focusin', function (e) { var b = badge(e.target); if (b) { show(b); } });
    document.addEventListener('focusout', function (e) { if (badge(e.target)) { hide(); } });
    document.addEventListener('pointerdown', function (e) {           // touch: tap toggles, tap elsewhere closes
        if (e.pointerType !== 'touch') { return; }
        var b = badge(e.target);
        if (b && !(current === b && !tip.hidden)) { show(b); } else { hide(); }
    }, true);
    window.addEventListener('scroll', hide, true);
    window.addEventListener('resize', hide);
})();
</script>
<script>
// Match page tabs + shading (without JS every section stays visible).
(function () {
    var root = document.querySelector('.rb-match');
    if (!root) { return; }
    var buttons = root.querySelectorAll('[data-rb-tab]');
    function activate(name) {
        var found = false;
        buttons.forEach(function (b) { var on = b.getAttribute('data-rb-tab') === name; found = found || on; });
        if (!found) { name = 'analisi'; }
        buttons.forEach(function (b) { var on = b.getAttribute('data-rb-tab') === name; b.classList.toggle('is-active', on); b.setAttribute('aria-selected', on ? 'true' : 'false'); });
        root.querySelectorAll('.rb-pane').forEach(function (p) { p.classList.toggle('is-active', p.getAttribute('data-pane') === name); });
        // Mobile: keep the active tab visible inside the horizontally scrollable tab bar (no vertical page scroll).
        var act = root.querySelector('.rb-tabs .is-active'), bar = root.querySelector('.rb-tabs');
        if (act && bar && bar.scrollWidth > bar.clientWidth) { bar.scrollTo({ left: act.parentElement.offsetLeft - (bar.clientWidth - act.parentElement.offsetWidth) / 2, behavior: 'smooth' }); }
    }
    root.classList.add('rb-js');
    buttons.forEach(function (b) { b.addEventListener('click', function () { activate(b.getAttribute('data-rb-tab')); try { history.replaceState(null, '', '#' + b.getAttribute('data-rb-tab')); } catch (e) {} }); });
    document.querySelectorAll('[data-rb-go]').forEach(function (a) {
        a.addEventListener('click', function (e) {
            activate(a.getAttribute('data-rb-go'));
            var t = document.querySelector(a.getAttribute('href'));
            if (t) { e.preventDefault(); t.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
        });
    });
    var h = (location.hash || '').replace('#', '');
    activate(root.querySelector('[data-rb-tab="' + h + '"]') ? h : 'analisi');

    // Over/Under tables: green (Over) / red (Under) shading proportional to the displayed percentage.
    root.querySelectorAll('table').forEach(function (t) {
        var heads = t.querySelectorAll('thead tr:last-child th'); var idx = {};
        var hasOU = false; if (t.querySelectorAll('thead tr').length !== 1) { return; }
        heads.forEach(function (th, i) { var x = th.textContent.trim(); if (x === 'Over' || x === 'Under') { idx[i] = x; hasOU = true; } });
        if (!hasOU) { return; }
        t.querySelectorAll('tbody tr').forEach(function (tr) {
            var cells = tr.children;
            var off = cells.length - heads.length;           // rows with a leading rowspan/label cell
            Object.keys(idx).forEach(function (i) {
                var c = cells[parseInt(i, 10) + (off > 0 ? 0 : 0)];
                if (!c) { return; }
                var m = c.textContent.match(/(\d+(?:\.\d+)?)%/); if (!m) { return; }
                var a = Math.min(0.55, parseFloat(m[1]) / 100 * 0.6);
                c.style.backgroundColor = idx[i] === 'Over' ? 'rgba(31,157,92,' + a + ')' : 'rgba(214,69,58,' + a * 0.8 + ')';
            });
        });
    });
})();
</script>

@endsection
