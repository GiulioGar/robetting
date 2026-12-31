{{-- Grafici: goals against expected goals, map of the competition, where the shots come from, average ratings.
     Presentation only: every number and label comes from the controller (MatchChartsBuilder). --}}
@php
    $ch = $matchCharts;
    $chTeams = ['home' => ['name' => $match->homeTeam->name, 'ext' => $pl['logos']['home'] ?? null], 'away' => ['name' => $match->awayTeam->name, 'ext' => $pl['logos']['away'] ?? null]];
    $svc = fn (string $paths) => new \Illuminate\Support\HtmlString('<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">' . $paths . '</svg>');
    $cn = fn (?float $v, int $d = 1) => $v === null ? '–' : number_format($v, $d, ',', '.');
    $cw = fn (float $v) => number_format(max(0, min(100, $v)), 1, '.', '');
    $chHead = fn (array $t) => new \Illuminate\Support\HtmlString('<div class="rb-cs-team__id">' . $logo('teams', $t['ext'], $t['name'], 'rb-cs-crest rb-cs-crest--sm') . '<span>' . e($t['name']) . '</span></div>');
    $chInit = fn (string $n) => collect(preg_split('/\s+/', trim($n)))->filter()->take(2)->map(fn ($x) => mb_strtoupper(mb_substr($x, 0, 1)))->implode('');
    $gapText = function (int $goals, float $xg): string {
        $gap = (int) round(abs($goals - $xg));
        return $gap === 0 ? 'in linea con il previsto' : ($gap === 1 ? '1 gol' : $gap . ' gol') . ' in ' . ($goals > $xg ? 'più' : 'meno') . ' del previsto';
    };
    $hasFinishing = array_filter($ch['finishing']) !== [];
    $hasZones = array_filter($ch['zones']) !== [];
    $hasRatings = array_filter($ch['ratings']) !== [];
@endphp

@if(! $hasFinishing && ! $hasZones && ! $hasRatings && $ch['map'] === null)
<section class="rb-sec rb-sec--cs" data-testid="gr-empty"><p class="rb-cs-empty">I grafici arrivano dopo le prime partite della stagione.</p></section>
@endif

{{-- 1. Concreta o sprecona --}}
@if($hasFinishing)
<section class="rb-sec rb-sec--cs" id="gr-finishing" data-testid="gr-finishing">
    <div class="rb-sec__head">
        <span class="rb-sec__ic" aria-hidden="true">{{ $svc('<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1"/>') }}</span>
        <div><h2>Concreta o sprecona?</h2><p>I gol veri contro quelli attesi: quanti ne arrivano di solito con le stesse occasioni</p></div>
    </div>
    <div class="rb-gr-lg"><span><i class="g"></i>Gol veri</span><span><i class="x"></i>Gol attesi (xG)</span></div>
    <div class="rb-two">
        @foreach($chTeams as $side => $t)
        @php $f = $ch['finishing'][$side]; @endphp
        <div class="rb-cs-form rb-cs-form--{{ $side }}" data-team="{{ $side }}">
            {{ $chHead($t) }}
            @if($f === null)
                <p class="rb-cs-empty">Servono almeno 5 partite con i gol attesi.</p>
            @else
            @foreach(['attack' => 'In attacco', 'defence' => 'In difesa'] as $k => $title)
            @php $x = $f[$k]; $top = max($x['goals'], $x['xg'], 1); @endphp
            <div class="rb-gr-fin" data-part="{{ $k }}">
                <div class="rb-gr-fin__t"><small>{{ $title }}</small><b class="rb-gr-tag rb-gr-tag--{{ $x['level'] > 0 ? 'good' : ($x['level'] < 0 ? 'bad' : 'mid') }}">{{ $x['label'] }}</b></div>
                <div class="rb-gr-bar rb-gr-bar--g"><span><i style="width: {{ $cw($x['goals'] / $top * 100) }}%"></i></span><b>{{ $x['goals'] }}</b></div>
                <div class="rb-gr-bar rb-gr-bar--x"><span><i style="width: {{ $cw($x['xg'] / $top * 100) }}%"></i></span><b>{{ $cn($x['xg']) }}</b></div>
                <p>{{ $k === 'attack' ? 'Ha segnato' : 'Ha subito' }}: {{ $gapText($x['goals'], $x['xg']) }}</p>
            </div>
            @endforeach
            <div class="rb-dt-cap">{{ $f['matches'] === $f['total'] ? 'Tutte le ' . $f['total'] . ' partite della stagione' : 'Dato presente in ' . $f['matches'] . ' partite su ' . $f['total'] }}</div>
            @endif
        </div>
        @endforeach
    </div>
    <p class="rb-dt-note">Tutte le competizioni di questa stagione, senza contare gli autogol.</p>
</section>
@endif

{{-- 2. Mappa del campionato --}}
@if($ch['map'] !== null)
@php $map = $ch['map']; $nTeams = count($map['teams']); @endphp
<section class="rb-sec rb-sec--cs" id="gr-map" data-testid="gr-map">
    <div class="rb-sec__head">
        <span class="rb-sec__ic" aria-hidden="true">{{ $svc('<path d="M4 4v16h16"/><circle cx="9" cy="14" r="1.6"/><circle cx="13" cy="9" r="1.6"/><circle cx="18" cy="6" r="1.6"/>') }}</span>
        <div><h2>{{ $match->competition->name }}: la mappa delle squadre</h2><p>Chi crea più occasioni sta a destra, chi ne concede meno sta in alto</p></div>
    </div>
    <div class="rb-gr-map" role="img" aria-label="{{ $match->homeTeam->name }}: {{ $map['home']['label'] }}. {{ $match->awayTeam->name }}: {{ $map['away']['label'] }}.">
        <span class="rb-gr-map__q rb-gr-map__q--tl">Poche occasioni<br>da entrambe le parti</span>
        <span class="rb-gr-map__q rb-gr-map__q--tr">Le più complete</span>
        <span class="rb-gr-map__q rb-gr-map__q--bl">In difficoltà</span>
        <span class="rb-gr-map__q rb-gr-map__q--br">Tante occasioni<br>da entrambe le parti</span>
        <i class="rb-gr-map__ax rb-gr-map__ax--v" style="left: {{ $cw($map['avg_x']) }}%"></i>
        <i class="rb-gr-map__ax rb-gr-map__ax--h" style="top: {{ $cw(100 - $map['avg_y']) }}%"></i>
        @foreach($map['teams'] as $id => $x)
        @php
            $which = $id === (int) $match->home_team_id ? 'home' : ($id === (int) $match->away_team_id ? 'away' : null);
            $tn = $ch['map_teams'][$id] ?? ['name' => '', 'ext' => null];
        @endphp
        <span class="rb-gr-map__t {{ $which ? 'is-' . $which : '' }} {{ $x['x'] > 80 ? 'is-right' : '' }}" style="left: {{ $cw($x['x']) }}%; top: {{ $cw(100 - $x['y']) }}%" tabindex="0" title="{{ $tn['name'] }}: {{ $cn($x['for'], 2) }} gol attesi creati e {{ $cn($x['against'], 2) }} concessi a partita">{{ $logo('teams', $tn['ext'], $tn['name'], 'rb-cs-crest rb-cs-crest--xs') }}@if($which)<b>{{ $tn['name'] }}</b>@endif</span>
        @endforeach
    </div>
    <div class="rb-gr-map__leg"><span>Crea di più →</span><span>↑ Concede di meno</span><span><i></i>Media delle squadre</span></div>
    <div class="rb-two">
        @foreach($chTeams as $side => $t)
        @php $x = $map[$side]; @endphp
        <div class="rb-cs-form rb-cs-form--{{ $side }}" data-team="{{ $side }}">
            {{ $chHead($t) }}
            <div class="rb-dt-verdict"><b>{{ $x['label'] }}</b></div>
            <div class="rb-gr-kv"><span>Occasioni create</span><b>{{ $cn($x['for'], 2) }}</b><small>{{ $x['rank_for'] }}ª su {{ $nTeams }}</small></div>
            <div class="rb-gr-kv"><span>Occasioni concesse</span><b>{{ $cn($x['against'], 2) }}</b><small>{{ $x['rank_against'] }}ª su {{ $nTeams }}</small></div>
        </div>
        @endforeach
    </div>
    <p class="rb-dt-note">Gol attesi a partita, solo {{ $match->competition->name }}. Il primo posto è di chi crea di più e di chi concede di meno.</p>
</section>
@endif

{{-- 3. Da dove tirano --}}
@if($hasZones)
<section class="rb-sec rb-sec--cs" id="gr-zones" data-testid="gr-zones">
    <div class="rb-sec__head">
        <span class="rb-sec__ic" aria-hidden="true">{{ $svc('<path d="M3 4h18v16H3z"/><path d="M7 4v8h10V4"/><path d="M10 4v3h4V4"/>') }}</span>
        <div><h2>Da dove tirano</h2><p>Più la zona è accesa, più tiri partono da lì</p></div>
    </div>
    <div class="rb-two">
        @foreach($chTeams as $side => $t)
        @php $z = $ch['zones'][$side]; @endphp
        <div class="rb-cs-form rb-cs-form--{{ $side }}" data-team="{{ $side }}">
            {{ $chHead($t) }}
            @if($z === null)
                <p class="rb-cs-empty">Servono almeno 5 partite con i dati sui tiri.</p>
            @else
            @php $in = (int) round($z['share']); $heat = fn (float $s) => number_format(0.08 + 0.87 * max(0, min(1, ($s - 20) / 60)), 2, '.', ''); @endphp
            <div class="rb-dt-verdict"><b>{{ $z['label'] }}</b></div>
            <div class="rb-gr-zone" role="img" aria-label="{{ $in }}% dei tiri da dentro l'area, {{ 100 - $in }}% da fuori">
                <svg viewBox="0 0 300 190" preserveAspectRatio="none" aria-hidden="true">
                    <rect width="300" height="190" fill="#1c7a48"/>
                    <path d="M0 0H300V190H0Z M58 0V92H242V0Z" fill="#ffb020" fill-rule="evenodd" fill-opacity="{{ $heat(100 - $z['share']) }}"/>
                    <rect x="58" y="0" width="184" height="92" fill="#ffb020" fill-opacity="{{ $heat($z['share']) }}"/>
                    <g fill="none" stroke="#fff" stroke-opacity=".75" stroke-width="2"><path d="M58 0V92H242V0M104 0V32H196V0M118 92a34 26 0 0 0 64 0"/><path d="M126 1H174" stroke-width="5" stroke-opacity="1"/></g>
                </svg>
                <span class="rb-gr-zone__v rb-gr-zone__v--in"><b>{{ $in }}%</b>da dentro l'area<small>{{ $cn($z['inside']) }} tiri a partita</small></span>
                <span class="rb-gr-zone__v rb-gr-zone__v--out"><b>{{ 100 - $in }}%</b>da fuori<small>{{ $cn($z['outside']) }} tiri a partita</small></span>
            </div>
            @if($z['shots_per_goal'] !== null)<div class="rb-gr-kv"><span>Segna un gol ogni</span><b>{{ $cn($z['shots_per_goal'], 0) }} tiri</b><small>{{ $z['matches'] }} partite</small></div>@endif
            @endif
        </div>
        @endforeach
    </div>
    <p class="rb-dt-note">Tutte le competizioni di questa stagione. Di solito circa 65 tiri su 100 partono da dentro l'area.</p>
</section>
@endif

{{-- 4. Pagelle --}}
@if($hasRatings)
@php
    $grade = function (float $r): int { $r = round($r, 2); return $r >= 7.05 ? 4 : ($r >= 6.8 ? 3 : ($r >= 6.6 ? 2 : 1)); };   // on the number shown
    $people = $matchDetails['players'];
@endphp
<section class="rb-sec rb-sec--cs" id="gr-ratings" data-testid="gr-ratings">
    <div class="rb-sec__head">
        <span class="rb-sec__ic" aria-hidden="true">{{ $svc('<path d="M12 3.5l2.6 5.4 5.9.8-4.3 4.1 1 5.9L12 16.9l-5.2 2.8 1-5.9L3.5 9.7l5.9-.8z"/>') }}</span>
        <div><h2>Le pagelle</h2><p>Voto medio della stagione per gli 11 più schierati nelle ultime 5 partite</p></div>
    </div>
    <div class="rb-gr-lg"><span><i class="g4"></i>Da 7,05</span><span><i class="g3"></i>Da 6,80</span><span><i class="g2"></i>Da 6,60</span><span><i class="g1"></i>Sotto 6,60</span></div>
    <div class="rb-two">
        @foreach($chTeams as $side => $t)
        @php $rt = $ch['ratings'][$side]; $lines = $matchDetails['eleven'][$side]['lines']; @endphp
        <div class="rb-cs-form rb-cs-form--{{ $side }}" data-team="{{ $side }}">
            {{ $chHead($t) }}
            @if($rt === [] || $lines === [])
                <p class="rb-cs-empty">Voti dei giocatori non disponibili.</p>
            @else
            <div class="rb-pitch">
                @foreach($lines as $line => $row)
                <div class="rb-pitch__row" data-line="{{ $line }}">
                    @foreach($row as $x)
                    @php $p = $people[$x['player_id']]; $r = $rt[$x['player_id']] ?? null; @endphp
                    <span class="rb-pitch__p" title="{{ $p['name'] }}: {{ $r === null ? 'nessun voto' : 'voto medio ' . $cn($r['rating'], 2) . ' in ' . $r['rated'] . ($r['rated'] === 1 ? ' partita' : ' partite') . ($r['recent'] !== null ? ', ' . $cn($r['recent'], 2) . ' nelle ultime 5' : '') }}">
                        <span class="rb-abs__ph" aria-hidden="true">{{ $chInit($p['name']) }}@if($p['photo'])<img src="{{ $p['photo'] }}" alt="" loading="lazy" referrerpolicy="no-referrer" onerror="this.remove()">@endif</span><em class="rb-gr-r rb-gr-r--{{ $r === null ? 0 : $grade($r['rating']) }}">{{ $r === null ? '–' : $cn($r['rating'], 2) }}@if($r !== null && $r['trend'] !== null)<span aria-hidden="true">{{ $r['trend'] === 'up' ? '▲' : '▼' }}</span>@endif</em><b>{{ $p['name'] }}</b>
                    </span>
                    @endforeach
                </div>
                @endforeach
            </div>
            @foreach(['up' => 'In crescita', 'down' => 'In calo'] as $dir => $title)
            @php $list = collect($rt)->filter(fn ($r) => $r['trend'] === $dir)->sortBy(fn ($r) => ($dir === 'up' ? -1 : 1) * ($r['recent'] - $r['rating']))->take(3); @endphp
            <div class="rb-gr-tr rb-gr-tr--{{ $dir }}"><b>{{ $dir === 'up' ? '▲' : '▼' }} {{ $title }}</b><span>{{ $list->isEmpty() ? 'nessuno' : $list->map(fn ($r, $id) => $people[$id]['name'] . ' (' . $cn($r['recent'], 2) . ')')->implode(', ') }}</span></div>
            @endforeach
            @endif
        </div>
        @endforeach
    </div>
    <p class="rb-dt-note">In crescita o in calo: la media delle ultime 5 partite con il voto si è spostata di almeno 0,3 rispetto a prima. Tra parentesi la media delle ultime 5.</p>
</section>
@endif
