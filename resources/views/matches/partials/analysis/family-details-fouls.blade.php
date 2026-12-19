@php $fa = $fam['an']; $fh = $fa['history']; @endphp
<details class="rb-more2" data-testid="fouls-more"><summary>Per squadra e medie storiche</summary>
<div class="rb-more2__body">
    <div data-testid="fouls-team-lines">
        <div class="card">
            <div class="card-header py-2 small fw-semibold">Over/Under falli per squadra</div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 text-center">
                    <thead class="table-light">
                        <tr><th class="text-start ps-3" rowspan="2">Linea</th><th colspan="2">{{ $match->homeTeam->name }}</th><th colspan="2" class="pe-3">{{ $match->awayTeam->name }}</th></tr>
                        <tr><th>Over</th><th>Under</th><th>Over</th><th class="pe-3">Under</th></tr>
                    </thead>
                    <tbody>
                    @foreach($fa['team_lines']['home'] as $line => $h)
                        @php $aw = $fa['team_lines']['away'][$line]; @endphp
                        <tr data-line="{{ $line }}">
                            <td class="text-start ps-3">{{ $line }}</td>
                            <td data-fouls-side="home" data-fouls-dir="over">{{ $pct($h['over'] * 100) }}{{ $fairSpan($h['over']) }}</td>
                            <td data-fouls-side="home" data-fouls-dir="under">{{ $pct($h['under'] * 100) }}{{ $fairSpan($h['under']) }}</td>
                            <td data-fouls-side="away" data-fouls-dir="over">{{ $pct($aw['over'] * 100) }}{{ $fairSpan($aw['over']) }}</td>
                            <td class="pe-3" data-fouls-side="away" data-fouls-dir="under">{{ $pct($aw['under'] * 100) }}{{ $fairSpan($aw['under']) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <div data-testid="fouls-history">
        <div class="card">
            <div class="card-header py-2 small fw-semibold">Medie storiche falli (ultime 5 e 10 partite)</div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 text-center">
                    <thead class="table-light">
                        <tr><th class="text-start ps-3" rowspan="2">Squadra</th><th colspan="3">Ultime 5</th><th colspan="3" class="pe-3">Ultime 10</th></tr>
                        <tr><th>Commessi</th><th>Subiti</th><th>Partite con dati</th><th>Commessi</th><th>Subiti</th><th class="pe-3">Partite con dati</th></tr>
                    </thead>
                    <tbody>
                    @foreach(['home' => 'home_team', 'away' => 'away_team'] as $fSide => $fKey)
                        @php $ft = $fh[$fKey]; @endphp
                        <tr data-team="{{ $fSide }}"><td class="text-start ps-3">{{ $fSide === 'home' ? $match->homeTeam->name : $match->awayTeam->name }}</td><td>{{ $dec($ft['committed_5']) }}</td><td>{{ $dec($ft['suffered_5']) }}</td><td>{{ $ft['matches_5'] }}</td><td>{{ $dec($ft['committed_10']) }}</td><td>{{ $dec($ft['suffered_10']) }}</td><td class="pe-3">{{ $ft['matches_10'] }}</td></tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
</details>
<p class="rb-note" data-testid="fouls-league-mean">Media della competizione in stagione (partite con dati: {{ $fh['league']['matches'] }}): casa {{ $dec($fh['league']['home_mean']) }}, trasferta {{ $dec($fh['league']['away_mean']) }}.</p>
@if($fam['limited'])<p class="rb-note" data-testid="fouls-limited-history">Storico limitato: le medie si basano su meno di 5 partite con dati per almeno una delle due squadre, la stima è meno affidabile.</p>@endif
