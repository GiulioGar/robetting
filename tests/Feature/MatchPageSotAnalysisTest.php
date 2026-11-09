<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Country;
use App\Models\DataSource;
use App\Models\FootballMatch;
use App\Models\MatchStatistic;
use App\Models\Season;
use App\Models\Team;
use App\Services\Prediction\MatchPredictionService;
use App\Services\Prediction\Sot\SotModelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Step 101 — "Analisi tiri in porta (sperimentale)" on the public match page.
 *
 *  A. available            → expected SoT, total and per-team Over/Under with fair odds, last-10 averages rendered from the service output
 *  B. available=false      → discreet "dati insufficienti" note, no numbers
 *  C. unsupported league   → section hidden
 *  D. finished match       → section hidden and the service is never called
 *  E. real service + data  → the page shows exactly what SotModelService computes
 *  F. limited history      → the number of matches used is visible together with a limited-history note
 */
class MatchPageSotAnalysisTest extends TestCase
{
    use RefreshDatabase;

    private Competition $competition;
    private Season $season;
    private Team $home;
    private Team $away;
    private Team $other;
    private DataSource $ds;

    protected function setUp(): void
    {
        parent::setUp();
        $country = Country::create(['name' => 'Italy', 'code' => 'IT']);
        $this->competition = Competition::create(['name' => 'Serie A', 'slug' => 'serie-a', 'country_id' => $country->id]);
        $this->season = Season::create(['competition_id' => $this->competition->id, 'name' => '2026/27', 'year_start' => 2026, 'year_end' => 2027]);
        $this->home = Team::create(['name' => 'Napoli', 'country_id' => $country->id]);
        $this->away = Team::create(['name' => 'Frosinone', 'country_id' => $country->id]);
        $this->other = Team::create(['name' => 'Lecce', 'country_id' => $country->id]);
        $this->ds = DataSource::create(['name' => 'API-Football', 'slug' => 'api-football', 'source_type' => 'api']);
        config(['api-football.core_leagues' => [135 => 'serie-a']]);

        // the 1X2 pipeline is irrelevant here: make it fail so the page renders without a public prediction
        $pred = $this->createMock(MatchPredictionService::class);
        $pred->method('predictWithDebug')->willThrowException(new RuntimeException('not needed'));
        $this->app->instance(MatchPredictionService::class, $pred);
    }

    private function match(string $status = 'scheduled', bool $future = true): FootballMatch
    {
        return FootballMatch::create([
            'competition_id' => $this->competition->id, 'season_id' => $this->season->id, 'home_team_id' => $this->home->id,
            'away_team_id' => $this->away->id, 'kickoff_at' => $future ? now()->addDays(3) : now()->subDays(3), 'status' => $status,
            'home_score_ft' => $status === 'finished' ? 2 : null, 'away_score_ft' => $status === 'finished' ? 0 : null,
        ]);
    }

    private function fakeService(array $result, int $calls): void
    {
        $mock = $this->createMock(SotModelService::class);
        $mock->expects($this->exactly($calls))->method('predictForMatch')->willReturn($result);
        $this->app->instance(SotModelService::class, $mock);
    }

    private function availableResult(array $featureOverrides = []): array
    {
        $mk = fn (float $under) => ['over' => 1 - $under, 'under' => $under];

        return [
            'available' => true, 'model_key' => 'sot_nb', 'model_version' => '1.0.0', 'status' => 'experimental',
            'features' => array_merge(['h_tf10' => 5.6, 'h_ta10' => 4.1, 'h_n10' => 9, 'a_tf10' => 3.9, 'a_ta10' => null, 'a_n10' => 0 + 7], $featureOverrides),
            'mu_home' => 5.43, 'mu_away' => 4.12, 'expected_total' => 9.55,
            'team_lines' => [
                'home' => ['2.5' => $mk(0.10), '3.5' => $mk(0.25), '4.5' => $mk(0.40), '5.5' => $mk(0.55), '6.5' => $mk(0.70)],
                'away' => ['2.5' => $mk(0.20), '3.5' => $mk(0.35), '4.5' => $mk(0.50), '5.5' => $mk(0.65), '6.5' => $mk(0.80)],
            ],
            'total_lines' => ['6.5' => $mk(0.125), '7.5' => $mk(0.25), '8.5' => $mk(0.40), '9.5' => $mk(0.50), '10.5' => $mk(0.625), '11.5' => $mk(0.80)],
        ];
    }

    private function block(string $html): string
    {
        $block = substr($html, strpos($html, 'data-testid="sot-analysis"'));

        return substr($block, 0, strpos($block, 'Quote bookmaker'));
    }

    public function test_A_available_section_is_rendered_from_the_service_output(): void
    {
        $match = $this->match();
        $this->fakeService($this->availableResult(), 1);

        $response = $this->get(route('matches.show', $match));
        $response->assertOk();
        $this->assertEquals($this->availableResult(), $response->viewData('sotAnalysis'));

        $block = $this->block($response->getContent());
        $this->assertStringContainsString('Analisi tiri in porta', $block);
        $this->assertStringContainsString('Sperimentale', $block);
        $this->assertStringContainsString('data-sot="home">5,4<', $block);
        $this->assertStringContainsString('data-sot="away">4,1<', $block);
        $this->assertStringContainsString('data-sot="total">9,6<', $block);                   // 9.55 -> one decimal
        // total lines: 6 lines, probabilities and fair odds on the unrounded probability (1 / 0.875 = 1.14, 1 / 0.125 = 8.00)
        $total = substr($block, strpos($block, 'data-testid="sot-total-over-under"'), strpos($block, 'data-testid="sot-team-lines"') - strpos($block, 'data-testid="sot-total-over-under"'));
        $this->assertSame(6, substr_count($total, '<tr data-line='));
        $this->assertMatchesRegularExpression('/data-line="6\.5">.*?87\.5%.*?q\. equa 1\.14.*?12\.5%.*?q\. equa 8\.00/s', $total);
        $this->assertMatchesRegularExpression('/data-line="11\.5">.*?20\.0%.*?q\. equa 5\.00.*?80\.0%.*?q\. equa 1\.25/s', $total);
        // per-team lines: 5 lines x (home over/under, away over/under)
        $teams = substr($block, strpos($block, 'data-testid="sot-team-lines"'), strpos($block, 'data-testid="sot-history"') - strpos($block, 'data-testid="sot-team-lines"'));
        $this->assertSame(5, substr_count($teams, '<tr data-line='));
        $this->assertSame(20, substr_count($teams, 'data-fair-odds'));
        $this->assertMatchesRegularExpression('/data-line="2\.5">.*?data-sot-side="home" data-sot-dir="over">90\.0%.*?q\. equa 1\.11.*?data-sot-side="away" data-sot-dir="under">20\.0%.*?q\. equa 5\.00/s', $teams);
        // historical averages with the number of matches used; a missing average is n.d., never 0
        $this->assertStringContainsString('Medie storiche tiri in porta', $block);
        $this->assertMatchesRegularExpression('/data-team="home">.*?5,6.*?4,1.*?>9</s', $block);
        $this->assertStringContainsString('n.d.', $block);
        // note: fair odds are not bookmaker odds; experimental; no advice wording
        $this->assertStringContainsString('non sono quote bookmaker', $block);
        $this->assertStringContainsString('sperimentale', strtolower($block));
        $this->assertStringNotContainsStringIgnoringCase('scommess', $block);
        $this->assertStringNotContainsStringIgnoringCase('consigl', $block);
        $this->assertStringNotContainsString('data-testid="sot-limited-history"', $block);   // 7 and 9 matches -> not limited
    }

    public function test_B_unavailable_shows_a_discreet_message_and_no_numbers(): void
    {
        $match = $this->match();
        $this->fakeService(['available' => false, 'reason' => 'insufficient_sot_history'], 1);

        $response = $this->get(route('matches.show', $match));
        $response->assertOk();
        $response->assertSee('data-testid="sot-unavailable"', false);
        $response->assertSee('Dati insufficienti per l\'analisi dei tiri in porta', false);
        $response->assertDontSee('data-testid="sot-total-over-under"', false);
        $response->assertDontSee('data-testid="sot-team-lines"', false);
        $this->assertStringNotContainsString('q. equa', $this->block($response->getContent()));
    }

    public function test_C_unsupported_competition_hides_the_section(): void
    {
        $match = $this->match();
        $this->fakeService(['available' => false, 'reason' => 'competition_not_supported'], 1);

        $response = $this->get(route('matches.show', $match));
        $response->assertOk();
        $this->assertNull($response->viewData('sotAnalysis'));
        $response->assertDontSee('data-testid="sot-analysis"', false);
    }

    public function test_D_finished_match_hides_the_section_and_never_calls_the_service(): void
    {
        $match = $this->match('finished', false);
        $this->fakeService($this->availableResult(), 0);

        $response = $this->get(route('matches.show', $match));
        $response->assertOk();
        $this->assertNull($response->viewData('sotAnalysis'));
        $response->assertDontSee('data-testid="sot-analysis"', false);
    }

    public function test_E_real_service_output_is_what_the_page_shows(): void
    {
        foreach ([[$this->home, $this->other, [6, 3, 14, 9]], [$this->other, $this->home, [4, 7, 10, 15]], [$this->away, $this->other, [5, 4, 12, 11]],
            [$this->other, $this->away, [3, 6, 8, 13]]] as $i => [$h, $a, $st]) {
            $m = FootballMatch::create(['competition_id' => $this->competition->id, 'season_id' => $this->season->id, 'home_team_id' => $h->id,
                'away_team_id' => $a->id, 'kickoff_at' => now()->subDays(20 - $i), 'status' => 'finished', 'home_score_ft' => 1, 'away_score_ft' => 0]);
            MatchStatistic::create(['match_id' => $m->id, 'data_source_id' => $this->ds->id, 'home_shots_on_target' => $st[0], 'away_shots_on_target' => $st[1],
                'home_shots' => $st[2], 'away_shots' => $st[3]]);
        }
        $match = $this->match();

        $response = $this->get(route('matches.show', $match));
        $response->assertOk();
        $shown = $response->viewData('sotAnalysis');
        $expected = (new SotModelService())->predictForMatch($match->fresh('competition'));

        $this->assertTrue($shown['available']);
        $this->assertEqualsWithDelta($expected['mu_home'], $shown['mu_home'], 1e-12);
        $this->assertEqualsWithDelta($expected['total_lines']['9.5']['over'], $shown['total_lines']['9.5']['over'], 1e-12);
        $block = $this->block($response->getContent());
        $this->assertStringContainsString('data-sot="total">' . number_format($expected['expected_total'], 1, ',', '') . '<', $block);
        $this->assertStringContainsString(number_format($expected['total_lines']['9.5']['over'] * 100, 1) . '%', $block);
        $this->assertStringContainsString('q. equa ' . number_format(1 / $expected['total_lines']['9.5']['over'], 2), $block);   // fair odds on the unrounded probability
        $this->assertStringContainsString('data-testid="sot-limited-history"', $block);       // only 2 matches per team
    }

    public function test_F_limited_history_shows_the_number_of_matches_and_a_note(): void
    {
        $match = $this->match();
        $this->fakeService($this->availableResult(['h_n10' => 3, 'a_n10' => 8]), 1);

        $block = $this->block($this->get(route('matches.show', $match))->assertOk()->getContent());
        $this->assertStringContainsString('data-testid="sot-limited-history"', $block);
        $this->assertMatchesRegularExpression('/data-team="home">.*?>3</s', $block);
        $this->assertMatchesRegularExpression('/data-team="away">.*?>8</s', $block);
        $this->assertStringContainsString('5.4', number_format(5.43, 1));                      // model output untouched by the note
        $this->assertStringContainsString('data-sot="home">5,4<', $block);
    }
}
