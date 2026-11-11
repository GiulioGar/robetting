<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Country;
use App\Models\DataSource;
use App\Models\FootballMatch;
use App\Models\MatchStatistic;
use App\Models\Season;
use App\Models\Team;
use App\Services\Prediction\Fouls\FoulsModelService;
use App\Services\Prediction\MatchPredictionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Step 112 — "Analisi falli (sperimentale)" on the public match page.
 *
 *  A. available            → expected fouls, 6 total + 4x4 team Over/Under (28 probabilities) with fair odds, history rendered from the service output
 *  B. available=false      → discreet "dati insufficienti" note, no numbers
 *  C. unsupported league   → section hidden
 *  D. finished match       → section hidden and the service is never called
 *  E. real service + data  → the page shows exactly what FoulsModelService computes
 *  F. limited history      → the number of matches used is visible together with a limited-history note
 */
class MatchPageFoulsAnalysisTest extends TestCase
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
        $mock = $this->createMock(FoulsModelService::class);
        $mock->expects($this->exactly($calls))->method('predictForMatch')->willReturn($result);
        $this->app->instance(FoulsModelService::class, $mock);
    }

    private function availableResult(array $homeOverrides = [], array $awayOverrides = []): array
    {
        $mk = fn (float $under) => ['over' => 1 - $under, 'under' => $under];
        $team = fn (array $o) => array_merge(['committed_5' => 11.4, 'suffered_5' => 12.6, 'matches_5' => 5, 'committed_10' => 12.1, 'suffered_10' => 11.3, 'matches_10' => 9], $o);

        return [
            'available' => true, 'model_key' => 'fouls_nb', 'model_version' => '1.0.0', 'status' => 'experimental',
            'history' => ['home_team' => $team($homeOverrides), 'away_team' => $team(array_merge(['committed_5' => null, 'suffered_5' => null, 'matches_5' => 0,
                'committed_10' => 10.7, 'suffered_10' => 13.2, 'matches_10' => 7], $awayOverrides)),
                'league' => ['home_mean' => 12.34, 'away_mean' => 11.96, 'matches' => 41]],
            'mu_home' => 11.43, 'mu_away' => 12.07, 'expected_total' => 23.5,
            'team_lines' => [
                'home' => ['8.5' => $mk(0.10), '10.5' => $mk(0.25), '12.5' => $mk(0.50), '14.5' => $mk(0.75)],
                'away' => ['8.5' => $mk(0.20), '10.5' => $mk(0.40), '12.5' => $mk(0.625), '14.5' => $mk(0.80)],
            ],
            'total_lines' => ['18.5' => $mk(0.125), '20.5' => $mk(0.25), '22.5' => $mk(0.40), '24.5' => $mk(0.50), '26.5' => $mk(0.625), '28.5' => $mk(0.80)],
        ];
    }

    private function block(string $html): string
    {
        $block = substr($html, strpos($html, 'data-testid="fouls-analysis"'));

        return substr($block, 0, strpos($block, 'Quote bookmaker'));
    }

    private function slice(string $block, string $from, string $to): string
    {
        return substr($block, strpos($block, $from), strpos($block, $to) - strpos($block, $from));
    }

    public function test_A_available_section_is_rendered_from_the_service_output(): void
    {
        $match = $this->match();
        $this->fakeService($this->availableResult(), 1);

        $response = $this->get(route('matches.show', $match));
        $response->assertOk();
        $this->assertEquals($this->availableResult(), $response->viewData('foulsAnalysis'));

        $block = $this->block($response->getContent());
        $this->assertStringContainsString('Analisi falli', $block);
        $this->assertStringContainsString('Sperimentale', $block);
        $this->assertStringContainsString('data-fouls="home">11,4<', $block);
        $this->assertStringContainsString('data-fouls="away">12,1<', $block);
        $this->assertStringContainsString('data-fouls="total">23,5<', $block);
        // total lines: 6 lines, probabilities and fair odds on the unrounded probability (1 / 0.875 = 1.14, 1 / 0.125 = 8.00)
        $total = $this->slice($block, 'data-testid="fouls-total-over-under"', 'data-testid="fouls-team-lines"');
        $this->assertSame(6, substr_count($total, '<tr data-line='));
        $this->assertSame(12, substr_count($total, 'data-fair-odds'));
        $this->assertMatchesRegularExpression('/data-line="18\.5">.*?87\.5%.*?q\. equa 1\.14.*?12\.5%.*?q\. equa 8\.00/s', $total);
        $this->assertMatchesRegularExpression('/data-line="28\.5">.*?20\.0%.*?q\. equa 5\.00.*?80\.0%.*?q\. equa 1\.25/s', $total);
        // per-team lines: 4 lines x (home over/under, away over/under) = 16 probabilities with fair odds
        $teams = $this->slice($block, 'data-testid="fouls-team-lines"', 'data-testid="fouls-history"');
        $this->assertSame(4, substr_count($teams, '<tr data-line='));
        $this->assertSame(16, substr_count($teams, 'data-fair-odds'));
        $this->assertMatchesRegularExpression('/data-line="8\.5">.*?data-fouls-side="home" data-fouls-dir="over">90\.0%.*?q\. equa 1\.11.*?data-fouls-side="away" data-fouls-dir="under">20\.0%.*?q\. equa 5\.00/s', $teams);
        $this->assertMatchesRegularExpression('/data-line="14\.5">.*?data-fouls-side="home" data-fouls-dir="over">25\.0%.*?q\. equa 4\.00/s', $teams);
        // historical averages (5 and 10) with the number of matches used; a missing average is n.d., never 0
        $history = $this->slice($block, 'data-testid="fouls-history"', 'data-testid="fouls-league-mean"');
        $this->assertStringContainsString('Medie storiche falli', $history);
        $this->assertMatchesRegularExpression('/data-team="home">.*?11,4.*?12,6.*?<td>5<\/td>.*?12,1.*?11,3.*?>9</s', $history);
        $this->assertMatchesRegularExpression('/data-team="away">.*?n\.d\..*?n\.d\..*?<td>0<\/td>.*?10,7.*?13,2.*?>7</s', $history);
        $this->assertStringContainsString('(partite con dati: 41): casa 12,3, trasferta 12,0.', $block);
        // note: fair odds are not bookmaker odds; experimental; no advice wording
        $this->assertStringContainsString('non sono quote bookmaker', $block);
        $this->assertStringNotContainsStringIgnoringCase('scommess', $block);
        $this->assertStringNotContainsStringIgnoringCase('consigl', $block);
        $this->assertStringNotContainsString('data-testid="fouls-limited-history"', $block);   // 9 and 7 matches -> not limited
        // 28 probabilities overall, each with its own fair odds
        $this->assertSame(28, substr_count($total . $teams, 'data-fair-odds'));
    }

    public function test_B_unavailable_shows_a_discreet_message_and_no_numbers(): void
    {
        $match = $this->match();
        $this->fakeService(['available' => false, 'reason' => 'insufficient_fouls_history'], 1);

        $response = $this->get(route('matches.show', $match));
        $response->assertOk();
        $response->assertSee('data-testid="fouls-unavailable"', false);
        $response->assertSee('Dati insufficienti per l\'analisi dei falli', false);
        $response->assertDontSee('data-testid="fouls-total-over-under"', false);
        $response->assertDontSee('data-testid="fouls-team-lines"', false);
        $response->assertDontSee('data-testid="fouls-history"', false);
        $this->assertStringNotContainsString('q. equa', $this->block($response->getContent()));
    }

    public function test_C_unsupported_competition_hides_the_section(): void
    {
        $match = $this->match();
        $this->fakeService(['available' => false, 'reason' => 'competition_not_supported'], 1);

        $response = $this->get(route('matches.show', $match));
        $response->assertOk();
        $this->assertNull($response->viewData('foulsAnalysis'));
        $response->assertDontSee('data-testid="fouls-analysis"', false);
    }

    public function test_D_finished_match_hides_the_section_and_never_calls_the_service(): void
    {
        $match = $this->match('finished', false);
        $this->fakeService($this->availableResult(), 0);

        $response = $this->get(route('matches.show', $match));
        $response->assertOk();
        $this->assertNull($response->viewData('foulsAnalysis'));
        $response->assertDontSee('data-testid="fouls-analysis"', false);
    }

    public function test_E_real_service_output_is_what_the_page_shows(): void
    {
        foreach ([[$this->home, $this->other, [12, 9]], [$this->other, $this->home, [10, 15]], [$this->away, $this->other, [13, 11]],
            [$this->other, $this->away, [9, 14]]] as $i => [$h, $a, $st]) {
            $m = FootballMatch::create(['competition_id' => $this->competition->id, 'season_id' => $this->season->id, 'home_team_id' => $h->id,
                'away_team_id' => $a->id, 'kickoff_at' => now()->subDays(20 - $i), 'status' => 'finished', 'home_score_ft' => 1, 'away_score_ft' => 0]);
            MatchStatistic::create(['match_id' => $m->id, 'data_source_id' => $this->ds->id, 'home_fouls' => $st[0], 'away_fouls' => $st[1]]);
        }
        $match = $this->match();

        $response = $this->get(route('matches.show', $match));
        $response->assertOk();
        $shown = $response->viewData('foulsAnalysis');
        $expected = (new FoulsModelService())->predictForMatch($match->fresh('competition'));

        $this->assertTrue($shown['available']);
        $this->assertEqualsWithDelta($expected['mu_home'], $shown['mu_home'], 1e-12);
        $this->assertEqualsWithDelta($expected['total_lines']['22.5']['over'], $shown['total_lines']['22.5']['over'], 1e-12);
        $block = $this->block($response->getContent());
        $this->assertStringContainsString('data-fouls="total">' . number_format($expected['expected_total'], 1, ',', '') . '<', $block);
        $this->assertStringContainsString(number_format($expected['total_lines']['22.5']['over'] * 100, 1) . '%', $block);
        $this->assertStringContainsString('q. equa ' . number_format(1 / $expected['total_lines']['22.5']['over'], 2), $block);   // fair odds on the unrounded probability
        $this->assertStringContainsString('data-testid="fouls-limited-history"', $block);       // only 2 matches per team
        $this->assertStringContainsString('data-team="home"><td class="text-start ps-3">Napoli</td>', $block);
    }

    public function test_F_limited_history_shows_the_number_of_matches_and_a_note(): void
    {
        $match = $this->match();
        $this->fakeService($this->availableResult(['matches_10' => 3], ['matches_10' => 8]), 1);

        $block = $this->block($this->get(route('matches.show', $match))->assertOk()->getContent());
        $this->assertStringContainsString('data-testid="fouls-limited-history"', $block);
        $this->assertMatchesRegularExpression('/data-team="home">.*?>3</s', $block);
        $this->assertMatchesRegularExpression('/data-team="away">.*?>8</s', $block);
        $this->assertStringContainsString('data-fouls="home">11,4<', $block);                  // model output untouched by the note
    }
}
