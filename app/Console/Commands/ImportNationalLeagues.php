<?php

namespace App\Console\Commands;

use App\Models\CompetitionExternalId;
use App\Models\DataSource;
use App\Models\FootballMatch;
use App\Models\MatchExternalId;
use App\Services\DataSources\ApiFootball\ApiFootballClient;
use App\Services\DataSources\ApiFootball\ApiFootballFixtureSyncService;
use App\Services\DataSources\ApiFootball\ApiFootballLeagueImporter;
use App\Services\DataSources\ApiFootball\ApiFootballMatchEventSyncService;
use App\Services\DataSources\ApiFootball\ApiFootballMatchLineupSyncService;
use App\Services\DataSources\ApiFootball\ApiFootballMatchPlayerStatisticsSyncService;
use App\Services\DataSources\ApiFootball\ApiFootballMatchStatisticsSyncService;
use App\Services\DataSources\ApiFootball\ApiFootballTeamSyncService;
use App\Services\DataSources\ApiFootball\National\NationalBatchValidator;
use App\Services\DataSources\ApiFootball\National\ReplayApiFootballClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Step 149 - imports ONE national league-season from the replay files written by tools/scripts/national_batch_acquire.py, by
 * running the EXISTING importers (league, teams, fixtures, statistics, events, lineups, player statistics) against an offline
 * client. No HTTP request is ever made and there is no second import logic.
 *
 *  - DRY RUN by default: everything runs inside a transaction that is rolled back; the report shows what WOULD be written.
 *  - --execute is required to commit AND config api-football.national_import.allow_execute must be true (two keys).
 *  - The league must be listed in api-football.results_only_competitions: its matches get MatchDataScope UNKNOWN, i.e. they stay
 *    out of Team History, the Elo replays and the Candidate47 schedule history. Not core, not additional.
 *  - Idempotent: the importers match on external ids; statistics / events / player statistics keep their own "already complete"
 *    sentinels, so a second run (or an incomplete batch) never overwrites existing data. Statistics are only written for items that
 *    pass NationalBatchValidator (both teams, matching ids, integer-or-null counters); nulls stay null, absent stays absent.
 */
class ImportNationalLeagues extends Command
{
    protected $signature = 'robetting:import-national-leagues
                            {--league= : API-Football league id (must be in api-football.results_only_competitions)}
                            {--season= : API season year (2025 = 2025/26 or calendar 2025)}
                            {--source-dir= : replay directory (default api-football.national_import.replay_dir)}
                            {--steps=structure,stats : structure,stats,events,lineups,players}
                            {--limit-matches=0 : max matches processed by the detail steps (0 = all) - for small lots}
                            {--execute : really write (dry run otherwise); also needs national_import.allow_execute}';

    protected $description = 'Import one national league-season from acquired replay files (dry run by default, results-only scope)';

    private const COUNTED_TABLES = ['competitions', 'seasons', 'teams', 'team_external_ids', 'matches', 'match_external_ids',
        'match_statistics', 'match_events', 'match_lineups', 'match_player_statistics'];

    public function handle(): int
    {
        // A full league-season of batch items (events + lineups + players) decodes to ~0.4-0.5 MB per fixture: 380 fixtures exceed the
        // default 128 MB CLI limit (found in the Step 150 pilot). One league-season is processed per run, so this stays bounded.
        ini_set('memory_limit', '1024M');

        $leagueId = (int) $this->option('league');
        $season   = (int) $this->option('season');
        $execute  = (bool) $this->option('execute');
        $steps    = array_filter(array_map('trim', explode(',', (string) $this->option('steps'))));

        if ($leagueId === 0 || $season === 0) {
            $this->error('Both --league and --season are required.');

            return self::FAILURE;
        }
        $unknown = array_diff($steps, ['structure', 'stats', 'events', 'lineups', 'players']);
        if ($unknown !== [] || !in_array('structure', $steps, true)) {
            $this->error('--steps must contain "structure" and only: structure,stats,events,lineups,players');

            return self::FAILURE;
        }
        $inList = fn (string $key): bool => array_key_exists($leagueId, (array) config('api-football.' . $key, []));
        if (!$inList('results_only_competitions') || $inList('core_leagues') || $inList('additional_competitions')) {
            $this->error("League {$leagueId} must be configured ONLY in api-football.results_only_competitions - refusing.");

            return self::FAILURE;
        }
        if ($execute && !config('api-football.national_import.allow_execute')) {
            $this->error('--execute refused: api-football.national_import.allow_execute is false (set API_FOOTBALL_NATIONAL_IMPORT_ALLOW_EXECUTE=true deliberately).');

            return self::FAILURE;
        }

        $dir = rtrim((string) ($this->option('source-dir') ?: config('api-football.national_import.replay_dir')), '/\\') . "/{$leagueId}_{$season}";
        foreach (['leagues.json', 'teams.json', 'fixtures.json'] as $f) {
            if (!is_file("{$dir}/{$f}")) {
                $this->error("Missing replay file {$dir}/{$f} - run national_batch_acquire.py first.");

                return self::FAILURE;
            }
        }
        $leagues  = $this->readJson("{$dir}/leagues.json");
        $teams    = $this->readJson("{$dir}/teams.json");
        $fixtures = $this->readJson("{$dir}/fixtures.json");

        $batchBodies = [];
        foreach (glob("{$dir}/batches/batch_*.json") ?: [] as $file) {
            $batchBodies[] = $this->readJson($file)['body'] ?? [];
        }
        $validation = NationalBatchValidator::validate($fixtures, $batchBodies);
        unset($batchBodies);

        // Only validated items are ever served to the importers.
        $client = new ReplayApiFootballClient($leagues, $teams, $fixtures, $validation['accepted']);
        $this->laravel->instance(ApiFootballClient::class, $client);

        $report = [
            'league' => $leagueId, 'season' => $season, 'mode' => $execute ? 'EXECUTE' : 'DRY-RUN (rolled back)', 'steps' => array_values($steps),
            'derived_replay_files' => (bool) ($leagues['derived'] ?? false) || (bool) ($teams['derived'] ?? false),
            'validation' => ['accepted' => count($validation['accepted']), 'stats_ok' => count(array_filter($validation['stats_ok'])),
                'stats' => $validation['stats_summary'],
                'finished_without_detail' => $validation['finished_without_detail'], 'issues' => $validation['issues'], 'samples' => $validation['samples']],
        ];
        $tables = array_values(array_filter(self::COUNTED_TABLES, fn ($t) => Schema::hasTable($t)));
        $before = $this->counts($tables);

        DB::beginTransaction();
        try {
            $report['structure'] = $this->importStructure($leagueId, $season);
            if ($report['structure']['ok'] && count($steps) > 1) {
                $report['details'] = $this->importDetails($leagueId, $validation, $steps, (int) $this->option('limit-matches'));
            }
            $after = $this->counts($tables);
            $execute ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('Aborted, transaction rolled back: ' . $e->getMessage());

            return self::FAILURE;
        }

        $report['rows_added'] = array_filter(array_map(fn ($t) => $after[$t] - $before[$t], array_combine($tables, $tables)));
        $report['api_requests'] = 0;
        $this->writeReport($report, $execute);
        $this->summary($report);

        return self::SUCCESS;
    }

    /** @return array<string,mixed> */
    private function importStructure(int $leagueId, int $season): array
    {
        $leagueReport = app(ApiFootballLeagueImporter::class)->importLeague($leagueId, $season);
        if (($leagueReport['status'] ?? '') !== 'ok') {
            return ['ok' => false, 'message' => $leagueReport['message'] ?? 'league import failed'];
        }

        $ds  = DataSource::where('slug', 'api-football')->firstOrFail();
        $cei = CompetitionExternalId::where('data_source_id', $ds->id)->where('external_id', (string) $leagueId)->first();
        if (!$cei) {
            return ['ok' => false, 'message' => 'competition_external_id missing after league import'];
        }

        $teamReport    = app(ApiFootballTeamSyncService::class)->syncCompetition($cei, $season);
        $fixtureReport = app(ApiFootballFixtureSyncService::class)->syncCompetition($cei, $season, ApiFootballFixtureSyncService::MODE_FULL);

        return [
            'ok' => true, 'slug' => $leagueReport['slug'] ?? null,
            'teams' => array_intersect_key($teamReport, array_flip(['created', 'updated', 'unchanged'])),
            'fixtures' => array_intersect_key($fixtureReport, array_flip(['created', 'updated', 'unchanged', 'skipped'])),
            'warnings' => array_slice(array_merge($teamReport['warnings'] ?? [], $fixtureReport['warnings'] ?? []), 0, 10),
        ];
    }

    /**
     * @param  array{accepted: array<int,array>, stats_ok: array<int,bool>}  $validation
     * @param  list<string>  $steps
     * @return array<string,array<string,int>>
     */
    private function importDetails(int $leagueId, array $validation, array $steps, int $limit): array
    {
        $ds    = DataSource::where('slug', 'api-football')->firstOrFail();
        $extIds = array_map('strval', array_keys($validation['accepted']));
        $map   = MatchExternalId::where('data_source_id', $ds->id)->whereIn('external_id', $extIds)->pluck('match_id', 'external_id');
        $matches = FootballMatch::whereIn('id', $map->values())->where('status', 'finished')->orderBy('kickoff_at')->get()->keyBy('id');

        $stats = in_array('stats', $steps, true) ? app(ApiFootballMatchStatisticsSyncService::class) : null;
        $events = in_array('events', $steps, true) ? app(ApiFootballMatchEventSyncService::class) : null;
        $lineups = in_array('lineups', $steps, true) ? app(ApiFootballMatchLineupSyncService::class) : null;
        $players = in_array('players', $steps, true) ? app(ApiFootballMatchPlayerStatisticsSyncService::class) : null;

        $out = ['matches_processed' => 0];
        $tally = function (string $step, array $r) use (&$out): void {
            $k = $step . ':' . ($r['outcome'] ?? 'n/a');
            $out[$k] = ($out[$k] ?? 0) + 1;
        };

        foreach ($map as $extId => $matchId) {
            $match = $matches->get($matchId);
            if (!$match) {
                continue;
            }
            if ($limit > 0 && $out['matches_processed'] >= $limit) {
                break;
            }
            $out['matches_processed']++;
            $item = $validation['accepted'][(int) $extId];

            if ($stats) {
                // Absent / empty / invalid statistics are NOT sent to the importer: no empty sentinel row, no zeros. Partial ones are (real values only).
                $validation['stats_ok'][(int) $extId] ? $tally('stats', $stats->syncSingle($match, (string) $extId)) : $tally('stats', ['outcome' => 'not_written_incomplete']);
            }
            foreach ([[$events, 'events', 'events'], [$lineups, 'lineups', 'lineups'], [$players, 'players', 'players']] as [$svc, $step, $key]) {
                if (!$svc) {
                    continue;
                }
                empty($item[$key]) ? $tally($step, ['outcome' => 'not_available']) : $tally($step, $svc->syncSingle($match, (string) $extId));
            }
        }

        return $out;
    }

    /** @param list<string> $tables @return array<string,int> */
    private function counts(array $tables): array
    {
        $c = [];
        foreach ($tables as $t) {
            $c[$t] = DB::table($t)->count();
        }

        return $c;
    }

    /** @return array<string,mixed> */
    private function readJson(string $file): array
    {
        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data) ? $data : [];
    }

    private function writeReport(array $report, bool $execute): void
    {
        $dir = storage_path('app/imports/uefa_census/import_reports');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $name = sprintf('%s_%d_%d_%s_%s.json', $execute ? 'exec' : 'dry', $report['league'], $report['season'], now()->format('Ymd_His'), substr(md5(json_encode($report)), 0, 6));
        file_put_contents("{$dir}/{$name}", json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    private function summary(array $r): void
    {
        $this->info("{$r['mode']}  league={$r['league']} season={$r['season']}  steps=" . implode(',', $r['steps']) . '  API requests=0');
        if ($r['derived_replay_files']) {
            $this->warn('replay leagues/teams files are DERIVED (offline rehearsal) - do not use them for the real import');
        }
        $this->line('validation: ' . json_encode($r['validation']['issues']) . " accepted={$r['validation']['accepted']} stats_ok={$r['validation']['stats_ok']} (complete={$r['validation']['stats']['complete']} partial={$r['validation']['stats']['partial']}) stats_empty={$r['validation']['stats']['empty']} stats_absent={$r['validation']['stats']['absent']} finished_without_detail={$r['validation']['finished_without_detail']}");
        $this->line('structure: ' . json_encode($r['structure']));
        if (isset($r['details'])) {
            $this->line('details: ' . json_encode($r['details']));
        }
        $this->line('rows added in this run: ' . json_encode($r['rows_added']));
    }
}
