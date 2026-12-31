<?php

namespace Tests\Feature;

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
use App\Services\Matches\MatchChartsBuilder as B;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

/** The "Grafici" tab: numbers behind each chart, and the page around them. */
class MatchChartsTest extends TestCase
{
    use RefreshDatabase;

    private DataSource $ds;
    private Competition $c;
    private Season $s;
    /** @var list<Team> */
    private array $teams;

    protected function setUp(): void
    {
        parent::setUp();
        $country = Country::create(['name' => 'Italy', 'code' => 'IT']);
        $this->ds = DataSource::create(['slug' => 'api-football', 'name' => 'Api Football', 'source_type' => 'api']);
        $this->c = Competition::create(['name' => 'Serie A', 'slug' => 'serie-a', 'country_id' => $country->id]);
        $this->s = Season::create(['competition_id' => $this->c->id, 'name' => '2026/27', 'year_start' => 2026, 'year_end' => 2027, 'is_current' => true]);
        $this->teams = array_map(fn ($i) => Team::create(['name' => 'Team ' . $i, 'country_id' => $country->id]), range(0, 7));
    }

    private function played(int $h, int $a, int $daysAgo, array $score, ?array $xg, array $shots = [8, 4, 6, 6]): FootballMatch
    {
        $m = FootballMatch::create(['competition_id' => $this->c->id, 'season_id' => $this->s->id, 'home_team_id' => $this->teams[$h]->id, 'away_team_id' => $this->teams[$a]->id,
            'kickoff_at' => now()->subDays($daysAgo), 'status' => 'finished', 'home_score_ft' => $score[0], 'away_score_ft' => $score[1]]);
        MatchStatistic::create(['match_id' => $m->id, 'data_source_id' => $this->ds->id, 'fetched_at' => now(), 'home_expected_goals' => $xg[0] ?? null, 'away_expected_goals' => $xg[1] ?? null,
            'home_shots_insidebox' => $shots[0], 'home_shots_outsidebox' => $shots[1], 'away_shots_insidebox' => $shots[2], 'away_shots_outsidebox' => $shots[3]]);

        return $m;
    }

    private function stats(Collection $matches): Collection
    {
        return MatchStatistic::whereIn('match_id', $matches->pluck('id'))->get()->keyBy('match_id');
    }

    public function test_levels_need_a_gap_larger_than_the_normal_swing(): void
    {
        $this->assertSame([2, -2, -1, 0, 0], [B::level(40, 26.4), B::level(9, 21.7), B::level(20, 28.0), B::level(14, 14.9), B::level(2, 1.5)]);
    }

    public function test_finishing_leaves_out_own_goals_and_matches_without_expected_goals(): void
    {
        $ms = collect(range(1, 5))->map(fn ($i) => $this->played(0, 1, $i * 5, [1, 2], [2.0, 1.0]));
        $ms->push($this->played(0, 1, 40, [9, 9], null));
        MatchEvent::create(['match_id' => $ms[0]->id, 'data_source_id' => $this->ds->id, 'event_type' => 'own_goal', 'minute' => 10, 'team_id' => $this->teams[0]->id, 'source_event_key' => 'og']);

        $f = B::finishing($this->teams[0]->id, $ms, $this->stats($ms));

        $this->assertSame([5, 6], [$f['matches'], $f['total']]);
        $this->assertSame([4, 10.0, 'Sprecona'], [$f['attack']['goals'], $f['attack']['xg'], $f['attack']['label']]);
        $this->assertSame([10, 5.0, 'Paga molto caro'], [$f['defence']['goals'], $f['defence']['xg'], $f['defence']['label']]);
        $this->assertNull(B::finishing($this->teams[0]->id, $ms->slice(2), $this->stats($ms)), 'only three matches with expected goals');
    }

    public function test_shot_zones(): void
    {
        $ms = collect(range(1, 5))->map(fn ($i) => $this->played(0, 1, $i, [1, 0], null, [9, 3, 5, 5]));

        $home = B::shotZones($this->teams[0]->id, $ms, $this->stats($ms));
        $away = B::shotZones($this->teams[1]->id, $ms, $this->stats($ms));

        $this->assertEqualsWithDelta(75.0, $home['share'], 0.001);
        $this->assertSame('Cerca il tiro da vicino', $home['label']);
        $this->assertEqualsWithDelta(12.0, $home['shots_per_goal'], 0.001);
        $this->assertSame('Prova spesso da lontano', $away['label']);
        $this->assertNull($away['shots_per_goal']);   // never scored: no made-up number
    }

    public function test_map_places_the_teams_of_the_competition(): void
    {
        // Pairs (0,1) (2,3) (4,5) (6,7): the first of each pair always creates more, team 0 most of all.
        $ms = collect();
        foreach ([[0, 1, 3.0, 0.5], [2, 3, 2.0, 1.0], [4, 5, 1.8, 1.2], [6, 7, 1.6, 1.4]] as [$h, $a, $x, $y]) {
            foreach (range(1, 5) as $i) {
                $ms->push($this->played($h, $a, $i, [1, 1], [$x, $y]));
            }
        }
        $map = B::leagueMap($ms, $this->stats($ms), $this->teams[0]->id, $this->teams[1]->id);

        $this->assertCount(8, $map['teams']);
        $this->assertSame([1, 1, 'Crea più della media e concede poco'], [$map['home']['rank_for'], $map['home']['rank_against'], $map['home']['label']]);
        $this->assertSame([8, 8, 'Crea meno della media e concede tanto'], [$map['away']['rank_for'], $map['away']['rank_against'], $map['away']['label']]);
        $this->assertEqualsWithDelta(92.0, $map['home']['x'], 0.001);
        $this->assertEqualsWithDelta(85.0, $map['home']['y'], 0.001);   // up = concedes less
        $this->assertNull(B::leagueMap($ms->take(15), $this->stats($ms), $this->teams[0]->id, $this->teams[1]->id), 'too few teams');
    }

    public function test_ratings_ignore_the_missing_vote_and_show_the_trend(): void
    {
        $p = Player::create(['name' => 'Star']);
        $ms = collect([6.0, 6.0, 6.0, 0, 7.0, 7.0, 7.0, 7.0, 7.0])->map(function ($r, $i) use ($p) {
            $m = $this->played(0, 1, 60 - $i, [1, 0], null);
            MatchPlayerStatistic::create(['match_id' => $m->id, 'player_id' => $p->id, 'team_id' => $this->teams[0]->id, 'data_source_id' => $this->ds->id, 'games_minutes' => 90, 'games_rating' => $r]);

            return $m;
        });
        $r = B::ratings($this->teams[0]->id, $ms, [$p->id])[$p->id];

        $this->assertSame([8, 'up'], [$r['rated'], $r['trend']]);
        $this->assertEqualsWithDelta(7.0, $r['recent'], 0.001);
        $this->assertNull(B::ratings($this->teams[0]->id, $ms->take(6), [$p->id])[$p->id]['trend']);
    }

    public function test_page_has_the_charts_tab_instead_of_head_to_head(): void
    {
        $match = FootballMatch::create(['competition_id' => $this->c->id, 'season_id' => $this->s->id, 'home_team_id' => $this->teams[0]->id, 'away_team_id' => $this->teams[1]->id,
            'kickoff_at' => now()->addDays(2), 'status' => 'scheduled']);
        $empty = $this->get(route('matches.show', $match))->assertOk()->getContent();
        $this->assertStringContainsString('data-rb-tab="grafici"', $empty);
        $this->assertStringContainsString('I grafici arrivano dopo le prime partite della stagione.', $empty);

        foreach (range(1, 5) as $i) {
            $this->played(0, 1, $i * 4, [1, 2], [2.0, 1.0]);
        }
        $html = $this->get(route('matches.show', $match))->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="gr-finishing"', $html);
        $this->assertStringContainsString('data-testid="gr-zones"', $html);
        $this->assertStringNotContainsString('data-testid="gr-map"', $html);   // two teams are not a competition
        $this->assertStringNotContainsString('data-testid="gr-ratings"', $html);
        $this->assertStringNotContainsString('data-rb-tab="h2h"', $html);
        $this->assertStringNotContainsString('data-rb-go="h2h"', $html);
        // the previous meetings stay in the sidebar, with the count
        $side = substr($html, strpos($html, 'data-testid="side-h2h"'), 2500);
        $this->assertStringContainsString('Precedenti in Serie A', $side);
        $this->assertStringContainsString('5 vittorie Team 1', $side);
    }
}
