<?php

namespace Tests\Feature\ApiFootball;

use App\Models\DataSource;
use App\Models\FootballMatch;
use App\Models\MatchExternalId;
use App\Models\MatchStatistic;
use App\Services\DataSources\ApiFootball\ApiFootballException;
use App\Services\DataSources\ApiFootball\ApiFootballMatchStatisticsSyncService;
use App\Services\DataSources\ApiFootball\MatchDataScope;
use App\Services\DataSources\ApiFootball\National\NationalBatchValidator;
use App\Services\DataSources\ApiFootball\National\ReplayApiFootballClient;
use Database\Seeders\ApiFootballDataSourceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Step 149 - national-league batch import: mapping of /fixtures?ids= items onto the existing importers, dry-run safety, null / zero /
 * absent statistics, idempotency, duplicate fixtures, results-only scope. No HTTP request is ever allowed.
 */
class ImportNationalLeaguesTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ApiFootballDataSourceSeeder::class);
        Http::fake();
        config(['api-football.results_only_competitions' => [88 => 'netherlands-eredivisie']]);
        config(['api-football.core_leagues' => [135 => 'serie-a']]);
        config(['api-football.additional_competitions' => [2 => 'uefa-champions-league']]);
        config(['api-football.national_import.allow_execute' => true]);

        $this->dir = sys_get_temp_dir() . '/robetting_national_' . uniqid();
        File::ensureDirectoryExists($this->dir . '/88_2026/batches');
        $this->writeReplay();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function run88(array $extra = []): int
    {
        return $this->artisan('robetting:import-national-leagues', array_merge(
            ['--league' => 88, '--season' => 2026, '--source-dir' => $this->dir, '--steps' => 'structure,stats,events'], $extra
        ))->run();
    }

    // ------------------------------------------------------------------ safety

    public function test_dry_run_is_the_default_and_writes_nothing(): void
    {
        $this->assertSame(0, $this->run88());

        $this->assertDatabaseCount('matches', 0);
        $this->assertDatabaseCount('match_statistics', 0);
        $this->assertDatabaseCount('competitions', 0);
        Http::assertNothingSent();
    }

    public function test_execute_is_refused_without_the_second_key(): void
    {
        config(['api-football.national_import.allow_execute' => false]);

        $this->assertSame(1, $this->run88(['--execute' => true]));
        $this->assertDatabaseCount('matches', 0);
    }

    public function test_league_must_be_results_only_not_core_or_additional(): void
    {
        $this->assertSame(1, $this->artisan('robetting:import-national-leagues', ['--league' => 135, '--season' => 2026, '--source-dir' => $this->dir])->run());
        $this->assertSame(1, $this->artisan('robetting:import-national-leagues', ['--league' => 999, '--season' => 2026, '--source-dir' => $this->dir])->run());
    }

    // ------------------------------------------------------------------ mapping + null/zero/absent

    public function test_execute_maps_structure_statistics_and_keeps_null_zero_and_absent_distinct(): void
    {
        $this->assertSame(0, $this->run88(['--execute' => true]));

        $this->assertDatabaseCount('matches', 3);
        $this->assertDatabaseHas('competitions', ['slug' => 'netherlands-eredivisie']);
        Http::assertNothingSent();

        $m1 = $this->matchByExt(9001);
        $s1 = MatchStatistic::where('match_id', $m1->id)->firstOrFail();
        $this->assertSame(0, $s1->home_corners);          // a real zero stays 0
        $this->assertSame(7, $s1->away_corners);
        $this->assertSame(5, $s1->home_shots_on_target);
        $this->assertNull($s1->home_yellow_cards);        // API null stays null (never 0)
        $this->assertSame(2, $s1->away_yellow_cards);

        // finished match with NO statistics in the batch: no row, no empty sentinel
        $this->assertSame(0, MatchStatistic::where('match_id', $this->matchByExt(9002)->id)->count());
        // scheduled fixture imported as a match, never given statistics
        $this->assertSame('scheduled', $this->matchByExt(9003)->status);
        $this->assertSame(0, MatchStatistic::where('match_id', $this->matchByExt(9003)->id)->count());

        $this->assertSame(MatchDataScope::UNKNOWN, MatchDataScope::classify($m1), 'results-only scope: out of Team History / Elo');
    }

    public function test_second_run_is_idempotent(): void
    {
        $this->run88(['--execute' => true]);
        $snapshot = [DB::table('matches')->count(), DB::table('teams')->count(), DB::table('match_statistics')->count(), DB::table('match_external_ids')->count()];
        $before = MatchStatistic::first()->only(['home_corners', 'away_corners', 'home_yellow_cards']);

        $this->run88(['--execute' => true]);

        $this->assertSame($snapshot, [DB::table('matches')->count(), DB::table('teams')->count(), DB::table('match_statistics')->count(), DB::table('match_external_ids')->count()]);
        $this->assertSame($before, MatchStatistic::first()->only(['home_corners', 'away_corners', 'home_yellow_cards']));
    }

    public function test_existing_complete_statistics_are_never_overwritten(): void
    {
        $this->run88(['--execute' => true]);
        $m1 = $this->matchByExt(9001);
        MatchStatistic::where('match_id', $m1->id)->update(['home_corners' => 11, 'stats_schema_version' => ApiFootballMatchStatisticsSyncService::CURRENT_STATS_SCHEMA_VERSION]);

        $this->run88(['--execute' => true]);

        $this->assertSame(11, MatchStatistic::where('match_id', $m1->id)->value('home_corners'));
    }

    public function test_limit_matches_processes_a_small_lot_only(): void
    {
        $this->run88(['--execute' => true, '--limit-matches' => 1]);

        $this->assertSame(3, DB::table('matches')->count());           // structure is always complete
        $this->assertSame(1, DB::table('match_statistics')->count());  // details limited to the first match (9001)
    }

    // ------------------------------------------------------------------ validator

    public function test_validator_rejects_duplicates_unknown_unfinished_mismatched_and_flags_bad_statistics(): void
    {
        $fixtures = $this->fixturesBody();
        $ok = $this->batchItem(9001, 10, 20, [['team' => ['id' => 10], 'statistics' => [['type' => 'Corner Kicks', 'value' => 0]]],
                                              ['team' => ['id' => 20], 'statistics' => [['type' => 'Corner Kicks', 'value' => '7']]]]);
        $dup = $ok;
        $unknown = $this->batchItem(9999, 10, 20, []);
        $unfinished = $this->batchItem(9003, 10, 30, [], 'NS');
        $mismatch = $this->batchItem(9002, 10, 99, []);
        $oneTeam = $this->batchItem(9002, 20, 30, [['team' => ['id' => 20], 'statistics' => []]]);
        $badValue = $this->batchItem(9002, 20, 30, [['team' => ['id' => 20], 'statistics' => [['type' => 'Fouls', 'value' => '55%']]],
                                                    ['team' => ['id' => 30], 'statistics' => []]]);

        $v = NationalBatchValidator::validate($fixtures, [
            ['response' => [$ok, $dup, $unknown, $unfinished, $mismatch]],
            ['response' => [$oneTeam]],
        ]);
        $this->assertSame([9001, 9002], array_keys($v['accepted']));
        $this->assertSame(1, $v['issues']['duplicate_fixture']);
        $this->assertSame(1, $v['issues']['unknown_fixture']);
        $this->assertSame(1, $v['issues']['not_finished']);
        $this->assertSame(1, $v['issues']['team_mismatch']);
        $this->assertTrue($v['stats_ok'][9001]);
        $this->assertFalse($v['stats_ok'][9002]);
        $this->assertSame(1, $v['issues']['stats_incomplete_teams']);

        $w = NationalBatchValidator::validate($fixtures, [['response' => [$badValue]]]);
        $this->assertSame(1, $w['issues']['stats_invalid_value']);
        $this->assertFalse($w['stats_ok'][9002]);
        $this->assertSame(1, $w['finished_without_detail'], 'finished fixture 9001 has no detail in this run');
    }

    public function test_batch_substitution_counters_are_rebuilt_per_team_like_the_single_endpoint(): void
    {
        $ev = fn (int $team, string $type, string $detail) => ['type' => $type, 'detail' => $detail, 'team' => ['id' => $team]];
        $out = ReplayApiFootballClient::normalizeSubstitutions([
            $ev(10, 'subst', 'Substitution 11'), $ev(20, 'subst', 'Substitution 12'), $ev(10, 'Goal', 'Normal Goal'),
            $ev(10, 'subst', 'Substitution 15'), $ev(20, 'subst', 'Substitution 16'), $ev(10, 'subst', 'Substitution 17'),
        ]);

        $this->assertSame(['Substitution 1', 'Substitution 1', 'Normal Goal', 'Substitution 2', 'Substitution 2', 'Substitution 3'], array_column($out, 'detail'));
    }

    public function test_replay_client_never_goes_online_and_rejects_unknown_fixtures(): void
    {
        $client = new ReplayApiFootballClient($this->leagueBody(), $this->teamsBody(), $this->fixturesBody(), []);

        $this->assertSame(3, $client->get('fixtures', ['league' => 88, 'season' => 2026])->results);
        $this->expectException(ApiFootballException::class);
        try {
            $client->get('fixtures/statistics', ['fixture' => 1]);
        } finally {
            Http::assertNothingSent();
        }
    }

    // ------------------------------------------------------------------ helpers / fixtures of the replay

    private function matchByExt(int $id): FootballMatch
    {
        $dsId = DataSource::where('slug', 'api-football')->value('id');

        return FootballMatch::findOrFail(MatchExternalId::where('data_source_id', $dsId)->where('external_id', (string) $id)->value('match_id'));
    }

    private function writeReplay(): void
    {
        $item1 = $this->batchItem(9001, 10, 20, [
            ['team' => ['id' => 10], 'statistics' => [['type' => 'Corner Kicks', 'value' => 0], ['type' => 'Shots on Goal', 'value' => 5], ['type' => 'Fouls', 'value' => 9], ['type' => 'Yellow Cards', 'value' => null]]],
            ['team' => ['id' => 20], 'statistics' => [['type' => 'Corner Kicks', 'value' => 7], ['type' => 'Shots on Goal', 'value' => 2], ['type' => 'Fouls', 'value' => 12], ['type' => 'Yellow Cards', 'value' => 2]]],
        ]);
        $item2 = $this->batchItem(9002, 20, 30, []);   // finished, statistics absent
        File::put("{$this->dir}/88_2026/leagues.json", json_encode($this->leagueBody()));
        File::put("{$this->dir}/88_2026/teams.json", json_encode($this->teamsBody()));
        File::put("{$this->dir}/88_2026/fixtures.json", json_encode($this->fixturesBody()));
        File::put("{$this->dir}/88_2026/batches/batch_0001.json", json_encode(['ids' => [9001, 9002], 'body' => ['response' => [$item1, $item2]]]));
        // a later batch repeating 9001 (duplicate fixture): must be ignored, not double-imported
        File::put("{$this->dir}/88_2026/batches/batch_0002.json", json_encode(['ids' => [9001], 'body' => ['response' => [$item1]]]));
    }

    private function leagueBody(): array
    {
        return ['response' => [[
            'league' => ['id' => 88, 'name' => 'Eredivisie', 'type' => 'League'],
            'country' => ['name' => 'Netherlands', 'code' => 'NL'],
            'seasons' => [['year' => 2026, 'start' => '2026-08-07', 'end' => '2027-05-23', 'current' => true,
                'coverage' => ['fixtures' => ['events' => true, 'lineups' => true, 'statistics_fixtures' => true, 'statistics_players' => true]]]],
        ]]];
    }

    private function teamsBody(): array
    {
        return ['response' => array_map(fn ($id, $n) => ['team' => ['id' => $id, 'name' => $n, 'code' => null, 'country' => 'Netherlands', 'founded' => null, 'national' => false], 'venue' => []],
            [10, 20, 30], ['Ajax Test', 'PSV Test', 'Feyenoord Test'])];
    }

    private function fixturesBody(): array
    {
        $mk = fn (int $id, int $h, int $a, string $st, ?int $gh, ?int $ga) => [
            'fixture' => ['id' => $id, 'date' => '2026-08-0' . ($id - 9000) . 'T18:00:00+00:00', 'timestamp' => 1786000000 + $id, 'timezone' => 'UTC', 'referee' => null,
                'status' => ['long' => $st === 'FT' ? 'Match Finished' : 'Not Started', 'short' => $st, 'elapsed' => $st === 'FT' ? 90 : null]],
            'league' => ['id' => 88, 'season' => 2026, 'round' => 'Regular Season - ' . ($id - 9000)],
            'teams' => ['home' => ['id' => $h, 'name' => 'T' . $h, 'winner' => null], 'away' => ['id' => $a, 'name' => 'T' . $a, 'winner' => null]],
            'goals' => ['home' => $gh, 'away' => $ga],
            'score' => ['halftime' => ['home' => $gh === null ? null : 0, 'away' => $ga === null ? null : 0], 'fulltime' => ['home' => $gh, 'away' => $ga],
                'extratime' => ['home' => null, 'away' => null], 'penalty' => ['home' => null, 'away' => null]],
        ];

        return ['response' => [$mk(9001, 10, 20, 'FT', 2, 1), $mk(9002, 20, 30, 'FT', 0, 0), $mk(9003, 10, 30, 'NS', null, null)]];
    }

    private function batchItem(int $id, int $home, int $away, array $statistics, string $status = 'FT'): array
    {
        return [
            'fixture' => ['id' => $id, 'status' => ['short' => $status]],
            'teams' => ['home' => ['id' => $home], 'away' => ['id' => $away]],
            'statistics' => $statistics, 'events' => [], 'lineups' => [], 'players' => [],
        ];
    }
}
