<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Country;
use App\Models\FootballMatch;
use App\Models\Season;
use App\Models\Team;
use App\Services\Prediction\CandidateModelService;
use App\Services\Prediction\MatchPredictionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pre-match page: size and scope of the samples behind the statistics are explicit (match 12031 audit),
 * and a fallback 1X2 estimate is flagged. No statistic or probability is changed.
 */
class MatchPageSampleTransparencyTest extends TestCase
{
    use RefreshDatabase;

    private FootballMatch $match;
    private Competition $c;
    private Season $s;
    private Team $home;
    private Team $away;
    private Team $other;

    protected function tearDown(): void
    {
        \Carbon\Carbon::setTestNow();
        \Carbon\CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        // The fixture kickoff (2026-11-05) must be in the FUTURE for the page to build the pre-match prediction block
        // (PublicMatchPredictionService::isPreMatch requires kickoff_at->isFuture()). Without a frozen clock this test silently
        // rots once the real date passes the hard-coded kickoff (Step 146: it failed from 2026-11-05 on, not because of the page).
        \Carbon\Carbon::setTestNow('2026-11-01 12:00:00');
        \Carbon\CarbonImmutable::setTestNow('2026-11-01 12:00:00');
        $country = Country::create(['name' => 'Europe', 'code' => 'EU']);
        $this->c = Competition::create(['name' => 'UEFA Europa League', 'slug' => 'uefa-europa-league', 'country_id' => $country->id]);
        $this->s = Season::create(['competition_id' => $this->c->id, 'name' => '2026/27', 'year_start' => 2026, 'year_end' => 2027]);
        $this->home = Team::create(['name' => 'AC Milan', 'country_id' => $country->id]);
        $this->away = Team::create(['name' => 'Ferencvarosi TC', 'country_id' => $country->id]);
        $this->other = Team::create(['name' => 'Other FC', 'country_id' => $country->id]);

        $this->played($this->home, $this->other, '2026-10-22 19:00:00', 'League Stage - 3');
        $this->played($this->other, $this->away, '2026-07-09 18:00:00', '1st Qualifying Round');
        $this->played($this->away, $this->other, '2026-07-16 18:00:00', '1st Qualifying Round');
        $this->played($this->away, $this->other, '2026-10-15 19:00:00', 'League Stage - 2');

        $this->match = FootballMatch::create([
            'competition_id' => $this->c->id, 'season_id' => $this->s->id, 'home_team_id' => $this->home->id, 'away_team_id' => $this->away->id,
            'kickoff_at' => '2026-11-05 17:45:00', 'status' => 'scheduled', 'round' => 'League Stage - 4',
        ]);
    }

    private function played(Team $h, Team $a, string $at, string $round): void
    {
        FootballMatch::create([
            'competition_id' => $this->c->id, 'season_id' => $this->s->id, 'home_team_id' => $h->id, 'away_team_id' => $a->id,
            'kickoff_at' => $at, 'status' => 'finished', 'round' => $round, 'home_score_ft' => 1, 'away_score_ft' => 0,
        ]);
    }

    private function mockPrediction(bool $candidate): void
    {
        $full59 = ['lambda_home' => 1.69, 'lambda_away' => 1.44, 'probability_home' => 0.437, 'probability_draw' => 0.235, 'probability_away' => 0.328];
        $pred = $this->createMock(MatchPredictionService::class);
        $pred->method('predictWithDebug')->willReturn($full59 + [
            'match_id' => $this->match->id, 'model_version' => '1.0.0', 'feature_set_version' => 'core_v1', 'feature_count' => 59,
            'null_count' => 0, 'features' => array_fill_keys(array_map(fn ($i) => "core_feature_{$i}", range(1, 59)), 1.0),
            'timing_agg_ms' => 1.0, 'timing_inf_ms' => 0.1, 'timing_total_ms' => 1.1,
        ]);
        $this->app->instance(MatchPredictionService::class, $pred);

        $v2 = $candidate ? ['lambda_home' => 1.77, 'lambda_away' => 1.27, 'lambda3' => 0.15, 'probability_home' => 0.49, 'probability_draw' => 0.25, 'probability_away' => 0.26] : null;
        $old = ['lambda_home' => 1.3, 'lambda_away' => 1.1, 'probability_home' => 0.40, 'probability_draw' => 0.30, 'probability_away' => 0.30];
        $inputs = ['structural_home' => 1.0, 'structural_away' => 1.0, 'structural_gap' => 0.0];
        $cand = $this->createMock(CandidateModelService::class);
        $cand->method('compare')->willReturn([
            'full59' => $full59, 'no_e9' => $old, 'no_e9_no_e10' => $old, 'candidate40' => $old,
            'candidate40_robust_bp' => $old + ['lambda3' => 0.15], 'candidate44_bp' => $old + ['lambda3' => 0.15],
            'candidate48_structural' => $v2, 'candidate48_structural_inputs' => $v2 ? $inputs : null,
            'candidate47_structural_log' => $v2, 'candidate47_structural_log_inputs' => $v2 ? $inputs : null,
            'no_e9_available' => true, 'no_e10_available' => true, 'candidate40_available' => true,
            'candidate40_robust_bp_available' => true, 'candidate44_bp_available' => true,
            'candidate48_structural_available' => $v2 !== null, 'candidate47_structural_log_available' => $v2 !== null,
        ]);
        $this->app->instance(CandidateModelService::class, $cand);
    }

    public function test_uefa_league_stage_season_blocks_use_only_same_phase_matches(): void
    {
        $this->mockPrediction(true);

        $r = $this->get(route('matches.show', $this->match));

        $r->assertOk();
        $s = $r->viewData('scopes');
        // Ferencvarosi: the 2 qualifying-round matches are excluded from the seasonal comparison (1 league-stage match left)
        $this->assertSame(1, $s['competition']['season']['home']['summary']['matches_played']);
        $this->assertSame(1, $s['competition']['season']['away']['summary']['matches_played']);
        $this->assertSame(3, $s['total']['season']['away']['summary']['matches_played']);
        // no system text about samples/phases on the public page
        $r->assertDontSee('stessa fase di questa partita');
        $r->assertDontSee('data-testid="season-sample-note-competition"', false);
        $r->assertSee('in 1 partita', false);
    }

    public function test_recent_matches_list_follows_scope_with_phase_opponent_date_score_and_popover(): void
    {
        $this->mockPrediction(true);
        // a match AFTER the kickoff and a non-final one must never appear
        $this->played($this->away, $this->other, '2026-11-20 19:00:00', 'League Stage - 5');
        FootballMatch::create([
            'competition_id' => $this->c->id, 'season_id' => $this->s->id, 'home_team_id' => $this->away->id, 'away_team_id' => $this->other->id,
            'kickoff_at' => '2026-10-29 19:00:00', 'status' => 'scheduled', 'round' => 'League Stage - 4',
        ]);

        $r = $this->get(route('matches.show', $this->match));

        $r->assertSee('data-testid="recent-matches-total"', false);
        $r->assertSee('data-testid="recent-matches-competition"', false);
        $s = $r->viewData('scopes');
        // Totale: every competition/phase; Competizione: same phase (League Stage) only
        $total = $s['total']['recent']['away'];
        $this->assertSame(['qualification', 'qualification', 'league_stage'], array_column($total, 'phase'));
        $this->assertSame(['09/07/2026', '16/07/2026', '15/10/2026'], array_map(fn ($u) => $u['date']->format('d/m/Y'), $total));
        $this->assertSame('Other FC', $total[0]['opponent']);
        $this->assertSame('T', $total[0]['venue']);          // 09/07: Other FC - Ferencvarosi (away)
        $this->assertSame('C', $total[1]['venue']);
        $this->assertSame(['league_stage'], array_column($s['competition']['recent']['away'], 'phase'));
        $this->assertCount(1, $s['total']['recent']['home']);
        $r->assertSee('Qualificazioni / Play-off');
        // match card on the form pills: verdict, teams, score, date; competition + phase and venue in the footer; focusable for touch
        $r->assertSee('aria-label="Sconfitta: Other FC 1-0 Ferencvarosi TC, 09/07/2026" data-ftip="cs"', false);
        $r->assertSee('UEFA Europa League · Qualificazioni / Play-off · In trasferta', false);
        $r->assertSee('data-testid="recent-total-away"', false);
        $r->assertDontSee('20/11/2026');
        $r->assertDontSee('29/10/2026');
    }

    public function test_domestic_match_keeps_full_season_set_and_has_no_uefa_blocks_and_form_tooltips(): void
    {
        $this->c->update(['slug' => 'bundesliga']);
        config(['api-football.core_leagues' => [78 => 'bundesliga']]);
        $this->mockPrediction(true);

        $r = $this->get(route('matches.show', $this->match));

        $r->assertOk();
        $r->assertDontSee('data-testid="uefa-form"', false);
        $r->assertDontSee('tutte le fasi disputate');
        $this->assertSame(3, $r->viewData('scopes')['competition']['season']['away']['summary']['matches_played']);   // unfiltered
        // Team History form badges carry the match as tooltip (oldest first)
        $html = $r->getContent();
        $this->assertMatchesRegularExpression('#aria-label="[^"]*AC Milan[^"]*, 22/10/2026" data-ftip="cs"#u', $html);
        $this->assertMatchesRegularExpression('#rb-ftip__team is-mine">(?:(?!</span></span>).)*<span>AC Milan</span>#su', $html);   // the analysed team is highlighted inside the card
        $r->assertSee('UEFA Europa League · In casa', false);
        $r->assertDontSee('data-testid="th-form-details"', false);   // domestic: Team History form stays the main (visible) form
    }

    public function test_uefa_phase_classification(): void
    {
        foreach (['1st Qualifying Round', '2nd Qualifying Round', '3rd Qualifying Round', 'Play-offs', 'Playoff round'] as $r) {
            $this->assertSame('qualification', \App\Services\Analytics\UefaPhase::fromRound($r), $r);
        }
        $this->assertSame('league_stage', \App\Services\Analytics\UefaPhase::fromRound('League Stage - 4'));
        foreach (['Knockout Round Play-offs', 'Round of 32', 'Round of 16', 'Quarter-finals', 'Semi-finals', 'Final'] as $r) {
            $this->assertSame('knockout', \App\Services\Analytics\UefaPhase::fromRound($r), $r);
        }
        $this->assertNull(\App\Services\Analytics\UefaPhase::fromRound(null));
        $this->assertNull(\App\Services\Analytics\UefaPhase::fromRound('Regular Season - 3'));
    }

    public function test_form_block_flags_reduced_sample_with_actual_size(): void
    {
        $this->mockPrediction(true);

        $r = $this->get(route('matches.show', $this->match));

        // fewer than 10 matches: the form window is titled with and shows the matches available, scored out of their maximum, no sample note
        $r->assertDontSee('data-testid="form-sample-note-home"', false);
        $r->assertDontSee('campione ridotto');
        $r->assertDontSee('Campione:');
        $this->assertCount(3, $r->viewData('scopes')['total']['tooltips']['away']['last10']);
        $r->assertSee('/9 punti', false);   // Ferencvarosi, 3 matches
        $r->assertSee('<span>Ultime 3</span>', false);
        // pills newest first, like the list under them
        $html = $r->getContent();
        $pills = substr($html, strpos($html, 'data-testid="recent-matches-total"'));
        $pills = substr($pills, strpos($pills, 'rb-cs-form--away'));
        $this->assertLessThan(strpos($pills, '09/07/2026" data-ftip="cs"'), strpos($pills, '15/10/2026" data-ftip="cs"'));
    }

    public function test_scope_selector_exposes_totale_and_competizione_with_their_own_samples(): void
    {
        $this->mockPrediction(true);

        $r = $this->get(route('matches.show', $this->match));

        $r->assertSee('data-testid="scope-selector"', false);
        $r->assertSee('id="scope-total"', false);
        $r->assertSee('id="scope-competition"', false);
        $s = $r->viewData('scopes');
        // Totale: every competition/phase of the season in the DB; Competizione: only the same phase (League Stage)
        $this->assertSame(1, $s['total']['sample']['season']['home']['n']);
        $this->assertSame(3, $s['total']['sample']['season']['away']['n']);
        $this->assertSame(1, $s['competition']['sample']['season']['away']['n']);
        $r->assertSee('Tutte le partite', false);
        $r->assertSee('Solo UEFA Europa League', false);
        $r->assertDontSee('presenti nel database');
        $r->assertSee('in 3 partite', false);   // Ferencvarosi, every match
        $r->assertSee('in 1 partita', false);   // Ferencvarosi, League Stage only
    }

    public function test_total_scope_flags_missing_national_league_only_for_the_uncovered_team(): void
    {
        $this->mockPrediction(true);
        $country = Country::first();
        $bl = Competition::create(['name' => 'Serie A', 'slug' => 'serie-a', 'country_id' => $country->id]);
        $bs = Season::create(['competition_id' => $bl->id, 'name' => '2026/27', 'year_start' => 2026, 'year_end' => 2027]);
        FootballMatch::create([
            'competition_id' => $bl->id, 'season_id' => $bs->id, 'home_team_id' => $this->home->id, 'away_team_id' => $this->other->id,
            'kickoff_at' => '2026-10-25 18:00:00', 'status' => 'finished', 'round' => 'Regular Season - 9', 'home_score_ft' => 2, 'away_score_ft' => 2,
        ]);
        config(['api-football.core_leagues' => [135 => 'serie-a']]);

        $r = $this->get(route('matches.show', $this->match));

        // coverage is still computed, but no system note about the database is shown on the public page
        $this->assertTrue($r->viewData('scopes')['total']['covered']['home']);    // AC Milan: Serie A is in the DB
        $this->assertFalse($r->viewData('scopes')['total']['covered']['away']);   // Ferencvarosi: national league missing
        $r->assertDontSee('data-testid="coverage-note-away"', false);
        $r->assertDontSee('Copertura parziale');
        // the Serie A match counts in Milan's Totale (2 matches), not in its Competizione (1)
        $s = $r->viewData('scopes');
        $this->assertSame(2, $s['total']['sample']['season']['home']['n']);
        $this->assertSame(1, $s['competition']['sample']['season']['home']['n']);
        $r->assertSee('AC Milan 2-2 Other FC, 25/10/2026" data-ftip="cs"', false);   // match card: teams, score, date
        $r->assertSee('Serie A · In casa', false);                                    // ... competition and venue
    }

    public function test_results_only_league_match_appears_in_totale_but_not_in_competizione(): void
    {
        $this->mockPrediction(true);
        $hun = Competition::create(['name' => 'NB I', 'slug' => 'hungary-nb-i', 'country_id' => Country::first()->id]);
        $hs = Season::create(['competition_id' => $hun->id, 'name' => '2026/27', 'year_start' => 2026, 'year_end' => 2027]);
        FootballMatch::create([
            'competition_id' => $hun->id, 'season_id' => $hs->id, 'home_team_id' => $this->away->id, 'away_team_id' => $this->other->id,
            'kickoff_at' => '2026-10-25 17:00:00', 'status' => 'finished', 'round' => 'Regular Season - 12', 'home_score_ft' => 3, 'away_score_ft' => 0,
        ]);
        config(['api-football.results_only_competitions' => [271 => 'hungary-nb-i']]);

        $r = $this->get(route('matches.show', $this->match));

        $s = $r->viewData('scopes');
        $this->assertSame(4, $s['total']['sample']['season']['away']['n']);        // 3 UEFA + the Hungarian league match
        $this->assertSame(1, $s['competition']['sample']['season']['away']['n']);  // League Stage only: unchanged
        $this->assertContains('NB I', array_column($s['total']['recent']['away'], 'competition'));
        $this->assertNotContains('NB I', array_column($s['competition']['recent']['away'], 'competition'));
        $r->assertSee('NB I · In casa', false);
        // the imported national league now covers the team: no "Copertura parziale" note for it
        $this->assertTrue($s['total']['covered']['away']);
        $r->assertDontSee('data-testid="coverage-note-away"', false);
    }

    public function test_points_only_inside_one_league_table_otherwise_share_of_wins(): void
    {
        $this->mockPrediction(true);
        config(['api-football.core_leagues' => [135 => 'serie-a']]);
        $showPoints = fn () => $this->get(route('matches.show', $this->match))->viewData('scopes')['competition']['show_points'];

        $r = $this->get(route('matches.show', $this->match));
        $this->assertFalse($r->viewData('scopes')['total']['show_points']);   // competitions mixed together
        $this->assertTrue($r->viewData('scopes')['competition']['show_points']);   // UEFA league stage
        $r->assertSee('>67%</b><span>vittorie<small>in 3 partite', false);   // Ferencvarosi: 2 wins out of 3
        $r->assertSee('>3</b><span>punti<small>in 1 partita', false);

        $this->match->update(['round' => 'Round of 16']);
        $this->assertFalse($showPoints());
        $this->c->update(['slug' => 'coppa-italia']);
        $this->assertFalse($showPoints());
        $this->c->update(['slug' => 'serie-a']);
        $this->assertTrue($showPoints());
    }

    public function test_unavailable_statistics_are_not_replaced_by_zero(): void
    {
        $this->mockPrediction(true);

        $html = $this->get(route('matches.show', $this->match))->getContent();

        // no match_statistics in the fixture: the shots/corners/cards rows are left out (never shown as 0,00)
        $this->assertStringNotContainsString('Tiri e calci d&#039;angolo', $html);
        $this->assertDoesNotMatchRegularExpression('#Tiri</span></td>\s*<td[^>]*>0,00#', $html);
        $this->assertStringContainsString('Gol (a partita)', $html);
    }

    public function test_fallback_estimate_shows_no_system_text(): void
    {
        $this->mockPrediction(false);

        $this->get(route('matches.show', $this->match))
            ->assertDontSee('public-prediction-fallback-note', false)
            ->assertDontSee('modello di riserva')
            ->assertDontSee('Affidabilità', false);
    }

    public function test_candidate_estimate_is_not_flagged(): void
    {
        $this->c->update(['slug' => 'bundesliga']);   // UEFA club competitions use the artifact-based profile; domestic uses the mocked Candidate47
        $this->mockPrediction(true);

        $this->get(route('matches.show', $this->match))
            ->assertDontSee('public-prediction-fallback-note', false);
    }
}
