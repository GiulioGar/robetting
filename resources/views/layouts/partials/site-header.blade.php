@php
    $hdr = $siteHeader ?? ['groups' => [], 'statistics' => null, 'analysis' => null];
    $onMatches = request()->routeIs('home') || request()->routeIs('matches.*');
    $onCompetitions = request()->routeIs('competitions.*');
    $initials = function (string $label): string {
        $w = preg_split('/\s+/u', trim($label), -1, PREG_SPLIT_NO_EMPTY);
        return mb_strtoupper(count($w) > 1 ? mb_substr($w[0], 0, 1) . mb_substr($w[1], 0, 1) : mb_substr($w[0] ?? '?', 0, 2));
    };
@endphp
<header class="rb-hd" data-testid="site-navbar">
    <div class="rb-hd__hex" aria-hidden="true"></div>
    <div class="rb-hd__inner">
        <a class="rb-hd__brand" href="{{ route('home') }}" aria-label="ROBETTING, vai alla home">
            <picture>
                <source media="(max-width: 299.98px)" srcset="{{ asset('images/branding/logo-symbol.svg') }}">
                <img src="{{ asset('images/branding/logo-header.svg') }}" alt="ROBETTING Football Analytics" width="210" height="49">
            </picture>
        </a>

        <button type="button" class="rb-hd__toggle" id="rb-hd-toggle" aria-controls="rb-hd-nav" aria-expanded="false" aria-label="Apri il menu">
            <span class="rb-hd__bars" aria-hidden="true"></span>
        </button>

        <nav class="rb-hd__nav" id="rb-hd-nav" aria-label="Navigazione principale">
            <ul class="rb-hd__list">
                <li class="rb-hd__item">
                    <a class="rb-hd__link{{ $onMatches ? ' is-active' : '' }}" href="{{ route('home') }}"{!! $onMatches ? ' aria-current="page"' : '' !!}>Partite</a>
                </li>

                <li class="rb-hd__item rb-hd__item--menu">
                    @if(count($hdr['groups']))
                    <button type="button" class="rb-hd__link rb-hd__link--btn{{ $onCompetitions ? ' is-active' : '' }}" id="rb-mm-button"
                            aria-haspopup="true" aria-expanded="false" aria-controls="rb-mm">
                        Competizioni
                        <svg class="rb-hd__chev" width="12" height="12" viewBox="0 0 12 12" aria-hidden="true" focusable="false"><path d="M2.5 4.5 6 8l3.5-3.5" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </button>
                    <div class="rb-mm" id="rb-mm" role="group" aria-labelledby="rb-mm-button" hidden data-testid="competitions-menu">
                        @foreach($hdr['groups'] as $group)
                        <div class="rb-mm__col">
                            <p class="rb-mm__title">{{ $group['title'] }}</p>
                            <ul class="rb-mm__list">
                                @foreach($group['items'] as $c)
                                <li>
                                    <a class="rb-mm__link" href="{{ $c['url'] }}">
                                        <span class="rb-mm__logo" aria-hidden="true">{{ $initials($c['label']) }}@if($c['logo'])<img src="{{ $c['logo'] }}" alt="" loading="lazy" referrerpolicy="no-referrer" onload="this.parentNode.classList.add('ok')" onerror="this.remove()">@endif</span>
                                        <span>{{ $c['label'] }}</span>
                                    </a>
                                </li>
                                @endforeach
                            </ul>
                        </div>
                        @endforeach
                    </div>
                    @else
                    <span class="rb-hd__link is-disabled" aria-disabled="true">Competizioni</span>
                    @endif
                </li>

                <li class="rb-hd__item">
                    @if($hdr['statistics'])
                        <a class="rb-hd__link{{ request()->routeIs('statistics.*') ? ' is-active' : '' }}" href="{{ $hdr['statistics'] }}">Statistiche</a>
                    @else
                        <span class="rb-hd__link is-disabled" aria-disabled="true" title="In arrivo">Statistiche</span>
                    @endif
                </li>
                <li class="rb-hd__item">
                    @if($hdr['analysis'])
                        <a class="rb-hd__link{{ request()->routeIs('analysis.*') ? ' is-active' : '' }}" href="{{ $hdr['analysis'] }}">Analisi</a>
                    @else
                        <span class="rb-hd__link is-disabled" aria-disabled="true" title="In arrivo">Analisi</span>
                    @endif
                </li>
            </ul>
        </nav>
    </div>
</header>
