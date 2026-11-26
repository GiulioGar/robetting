<?php

/**
 * Step 150 - reproducible baseline of the five prediction families on a small UEFA sample, to prove that an import of national-league
 * data does not move any predictive input. READ-ONLY (no DB writes, no API).
 *
 *   BASELINE_OUT=storage/app/imports/uefa_census/baseline_before.json php artisan tinker --execute="include 'tools/scripts/prediction_baseline_snapshot.php';"
 *   (run again with another BASELINE_OUT after the import, then: php tools/scripts/prediction_baseline_snapshot.php compare A.json B.json)
 *
 * Sample (deterministic, ordered by kickoff then id): UEFA 2026/27 matches involving the teams of the league(s) in BASELINE_LEAGUES
 * (API league ids, default 144), upcoming ones first, plus upcoming matches of teams from OTHER national leagues of the census.
 * GOAL (Candidate47, Champions profile, same call as the match page) only exists for scheduled matches; the four statistic families
 * are computed for every sampled match. Numbers are rounded to 9 decimals; the file stores the full outputs plus a sha1 per family.
 */

use App\Models\FootballMatch;
use App\Services\Prediction\Corner\CornerModelService;
use App\Services\Prediction\Fouls\FoulsModelService;
use App\Services\Prediction\PublicMatchPredictionService;
use App\Services\Prediction\Sot\SotModelService;
use App\Services\Prediction\Yellows\YellowsModelService;
use Illuminate\Support\Facades\DB;

if (($argv[1] ?? null) === 'compare') {
    $a = json_decode(file_get_contents($argv[2]), true)['matches'];
    $b = json_decode(file_get_contents($argv[3]), true)['matches'];
    $diff = [];
    foreach ($a as $id => $row) {
        foreach (['goal', 'corner', 'sot', 'fouls', 'yellows', 'features'] as $fam) {
            if (($row[$fam]['sha1'] ?? null) !== ($b[$id][$fam]['sha1'] ?? 'missing')) {
                $keys = $fam === 'features' ? array_keys(array_filter(($row[$fam]['data'] ?? []) + ($b[$id][$fam]['data'] ?? []), fn ($v, $k) => ($row[$fam]['data'][$k] ?? null) !== ($b[$id][$fam]['data'][$k] ?? null), ARRAY_FILTER_USE_BOTH)) : [];
                $diff[] = "$id/$fam" . ($keys ? ' [' . implode(',', array_slice($keys, 0, 6)) . ']' : '');
            }
        }
    }
    echo json_encode(['matches' => count($a), 'families_compared' => count($a) * 6, 'different' => $diff], JSON_PRETTY_PRINT), "\n";

    return;
}

$round = function ($v) use (&$round) {
    if (is_array($v)) {
        return array_map($round, $v);
    }

    return is_float($v) ? round($v, 9) : $v;
};
$pack = fn ($v) => ['sha1' => sha1(json_encode($v)), 'data' => $v];

$leagueIds = array_filter(array_map('intval', explode(',', (string) (getenv('BASELINE_LEAGUES') ?: '144'))));
$ds = DB::table('data_sources')->where('slug', 'api-football')->value('id');
$teamsOf = fn (array $ids) => DB::table('team_external_ids')->where('data_source_id', $ds)->whereIn('external_id', array_map('strval', $ids))->pluck('team_id')->all();

// teams of the pilot league(s) according to the census (api team ids of the UEFA teams whose national league is in $leagueIds)
$census = array_map(fn ($l) => str_getcsv($l, ',', '"', '\\'), file(base_path('storage/app/imports/uefa_census/census_teams.csv')));
$head = array_shift($census);
$rows = array_map(fn ($r) => array_combine($head, $r), $census);
$pilotApi = array_column(array_filter($rows, fn ($r) => in_array((int) $r['league_id'], $leagueIds, true)), 'api_team_id');
$otherApi = array_column(array_filter($rows, fn ($r) => $r['source'] === 'api' && !in_array((int) $r['league_id'], $leagueIds, true)), 'api_team_id');
$pilot = $teamsOf($pilotApi);
$other = $teamsOf($otherApi);

$uefa = FootballMatch::with(['competition', 'homeTeam:id,name', 'awayTeam:id,name'])
    ->whereHas('competition', fn ($q) => $q->where('slug', 'like', 'uefa-%'))
    ->whereHas('season', fn ($q) => $q->where('year_start', 2026))
    ->orderBy('kickoff_at')->orderBy('id');
$involving = fn (array $ids) => (clone $uefa)->where(fn ($q) => $q->whereIn('home_team_id', $ids)->orWhereIn('away_team_id', $ids));

// Step 151 sample: Belgian teams (upcoming + historical), other national leagues (upcoming + historical, incl. thin-history teams),
// and the five core leagues (must never move). BASELINE_SCALE=2 widens it (~56 matches).
$k = (int) (getenv('BASELINE_SCALE') ?: 1);
$core = FootballMatch::with(['competition', 'homeTeam:id,name', 'awayTeam:id,name'])
    ->whereHas('competition', fn ($q) => $q->whereIn('slug', ['serie-a', 'premier-league', 'la-liga', 'bundesliga', 'ligue-1']))
    ->orderBy('kickoff_at')->orderBy('id');
$sample = collect()
    ->merge($involving($pilot)->where('status', 'scheduled')->limit(6 * $k)->get())
    ->merge($involving($pilot)->where('status', 'finished')->orderByDesc('kickoff_at')->limit(4 * $k)->get())
    ->merge($involving($other)->where('status', 'scheduled')->limit(6 * $k)->get())
    ->merge($involving($other)->where('status', 'finished')->orderByDesc('kickoff_at')->limit(3 * $k)->get())
    ->merge((clone $core)->where('status', 'scheduled')->where('kickoff_at', '>', now())->limit(3 * $k)->get())
    ->merge((clone $core)->where('status', 'finished')->orderByDesc('kickoff_at')->limit(2 * $k)->get())
    ->unique('id')->values();

$goalSvc = app(PublicMatchPredictionService::class);
$out = ['generated_at' => now()->toIso8601String(), 'pilot_leagues' => array_values($leagueIds), 'matches' => []];
foreach ($sample as $m) {
    $row = [
        'label' => "{$m->homeTeam->name} - {$m->awayTeam->name}", 'competition' => $m->competition->slug, 'status' => $m->status,
        'pilot_team_involved' => in_array($m->home_team_id, $pilot) || in_array($m->away_team_id, $pilot),
    ];
    try {
        $flat = \App\Services\Analytics\PreMatchFeatureAggregator::flatten(\App\Services\Analytics\PreMatchFeatureAggregator::aggregate(
            $m, null, \App\Services\Analytics\PreMatchFeatureAggregator::RECENT_WINDOW_TEAM_HISTORY, \App\Services\Analytics\PreMatchFeatureAggregator::ELO_MODE_EXTENDED));
        unset($flat['metadata_generated_at']);
        ksort($flat);
        $row['features'] = $pack($round($flat));
    } catch (Throwable $e) {
        $row['features'] = $pack(['error' => get_class($e)]);
    }
    $row['goal'] = $pack($round($m->status === 'scheduled' ? ($goalSvc->predict($m, true) ?? ['available' => false]) : ['not_applicable' => 'not scheduled']));
    $row['corner'] = $pack($round((new CornerModelService())->predictForMatch($m)));
    $row['sot'] = $pack($round((new SotModelService())->predictForMatch($m)));
    $row['fouls'] = $pack($round((new FoulsModelService())->predictForMatch($m)));
    $row['yellows'] = $pack($round((new YellowsModelService())->predictForMatch($m)));
    $out['matches'][$m->id] = $row;
}

$path = base_path(getenv('BASELINE_OUT') ?: 'storage/app/imports/uefa_census/baseline.json');
file_put_contents($path, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
$summary = [];
foreach ($out['matches'] as $r) {
    $k = $r['status'] . ($r['pilot_team_involved'] ? '/pilot' : '/other');
    $summary[$k] = ($summary[$k] ?? 0) + 1;
}
echo 'baseline written: ' . count($out['matches']) . ' matches ' . json_encode($summary) . "\n";
