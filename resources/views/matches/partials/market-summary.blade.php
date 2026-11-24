{{-- Shared summary of one statistical family (CORNER, SoT, FALLI, GIALLI): the three expected values + the most balanced total lines.
     Presentation only: values come straight from the family analysis array (nothing recalculated, no new lines).
     Expects: $k (data attribute / testid prefix), $label, $muHome, $muAway, $muTotal, $rows (line => ['over' => p, 'under' => p]), $dec (formatter),
     plus the page scope ($match, $logo, $pl, $pct). --}}
@php
    $hl = collect($rows)
        ->map(fn ($r, $line) => ['line' => (string) $line, 'over' => (float) $r['over'], 'under' => (float) $r['under'], 'd' => abs((float) $r['over'] - 0.5)])
        ->sortBy('d')->take(3)->sortBy(fn ($x) => (float) $x['line'])->values();
    $fq = fn (float $p) => \App\Support\FairOdds::fromProbability($p);
    $fqTxt = fn (float $p) => $fq($p) === null ? '–' : number_format($fq($p), 2, ',', '');
@endphp
@if(($scope ?? null) === \App\Services\Prediction\StatFamilyScope::UEFA_EXTENDED)
<div class="small text-muted mb-2" data-testid="{{ $k }}-extended-note"><span class="badge text-bg-light border fw-normal">Fuori campione</span> Stima applicata alle coppe europee, fuori dal campione di addestramento (cinque campionati nazionali): affidabilità inferiore, da leggere con cautela.</div>
@endif
<div class="rb-fam mt-2" data-testid="{{ $k }}-expected">
    <div class="row g-2 text-center">
        <div class="col-4"><div class="rb-exp">{{ $logo('teams', $pl['logos']['home'] ?? null, $match->homeTeam->name, 'rb-mini') }}<div class="small text-muted rb-exp__n">{{ $match->homeTeam->name }}</div><div class="rb-exp__v" data-{{ $k }}="home">{{ $dec($muHome) }}</div><div class="small text-muted">{{ $label }}</div></div></div>
        <div class="col-4"><div class="rb-exp">{{ $logo('teams', $pl['logos']['away'] ?? null, $match->awayTeam->name, 'rb-mini') }}<div class="small text-muted rb-exp__n">{{ $match->awayTeam->name }}</div><div class="rb-exp__v" data-{{ $k }}="away">{{ $dec($muAway) }}</div><div class="small text-muted">{{ $label }}</div></div></div>
        <div class="col-4"><div class="rb-exp rb-exp--total"><div class="small fw-semibold rb-exp__n" style="line-height:1.6rem">Totale</div><div class="rb-exp__v" data-{{ $k }}="total">{{ $dec($muTotal) }}</div><div class="small text-muted">{{ $label }}</div></div></div>
    </div>
    @if($hl->isNotEmpty())
    <div class="rb-hl mt-3" data-testid="{{ $k }}-highlights">
        <div class="small fw-semibold mb-2">Linee principali <span class="text-muted fw-normal">(le più equilibrate)</span></div>
        @foreach($hl as $x)
        <div class="rb-hl__row">
            <div class="rb-hl__line">{{ $x['line'] }}</div>
            <div class="rb-hl__bar" role="img" aria-label="Over {{ $pct($x['over'] * 100) }}, Under {{ $pct($x['under'] * 100) }}">
                <span class="o" style="flex-basis: {{ max(0, min(100, round($x['over'] * 100))) }}%">@if($x['over'] >= .18)Over {{ $pct($x['over'] * 100) }}@endif</span>
                <span class="u">@if($x['under'] >= .18)Under {{ $pct($x['under'] * 100) }}@endif</span>
            </div>
            <div class="rb-hl__q small text-muted">q. {{ $fqTxt($x['over']) }} / {{ $fqTxt($x['under']) }}</div>
        </div>
        @endforeach
        <div class="small text-muted mt-1">Quote eque Robetting (Over / Under), non quote bookmaker.</div>
    </div>
    @endif
</div>
