<?php

return [
    'api_key'  => env('API_FOOTBALL_KEY'),
    'base_url' => env('API_FOOTBALL_BASE_URL', 'https://v3.football.api-sports.io'),

    // Late Enrichment Refresh — retry policy for v2 rows missing advanced statistics.
    // API-Football adds expected_goals / goals_prevented retroactively.
    //   initial_delay_days : minimum wait after first fetch before enrichment is attempted,
    //                        to avoid a double-fetch immediately after a normal sync.
    //   retry_days         : minimum interval between subsequent enrichment re-checks.
    //   max_age_days       : stop enriching matches older than this (API backfill window).
    'late_stats_initial_delay_days' => (int) env('API_FOOTBALL_LATE_STATS_INITIAL_DELAY_DAYS', 2),
    'late_stats_retry_days'         => (int) env('API_FOOTBALL_LATE_STATS_RETRY_DAYS', 7),
    'late_stats_max_age_days'       => (int) env('API_FOOTBALL_LATE_STATS_MAX_AGE_DAYS', 180),

    // Odds V1 — PRE-MATCH 1X2 (Match Winner) prospective collection, append-only.
    // Scope = core_leagues + the 3 UEFA club competitions (additional_competitions).
    //   match_winner_bet_id   : API-Football bet id of "Match Winner" (1 per the provider's
    //                           /odds/bets reference; verify with GET /odds/bets?search=Match Winner).
    //                           A bet is also accepted when its name equals match_winner_bet_name.
    //   throttle_minutes      : min interval between successful syncs of the same competition
    //                           (pre-match odds refresh ~every 3h at the provider).
    //   error_retry_minutes   : min interval after a failed attempt.
    //   horizon_days          : only competitions with a scheduled fixture within this window are queried.
    //   max_pages             : hard cap on /odds pages per (league, season) per run.
    'odds' => [
        'enabled'              => (bool) env('API_FOOTBALL_ODDS_ENABLED', true),
        'match_winner_bet_id'  => (int) env('API_FOOTBALL_ODDS_MATCH_WINNER_BET_ID', 1),
        'match_winner_bet_name' => 'Match Winner',
        'throttle_minutes'     => (int) env('API_FOOTBALL_ODDS_THROTTLE_MINUTES', 180),
        'error_retry_minutes'  => (int) env('API_FOOTBALL_ODDS_ERROR_RETRY_MINUTES', 60),
        'horizon_days'         => (int) env('API_FOOTBALL_ODDS_HORIZON_DAYS', 14),
        'max_pages'            => (int) env('API_FOOTBALL_ODDS_MAX_PAGES', 20),
    ],

    // Odds GOAL — PRE-MATCH goal-market quotes (append-only goal_odds_snapshots). Scope = same perimeter as the
    // 1X2 collection: core_leagues + the 3 UEFA club competitions (additional_competitions).
    // Acquisition (Step 45 probe): ONE unfiltered `/odds?league=&season=&page=N` family per competition
    // (10 fixtures/page, every market) instead of one filtered family per bet; the bets below are
    // filtered explicitly at parse time. Bet ids: 5 Goals Over/Under, 8 Both Teams Score,
    // 16 Total - Home, 17 Total - Away. Throttle/horizon/max_pages mirror the 1X2 collection
    // but are tracked separately (sync_type goal_odds_sync).
    'goal_odds' => [
        'enabled'             => (bool) env('API_FOOTBALL_GOAL_ODDS_ENABLED', true),
        'bets'                => [
            5  => 'total_goals',
            8  => 'btts',
            16 => 'team_goals_home',
            17 => 'team_goals_away',
        ],
        'throttle_minutes'    => (int) env('API_FOOTBALL_GOAL_ODDS_THROTTLE_MINUTES', 180),
        'error_retry_minutes' => (int) env('API_FOOTBALL_GOAL_ODDS_ERROR_RETRY_MINUTES', 60),
        'horizon_days'        => (int) env('API_FOOTBALL_GOAL_ODDS_HORIZON_DAYS', 14),
        'max_pages'           => (int) env('API_FOOTBALL_GOAL_ODDS_MAX_PAGES', 20),
    ],

    // Canonical slug for each core league ID. Used by the league importer to
    // map API-Football's numeric ID to the project's canonical competition slug.
    // core_leagues = competitions Robetting predicts on. Never mix with
    // additional_competitions below, even though both feed the same importer.
    'core_leagues' => [
        135 => 'serie-a',
        39  => 'premier-league',
        140 => 'la-liga',
        78  => 'bundesliga',
        61  => 'ligue-1',
    ],

    // Non-core competitions Robetting still imports — Team History / Elo
    // Network data only, never prediction-eligible (see CORE_COMPETITION_IDS
    // in OfficialPredictionCaptureService, which is unaffected by this list).
    // The 3 UEFA club competitions are imported in FULL (Elo Network, see
    // SyncAdditionalCompetition). The 6 national cups are imported
    // SELECTIVELY — fixtures only where a core team is involved (see
    // SyncSelectiveCompetition, Step B1) — both share this same config
    // bucket because both are equally "never core_leagues".
    'additional_competitions' => [
        2   => 'uefa-champions-league',
        3   => 'uefa-europa-league',
        848 => 'uefa-conference-league',
        137 => 'coppa-italia',
        45  => 'fa-cup',
        48  => 'league-cup',
        143 => 'copa-del-rey',
        81  => 'dfb-pokal',
        66  => 'coupe-de-france',
    ],

    // Results-only competitions: fixtures/results are imported so that DESCRIPTIVE statistics ("Totale" on the match page)
    // see the teams' full history, but they are NEVER a model input and never enable odds / official predictions /
    // detailed statistics:
    //   - not in additional_competitions -> MatchDataScope = UNKNOWN (excluded from Team History);
    //   - excluded from the legacy Elo replay (TeamEloCalculator, allowed ids = null) and from the Candidate47 schedule
    //     history (PreMatchFeatureAggregator::loadScheduleHistory), via MatchDataScope::resultsOnlyCompetitionIds();
    //   - network/extended Elo whitelist core_leagues + additional_competitions only, so they never see these.
    // Onboard one league + season (3 API calls: league, teams, fixtures; no statistics):
    //   php artisan robetting:sync-additional-competition --league=<id> --season=<year>
    // Format: API-Football league id => canonical competition slug. Nothing here is synced periodically.
    'results_only_competitions' => [
        271 => 'hungary-nb-i',   // Hungary NB I (id verified via GET /leagues?country=Hungary&season=2026)
        // Step 149 - national leagues of the UEFA 2026/27 teams (census Step 147/148; ids verified with /leagues?team=). Config only:
        // nothing is imported until `robetting:import-national-leagues --execute` is run (see 'national_import' below).
        310 => 'albania-superliga',
        312 => 'andorra-1a-divisio',
        342 => 'armenia-premier-league',
        218 => 'austria-bundesliga',
        419 => 'azerbaijan-premyer-liqa',
        144 => 'belgium-jupiler-pro-league',
        315 => 'bosnia-premijer-liga',
        172 => 'bulgaria-first-league',
        210 => 'croatia-hnl',
        318 => 'cyprus-1-division',
        345 => 'czech-republic-czech-liga',
        119 => 'denmark-superliga',
        367 => 'faroe-islands-meistaradeildin',
        244 => 'finland-veikkausliiga',
        327 => 'georgia-erovnuli-liga',
        758 => 'gibraltar-premier-division',
        197 => 'greece-super-league-1',
        164 => 'iceland-urvalsdeild',
        357 => 'ireland-premier-division',
        383 => 'israel-ligat-ha-al',
        389 => 'kazakhstan-premier-league',
        664 => 'kosovo-superliga',
        365 => 'latvia-virsliga',
        362 => 'lithuania-a-lyga',
        88  => 'netherlands-eredivisie',
        408 => 'northern-ireland-premiership',
        103 => 'norway-eliteserien',
        106 => 'poland-ekstraklasa',
        94  => 'portugal-primeira-liga',
        95  => 'portugal-segunda-liga',
        283 => 'romania-liga-i',
        179 => 'scotland-premiership',
        286 => 'serbia-super-liga',
        332 => 'slovakia-super-liga',
        373 => 'slovenia-1-snl',
        113 => 'sweden-allsvenskan',
        207 => 'switzerland-super-league',
        203 => 'turkey-super-lig',
        333 => 'ukraine-premier-league',
    ],

    // Step 149 - national-league batch import (robetting:import-national-leagues). The command is a DRY RUN (transaction rolled back)
    // unless --execute is passed AND allow_execute is true: this flag is the second key that prevents an accidental mass import.
    // Data lands in results_only_competitions (MatchDataScope UNKNOWN: out of Team History / Elo / Candidate47). The CORNER/SoT/FALLI/GIALLI feature builders take the last-N matches of ANY competition, so
    // the leagues listed in 'league_ids' below are excluded from those windows (Step 150).
    'national_import' => [
        'allow_execute' => (bool) env('API_FOOTBALL_NATIONAL_IMPORT_ALLOW_EXECUTE', false),
        'replay_dir'    => storage_path('app/imports/uefa_census/replay'),
        // The 39 national leagues of this import (keys of results_only_competitions). Their matches are EXCLUDED from the last-N windows of
        // the CORNER / SoT / FALLI / GIALLI feature builders (FootballMatch::scopeNotNationalImport), which otherwise scan ANY competition.
        // Hungary NB I (271) is deliberately NOT listed: it was already visible to those windows before this import and stays unchanged.
        // Public surface and refresh of those leagues, independent of each other and of 'league_ids' (which keeps meaning "no prediction, out of model windows"):
        //  - public_visibility: the matches are listed on the home (block "Altre competizioni") and in its day navigation (FootballMatch::scopeVisibleOnHome).
        //  - refresh_calendar_results: the serve loops refresh their calendar (fixtures?league&season) and their results (fixtures?ids=...); never statistics/events/odds/predictions.
        // Set either to false (env) to restore the Step 152 behaviour. NB: with the refresh on, new national matches get a result but NO statistics (see runbook section 12).
        'public_visibility'        => (bool) env('API_FOOTBALL_NATIONAL_PUBLIC_VISIBILITY', true),
        'refresh_calendar_results' => (bool) env('API_FOOTBALL_NATIONAL_REFRESH_CALENDAR_RESULTS', true),
        'league_ids'    => [88, 94, 95, 103, 106, 113, 119, 144, 164, 172, 179, 197, 203, 207, 210, 218, 244, 283, 286, 310, 312, 315, 318, 327, 332, 333, 342, 345, 357, 362, 365, 367, 373, 383, 389, 408, 419, 664, 758],
    ],
];
