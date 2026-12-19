@php $ca = $fam['an']; $f = $ca['features']; @endphp
<details class="rb-more2" data-testid="corner-more"><summary>Per squadra e medie storiche</summary>
<div class="rb-more2__body">
    @if(!empty($ca['team_lines']['home']) && !empty($ca['team_lines']['away']))
    <div data-testid="corner-team-lines">
        <div class="card">
            <div class="card-header py-2 small fw-semibold">Over/Under corner per squadra</div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 text-center">
                    <thead class="table-light"><tr><th class="text-start ps-3">Squadra</th><th>Linea</th><th>Over</th><th class="pe-3">Under</th></tr></thead>
                    <tbody>
                    @foreach(['home' => $match->homeTeam->name, 'away' => $match->awayTeam->name] as $side => $teamName)
                        @foreach($ca['team_lines'][$side] as $line => $p)
                            <tr data-team="{{ $side }}" data-line="{{ $line }}">
                                <td class="text-start ps-3">{{ $loop->first ? $teamName : '' }}</td>
                                <td>{{ $line }}</td>
                                <td>{{ $pct($p['over'] * 100) }}{{ $fairSpan($p['over']) }}</td>
                                <td class="pe-3">{{ $pct($p['under'] * 100) }}{{ $fairSpan($p['under']) }}</td>
                            </tr>
                        @endforeach
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    @endif
    <div data-testid="corner-history">
        <div class="card">
            <div class="card-header py-2 small fw-semibold">Medie storiche corner (ultime 10 partite)</div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 text-center">
                    <thead class="table-light"><tr><th class="text-start ps-3">Squadra</th><th>Fatti</th><th>Concessi</th><th class="pe-3">Partite con dati</th></tr></thead>
                    <tbody>
                        <tr data-team="home"><td class="text-start ps-3">{{ $match->homeTeam->name }}</td><td>{{ $dec($f['h_for10'] ?? null) }}</td><td>{{ $dec($f['h_ag10'] ?? null) }}</td><td class="pe-3">{{ $f['h_n10'] ?? 0 }}</td></tr>
                        <tr data-team="away"><td class="text-start ps-3">{{ $match->awayTeam->name }}</td><td>{{ $dec($f['a_for10'] ?? null) }}</td><td>{{ $dec($f['a_ag10'] ?? null) }}</td><td class="pe-3">{{ $f['a_n10'] ?? 0 }}</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
</details>
@if($fam['limited'])<p class="rb-note" data-testid="corner-limited-history">Storico limitato: le medie si basano su meno di 5 partite con dati per almeno una delle due squadre, la stima è meno affidabile.</p>@endif
