{{-- "Quota media" line + reserved VALUE slot of ONE outcome (experimental theoretical comparison). Expects $s (HomeValueComparison selection), $label (outcome), $marketLabel. The tooltip content is server-rendered and shown by robetting-value-tip.js (works on tap). --}}
@php
    $odd = number_format($s['mean_odd'], 2, '.', '');
    $pc = fn (float $v) => number_format($v * 100, 1, ',', '') . '%';
    $ev = ($s['ev'] >= 0 ? '+' : '−') . number_format(abs($s['ev']) * 100, 1, ',', '') . '%';
@endphp
<span class="rb-q" role="button" tabindex="0" aria-expanded="false" data-rb-tip data-testid="home-quote" data-value="{{ $s['value'] ? '1' : '0' }}" aria-label="{{ $marketLabel }} {{ $label }}: quota media {{ $odd }}{{ $s['value'] ? ', VALUE' : '' }}. Mostra i dettagli del confronto">
    <span class="rb-q__odd"><b data-testid="home-quote-odd">{{ $odd }}</b></span>
    <span class="rb-q__slot">@if($s['value'])<span class="rb-value" data-testid="home-value"><img src="{{ asset('images/branding/value-mascot.svg') }}" alt="" width="15" height="15" loading="lazy" decoding="async"><span>VALUE</span></span>@endif</span>
    <span class="rb-tip__src" hidden>
        <strong>{{ $marketLabel }} · {{ $label }}</strong>
        <dl>
            <dt>Probabilità ROBETTING</dt><dd>{{ $pc($s['probability']) }}</dd>
            <dt>Quota media bookmaker</dt><dd>{{ number_format($s['mean_odd'], 3, '.', '') }}</dd>
            <dt>Quota equa teorica (1/p)</dt><dd>{{ number_format($s['fair_odd'], 3, '.', '') }}</dd>
            <dt>Probabilità implicita della quota media</dt><dd>{{ $pc($s['implied']) }}</dd>
            <dt>EV teorico</dt><dd>{{ $ev }}</dd>
            <dt>Bookmaker validi</dt><dd>{{ $s['bookmakers'] }}</dd>
        </dl>
        <p>Confronto matematico teorico basato sulle probabilità del modello ROBETTING, non ancora validato come vantaggio reale sul mercato. La quota media non è una quota necessariamente ottenibile.</p>
    </span>
</span>
