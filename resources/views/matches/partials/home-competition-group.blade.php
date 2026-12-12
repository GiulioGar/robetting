{{-- Competition card of the home (UI phase 5.4, Concept E "Football Intelligence"). Presentation only. Expects $comp, $dayMatches, $competitionName and the page helpers ($logo, $pct, $statusLabel, $liveLabel, $logoIds, $predictions, $market, $marketData, $finishedMarket). --}}
@php
    $mktLine = number_format($market['line'], 1, '.', '');
    $uefaExtended = \App\Services\Prediction\StatFamilyScope::resolve($comp->slug) === \App\Services\Prediction\StatFamilyScope::UEFA_EXTENDED;
    $totalLabels = ['goal' => 'goal', 'corner' => 'corner', 'sot' => 'tiri in porta', 'falli' => 'falli', 'gialli' => 'cartellini gialli'];
    $totalLabel = $totalLabels[$market['key']] ?? $market['label'];
    // Predictive content (scheduled + live) only: finished matches show real results and never probabilities, so they never count for the shared header.
    $predictiveCards = $dayMatches->filter(fn ($m) => in_array($m->status, ['scheduled', 'live'], true) && (isset($predictions[$m->id]) || isset($marketData[$m->id])));
    $headerBeforeId = $predictiveCards->first()?->id;
    $mktCards = $predictiveCards->filter(fn ($m) => isset($marketData[$m->id]));
    // Flags common to EVERY predictive card of this competition live once in the shared header (desktop/tablet); phones keep them per card (rb-flag--common).
    $commonExp = $market['family'] !== null && $mktCards->isNotEmpty();
    $commonOos = $commonExp && $mktCards->every(fn ($m) => ($marketData[$m->id]['scope'] ?? 'core') === 'uefa_extended');
    $anyX2 = $dayMatches->contains(fn ($m) => ($valueComparison ?? [])[$m->id]['x12'] ?? false);
    $anyOu = $market['family'] === null && $dayMatches->contains(fn ($m) => ($valueComparison ?? [])[$m->id]['ou'] ?? false);
@endphp
<section class="rb-group{{ $dayMatches->contains(fn ($m) => isset(($valueComparison ?? [])[$m->id])) ? ' rb-group--cmp' : '' }}" data-testid="home-group" data-competition="{{ $comp->slug }}">
    <div class="rb-group__head">
        {{ $logo('leagues', $logoIds['competitions'][$comp->id] ?? null, $competitionName) }}
        <a href="{{ route('competitions.show', ['competition' => $comp->slug]) }}">{{ $competitionName }}</a>
        <span class="rb-group__count">{{ $dayMatches->count() }} {{ $dayMatches->count() === 1 ? 'partita' : 'partite' }}</span>
    </div>
    @foreach($dayMatches as $match)
    @php
        $isScheduled = $match->status === 'scheduled';
        $isLive = $match->status === 'live';
        $isFinished = $match->status === 'finished';
        $hasScore = $isFinished && $match->home_score_ft !== null && $match->away_score_ft !== null;
        $hasLive = $isLive && $match->current_home_score !== null && $match->current_away_score !== null;
        $pillClass = match ($match->status) { 'live' => 'rb-pill--live', 'finished' => 'rb-pill--finished', 'scheduled' => '', default => 'rb-pill--warn' };
        // Stored pre-match estimate: scheduled and live matches only. Finished matches show real results, no probability at all.
        $showMarkets = $isScheduled || $isLive;
        $prediction = $showMarkets ? ($predictions[$match->id] ?? null) : null;
        // Selected market: independent of the 1X2 availability (the statistical families have their own stored preview).
        $goal = $showMarkets ? ($marketData[$match->id] ?? null) : null;
        $fin = $isFinished ? ($finishedMarket[$match->id] ?? null) : null;
        // Experimental theoretical comparison (scheduled, not started only; absent when disabled / not enough valid bookmakers).
        $vc = $isScheduled ? (($valueComparison ?? [])[$match->id] ?? null) : null;
        $vcx = $vc['x12'] ?? null;
        $vco = $vc['ou'] ?? null;
        $outcomeKey = ['1' => 'home', 'X' => 'draw', '2' => 'away'];
        $probs = $prediction ? [['1', $prediction['probability_home']], ['X', $prediction['probability_draw']], ['2', $prediction['probability_away']]] : [];
        $top = $prediction ? max($prediction['probability_home'], $prediction['probability_draw'], $prediction['probability_away']) : null;
        $bar = fn ($p) => number_format(max(0, min(1, (float) $p)) * 100, 1, '.', '');
        $aria1x2 = $prediction ? 'Probabilità 1X2 ' . ($isScheduled ? 'prepartita' : 'pre-match originali') . ': 1 ' . $pct($prediction['probability_home'] * 100) . ', X ' . $pct($prediction['probability_draw'] * 100) . ', 2 ' . $pct($prediction['probability_away'] * 100) : null;
        $scoreText = $hasLive ? $match->current_home_score . ' - ' . $match->current_away_score : ($hasScore ? $match->home_score_ft . ' - ' . $match->away_score_ft : null);
        $showScoreCells = ! $isScheduled && ! $isFinished;   // live and the other non-playing states keep the two-line score column
    @endphp
    @if($match->id === $headerBeforeId)
    <div class="rb-cols" data-testid="home-cols"><span class="rb-cols__x12" aria-hidden="true"><span class="rb-cols__label">Probabilità 1X2{!! $anyX2 ? ' <small>· quota media</small>' : '' !!}</span>@if($uefaExtended)<span class="rb-cols__flags" data-testid="home-cols-flags-x12"><span class="rb-mkt__tag rb-mkt__tag--exp" title="Modello addestrato sulle 5 leghe principali e applicato alle coppe UEFA fuori campione">Sperimentale</span></span>@endif</span><span class="rb-cols__market" aria-hidden="true"><span class="rb-cols__label">{{ $market['short'] }} {{ $mktLine }}{!! $anyOu ? ' <small>· quota media</small>' : '' !!}</span>@if($commonExp)<span class="rb-cols__flags" data-testid="home-cols-flags"><span class="rb-mkt__tag rb-mkt__tag--exp" title="Modello sperimentale: stima statistica a solo scopo informativo, non una raccomandazione.">Sperimentale</span>@if($commonOos)<span class="rb-mkt__tag rb-mkt__tag--exp" title="Modello addestrato sulle 5 leghe principali e applicato alle coppe UEFA fuori campione.">Fuori campione</span>@endif</span>@endif</span></div>
    @endif
    <a href="{{ route('matches.show', $match) }}" target="_blank" rel="noopener noreferrer" class="rb-row {{ $isFinished ? 'rb-row--finished' : '' }}{{ $vc !== null ? ' rb-row--cmp' : '' }}" data-testid="home-match" data-status="{{ $match->status }}">
        <div class="rb-row__when">
            <div class="rb-row__time">{{ $match->kickoff_at?->copy()->setTimezone('Europe/Rome')->format('H:i') ?? '–' }}</div>
            @if($vc !== null)<span class="rb-cmp-note" data-testid="home-cmp-note">Quota media sotto la barra</span>@endif
            @if($isScheduled)
            <span class="visually-hidden">{{ $statusLabel($match->status) }}</span>
            @else
            <span class="rb-pill {{ $pillClass }}">{{ $statusLabel($match->status) }}@if($isLive && $match->live_minute !== null) {{ $match->live_minute }}'@elseif($isLive && $liveLabel($match->live_status)) {{ $liveLabel($match->live_status) }}@endif</span>
            @endif
        </div>
        {{-- teams and score share ONE grid: every crest sits on the same vertical axis as its own name, and a score always follows its team's row even when a name wraps --}}
        <div class="rb-row__match">
            <div class="rb-row__team">{{ $logo('teams', $logoIds['teams'][$match->home_team_id] ?? null, $match->homeTeam->name) }}<span class="n">{{ $match->homeTeam->name }}</span></div>
            @if($showScoreCells)<div class="rb-row__sc{{ $hasLive ? ' is-live' : ' rb-row__vs' }}" data-testid="home-score-home">{{ $hasLive ? $match->current_home_score : '–' }}</div>@endif
            <div class="rb-row__team">{{ $logo('teams', $logoIds['teams'][$match->away_team_id] ?? null, $match->awayTeam->name) }}<span class="n">{{ $match->awayTeam->name }}</span></div>
            @if($showScoreCells)<div class="rb-row__sc{{ $hasLive ? ' is-live' : ' rb-row__vs' }}" data-testid="home-score-away">{{ $hasLive ? $match->current_away_score : '–' }}</div>@endif
            @if($isFinished)
            <div class="rb-result{{ $hasScore ? '' : ' rb-result--na' }}" data-testid="home-score">@if($hasScore)<span class="rb-result__main"><span>{{ $match->home_score_ft }}</span><span class="rb-result__sep" aria-hidden="true">–</span><span>{{ $match->away_score_ft }}</span></span>@if($match->home_score_ht !== null && $match->away_score_ht !== null)<small class="rb-result__ht" data-testid="home-ht" aria-label="Primo tempo {{ $match->home_score_ht }} a {{ $match->away_score_ht }}">1T {{ $match->home_score_ht }}–{{ $match->away_score_ht }}</small>@endif @else<span class="rb-result__sep">–</span>@endif</div>
            @endif
        </div>
        <div class="rb-row__markets{{ $isFinished ? ' rb-row__markets--final' : '' }}{{ $vc !== null ? ' rb-has-cmp' : '' }}">
            @if($isFinished)
            @if($fin !== null)
            <div class="rb-stat" data-testid="home-final-market" data-market="{{ $market['key'] }}" role="group" aria-label="Totale {{ $totalLabel }}: {{ $fin['total'] }} (casa {{ $fin['home'] }}, ospite {{ $fin['away'] }}), {{ $fin['over'] ? 'Over' : 'Under' }} {{ $mktLine }}">
                <div class="rb-stat__main"><span class="rb-stat__label">Totale {{ $totalLabel }}</span><span class="rb-stat__total" data-testid="home-final-total">{{ $fin['total'] }}</span></div>
                <div class="rb-stat__side">
                    <div class="rb-stat__verdict-row"><span class="rb-stat__verdict" data-testid="home-final-verdict" title="Esito reale rispetto alla soglia selezionata">{{ $fin['over'] ? 'Over' : 'Under' }} {{ $mktLine }}</span></div>
                    <div class="rb-stat__dist">
                    <div class="rb-stat__split"><span>Casa <b>{{ $fin['home'] }}</b></span><span>Ospite <b>{{ $fin['away'] }}</b></span></div>
                    <div class="rb-stat__bar" aria-hidden="true">@if($fin['total'] === 0)<i class="is-empty" style="width: 100%"></i>@endif @if($fin['home'] > 0)<i class="is-home" style="width: {{ number_format($fin['home'] / $fin['total'] * 100, 1, '.', '') }}%"></i>@endif @if($fin['away'] > 0)<i class="is-away" style="width: {{ number_format($fin['away'] / $fin['total'] * 100, 1, '.', '') }}%"></i>@endif </div>
                    </div>
                </div>
            </div>
            @else
            <div class="rb-row__na rb-row__na--final" data-testid="home-final-na"><strong>{{ $market['short'] }}</strong><small>Dato non disponibile</small></div>
            @endif
            @elseif($prediction !== null || $goal !== null)
            @if($prediction !== null)
            <div class="rb-mkt rb-mkt--x12" data-testid="home-probs" role="group" aria-label="{{ $aria1x2 }}">
                <div class="rb-mkt__head"><span class="rb-mkt__name">Probabilità 1X2</span>@unless($isScheduled)<span class="rb-mkt__tag" data-testid="home-prematch">Pre-match</span>@endunless @if($uefaExtended)<span class="rb-mkt__tag rb-mkt__tag--exp rb-flag--common" title="Modello addestrato sulle 5 leghe principali e applicato alle coppe UEFA fuori campione">Sperimentale</span>@endif</div>
                <div class="rb-mkt__cells">
                    @foreach($probs as [$label, $p])
                    @php $sel = $vcx[$outcomeKey[$label]] ?? null; @endphp
                    <span class="rb-cell {{ $p === $top ? 'rb-cell--top' : '' }}{{ ($sel['value'] ?? false) ? ' rb-cell--value' : '' }}"><span class="rb-cell__l">{{ $label }}</span><span class="rb-cell__v">{{ $pct($p * 100) }}</span><span class="rb-cell__bar" aria-hidden="true"><i style="width: {{ $bar($p) }}%"></i></span>@if($sel !== null)@include('matches.partials.home-quote-line', ['s' => $sel, 'label' => $label, 'marketLabel' => '1X2'])@endif</span>
                    @endforeach
                </div>
            </div>
            @else
            <div class="rb-mkt rb-mkt--x12 rb-mkt--na" data-testid="home-x12-na"><div class="rb-mkt__nd">1X2 non disponibile</div></div>
            @endif
            @if($goal !== null)
            @php $goalOos = ($goal['scope'] ?? 'core') === 'uefa_extended'; @endphp
            <div class="rb-panel rb-panel--market{{ $vco !== null ? ' rb-panel--cmp' : '' }}" data-testid="home-market" data-market="{{ $market['key'] }}" role="group" aria-label="Probabilità {{ $market['label'] }}: Over {{ $mktLine }} {{ $pct($goal['over'] * 100) }}, Under {{ $mktLine }} {{ $pct($goal['under'] * 100) }}">
                @if($market['family'] !== null)
                {{-- Experimental / out-of-sample common to the whole competition are in the shared header on wide layouts (rb-flag--common is shown again on phones); a limited history is always shown on the card. --}}
                <div class="rb-panel__flags" data-testid="home-market-flags"><span class="rb-mkt__tag rb-mkt__tag--exp rb-flag--common" title="Modello sperimentale: stima statistica a solo scopo informativo, non una raccomandazione.">Sperimentale</span>@if($goalOos)<span class="rb-mkt__tag rb-mkt__tag--exp {{ $commonOos ? 'rb-flag--common' : '' }}" title="Modello addestrato sulle 5 leghe principali e applicato alle coppe UEFA fuori campione.">Fuori campione</span>@endif @if($goal['limited'] ?? false)<span class="rb-mkt__tag rb-mkt__tag--limited" data-testid="home-limited" title="Meno di 5 partite con dati validi nelle ultime 10 per almeno una delle due squadre.">Storico limitato</span>@endif</div>
                @endif
                <div class="rb-panel__head"><span class="rb-panel__label">{{ $market['short'] }} {{ $mktLine }}</span>@unless($isScheduled)<span class="rb-mkt__tag">Pre-match</span>@endunless</div>
                @php $overTop = $goal['over'] >= $goal['under']; @endphp
                <div class="rb-panel__duo">
                    <span class="rb-opt {{ $overTop ? 'rb-opt--top' : '' }}{{ ($vco['over']['value'] ?? false) ? ' rb-opt--value' : '' }}"><span class="rb-opt__l">Over</span><span class="rb-opt__v">{{ $pct($goal['over'] * 100) }}</span>@if($vco !== null)<span class="rb-cell__bar" aria-hidden="true"><i style="width: {{ $bar($goal['over']) }}%"></i></span>@include('matches.partials.home-quote-line', ['s' => $vco['over'], 'label' => 'Over ' . $mktLine, 'marketLabel' => 'Over/Under'])@endif</span>
                    <span class="rb-opt {{ $overTop ? '' : 'rb-opt--top' }}{{ ($vco['under']['value'] ?? false) ? ' rb-opt--value' : '' }}"><span class="rb-opt__l">Under</span><span class="rb-opt__v">{{ $pct($goal['under'] * 100) }}</span>@if($vco !== null)<span class="rb-cell__bar" aria-hidden="true"><i style="width: {{ $bar($goal['under']) }}%"></i></span>@include('matches.partials.home-quote-line', ['s' => $vco['under'], 'label' => 'Under ' . $mktLine, 'marketLabel' => 'Over/Under'])@endif</span>
                </div>
                <div class="rb-panel__bar" aria-hidden="true"><i class="{{ $overTop ? 'is-top' : '' }}" style="width: {{ $bar($goal['over']) }}%"></i><i class="{{ $overTop ? '' : 'is-top' }}" style="width: {{ $bar($goal['under']) }}%"></i></div>
            </div>
            @else
            <div class="rb-panel rb-panel--market rb-panel--na" data-testid="home-market-na" data-market="{{ $market['key'] }}"><div class="rb-panel__head"><span class="rb-panel__label">{{ $market['short'] }} {{ $mktLine }}</span></div><div class="rb-panel__nd">non disponibile</div></div>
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
