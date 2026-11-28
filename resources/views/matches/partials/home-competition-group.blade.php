{{-- Competition card of the home (UI phase 4.3, Concept E "Football Intelligence"). Presentation only. Expects $comp, $dayMatches, $competitionName and the page helpers ($logo, $pct, $statusLabel, $liveLabel, $logoIds, $predictions, $goalOverUnder). --}}
@php $uefaExtended = \App\Services\Prediction\StatFamilyScope::resolve($comp->slug) === \App\Services\Prediction\StatFamilyScope::UEFA_EXTENDED; @endphp
<section class="rb-group" data-testid="home-group" data-competition="{{ $comp->slug }}">
    <div class="rb-group__head">
        {{ $logo('leagues', $logoIds['competitions'][$comp->id] ?? null, $competitionName) }}
        <a href="{{ route('competitions.show', ['competition' => $comp->slug]) }}">{{ $competitionName }}</a>
        <span class="rb-group__count">{{ $dayMatches->count() }} {{ $dayMatches->count() === 1 ? 'partita' : 'partite' }}</span>
    </div>
    {{-- Shared column headers (desktop/tablet), only when at least one match of the competition shows probabilities. Phones show local labels instead. --}}
    @if($dayMatches->contains(fn ($m) => in_array($m->status, ['scheduled', 'live', 'finished'], true) && isset($predictions[$m->id])))
    <div class="rb-cols" data-testid="home-cols" aria-hidden="true"><span class="rb-cols__x12">Probabilità 1X2</span><span class="rb-cols__goal">GOAL 2.5</span></div>
    @endif
    @foreach($dayMatches as $match)
    @php
        $isScheduled = $match->status === 'scheduled';
        $isLive = $match->status === 'live';
        $isFinished = $match->status === 'finished';
        $hasScore = $isFinished && $match->home_score_ft !== null && $match->away_score_ft !== null;
        $hasLive = $isLive && $match->current_home_score !== null && $match->current_away_score !== null;
        $pillClass = match ($match->status) { 'live' => 'rb-pill--live', 'finished' => 'rb-pill--finished', 'scheduled' => '', default => 'rb-pill--warn' };
        // Stored pre-match estimate (generated before kickoff): shown for scheduled, live and finished matches, never for postponed/cancelled/etc.
        $prediction = ($isScheduled || $isLive || $isFinished) ? ($predictions[$match->id] ?? null) : null;
        $goal = $prediction ? ($goalOverUnder[$match->id] ?? null) : null;
        $showMarkets = $isScheduled || $isLive || $isFinished;
        $actual = null; $actualOver = null;
        if ($hasScore) {
            $actual = $match->home_score_ft > $match->away_score_ft ? '1' : ($match->home_score_ft < $match->away_score_ft ? '2' : 'X');
            $actualOver = ($match->home_score_ft + $match->away_score_ft) > 2.5;
        }
        $probs = $prediction ? [['1', $prediction['probability_home']], ['X', $prediction['probability_draw']], ['2', $prediction['probability_away']]] : [];
        $top = $prediction ? max($prediction['probability_home'], $prediction['probability_draw'], $prediction['probability_away']) : null;
        $bar = fn ($p) => number_format(max(0, min(1, (float) $p)) * 100, 1, '.', '');
        $aria1x2 = $prediction ? 'Probabilità 1X2 ' . ($isScheduled ? 'prepartita' : 'pre-match originali') . ': 1 ' . $pct($prediction['probability_home'] * 100) . ', X ' . $pct($prediction['probability_draw'] * 100) . ', 2 ' . $pct($prediction['probability_away'] * 100) : null;
        $scoreText = $hasLive ? $match->current_home_score . ' - ' . $match->current_away_score : ($hasScore ? $match->home_score_ft . ' - ' . $match->away_score_ft : null);
    @endphp
    <a href="{{ route('matches.show', $match) }}" target="_blank" rel="noopener noreferrer" class="rb-row {{ $isScheduled ? 'rb-row--noscore' : '' }}" data-testid="home-match" data-status="{{ $match->status }}">
        <div class="rb-row__when">
            <div class="rb-row__time">{{ $match->kickoff_at?->copy()->setTimezone('Europe/Rome')->format('H:i') ?? '–' }}</div>
            @if($isScheduled)
            <span class="visually-hidden">{{ $statusLabel($match->status) }}</span>
            @else
            <span class="rb-pill {{ $pillClass }}">{{ $statusLabel($match->status) }}@if($isLive && $match->live_minute !== null) {{ $match->live_minute }}'@elseif($isLive && $liveLabel($match->live_status)) {{ $liveLabel($match->live_status) }}@endif</span>
            @endif
        </div>
        <div class="rb-row__teams">
            <div class="rb-row__team">{{ $logo('teams', $logoIds['teams'][$match->home_team_id] ?? null, $match->homeTeam->name) }}<span class="n">{{ $match->homeTeam->name }}</span></div>
            <div class="rb-row__team">{{ $logo('teams', $logoIds['teams'][$match->away_team_id] ?? null, $match->awayTeam->name) }}<span class="n">{{ $match->awayTeam->name }}</span></div>
        </div>
        @if(! $isScheduled)
        <div class="rb-row__score" data-testid="home-score">
            @if($hasLive)
                <div class="is-live">{{ $match->current_home_score }}</div><div class="is-live">{{ $match->current_away_score }}</div>
            @elseif($hasScore)
                <div>{{ $match->home_score_ft }}</div><div>{{ $match->away_score_ft }}</div>
            @else
                <div class="rb-row__vs">–</div><div class="rb-row__vs">–</div>
            @endif
        </div>
        @endif
        <div class="rb-row__markets">
            @if($prediction !== null)
            <div class="rb-mkt rb-mkt--x12" data-testid="home-probs" role="group" aria-label="{{ $aria1x2 }}">
                <div class="rb-mkt__head"><span class="rb-mkt__name">Probabilità 1X2</span>@unless($isScheduled)<span class="rb-mkt__tag" data-testid="home-prematch">Pre-match</span>@endunless @if($uefaExtended)<span class="rb-mkt__tag rb-mkt__tag--exp" title="Modello addestrato sulle 5 leghe principali e applicato alle coppe UEFA fuori campione">Sperimentale</span>@endif</div>
                <div class="rb-mkt__cells">
                    @foreach($probs as [$label, $p])
                    <span class="rb-cell {{ $p === $top ? 'rb-cell--top' : '' }} {{ $actual === $label ? 'rb-cell--actual' : '' }}" @if($actual === $label) data-actual="1" title="Esito effettivo" @endif><span class="rb-cell__l">{{ $label }}</span><span class="rb-cell__v">{{ $pct($p * 100) }}</span><span class="rb-cell__bar" aria-hidden="true"><i style="width: {{ $bar($p) }}%"></i></span></span>
                    @endforeach
                </div>
            </div>
            @if($goal !== null)
            <div class="rb-panel rb-panel--goal" data-testid="home-goal" role="group" aria-label="Probabilità GOAL: Over 2.5 {{ $pct($goal['over'] * 100) }}, Under 2.5 {{ $pct($goal['under'] * 100) }}">
                <div class="rb-panel__head"><span class="rb-panel__label">GOAL 2.5</span>@unless($isScheduled)<span class="rb-mkt__tag">Pre-match</span>@endunless</div>
                @php $overTop = $goal['over'] >= $goal['under']; @endphp
                <div class="rb-panel__duo">
                    <span class="rb-opt {{ $overTop ? 'rb-opt--top' : '' }} {{ $actualOver === true ? 'rb-opt--actual' : '' }}" @if($actualOver === true) data-actual="1" title="Esito effettivo" @endif><span class="rb-opt__l">Over</span><span class="rb-opt__v">{{ $pct($goal['over'] * 100) }}</span></span>
                    <span class="rb-opt {{ $overTop ? '' : 'rb-opt--top' }} {{ $actualOver === false ? 'rb-opt--actual' : '' }}" @if($actualOver === false) data-actual="1" title="Esito effettivo" @endif><span class="rb-opt__l">Under</span><span class="rb-opt__v">{{ $pct($goal['under'] * 100) }}</span></span>
                </div>
                <div class="rb-panel__bar" aria-hidden="true"><i class="{{ $overTop ? 'is-top' : '' }}" style="width: {{ $bar($goal['over']) }}%"></i><i class="{{ $overTop ? '' : 'is-top' }}" style="width: {{ $bar($goal['under']) }}%"></i></div>
            </div>
            @else
            <div class="rb-panel rb-panel--goal rb-panel--na" data-testid="home-goal-na"><div class="rb-panel__head"><span class="rb-panel__label">GOAL</span></div><div class="rb-panel__nd">non disponibile</div></div>
            @endif
            @elseif($showMarkets)
            <div class="rb-row__na" data-testid="home-probs-na"><strong>Analisi partita</strong><small>Previsione non disponibile</small></div>
            @else
            <div class="rb-row__na" data-testid="home-no-markets"><strong>Analisi partita</strong></div>
            @endif
        </div>
        <svg class="rb-row__chev" width="10" height="16" viewBox="0 0 10 16" aria-hidden="true" focusable="false"><path d="M2 2l6 6-6 6" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
        @if($scoreText !== null)<span class="visually-hidden">{{ $scoreText }}</span>@endif
    </a>
    @endforeach
</section>
