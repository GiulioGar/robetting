{{-- Analisi Match · one statistical family (corner, tiri in porta, falli, gialli) in the compact layout: expected values (head-to-head bar) and the
     recent averages on the left, every Over/Under line on the right; per-team lines and history tables in a collapsible panel.
     Expects $fam = [k, title, subtitle, icon, an (analysis|null), unsupported, unit, unavailable, rows, avg, avgLabels, limited, descr, scopeNote]
     plus the show.blade helpers. Presentation only: nothing is recalculated. --}}
@php
    $k = $fam['k'];
    $an = $fam['an'];
    $state = $an === null ? 'unsupported' : (empty($an['available']) ? 'insufficient' : 'ok');
    $dec = fn (?float $v) => $v === null ? 'n.d.' : number_format($v, 1, ',', '');
    $w = fn (float $p) => number_format(max(0, min(1, $p)) * 100, 1, '.', '');
    $ext = $state === 'ok' && ($an['scope'] ?? null) === \App\Services\Prediction\StatFamilyScope::UEFA_EXTENDED;
    $rows = $state === 'ok' ? $fam['rows'] : [];
    $keyLine = collect($rows)->map(fn ($r, $line) => ['line' => (string) $line, 'd' => abs((float) $r['over'] - 0.5)])->sortBy('d')->first()['line'] ?? null;
    $tot = $state === 'ok' ? (float) $an['mu_home'] + (float) $an['mu_away'] : 0.0;
@endphp
<section class="rb-sec" id="fam-{{ $k }}" @if($state !== 'unsupported') data-testid="{{ $k }}-analysis" @endif data-family="{{ $k }}" data-state="{{ $state }}">
    <div class="rb-sec__head">
        <span class="rb-sec__ic" aria-hidden="true">{!! $fam['icon'] !!}</span>
        <div><h2>{{ $fam['title'] }}</h2><p>{{ $fam['subtitle'] }}</p></div>
        <div class="rb-sec__tags">
            @if($state !== 'unsupported')<span class="rb-tag rb-tag--exp" title="Stima statistica nuova, ancora in fase di verifica: da leggere come indicazione.">Sperimentale</span>@endif
            @if($ext)<span class="rb-tag rb-tag--exp" data-testid="{{ $k }}-extended-note" title="Stima applicata alle coppe europee, fuori dai cinque campionati su cui è stata costruita: affidabilità inferiore, da leggere con cautela.">Fuori campione</span>@endif
            @if($state === 'ok' && $fam['limited'])<span class="rb-tag rb-tag--warn" data-testid="overview-limited-{{ $k }}" title="Meno di 5 partite con dati per almeno una delle due squadre: stima meno affidabile.">Storico limitato</span>@endif
        </div>
    </div>
    @if(! empty($fam['scopeNote']))<p class="rb-note mt-0 mb-2" data-testid="{{ $k }}-scope">{{ $fam['scopeNote'] }}</p>@endif

    @if($state === 'unsupported')
    <div class="rb-fam-na">
        <div>
            <b>Nessuna stima:</b> competizione non coperta da questa analisi.
            @if($fam['descr'])<div class="mt-1" data-testid="overview-descriptive-{{ $k }}"><em>Storico, non previsione</em> · media a partita in stagione: {{ $match->homeTeam->name }} <b>{{ $fam['descr']['h'] }}</b>, {{ $match->awayTeam->name }} <b>{{ $fam['descr']['a'] }}</b> <span class="text-nowrap">({{ $fam['descr']['n'] }} partite con dati)</span></div>@endif
            <div class="mt-2">@include('matches.partials.cta', ['href' => '#pane-confronto', 'go' => 'confronto', 'label' => 'Statistiche delle squadre', 'icon' => 'chart', 'size' => 'inline'])</div>
        </div>
    </div>
    @elseif($state === 'insufficient')
    <div class="rb-fam-na" data-testid="{{ $k }}-unavailable">{!! $fam['unavailable'] !!}</div>
    @else
    <div class="rb-fam2">
        <div data-testid="{{ $k }}-expected">
            <div class="rb-box__t">Attesi in questa partita</div>
            <div class="rb-h2h" role="img" aria-label="{{ $fam['unit'] }}: {{ $match->homeTeam->name }} {{ $dec($an['mu_home']) }}, {{ $match->awayTeam->name }} {{ $dec($an['mu_away']) }}, totale {{ $dec($an['expected_total']) }}">
                <div class="rb-h2h__team">{{ $logo('teams', $pl['logos']['home'] ?? null, $match->homeTeam->name, 'rb-mini') }}<b data-{{ $k }}="home">{{ $dec($an['mu_home']) }}</b></div>
                <span class="rb-h2h__track rb-h2h__track--home"><i style="width: {{ $tot > 0 ? $w($an['mu_home'] / $tot) : 0 }}%"></i></span>
                <span class="rb-h2h__tot"><b data-{{ $k }}="total">{{ $dec($an['expected_total']) }}</b><small>totale</small></span>
                <span class="rb-h2h__track rb-h2h__track--away"><i style="width: {{ $tot > 0 ? $w($an['mu_away'] / $tot) : 0 }}%"></i></span>
                <div class="rb-h2h__team rb-h2h__team--away">{{ $logo('teams', $pl['logos']['away'] ?? null, $match->awayTeam->name, 'rb-mini') }}<b data-{{ $k }}="away">{{ $dec($an['mu_away']) }}</b></div>
            </div>
            <div class="rb-avg">
                @foreach(['home' => $match->homeTeam->name, 'away' => $match->awayTeam->name] as $aSide => $aName)
                @php $av = $fam['avg'][$aSide]; @endphp
                <div>
                    <div class="rb-avg__n" title="{{ $aName }}">{{ $logo('teams', $pl['logos'][$aSide] ?? null, $aName, 'rb-mini') }}{{ $aName }}</div>
                    {{ $fam['avgLabels'][0] }} <b>{{ $dec($av[0]) }}</b> · {{ $fam['avgLabels'][1] }} <b>{{ $dec($av[1]) }}</b>
                    <div>media ultime {{ $av[2] }} partite con dati</div>
                </div>
                @endforeach
            </div>
        </div>
        <div data-testid="{{ $k === 'corner' ? 'corner-over-under' : $k . '-total-over-under' }}">
            <div class="rb-box__t">Over/Under <small>· {{ $fam['unit'] }} totali nella partita</small></div>
            <table class="rb-pt">
                <thead><tr><th>Linea</th><th>Over</th><th>Under</th></tr></thead>
                <tbody>
                @foreach($rows as $line => $p)
                    <tr data-line="{{ $line }}">
                        <td>{{ $line }}@if((string) $line === $keyLine)<span class="rb-keymark visually-hidden"> (linea più equilibrata)</span>@endif</td>
                        <td><div class="rb-p"><b>{{ $pct($p['over'] * 100) }}</b><span class="rb-p__bar"><i style="width: {{ $w($p['over']) }}%"></i></span>{{ $fairSpan($p['over']) }}</div></td>
                        <td><div class="rb-p rb-p--u"><b>{{ $pct($p['under'] * 100) }}</b><span class="rb-p__bar"><i style="width: {{ $w($p['under']) }}%"></i></span>{{ $fairSpan($p['under']) }}</div></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            @if($keyLine !== null)<p class="rb-note mt-1">Evidenziata la linea più equilibrata (Over più vicino al 50%).</p>@endif
        </div>
    </div>
    @include('matches.partials.analysis.family-details-' . $k)
    @endif
</section>
