<?php

namespace Tests\Feature\Prediction;

use App\Models\Competition;
use App\Models\Country;
use App\Models\DataSource;
use App\Models\FootballMatch;
use App\Models\MatchEvent;
use App\Models\MatchPlayerStatistic;
use App\Models\MatchStatistic;
use App\Models\Player;
use App\Models\Season;
use App\Models\Team;
use App\Services\Prediction\Yellows\YellowsFeatureBuilder;
use App\Services\Prediction\Yellows\YellowsModelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * YELLOW CARDS state rule and pre-match features: same definitions as tools/scripts/yellows_v1_experiment.py (recorded / inferred_zero / disputed / missing,
 * only recorded + inferred_zero are valid observations, point-in-time windows cut before filtering, yellows provoked, fouls over their own valid matches).
 */
class YellowsFeatureBuilderTest extends TestCase
{
    use RefreshDatabase;

    private Competition $serieA;
    private Competition $other;
    private Season $season;
    private Team $a;
    private Team $b;
    private Team $c;
    private DataSource $ds;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $country = Country::create(['name' => 'Italy', 'code' => 'IT']);
        $this->serieA = Competition::create(['name' => 'Serie A', 'slug' => 'serie-a', 'country_id' => $country->id]);
        $this->other = Competition::create(['name' => 'Coppa', 'slug' => 'coppa-italia', 'country_id' => $country->id]);
        $this->season = Season::create(['competition_id' => $this->serieA->id, 'name' => '2026/27', 'year_start' => 2026, 'year_end' => 2027]);
        $this->a = Team::create(['name' => 'Team A', 'slug' => 'a', 'country_id' => $country->id]);
        $this->b = Team::create(['name' => 'Team B', 'slug' => 'b', 'country_id' => $country->id]);
        $this->c = Team::create(['name' => 'Team C', 'slug' => 'c', 'country_id' => $country->id]);
        $this->ds = DataSource::create(['name' => 'API-Football', 'slug' => 'api-football', 'source_type' => 'api']);
        config(['api-football.core_leagues' => [135 => 'serie-a']]);
    }

    /**
     * $y = [home yellows, away yellows] (null = missing), $f = [home fouls, away fouls]; $o: raw (bool, payload with explicit null "Yellow Cards" when both
     * yellows are null), events (bool: events acquired), player_events (n yellow events with a player id), staff_events (n yellow events without player id),
     * other_events (n non-yellow events), pl_yellow (null = no player statistics, else the cards_yellow sum of one player row).
     */
    private function played(string $at, Team $h, Team $a, ?array $y, ?array $f = [10, 10], array $o = [], ?Competition $comp = null, string $status = 'finished'): FootballMatch
    {
        $m = FootballMatch::create([
            'competition_id' => ($comp ?? $this->serieA)->id, 'season_id' => $this->season->id, 'home_team_id' => $h->id, 'away_team_id' => $a->id,
            'kickoff_at' => $at, 'status' => $status, 'home_score_ft' => $status === 'finished' ? 1 : null, 'away_score_ft' => $status === 'finished' ? 0 : null,
        ]);
        if ($y !== null) {
            $raw = ($o['raw'] ?? false) ? ['home' => ['Yellow Cards' => $y[0], 'Fouls' => $f[0] ?? null], 'away' => ['Yellow Cards' => $y[1], 'Fouls' => $f[1] ?? null]] : null;
            MatchStatistic::create(['match_id' => $m->id, 'data_source_id' => $this->ds->id, 'home_yellow_cards' => $y[0], 'away_yellow_cards' => $y[1],
                'home_fouls' => $f[0] ?? null, 'away_fouls' => $f[1] ?? null, 'raw_stats' => $raw]);
        }
        if ($o['events'] ?? false) {
            $m->forceFill(['events_fetched_at' => now()])->save();
            for ($i = 1; $i <= (int) ($o['other_events'] ?? 0); $i++) {
                $this->event($m, 'substitution', $i, 'sub' . $i);
            }
            for ($i = 1; $i <= (int) ($o['player_events'] ?? 0); $i++) {
                $this->event($m, 'yellow_card', 20 + $i, 'p' . $i);
            }
            for ($i = 1; $i <= (int) ($o['staff_events'] ?? 0); $i++) {
                $this->event($m, 'yellow_card', 60 + $i, null);
            }
        }
        if (array_key_exists('pl_yellow', $o) && $o['pl_yellow'] !== null) {
            $p = Player::create(['name' => 'Player ' . (++$this->seq)]);
            MatchPlayerStatistic::create(['match_id' => $m->id, 'player_id' => $p->id, 'team_id' => $h->id, 'data_source_id' => $this->ds->id, 'cards_yellow' => $o['pl_yellow']]);
        }

        return $m;
    }

    private function event(FootballMatch $m, string $type, int $minute, ?string $playerId): void
    {
        MatchEvent::create(['match_id' => $m->id, 'data_source_id' => $this->ds->id, 'event_type' => $type, 'minute' => $minute, 'team_id' => $m->home_team_id,
            'player_external_id' => $playerId, 'player_name' => $playerId ?? 'Coach', 'source_event_key' => $type . '_' . $minute . '_' . ++$this->seq]);
    }

    private function target(string $at = '2026-09-01 18:00:00'): FootballMatch
    {
        return $this->played($at, $this->a, $this->b, null, null, [], null, 'scheduled');
    }

    private function state(FootballMatch $m): string
    {
        return YellowsFeatureBuilder::statesForMatchIds([$m->id])[$m->id];
    }

    public function test_states_recorded_inferred_zero_disputed_and_missing(): void
    {
        $full = ['raw' => true, 'events' => true, 'other_events' => 2];
        // recorded: explicit values, a recorded zero stays a zero, a staff yellow (no player id) is not a contradiction
        $this->assertSame('recorded', $this->state($this->played('2026-08-01 18:00:00', $this->a, $this->c, [2, 1])));
        $this->assertSame('recorded', $this->state($this->played('2026-08-02 18:00:00', $this->a, $this->c, [0, 0], [10, 10], ['events' => true, 'other_events' => 2, 'staff_events' => 1])));
        // inferred_zero: both NULL + payload with explicit null + fouls + events acquired without player yellows (+ staff yellows allowed, + player stats at 0)
        $this->assertSame('inferred_zero', $this->state($this->played('2026-08-03 18:00:00', $this->a, $this->c, [null, null], [10, 10], $full)));
        $this->assertSame('inferred_zero', $this->state($this->played('2026-08-04 18:00:00', $this->a, $this->c, [null, null], [10, 10], $full + ['staff_events' => 1, 'pl_yellow' => 0])));
        // not inferred_zero -> missing: no payload / no fouls / events not acquired / no events at all / a player yellow event / player statistics with yellows / a single NULL side
        $this->assertSame('missing', $this->state($this->played('2026-08-05 18:00:00', $this->a, $this->c, [null, null], [10, 10], ['events' => true, 'other_events' => 2])));
        $this->assertSame('missing', $this->state($this->played('2026-08-06 18:00:00', $this->a, $this->c, [null, null], [null, null], $full)));
        $this->assertSame('missing', $this->state($this->played('2026-08-07 18:00:00', $this->a, $this->c, [null, null], [10, 10], ['raw' => true])));
        $this->assertSame('missing', $this->state($this->played('2026-08-08 18:00:00', $this->a, $this->c, [null, null], [10, 10], ['raw' => true, 'events' => true])));
        $this->assertSame('missing', $this->state($this->played('2026-08-09 18:00:00', $this->a, $this->c, [null, null], [10, 10], $full + ['player_events' => 1])));
        $this->assertSame('missing', $this->state($this->played('2026-08-10 18:00:00', $this->a, $this->c, [null, null], [10, 10], $full + ['pl_yellow' => 2])));
        $this->assertSame('missing', $this->state($this->played('2026-08-11 18:00:00', $this->a, $this->c, [3, null], [10, 10], $full)));
        $this->assertSame('missing', $this->state($this->played('2026-08-12 18:00:00', $this->a, $this->c, null)));                  // no statistics row
        // disputed: explicit 0-0 with a player yellow event, explicit 0-0 with player-statistics yellows, player yellow events above the statistics total
        $this->assertSame('disputed', $this->state($this->played('2026-08-13 18:00:00', $this->a, $this->c, [0, 0], [10, 10], ['events' => true, 'player_events' => 1])));
        $this->assertSame('disputed', $this->state($this->played('2026-08-14 18:00:00', $this->a, $this->c, [0, 0], [10, 10], ['pl_yellow' => 1])));
        $this->assertSame('disputed', $this->state($this->played('2026-08-15 18:00:00', $this->a, $this->c, [1, 1], [10, 10], ['events' => true, 'player_events' => 3])));
        // fewer events than statistics is NOT a contradiction (events can be incomplete)
        $this->assertSame('recorded', $this->state($this->played('2026-08-16 18:00:00', $this->a, $this->c, [2, 2], [10, 10], ['events' => true, 'player_events' => 1])));
    }

    public function test_original_values_are_never_modified(): void
    {
        $m = $this->played('2026-08-03 18:00:00', $this->a, $this->c, [null, null], [10, 10], ['raw' => true, 'events' => true, 'other_events' => 1]);
        $this->target();
        YellowsFeatureBuilder::forMatch($this->target('2026-09-02 18:00:00'));
        $s = MatchStatistic::where('match_id', $m->id)->first();
        $this->assertNull($s->home_yellow_cards);
        $this->assertNull($s->away_yellow_cards);
    }

    public function test_windows_use_valid_observations_only_inferred_zero_counts_as_zero_and_disputed_missing_are_skipped(): void
    {
        $full = ['raw' => true, 'events' => true, 'other_events' => 1];
        $this->played('2026-08-01 18:00:00', $this->a, $this->c, [3, 1]);                                            // A home: received 3, provoked 1
        $this->played('2026-08-08 18:00:00', $this->c, $this->a, [2, 4]);                                            // A away: received 4, provoked 2
        $this->played('2026-08-15 18:00:00', $this->a, $this->c, [null, null], [10, 10], $full);                      // inferred_zero: counts as 0 / 0
        $this->played('2026-08-16 18:00:00', $this->a, $this->c, [0, 0], [10, 10], ['events' => true, 'player_events' => 1]);   // disputed: skipped
        $this->played('2026-08-17 18:00:00', $this->a, $this->c, null);                                               // missing: skipped
        $f = YellowsFeatureBuilder::forMatch($this->target());

        $this->assertSame(3, $f['h_ny10']);
        $this->assertEqualsWithDelta((3 + 4 + 0) / 3, $f['h_yf10'], 1e-12);
        $this->assertEqualsWithDelta((1 + 2 + 0) / 3, $f['h_ya10'], 1e-12);
        $this->assertSame(0, $f['a_ny10']);                                                                           // team B has no history
        $this->assertNull($f['a_yf10']);                                                                              // missing, never 0
        $this->assertNull($f['a_ya5']);
    }

    public function test_window_is_cut_before_filtering_invalid_matches(): void
    {
        $this->played('2026-08-01 18:00:00', $this->a, $this->c, [3, 1]);
        foreach (range(2, 6) as $d) {
            $this->played(sprintf('2026-08-%02d 18:00:00', $d * 3), $this->a, $this->c, null);                         // five newer matches without statistics
        }
        $f = YellowsFeatureBuilder::forMatch($this->target());

        $this->assertSame(0, $f['h_ny5']);                                                                            // the 5-window holds only invalid matches
        $this->assertNull($f['h_yf5']);
        $this->assertSame(1, $f['h_ny10']);
        $this->assertEqualsWithDelta(3.0, $f['h_yf10'], 1e-12);
    }

    public function test_point_in_time_and_competitions_are_mixed(): void
    {
        $this->played('2026-08-01 18:00:00', $this->a, $this->c, [3, 1], [12, 8], [], $this->other);                    // cup match counts
        $this->played('2026-09-01 18:00:00', $this->a, $this->c, [9, 9]);                                              // same kickoff as the target: excluded
        $this->played('2026-09-10 18:00:00', $this->a, $this->c, [9, 9]);                                              // future: excluded
        $f = YellowsFeatureBuilder::forMatch($this->target());

        $this->assertSame(1, $f['h_ny10']);
        $this->assertEqualsWithDelta(3.0, $f['h_yf10'], 1e-12);
    }

    public function test_fouls_are_averaged_over_their_own_valid_matches(): void
    {
        $this->played('2026-08-01 18:00:00', $this->a, $this->c, [3, 1], [12, 8]);                                     // A home: committed 12 / suffered 8
        $this->played('2026-08-08 18:00:00', $this->c, $this->a, [2, 4], [null, 9]);                                   // fouls of one team missing: yellows valid, fouls ignored
        $this->played('2026-08-15 18:00:00', $this->c, $this->a, [1, 1], [10, 14]);                                    // A away: committed 14 / suffered 10
        $r = YellowsFeatureBuilder::build($this->target());
        $f = $r['features'];

        $this->assertSame(3, $f['h_ny10']);
        $this->assertEqualsWithDelta(13.0, $f['h_ff10'], 1e-12);
        $this->assertEqualsWithDelta(9.0, $f['h_fa10'], 1e-12);
        $this->assertSame(2, $r['meta']['teams']['h']['fouls_matches_10']);
    }

    public function test_league_mean_uses_valid_matches_of_the_same_competition_season_only(): void
    {
        $full = ['raw' => true, 'events' => true, 'other_events' => 1];
        $this->played('2026-08-01 18:00:00', $this->a, $this->c, [3, 1]);
        $this->played('2026-08-08 18:00:00', $this->c, $this->b, [1, 3]);
        $this->played('2026-08-15 18:00:00', $this->c, $this->b, [null, null], [10, 10], $full);                         // inferred_zero: counts, as 0-0
        $this->played('2026-08-16 18:00:00', $this->c, $this->b, [0, 0], [10, 10], ['events' => true, 'player_events' => 1]); // disputed: ignored
        $this->played('2026-08-17 18:00:00', $this->a, $this->b, [99, 99], [10, 10], [], $this->other);                 // another competition: ignored
        $f = YellowsFeatureBuilder::forMatch($this->target());

        $this->assertSame(3, $f['lg_n']);
        $this->assertEqualsWithDelta((3 + 1 + 0) / 3, $f['lg_home'], 1e-12);
        $this->assertEqualsWithDelta((1 + 3 + 0) / 3, $f['lg_away'], 1e-12);
        $first = YellowsFeatureBuilder::forMatch($this->target('2026-07-01 18:00:00'));
        $this->assertSame(0, $first['lg_n']);
        $this->assertNull($first['lg_home']);
    }

    public function test_builder_returns_exactly_the_artifact_features(): void
    {
        $art = json_decode((string) file_get_contents(base_path('tools/models/yellows_binomial_v1.json')), true);
        $f = YellowsFeatureBuilder::forMatch($this->target());
        $this->assertCount(23, $art['features']);
        $this->assertEqualsCanonicalizing($art['features'], array_keys($f));
    }

    public function test_query_count_does_not_grow_with_the_number_of_matches_involved(): void
    {
        foreach (range(1, 30) as $i) {
            $this->played(sprintf('2026-07-%02d 18:00:00', $i), $i % 2 ? $this->a : $this->c, $i % 2 ? $this->c : $this->a, [2, 1]);
        }
        $this->played('2026-08-01 18:00:00', $this->b, $this->c, [1, 1]);
        $target = $this->target();
        DB::flushQueryLog();
        DB::enableQueryLog();
        YellowsFeatureBuilder::forMatch($target);
        $this->assertLessThanOrEqual(10, count(DB::getQueryLog()));
    }

    public function test_service_refuses_unsupported_competitions_and_matches_without_yellow_history(): void
    {
        $svc = new YellowsModelService();
        $cup = FootballMatch::create(['competition_id' => $this->other->id, 'season_id' => $this->season->id, 'home_team_id' => $this->a->id,
            'away_team_id' => $this->b->id, 'kickoff_at' => '2026-09-01 18:00:00', 'status' => 'scheduled']);
        $this->assertSame(['available' => false, 'reason' => 'competition_not_supported'], $svc->predictForMatch($cup->load('competition')));

        $r = $svc->predictForMatch($this->target()->load('competition'));
        $this->assertFalse($r['available']);
        $this->assertSame('insufficient_yellows_history', $r['reason']);
        $this->assertArrayNotHasKey('total_lines', $r);

        $this->played('2026-08-01 18:00:00', $this->a, $this->c, [3, 1]);                                              // team A has history, team B does not
        $r = $svc->predictForMatch($this->target('2026-09-02 18:00:00')->load('competition'));
        $this->assertFalse($r['available']);

        $svcMissing = new YellowsModelService(base_path('tools/models/does_not_exist.json'));
        $this->assertSame(['available' => false, 'reason' => 'artifact_unavailable'], $svcMissing->predictForMatch($this->target('2026-09-03 18:00:00')->load('competition')));
    }

    public function test_service_predicts_when_both_teams_have_valid_yellow_history(): void
    {
        foreach (range(1, 4) as $i) {
            $this->played(sprintf('2026-08-%02d 18:00:00', $i), $this->a, $this->c, [2, 1], [12, 10]);
            $this->played(sprintf('2026-08-%02d 20:00:00', $i), $this->b, $this->c, [1, 3], [11, 13]);
        }
        $r = (new YellowsModelService())->predictForMatch($this->target()->load('competition'));

        $this->assertTrue($r['available']);
        $this->assertSame('experimental', $r['status']);
        $this->assertEqualsWithDelta($r['mu_home'] + $r['mu_away'], $r['expected_total'], 1e-12);
        $this->assertSame(4, $r['history']['home_team']['matches_10']);
        $this->assertSame(4, $r['history']['home_team']['fouls_matches_10']);
        foreach ($r['total_lines'] as $p) {
            $this->assertEqualsWithDelta(1.0, $p['over'] + $p['under'], 1e-12);
        }
    }
}
