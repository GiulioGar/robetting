<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'ROBETTING')</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="preload" href="{{ asset('fonts/inter-latin.woff2') }}" as="font" type="font/woff2" crossorigin>
    <link href="{{ asset('css/robetting-portal.css') }}?v={{ @filemtime(public_path('css/robetting-portal.css')) }}" rel="stylesheet">
</head>
<body class="rb-portal">
    @include('layouts.partials.site-header')
    {{-- Developer shortcuts (competition pages + quick match links): hidden from the public navigation, opt-in with ?nav_test=1. --}}
    @if(request()->boolean('nav_test'))
    <div class="container-xl mb-3" data-test-nav>
        <div class="d-flex flex-wrap align-items-center gap-2 small">
            <a href="{{ route('home') }}">Home</a>
            @foreach([
                'serie-a'               => 'Serie A',
                'premier-league'        => 'Premier League',
                'la-liga'               => 'La Liga',
                'bundesliga'            => 'Bundesliga',
                'ligue-1'               => 'Ligue 1',
                'uefa-champions-league' => 'Champions League',
                'uefa-europa-league'    => 'Europa League',
                'uefa-conference-league' => 'Conference League',
            ] as $navSlug => $navLabel)
            <span class="text-muted">·</span>
            <a href="{{ route('competitions.show', ['competition' => $navSlug]) }}">{{ $navLabel }}</a>
            @endforeach
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2 small mt-1">
            <span class="text-muted">Test rapidi:</span>
            <a href="{{ route('matches.show', 10692) }}">Napoli-Bodø/Glimt</a>
            <span class="text-muted">·</span>
            <a href="{{ route('matches.show', 5370) }}">Monza-Napoli</a>
        </div>
    </div>
    @endif
    <main class="@yield('main_class', 'container-xl') pb-5">
        @yield('content')
    </main>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="{{ asset('js/robetting-header.js') }}?v={{ @filemtime(public_path('js/robetting-header.js')) }}" defer></script>
</body>
</html>
