{{-- Statistiche Dettagliate, public blocks: playing style, tiredness, most used players, usual line-up, absences, team strength.
     Presentation only: every number and level comes from the controller (MatchDetailsBuilder). The technical blocks (E1-E12) are
     shown only with ?debug_stats=1. --}}
@php
    $sv = fn (string $paths) => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">' . $paths . '</svg>';
    $dtTeams = [];
    foreach (['home' => [$match->homeTeam, $homeScheduleLoad, $homeAgeProfile, $homeStarterContinuity, $homeAvailability], 'away' => [$match->awayTeam, $awayScheduleLoad, $awayAgeProfile, $awayStarterContinuity, $awayAvailability]] as $side => [$tm, $load, $age, $xi, $av]) {
        $dtTeams[$side] = ['name' => $tm->name, 'ext' => $pl['logos'][$side] ?? null, 'load' => $load, 'age' => $age, 'xi' => $xi, 'av' => $av,
            'mv' => $strengthComparison[$side . '_structural']['market_value'] ?? null];
    }
    $md = $matchDetails;
    $people = $md['players'];
    $nf = fn (?float $v, int $d = 1) => $v === null ? '–' : number_format($v, $d, ',', '.');
    $w = fn (float $v) => number_format(max(0, min(100, $v)), 1, '.', '');
    $euro = fn (int $v) => $v >= 1_000_000_000 ? number_format($v / 1_000_000_000, 2, ',', '.') . ' mld €' : number_format($v / 1_000_000, 0, ',', '.') . ' mln €';
    $dtInitials = fn (string $n) => collect(preg_split('/\s+/', trim($n)))->filter()->take(2)->map(fn ($x) => mb_strtoupper(mb_substr($x, 0, 1)))->implode('');
    $face = fn (string $name, ?string $photo) => new \Illuminate\Support\HtmlString('<span class="rb-abs__ph" aria-hidden="true">' . e($dtInitials($name))
        . ($photo ? '<img src="' . e($photo) . '" alt="" loading="lazy" referrerpolicy="no-referrer" onerror="this.remove()">' : '') . '</span>');
    $teamHead = fn (array $t) => new \Illuminate\Support\HtmlString('<div class="rb-cs-team__id">' . $logo('teams', $t['ext'], $t['name'], 'rb-cs-crest rb-cs-crest--sm') . '<span>' . e($t['name']) . '</span></div>');
    // Attributes of an element that opens the floating match card (the same card as the form pills of Analisi Match).
    $tipAttr = fn (array $u, string $extra = '') => new \Illuminate\Support\HtmlString('tabindex="0" role="button" data-ftip="dt" data-r="' . (['W' => 'V', 'D' => 'N', 'L' => 'P'][$u['result']] ?? 'N')
        . '" aria-label="' . e($u['home'] . ' ' . $u['home_score'] . '-' . $u['away_score'] . ' ' . $u['away'] . ($extra !== '' ? ', ' . $extra : '')) . '"');
    $tipSrc = fn (array $u) => new \Illuminate\Support\HtmlString($matchTip($u));
    $oppExt = fn (array $u) => $u['venue'] === 'C' ? ($u['away_ext'] ?? null) : ($u['home_ext'] ?? null);
    $steps = fn (int $on, int $of, string $cls) => new \Illuminate\Support\HtmlString('<span class="rb-dt-steps rb-dt-steps--' . $cls . '" aria-hidden="true">' . str_repeat('<i class="on"></i>', $on) . str_repeat('<i></i>', $of - $on) . '</span>');
@endphp

{{-- 1. Come giocano --}}
@if($md['style'] !== [])
@php $stIcons = [
    'possession' => $sv('<circle cx="12" cy="12" r="9"/><path d="M12 7.5l4.3 3.1-1.6 5H9.3l-1.6-5z"/>'),
    'attack'     => $sv('<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1"/>'),
    'defence'    => $sv('<path d="M12 3l8 3v6c0 5-3.5 7.5-8 9-4.5-1.5-8-4-8-9V6z"/>'),
    'keeper'     => $sv('<path d="M3 20V6h18v14M3 11h18M8 6v14M13 6v14M18 6v14M3 16h18"/>'),
]; @endphp
<section class="rb-sec rb-sec--cs" data-testid="dt-style">
    <div class="rb-sec__head">
        <span class="rb-sec__ic" aria-hidden="true">{!! $sv('<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>') !!}</span>
        <div><h2>Come giocano</h2><p>Medie a partita in questa stagione, tutte le competizioni</p></div>
    </div>
    <div class="rb-st-legend"><span class="rb-st-legend__h">{{ $logo('teams', $dtTeams['home']['ext'], $dtTeams['home']['name'], 'rb-cs-crest rb-cs-crest--xs') }}{{ $dtTeams['home']['name'] }}</span><span class="rb-st-legend__a">{{ $dtTeams['away']['name'] }}{{ $logo('teams', $dtTeams['away']['ext'], $dtTeams['away']['name'], 'rb-cs-crest rb-cs-crest--xs') }}</span></div>
    <div class="rb-two">
        @foreach($md['style'] as $g)
        <div class="rb-st rb-st--{{ $g['key'] }}">
            <h3><span aria-hidden="true">{!! $stIcons[$g['key']] !!}</span>{{ $g['title'] }}</h3>
            @foreach($g['rows'] as $r)
            @php
                $fmt = fn (float $v) => $r['format'] === '%' ? $nf($v, 0) . '%' : $nf($v, (int) $r['format']);
                $sum = $r['home'] + $r['away']; $hs = $sum > 0 ? $r['home'] / $sum * 100 : 50;
                $th = $fmt($r['home']); $ta = $fmt($r['away']);
            @endphp
            <div class="rb-st__r" data-metric="{{ $r['key'] }}">
                <div class="rb-st__v"><b class="{{ $th !== $ta && $r['home'] > $r['away'] ? 'is-hi' : '' }}">{{ $th }}</b><span>{{ $r['label'] }}@if($r['partial'])<small>dato presente in {{ $r['home_n'] }} e {{ $r['away_n'] }} partite</small>@endif</span><b class="{{ $th !== $ta && $r['away'] > $r['home'] ? 'is-hi' : '' }}">{{ $ta }}</b></div>
                <div class="rb-st__bar" aria-hidden="true"><i style="width: {{ $w($hs) }}%"></i><i style="width: {{ $w(100 - $hs) }}%"></i></div>
            </div>
            @endforeach
        </div>
        @endforeach
    </div>
</section>
@endif

{{-- 2. Riposo e calendario --}}
@php
    $wh = $md['workload']['home']; $wa = $md['workload']['away'];
    $restTxt = $wh === null || $wa === null ? 'Quanto hanno giocato nell\'ultimo mese'
        : ($wh['level'] === $wa['level'] ? 'Le due squadre arrivano in condizioni simili'
            : ($wh['level'] > $wa['level'] ? $dtTeams['home']['name'] : $dtTeams['away']['name']) . ' arriva più fresca alla partita');
@endphp
<section class="rb-sec rb-sec--cs" data-testid="dt-rest">
    <div class="rb-sec__head">
        <span class="rb-sec__ic" aria-hidden="true">{!! $sv('<path d="M13 2L4 14h7l-1 8 9-12h-7z"/>') !!}</span>
        <div><h2>Riposo e calendario</h2><p>{{ $restTxt }}</p></div>
    </div>
    <div class="rb-two">
        @foreach($dtTeams as $side => $t)
        @php
            $wl = $md['workload'][$side]; $m30 = (int) $t['load']['matches_last_30_days'];
            $days30 = $match->kickoff_at === null ? [] : array_filter($scopes['total']['tooltips'][$side]['last10'] ?? [], fn ($u) => $u['date']->diffInHours($match->kickoff_at, true) <= 720);
        @endphp
        <div class="rb-cs-form rb-cs-form--{{ $side }}" data-team="{{ $side }}">
            {{ $teamHead($t) }}
            @if($wl === null)
                <p class="rb-cs-empty">Nessuna partita precedente.</p>
            @else
            <div class="rb-bat rb-bat--{{ $wl['level'] }}" data-level="{{ $wl['level'] }}">
                <span class="rb-bat__case" aria-hidden="true">@for($i = 1; $i <= 4; $i++)<i class="{{ $i <= $wl['level'] ? 'on' : '' }}" style="--i: {{ $i }}"></i>@endfor</span>
                <span class="rb-bat__txt"><b>{{ $wl['label'] }}</b><small>{{ $wl['reason'] }}</small></span>
            </div>
            <div class="rb-dt-month">
                <div class="rb-dt-cap">Ultimi 30 giorni: <b>{{ $m30 }} {{ $m30 === 1 ? 'partita' : 'partite' }}</b></div>
                <div class="rb-dt-line">
                    @foreach($days30 as $u)
                    @php $rv = ['W' => 'V', 'D' => 'N', 'L' => 'P'][$u['result']] ?? 'N'; @endphp
                    <span class="rb-dt-dot" style="left: {{ $w((720 - $u['date']->diffInHours($match->kickoff_at, true)) / 720 * 100) }}%"><span class="rb-pill rb-pill--{{ $rv }} rb-pill--tip" {{ $tipAttr($u) }}>{{ $rv }}{{ $tipSrc($u) }}</span></span>
                    @endforeach
                    <span class="rb-dt-line__now" aria-hidden="true"></span>
                </div>
                <div class="rb-dt-line__lg" aria-hidden="true"><span>30 giorni fa</span><span>Questa partita</span></div>
            </div>
            @endif
        </div>
        @endforeach
    </div>
    <p class="rb-dt-note">Contano le partite con il club: gli impegni dei giocatori in nazionale non sono compresi.</p>
</section>

{{-- 3. Giocatori più utilizzati --}}
<section class="rb-sec rb-sec--cs" data-testid="dt-players">
    <div class="rb-sec__head">
        <span class="rb-sec__ic" aria-hidden="true">{!! $sv('<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.6-3.6 3.2-5.5 6.5-5.5s5.9 1.9 6.5 5.5M16 5a3.5 3.5 0 0 1 0 6.5M18 15c2 .8 3.2 2.5 3.5 5"/>') !!}</span>
        <div><h2>Giocatori più utilizzati</h2><p>Minuti giocati nelle ultime 5 partite della squadra</p></div>
    </div>
    <div class="rb-two">
        @foreach($dtTeams as $side => $t)
        @php $nMatches = max(1, (int) $t['xi']['matches_considered']); @endphp
        <div class="rb-cs-form rb-cs-form--{{ $side }}" data-team="{{ $side }}">
            {{ $teamHead($t) }}
            @if($keyPlayers[$side] === [])
                <p class="rb-cs-empty">Dati sui giocatori non disponibili.</p>
            @else
            <ul class="rb-dt-pl">
                @foreach($keyPlayers[$side] as $p)
                <li>
                    {{ $face($p['name'], $p['photo']) }}
                    <span class="rb-dt-pl__main">
                        <span class="rb-dt-pl__top"><b title="{{ $p['name'] }}">{{ $p['name'] }}</b>@if($p['absent'])<em class="rb-abs__why rb-abs__gi--inj">Assente</em>@endif<strong>{{ $p['minutes'] }}'</strong></span>
                        <span class="rb-cs-meter" aria-hidden="true"><i style="width: {{ $w($p['minutes'] / ($nMatches * 90) * 100) }}%"></i></span>
                        <small>@if($p['role']){{ $p['role'] }} · @endif{{ $p['starts'] === 1 ? 'titolare 1 volta' : ($p['starts'] === 0 ? 'mai titolare' : 'titolare ' . $p['starts'] . ' volte') }} su {{ $nMatches }}</small>
                    </span>
                </li>
                @endforeach
            </ul>
            @endif
        </div>
        @endforeach
    </div>
</section>

{{-- 4. Formazione abituale --}}
<section class="rb-sec rb-sec--cs" data-testid="dt-lineup">
    <div class="rb-sec__head">
        <span class="rb-sec__ic" aria-hidden="true">{!! $sv('<rect x="4" y="3" width="16" height="18" rx="2"/><path d="M4 12h16"/><circle cx="12" cy="12" r="2.5"/><path d="M9 3v3h6V3M9 21v-3h6v3"/>') !!}</span>
        <div><h2>La formazione abituale</h2><p>Gli 11 più schierati dall'inizio nelle ultime 5 partite: non è la formazione ufficiale</p></div>
    </div>
    <div class="rb-two">
        @foreach($dtTeams as $side => $t)
        @php
            $el = $md['eleven'][$side]; $kept = $t['xi']['average_starters_retained'];
            $stab = \App\Services\Matches\MatchDetailsBuilder::stability($kept); $changed = $kept === null ? null : round(11 - $kept, 1);
            $age = $t['age']['average_starter_age_last_5'] ?? null;
        @endphp
        <div class="rb-cs-form rb-cs-form--{{ $side }}" data-team="{{ $side }}">
            {{ $teamHead($t) }}
            @if($el['lines'] === [])
                <p class="rb-cs-empty">Dati sulle formazioni non disponibili.</p>
            @else
            @if($stab !== null)
            <div class="rb-dt-verdict"><b>{{ $stab['label'] }}</b>{{ $steps($stab['level'], 3, 'lv' . $stab['level']) }}
                <small>{{ $changed == 1 ? 'In media cambia 1 titolare' : 'In media cambiano ' . $nf($changed) . ' titolari' }} da una partita all'altra</small></div>
            @endif
            <div class="rb-pitch">
                @foreach($el['lines'] as $line => $row)
                <div class="rb-pitch__row" data-line="{{ $line }}">
                    @foreach($row as $x)
                    @php $p = $people[$x['player_id']]; @endphp
                    <span class="rb-pitch__p {{ $p['absent'] ? 'is-out' : ($x['starts'] >= $el['matches'] ? 'is-fix' : '') }}" title="{{ $p['name'] }}: titolare in {{ $x['starts'] }} partite su {{ $el['matches'] }}{{ $p['absent'] ? ', assente in questa partita' : '' }}">
                        {{ $face($p['name'], $p['photo']) }}<em>{{ $p['absent'] ? 'Assente' : $x['starts'] . '/' . $el['matches'] }}</em><b>{{ $p['name'] }}</b>
                    </span>
                    @endforeach
                </div>
                @endforeach
            </div>
            @if(array_filter($el['changes'], fn ($c) => $c !== null) !== [])
            <div class="rb-dt-chg">
                <div class="rb-dt-cap">Titolari cambiati rispetto alla gara prima</div>
                <div class="rb-dt-chg__row">
                    @foreach($md['eleven_rows'][$side] as $u)
                    @continue(! isset($el['changes'][$u['match_id']]))
                    @php $c = $el['changes'][$u['match_id']]; @endphp
                    <span class="rb-dt-chg__m rb-dt-chg__m--{{ $c <= 1 ? 'lo' : ($c <= 3 ? 'mid' : 'hi') }}" {{ $tipAttr($u, $c === 1 ? '1 cambio' : $c . ' cambi') }}>{{ $logo('teams', $oppExt($u), $u['opponent'], 'rb-cs-crest rb-cs-crest--xs') }}<b>{{ $c }}</b><small>{{ $c === 1 ? 'cambio' : 'cambi' }}</small>{{ $tipSrc($u) }}</span>
                    @endforeach
                </div>
            </div>
            @endif
            @if($age !== null)<div class="rb-dt-cap">Età media dei titolari: <b>{{ $nf($age) }} anni</b></div>@endif
            @endif
        </div>
        @endforeach
    </div>
    <p class="rb-dt-note">Il numero sotto la foto indica quante volte il giocatore è partito titolare. Bordo verde: sempre titolare.</p>
</section>

{{-- 5. Assenze --}}
<section class="rb-sec rb-sec--cs" id="disponibilita-rosa" data-testid="dt-absences">
    <div class="rb-sec__head">
        <span class="rb-sec__ic" aria-hidden="true">{!! $sv('<path d="M12 6v12M6 12h12"/><rect x="3" y="3" width="18" height="18" rx="5"/>') !!}</span>
        <div><h2>Quanto pesano le assenze</h2><p>Chi manca e quanto era importante: la percentuale indica i minuti giocati quando era disponibile</p></div>
    </div>
    @if(($sideAbsences['home'] ?? null) === null && ($sideAbsences['away'] ?? null) === null)
        <p class="rb-cs-empty">Elenco degli assenti non ancora disponibile.</p>
    @else
    <div class="rb-two">
        @foreach($dtTeams as $side => $t)
        @php
            $g = $sideAbsences[$side] ?? null;
            $share = collect($t['av']['absentees'] ?? [])->pluck('available_minutes_share', 'player_id');
            $out = $g === null ? collect() : collect($g['suspended'])->merge($g['injured'])->merge($g['other'])
                ->map(fn ($p) => $p + ['u' => $share[$p['player_id']] ?? null, 'weight' => \App\Services\Matches\MatchDetailsBuilder::playerRole($share[$p['player_id']] ?? null)])
                ->sortByDesc(fn ($p) => $p['u'] ?? -1)->values();
            $total = \App\Services\Matches\MatchDetailsBuilder::absenceWeight($out->pluck('weight')->all());
        @endphp
        <div class="rb-cs-form rb-cs-form--{{ $side }}" data-team="{{ $side }}">
            {{ $teamHead($t) }}
            @if($g === null)
                <p class="rb-cs-empty">Elenco degli assenti non ancora disponibile.</p>
            @elseif($out->isEmpty())
                <p class="rb-cs-empty">Nessuna assenza segnalata.</p>
            @else
            <div class="rb-dt-verdict"><b>{{ $total['label'] }}</b>{{ $steps($total['level'], 3, 'abs' . $total['level']) }}
                <small>{{ $out->count() === 1 ? '1 giocatore assente' : $out->count() . ' giocatori assenti' }}</small></div>
            <ul class="rb-dt-pl">
                @foreach($out as $p)
                @php $pn = $people[$p['player_id']] ?? null; $nm = $pn['name'] ?? $p['name']; $role = $p['role'] ?? $pn['role'] ?? null; @endphp
                <li>
                    {{ $face($nm, $p['photo']) }}
                    <span class="rb-dt-pl__main">
                        <span class="rb-dt-pl__top"><b title="{{ $p['name'] }}">{{ $nm }}</b><em class="rb-role rb-role--{{ $p['weight']['key'] }}">{{ $p['weight']['label'] }}</em>@if($p['u'] !== null)<strong>{{ $nf($p['u'] * 100, 0) }}%</strong>@endif</span>
                        <span class="rb-cs-meter rb-cs-meter--{{ $p['weight']['key'] }}" aria-hidden="true"><i style="width: {{ $w((float) $p['u'] * 100) }}%"></i></span>
                        <small>{{ $p['label'] }}@if($role) · {{ $role }}@endif</small>
                    </span>
                </li>
                @endforeach
            </ul>
            @endif
        </div>
        @endforeach
    </div>
    <p class="rb-dt-note">Presenza fissa: almeno il 75% dei minuti. Titolare: dal 50%. Rotazione: dal 25%. Riserva: meno del 25%.</p>
    @endif
</section>

{{-- 6. Forza delle squadre --}}
@php
    $st = $md['strength']; $mvH = $dtTeams['home']['mv']; $mvA = $dtTeams['away']['mv'];
    $compName = $match->competition->name; $gapTxt = 'Il valore delle due rose';
    if ($st !== null) {
        $dPos = $st['home']['position'] - $st['away']['position']; $up = $dtTeams[$dPos >= 0 ? 'home' : 'away']['name'];
        $gapTxt = match (true) {
            abs($dPos) < 6  => 'Due squadre dello stesso livello',
            abs($dPos) < 20 => $up . ' è leggermente più forte',
            abs($dPos) < 45 => $up . ' è più forte',
            default         => $up . ' è nettamente più forte',
        } . ', senza contare il fattore campo';
    }
@endphp
@if($st !== null || ($mvH && $mvA))
<section class="rb-sec rb-sec--cs" data-testid="dt-strength">
    <div class="rb-sec__head">
        <span class="rb-sec__ic" aria-hidden="true">{!! $sv('<path d="M14 14.8V5a2 2 0 0 0-4 0v9.8a4 4 0 1 0 4 0z"/><path d="M12 9v8"/>') !!}</span>
        <div><h2>Forza delle squadre</h2><p>{{ $gapTxt }}</p></div>
    </div>
    @if($st !== null)
    <div class="rb-th" role="img" aria-label="{{ $dtTeams['home']['name'] }}: {{ $st['home']['label'] }}, {{ $st['home']['rank'] }}ª su {{ $st['teams'] }}. {{ $dtTeams['away']['name'] }}: {{ $st['away']['label'] }}, {{ $st['away']['rank'] }}ª su {{ $st['teams'] }}.">
        <div class="rb-th__pin rb-th__pin--home" style="left: {{ $w($st['home']['position']) }}%">{{ $logo('teams', $dtTeams['home']['ext'], $dtTeams['home']['name'], 'rb-cs-crest rb-cs-crest--sm') }}</div>
        <div class="rb-th__bar">@foreach($st['ticks'] as $tick)<i style="left: {{ $w($tick) }}%"></i>@endforeach</div>
        <div class="rb-th__pin rb-th__pin--away" style="left: {{ $w($st['away']['position']) }}%">{{ $logo('teams', $dtTeams['away']['ext'], $dtTeams['away']['name'], 'rb-cs-crest rb-cs-crest--sm') }}</div>
        <div class="rb-th__lg"><span>La più debole</span><span>La più forte</span></div>
    </div>
    <p class="rb-dt-note rb-dt-note--th">Ogni lineetta è una squadra di {{ $compName }}. La posizione dipende dai risultati nel tempo e dalla forza degli avversari battuti: può essere diversa dalla classifica.</p>
    @endif
    <div class="rb-two">
        @foreach($dtTeams as $side => $t)
        @php $op = $md['opponents'][$side]; @endphp
        <div class="rb-cs-form rb-cs-form--{{ $side }}" data-team="{{ $side }}">
            {{ $teamHead($t) }}
            @if($st !== null)
            <div class="rb-dt-verdict"><b>{{ $st[$side]['label'] }}</b>{{ $steps($st[$side]['level'], 5, 'str') }}
                <small>{{ $st[$side]['rank'] }}ª forza su {{ $st['teams'] }} in {{ $compName }}</small></div>
            @endif
            @if($mvH && $mvA)
            <div class="rb-dt-mv">
                <div class="rb-cs-form__h"><span>Valore della rosa</span><b>{{ $euro((int) $t['mv']) }}</b></div>
                <div class="rb-cs-meter" aria-hidden="true"><i style="width: {{ $w($t['mv'] / max($mvH, $mvA) * 100) }}%"></i></div>
            </div>
            @endif
            @if($op !== null)
            <div class="rb-dt-opp" data-opponents="{{ $side }}">
                <div class="rb-cs-form__h"><span>Ultimi avversari in {{ $compName }}</span></div>
                <div class="rb-dt-opp__v">{{ $op['label'] }}</div>
                <div class="rb-dt-opp__row">
                    @foreach($op['matches'] as $u)
                    @php $dl = [1 => 'Facile', 2 => 'Medio', 3 => 'Difficile'][$u['difficulty']]; @endphp
                    <span class="rb-dt-opp__m rb-dt-opp__m--{{ $u['difficulty'] }}" {{ $tipAttr($u, 'avversario ' . mb_strtolower($dl)) }}>{{ $logo('teams', $oppExt($u), $u['opponent'], 'rb-cs-crest rb-cs-crest--sm') }}<small>{{ $dl }}</small>{{ $tipSrc($u) }}</span>
                    @endforeach
                </div>
            </div>
            @endif
        </div>
        @endforeach
    </div>
</section>
@endif
