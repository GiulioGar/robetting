<?php

namespace Tests\Feature\Analytics;

use App\Models\Competition;
use App\Models\Country;
use App\Models\DataSource;
use App\Models\FootballMatch;
use App\Models\MatchPlayerStatistic;
use App\Models\Player;
use App\Models\Season;
use App\Models\Team;
use App\Services\Analytics\PlayerRecentLoadCalculator;
use App\Services\Analytics\PlayerStatsRequestCache;
use App\Services\Analytics\TeamAgeProfileCalculator;
use App\Services\Analytics\TeamStarterContinuityCalculator;
use Carbon\Carbon;
use Database\Seeders\ApiFootballDataSourceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * PlayerStatsRequestCache: request-scoped reuse of match_player_statistics reads.
 *
 *  [A] inactive by default: every call hits the DB (legacy behaviour)
 *  [B] active: identical (kind, team, match ids) is read once
 *  [C] active: different team / different kind / different match ids never share
 *  [D] flush() drops the rows and deactivates
 *  [E] calculator results are identical with and without the cache
 *  [F] with the cache, a repeated calculator pass issues no extra stat queries
 */
class PlayerStatsRequestCacheTest extends TestCase
{
    use RefreshDatabase;

    private DataSource $ds;
    private Team $teamA;
    private Team $teamB;
    private Competition $comp;
    private Season $season;
    private Carbon $target;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ApiFootballDataSourceSeeder::class);
        $this->ds = DataSource::where('slug', 'api-football')->firstOrFail();

        $country      = Country::create(['name' => 'Italy', 'football_code' => 'IT']);
        $this->comp   = Competition::create([
            'country_id' => $country->id, 'name' => 'Serie A', 'slug' => 'serie-a',
            'format' => 'league', 'is_active' => true,
        ]);
        $this->season = Season::create([
            'competition_id' => $this->comp->id, 'name' => '2026/27',
            'year_start' => 2026, 'year_end' => 2027, 'is_current' => true,
        ]);
        $this->teamA  = Team::create(['name' => 'Inter', 'type' => 'club', 'is_active' => true]);
        $this->teamB  = Team::create(['name' => 'Milan', 'type' => 'club', 'is_active' => true]);
        $this->target = Carbon::parse('2026-09-10 20:45:00');
    }

    public function test_inactive_by_default_reads_db_every_time(): void
    {
        [, $ids] = $this->seedHistory();
        $cache = new PlayerStatsRequestCache();

        $n = $this->countStatQueries(function () use ($cache, $ids) {
            $cache->minutesRows($this->teamA->id, $ids);
            $cache->minutesRows($this->teamA->id, $ids);
        });

        $this->assertSame(2, $n);
    }

    public function test_active_reads_identical_query_once(): void
    {
        [, $ids] = $this->seedHistory();
        $cache = new PlayerStatsRequestCache();
        $cache->enable();

        $rows = null;
        $n = $this->countStatQueries(function () use ($cache, $ids, &$rows) {
            $rows = $cache->minutesRows($this->teamA->id, $ids);
            $cache->minutesRows($this->teamA->id, $ids);
            $cache->starterRows($this->teamA->id, $ids);
            $cache->starterRows($this->teamA->id, $ids);
        });

        $this->assertSame(2, $n, 'one minutes query + one starters query');
        $this->assertCount(15, $rows); // 5 matches x 3 players for team A
    }

    public function test_different_team_kind_or_ids_never_share(): void
    {
        [, $ids] = $this->seedHistory();
        $cache = new PlayerStatsRequestCache();
        $cache->enable();

        $n = $this->countStatQueries(function () use ($cache, $ids) {
            $a = $cache->minutesRows($this->teamA->id, $ids);
            $b = $cache->minutesRows($this->teamB->id, $ids);
            $c = $cache->minutesRows($this->teamA->id, $ids->take(3)->values());
            $this->assertCount(15, $a);
            $this->assertCount(0, $b);
            $this->assertCount(9, $c);
        });

        $this->assertSame(3, $n);
    }

    public function test_flush_drops_rows_and_deactivates(): void
    {
        [, $ids] = $this->seedHistory();
        $cache = new PlayerStatsRequestCache();
        $cache->enable();
        $cache->minutesRows($this->teamA->id, $ids);
        $cache->flush();

        $n = $this->countStatQueries(function () use ($cache, $ids) {
            $cache->minutesRows($this->teamA->id, $ids);
            $cache->minutesRows($this->teamA->id, $ids);
        });

        $this->assertSame(2, $n);
    }

    public function test_calculator_results_identical_with_and_without_cache(): void
    {
        [$target] = $this->seedHistory();

        $run = fn () => [
            PlayerRecentLoadCalculator::calculateForMatch($target, $this->teamA->id),
            TeamAgeProfileCalculator::calculateForMatch($target, $this->teamA->id),
            TeamStarterContinuityCalculator::calculateForMatch($target, $this->teamA->id),
            PlayerRecentLoadCalculator::calculateForMatch($target, $this->teamB->id),
            TeamStarterContinuityCalculator::calculateForMatch($target, $this->teamB->id),
        ];

        $plain = $run();

        $cache = app(PlayerStatsRequestCache::class);
        $cache->enable();
        $cached = $run();
        $cache->flush();

        $this->assertEquals($plain, $cached);
        $this->assertNotEmpty($plain[0]);
    }

    public function test_repeated_calculator_pass_issues_no_extra_stat_queries(): void
    {
        [$target] = $this->seedHistory();
        $cache = app(PlayerStatsRequestCache::class);
        $cache->enable();

        $pass = function () use ($target) {
            PlayerRecentLoadCalculator::calculateForMatch($target, $this->teamA->id);
            TeamAgeProfileCalculator::calculateForMatch($target, $this->teamA->id);
            TeamStarterContinuityCalculator::calculateForMatch($target, $this->teamA->id);
        };

        $first  = $this->countStatQueries($pass);
        $second = $this->countStatQueries($pass);
        $cache->flush();

        $this->assertSame(2, $first, 'minutes (shared by Load+Age) and starters, once each');
        $this->assertSame(0, $second);
    }

    /** @return array{0: FootballMatch, 1: \Illuminate\Support\Collection} */
    private function seedHistory(): array
    {
        $target = FootballMatch::create([
            'competition_id' => $this->comp->id, 'season_id' => $this->season->id,
            'home_team_id' => $this->teamA->id, 'away_team_id' => $this->teamB->id,
            'kickoff_at' => $this->target, 'status' => 'scheduled',
        ]);

        $players = [];
        foreach (range(1, 3) as $i) {
            $players[] = Player::create(['name' => 'PSRC_' . $i, 'birth_date' => '1995-01-0' . $i]);
        }

        $ids = collect();
        foreach (range(1, 5) as $d) {
            $m = FootballMatch::create([
                'competition_id' => $this->comp->id, 'season_id' => $this->season->id,
                'home_team_id' => $this->teamA->id, 'away_team_id' => $this->teamB->id,
                'kickoff_at' => $this->target->copy()->subDays($d * 7), 'status' => 'finished',
                'home_score_ft' => 1, 'away_score_ft' => 0,
            ]);
            $ids->push($m->id);
            foreach ($players as $k => $p) {
                MatchPlayerStatistic::create([
                    'match_id' => $m->id, 'player_id' => $p->id, 'team_id' => $this->teamA->id,
                    'data_source_id' => $this->ds->id,
                    'games_substitute' => $k === 2, 'games_minutes' => 90 - $k * 10,
                ]);
            }
        }

        return [$target, $ids];
    }

    private function countStatQueries(callable $fn): int
    {
        $n = 0;
        DB::listen(function ($q) use (&$n) {
            if (str_contains($q->sql, 'match_player_statistics')) {
                $n++;
            }
        });
        DB::flushQueryLog();
        $fn();

        return $n;
    }
}
