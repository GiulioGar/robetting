{{-- Competition card of the home (moved unchanged from matches/index.blade.php). Expects $comp, $dayMatches, $competitionName and the page helpers ($logo, $pct, $statusLabel, $liveLabel, $logoIds, $predictions). --}}
<section class="rb-group" data-testid="home-group" data-competition="{{ $comp->slug }}">
    <div class="rb-group__head">
        {{ $logo('leagues', $logoIds['competitions'][$comp->id] ?? null, $competitionName) }}
        <a href="{{ route('competitions.show', ['competition' => $comp->slug]) }}">{{ $competitionName }}</a>
        <span class="rb-group__count">{{ $dayMatches->count() }} {{ $dayMatches->count() === 1 ? 'partita' : 'partite' }}</span>
    </div>
    @foreach($dayMatches as $match)
    @php
        $prediction = $match->status === 'scheduled' ? ($predictions[$match->id] ?? null) : null;
        $hasScore = $match->home_score_ft !== null && $match->away_score_ft !== null;
        $isLive = $match->status === 'live';
        $hasLive = $isLive && $match->current_home_score !== null && $match->current_away_score !== null;
        $pillClass = match ($match->status) { 'live' => 'rb-pill--live', 'finished' => 'rb-pill--finished', 'scheduled' => '', default => 'rb-pill--warn' };
        $probs = $prediction ? [['1', $prediction['probability_home']], ['X', $prediction['probability_draw']], ['2', $prediction['probability_away']]] : [];
        $top = $prediction ? max($prediction['probability_home'], $prediction['probability_draw'], $prediction['probability_away']) : null;
    @endphp
    <a href="{{ route('matches.show', $match) }}" target="_blank" rel="noopener noreferrer" class="rb-row" data-testid="home-match" data-status="{{ $match->status }}">
        <div>
            <div class="rb-row__time">{{ $match->kickoff_at?->copy()->setTimezone('Europe/Rome')->format('H:i') ?? '–' }}</div>
            <span class="rb-pill {{ $pillClass }}">{{ $statusLabel($match->status) }}@if($isLive && $match->live_minute !== null) {{ $match->live_minute }}'@elseif($isLive && $liveLabel($match->live_status)) {{ $liveLabel($match->live_status) }}@endif</span>
        </div>
        <div class="rb-row__teams">
            <div class="rb-row__team">{{ $logo('teams', $logoIds['teams'][$match->home_team_id] ?? null, $match->homeTeam->name) }}<span class="n">{{ $match->homeTeam->name }}</span></div>
            <div class="rb-row__team">{{ $logo('teams', $logoIds['teams'][$match->away_team_id] ?? null, $match->awayTeam->name) }}<span class="n">{{ $match->awayTeam->name }}</span></div>
        </div>
        <div class="rb-row__score">
            @if($hasLive)
                <div style="color:#c0392b">{{ $match->current_home_score }}</div><div style="color:#c0392b">{{ $match->current_away_score }}</div>
            @elseif($hasScore)
                <div>{{ $match->home_score_ft }}</div><div>{{ $match->away_score_ft }}</div>
            @else
                <div class="rb-row__vs">–</div><div class="rb-row__vs">–</div>
            @endif
        </div>
        @if($prediction !== null)
        <div class="rb-row__probs" data-testid="home-probs" title="Probabilità 1X2 Robetting (stima prepartita)">
            @foreach($probs as [$label, $p])
            <span class="rb-chip {{ $p === $top ? 'rb-chip--top' : '' }}">{{ $label }} {{ $pct($p * 100) }}</span>
            @endforeach
        </div>
        @elseif($match->status === 'scheduled')
        <div class="rb-row__na" data-testid="home-probs-na">Previsione non disponibile</div>
        @endif
        @if($hasScore || $hasLive)<span class="visually-hidden">{{ $hasLive ? $match->current_home_score . ' - ' . $match->current_away_score : $match->home_score_ft . ' - ' . $match->away_score_ft }}</span>@endif
    </a>
    @endforeach
</section>
