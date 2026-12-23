{{-- Competition card of the home (UI phase 5.4, Concept E "Football Intelligence"). Presentation only. Expects $comp, $dayMatches, $competitionName and the page helpers ($logo, $pct, $statusLabel, $liveLabel, $logoIds, $predictions, $market, $marketData, $finishedMarket). --}}
@php
    $mktLine = number_format($market['line'], 1, '.', '');
    // Predictive market heading and its two outcomes: GOAL G/G (both teams to score) or Over/Under at the selected line.
    $mktBtts = $market['btts'] ?? false;
    $mktHead = $mktBtts ? 'G/G' : $market['short'] . ' ' . $mktLine;
    $mktSides = $mktBtts
        ? [['yes', 'GG', 'Goal (entrambe segnano)'], ['no', 'NG', 'No goal']]
        : [['over', 'Over', 'Over ' . $mktLine], ['under', 'Under', 'Under ' . $mktLine]];
    $mktQuoteLabel = $mktBtts ? 'Goal/No goal' : 'Over/Under';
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
        @if($anyX2 || $anyOu)@include('matches.partials.home-value-help', ['class' => 'rb-vh--phone', 'text' => 'VALUE'])@endif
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
        // Finished: winner in bold, loser lighter (a draw keeps both normal); timeline / halves summary between result and statistics.
        $winSide = $hasScore ? match ($match->home_score_ft <=> $match->away_score_ft) { 1 => 'home', -1 => 'away', default => null } : null;
        $tl = $isFinished ? (($finishedTimeline ?? [])[$match->id] ?? null) : null;
    @endphp
    @if($match->id === $headerBeforeId)
    <div class="rb-cols" data-testid="home-cols"><span class="rb-cols__mk"><span class="rb-cols__x12"{!! $anyX2 ? '' : ' aria-hidden="true"' !!}><span class="rb-cols__label">Probabilità 1X2{!! $anyX2 ? ' <small>· quota media</small>' : '' !!}@if($anyX2)@include('matches.partials.home-value-help')@endif</span>@if($uefaExtended)<span class="rb-cols__flags" data-testid="home-cols-flags-x12"><span class="rb-mkt__tag rb-mkt__tag--exp" title="Modello addestrato sulle 5 leghe principali e applicato alle coppe UEFA fuori campione">Sperimentale</span></span>@endif</span><span class="rb-cols__market"{!! $anyOu && ! $anyX2 ? '' : ' aria-hidden="true"' !!}><span class="rb-cols__label">{{ $mktHead }}{!! $anyOu ? ' <small>· quota media</small>' : '' !!}@if($anyOu && ! $anyX2)@include('matches.partials.home-value-help')@endif</span>@if($commonExp)<span class="rb-cols__flags" data-testid="home-cols-flags"><span class="rb-mkt__tag rb-mkt__tag--exp" title="Modello sperimentale: stima statistica a solo scopo informativo, non una raccomandazione.">Sperimentale</span>@if($commonOos)<span class="rb-mkt__tag rb-mkt__tag--exp" title="Modello addestrato sulle 5 leghe principali e applicato alle coppe UEFA fuori campione.">Fuori campione</span>@endif</span>@endif</span></span></div>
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
            <div class="rb-row__team{{ $winSide === 'home' ? ' is-win' : ($winSide === 'away' ? ' is-loss' : '') }}">{{ $logo('teams', $logoIds['teams'][$match->home_team_id] ?? null, $match->homeTeam->name) }}<span class="n" title="{{ $match->homeTeam->name }}">{{ $match->homeTeam->name }}</span></div>
            @if($showScoreCells)<div class="rb-row__sc{{ $hasLive ? ' is-live' : ' rb-row__vs' }}" data-testid="home-score-home">{{ $hasLive ? $match->current_home_score : '–' }}</div>@endif
            <div class="rb-row__team{{ $winSide === 'away' ? ' is-win' : ($winSide === 'home' ? ' is-loss' : '') }}">{{ $logo('teams', $logoIds['teams'][$match->away_team_id] ?? null, $match->awayTeam->name) }}<span class="n" title="{{ $match->awayTeam->name }}">{{ $match->awayTeam->name }}</span></div>
            @if($showScoreCells)<div class="rb-row__sc{{ $hasLive ? ' is-live' : ' rb-row__vs' }}" data-testid="home-score-away">{{ $hasLive ? $match->current_away_score : '–' }}</div>@endif
            @if($isFinished)
            <div class="rb-result{{ $hasScore ? '' : ' rb-result--na' }}" data-testid="home-score">@if($hasScore)<span class="rb-result__main"><span>{{ $match->home_score_ft }}</span><span class="rb-result__sep" aria-hidden="true">–</span><span>{{ $match->away_score_ft }}</span></span>@if($match->home_score_ht !== null && $match->away_score_ht !== null)<small class="rb-result__ht" data-testid="home-ht" aria-label="Primo tempo {{ $match->home_score_ht }} a {{ $match->away_score_ht }}">1T {{ $match->home_score_ht }}–{{ $match->away_score_ht }}</small>@endif @else<span class="rb-result__sep">–</span>@endif</div>
            @endif
        </div>
        <div class="rb-row__markets{{ $isFinished ? ' rb-row__markets--final' : '' }}{{ $vc !== null ? ' rb-has-cmp' : '' }}">
            @if($isFinished)
            @if($tl !== null && $tl['mode'] === 'events')
            {{-- goal / red-card timeline: home marks above the axis, away below; dots pop in order on load --}}
            <div class="rb-tl" data-testid="home-timeline" role="img" aria-label="{{ collect($tl['marks'])->pluck('title')->implode(', ') ?: 'Nessun gol' }}">
                <span class="rb-tl__axis"></span><span class="rb-tl__ht" style="left: {{ number_format(45 / $tl['end'] * 100, 1, '.', '') }}%"></span>@if($tl['end'] > 90)<span class="rb-tl__ht rb-tl__ht--et" style="left: 75.0%"></span>@endif
                @foreach($tl['marks'] as $mk)<span class="rb-tl__mk rb-tl__mk--{{ $mk['side'] }} rb-tl__mk--{{ $mk['kind'] }}{{ $mk['lane'] ? ' is-lane1' : '' }}{{ $mk['pos'] < 20 ? ' is-start' : ($mk['pos'] > 80 ? ' is-end' : '') }}" style="left: {{ $mk['pos'] }}%; --i: {{ $loop->index }}"><span class="rb-tl__tip" aria-hidden="true"><b><i class="rb-tl__ic"></i>{{ $mk['head'] }}</b>{{ $mk['player'] ? $mk['player'] . ' · ' : '' }}{{ $mk['side'] === 'home' ? $match->homeTeam->name : $match->awayTeam->name }}</span></span>@endforeach
            </div>
            @elseif($tl !== null)
            {{-- no usable events: the same axis with the goals of each half (home above, away below) from the stored scores; no minute is invented --}}
            <div class="rb-tl rb-tl--halves" data-testid="home-halves" role="img" aria-label="Primo tempo {{ $tl['first'][0] }} a {{ $tl['first'][1] }}, secondo tempo {{ $tl['second'][0] }} a {{ $tl['second'][1] }}{{ $tl['tag'] ? ', ' . $tl['tag'] : '' }}">
                <span class="rb-tl__axis"><span class="rb-tl__ht" style="left: 50.0%"></span>@foreach([[$tl['first'], 25], [$tl['second'], 75]] as $hi => [$half, $x])@if($half[0])<span class="rb-tl__cnt rb-tl__cnt--home" style="left: {{ $x }}%; --i: {{ $hi }}">{{ $half[0] }}<span class="rb-tl__tip" aria-hidden="true"><b><i class="rb-tl__ic"></i>{{ $hi ? '2°' : '1°' }} tempo · {{ $half[0] }} gol</b>{{ $match->homeTeam->name }}</span></span>@endif @if($half[1])<span class="rb-tl__cnt rb-tl__cnt--away" style="left: {{ $x }}%; --i: {{ $hi }}">{{ $half[1] }}<span class="rb-tl__tip" aria-hidden="true"><b><i class="rb-tl__ic"></i>{{ $hi ? '2°' : '1°' }} tempo · {{ $half[1] }} gol</b>{{ $match->awayTeam->name }}</span></span>@endif @endforeach</span>
                @if($tl['tag'])<span class="rb-tl__tag" data-testid="home-halves-tag">{{ $tl['tag'] }}</span>@endif
            </div>
            @endif
            @if($fin !== null && $market['family'] === null)
            {{-- GOAL: real outcomes only (1X2 result, both teams to score, Over/Under at the selected threshold) --}}
            @php
                $finOutcome = $fin['home'] > $fin['away'] ? '1' : ($fin['home'] < $fin['away'] ? '2' : 'X');
                $finBtts = $fin['home'] > 0 && $fin['away'] > 0;
            @endphp
            <div class="rb-out" data-testid="home-final-market" data-market="{{ $market['key'] }}" role="group" aria-label="Esito {{ $finOutcome }}, entrambe segnano {{ $finBtts ? 'sì' : 'no' }}, {{ $fin['over'] ? 'Over' : 'Under' }} {{ $mktLine }}">
                <div class="rb-out__x12"><span class="rb-out__cell"><small>Esito</small><b data-testid="home-final-outcome">{{ $finOutcome }}</b></span></div>
                <div class="rb-out__goal">
                    <span class="rb-out__cell"><small>Entrambe segnano</small><b data-testid="home-final-btts">{{ $finBtts ? 'Sì' : 'No' }}</b></span>
                    <span class="rb-out__cell"><small>U/O {{ $mktLine }}</small><b data-testid="home-final-verdict" title="Esito reale rispetto alla soglia selezionata">{{ $fin['over'] ? 'Over' : 'Under' }}</b></span>
                </div>
            </div>
            @elseif($fin !== null)
            {{-- Statistical families: head-to-head. Total in the centre badge, home bar grows to the left and away bar to the right,
                 each as long as its share of the total; no Over/Under. --}}
            @php
                $duelIcons = [
                    'corner' => '<path d="M4 14V2"/><path d="M4 2.5h7.5L9.5 5l2 2.5H4" fill="currentColor"/>',
                    'sot'    => '<circle cx="8" cy="8" r="6"/><circle cx="8" cy="8" r="3"/><circle cx="8" cy="8" r=".8" fill="currentColor"/>',
                    'falli'  => '<circle cx="6" cy="10" r="3.5"/><path d="M8.6 7.6 14 5.5v3l-4.4 1.2"/><path d="M5 3.5 6 1.5M8.5 4l1.5-1.5"/>',
                    'gialli' => '<rect x="4.5" y="2" width="7" height="11" rx="1.2" transform="rotate(12 8 7.5)" fill="#f2c200" stroke="#f2c200"/>',
                ];
                $duelLead = $fin['home'] === $fin['away'] ? null : ($fin['home'] > $fin['away'] ? 'home' : 'away');
                $duelPct = fn (int $v) => $fin['total'] > 0 ? number_format($v / $fin['total'] * 100, 1, '.', '') : '0.0';
            @endphp
            <div class="rb-duel{{ $fin['total'] === 0 ? ' is-empty' : '' }}" data-testid="home-final-market" data-market="{{ $market['key'] }}" role="group" aria-label="Totale {{ $totalLabel }}: {{ $fin['total'] }} (casa {{ $fin['home'] }}, ospite {{ $fin['away'] }})">
                <b class="rb-duel__n{{ $duelLead === 'home' ? ' is-lead' : '' }}" data-testid="home-final-home" title="Casa">{{ $fin['home'] }}</b>
                <span class="rb-duel__track rb-duel__track--home" aria-hidden="true">@if($fin['home'] > 0)<i class="is-home" style="width: {{ $duelPct($fin['home']) }}%"></i>@endif</span>
                <span class="rb-duel__total" title="Totale {{ $totalLabel }}"><svg viewBox="0 0 16 16" width="12" height="12" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">{!! $duelIcons[$market['key']] ?? '' !!}</svg><b data-testid="home-final-total">{{ $fin['total'] }}</b></span>
                <span class="rb-duel__track rb-duel__track--away" aria-hidden="true">@if($fin['away'] > 0)<i class="is-away" style="width: {{ $duelPct($fin['away']) }}%"></i>@endif</span>
                <b class="rb-duel__n{{ $duelLead === 'away' ? ' is-lead' : '' }}" data-testid="home-final-away" title="Ospite">{{ $fin['away'] }}</b>
            </div>
            @else
            <div class="rb-row__na rb-row__na--final" data-testid="home-final-na"><strong>{{ $market['short'] }}</strong><small>Dato non disponibile</small></div>
            @endif
            @elseif($prediction !== null || $goal !== null)
            @if($prediction !== null)
            <div class="rb-mkt rb-mkt--x12" data-testid="home-probs" role="group" aria-label="{{ $aria1x2 }}">
                <div class="rb-mkt__head"><span class="rb-mkt__name">Probabilità 1X2</span>@unless($isScheduled)<span class="rb-mkt__tag" data-testid="home-prematch">Pre-match</span>@endunless @if($uefaExtended)<span class="rb-mkt__tag rb-mkt__tag--exp rb-flag--common" title="Modello addestrato sulle 5 leghe principali e applicato alle coppe UEFA fuori campione">Sperimentale</span>@endif @if($prediction->features_json['limited_history'] ?? false)<span class="rb-mkt__tag rb-mkt__tag--limited" data-testid="home-x12-limited" title="Almeno una delle due squadre ha giocato poche partite in questo campionato: stima meno sicura.">Storico limitato</span>@endif</div>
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
            <div class="rb-panel rb-panel--market{{ $vco !== null ? ' rb-panel--cmp' : '' }}" data-testid="home-market" data-market="{{ $market['key'] }}" role="group" aria-label="Probabilità {{ $mktBtts ? 'Goal/No goal' : $market['label'] }}: {{ $mktSides[0][2] }} {{ $pct($goal[$mktSides[0][0]] * 100) }}, {{ $mktSides[1][2] }} {{ $pct($goal[$mktSides[1][0]] * 100) }}">
                @if($market['family'] !== null)
                {{-- Experimental / out-of-sample common to the whole competition are in the shared header on wide layouts (rb-flag--common is shown again on phones); a limited history is always shown on the card. --}}
                <div class="rb-panel__flags" data-testid="home-market-flags"><span class="rb-mkt__tag rb-mkt__tag--exp rb-flag--common" title="Modello sperimentale: stima statistica a solo scopo informativo, non una raccomandazione.">Sperimentale</span>@if($goalOos)<span class="rb-mkt__tag rb-mkt__tag--exp {{ $commonOos ? 'rb-flag--common' : '' }}" title="Modello addestrato sulle 5 leghe principali e applicato alle coppe UEFA fuori campione.">Fuori campione</span>@endif @if($goal['limited'] ?? false)<span class="rb-mkt__tag rb-mkt__tag--limited" data-testid="home-limited" title="Meno di 5 partite con dati validi nelle ultime 10 per almeno una delle due squadre.">Storico limitato</span>@endif</div>
                @endif
                <div class="rb-panel__head"><span class="rb-panel__label">{{ $mktHead }}</span>@unless($isScheduled)<span class="rb-mkt__tag">Pre-match</span>@endunless</div>
                @php
                    [$sideA, $sideB] = [$mktSides[0][0], $mktSides[1][0]];
                    $overTop = $goal[$sideA] >= $goal[$sideB];
                @endphp
                <div class="rb-panel__duo">
                    @foreach($mktSides as $si => [$sKey, $sLabel, $sLong])
                    @php $sTop = $si === 0 ? $overTop : ! $overTop; @endphp
                    <span class="rb-opt {{ $sTop ? 'rb-opt--top' : '' }}{{ ($vco[$sKey]['value'] ?? false) ? ' rb-opt--value' : '' }}"><span class="rb-opt__l">{{ $sLabel }}</span><span class="rb-opt__v">{{ $pct($goal[$sKey] * 100) }}</span>@if(isset($vco[$sKey]))<span class="rb-cell__bar" aria-hidden="true"><i style="width: {{ $bar($goal[$sKey]) }}%"></i></span>@include('matches.partials.home-quote-line', ['s' => $vco[$sKey], 'label' => $sLong, 'marketLabel' => $mktQuoteLabel])@endif</span>
                    @endforeach
                </div>
                <div class="rb-panel__bar" aria-hidden="true"><i class="{{ $overTop ? 'is-top' : '' }}" style="width: {{ $bar($goal[$sideA]) }}%"></i><i class="{{ $overTop ? '' : 'is-top' }}" style="width: {{ $bar($goal[$sideB]) }}%"></i></div>
            </div>
            @else
            <div class="rb-panel rb-panel--market rb-panel--na" data-testid="home-market-na" data-market="{{ $market['key'] }}"><div class="rb-panel__head"><span class="rb-panel__label">{{ $mktHead }}</span></div><div class="rb-panel__nd">non disponibile</div></div>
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
