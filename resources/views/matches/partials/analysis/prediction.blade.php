{{-- Analisi Match · Pronostico Robetting 1X2 (+ double chance, insight, standings/form strip). Presentation only: every number comes from
     $publicPrediction / $goalMarkets / $formLevels / standings already built by the controller. Expects the show.blade helpers. --}}
@php
    $pp = $publicPrediction;
    $ppOutcomes = [
        ['label' => '1', 'side' => 'home', 'name' => 'Vittoria ' . $match->homeTeam->name, 'prob' => $pp['probability_home'], 'odds' => $pp['fair_odds_home']],
        ['label' => 'X', 'side' => 'draw', 'name' => 'Pareggio', 'prob' => $pp['probability_draw'], 'odds' => $pp['fair_odds_draw']],
        ['label' => '2', 'side' => 'away', 'name' => 'Vittoria ' . $match->awayTeam->name, 'prob' => $pp['probability_away'], 'odds' => $pp['fair_odds_away']],
    ];
    $ppMax = max($pp['probability_home'], $pp['probability_draw'], $pp['probability_away']);
    $w = fn (float $p) => number_format(max(0, min(1, $p)) * 100, 1, '.', '');
    $dc = \App\Support\FairOdds::doubleChance($pp['probability_home'], $pp['probability_draw'], $pp['probability_away']);
    $dcNames = ['1X' => 'Casa o pareggio', 'X2' => 'Pareggio o ospite', '12' => 'Una delle due vince'];
    $stH = $standingRow((int) $match->home_team_id);
    $stA = $standingRow((int) $match->away_team_id);
    $avgPts = fn (?array $r) => $r !== null && $r['played'] > 0 ? number_format($r['points'] / $r['played'], 2, ',', '') : '–';
@endphp
<section class="rb-sec" data-testid="public-prediction">
    <div class="rb-sec__head">
        <span class="rb-sec__ic" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M5 20V12M12 20V6M19 20v-9"/></svg></span>
        <div><h2>Pronostico Robetting</h2><p>Chi vince? Le probabilità dell'esito finale (1X2)</p></div>
    </div>
    <div class="rb-pred">
        <div>
            <div class="rb-out3">
                @foreach($ppOutcomes as $o)
                @php $isTop = $o['prob'] === $ppMax; @endphp
                <div class="rb-o rb-o--{{ $o['side'] }}{{ $isTop ? ' is-top' : '' }}" data-outcome="{{ $o['label'] }}">
                    @if($isTop)<span class="rb-o__fav"><span>Più probabile</span></span>@endif
                    <div class="rb-o__lbl">{{ $o['name'] }} <small>({{ $o['label'] }})</small></div>
                    <div class="rb-o__pct" data-count>{{ $pct($o['prob'] * 100) }}</div>
                    <div class="rb-o__fair">Quota equa {{ $o['odds'] !== null ? number_format($o['odds'], 2) : '–' }}</div>
                </div>
                @endforeach
            </div>
            <div class="rb-split" role="img" aria-label="1 {{ $pct($pp['probability_home'] * 100) }}, X {{ $pct($pp['probability_draw'] * 100) }}, 2 {{ $pct($pp['probability_away'] * 100) }}">
                <i class="h" style="flex-basis: {{ $w($pp['probability_home']) }}%"></i><i class="d" style="flex-basis: {{ $w($pp['probability_draw']) }}%"></i><i class="a" style="flex-basis: {{ $w($pp['probability_away']) }}%"></i>
            </div>
            @if($dc !== null)
            <div class="rb-dc" data-testid="double-chance">
                @foreach($dc as $dcLabel => $dcProb)
                <div data-double-chance="{{ $dcLabel }}" title="Doppia chance {{ $dcLabel }}: {{ $dcNames[$dcLabel] ?? '' }}"><span>{{ $dcLabel }}</span><b>{{ $pct($dcProb * 100) }}</b>{{ $fairSpan($dcProb) }}</div>
                @endforeach
            </div>
            @endif
    @if($stH !== null && $stA !== null)
    @php
        $upCls = fn ($a, $b) => $a !== null && $b !== null && (float) $a > (float) $b ? ' is-up' : '';
        $ppgH = ($stH['played'] ?? 0) > 0 ? $stH['points'] / $stH['played'] : null;
        $ppgA = ($stA['played'] ?? 0) > 0 ? $stA['points'] / $stA['played'] : null;
    @endphp
    <div class="rb-trio" data-testid="summary-standing-strip">
        <div class="rb-trio__row rb-trio__row--head">
            <div class="rb-trio__side">{{ $logo('teams', $pl['logos']['home'] ?? null, $match->homeTeam->name, 'rb-mini') }}<span>{{ $match->homeTeam->name }}</span></div>
            <div class="rb-trio__t">In campionato</div>
            <div class="rb-trio__side rb-trio__side--away">{{ $logo('teams', $pl['logos']['away'] ?? null, $match->awayTeam->name, 'rb-mini') }}<span>{{ $match->awayTeam->name }}</span></div>
        </div>
        <div class="rb-trio__row">
            <div class="rb-trio__side"><strong class="rb-trio__num{{ $upCls($stH['points'], $stA['points']) }}" data-strip="points-home">{{ $stH['points'] }}</strong><small>{{ $stH['position'] }}° posto</small></div>
            <div class="rb-trio__t">Punti in classifica</div>
            <div class="rb-trio__side rb-trio__side--away"><strong class="rb-trio__num{{ $upCls($stA['points'], $stH['points']) }}" data-strip="points-away">{{ $stA['points'] }}</strong><small>{{ $stA['position'] }}° posto</small></div>
        </div>
        <div class="rb-trio__row">
            <div class="rb-trio__side">{{ $formPills($formLevels['home'] ?? null) ?: '–' }}</div>
            <div class="rb-trio__t">Ultime 5 partite</div>
            <div class="rb-trio__side rb-trio__side--away">{{ $formPills($formLevels['away'] ?? null) ?: '–' }}</div>
        </div>
        <div class="rb-trio__row">
            <div class="rb-trio__side"><strong class="rb-trio__num{{ $upCls($ppgH, $ppgA) }}" data-strip="avg-home">{{ $avgPts($stH) }}</strong></div>
            <div class="rb-trio__t">Media punti a partita</div>
            <div class="rb-trio__side rb-trio__side--away"><strong class="rb-trio__num{{ $upCls($ppgA, $ppgH) }}" data-strip="avg-away">{{ $avgPts($stA) }}</strong></div>
        </div>
    </div>
    <p class="rb-note">Classifica del campionato prima di questa partita.</p>
    @endif
        </div>
    </div>
    @include('matches.partials.analysis.insight', ['insightPlace' => 'inline'])
    <div class="rb-note d-flex flex-wrap justify-content-between gap-2" data-testid="summary-links">
        <span>La quota equa è 1 diviso la probabilità: non è una quota dei bookmaker.</span>
        @include('matches.partials.cta', ['href' => '#confronto-bookmaker', 'go' => 'quote', 'label' => !empty($goalComparison) ? 'Confronta con le quote bookmaker' : 'Vai a Quote e Valore', 'icon' => 'ticket', 'size' => 'inline'])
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
    <div class="rb-note" data-testid="public-prediction-fallback-note">
        Stima calcolata con il modello di riserva FULL59, non con il modello principale.
        @if($fbWhat && $fbTeams) Mancano {{ implode(' e ', $fbWhat) }} per {{ implode(', ', array_unique($fbTeams)) }}.@endif
    </div>
    @endif
    <div class="rb-note" data-testid="public-prediction-model">
        Modello: {{ $pp['fallback_used'] ? 'FULL59 (modello di riserva)' : 'Candidate47 (Latent + Structural)' }}
        · stima calcolata con i soli dati precedenti al calcio d'inizio.
    </div>
    @if($showPredictionDiagnostics ?? false)
    <div class="rb-note" data-testid="public-prediction-diagnostics">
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
                    if ($what) { $missingParts[] = implode(' + ', $what) . ' mancanti per ' . implode(', ', array_unique($teams)); }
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
</section>
