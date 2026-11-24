{{-- Panoramica statistica (Step 140): one compact row per statistical family. Presentation only: every number comes from the
     analyses already computed for the page (nothing recalculated, no new lines). Families whose model does not cover the competition
     show DESCRIPTIVE history only (clearly labelled, never a prediction). Pre-match only (the variables do not exist otherwise). --}}
@php
    $ovDec = fn (?float $v) => $v === null ? 'n.d.' : number_format($v, 1, ',', '');
    $ovFair = function (float $p) {
        $f = \App\Support\FairOdds::fromProbability($p);
        return $f === null ? '–' : number_format($f, 2); // dot, like every other fair-odds figure on the page (tables, 1X2 tiles)
    };
    // The most balanced available line (over closest to 50%) and the favoured side of it.
    $ovLine = function (array $rows) use ($pct, $ovFair) {
        $best = null;
        foreach ($rows as $line => $r) {
            $d = abs($r['over'] - 0.5);
            if ($best === null || $d < $best['d']) { $best = ['line' => (string) $line, 'over' => (float) $r['over'], 'under' => (float) $r['under'], 'd' => $d]; }
        }
        if ($best === null) { return null; }
        $over = $best['over'] >= $best['under'];
        $p = $over ? $best['over'] : $best['under'];
        return ['label' => ($over ? 'Over ' : 'Under ') . $best['line'], 'p' => $pct($p * 100), 'q' => $ovFair($p)];
    };
    $unsupported = $unsupportedFamilies ?? [];
    $descr = function (string $metric, string $coverageKey) use ($scopes, $ovDec) {
        $sh = $scopes['total']['season']['home'] ?? null;
        $sa = $scopes['total']['season']['away'] ?? null;
        $h = $sh['technical'][$metric] ?? null;
        $a = $sa['technical'][$metric] ?? null;
        if ($h === null && $a === null) { return null; }
        $n = min((int) ($sh['coverage'][$coverageKey]['available_matches'] ?? 0), (int) ($sa['coverage'][$coverageKey]['available_matches'] ?? 0));
        return ['h' => $ovDec($h), 'a' => $ovDec($a), 'n' => $n];
    };

    $families = [];
    if (! empty($goalMarkets)) {
        $gi = $goalMarkets['inputs'];
        $families[] = ['key' => 'goal', 'name' => 'Goal', 'unit' => 'gol', 'state' => 'ok', 'h' => $ovDec($gi['lambda_home']), 'a' => $ovDec($gi['lambda_away']), 't' => $ovDec($gi['lambda_home'] + $gi['lambda_away']),
            'line' => $ovLine(['2.5' => $goalMarkets['total_goals']['2.5'] ?? ['over' => 0.5, 'under' => 0.5]]), 'href' => '#fam-goal'];
    }
    $defs = [
        ['corner', 'Corner', 'corner', $cornerAnalysis ?? null, 'avg_corners_for', 'corners'],
        ['sot', 'Tiri in porta', 'tiri in porta', $sotAnalysis ?? null, 'avg_shots_on_target_for', 'shots_on_target'],
        ['fouls', 'Falli', 'falli', $foulsAnalysis ?? null, 'avg_fouls_for', 'fouls'],
        ['yellows', 'Cartellini gialli', 'gialli', $yellowsAnalysis ?? null, 'avg_yellow_cards', 'yellow_cards'],
    ];
    foreach ($defs as [$k, $name, $unit, $an, $metric, $covKey]) {
        if ($an === null && in_array($k, $unsupported, true)) {
            $families[] = ['key' => $k, 'name' => $name, 'unit' => $unit, 'state' => 'unsupported', 'descr' => $descr($metric, $covKey), 'href' => '#pane-confronto', 'go' => 'confronto'];
        } elseif ($an !== null && empty($an['available'])) {
            $families[] = ['key' => $k, 'name' => $name, 'unit' => $unit, 'state' => 'insufficient', 'href' => '#fam-' . $k];
        } elseif ($an !== null) {
            $rows = $k === 'corner'
                ? collect($an['over'])->map(fn ($p, $line) => ['over' => $p, 'under' => $an['under'][$line]])->all()
                : $an['total_lines'];
            $families[] = ['key' => $k, 'name' => $name, 'unit' => $unit, 'state' => 'ok', 'h' => $ovDec($an['mu_home']), 'a' => $ovDec($an['mu_away']), 't' => $ovDec($an['expected_total']), 'line' => $ovLine($rows), 'href' => '#fam-' . $k, 'ext' => ($an['scope'] ?? null) === \App\Services\Prediction\StatFamilyScope::UEFA_EXTENDED,
                // Same threshold as the detail blocks' "Storico limitato" note (< 5 matches with data for at least one team).
                'limited' => in_array($k, ['corner', 'sot'], true)
                    ? min((int) ($an['features']['h_n10'] ?? 0), (int) ($an['features']['a_n10'] ?? 0)) < 5
                    : min((int) ($an['history']['home_team']['matches_10'] ?? 0), (int) ($an['history']['away_team']['matches_10'] ?? 0)) < 5];
        }
    }
@endphp
@if(count($families) > 0)
<div class="mt-4 rb-ov" data-testid="stats-overview">
    <h2 class="fs-5 fw-semibold mb-1">Panoramica statistica</h2>
    <p class="text-muted small mb-3">Medie attese e linea più equilibrata di ogni famiglia. Quote eque Robetting, non quote bookmaker.</p>
    @foreach($families as $f)
    <div class="rb-ov__row rb-ov__row--{{ $f['state'] }}" data-family="{{ $f['key'] }}" data-state="{{ $f['state'] }}">
        <div class="rb-ov__name">{{ $f['name'] }}@if($f['ext'] ?? false)<span class="d-block small fw-normal text-muted" data-testid="overview-extended-{{ $f['key'] }}">fuori campione</span>@endif
            @if($f['limited'] ?? false)<span class="d-block small fw-normal text-muted" data-testid="overview-limited-{{ $f['key'] }}">storico limitato</span>@endif</div>
        @if($f['state'] === 'ok')
            <div class="rb-ov__exp"><span>Casa <b>{{ $f['h'] }}</b></span><span>Trasf. <b>{{ $f['a'] }}</b></span><span>Totale <b>{{ $f['t'] }}</b></span><small class="text-muted">{{ $f['unit'] }} attesi</small></div>
            <div class="rb-ov__line">@if($f['line'])<b>{{ $f['line']['label'] }}</b> · {{ $f['line']['p'] }} <small class="text-muted">q. equa {{ $f['line']['q'] }}</small>@else<span class="text-muted">–</span>@endif</div>
        @elseif($f['state'] === 'unsupported')
            <div class="rb-ov__exp rb-ov__exp--wide text-muted">
                <span class="d-block">Nessuna previsione: competizione non coperta da questa analisi.</span>
                @if($f['descr'])<span class="d-block small mt-1" data-testid="overview-descriptive-{{ $f['key'] }}"><em>Storico, non previsione</em> · media a partita Casa <b>{{ $f['descr']['h'] }}</b>, Trasf. <b>{{ $f['descr']['a'] }}</b> <span class="text-nowrap">({{ $f['descr']['n'] }} partite con dati)</span></span>@endif
            </div>
        @else
            <div class="rb-ov__exp rb-ov__exp--wide text-muted">Dati insufficienti per la previsione di questa partita.</div>
        @endif
        <div class="rb-ov__go"><a href="{{ $f['href'] }}" data-rb-go="{{ $f['go'] ?? 'analisi' }}">{{ $f['state'] === 'unsupported' ? 'Statistiche squadre' : 'Dettaglio' }} →</a></div>
    </div>
    @endforeach
</div>
@endif
