@php $sa = $fam['an']; $sf = $sa['features']; @endphp
<details class="rb-more2" data-testid="sot-more"><summary>Per squadra e medie storiche</summary>
<div class="rb-more2__body">
    <div data-testid="sot-team-lines">
        <div class="card">
            <div class="card-header py-2 small fw-semibold">Over/Under tiri in porta per squadra</div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 text-center">
                    <thead class="table-light">
                        <tr><th class="text-start ps-3" rowspan="2">Linea</th><th colspan="2">{{ $match->homeTeam->name }}</th><th colspan="2" class="pe-3">{{ $match->awayTeam->name }}</th></tr>
                        <tr><th>Over</th><th>Under</th><th>Over</th><th class="pe-3">Under</th></tr>
                    </thead>
                    <tbody>
                    @foreach($sa['team_lines']['home'] as $line => $h)
                        @php $aw = $sa['team_lines']['away'][$line]; @endphp
                        <tr data-line="{{ $line }}">
                            <td class="text-start ps-3">{{ $line }}</td>
                            <td data-sot-side="home" data-sot-dir="over">{{ $pct($h['over'] * 100) }}{{ $fairSpan($h['over']) }}</td>
                            <td data-sot-side="home" data-sot-dir="under">{{ $pct($h['under'] * 100) }}{{ $fairSpan($h['under']) }}</td>
                            <td data-sot-side="away" data-sot-dir="over">{{ $pct($aw['over'] * 100) }}{{ $fairSpan($aw['over']) }}</td>
                            <td class="pe-3" data-sot-side="away" data-sot-dir="under">{{ $pct($aw['under'] * 100) }}{{ $fairSpan($aw['under']) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <div data-testid="sot-history">
        <div class="card">
            <div class="card-header py-2 small fw-semibold">Medie storiche tiri in porta (ultime 10 partite)</div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 text-center">
                    <thead class="table-light"><tr><th class="text-start ps-3">Squadra</th><th>Fatti</th><th>Concessi</th><th class="pe-3">Partite con dati</th></tr></thead>
                    <tbody>
                        <tr data-team="home"><td class="text-start ps-3">{{ $match->homeTeam->name }}</td><td>{{ $dec($sf['h_tf10'] ?? null) }}</td><td>{{ $dec($sf['h_ta10'] ?? null) }}</td><td class="pe-3">{{ $sf['h_n10'] ?? 0 }}</td></tr>
                        <tr data-team="away"><td class="text-start ps-3">{{ $match->awayTeam->name }}</td><td>{{ $dec($sf['a_tf10'] ?? null) }}</td><td>{{ $dec($sf['a_ta10'] ?? null) }}</td><td class="pe-3">{{ $sf['a_n10'] ?? 0 }}</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
</details>
@if($fam['limited'])<p class="rb-note" data-testid="sot-limited-history">Storico limitato: le medie si basano su meno di 5 partite con dati per almeno una delle due squadre, la stima è meno affidabile.</p>@endif
