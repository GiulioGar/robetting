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
        default     => $s,
    };
    $liveLabel = fn ($live) => match ($live) { '1H' => '1° tempo', 'HT' => 'Intervallo', '2H' => '2° tempo', 'ET' => 'Supplementari', 'P' => 'Rigori', default => null };
    $totalMatches = $matchesByCompetition->sum(fn ($g) => $g->count());
    // Weekly calendar: 7 days = two before, today, four after. A date outside that window (direct URL / date picker) gets the same
    // shape around itself (two before, four after), so the selected day is always inside the window.
    $selectedYmd = $date->format('Y-m-d');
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
    .rb-home__title h1 { font-size: 1.75rem; font-weight: 700; line-height: 1.2; margin: 0; color: var(--rbp-text); }
    .rb-home__sub { color: var(--rbp-muted); font-size: .9rem; margin-top: .25rem; }
    .rb-group { background: #fff; border: 1px solid var(--rb-line); border-radius: .75rem; margin-bottom: 1rem; box-shadow: 0 1px 2px rgba(20,57,43,.05); overflow: hidden; }
    .rb-group__head { display: flex; align-items: center; gap: .6rem; padding: .6rem .9rem; background: var(--rb-soft); border-bottom: 1px solid var(--rb-line); }
    .rb-group__head a { color: var(--rb-green); font-weight: 600; text-decoration: none; }
    .rb-group__head a:hover { text-decoration: underline; }
    .rb-group__count { margin-left: auto; font-size: .78rem; color: #5b6f66; }
    .rb-lg { position: relative; display: inline-flex; align-items: center; justify-content: center; flex: 0 0 auto; width: 1.9rem; height: 1.9rem; border-radius: 50%; background: var(--rb-soft); border: 1px solid var(--rb-line); font-size: .62rem; font-weight: 700; color: var(--rb-green); overflow: hidden; }
    .rb-lg img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: contain; padding: 3px; opacity: 0; }
    .rb-lg.ok { color: transparent; background: #fff; } .rb-lg.ok img { opacity: 1; }
    .rb-group__head .rb-lg { width: 1.6rem; height: 1.6rem; }
    .rb-row { display: grid; grid-template-columns: 4.6rem minmax(0, 1fr) 4.2rem auto; align-items: center; gap: .4rem .8rem; padding: .65rem .9rem; border-top: 1px solid var(--rb-line); color: inherit; text-decoration: none; }
    .rb-row:first-of-type { border-top: 0; }
    .rb-row:hover { background: #f7faf8; }
    .rb-row__time { font-weight: 600; color: var(--rb-green); font-size: .95rem; }
    .rb-pill { display: inline-block; margin-top: .1rem; padding: 0 .5rem; border-radius: 999px; font-size: .68rem; font-weight: 600; background: #e3ebe7; color: #2c4a3d; }
    .rb-pill--live { background: #c0392b; color: #fff; } .rb-pill--finished { background: #dff3e6; color: #146c3c; } .rb-pill--warn { background: #fdecc8; color: #7a5200; }
    .rb-row__teams { display: grid; gap: .3rem; min-width: 0; }
    .rb-row__team { display: flex; align-items: center; gap: .5rem; min-width: 0; font-weight: 500; }
    .rb-row__team span.n { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .rb-row__score { display: grid; gap: .3rem; text-align: center; font-weight: 700; font-size: 1.05rem; }
    .rb-row__score div { height: 1.9rem; display: flex; align-items: center; justify-content: center; }
    .rb-row__vs { color: #8a9a92; font-weight: 500; font-size: .85rem; }
    .rb-row__probs { display: flex; gap: .3rem; justify-content: flex-end; }
    .rb-chip { display: inline-block; min-width: 3.6rem; text-align: center; padding: .25rem .35rem; border-radius: .4rem; background: #eef1ef; font-size: .8rem; color: #33463d; white-space: nowrap; }
    .rb-chip--top { background: #dff3e6; color: #0f5132; font-weight: 700; outline: 1px solid #bfe3cd; }
    .rb-row__na { font-size: .78rem; color: #5f726a; text-align: right; }
    .rb-home__empty { background: #fff; border: 1px dashed #bcd0c6; border-radius: .75rem; padding: 1.5rem 1.25rem; text-align: center; }
    .rb-side { background: #fff; border: 1px solid var(--rb-line); border-radius: .75rem; padding: .9rem 1rem; margin-bottom: 1rem; box-shadow: 0 1px 2px rgba(20,57,43,.05); }
    .rb-side h2 { font-size: 1rem; font-weight: 600; margin: 0 0 .6rem; color: var(--rb-green); display: flex; align-items: center; gap: .55rem; }
    .rb-side h2 img { width: 2.4rem; height: 2.4rem; object-fit: cover; object-position: 50% 14%; border-radius: 50%; background: #e9f1ed; }
    .rb-side__empty { font-size: .875rem; color: #5b6f66; background: var(--rb-soft); border-radius: .5rem; padding: .75rem .85rem; }
    .rb-side ul { list-style: none; margin: 0; padding: 0; font-size: .875rem; } .rb-side li { padding: .3rem 0; border-bottom: 1px solid var(--rb-line); } .rb-side li:last-child { border-bottom: 0; }
    .rb-side li a { color: var(--rb-green); text-decoration: none; } .rb-side li a:hover { text-decoration: underline; }
    @media (min-width: 992px) { .rb-home aside.rb-home__aside { position: sticky; top: .75rem; align-self: flex-start; } }
    .rb-home__aside .rb-side:first-child { margin-top: 0; }
    @media (max-width: 575.98px) {
        .rb-home__title h1 { font-size: 1.45rem; }
        .rb-row { grid-template-columns: 4.6rem minmax(0, 1fr) 2.2rem; padding: .6rem .7rem; }
        .rb-row__probs, .rb-row__na { grid-column: 1 / -1; justify-content: flex-start; text-align: left; }
        .rb-chip { flex: 1 1 0; }
    }
</style>

<div class="rb-home" data-testid="home-dashboard">

<div class="rb-home__grid">
<div data-testid="home-main">

<header class="rb-home__title" data-testid="home-header">
    <h1>Partite del giorno</h1>
    <div class="rb-home__sub"><time datetime="{{ $date->format('Y-m-d') }}">{{ ucfirst($dateIt->translatedFormat('l j F Y')) }}</time>@if($totalMatches > 0) · {{ $totalMatches }} {{ $totalMatches === 1 ? 'partita' : 'partite' }}@endif</div>
</header>

<nav class="rb-cal" aria-label="Calendario partite" data-rb-cal data-url="{{ route('home') }}" data-today="{{ $todayDate }}" data-selected="{{ $selectedYmd }}" data-start="{{ $calStart->format('Y-m-d') }}" data-init-start="{{ $initStart->format('Y-m-d') }}" data-testid="home-calendar">
    <div class="rb-cal__strip">
        <a class="rb-cal__arrow" href="{{ route('home', ['date' => $date->copy()->subDays(7)->format('Y-m-d')]) }}" data-rb-cal-prev aria-label="Giorni precedenti (7 giorni indietro)" title="Giorni precedenti"><svg width="14" height="14" viewBox="0 0 14 14" aria-hidden="true" focusable="false"><path d="M9 2.5 4.5 7 9 11.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></a>
        <ul class="rb-cal__days" data-rb-cal-days>
            @foreach($calDays as $d)
            @php $ymd = $d->format('Y-m-d'); $isSel = $ymd === $selectedYmd; $isTod = $ymd === $todayDate; @endphp
            <li>
                <a class="rb-cal__day{{ $isSel ? ' is-selected' : '' }}{{ $isTod ? ' is-today' : '' }}" href="{{ route('home', ['date' => $ymd]) }}"
                   aria-label="{{ ucfirst($d->translatedFormat('l j F Y')) }}{{ $isTod ? ', oggi' : '' }}{{ $isSel ? ', giorno selezionato' : '' }}"{!! $isSel ? ' aria-current="date"' : '' !!}>
                    <span class="rb-cal__dow">{{ $isTod ? 'Oggi' : ucfirst($d->isoFormat('ddd')) }}</span>
                    <span class="rb-cal__num">{{ $d->format('j') }}</span>
                    <span class="rb-cal__mon">{{ $d->isoFormat('MMM') }}</span>
                </a>
            </li>
            @endforeach
        </ul>
        <a class="rb-cal__arrow" href="{{ route('home', ['date' => $date->copy()->addDays(7)->format('Y-m-d')]) }}" data-rb-cal-next aria-label="Giorni successivi (7 giorni avanti)" title="Giorni successivi"><svg width="14" height="14" viewBox="0 0 14 14" aria-hidden="true" focusable="false"><path d="M5 2.5 9.5 7 5 11.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></a>
    </div>
    <div class="rb-cal__tools">
        <a class="rb-cal__today" href="{{ route('home') }}" data-rb-cal-today>Oggi</a>
        <form method="get" action="{{ route('home') }}" class="rb-cal__picker" data-rb-cal-form>
            <label class="visually-hidden" for="rb-cal-date">Scegli una data</label>
            <input type="date" id="rb-cal-date" name="date" value="{{ $selectedYmd }}" class="rb-cal__input">
            <noscript><button type="submit" class="rb-cal__go">Vai</button></noscript>
        </form>
    </div>
    <span class="visually-hidden" role="status" aria-live="polite" data-rb-cal-status></span>
</nav>

@if($matchesByCompetition->isEmpty())
<div class="rb-home__empty" data-testid="home-empty">
    <p class="fw-semibold mb-1">Nessuna partita in programma per questo giorno.</p>
    @if($nearestPrev || $nearestNext)
    <p class="text-muted small mb-2">Giorni più vicini con partite:</p>
    <div class="d-flex justify-content-center flex-wrap gap-2">
        @if($nearestPrev)<a class="btn btn-sm btn-outline-success" href="{{ route('home', ['date' => $nearestPrev]) }}">&laquo; {{ \Carbon\Carbon::parse($nearestPrev)->format('d/m/Y') }}</a>@endif
        @if($nearestNext)<a class="btn btn-sm btn-outline-success" href="{{ route('home', ['date' => $nearestNext]) }}">{{ \Carbon\Carbon::parse($nearestNext)->format('d/m/Y') }} &raquo;</a>@endif
    </div>
    @endif
</div>
@else
    @foreach($matchesByCompetition as $competitionName => $dayMatches)
    @php $comp = $dayMatches->first()->competition; @endphp
    <section class="rb-group" data-testid="home-group" data-competition="{{ $comp->slug }}">
        <div class="rb-group__head">
            {{ $logo('leagues', $logoIds['competitions'][$comp->id] ?? null, $competitionName) }}
            <a href="{{ route('competitions.show', ['competition' => $comp->slug]) }}">{{ $competitionName }}</a>
            <span class="rb-group__count">{{ $dayMatches->count() }} {{ $dayMatches->count() === 1 ? 'partita' : 'partite' }}</span>
        </div>
        @foreach($dayMatches as $match)
        @php
            $prediction = $match->status === 'scheduled' ? ($predictions[$match->id] ?? null) : null;
            $hasScore = $match->home_score_ft !== null && $match->away_score_ft !== null;
            $isLive = $match->status === 'live';
            $hasLive = $isLive && $match->current_home_score !== null && $match->current_away_score !== null;
            $pillClass = match ($match->status) { 'live' => 'rb-pill--live', 'finished' => 'rb-pill--finished', 'scheduled' => '', default => 'rb-pill--warn' };
            $probs = $prediction ? [['1', $prediction['probability_home']], ['X', $prediction['probability_draw']], ['2', $prediction['probability_away']]] : [];
            $top = $prediction ? max($prediction['probability_home'], $prediction['probability_draw'], $prediction['probability_away']) : null;
        @endphp
        <a href="{{ route('matches.show', $match) }}" target="_blank" rel="noopener noreferrer" class="rb-row" data-testid="home-match" data-status="{{ $match->status }}">
            <div>
                <div class="rb-row__time">{{ $match->kickoff_at?->copy()->setTimezone('Europe/Rome')->format('H:i') ?? '–' }}</div>
                <span class="rb-pill {{ $pillClass }}">{{ $statusLabel($match->status) }}@if($isLive && $match->live_minute !== null) {{ $match->live_minute }}'@elseif($isLive && $liveLabel($match->live_status)) {{ $liveLabel($match->live_status) }}@endif</span>
            </div>
            <div class="rb-row__teams">
                <div class="rb-row__team">{{ $logo('teams', $logoIds['teams'][$match->home_team_id] ?? null, $match->homeTeam->name) }}<span class="n">{{ $match->homeTeam->name }}</span></div>
                <div class="rb-row__team">{{ $logo('teams', $logoIds['teams'][$match->away_team_id] ?? null, $match->awayTeam->name) }}<span class="n">{{ $match->awayTeam->name }}</span></div>
            </div>
            <div class="rb-row__score">
                @if($hasLive)
                    <div style="color:#c0392b">{{ $match->current_home_score }}</div><div style="color:#c0392b">{{ $match->current_away_score }}</div>
                @elseif($hasScore)
                    <div>{{ $match->home_score_ft }}</div><div>{{ $match->away_score_ft }}</div>
                @else
                    <div class="rb-row__vs">–</div><div class="rb-row__vs">–</div>
                @endif
            </div>
            @if($prediction !== null)
            <div class="rb-row__probs" data-testid="home-probs" title="Probabilità 1X2 Robetting (stima prepartita)">
                @foreach($probs as [$label, $p])
                <span class="rb-chip {{ $p === $top ? 'rb-chip--top' : '' }}">{{ $label }} {{ $pct($p * 100) }}</span>
                @endforeach
            </div>
            @elseif($match->status === 'scheduled')
            <div class="rb-row__na" data-testid="home-probs-na">Previsione non disponibile</div>
            @endif
            @if($hasScore || $hasLive)<span class="visually-hidden">{{ $hasLive ? $match->current_home_score . ' - ' . $match->current_away_score : $match->home_score_ft . ' - ' . $match->away_score_ft }}</span>@endif
        </a>
        @endforeach
    </section>
    @endforeach
@endif

</div>{{-- /home-main --}}

<aside class="rb-home__aside" data-testid="home-sidebar">
    <section class="rb-side" data-testid="home-tips">
        <h2><img src="{{ asset('images/robetting.png') }}" alt="" width="40" height="40">Ultimi consigli ROBETTING</h2>
        {{-- No tips/analyses store exists yet: honest empty state (no generated or invented content). --}}
        <div class="rb-side__empty" data-testid="home-tips-empty">Nessun consiglio pubblicato al momento. Le analisi disponibili sono nelle pagine delle singole partite.</div>
    </section>
</aside>
</div>{{-- /grid --}}

@if(app()->isLocal())
<div class="mt-2 text-end">
    <a href="{{ route('admin.api-football.dashboard') }}" class="text-muted small">Admin API-Football</a>
</div>
@endif

</div>{{-- /rb-home --}}

<script src="{{ asset('js/robetting-calendar.js') }}?v={{ @filemtime(public_path('js/robetting-calendar.js')) }}" defer></script>

@endsection
