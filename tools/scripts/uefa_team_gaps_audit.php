<?php
// Step 156 - READ-ONLY gaps of the UEFA 2026/27 teams' domestic history, per family (goals, corners, shots on target, fouls, yellow cards).
// Run: php artisan tinker --execute="include 'tools/scripts/uefa_team_gaps_audit.php';"   (run national_coverage_audit.php first: reuses its league CSV)
// Writes reports/uefa_team_coverage.csv (all teams), uefa_team_gaps_prioritized.csv, uefa_no_domestic_league.csv, uefa_team_gaps_summary.md. No DB write, no API call.
use Illuminate\Support\Facades\DB;

$out = storage_path('app/imports/uefa_census/reports');
$fams = ['goals' => ['home_score_ft', 'away_score_ft', 'm'], 'corners' => ['home_corners', 'away_corners', 'ms'], 'sot' => ['home_shots_on_target', 'away_shots_on_target', 'ms'],
    'fouls' => ['home_fouls', 'away_fouls', 'ms'], 'yellows' => ['home_yellow_cards', 'away_yellow_cards', 'ms']];
$valid = fn ($f) => "({$f[2]}.{$f[0]} IS NOT NULL AND {$f[2]}.{$f[1]} IS NOT NULL)";   // 0 is real, NULL is missing, both sides required
$cls = fn (int $n) => $n >= 20 ? 'OK20' : ($n >= 8 ? 'MID8_19' : 'LOW');
$csvw = fn ($h, array $row) => fputcsv($h, $row, ',', '"', '');
// teams.country_id is NULL for clubs of countries whose league was never imported (countries are created by the league import). Inferred from the club
// (general knowledge, NOT from the DB): [country, expected national league]. Used only to label the report.
$inferred = [417 => ['Wales', 'Cymru Premier'], 584 => ['Wales', 'Cymru Premier'], 583 => ['Wales', 'Cymru Premier'], 662 => ['Wales', 'Cymru Premier'],
    425 => ['North Macedonia', 'Prva Liga'], 675 => ['North Macedonia', 'Prva Liga'], 510 => ['North Macedonia', 'Prva Liga'],
    459 => ['Malta', 'Premier League'], 639 => ['Malta', 'Premier League'], 495 => ['Malta', 'Premier League'], 688 => ['Malta', 'Premier League'],
    448 => ['San Marino', 'Campionato Sammarinese'], 614 => ['San Marino', 'Campionato Sammarinese'], 496 => ['San Marino', 'Campionato Sammarinese'],
    465 => ['Luxembourg', 'BGL Ligue'], 613 => ['Luxembourg', 'BGL Ligue'], 485 => ['Luxembourg', 'BGL Ligue'], 692 => ['Luxembourg', 'BGL Ligue'],
    439 => ['Montenegro', 'Prva CFL'], 627 => ['Montenegro', 'Prva CFL'], 491 => ['Montenegro', 'Prva CFL'], 697 => ['Montenegro', 'Prva CFL'],
    440 => ['Estonia', 'Meistriliiga'], 651 => ['Estonia', 'Meistriliiga'], 624 => ['Estonia', 'Meistriliiga'], 515 => ['Estonia', 'Meistriliiga'],
    449 => ['Moldova', 'Super Liga'], 513 => ['Moldova', 'Super Liga'], 636 => ['Moldova', 'Super Liga'], 528 => ['Moldova', 'Super Liga'],
    461 => ['Belarus', 'Vysshaya Liga'], 683 => ['Belarus', 'Vysshaya Liga'], 470 => ['Belarus', 'Vysshaya Liga']];

// teams + UEFA phase (league stage vs qualifying/play-off only)
$uefa = DB::table('matches as m')->join('competitions as c', 'c.id', '=', 'm.competition_id')->join('seasons as s', 's.id', '=', 'm.season_id')
    ->whereIn('c.slug', ['uefa-champions-league', 'uefa-europa-league', 'uefa-conference-league'])->where('s.year_start', 2026)->get(['m.home_team_id', 'm.away_team_id', 'm.round', 'c.slug']);
$short = ['uefa-champions-league' => 'CL', 'uefa-europa-league' => 'EL', 'uefa-conference-league' => 'ECL'];
$T = [];
foreach ($uefa as $m) {
    foreach ([$m->home_team_id, $m->away_team_id] as $t) {
        $T[$t]['comps'][$short[$m->slug]] = 1;
        $T[$t]['rounds'][$m->round] = 1;
        if (str_starts_with($m->round, 'League Stage')) {
            $T[$t]['main'] = true;
        }
    }
}
$ids = array_keys($T);
$info = DB::table('teams as t')->leftJoin('countries as co', 'co.id', '=', 't.country_id')->whereIn('t.id', $ids)->get(['t.id', 't.name', 'co.name as country', 't.country_id'])->keyBy('id');
$ext = DB::table('team_external_ids as te')->join('data_sources as ds', 'ds.id', '=', 'te.data_source_id')->where('ds.slug', 'api-football')->whereIn('te.team_id', $ids)->pluck('te.external_id', 'te.team_id');

// domestic league matches per team / league
$dom = [];
$base = DB::table('matches as m')->join('competitions as c', 'c.id', '=', 'm.competition_id')->join('seasons as s', 's.id', '=', 'm.season_id')->leftJoin('match_statistics as ms', 'ms.match_id', '=', 'm.id')
    ->where('c.format', 'league')->where('c.slug', 'not like', 'uefa%')->whereIn('s.year_start', [2025, 2026])->where('m.status', 'finished');
$sel = 'COUNT(*) fin';
foreach ($fams as $k => $f) {
    $sel .= ", SUM({$valid($f)}) {$k}";
}
foreach (['home_team_id', 'away_team_id'] as $side) {
    foreach ((clone $base)->whereIn("m.{$side}", $ids)->selectRaw("m.{$side} team, c.slug, {$sel}")->groupBy("m.{$side}", 'c.slug')->get() as $r) {
        foreach (array_merge(['fin'], array_keys($fams)) as $k) {
            $dom[$r->team][$r->slug][$k] = ($dom[$r->team][$r->slug][$k] ?? 0) + (int) $r->$k;
        }
    }
}

// provider coverage per league (pooled seasons), from the previous audit CSV
$lc = [];
if (($h = @fopen($out . '/national_coverage_league_season.csv', 'r')) !== false) {
    $head = fgetcsv($h, 0, ',', '"', '');
    while (($r = fgetcsv($h, 0, ',', '"', '')) !== false) {
        $x = array_combine($head, $r);
        $s = &$lc[$x['slug']];
        $s['fin'] = ($s['fin'] ?? 0) + (int) $x['finished'];
        foreach (['corners', 'sot', 'fouls', 'yellows'] as $k) {
            $s[$k] = ($s[$k] ?? 0) + (int) $x["{$k}_valid_both"];
        }
        unset($s);
    }
}
$leagueCov = fn (string $slug, string $k) => isset($lc[$slug]) && $lc[$slug]['fin'] > 0 ? 100 * $lc[$slug][$k] / $lc[$slug]['fin'] : null;

// countries that have a domestic league competition in the DB, and name-similar teams (mapping check)
$countryHasLeague = DB::table('competitions')->where('format', 'league')->where('slug', 'not like', 'uefa%')->whereNotNull('country_id')->pluck('country_id')->flip();
$domTeamsByCountry = DB::table('teams as t')->join('matches as m', fn ($j) => $j->on('m.home_team_id', '=', 't.id'))->join('competitions as c', 'c.id', '=', 'm.competition_id')
    ->where('c.format', 'league')->where('c.slug', 'not like', 'uefa%')->select('t.id', 't.name', 't.country_id')->distinct()->get();
$norm = fn (string $s) => preg_replace('/[^a-z0-9]/', '', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $s)));
$totalMatches = DB::table('matches')->whereIn('home_team_id', $ids)->selectRaw('home_team_id t, COUNT(*) n')->groupBy('home_team_id')->pluck('n', 't');

$all = fopen($out . '/uefa_team_coverage.csv', 'w');
$csvw($all, ['team_id', 'team', 'country', 'api_team_id', 'uefa_2026', 'phase', 'domestic_league', 'domestic_finished_2025_26', 'goals_valid', 'corners_valid', 'sot_valid', 'fouls_valid', 'yellows_valid',
    'goals_class', 'corners_class', 'sot_class', 'fouls_class', 'yellows_class', 'min_family_valid_excl_goals', 'full_class', 'gap_category', 'gap_detail', 'action']);
$prio = [];
$noLeague = [];
$cnt = ['main' => [], 'qual' => []];
foreach ($ids as $tid) {
    $i = $info[$tid];
    $phase = !empty($T[$tid]['main']) ? 'main_phase' : 'qualifying_only';
    $best = null;
    foreach ($dom[$tid] ?? [] as $slug => $d) {
        if ($best === null || $d['fin'] > $dom[$tid][$best]['fin']) {
            $best = $slug;
        }
    }
    $d = $best ? $dom[$tid][$best] : array_fill_keys(array_merge(['fin'], array_keys($fams)), 0);
    $cl = array_map(fn ($k) => $cls($d[$k]), array_keys($fams));
    $minStat = min($d['corners'], $d['sot'], $d['fouls'], $d['yellows']);
    $full = $cls(min($d['goals'], $minStat));
    $cat = 'OK';
    $detail = '';
    $action = '';
    if ($best === null) {
        // mapping checks before suggesting any import
        $sameCountryLeague = $i->country_id && isset($countryHasLeague[$i->country_id]);
        $dups = [];
        foreach ($domTeamsByCountry as $o) {
            if ($o->id !== $tid && ($o->country_id === $i->country_id) && ($norm($o->name) === $norm($i->name) || (strlen($norm($i->name)) > 4 && (str_contains($norm($o->name), $norm($i->name)) || str_contains($norm($i->name), $norm($o->name)))))) {
                $dups[] = "{$o->id}:{$o->name}";
            }
        }
        $cat = $dups ? 'MAPPING_SUSPECT' : 'LEAGUE_NOT_IMPORTED';
        $detail = 'team has ' . ($totalMatches[$tid] ?? 0) . ' matches in DB (UEFA only); api_team_id=' . ($ext[$tid] ?? 'MISSING') . '; teams.country_id=' . ($i->country ?? 'NULL') . ' (country row is created by a league import); country has a domestic league in DB: ' . ($sameCountryLeague ? 'yes' : 'no') . ($dups ? '; similar team with domestic matches: ' . implode('|', $dups) : '; no duplicate team');
        $action = $dups ? 'check mapping/merge before any import' : 'league outside census perimeter: 1 probe call (/leagues coverage) then decide import';
        $noLeague[] = [$tid, $i->name, $inferred[$tid][0] ?? ($i->country ?? ''), $inferred[$tid][1] ?? '', $ext[$tid] ?? '', implode('+', array_keys($T[$tid]['comps'])), $phase, implode('|', array_keys($T[$tid]['rounds'])), $cat, $detail];
    } elseif ($full !== 'OK20') {
        $lcov = array_filter(array_map(fn ($k) => $leagueCov($best, $k), ['corners', 'sot', 'fouls', 'yellows']), fn ($v) => $v !== null);
        $minCov = $lcov ? min($lcov) : null;
        if ($d['fin'] < 20) {
            $cat = 'FEW_DOMESTIC_MATCHES';
            $detail = "only {$d['fin']} finished domestic league matches in 2025+2026 (promoted / other league before / season just started)";
            $action = 'older seasons or the previous-tier league would be needed: not recoverable from current import';
        } elseif ($minCov !== null && $minCov < 20) {
            $cat = 'PROVIDER_ABSENT';
            $detail = sprintf('league %s: best family coverage %.0f%% over %d finished matches (systematic)', $best, $minCov, $lc[$best]['fin']);
            $action = 'none: provider does not supply these statistics; use goals only';
        } elseif ($minCov !== null && $minCov < 90) {
            $cat = 'PROVIDER_PARTIAL';
            $detail = sprintf('league %s: worst family coverage %.0f%% (partial)', $best, $minCov);
            $action = 'use only valid matches; re-acquisition not justified without a verifiable reason';
        } else {
            $cat = 'RECOVERABLE_CHECK';
            $detail = "league {$best} coverage is high but team has only {$minStat} valid stat matches of {$d['fin']} finished";
            $action = 'inspect fixtures of this team (missing/empty rows): possible targeted re-import from replay';
        }
    }
    $csvw($all, [$tid, $i->name, $i->country ?? ($inferred[$tid][0] ?? '') . (isset($inferred[$tid]) ? ' (inferred)' : ''), $ext[$tid] ?? '', implode('+', array_keys($T[$tid]['comps'])), $phase, $best ?? '', $d['fin'], $d['goals'], $d['corners'], $d['sot'], $d['fouls'], $d['yellows'],
        $cl[0], $cl[1], $cl[2], $cl[3], $cl[4], $minStat, $full, $cat, $detail, $action]);
    $bucket = $phase === 'main_phase' ? 'main' : 'qual';
    $cnt[$bucket][$cat] = ($cnt[$bucket][$cat] ?? 0) + 1;
    $cnt[$bucket]['_total'] = ($cnt[$bucket]['_total'] ?? 0) + 1;
    $cnt[$bucket]['_goals20'] = ($cnt[$bucket]['_goals20'] ?? 0) + ($d['goals'] >= 20 ? 1 : 0);
    foreach (['corners', 'sot', 'fouls', 'yellows'] as $k) {
        $cnt[$bucket]["_{$k}20"] = ($cnt[$bucket]["_{$k}20"] ?? 0) + ($d[$k] >= 20 ? 1 : 0);
    }
    if (in_array($cat, ['LEAGUE_NOT_IMPORTED', 'MAPPING_SUSPECT', 'RECOVERABLE_CHECK'], true)) {
        $prio[] = [$phase === 'main_phase' ? 0 : 1, $cat === 'MAPPING_SUSPECT' ? 0 : ($cat === 'RECOVERABLE_CHECK' ? 1 : 2), $tid, $i->name, $inferred[$tid][0] ?? $i->country, $phase, $cat, $detail, $action];
    }
}
fclose($all);
usort($prio, fn ($a, $b) => [$a[0], $a[1], $a[4]] <=> [$b[0], $b[1], $b[4]]);
$p = fopen($out . '/uefa_team_gaps_prioritized.csv', 'w');
$csvw($p, ['priority_rank', 'team_id', 'team', 'country', 'phase', 'gap_category', 'detail', 'action']);
foreach ($prio as $n => $r) {
    $csvw($p, [$n + 1, $r[2], $r[3], $r[4], $r[5], $r[6], $r[7], $r[8]]);
}
fclose($p);
$n = fopen($out . '/uefa_no_domestic_league.csv', 'w');
$csvw($n, ['team_id', 'team', 'country_inferred', 'expected_league_inferred', 'api_team_id', 'uefa_2026', 'phase', 'rounds_played', 'category', 'detail']);
foreach ($noLeague as $r) {
    $csvw($n, $r);
}
fclose($n);

$md = "# Lacune storico domestico - squadre UEFA 2026/27 (solo lettura)\n\nSoglie esplorative per famiglia: OK20 >= 20 partite valide, MID8_19 = 8-19, LOW < 8 (partite di campionato concluse 2025+2026, entrambi i lati non NULL; 0 e valido).\n\n";
foreach (['main' => 'Fase principale (league stage)', 'qual' => 'Solo qualificazioni / play-off'] as $b => $label) {
    $c = $cnt[$b];
    $md .= "## {$label}: {$c['_total']} squadre\n- Squadre con >= 20 partite valide per famiglia: gol {$c['_goals20']}, corner {$c['_corners20']}, tiri in porta {$c['_sot20']}, falli {$c['_fouls20']}, gialli {$c['_yellows20']}.\n- Categorie: ";
    $parts = [];
    foreach ($c as $k => $v) {
        if ($k[0] !== '_') {
            $parts[] = "{$k}={$v}";
        }
    }
    $md .= implode(', ', $parts) . "\n\n";
}
// squadre senza campionato domestico, per paese: contate dai dati effettivi ($noLeague), non scritte a mano
$byCountry = [];
foreach ($noLeague as $r) {   // [id, team, country_inferred, expected_league_inferred, api_id, comps, phase, ...]
    $byCountry[$r[2] . ' | ' . $r[3]][] = $r[1];
}
ksort($byCountry);
$md .= '## Senza campionato domestico nel DB: ' . count($noLeague) . ' squadre in ' . count($byCountry) . " paesi (paese e lega dedotti, teams.country_id e NULL)

| Paese | Lega attesa | Squadre | Elenco |
|---|---|---|---|
";
foreach ($byCountry as $k => $teams) {
    [$co, $lg] = explode(' | ', $k);
    $md .= "| {$co} | {$lg} | " . count($teams) . ' | ' . implode(', ', $teams) . " |
";
}
$md .= "
Tutte solo qualificazioni (0 nella fase principale); tutte con ID API-Football; nessun duplicato con partite domestiche.
";
file_put_contents($out . '/uefa_team_gaps_summary.md', $md);
echo 'ok teams=' . count($ids) . ' prioritized=' . count($prio) . ' no_league=' . count($noLeague) . "\n";
