<?php
// Step 155 - READ-ONLY coverage audit of the national-league data. Run: php artisan tinker --execute="include 'tools/scripts/national_coverage_audit.php';"
// Writes storage/app/imports/uefa_census/reports/national_coverage_{league_season,teams}.csv and national_coverage_summary.md. No DB write, no API call.
use Illuminate\Support\Facades\DB;

$out = storage_path('app/imports/uefa_census/reports');
@mkdir($out, 0775, true);
$slugs = array_values((array) config('api-football.results_only_competitions'));
$idByLeague = array_flip(array_map('strval', array_keys((array) config('api-football.results_only_competitions'))));
$slugToLeague = array_flip((array) config("api-football.results_only_competitions"));

// "valid for both teams" = both sides NOT NULL (0 is a real value). Exactly the columns of match_statistics.
$fam = ['corners' => ['home_corners', 'away_corners'], 'sot' => ['home_shots_on_target', 'away_shots_on_target'], 'fouls' => ['home_fouls', 'away_fouls'], 'yellows' => ['home_yellow_cards', 'away_yellow_cards']];
$validExpr = fn (array $c) => "(ms.{$c[0]} IS NOT NULL AND ms.{$c[1]} IS NOT NULL)";
$allFour = '(' . implode(' AND ', array_map($validExpr, array_values($fam))) . ')';
$anyFour = '(' . implode(' OR ', array_map($validExpr, array_values($fam))) . ')';
$anyValue = '(' . implode(' OR ', array_map(fn ($c) => "ms.{$c} IS NOT NULL", ['home_corners', 'away_corners', 'home_shots_on_target', 'away_shots_on_target', 'home_fouls', 'away_fouls', 'home_yellow_cards', 'away_yellow_cards', 'home_shots', 'away_shots', 'home_possession', 'away_possession', 'home_passes_total', 'away_passes_total'])) . ')';
$hasScore = '(m.home_score_ft IS NOT NULL AND m.away_score_ft IS NOT NULL)';

$sel = ["COUNT(*) matches", "SUM(m.status='finished') finished", "SUM(m.status NOT IN ('finished','scheduled')) other_status",
    "SUM(m.status='finished' AND {$hasScore}) finished_with_score", "SUM(m.status='finished' AND NOT {$hasScore}) finished_no_score",
    "SUM(m.status<>'finished' AND {$hasScore}) notfinished_with_score",
    "SUM(m.status='finished' AND ms.match_id IS NOT NULL) fin_with_row", "SUM(m.status<>'finished' AND ms.match_id IS NOT NULL) notfin_with_row",
    "SUM(m.status='finished' AND ms.match_id IS NOT NULL AND NOT {$anyValue}) fin_row_all_null",
    "SUM(m.status='finished' AND {$allFour}) full4", "SUM(m.status='finished' AND {$anyFour} AND NOT {$allFour}) partial", "SUM(m.status='finished' AND NOT COALESCE({$anyFour},0)) none4"];
foreach ($fam as $k => $c) {
    $sel[] = "SUM(m.status='finished' AND {$validExpr($c)}) v_{$k}";
    $sel[] = "SUM(m.status='finished' AND ms.match_id IS NOT NULL AND (ms.{$c[0]} IS NULL XOR ms.{$c[1]} IS NULL)) onesided_{$k}";
    $sel[] = "SUM(m.status='finished' AND ms.{$c[0]}=0 AND ms.{$c[1]}=0) bothzero_{$k}";
}
$rows = DB::table('matches as m')->join('competitions as c', 'c.id', '=', 'm.competition_id')->join('seasons as s', 's.id', '=', 'm.season_id')
    ->leftJoin('match_statistics as ms', 'ms.match_id', '=', 'm.id')->whereIn('c.slug', $slugs)
    ->groupBy('c.slug', 's.year_start')->orderBy('c.slug')->orderBy('s.year_start')
    ->selectRaw('c.slug, s.year_start season, ' . implode(', ', $sel))->get();

$pct = fn ($a, $b) => $b > 0 ? round(100 * $a / $b, 1) : null;
$csv = fopen($out . '/national_coverage_league_season.csv', 'w');
$head = ['league_id', 'slug', 'season', 'matches', 'finished', 'other_status', 'finished_with_score', 'finished_no_score', 'notfinished_with_score', 'finished_with_stats_row', 'notfinished_with_stats_row', 'finished_row_all_null',
    'full4_both_teams', 'full4_pct', 'partial', 'partial_pct', 'no_stats', 'no_stats_pct'];
foreach (array_keys($fam) as $k) {
    array_push($head, "{$k}_valid_both", "{$k}_pct", "{$k}_one_side_null", "{$k}_both_zero");
}
fputcsv($csv, $head, ',', '"', '');
$lg = [];   // slug => pooled
foreach ($rows as $r) {
    $line = [$slugToLeague[$r->slug] ?? '', $r->slug, $r->season, $r->matches, $r->finished, $r->other_status, $r->finished_with_score, $r->finished_no_score, $r->notfinished_with_score, $r->fin_with_row, $r->notfin_with_row, $r->fin_row_all_null,
        $r->full4, $pct($r->full4, $r->finished), $r->partial, $pct($r->partial, $r->finished), $r->none4, $pct($r->none4, $r->finished)];
    foreach (array_keys($fam) as $k) {
        array_push($line, $r->{"v_$k"}, $pct($r->{"v_$k"}, $r->finished), $r->{"onesided_$k"}, $r->{"bothzero_$k"});
    }
    fputcsv($csv, $line, ',', '"', '');
    $p = &$lg[$r->slug];
    foreach (['matches', 'finished', 'full4', 'partial', 'none4', 'finished_no_score', 'notfinished_with_score', 'notfin_with_row', 'fin_row_all_null', 'v_corners', 'v_sot', 'v_fouls', 'v_yellows'] as $f) {
        $p[$f] = ($p[$f] ?? 0) + $r->$f;
    }
    $p['seasons'][] = $r->season . ':' . $r->finished;
    unset($p);
}
fclose($csv);

// league ranking
$rank = [];
foreach ($slugs as $slug) {
    $p = $lg[$slug] ?? null;
    $fin = $p['finished'] ?? 0;
    $full = $pct($p['full4'] ?? 0, $fin);
    $class = $p === null ? 'NO_DATA' : ($fin === 0 ? 'NO_FINISHED' : ($full >= 90 ? 'COMPLETE' : ($full >= 20 ? 'PARTIAL' : 'MISSING')));
    $rank[] = ['slug' => $slug, 'league' => $slugToLeague[$slug], 'fin' => $fin, 'full' => $full, 'class' => $class, 'p' => $p,
        'c' => $pct($p['v_corners'] ?? 0, $fin), 's' => $pct($p['v_sot'] ?? 0, $fin), 'f' => $pct($p['v_fouls'] ?? 0, $fin), 'y' => $pct($p['v_yellows'] ?? 0, $fin)];
}
usort($rank, fn ($a, $b) => [$b['full'] ?? -1, $b['fin']] <=> [$a['full'] ?? -1, $a['fin']]);

// UEFA participants (2026/27 seasons of CL/EL/ECL) and their domestic league history (finished league matches, seasons 2025 + 2026)
$uefaSeasonIds = DB::table('seasons as s')->join('competitions as c', 'c.id', '=', 's.competition_id')->whereIn('c.slug', ['uefa-champions-league', 'uefa-europa-league', 'uefa-conference-league'])->where('s.year_start', 2026)->pluck('s.id');
$teamIds = DB::table('matches')->whereIn('season_id', $uefaSeasonIds)->pluck('home_team_id')->merge(DB::table('matches')->whereIn('season_id', $uefaSeasonIds)->pluck('away_team_id'))->unique()->values();
$uefaOf = [];
foreach (DB::table('matches as m')->join('competitions as c', 'c.id', '=', 'm.competition_id')->whereIn('m.season_id', $uefaSeasonIds)->get(['m.home_team_id', 'm.away_team_id', 'c.slug']) as $m) {
    $short = ['uefa-champions-league' => 'CL', 'uefa-europa-league' => 'EL', 'uefa-conference-league' => 'ECL'][$m->slug];
    $uefaOf[$m->home_team_id][$short] = 1;
    $uefaOf[$m->away_team_id][$short] = 1;
}
$teamNames = DB::table('teams')->whereIn('id', $teamIds)->pluck('name', 'id');
$dom = [];   // team => [slug => [fin, full4, c,s,f,y]]
$q = DB::table('matches as m')->join('competitions as c', 'c.id', '=', 'm.competition_id')->join('seasons as s', 's.id', '=', 'm.season_id')->leftJoin('match_statistics as ms', 'ms.match_id', '=', 'm.id')
    ->where('c.format', 'league')->where('c.slug', 'not like', 'uefa%')->whereIn('s.year_start', [2025, 2026])->where('m.status', 'finished');
foreach (['home_team_id', 'away_team_id'] as $side) {
    foreach ((clone $q)->whereIn("m.{$side}", $teamIds)->selectRaw("m.{$side} team, c.slug, COUNT(*) fin, SUM({$allFour}) full4, SUM({$validExpr($fam['corners'])}) c, SUM({$validExpr($fam['sot'])}) s, SUM({$validExpr($fam['fouls'])}) f, SUM({$validExpr($fam['yellows'])}) y")->groupBy("m.{$side}", 'c.slug')->get() as $r) {
        $d = &$dom[$r->team][$r->slug];
        foreach (['fin', 'full4', 'c', 's', 'f', 'y'] as $k) {
            $d[$k] = ($d[$k] ?? 0) + (int) $r->$k;
        }
        unset($d);
    }
}
$tcsv = fopen($out . '/national_coverage_teams.csv', 'w');
fputcsv($tcsv, ['team_id', 'team', 'uefa_2026', 'domestic_league', 'domestic_finished_2025_26', 'full4_both_teams', 'corners_valid', 'sot_valid', 'fouls_valid', 'yellows_valid', 'class'], ',', '"', '');
$tc = ['USABLE' => 0, 'THIN' => 0, 'NONE' => 0];
$noDom = [];
$byLeagueTeams = [];
foreach ($teamIds as $tid) {
    $best = null;
    foreach ($dom[$tid] ?? [] as $slug => $d) {
        if ($best === null || $d['fin'] > $dom[$tid][$best]['fin']) {
            $best = $slug;
        }
    }
    $d = $best ? $dom[$tid][$best] : ['fin' => 0, 'full4' => 0, 'c' => 0, 's' => 0, 'f' => 0, 'y' => 0];
    $class = $d['full4'] >= 20 ? 'USABLE' : ($d['full4'] >= 8 ? 'THIN' : 'NONE');   // full4 = finished domestic league matches with all 4 families valid
    $tc[$class]++;
    if ($best === null) {
        $noDom[] = $teamNames[$tid] ?? $tid;
    }
    $byLeagueTeams[$best ?? '(no domestic league in DB)'][$class] = ($byLeagueTeams[$best ?? '(no domestic league in DB)'][$class] ?? 0) + 1;
    fputcsv($tcsv, [$tid, $teamNames[$tid] ?? '', implode('+', array_keys($uefaOf[$tid] ?? [])), $best ?? '', $d['fin'], $d['full4'], $d['c'], $d['s'], $d['f'], $d['y'], $class], ',', '"', '');
}
fclose($tcsv);

// Markdown
$tot = ['m' => 0, 'f' => 0, 'full' => 0, 'part' => 0, 'none' => 0, 'ns' => 0, 'nfs' => 0, 'nfr' => 0, 'an' => 0];
foreach ($rows as $r) {
    $tot['m'] += $r->matches; $tot['f'] += $r->finished; $tot['full'] += $r->full4; $tot['part'] += $r->partial; $tot['none'] += $r->none4;
    $tot['ns'] += $r->finished_no_score; $tot['nfs'] += $r->notfinished_with_score; $tot['nfr'] += $r->notfin_with_row; $tot['an'] += $r->fin_row_all_null;
}
$md = "# Copertura dati nazionali (audit di sola lettura)\n\nGenerato: " . now()->toDateTimeString() . " - DB `" . DB::getDatabaseName() . "` - script `tools/scripts/national_coverage_audit.php`.\n\n";
$md .= "## Definizioni\n- Denominatore: partite con `status='finished'` della lega-stagione. Le future non contano.\n- \"Valida per entrambe le squadre\" = casa **e** ospite NOT NULL per quella famiglia (0 e un valore reale; NULL = mancante). La sola riga in `match_statistics` non basta.\n- `full4` = tutte e 4 le famiglie (corner, tiri in porta, falli, gialli) valide; `partial` = almeno una famiglia valida ma non tutte; `no_stats` = nessuna famiglia valida (anche senza riga).\n- Classi di lega (su `full4` accorpato delle stagioni): **COMPLETE** >= 90%, **PARTIAL** 20-90%, **MISSING** < 20%.\n- Squadre UEFA: partite di campionato (format `league`, non UEFA) concluse nelle stagioni 2025+2026 con tutte e 4 le famiglie valide: **USABLE** >= 20, **THIN** 8-19, **NONE** < 8.\n\n";
$md .= sprintf("## Totali (%d leghe configurate)\n- Partite: %d, concluse: %d. Con tutte e 4 le famiglie valide: %d (%s%%); parziali: %d (%s%%); senza statistiche: %d (%s%%).\n- Incongruenze: concluse senza punteggio %d; non concluse con punteggio %d; non concluse con riga statistiche %d; righe di concluse con ogni metrica NULL %d.\n\n",
    count($slugs), $tot['m'], $tot['f'], $tot['full'], $pct($tot['full'], $tot['f']), $tot['part'], $pct($tot['part'], $tot['f']), $tot['none'], $pct($tot['none'], $tot['f']), $tot['ns'], $tot['nfs'], $tot['nfr'], $tot['an']);
$md .= "## Classifica campionati per copertura (full4 %, stagioni accorpate)\n\n| # | Lega | slug | Concluse | full4 % | corner % | SoT % | falli % | gialli % | Classe |\n|---|---|---|---|---|---|---|---|---|---|\n";
$n = 0;
$classCount = [];
foreach ($rank as $r) {
    $n++;
    $classCount[$r['class']][] = $r['slug'];
    $md .= "| {$n} | {$r['league']} | {$r['slug']} | {$r['fin']} | " . ($r['full'] ?? '-') . " | " . ($r['c'] ?? '-') . " | " . ($r['s'] ?? '-') . " | " . ($r['f'] ?? '-') . " | " . ($r['y'] ?? '-') . " | {$r['class']} |\n";
}
$md .= "\n";
foreach ($classCount as $cl => $list) {
    $md .= "- **{$cl}** (" . count($list) . "): " . implode(', ', $list) . "\n";
}
$md .= sprintf("\n## Squadre UEFA 2026/27 (%d) e storico domestico utilizzabile\n- USABLE: %d, THIN: %d, NONE: %d. Senza alcuna lega domestica nel DB: %d%s.\n\n| Lega domestica | USABLE | THIN | NONE |\n|---|---|---|---|\n",
    $teamIds->count(), $tc['USABLE'], $tc['THIN'], $tc['NONE'], count($noDom), $noDom ? ' (' . implode(', ', array_slice($noDom, 0, 15)) . (count($noDom) > 15 ? ', ...' : '') . ')' : '');
ksort($byLeagueTeams);
foreach ($byLeagueTeams as $slug => $c) {
    $md .= "| {$slug} | " . ($c['USABLE'] ?? 0) . ' | ' . ($c['THIN'] ?? 0) . ' | ' . ($c['NONE'] ?? 0) . " |\n";
}
$md .= "\nFile: `national_coverage_league_season.csv` (per lega-stagione, con scarto per famiglia, lati NULL singoli e 0-0), `national_coverage_teams.csv` (per squadra UEFA).\n";
file_put_contents($out . '/national_coverage_summary.md', $md);
echo "ok rows=" . count($rows) . " teams=" . $teamIds->count() . "\n";
