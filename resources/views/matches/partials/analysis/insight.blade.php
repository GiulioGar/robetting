{{-- "Il nostro insight": rule-based sentences (MatchInsightBuilder) about the public 1X2 prediction, goals and form. Rendered at the top of
     the sidebar on large screens and under the prediction on small ones ($insightPlace = side|inline; only the sidebar copy carries the test id).
     Presentation only. --}}
@php
    $ipp = $publicPrediction;
    $insightLines = \App\Services\Matches\MatchInsightBuilder::build($match->homeTeam->name, $match->awayTeam->name,
        ['home' => (float) $ipp['probability_home'], 'draw' => (float) $ipp['probability_draw'], 'away' => (float) $ipp['probability_away']],
        ['over25' => $goalMarkets['total_goals']['2.5']['over'] ?? null, 'btts' => $goalMarkets['btts']['yes'] ?? null],
        ['home' => $formLevels['home'] ?? null, 'away' => $formLevels['away'] ?? null]);
    $isSide = ($insightPlace ?? 'side') === 'side';
@endphp
<aside class="rb-ins rb-ins--{{ $isSide ? 'side d-none d-lg-block' : 'inline d-lg-none' }}" @if($isSide) data-testid="match-insight" @endif aria-label="Il nostro insight">
    <div class="rb-ins__in">
        <span class="rb-ins__stars" aria-hidden="true"></span>
        <div class="rb-ins__top">
            <span class="rb-ins__botwrap" aria-hidden="true"><span class="rb-ins__halo"></span><img class="rb-ins__bot" src="{{ asset('images/robetting.png') }}" alt="" width="64" height="80"></span>
            <div><span class="rb-ins__kick">Lettura Robetting</span><div class="rb-ins__head">Il nostro insight</div></div>
        </div>
        <ul class="rb-ins__bubble">@foreach($insightLines as $line)<li style="--i: {{ $loop->index }}">{{ $line }}</li>@endforeach</ul>
        <div class="rb-ins__foot">Lettura automatica del pronostico Robetting: non è un consiglio di gioco.</div>
    </div>
</aside>
