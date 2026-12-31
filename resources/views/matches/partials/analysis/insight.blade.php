{{-- "Il nostro insight": headline + the most notable signals picked by MatchInsightBuilder (controller: $matchInsight). Rendered at the top
     of the sidebar on large screens and under the prediction on small ones ($insightPlace = side|inline; only the sidebar copy carries
     the test id). The sidebar copy also holds the comment on Statistiche Dettagliate ($statsInsight), shown by the tab script while that tab
     is open, and the two on Confronto Squadre ($compareInsight, one per scope). $insightPlace = dettagli|confronto-total|confronto-competition
     are the small-screen copies at the top of those tabs. Presentation only: never a betting suggestion. --}}
@php
    $mi = $matchInsight ?? null;
    $place = $insightPlace ?? 'side';
    $isSide = $place === 'side';
    $insTabs = ['dettagli' => $statsInsight ?? null, 'confronto-total' => $compareInsight['total'] ?? null, 'confronto-competition' => $compareInsight['competition'] ?? null];
    $inTab = array_key_exists($place, $insTabs);
    $insViews = array_filter($inTab ? [$place => $insTabs[$place]] : ['default' => $mi] + ($isSide ? $insTabs : []));
    $s = fn (string $p) => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . $p . '</svg>';
    $catIcons = [
        'gol'        => $s('<path d="M2.5 19V6h19v13"/><path d="M2.5 10h19M7 6v13M17 6v13" stroke-width="1" opacity=".5"/><circle cx="12" cy="14.5" r="3" fill="currentColor"/>'),
        'corner'     => $s('<path d="M6 21V3"/><path d="M6 4h11l-3 4 3 4H6" fill="currentColor"/>'),
        'sot'        => $s('<circle cx="12" cy="12" r="8"/><circle cx="12" cy="12" r="4"/><circle cx="12" cy="12" r="1" fill="currentColor"/>'),
        'fouls'      => $s('<path d="M4 12a5 5 0 0 0 9 3h6l1-4h-8.5A5 5 0 0 0 4 12z"/><path d="M15 8l2-3"/>'),
        'yellows'    => '<svg viewBox="0 0 24 24"><rect x="7" y="3.5" width="10" height="16" rx="2" transform="rotate(8 12 11)" fill="#f2c200"/></svg>',
        'forma'      => $s('<path d="M3 17l6-6 4 4 8-8"/><path d="M15 7h6v6"/>'),
        'casa'       => $s('<path d="M3 11l9-7 9 7"/><path d="M5 10v10h14V10"/>'),
        'assenze'    => $s('<path d="M12 6v12M6 12h12" stroke-width="3"/>'),
        'precedenti' => $s('<path d="M8 4v6M16 4v6"/><rect x="4" y="7" width="16" height="13" rx="2"/><path d="M8 14h8"/>'),
        'keeper'     => $s('<path d="M3 20V6h18v14M3 11h18M8 6v14M13 6v14M18 6v14M3 16h18" stroke-width="1.6"/>'),
        'calendario' => $s('<rect x="4" y="5" width="16" height="15" rx="2"/><path d="M4 10h16M9 3v4M15 3v4"/>'),
    ];
@endphp
@if($insViews !== [])
<aside class="rb-ins rb-ins--{{ $isSide ? 'side d-none d-lg-block' : ($inTab ? 'pane' . ($mi !== null ? ' d-lg-none' : '') : 'inline d-lg-none') }}" @if($isSide) data-testid="match-insight" @endif aria-label="Il nostro insight">
    <div class="rb-ins__in">
        <span class="rb-ins__stars" aria-hidden="true"></span>
        @foreach($insViews as $insKey => $mi)
        <div class="rb-ins__view" data-ins-view="{{ $insKey }}" @if($place === 'side' && $insKey !== 'default') hidden @endif>
        <div class="rb-ins__top">
            <span class="rb-ins__botwrap" aria-hidden="true"><span class="rb-ins__halo"></span><img class="rb-ins__bot" src="{{ asset('images/robetting.png') }}" alt="" width="64" height="80"></span>
            <p class="rb-ins__bubble" data-insight="headline">{{ $mi['headline'] }}</p>
        </div>
        @if($mi['signals'] !== [])
        <div class="rb-ins__lbl">{{ $insKey !== 'default' ? 'Cosa dicono i numeri' : 'Da tenere d\'occhio' }}</div>
        <ul class="rb-ins__sig">
            @foreach($mi['signals'] as $sig)
            <li class="rb-ins__s rb-ins__s--{{ $sig['tone'] }}" style="--i: {{ $loop->index }}" data-signal="{{ $sig['key'] }}">
                <span class="rb-ins__si" aria-hidden="true">{!! $catIcons[$sig['cat']] ?? '' !!}</span>
                <span class="rb-ins__st">{{ $sig['text'] }}</span>
                <a class="rb-ins__go" href="{{ $sig['href'] }}" data-rb-go="{{ $sig['go'] }}" aria-label="Vai al dettaglio">→</a>
            </li>
            @endforeach
        </ul>
        @endif
        </div>
        @endforeach
        <div class="rb-ins__foot">Lettura automatica delle statistiche di questa partita: non è un consiglio di gioco.</div>
    </div>
</aside>
@endif
