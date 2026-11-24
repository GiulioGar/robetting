<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'ROBETTING')</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
    <nav class="navbar navbar-dark navbar-expand-md mb-4" style="background:#0f3d2c" data-testid="site-navbar">
        <div class="container-xl">
            <a class="navbar-brand d-flex align-items-center gap-2 fw-bold" href="{{ route('home') }}" style="letter-spacing:.04em">
                <img src="{{ asset('images/robetting.png') }}" alt="" width="38" height="38" style="width:38px;height:38px;object-fit:cover;object-position:50% 14%;border-radius:50%;background:#e9f1ed">
                ROBETTING
            </a>
            <div class="d-flex flex-wrap gap-3 small">
                @foreach(['serie-a' => 'Serie A', 'premier-league' => 'Premier League', 'la-liga' => 'La Liga', 'bundesliga' => 'Bundesliga', 'ligue-1' => 'Ligue 1'] as $navSlug => $navLabel)
                <a class="text-white-50 text-decoration-none" href="{{ route('competitions.show', ['competition' => $navSlug]) }}">{{ $navLabel }}</a>
                @endforeach
            </div>
        </div>
    </nav>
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
    <main class="container-xl pb-5">
        @yield('content')
    </main>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
