{{-- Sidebar "Osservatorio Quote" (Fase 6A.3, ultra compact table). Presentation only: expects $oddsObservatory (HomeOddsObservatory::build()), $logo, $logoIds. Stored snapshots only, no promotional element, no external link. --}}
@php
    $obsEvents = $oddsObservatory['events'];
    $obsAsOf = $oddsObservatory['as_of'];
    $obsTz = 'Europe/Rome';
    $obsToday = $obsAsOf->copy()->setTimezone($obsTz)->startOfDay();
    $obsOdd = fn (float $o) => number_format($o, 2);
    $obsVisible = max(1, (int) config('odds-observatory.visible_events', 6));
    // Competitions that actually have a listed event (by competition_id), in the order of their first appearance (portal priority).
    $obsComps = [];
    foreach ($obsEvents as $e) { $obsComps[$e['competition_id']] ??= $e['competition_name']; }
    // Time of an observation in Rome time; the date is added only when it is not today.
    $obsStamp = function (?\Carbon\CarbonInterface $t) use ($obsTz, $obsToday) {
        if ($t === null) { return null; }
        $l = $t->copy()->setTimezone($obsTz);
        return $l->isSameDay($obsToday) ? $l->format('H:i') : $l->format('d/m H:i');
    };
@endphp
<section class="rb-obs" data-testid="odds-observatory" data-obs data-market="1x2" aria-labelledby="rb-obs-title">
    <header class="rb-obs__head">
        <h2 id="rb-obs-title">Osservatorio Quote</h2>
        <p>Prossime 24h</p>
    </header>

    @if(count($obsEvents) === 0)
        <div class="rb-obs__empty" data-testid="odds-empty">Nessuna quota recente disponibile per le partite delle prossime 24 ore.</div>
    @else
        <div class="rb-obs__ctl" data-obs-ctl hidden>
            <select class="rb-obs__select" data-obs-filter aria-label="Filtra per competizione">
                <option value="">Tutte le competizioni</option>
                @foreach($obsComps as $cid => $cname)
                    <option value="{{ $cid }}">{{ $cname }}</option>
                @endforeach
            </select>
            <div class="rb-obs__tabs" role="tablist" aria-label="Mercato" data-obs-tabs>
                <button type="button" role="tab" id="rb-obs-t-1x2" class="rb-obs__tab is-on" aria-selected="true" aria-controls="rb-obs-list" data-obs-tab="1x2">1X2</button>
                <button type="button" role="tab" id="rb-obs-t-ou25" class="rb-obs__tab" aria-selected="false" aria-controls="rb-obs-list" data-obs-tab="ou25" tabindex="-1">Over/Under 2.5</button>
            </div>
        </div>

        <div class="rb-obs__scroll" data-obs-scroll data-visible="{{ $obsVisible }}">
            <div class="rb-obs__list" id="rb-obs-list" role="tabpanel" tabindex="0" aria-label="Eventi con quote, scorri per vedere gli altri" data-obs-list>
                <div class="rb-obs__cols" aria-hidden="true">
                    <span>Incontro</span>
                    <span class="rb-obs__colset rb-obs__colset--3" data-obs-cols="1x2"><i>1</i><i>X</i><i>2</i></span>
                    <span class="rb-obs__colset rb-obs__colset--2" data-obs-cols="ou25"><i>Over 2.5</i><i>Under 2.5</i></span>
                </div>
            @foreach($obsEvents as $e)
                @php
                    $k = $e['kickoff_at'];
                    $dayLabel = $k->isSameDay($obsToday) ? 'Oggi' : 'Domani';
                    $full = $e['home_name'] . ' - ' . $e['away_name'];
                @endphp
                <article class="rb-obs__ev" data-testid="odds-event" data-match-id="{{ $e['match_id'] }}" data-comp="{{ $e['competition_id'] }}">
                    <div class="rb-obs__meta">
                        <span class="rb-obs__comp" data-testid="odds-competition">{{ $e['competition_name'] }}</span>
                        <span aria-hidden="true">·</span>
                        <time datetime="{{ $k->copy()->utc()->toIso8601String() }}">{{ $dayLabel }} <b>{{ $k->format('H:i') }}</b></time>
                    </div>
                    <a class="rb-obs__fixture" href="{{ route('matches.show', $e['match_id']) }}" title="{{ $full }}" aria-label="Apri la partita {{ $full }}">
                        <span class="rb-obs__team">{{ $logo('teams', $logoIds['teams'][$e['home_team_id']] ?? null, $e['home_name']) }}<span class="rb-obs__name">{{ $e['home_short'] }}</span></span>
                        <span class="rb-obs__dash" aria-hidden="true">–</span>
                        <span class="rb-obs__team">{{ $logo('teams', $logoIds['teams'][$e['away_team_id']] ?? null, $e['away_name']) }}<span class="rb-obs__name">{{ $e['away_short'] }}</span></span>
                    </a>

                    @php $m = $e['markets']['1x2']; @endphp
                    <div class="rb-obs__mkt" data-obs-panel="1x2" data-testid="odds-1x2">
                        @if($m)
                            <div class="rb-obs__odds rb-obs__odds--3">
                                <span class="rb-obs__odd"><small>1</small><strong>{{ $obsOdd($m['home']) }}</strong></span>
                                <span class="rb-obs__odd"><small>X</small><strong>{{ $obsOdd($m['draw']) }}</strong></span>
                                <span class="rb-obs__odd"><small>2</small><strong>{{ $obsOdd($m['away']) }}</strong></span>
                            </div>
                            <div class="rb-obs__src" data-testid="odds-source">
                                <b>{{ $m['bookmaker'] }}</b> · rilevata {{ $obsStamp($m['fetched_at']) }}@if(($m['verified_at'] ?? null) && $obsStamp($m['verified_at']) !== $obsStamp($m['fetched_at'])) <span data-testid="odds-verified" title="Ultima volta che il fornitore ha restituito questa stessa quota">· verificata {{ $obsStamp($m['verified_at']) }}</span>@endif @if($m['provider_updated_at']) <span title="Ultimo aggiornamento comunicato dal fornitore">· agg. {{ $obsStamp($m['provider_updated_at']) }}</span>@endif
                            </div>
                        @else
                            <div class="rb-obs__odds rb-obs__odds--3"><span class="rb-obs__nil" aria-hidden="true">—</span></div>
                            <div class="rb-obs__src rb-obs__na" data-testid="odds-na">1X2 non disponibile</div>
                        @endif
                    </div>

                    @php $m = $e['markets']['ou25']; @endphp
                    <div class="rb-obs__mkt" data-obs-panel="ou25" data-testid="odds-ou25">
                        @if($m)
                            <div class="rb-obs__odds rb-obs__odds--2">
                                <span class="rb-obs__odd"><small>Over 2.5</small><strong>{{ $obsOdd($m['over']) }}</strong></span>
                                <span class="rb-obs__odd"><small>Under 2.5</small><strong>{{ $obsOdd($m['under']) }}</strong></span>
                            </div>
                            <div class="rb-obs__src" data-testid="odds-source">
                                <b>{{ $m['bookmaker'] }}</b> · rilevata {{ $obsStamp($m['fetched_at']) }}@if(($m['verified_at'] ?? null) && $obsStamp($m['verified_at']) !== $obsStamp($m['fetched_at'])) <span data-testid="odds-verified" title="Ultima volta che il fornitore ha restituito questa stessa quota">· verificata {{ $obsStamp($m['verified_at']) }}</span>@endif @if($m['provider_updated_at']) <span title="Ultimo aggiornamento comunicato dal fornitore">· agg. {{ $obsStamp($m['provider_updated_at']) }}</span>@endif
                            </div>
                        @else
                            <div class="rb-obs__odds rb-obs__odds--2"><span class="rb-obs__nil" aria-hidden="true">—</span></div>
                            <div class="rb-obs__src rb-obs__na" data-testid="odds-na">Over/Under 2.5 non disponibile</div>
                        @endif
                    </div>
                </article>
            @endforeach
            </div>
            <div class="rb-obs__more" aria-live="polite"><span data-obs-count>{{ count($obsEvents) }} {{ count($obsEvents) === 1 ? 'evento' : 'eventi' }}</span>@if(count($obsEvents) > $obsVisible)<span data-obs-more> · scorri per vedere gli altri <i aria-hidden="true">▾</i></span>@endif</div>
        </div>
    @endif

    <footer class="rb-obs__foot">
        <p>Quote API-Football pre-partita, rilevate nelle ultime {{ rtrim(rtrim(number_format((float) config('odds-observatory.max_age_hours'), 1, '.', ''), '0'), '.') }} ore; possono variare, non sono quote Robetting. Informazione, senza alcuna offerta di scommessa.</p>
        <p class="rb-obs__legal"><strong>18+</strong> Gioco vietato ai minori di 18 anni, può causare dipendenza patologica. Gioca responsabilmente.</p>
    </footer>
</section>
