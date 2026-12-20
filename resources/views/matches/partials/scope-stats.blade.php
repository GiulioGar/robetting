{{-- Confronto Squadre, ONE scope ($sc from MatchController::scopeData): season, form, latest matches, home/away, goal trends.
     Presentation only: every number comes from the scope data; the page header (toggle + teams) lives in show.blade.php. --}}
@php
    $k = $sc['key'];
    $teamsCs = [
        'home' => ['name' => $match->homeTeam->name, 'ext' => $pl['logos']['home'] ?? null],
        'away' => ['name' => $match->awayTeam->name, 'ext' => $pl['logos']['away'] ?? null],
    ];
    $vnp = ['W' => 'V', 'D' => 'N', 'L' => 'P'];
    $verdicts = ['V' => 'Vittoria', 'N' => 'Pareggio', 'P' => 'Sconfitta'];
    $n2 = fn (?float $v) => $v === null ? '–' : number_format($v, 2, ',', '');
    $pctTxt = fn (?float $p) => $p === null ? '–' : number_format($p, 0) . '%';
    $dayIt = fn ($d, string $f = 'D j M Y') => $d ? ucfirst($d->copy()->setTimezone('Europe/Rome')->locale('it')->translatedFormat($f)) : '';
    // V/N/P pill with the floating match card (same card as the hero pills; data-ftip="cs" keeps it apart from the hero count).
    $tipPill = function (array $u) use ($logo, $vnp, $verdicts, $dayIt) {
        $r = $vnp[$u['result']] ?? 'N';
        $mineHome = $u['venue'] === 'C';
        $team = fn (string $name, ?string $ext, bool $mine) => '<span class="rb-ftip__team' . ($mine ? ' is-mine' : '') . '">' . $logo('teams', $ext, $name, 'rb-ftip__logo') . '<span>' . e($name) . '</span></span>';
        $label = $verdicts[$r] . ': ' . $u['home'] . ' ' . $u['home_score'] . '-' . $u['away_score'] . ' ' . $u['away'] . ', ' . $dayIt($u['date'], 'd/m/Y');
        $comp = ($u['competition'] ?? '') . ($u['phase_label'] ? ' · ' . $u['phase_label'] : '');

        return new \Illuminate\Support\HtmlString('<span class="rb-pill rb-pill--' . $r . ' rb-pill--tip" tabindex="0" role="button" aria-label="' . e($label) . '" data-ftip="cs">' . $r
            . '<span class="rb-ftip__src" hidden>'
            . '<span class="rb-ftip__top rb-ftip__top--' . $r . '"><b>' . $verdicts[$r] . '</b><span>' . e($dayIt($u['date'])) . '</span></span>'
            . '<span class="rb-ftip__mid">' . $team($u['home'], $u['home_ext'] ?? null, $mineHome)
            . '<span class="rb-ftip__score">' . $u['home_score'] . '<i>–</i>' . $u['away_score'] . '</span>'
            . $team($u['away'], $u['away_ext'] ?? null, ! $mineHome) . '</span>'
            . '<span class="rb-ftip__foot">' . e($comp) . ' · ' . ($mineHome ? 'In casa' : 'In trasferta') . '</span>'
            . '</span></span>');
    };
    // Wins / draws / losses as one bar (shares of the matches played).
    $wdl = function (array $s) {
        $p = max(1, (int) $s['matches_played']);
        $seg = fn (string $c, int $n, string $t) => $n > 0 ? '<i class="' . $c . '" style="flex-basis: ' . number_format($n / $p * 100, 2, '.', '') . '%" title="' . $n . ' ' . $t . '"></i>' : '';

        return new \Illuminate\Support\HtmlString('<div class="rb-wdl" aria-hidden="true">'
            . $seg('v', (int) $s['wins'], $s['wins'] === 1 ? 'vittoria' : 'vittorie')
            . $seg('n', (int) $s['draws'], $s['draws'] === 1 ? 'pareggio' : 'pareggi')
            . $seg('p', (int) $s['losses'], $s['losses'] === 1 ? 'sconfitta' : 'sconfitte') . '</div>'
            . '<div class="rb-wdl__lg"><span><i class="v"></i>' . (int) $s['wins'] . ' V</span><span><i class="n"></i>' . (int) $s['draws'] . ' N</span><span><i class="p"></i>' . (int) $s['losses'] . ' P</span></div>');
    };
    // Animated ring (0-100) for a share of matches.
    $ring = function (?float $p, string $label, string $hint) {
        $v = $p === null ? 0 : max(0, min(100, $p));

        return new \Illuminate\Support\HtmlString('<div class="rb-ring" title="' . e($hint) . '"><svg viewBox="0 0 40 40" aria-hidden="true"><circle class="rb-ring__bg" cx="20" cy="20" r="16" pathLength="100"/>'
            . '<circle class="rb-ring__v" cx="20" cy="20" r="16" pathLength="100" style="stroke-dasharray: ' . number_format($v, 1, '.', '') . ' 100"/></svg>'
            . '<b' . ($p === null ? '' : ' data-count') . '>' . ($p === null ? '–' : number_format($p, 0) . '%') . '</b><small>' . e($label) . '</small></div>');
    };
    $sv = fn (string $paths) => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">' . $paths . '</svg>';
    $ic = [
        'goal'   => $sv('<circle cx="12" cy="12" r="9"/><path d="M12 7l3.5 2.5-1.3 4h-4.4l-1.3-4z"/><path d="M12 3v4M20.5 9.5l-5 0M3.5 9.5h5M7 20l2.8-6.5M17 20l-2.8-6.5"/>'),
        'shield' => $sv('<path d="M12 3l7 3v5c0 4.5-3 8-7 10-4-2-7-5.5-7-10V6z"/>'),
        'diff'   => $sv('<path d="M5 12h14M12 5v14"/>'),
        'avg'    => $sv('<path d="M4 19V9M10 19V5M16 19v-7M22 19H2"/>'),
        'shot'   => $sv('<circle cx="15" cy="12" r="5"/><path d="M3 9h5M2 12h6M3 15h5"/>'),
        'target' => $sv('<circle cx="12" cy="12" r="8"/><circle cx="12" cy="12" r="4"/><circle cx="12" cy="12" r="1" fill="currentColor"/>'),
        'corner' => $sv('<path d="M6 21V3"/><path d="M6 4h11l-3 4 3 4H6" fill="currentColor"/>'),
        'yellow' => '<svg viewBox="0 0 24 24"><rect x="7" y="3.5" width="10" height="16" rx="2" transform="rotate(8 12 11)" fill="#f2c200"/></svg>',
        'red'    => '<svg viewBox="0 0 24 24"><rect x="7" y="3.5" width="10" height="16" rx="2" transform="rotate(8 12 11)" fill="#d33a3a"/></svg>',
        'home'   => $sv('<path d="M3 11l9-7 9 7"/><path d="M5 10v10h14V10"/><path d="M10 20v-6h4v6"/>'),
        'away'   => $sv('<path d="M2 16l20-8-3 9-6-2-3 5-1-6z"/>'),
    ];
    $hs = $sc['season']['home']['summary']; $as = $sc['season']['away']['summary'];
    $ht = $sc['season']['home']['technical']; $at = $sc['season']['away']['technical'];
    $hasSeason = $hs['matches_played'] > 0 || $as['matches_played'] > 0;
    $signed = fn (int $v) => ($v > 0 ? '+' : '') . $v;
    // [label, icon, home value, away value, printed home, printed away, mirrored bar?]
    $groups = [
        'Gol' => [
            ['Gol fatti', 'goal', $hs['goals_for'], $as['goals_for'], (string) $hs['goals_for'], (string) $as['goals_for'], true],
            ['Gol subiti', 'shield', $hs['goals_against'], $as['goals_against'], (string) $hs['goals_against'], (string) $as['goals_against'], true],
            ['Differenza reti', 'diff', $hs['goal_difference'], $as['goal_difference'], $signed($hs['goal_difference']), $signed($as['goal_difference']), false],
            ['Gol fatti a partita', 'avg', $hs['avg_goals_for'], $as['avg_goals_for'], $n2($hs['avg_goals_for']), $n2($as['avg_goals_for']), true],
            ['Gol subiti a partita', 'avg', $hs['avg_goals_against'], $as['avg_goals_against'], $n2($hs['avg_goals_against']), $n2($as['avg_goals_against']), true],
            ['Gol totali a partita', 'avg', $hs['avg_total_goals'], $as['avg_total_goals'], $n2($hs['avg_total_goals']), $n2($as['avg_total_goals']), true],
        ],
        'Tiri e calci d\'angolo (a partita)' => [
            ['Tiri', 'shot', $ht['avg_shots_for'] ?? null, $at['avg_shots_for'] ?? null],
            ['Tiri subiti', 'shield', $ht['avg_shots_against'] ?? null, $at['avg_shots_against'] ?? null],
            ['Tiri in porta', 'target', $ht['avg_shots_on_target_for'] ?? null, $at['avg_shots_on_target_for'] ?? null],
            ['Tiri in porta subiti', 'shield', $ht['avg_shots_on_target_against'] ?? null, $at['avg_shots_on_target_against'] ?? null],
            ['Calci d\'angolo', 'corner', $ht['avg_corners_for'] ?? null, $at['avg_corners_for'] ?? null],
            ['Calci d\'angolo concessi', 'corner', $ht['avg_corners_against'] ?? null, $at['avg_corners_against'] ?? null],
        ],
        'Cartellini (a partita)' => [
            ['Gialli', 'yellow', $ht['avg_yellow_cards'] ?? null, $at['avg_yellow_cards'] ?? null],
            ['Rossi', 'red', $ht['avg_red_cards'] ?? null, $at['avg_red_cards'] ?? null],
        ],
    ];
@endphp

{{-- 1. La stagione a confronto --}}
<section class="rb-sec rb-sec--cs" data-testid="cs-season-{{ $k }}">
    <div class="rb-sec__head">
        <span class="rb-sec__ic" aria-hidden="true">{!! $sv('<path d="M8 21h8M12 17v4M7 4h10v5a5 5 0 0 1-10 0z"/><path d="M17 5h3v2a3 3 0 0 1-3 3M7 5H4v2a3 3 0 0 0 3 3"/>') !!}</span>
        <div><h2>La stagione a confronto</h2><p>Risultati e numeri fino a questa partita</p></div>
    </div>
    @if(! $hasSeason)
        <p class="rb-cs-empty">Nessuna partita giocata finora in questa stagione.</p>
    @else
    <div class="rb-cs-teams">
        @foreach(['home' => $hs, 'away' => $as] as $side => $s)
        <div class="rb-cs-team rb-cs-team--{{ $side }}" data-team="{{ $side }}">
            <div class="rb-cs-team__id">{{ $logo('teams', $teamsCs[$side]['ext'], $teamsCs[$side]['name'], 'rb-cs-crest') }}<span>{{ $teamsCs[$side]['name'] }}</span></div>
            <div class="rb-cs-team__pts"><b data-count>{{ $s['points'] }}</b><span>punti<small>in {{ $s['matches_played'] }} {{ $s['matches_played'] === 1 ? 'partita' : 'partite' }}</small></span></div>
            {{ $wdl($s) }}
        </div>
        @endforeach
        <span class="rb-cs-teams__vs" aria-hidden="true">VS</span>
    </div>
    <div class="table-responsive">
    <table class="rb-cmp rb-cmp--cs">
        <thead><tr><th>&nbsp;</th><th>{{ $match->homeTeam->name }}</th><th class="rb-cmp__mid" aria-hidden="true"></th><th>{{ $match->awayTeam->name }}</th></tr></thead>
        @foreach($groups as $gLabel => $rows)
            @php $rows = array_values(array_filter($rows, fn ($r) => $r[2] !== null || $r[3] !== null)); @endphp
            @continue($rows === [])
            <tbody>
            <tr class="rb-cmp__grp"><td colspan="4">{{ $gLabel }}</td></tr>
            @foreach($rows as $r)
                @php
                    [$lbl, $icon, $hv, $av] = $r;
                    $hp = $r[4] ?? $n2($hv); $ap = $r[5] ?? $n2($av); $bar = $r[6] ?? true;
                    $mx = max(abs((float) ($hv ?? 0)), abs((float) ($av ?? 0)));
                @endphp
                <tr>
                    <td><span class="rb-cmp__lbl"><span class="rb-cmp__ic" aria-hidden="true">{!! $ic[$icon] !!}</span>{{ $lbl }}</span></td>
                    <td class="{{ $hv !== null && $av !== null && $hv > $av ? 'is-hi' : '' }}">{{ $hp }}</td>
                    <td class="rb-cmp__mid">@if($bar && $hv !== null && $av !== null && $mx > 0 && $hv >= 0 && $av >= 0)<span class="rb-cmp__bar" aria-hidden="true"><span><i style="width: {{ number_format($hv / $mx * 100, 1, '.', '') }}%"></i></span><span><i style="width: {{ number_format($av / $mx * 100, 1, '.', '') }}%"></i></span></span>@endif</td>
                    <td class="{{ $hv !== null && $av !== null && $av > $hv ? 'is-hi' : '' }}">{{ $ap }}</td>
                </tr>
            @endforeach
            </tbody>
        @endforeach
    </table>
    </div>
    @endif
</section>

{{-- 2. Forma recente --}}
<section class="rb-sec rb-sec--cs" data-testid="cs-form-{{ $k }}">
    <div class="rb-sec__head">
        <span class="rb-sec__ic" aria-hidden="true">{!! $sv('<path d="M3 17l6-6 4 4 8-8"/><path d="M15 7h6v6"/>') !!}</span>
        <div><h2>Forma recente</h2><p>Passa sopra ai risultati per vedere la partita</p></div>
    </div>
    <div class="rb-two">
        @foreach(['home', 'away'] as $side)
        <div class="rb-cs-form rb-cs-form--{{ $side }}">
            <div class="rb-cs-team__id">{{ $logo('teams', $teamsCs[$side]['ext'], $teamsCs[$side]['name'], 'rb-cs-crest rb-cs-crest--sm') }}<span>{{ $teamsCs[$side]['name'] }}</span></div>
            @foreach(['last5' => 'Ultime 5', 'last10' => 'Ultime 10'] as $w => $wLabel)
                @php $rowsW = $sc['tooltips'][$side][$w] ?? []; $fs = $sc['form'][$side][$w]['summary']; $max = 3 * count($rowsW); @endphp
                <div class="rb-cs-form__w">
                    <div class="rb-cs-form__h"><span>{{ $wLabel }}</span>@if($max > 0)<b>{{ $fs['points'] }}<small>/{{ $max }} punti</small></b>@endif</div>
                    @if($rowsW === [])
                        <span class="rb-cs-empty">Nessuna partita precedente.</span>
                    @else
                        <div class="rb-pills" data-form-window="{{ $w }}">@foreach($rowsW as $u){{ $tipPill($u) }}@endforeach</div>
                        <div class="rb-cs-meter" aria-hidden="true"><i style="width: {{ number_format($fs['points'] / $max * 100, 1, '.', '') }}%"></i></div>
                    @endif
                </div>
            @endforeach
        </div>
        @endforeach
    </div>
</section>

{{-- 3. Ultime partite --}}
<section class="rb-sec rb-sec--cs" data-testid="recent-matches-{{ $k }}">
    <div class="rb-sec__head">
        <span class="rb-sec__ic" aria-hidden="true">{!! $sv('<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>') !!}</span>
        <div><h2>Ultime partite</h2><p>Dalla più recente</p></div>
    </div>
    <div class="rb-two">
        @foreach(['home', 'away'] as $side)
        @php $rowsR = array_reverse($sc['recent'][$side]); @endphp
        <div class="rb-cs-list">
            <div class="rb-cs-team__id">{{ $logo('teams', $teamsCs[$side]['ext'], $teamsCs[$side]['name'], 'rb-cs-crest rb-cs-crest--sm') }}<span>{{ $teamsCs[$side]['name'] }}</span></div>
            @if($rowsR === [])
                <p class="rb-cs-empty">Nessuna partita precedente.</p>
            @else
            <ol class="rb-cs-ms" data-testid="recent-{{ $k }}-{{ $side }}">
                @foreach($rowsR as $i => $u)
                @php $r = $vnp[$u['result']] ?? 'N'; $atHome = $u['venue'] === 'C'; @endphp
                <li class="rb-cs-m rb-cs-m--{{ $r }}" style="--i: {{ $i }}">
                    <span class="rb-cs-m__res" title="{{ $verdicts[$r] }}">{{ $r }}</span>
                    {{ $logo('teams', $atHome ? ($u['away_ext'] ?? null) : ($u['home_ext'] ?? null), $u['opponent'], 'rb-cs-crest rb-cs-crest--xs') }}
                    <span class="rb-cs-m__main">
                        <span class="rb-cs-m__opp">{{ $u['opponent'] }}</span>
                        <span class="rb-cs-m__meta"><span class="rb-cs-m__ven" title="{{ $atHome ? 'In casa' : 'In trasferta' }}">{!! $ic[$atHome ? 'home' : 'away'] !!}{{ $atHome ? 'Casa' : 'Trasferta' }}</span>· {{ $u['competition'] ?? '' }}@if($u['phase_label']) · {{ $u['phase_label'] }}@endif · {{ $dayIt($u['date'], 'j M') }}</span>
                    </span>
                    <span class="rb-cs-m__score" aria-label="{{ $u['home'] }} {{ $u['home_score'] }}-{{ $u['away_score'] }} {{ $u['away'] }}">{{ str_replace('-', '–', $u['score']) }}</span>
                </li>
                @endforeach
            </ol>
            @endif
        </div>
        @endforeach
    </div>
</section>

{{-- 4. In casa / In trasferta --}}
<section class="rb-sec rb-sec--cs" data-testid="cs-venue-{{ $k }}">
    <div class="rb-sec__head">
        <span class="rb-sec__ic" aria-hidden="true">{!! $ic['home'] !!}</span>
        <div><h2>In casa e in trasferta</h2><p>{{ $match->homeTeam->name }} nelle partite in casa, {{ $match->awayTeam->name }} in quelle fuori casa</p></div>
    </div>
    <div class="rb-two">
        @foreach(['home' => 'in casa', 'away' => 'in trasferta'] as $side => $where)
        @php $vs = $sc['split'][$side]['summary']; $vt = $sc['split'][$side]['technical']; $vm = $sc['split'][$side]['market_trends']; $vp = $vs['matches_played']; @endphp
        <div class="rb-cs-venue rb-cs-venue--{{ $side }}">
            <div class="rb-cs-venue__top">
                <span class="rb-cs-venue__ic" aria-hidden="true">{!! $ic[$side] !!}</span>
                <span class="rb-cs-venue__t">{{ $teamsCs[$side]['name'] }} <small>{{ $where }}</small></span>
                <span class="rb-cs-venue__n">{{ $vp }} {{ $vp === 1 ? 'partita' : 'partite' }}</span>
            </div>
            @if($vp === 0)
                <p class="rb-cs-empty">Nessuna partita {{ $where }} finora.</p>
            @else
                {{ $wdl($vs) }}
                <div class="rb-cs-kpis">
                    <div><b data-count>{{ $n2($vs['avg_goals_for']) }}</b><small>gol fatti a partita</small></div>
                    <div><b data-count>{{ $n2($vs['avg_goals_against']) }}</b><small>gol subiti a partita</small></div>
                    <div><b @if(($vt['avg_shots_for'] ?? null) !== null) data-count @endif>{{ $n2($vt['avg_shots_for'] ?? null) }}</b><small>tiri a partita</small></div>
                </div>
                @php $bt = $vm['btts']['yes']; $o25 = $vm['full_time_goals']['over_2_5']; @endphp
                <div class="rb-cs-rings">
                    {{ $ring($bt['percentage'], 'segnano entrambe', $bt['count'] . ' partite su ' . $bt['total']) }}
                    {{ $ring($o25['percentage'], 'almeno 3 gol', $o25['count'] . ' partite su ' . $o25['total']) }}
                    {{ $ring($vp > 0 ? $vs['clean_sheets'] / $vp * 100 : null, 'senza subire gol', $vs['clean_sheets'] . ' partite su ' . $vp) }}
                </div>
            @endif
        </div>
        @endforeach
    </div>
</section>

{{-- 5. Tendenze gol --}}
@php
    $mh = $sc['season']['home']['market_trends']; $ma = $sc['season']['away']['market_trends'];
    $trendRows = [
        ['Segnano entrambe', $mh['btts']['yes'], $ma['btts']['yes']],
        ['Almeno una squadra non segna', $mh['btts']['no'], $ma['btts']['no']],
        ['Almeno 2 gol', $mh['full_time_goals']['over_1_5'], $ma['full_time_goals']['over_1_5']],
        ['Almeno 3 gol', $mh['full_time_goals']['over_2_5'], $ma['full_time_goals']['over_2_5']],
        ['Almeno 4 gol', $mh['full_time_goals']['over_3_5'], $ma['full_time_goals']['over_3_5']],
        ['Gol nel primo tempo', $mh['half_time_goals']['over_0_5_ht'], $ma['half_time_goals']['over_0_5_ht']],
        ['Almeno 2 gol nel primo tempo', $mh['half_time_goals']['over_1_5_ht'], $ma['half_time_goals']['over_1_5_ht']],
        ['Segnano entrambe nel primo tempo', $mh['btts_half_time']['yes'], $ma['btts_half_time']['yes']],
    ];
    $hasTrend = $mh['coverage']['full_time'] > 0 || $ma['coverage']['full_time'] > 0;
@endphp
<section class="rb-sec rb-sec--cs" data-testid="cs-trend-{{ $k }}">
    <div class="rb-sec__head">
        <span class="rb-sec__ic" aria-hidden="true">{!! $ic['goal'] !!}</span>
        <div><h2>Tendenze gol</h2><p>Quante volte è successo nelle partite di questa stagione</p></div>
    </div>
    @if(! $hasTrend)
        <p class="rb-cs-empty">Nessuna partita giocata finora in questa stagione.</p>
    @else
    <div class="table-responsive">
    <table class="rb-cmp rb-cmp--cs rb-cmp--pct">
        <thead><tr><th>&nbsp;</th><th>{{ $match->homeTeam->name }}</th><th class="rb-cmp__mid" aria-hidden="true"></th><th>{{ $match->awayTeam->name }}</th></tr></thead>
        <tbody>
        @foreach($trendRows as [$lbl, $th1, $ta1])
            @php $hp = $th1['percentage']; $ap = $ta1['percentage']; @endphp
            <tr>
                <td>{{ $lbl }}</td>
                <td class="{{ $hp !== null && $ap !== null && $hp > $ap ? 'is-hi' : '' }}" title="{{ $th1['count'] }} partite su {{ $th1['total'] }}">{{ $pctTxt($hp) }}</td>
                <td class="rb-cmp__mid"><span class="rb-cmp__bar" aria-hidden="true"><span><i style="width: {{ number_format((float) $hp, 1, '.', '') }}%"></i></span><span><i style="width: {{ number_format((float) $ap, 1, '.', '') }}%"></i></span></span></td>
                <td class="{{ $hp !== null && $ap !== null && $ap > $hp ? 'is-hi' : '' }}" title="{{ $ta1['count'] }} partite su {{ $ta1['total'] }}">{{ $pctTxt($ap) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    </div>
    @endif
</section>
