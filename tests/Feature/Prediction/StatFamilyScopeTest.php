<?php

namespace Tests\Feature\Prediction;

use App\Models\Competition;
use App\Models\Country;
use App\Models\DataSource;
use App\Models\FootballMatch;
use App\Models\MatchStatistic;
use App\Models\Season;
use App\Models\Team;
use App\Services\Prediction\Corner\CornerModelService;
use App\Services\Prediction\Fouls\FoulsModelService;
use App\Services\Prediction\Sot\SotModelService;
use App\Services\Prediction\StatFamilyScope;
use App\Services\Prediction\Yellows\YellowsModelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Step 141: the CORNER / SoT / FALLI / GIALLI artifacts (unchanged) are applied to the three UEFA club competitions only,
 * tagged as outside the training sample; every other competition stays unsupported.
 */
class StatFamilyScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_scope_resolution(): void
    {
        config(['api-football.core_leagues' => [135 => 'serie-a']]);

        $this->assertSame(StatFamilyScope::CORE, StatFamilyScope::resolve('serie-a'));
        foreach (['uefa-champions-league', 'uefa-europa-league', 'uefa-conference-league'] as $slug) {
            $this->assertSame(StatFamilyScope::UEFA_EXTENDED, StatFamilyScope::resolve($slug));
        }
        foreach (['coppa-italia', 'fa-cup', 'nb-i', '', null] as $slug) {
            $this->assertNull(StatFamilyScope::resolve($slug));
        }
    }

    public function test_only_uefa_results_are_tagged_and_core_results_are_untouched(): void
    {
        $r = ['available' => true, 'mu_home' => 1.0];

        $this->assertSame($r, StatFamilyScope::tag($r, StatFamilyScope::CORE));
        $this->assertSame($r, StatFamilyScope::tag($r, null));
        $this->assertSame($r + ['scope' => 'uefa_extended'], StatFamilyScope::tag($r, StatFamilyScope::UEFA_EXTENDED));
    }

    public function test_services_apply_to_uefa_matches_but_not_to_other_cups(): void
    {
        config(['api-football.core_leagues' => [135 => 'serie-a']]);
        $country = Country::create(['name' => 'Italy', 'code' => 'IT']);
        $ucl = Competition::create(['name' => 'UEFA Champions League', 'slug' => 'uefa-champions-league', 'country_id' => $country->id]);
        $cup = Competition::create(['name' => 'Coppa Italia', 'slug' => 'coppa-italia', 'country_id' => $country->id]);
        $season = Season::create(['competition_id' => $ucl->id, 'name' => '2026/27', 'year_start' => 2026, 'year_end' => 2027]);
        $a = Team::create(['name' => 'Team A', 'slug' => 'a', 'country_id' => $country->id]);
        $b = Team::create(['name' => 'Team B', 'slug' => 'b', 'country_id' => $country->id]);
        $ds = DataSource::create(['name' => 'API-Football', 'slug' => 'api-football', 'source_type' => 'api']);

        $mk = fn (Competition $c) => FootballMatch::create(['competition_id' => $c->id, 'season_id' => $season->id, 'home_team_id' => $a->id,
            'away_team_id' => $b->id, 'kickoff_at' => '2026-09-01 18:00:00', 'status' => 'scheduled'])->load('competition');
        $uefa = $mk($ucl);
        $other = $mk($cup);

        $services = ['corner' => new CornerModelService(), 'sot' => new SotModelService(), 'fouls' => new FoulsModelService(), 'yellows' => new YellowsModelService()];
        foreach ($services as $family => $svc) {
            // UEFA: no longer "competition_not_supported" — it reaches the history check (no history yet -> insufficient, no invented numbers).
            $r = $svc->predictForMatch($uefa);
            $this->assertFalse($r['available'], $family);
            $this->assertNotSame('competition_not_supported', $r['reason'], $family);
            $this->assertArrayNotHasKey('over', $r);
            $this->assertArrayNotHasKey('total_lines', $r);
            // Any other cup stays unsupported.
            $this->assertSame(['available' => false, 'reason' => 'competition_not_supported'], $svc->predictForMatch($other), $family);
        }

        // With corner history for both teams, the UEFA prediction is produced and flagged as outside the training sample.
        $c = Team::create(['name' => 'Team C', 'country_id' => $country->id]);
        foreach (range(1, 4) as $i) {
            foreach ([$a, $b] as $t) {
                $m = FootballMatch::create(['competition_id' => $ucl->id, 'season_id' => $season->id, 'home_team_id' => $t->id,
                    'away_team_id' => $c->id,
                    'kickoff_at' => "2026-08-0{$i} 18:00:00", 'status' => 'finished', 'home_score_ft' => 1, 'away_score_ft' => 0]);
                MatchStatistic::create(['match_id' => $m->id, 'data_source_id' => $ds->id, 'home_corners' => 6, 'away_corners' => 4]);
            }
        }
        $r = $services['corner']->predictForMatch($uefa);
        $this->assertTrue($r['available']);
        $this->assertSame('uefa_extended', $r['scope']);
        $this->assertEqualsWithDelta(1.0, array_sum($r['total_pmf']), 1e-9);
    }
}
