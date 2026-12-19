{{-- Analisi Match tab (pre-match and every state that has a prediction). Order: 1X2 prediction, goals, the four statistical families,
     other averages, reading guide. Presentation only: every number is computed by the controller / services. --}}
@php
    $famIcons = [
        'corner'  => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 21V3"/><path d="M6 4h11l-3 4 3 4H6" fill="currentColor"/><path d="M3 21h8"/></svg>',
        'sot'     => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1.4" fill="currentColor"/></svg>',
        'fouls'   => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v3M5.6 5.6l2.1 2.1M3 12h3M18.4 5.6l-2.1 2.1M21 12h-3"/><circle cx="12" cy="15" r="5"/><path d="M12 13v2.5"/></svg>',
        'yellows' => '<svg viewBox="0 0 24 24"><rect x="7" y="3.5" width="10" height="15" rx="1.8" transform="rotate(10 12 11)" fill="#f2c200"/><rect x="5" y="5.5" width="10" height="15" rx="1.8" transform="rotate(-6 10 13)" fill="#fff" opacity=".9"/></svg>',
    ];
    $fmt1 = fn (?float $v) => $v === null ? 'n.d.' : number_format($v, 1, ',', '');
    $unsupported = $unsupportedFamilies ?? [];
    $scopes = $scopes ?? [];
    $seasonDescr = function (string $metric, string $coverageKey) use ($scopes, $fmt1) {
        $sh = $scopes['total']['season']['home'] ?? null;
        $sa = $scopes['total']['season']['away'] ?? null;
        $h = $sh['technical'][$metric] ?? null;
        $a = $sa['technical'][$metric] ?? null;
        if ($h === null && $a === null) { return null; }
        $n = min((int) ($sh['coverage'][$coverageKey]['available_matches'] ?? 0), (int) ($sa['coverage'][$coverageKey]['available_matches'] ?? 0));
        return ['h' => $fmt1($h), 'a' => $fmt1($a), 'n' => $n];
    };
    $nb = fn (?array $an) => $an !== null && ! empty($an['available']);
    $families = [];
    $defs = [
        ['corner', 'Analisi calci d\'angolo', 'Quanti corner si prevedono', $cornerAnalysis ?? null, 'corner', 'avg_corners_for', 'corners'],
        ['sot', 'Analisi tiri in porta', 'Quanti tiri nello specchio della porta', $sotAnalysis ?? null, 'tiri in porta', 'avg_shots_on_target_for', 'shots_on_target'],
        ['fouls', 'Analisi falli', 'Quanti falli si prevedono', $foulsAnalysis ?? null, 'falli', 'avg_fouls_for', 'fouls'],
        ['yellows', 'Analisi cartellini gialli', 'Quante ammonizioni ai giocatori si prevedono', $yellowsAnalysis ?? null, 'cartellini gialli', 'avg_yellow_cards', 'yellow_cards'],
    ];
    foreach ($defs as [$k, $title, $subtitle, $an, $unit, $metric, $covKey]) {
        $isUnsupported = $an === null && in_array($k, $unsupported, true);
        if ($an === null && ! $isUnsupported) { continue; }
        $f = $an['features'] ?? [];
        $hist = $an['history'] ?? [];
        [$rows, $avg, $avgLabels, $limited] = match ($k) {
            'corner' => [$nb($an) ? collect($an['over'])->map(fn ($p, $line) => ['over' => $p, 'under' => $an['under'][$line]])->all() : [],
                ['home' => [$f['h_for10'] ?? null, $f['h_ag10'] ?? null, (int) ($f['h_n10'] ?? 0)], 'away' => [$f['a_for10'] ?? null, $f['a_ag10'] ?? null, (int) ($f['a_n10'] ?? 0)]],
                ['fatti', 'concessi'], min((int) ($f['h_n10'] ?? 0), (int) ($f['a_n10'] ?? 0)) < 5],
            'sot' => [$an['total_lines'] ?? [],
                ['home' => [$f['h_tf10'] ?? null, $f['h_ta10'] ?? null, (int) ($f['h_n10'] ?? 0)], 'away' => [$f['a_tf10'] ?? null, $f['a_ta10'] ?? null, (int) ($f['a_n10'] ?? 0)]],
                ['fatti', 'concessi'], min((int) ($f['h_n10'] ?? 0), (int) ($f['a_n10'] ?? 0)) < 5],
            'fouls' => [$an['total_lines'] ?? [],
                ['home' => [$hist['home_team']['committed_10'] ?? null, $hist['home_team']['suffered_10'] ?? null, (int) ($hist['home_team']['matches_10'] ?? 0)],
                 'away' => [$hist['away_team']['committed_10'] ?? null, $hist['away_team']['suffered_10'] ?? null, (int) ($hist['away_team']['matches_10'] ?? 0)]],
                ['commessi', 'subiti'], min((int) ($hist['home_team']['matches_10'] ?? 0), (int) ($hist['away_team']['matches_10'] ?? 0)) < 5],
            'yellows' => [$an['total_lines'] ?? [],
                ['home' => [$hist['home_team']['received_10'] ?? null, $hist['home_team']['provoked_10'] ?? null, (int) ($hist['home_team']['matches_10'] ?? 0)],
                 'away' => [$hist['away_team']['received_10'] ?? null, $hist['away_team']['provoked_10'] ?? null, (int) ($hist['away_team']['matches_10'] ?? 0)]],
                ['ricevuti', 'provocati'], min((int) ($hist['home_team']['matches_10'] ?? 0), (int) ($hist['away_team']['matches_10'] ?? 0)) < 5],
        };
        $families[] = ['k' => $k, 'title' => $title, 'subtitle' => $subtitle, 'icon' => $famIcons[$k], 'an' => $an, 'unit' => $unit,
            'unavailable' => 'Dati insufficienti per l\'analisi dei ' . ($k === 'corner' ? 'corner' : $unit) . ' di questa partita.',
            'rows' => $rows, 'avg' => $avg, 'avgLabels' => $avgLabels, 'limited' => $limited,
            'descr' => $isUnsupported ? $seasonDescr($metric, $covKey) : null,
            'scopeNote' => $k === 'yellows' ? 'Contiamo solo i gialli attribuiti ai giocatori (esclusi cartellini allo staff, rossi e punti ammonizione).' : null];
    }

    // Other averages per match (season, every competition in the database, before kick-off): same numbers as "Confronto Squadre".
    $th = $scopes['total']['season']['home']['technical'] ?? null;
    $ta = $scopes['total']['season']['away']['technical'] ?? null;
    $otherRows = [
        ['Tiri totali', 'avg_shots_for'], ['Tiri subiti', 'avg_shots_against'], ['Tiri in porta', 'avg_shots_on_target_for'], ['Tiri in porta subiti', 'avg_shots_on_target_against'],
        ['Calci d\'angolo', 'avg_corners_for'], ['Calci d\'angolo concessi', 'avg_corners_against'], ['Falli commessi', 'avg_fouls_for'], ['Falli subiti', 'avg_fouls_against'],
        ['Cartellini gialli', 'avg_yellow_cards'], ['Cartellini rossi', 'avg_red_cards'],
    ];
    $sv = fn (string $paths) => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">' . $paths . '</svg>';
    $otherIcons = [
        'avg_shots_for'               => $sv('<circle cx="15" cy="12" r="5"/><path d="M3 9h5M2 12h6M3 15h5"/>'),
        'avg_shots_against'           => $sv('<path d="M12 3l7 3v5c0 4.5-3 8-7 10-4-2-7-5.5-7-10V6z"/>'),
        'avg_shots_on_target_for'     => $sv('<circle cx="12" cy="12" r="8"/><circle cx="12" cy="12" r="4"/><circle cx="12" cy="12" r="1" fill="currentColor"/>'),
        'avg_shots_on_target_against' => $sv('<path d="M3 19V6h18v13"/><path d="M3 10h18M3 14h18M8 6v13M13 6v13M18 6v13" stroke-width="1" opacity=".55"/>'),
        'avg_corners_for'             => $sv('<path d="M6 21V3"/><path d="M6 4h11l-3 4 3 4H6" fill="currentColor"/>'),
        'avg_corners_against'         => $sv('<path d="M6 21V3"/><path d="M6 4h11l-3 4 3 4H6"/>'),
        'avg_fouls_for'               => $sv('<path d="M4 12a5 5 0 0 0 9 3h6l1-4h-8.5A5 5 0 0 0 4 12z"/><circle cx="9" cy="12" r="1.3" fill="currentColor"/><path d="M15 8l2-3"/>'),
        'avg_fouls_against'           => $sv('<rect x="4" y="9" width="16" height="6" rx="3" transform="rotate(-35 12 12)"/><path d="M11 11h.01M13 13h.01M11 13h.01M13 11h.01"/>'),
        'avg_yellow_cards'            => '<svg viewBox="0 0 24 24"><rect x="7" y="3.5" width="10" height="16" rx="2" transform="rotate(8 12 11)" fill="#f2c200"/></svg>',
        'avg_red_cards'               => '<svg viewBox="0 0 24 24"><rect x="7" y="3.5" width="10" height="16" rx="2" transform="rotate(8 12 11)" fill="#d33a3a"/></svg>',
    ];
    $hasOther =$th !== null && $ta !== null && collect($otherRows)->contains(fn ($r) => ($th[$r[1]] ?? null) !== null || ($ta[$r[1]] ?? null) !== null);
    $fmt2 = fn (?float $v) => $v === null ? '–' : number_format($v, 2, ',', '');
@endphp

@if($publicPrediction !== null)
    @include('matches.partials.analysis.prediction')
@endif

@if(!empty($goalMarkets))
    @include('matches.partials.analysis.goals')
@endif

@foreach($families as $fam)
    @include('matches.partials.analysis.family', ['fam' => $fam])
@endforeach

@if($matchViewMode === 'pre_match' && $hasOther)
<section class="rb-sec" data-testid="other-averages">
    <div class="rb-sec__head">
        <span class="rb-sec__ic" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M4 7h10M4 12h16M4 17h7"/></svg></span>
        <div><h2>Altre statistiche</h2><p>Medie a partita in questa stagione, tutte le competizioni, prima del calcio d'inizio</p></div>
    </div>
    <div class="table-responsive">
    <table class="rb-cmp">
        <thead><tr><th>Statistica</th><th>{{ $match->homeTeam->name }}</th><th class="rb-cmp__mid" aria-hidden="true"></th><th>{{ $match->awayTeam->name }}</th></tr></thead>
        <tbody>
        @foreach($otherRows as [$oLabel, $oKey])
            @php
                $hv = $th[$oKey] ?? null; $av = $ta[$oKey] ?? null;
                $mx = max((float) ($hv ?? 0), (float) ($av ?? 0));
            @endphp
            <tr data-stat="{{ $oKey }}">
                <td><span class="rb-cmp__lbl"><span class="rb-cmp__ic" aria-hidden="true">{!! $otherIcons[$oKey] ?? '' !!}</span>{{ $oLabel }}</span></td>
                <td class="{{ $hv !== null && $av !== null && $hv > $av ? 'is-hi' : '' }}">{{ $fmt2($hv) }}</td>
                <td class="rb-cmp__mid">@if($hv !== null && $av !== null && $mx > 0)<span class="rb-cmp__bar" aria-hidden="true"><span><i style="width: {{ number_format($hv / $mx * 100, 1, '.', '') }}%"></i></span><span><i style="width: {{ number_format($av / $mx * 100, 1, '.', '') }}%"></i></span></span>@endif</td>
                <td class="{{ $hv !== null && $av !== null && $av > $hv ? 'is-hi' : '' }}">{{ $fmt2($av) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    </div>
    <p class="rb-note">In grassetto la squadra con la media più alta. Le partite senza statistiche disponibili non sono conteggiate; dettagli e sedi nella scheda <a href="#pane-confronto" data-rb-go="confronto">Confronto Squadre</a>.</p>
</section>
@endif

@if($publicPrediction !== null || !empty($goalMarkets) || collect($families)->contains(fn ($f) => $nb($f['an'])))
<section class="rb-sec" data-testid="reading-guide">
    <div class="rb-sec__head">
        <span class="rb-sec__ic" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/></svg></span>
        <div><h2>Come leggere questi numeri</h2><p>Quattro cose da sapere</p></div>
    </div>
    <dl class="rb-guide">
        <div><dt>Probabilità</dt><dd>Quanto è probabile ogni esito secondo le stime Robetting, calcolate solo con dati precedenti al calcio d'inizio.</dd></div>
        <div><dt>Quota equa</dt><dd>È 1 diviso la probabilità: la quota "giusta" secondo le nostre stime. Le quote eque non sono quote bookmaker.</dd></div>
        <div><dt>Over / Under</dt><dd>Over 2,5 = almeno 3; Under 2,5 = al massimo 2. Vale per gol, corner, tiri, falli e cartellini.</dd></div>
        <div><dt>Sperimentale</dt><dd>Stime nuove, ancora in verifica: utili come indicazione, da leggere con cautela.</dd></div>
    </dl>
</section>
@endif
