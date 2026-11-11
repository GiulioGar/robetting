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
use App\Services\Prediction\Yellows\YellowsModelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Step 121 — "Analisi cartellini gialli (sperimentale)" on the public match page.
 *
 *  A. available            → expected yellows, 5 total + 3x4 team Over/Under (22 probabilities) with fair odds on the UNROUNDED probabilities, history from the service
 *  B. available=false      → discreet "dati insufficienti" note, no numbers
 *  C. unsupported league   → section hidden
 *  D. finished match       → section hidden and the service is never called
 *  E. real service + data  → the page shows exactly what YellowsModelService computes
 *  F. limited history      → the number of valid matches is visible together with a limited-history note
 *  G. service error        → the page still renders (200) with the discreet note, the exception is reported, nothing else breaks
 *  H. missing history      → n.d., never 0
 */
class MatchPageYellowsAnalysisTest extends TestCase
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

    private function fakeService(array|\Throwable $result, int $calls): void
    {
        $mock = $this->createMock(YellowsModelService::class);
        $method = $mock->expects($this->exactly($calls))->method('predictForMatch');
        $result instanceof \Throwable ? $method->willThrowException($result) : $method->willReturn($result);
        $this->app->instance(YellowsModelService::class, $mock);
    }

    private function availableResult(array $homeOverrides = [], array $awayOverrides = [], array $lineOverrides = []): array
    {
        $mk = fn (float $under) => ['over' => 1 - $under, 'under' => $under];
        $team = fn (array $o) => array_merge(['received_5' => 1.8, 'provoked_5' => 2.2, 'matches_5' => 5, 'received_10' => 2.1, 'provoked_10' => 1.9, 'matches_10' => 9,
            'fouls_committed_5' => 11.4, 'fouls_suffered_5' => 12.6, 'fouls_matches_5' => 5, 'fouls_committed_10' => 12.1, 'fouls_suffered_10' => 11.3, 'fouls_matches_10' => 9,
            'excluded_10' => ['disputed' => 0, 'missing' => 0]], $o);

        return [
            'available' => true, 'model_key' => 'yellows_binomial', 'model_version' => '1.0.0', 'status' => 'experimental',
            'history' => ['home_team' => $team($homeOverrides), 'away_team' => $team(array_merge(['received_5' => null, 'provoked_5' => null, 'matches_5' => 0,
                'received_10' => 2.4, 'provoked_10' => 1.7, 'matches_10' => 7, 'fouls_matches_10' => 7], $awayOverrides)),
                'league' => ['home_mean' => 1.84, 'away_mean' => 2.16, 'matches' => 41]],
            'mu_home' => 1.83, 'mu_away' => 2.07, 'expected_total' => 3.9,
            'team_lines' => [
                'home' => ['1.5' => $mk(0.40), '2.5' => $mk(0.70), '3.5' => $mk(0.90)],
                'away' => ['1.5' => $mk(0.25), '2.5' => $mk(0.50), '3.5' => $mk(0.80)],
            ],
            'total_lines' => array_merge(['2.5' => $mk(0.125), '3.5' => $mk(0.25), '4.5' => $mk(0.40), '5.5' => $mk(0.60), '6.5' => $mk(0.80)], $lineOverrides),
        ];
    }

    private function block(string $html): string
    {
        $block = substr($html, strpos($html, 'data-testid="yellows-analysis"'));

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
        $this->assertEquals($this->availableResult(), $response->viewData('yellowsAnalysis'));

        $block = $this->block($response->getContent());
        $this->assertStringContainsString('Analisi cartellini gialli', $block);
        $this->assertStringContainsString('Sperimentale', $block);
        $this->assertStringContainsString('data-yellows="home">1,8<', $block);
        $this->assertStringContainsString('data-yellows="away">2,1<', $block);
        $this->assertStringContainsString('data-yellows="total">3,9<', $block);
        // total lines: 5 lines x (over, under); fair odds = 1 / unrounded probability (1 / 0.875 = 1.14, 1 / 0.125 = 8.00)
        $total = $this->slice($block, 'data-testid="yellows-total-over-under"', 'data-testid="yellows-team-lines"');
        $this->assertSame(5, substr_count($total, '<tr data-line='));
        $this->assertSame(10, substr_count($total, 'data-fair-odds'));
        $this->assertMatchesRegularExpression('/data-line="2\.5">.*?87\.5%.*?q\. equa 1\.14.*?12\.5%.*?q\. equa 8\.00/s', $total);
        $this->assertMatchesRegularExpression('/data-line="6\.5">.*?20\.0%.*?q\. equa 5\.00.*?80\.0%.*?q\. equa 1\.25/s', $total);
        // per-team lines: 3 lines x (home over/under, away over/under) = 12 probabilities
        $teams = $this->slice($block, 'data-testid="yellows-team-lines"', 'data-testid="yellows-history"');
        $this->assertSame(3, substr_count($teams, '<tr data-line='));
        $this->assertSame(12, substr_count($teams, 'data-fair-odds'));
        $this->assertMatchesRegularExpression('/data-line="1\.5">.*?data-yellows-side="home" data-yellows-dir="over">60\.0%.*?q\. equa 1\.67.*?data-yellows-side="away" data-yellows-dir="under">25\.0%.*?q\. equa 4\.00/s', $teams);
        $this->assertMatchesRegularExpression('/data-line="3\.5">.*?data-yellows-side="home" data-yellows-dir="over">10\.0%.*?q\. equa 10\.00/s', $teams);
        $this->assertSame(22, substr_count($total . $teams, 'data-fair-odds'));                  // 10 total + 12 individual probabilities, each with its fair odds
        // history from the service: received / provoked / fouls, 5 and 10 windows, valid-match counts; a missing average is n.d., never 0
        $history = $this->slice($block, 'data-testid="yellows-history"', 'data-testid="yellows-league-mean"');
        $this->assertStringContainsString('Gialli provocati', $history);
        $this->assertMatchesRegularExpression('/data-team="home" data-window="5">.*?<td>1,8<\/td><td>2,2<\/td><td>5<\/td><td>11,4<\/td><td>12,6<\/td><td class="pe-3">5<\/td>/s', $history);
        $this->assertMatchesRegularExpression('/data-team="home" data-window="10">.*?<td>2,1<\/td><td>1,9<\/td><td>9<\/td><td>12,1<\/td><td>11,3<\/td><td class="pe-3">9<\/td>/s', $history);
        $this->assertMatchesRegularExpression('/data-team="away" data-window="5">.*?<td>n\.d\.<\/td><td>n\.d\.<\/td><td>0<\/td>/s', $history);
        $this->assertStringContainsString('(partite con gialli validi: 41): casa 1,8, trasferta 2,2.', $block);
        // notes: player yellows only; fair odds are not bookmaker odds; no advice wording; no limited-history / exclusion note here
        $this->assertStringContainsString('gialli attribuiti ai giocatori', $block);
        $this->assertStringContainsString('esclusi cartellini allo staff, rossi e punti ammonizione', $block);
        $this->assertStringContainsString('non sono quote bookmaker', $block);
        $this->assertStringNotContainsStringIgnoringCase('scommess', $block);
        $this->assertStringNotContainsStringIgnoringCase('consigl', $block);
        $this->assertStringNotContainsString('data-testid="yellows-limited-history"', $block);   // 9 and 7 valid matches -> not limited
        $this->assertStringNotContainsString('data-testid="yellows-excluded"', $block);
    }

    public function test_probabilities_and_fair_odds_use_unrounded_values(): void
    {
        $match = $this->match();
        // over 0.123456 shows 12.3% but its fair odds are 1 / 0.123456 = 8.10 (not 1 / 0.123 = 8.13); under 0.876544 -> 1.14
        $this->fakeService($this->availableResult([], [], ['2.5' => ['over' => 0.123456, 'under' => 0.876544]]), 1);

        $block = $this->block($this->get(route('matches.show', $match))->assertOk()->getContent());
        $total = $this->slice($block, 'data-testid="yellows-total-over-under"', 'data-testid="yellows-team-lines"');
        $this->assertMatchesRegularExpression('/data-line="2\.5">.*?12\.3%.*?q\. equa ' . preg_quote(number_format(1 / 0.123456, 2), '/') . '.*?87\.7%.*?q\. equa ' . preg_quote(number_format(1 / 0.876544, 2), '/') . '/s', $total);
        $this->assertSame('8.10', number_format(1 / 0.123456, 2));
        $this->assertNotSame('8.13', number_format(1 / 0.123456, 2));
    }

    public function test_B_unavailable_shows_a_discreet_message_and_no_numbers(): void
    {
        $match = $this->match();
        $this->fakeService(['available' => false, 'reason' => 'insufficient_yellows_history'], 1);

        $response = $this->get(route('matches.show', $match));
        $response->assertOk();
        $response->assertSee('data-testid="yellows-unavailable"', false);
        $response->assertSee('Dati insufficienti per l\'analisi dei cartellini gialli', false);
        $response->assertDontSee('data-testid="yellows-total-over-under"', false);
        $response->assertDontSee('data-testid="yellows-team-lines"', false);
        $response->assertDontSee('data-testid="yellows-history"', false);
        $this->assertStringNotContainsString('q. equa', $this->block($response->getContent()));
    }

    public function test_C_unsupported_competition_hides_the_section(): void
    {
        $match = $this->match();
        $this->fakeService(['available' => false, 'reason' => 'competition_not_supported'], 1);

        $response = $this->get(route('matches.show', $match));
        $response->assertOk();
        $this->assertNull($response->viewData('yellowsAnalysis'));
        $response->assertDontSee('data-testid="yellows-analysis"', false);
    }

    public function test_D_finished_match_hides_the_section_and_never_calls_the_service(): void
    {
        $match = $this->match('finished', false);
        $this->fakeService($this->availableResult(), 0);

        $response = $this->get(route('matches.show', $match));
        $response->assertOk();
        $this->assertNull($response->viewData('yellowsAnalysis'));
        $response->assertDontSee('data-testid="yellows-analysis"', false);
    }

    public function test_E_real_service_output_is_what_the_page_shows(): void
    {
        foreach ([[$this->home, $this->other, [2, 1], [12, 9]], [$this->other, $this->home, [1, 3], [10, 15]], [$this->away, $this->other, [2, 2], [13, 11]],
            [$this->other, $this->away, [0, 3], [9, 14]]] as $i => [$h, $a, $y, $f]) {
            $m = FootballMatch::create(['competition_id' => $this->competition->id, 'season_id' => $this->season->id, 'home_team_id' => $h->id,
                'away_team_id' => $a->id, 'kickoff_at' => now()->subDays(20 - $i), 'status' => 'finished', 'home_score_ft' => 1, 'away_score_ft' => 0]);
            MatchStatistic::create(['match_id' => $m->id, 'data_source_id' => $this->ds->id, 'home_yellow_cards' => $y[0], 'away_yellow_cards' => $y[1],
                'home_fouls' => $f[0], 'away_fouls' => $f[1]]);
        }
        $match = $this->match();

        $response = $this->get(route('matches.show', $match));
        $response->assertOk();
        $shown = $response->viewData('yellowsAnalysis');
        $expected = (new YellowsModelService())->predictForMatch($match->fresh('competition'));

        $this->assertTrue($shown['available']);
        $this->assertEqualsWithDelta($expected['mu_home'], $shown['mu_home'], 1e-12);
        $this->assertEqualsWithDelta($expected['total_lines']['3.5']['over'], $shown['total_lines']['3.5']['over'], 1e-12);
        $block = $this->block($response->getContent());
        $this->assertStringContainsString('data-yellows="total">' . number_format($expected['expected_total'], 1, ',', '') . '<', $block);
        $this->assertStringContainsString(number_format($expected['total_lines']['3.5']['over'] * 100, 1) . '%', $block);
        $this->assertStringContainsString('q. equa ' . number_format(1 / $expected['total_lines']['3.5']['over'], 2), $block);   // fair odds on the unrounded probability
        $this->assertStringContainsString('data-testid="yellows-limited-history"', $block);                                    // only 2 valid matches per team
        $this->assertStringContainsString('data-team="home" data-window="10"><td class="text-start ps-3">Napoli</td>', $block);
    }

    public function test_F_limited_history_shows_the_number_of_matches_and_a_note(): void
    {
        $match = $this->match();
        $this->fakeService($this->availableResult(['matches_10' => 3, 'excluded_10' => ['disputed' => 1, 'missing' => 2]], ['matches_10' => 8]), 1);

        $block = $this->block($this->get(route('matches.show', $match))->assertOk()->getContent());
        $this->assertStringContainsString('data-testid="yellows-limited-history"', $block);
        $this->assertMatchesRegularExpression('/data-team="home" data-window="10">.*?<td>3<\/td>/s', $block);
        $this->assertMatchesRegularExpression('/data-team="away" data-window="10">.*?<td>8<\/td>/s', $block);
        $this->assertStringContainsString('3 partite sono escluse', $block);                      // 1 disputed + 2 missing in the home window
        $this->assertStringContainsString('data-yellows="home">1,8<', $block);                      // model output untouched by the notes
    }

    public function test_G_service_error_keeps_the_page_working(): void
    {
        $match = $this->match();
        $this->fakeService(new RuntimeException('boom'), 1);

        $response = $this->get(route('matches.show', $match));
        $response->assertOk();
        $this->assertSame(['available' => false, 'reason' => 'error'], $response->viewData('yellowsAnalysis'));
        $response->assertSee('data-testid="yellows-unavailable"', false);
        $this->assertStringNotContainsString('q. equa', $this->block($response->getContent()));
        $response->assertSee('Quote bookmaker');                                                   // the rest of the page is still rendered
    }

    public function test_H_missing_history_is_shown_as_nd_never_as_zero(): void
    {
        $match = $this->match();
        $this->fakeService($this->availableResult(['received_5' => null, 'provoked_5' => null, 'received_10' => null, 'provoked_10' => null, 'matches_5' => 0, 'matches_10' => 1,
            'fouls_committed_5' => null, 'fouls_suffered_5' => null, 'fouls_matches_5' => 0]), 1);

        $block = $this->block($this->get(route('matches.show', $match))->assertOk()->getContent());
        $history = $this->slice($block, 'data-testid="yellows-history"', 'data-testid="yellows-league-mean"');
        $this->assertMatchesRegularExpression('/data-team="home" data-window="5">.*?<td>n\.d\.<\/td><td>n\.d\.<\/td><td>0<\/td><td>n\.d\.<\/td><td>n\.d\.<\/td><td class="pe-3">0<\/td>/s', $history);
        $this->assertStringNotContainsString('0,0', $history);
    }
}
