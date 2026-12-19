{{-- Analisi Match · Analisi gol: every number comes from $goalMarkets (same prediction as the 1X2 block) and the season analytics already loaded. --}}
@php
    $gm = $goalMarkets;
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
    $d1 = fn ($v) => number_format((float) $v, 1, ',', '');
    $w = fn (float $p) => number_format(max(0, min(1, $p)) * 100, 1, '.', '');
    $xgH = (float) ($gm['inputs']['lambda_home'] ?? 0);
    $xgA = (float) ($gm['inputs']['lambda_away'] ?? 0);
    $xgT = $xgH + $xgA;
    $mgTop = collect($gm['multigol'])->max();
@endphp
<section class="rb-sec" id="fam-goal" data-testid="goal-markets">
    <div class="rb-sec__head">
        <span class="rb-sec__ic" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="m12 7.5 3.6 2.6-1.4 4.3H9.8L8.4 10.1z" fill="currentColor"/><path d="M12 3v4.5M3.8 9.5l4.6.6M20.2 9.5l-4.6.6M6.6 19l3.2-4.6M17.4 19l-3.2-4.6"/></svg></span>
        <div><h2>Analisi gol</h2><p>Probabilità GOAL Robetting: quanti gol e chi segna</p></div>
    </div>

    @if($xgT > 0)
    <div class="rb-box mb-3" data-testid="goal-expected">
        <div class="rb-box__t">Gol attesi in questa partita</div>
        <div class="rb-h2h" role="img" aria-label="Gol attesi: {{ $match->homeTeam->name }} {{ $d1($xgH) }}, {{ $match->awayTeam->name }} {{ $d1($xgA) }}, totale {{ $d1($xgT) }}">
            <div class="rb-h2h__team">{{ $logo('teams', $pl['logos']['home'] ?? null, $match->homeTeam->name, 'rb-mini') }}<b>{{ $d1($xgH) }}</b></div>
            <span class="rb-h2h__track rb-h2h__track--home"><i style="width: {{ $w($xgH / $xgT) }}%"></i></span>
            <span class="rb-h2h__tot"><b>{{ $d1($xgT) }}</b><small>totale</small></span>
            <span class="rb-h2h__track rb-h2h__track--away"><i style="width: {{ $w($xgA / $xgT) }}%"></i></span>
            <div class="rb-h2h__team rb-h2h__team--away">{{ $logo('teams', $pl['logos']['away'] ?? null, $match->awayTeam->name, 'rb-mini') }}<b>{{ $d1($xgA) }}</b></div>
        </div>
    </div>
    @endif

    <div class="rb-kpis" data-testid="summary-goal-ou">
        @if($sumBtts !== null)
        <div class="rb-kpi" data-testid="goal-btts">
            <div class="rb-kpi__t">Entrambe segnano</div>
            <div class="rb-yn">
                <div data-summary="goal" class="{{ $sumBtts['yes'] >= $sumBtts['no'] ? 'is-top' : '' }}"><small>Sì (Goal)</small><b data-btts="yes">{{ $pct($sumBtts['yes'] * 100) }}</b>{{ $fairSpan($sumBtts['yes']) }}</div>
                <div data-summary="nogoal" class="{{ $sumBtts['yes'] < $sumBtts['no'] ? 'is-top' : '' }}"><small>No (NoGoal)</small><b data-btts="no">{{ $pct($sumBtts['no'] * 100) }}</b>{{ $fairSpan($sumBtts['no']) }}</div>
            </div>
        </div>
        @endif
        @if($sumOu !== null)
        <div class="rb-kpi">
            <div class="rb-kpi__t">Over/Under 2,5</div>
            <div class="rb-yn">
                <div data-summary="over25" class="{{ $sumOu['over'] >= $sumOu['under'] ? 'is-top' : '' }}"><small>Over (3+ gol)</small><b>{{ $pct($sumOu['over'] * 100) }}</b>{{ $fairSpan($sumOu['over']) }}</div>
                <div data-summary="under25" class="{{ $sumOu['over'] < $sumOu['under'] ? 'is-top' : '' }}"><small>Under (0-2 gol)</small><b>{{ $pct($sumOu['under'] * 100) }}</b>{{ $fairSpan($sumOu['under']) }}</div>
            </div>
        </div>
        @endif
        @if($gfgaH !== null && $gfgaA !== null)
        <div class="rb-kpi" data-testid="summary-goals-avg">
            <div class="rb-kpi__t">Gol fatti / subiti (media)</div>
            <div class="rb-vs">
                <div>{{ $logo('teams', $pl['logos']['home'] ?? null, $match->homeTeam->name, 'rb-mini') }}<b>{{ $n2($gfgaH['gf']) }} / {{ $n2($gfgaH['ga']) }}</b><small>fatti / subiti</small></div>
                <div>{{ $logo('teams', $pl['logos']['away'] ?? null, $match->awayTeam->name, 'rb-mini') }}<b>{{ $n2($gfgaA['gf']) }} / {{ $n2($gfgaA['ga']) }}</b><small>fatti / subiti</small></div>
            </div>
        </div>
        <div class="rb-kpi" data-testid="summary-clean-sheet">
            <div class="rb-kpi__t">Porta inviolata (clean sheet)</div>
            <div class="rb-vs">
                <div>{{ $logo('teams', $pl['logos']['home'] ?? null, $match->homeTeam->name, 'rb-mini') }}<b>{{ $gfgaH['cs'] }}%</b><small>delle partite</small></div>
                <div>{{ $logo('teams', $pl['logos']['away'] ?? null, $match->awayTeam->name, 'rb-mini') }}<b>{{ $gfgaA['cs'] }}%</b><small>delle partite</small></div>
            </div>
        </div>
        @endif
    </div>
    @if($gfgaH !== null && $gfgaA !== null)<p class="rb-note">Medie e porta inviolata: partite della stagione in corso nella competizione, prima del calcio d'inizio.</p>@endif

    <div class="rb-two mt-3">
        <div class="rb-box" data-testid="goal-over-under">
            <div class="rb-box__t">Over/Under <small>· probabilità per ogni linea di gol totali</small></div>
            <table class="rb-pt">
                <thead><tr><th>Linea</th><th>Over</th><th>Under</th></tr></thead>
                <tbody>
                @foreach($gm['total_goals'] as $line => $p)
                    <tr data-line="{{ $line }}">
                        <td>{{ $line }}@if((string) $line === '2.5')<span class="rb-keymark visually-hidden"> (linea di riferimento)</span>@endif</td>
                        <td><div class="rb-p"><b>{{ $pct($p['over'] * 100) }}</b><span class="rb-p__bar"><i style="width: {{ $w($p['over']) }}%"></i></span>{{ $fairSpan($p['over']) }}</div></td>
                        <td><div class="rb-p rb-p--u"><b>{{ $pct($p['under'] * 100) }}</b><span class="rb-p__bar"><i style="width: {{ $w($p['under']) }}%"></i></span>{{ $fairSpan($p['under']) }}</div></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <div class="rb-box" data-testid="goal-multigol">
            <div class="rb-box__t">Multigol <small>· quanti gol in totale nella partita</small></div>
            <div class="rb-bars">
                @foreach($gm['multigol'] as $range => $p)
                <div class="rb-bars__row{{ $p === $mgTop ? ' is-top' : '' }}" data-multigol="{{ $range }}">
                    <span>{{ str_replace('-', '–', $range) }} gol</span>
                    <b>{{ $pct($p * 100) }}</b>
                    <span class="rb-bars__bar" role="img" aria-label="{{ $pct($p * 100) }}"><i style="width: {{ $w($p) }}%"></i></span>
                    {{ $fairSpan($p) }}
                </div>
                @endforeach
            </div>
        </div>
    </div>

    <div class="rb-box mt-3" data-testid="goal-team-goals">
        <div class="rb-box__t">Gol di ciascuna squadra <small>· probabilità che una squadra segni più (Over) o meno (Under) di una soglia</small></div>
        <div class="rb-two">
            @foreach(['home' => $match->homeTeam, 'away' => $match->awayTeam] as $tgSide => $tgTeam)
            <div>
                <div class="rb-avg__n mb-1">{{ $logo('teams', $pl['logos'][$tgSide] ?? null, $tgTeam->name, 'rb-mini') }}{{ $tgTeam->name }}</div>
                <table class="rb-pt">
                    <thead><tr><th>Linea</th><th>Over</th><th>Under</th></tr></thead>
                    <tbody>
                    @foreach($gm['team_goals'][$tgSide] as $line => $p)
                        <tr data-line="{{ $line }}" data-team="{{ $tgSide }}">
                            <td>{{ $line }}</td>
                            <td><div class="rb-p"><b>{{ $pct($p['over'] * 100) }}</b><span class="rb-p__bar"><i style="width: {{ $w($p['over']) }}%"></i></span>{{ $fairSpan($p['over']) }}</div></td>
                            <td><div class="rb-p rb-p--u"><b>{{ $pct($p['under'] * 100) }}</b><span class="rb-p__bar"><i style="width: {{ $w($p['under']) }}%"></i></span>{{ $fairSpan($p['under']) }}</div></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @endforeach
        </div>
    </div>
</section>
