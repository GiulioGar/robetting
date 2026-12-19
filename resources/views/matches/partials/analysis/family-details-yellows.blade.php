@php
    $ya = $fam['an'];
    $yh = $ya['history'];
    $yExcluded = (int) ($yh['home_team']['excluded_10']['disputed'] ?? 0) + (int) ($yh['home_team']['excluded_10']['missing'] ?? 0)
        + (int) ($yh['away_team']['excluded_10']['disputed'] ?? 0) + (int) ($yh['away_team']['excluded_10']['missing'] ?? 0);
@endphp
<details class="rb-more2" data-testid="yellows-more"><summary>Per squadra e medie storiche</summary>
<div class="rb-more2__body">
    <div data-testid="yellows-team-lines">
        <div class="card">
            <div class="card-header py-2 small fw-semibold">Over/Under gialli per squadra</div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 text-center">
                    <thead class="table-light">
                        <tr><th class="text-start ps-3" rowspan="2">Linea</th><th colspan="2">{{ $match->homeTeam->name }}</th><th colspan="2" class="pe-3">{{ $match->awayTeam->name }}</th></tr>
                        <tr><th>Over</th><th>Under</th><th>Over</th><th class="pe-3">Under</th></tr>
                    </thead>
                    <tbody>
                    @foreach($ya['team_lines']['home'] as $line => $h)
                        @php $aw = $ya['team_lines']['away'][$line]; @endphp
                        <tr data-line="{{ $line }}">
                            <td class="text-start ps-3">{{ $line }}</td>
                            <td data-yellows-side="home" data-yellows-dir="over">{{ $pct($h['over'] * 100) }}{{ $fairSpan($h['over']) }}</td>
                            <td data-yellows-side="home" data-yellows-dir="under">{{ $pct($h['under'] * 100) }}{{ $fairSpan($h['under']) }}</td>
                            <td data-yellows-side="away" data-yellows-dir="over">{{ $pct($aw['over'] * 100) }}{{ $fairSpan($aw['over']) }}</td>
                            <td class="pe-3" data-yellows-side="away" data-yellows-dir="under">{{ $pct($aw['under'] * 100) }}{{ $fairSpan($aw['under']) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <div data-testid="yellows-history">
        <div class="card">
            <div class="card-header py-2 small fw-semibold">Medie storiche cartellini gialli e falli (ultime 5 e 10 partite)</div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 text-center">
                    <thead class="table-light">
                        <tr><th class="text-start ps-3">Squadra</th><th>Finestra</th><th>Gialli ricevuti</th><th>Gialli provocati</th><th>Partite con gialli validi</th><th>Falli commessi</th><th>Falli subiti</th><th class="pe-3">Partite con falli</th></tr>
                    </thead>
                    <tbody>
                    @foreach(['home' => 'home_team', 'away' => 'away_team'] as $ySide => $yKey)
                        @php $yt = $yh[$yKey]; $yName = $ySide === 'home' ? $match->homeTeam->name : $match->awayTeam->name; @endphp
                        <tr data-team="{{ $ySide }}" data-window="5"><td class="text-start ps-3">{{ $yName }}</td><td>Ultime 5</td><td>{{ $dec($yt['received_5']) }}</td><td>{{ $dec($yt['provoked_5']) }}</td><td>{{ $yt['matches_5'] }}</td><td>{{ $dec($yt['fouls_committed_5']) }}</td><td>{{ $dec($yt['fouls_suffered_5']) }}</td><td class="pe-3">{{ $yt['fouls_matches_5'] ?? 'n.d.' }}</td></tr>
                        <tr data-team="{{ $ySide }}" data-window="10"><td class="text-start ps-3">{{ $yName }}</td><td>Ultime 10</td><td>{{ $dec($yt['received_10']) }}</td><td>{{ $dec($yt['provoked_10']) }}</td><td>{{ $yt['matches_10'] }}</td><td>{{ $dec($yt['fouls_committed_10']) }}</td><td>{{ $dec($yt['fouls_suffered_10']) }}</td><td class="pe-3">{{ $yt['fouls_matches_10'] ?? 'n.d.' }}</td></tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
</details>
<p class="rb-note" data-testid="yellows-league-mean">Media della competizione in stagione (partite con gialli validi: {{ $yh['league']['matches'] }}): casa {{ $dec($yh['league']['home_mean']) }}, trasferta {{ $dec($yh['league']['away_mean']) }}.</p>
@if($fam['limited'])<p class="rb-note" data-testid="yellows-limited-history">Storico limitato: le medie si basano su meno di 5 partite con gialli validi per almeno una delle due squadre, la stima è meno affidabile.</p>@endif
@if($yExcluded > 0)<p class="rb-note" data-testid="yellows-excluded">Nelle ultime 10 partite delle due squadre {{ $yExcluded }} partite sono escluse perché con dati dei cartellini dubbi o mancanti.</p>@endif
