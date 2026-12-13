<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Country;
use App\Models\DataSource;
use App\Models\FootballMatch;
use App\Models\MatchEvent;
use App\Models\MatchStatistic;
use App\Models\MatchStatPreview;
use App\Models\Prediction;
use App\Models\Season;
use App\Models\Team;
use Carbon\Carbon;
use Database\Seeders\ApiFootballDataSourceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** UI/UX phase 5.4 - finished cards: central result + one statistical panel with the REAL total of the selected market, no probabilities. DB only. */
class HomeFinishedCardTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-11-28';

    private Country $country;
    private Team $a;
    private Team $b;
    private DataSource $ds;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-29 12:00:00', 'Europe/Rome'));
        $this->seed(ApiFootballDataSourceSeeder::class);
        $this->ds = DataSource::where('slug', 'api-football')->firstOrFail();
        config(['imports.statistics_source_priority' => ['api-football']]);
        $this->country = Country::create(['name' => 'Italy', 'football_code' => 'IT']);
        $this->a = Team::create(['name' => 'Napoli', 'country_id' => $this->country->id]);
        $this->b = Team::create(['name' => 'Frosinone', 'country_id' => $this->country->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function match(string $slug = 'serie-a', string $status = 'finished', string $at = self::DAY . ' 18:00:00', ?int $hg = 2, ?int $ag = 1, ?Team $home = null, ?Team $away = null): FootballMatch
    {
        $comp = Competition::where('slug', $slug)->first() ?? Competition::create(['country_id' => $this->country->id, 'name' => $slug, 'slug' => $slug, 'format' => 'league', 'is_active' => true]);
        $season = Season::firstOrCreate(['competition_id' => $comp->id, 'year_start' => 2026], ['name' => '2026/27', 'year_end' => 2027]);

        return FootballMatch::create(['competition_id' => $comp->id, 'season_id' => $season->id, 'home_team_id' => ($home ?? $this->a)->id, 'away_team_id' => ($away ?? $this->b)->id,
            'kickoff_at' => Carbon::parse($at, 'Europe/Rome')->utc(), 'status' => $status, 'home_score_ft' => $status === 'finished' ? $hg : null, 'away_score_ft' => $status === 'finished' ? $ag : null]);
    }

    private function stat(FootballMatch $m, array $v): MatchStatistic
    {
        return MatchStatistic::create(['match_id' => $m->id, 'data_source_id' => $this->ds->id] + $v);
    }

    private function html(string $query = ''): string
    {
        return $this->get('/?date=' . self::DAY . ($query !== '' ? '&' . $query : ''))->assertOk()->getContent();
    }

    private function card(string $html, FootballMatch $m): string
    {
        $from = strpos($html, 'href="' . route('matches.show', $m) . '"');
        $this->assertNotFalse($from, 'card present');

        return substr($html, $from, strpos($html, '</a>', $from) - $from);
    }

    /** GOAL: real outcomes only (1X2 result, both teams to score, Over/Under at the selected threshold). */
    private function goalPanel(string $card): array
    {
        $this->assertStringContainsString('data-testid="home-final-market"', $card);
        $this->assertStringNotContainsString('home-final-total', $card, 'GOAL shows outcomes, not a total');
        preg_match('/data-testid="home-final-outcome">([^<]+)</', $card, $o);
        preg_match('/data-testid="home-final-btts">([^<]+)</', $card, $b);
        preg_match('/<small>U\/O ([\d.]+)<\/small><b data-testid="home-final-verdict"[^>]*>([^<]+)</', $card, $v);

        return ['outcome' => $o[1], 'btts' => $b[1], 'verdict' => $v[2] . ' ' . $v[1]];
    }

    /** Statistical families: total and its home/away split, never an Over/Under verdict. */
    private function statPanel(string $card): array
    {
        $this->assertStringContainsString('data-testid="home-final-market"', $card);
        $this->assertStringNotContainsString('home-final-verdict', $card, 'no Over/Under on the statistical families');
        preg_match('/data-testid="home-final-total">(\d+)</', $card, $t);
        preg_match('/data-testid="home-final-home"[^>]*>(\d+)</', $card, $h);
        preg_match('/data-testid="home-final-away"[^>]*>(\d+)</', $card, $a);

        return ['total' => (int) $t[1], 'home' => (int) $h[1], 'away' => (int) $a[1]];
    }

    public function test_result_block_and_goal_panel_use_the_final_score_and_the_selected_threshold(): void
    {
        $m = $this->match('serie-a', 'finished', self::DAY . ' 18:00:00', 3, 2);

        $card = $this->card($this->html(), $m);

        $this->assertStringContainsString('class="rb-result"', $card);
        $this->assertMatchesRegularExpression('/data-testid="home-score"><span class="rb-result__main"><span>3<\/span><span class="rb-result__sep" aria-hidden="true">–<\/span><span>2<\/span><\/span>/', $card);
        $this->assertStringContainsString('3 - 2', $card, 'screen-reader score');
        $this->assertSame(['outcome' => '1', 'btts' => 'Sì', 'verdict' => 'Over 2.5'], $this->goalPanel($card));
        $this->assertStringContainsString('aria-label="Esito 1, entrambe segnano sì, Over 2.5"', $card);
        $this->assertStringNotContainsString('Totale goal', $card, 'no total / home-away split on GOAL');
        $this->assertStringNotContainsString('rb-duel', $card);
        $this->assertStringContainsString('Esito reale rispetto alla soglia', $card, 'kept as tooltip');
        $this->assertDoesNotMatchRegularExpression('/vincent|corrett|azzeccat|sbagliat|pronostic/i', $card, 'real outcome, never a winning prediction');

        $under = $this->match('serie-a', 'finished', self::DAY . ' 20:45:00', 1, 0);
        $this->assertSame(['outcome' => '1', 'btts' => 'No', 'verdict' => 'Under 2.5'], $this->goalPanel($this->card($this->html(), $under)));
        $away = $this->match('serie-a', 'finished', self::DAY . ' 21:00:00', 0, 2);
        $this->assertSame(['outcome' => '2', 'btts' => 'No', 'verdict' => 'Under 2.5'], $this->goalPanel($this->card($this->html(), $away)));
        // another threshold changes only the Over/Under verdict
        $this->assertSame('Over 3.5', $this->goalPanel($this->card($this->html('soglia=3.5'), $m))['verdict']);
        $this->assertSame('Over 4.5', $this->goalPanel($this->card($this->html('soglia=4.5'), $m))['verdict']);
    }

    public function test_half_time_score_is_shown_small_under_the_result_only_when_both_values_exist(): void
    {
        $ht = $this->match('serie-a', 'finished', self::DAY . ' 12:00:00', 3, 2);
        $ht->update(['home_score_ht' => 1, 'away_score_ht' => 0]);
        $zero = $this->match('serie-a', 'finished', self::DAY . ' 13:00:00', 0, 0);
        $zero->update(['home_score_ht' => 0, 'away_score_ht' => 0]);          // an explicit 0-0 at half time is real data
        $half = $this->match('serie-a', 'finished', self::DAY . ' 14:00:00', 2, 1);
        $half->update(['home_score_ht' => 1, 'away_score_ht' => null]);       // one side missing: nothing shown, never a zero
        $none = $this->match('serie-a', 'finished', self::DAY . ' 15:00:00', 1, 0);

        $html = $this->html();

        $c = $this->card($html, $ht);
        $this->assertStringContainsString('<small class="rb-result__ht" data-testid="home-ht" aria-label="Primo tempo 1 a 0">1T 1–0</small>', $c);
        $this->assertLessThan(strpos($c, 'home-ht'), strpos($c, 'rb-result__main'), 'the half-time score sits below the result');
        $this->assertStringContainsString('1T 0–0', $this->card($html, $zero));
        $this->assertStringNotContainsString('home-ht', $this->card($html, $half));
        $this->assertStringNotContainsString('home-ht', $this->card($html, $none));
    }

    public function test_a_real_zero_zero_goal_match_is_a_draw_without_both_teams_scoring(): void
    {
        $m = $this->match('serie-a', 'finished', self::DAY . ' 18:00:00', 0, 0);

        $card = $this->card($this->html(), $m);

        $this->assertSame(['outcome' => 'X', 'btts' => 'No', 'verdict' => 'Under 2.5'], $this->goalPanel($card));
        $this->assertStringNotContainsString('NaN', $card);
    }

    public function test_statistical_markets_show_real_totals_and_an_explicit_zero_is_valid_while_null_is_not_zero(): void
    {
        $over = $this->match('serie-a', 'finished', self::DAY . ' 12:00:00');   $this->stat($over, ['home_corners' => 7, 'away_corners' => 5, 'home_shots_on_target' => 6, 'away_shots_on_target' => 2, 'home_fouls' => 12, 'away_fouls' => 14]);
        $zero = $this->match('serie-a', 'finished', self::DAY . ' 13:00:00');   $this->stat($zero, ['home_corners' => 0, 'away_corners' => 0, 'home_shots_on_target' => 0, 'away_shots_on_target' => 0, 'home_fouls' => 0, 'away_fouls' => 0]);
        $half = $this->match('serie-a', 'finished', self::DAY . ' 14:00:00');   $this->stat($half, ['home_corners' => 6, 'away_corners' => null, 'home_shots_on_target' => null, 'away_shots_on_target' => 4, 'home_fouls' => 9, 'away_fouls' => null]);
        $none = $this->match('serie-a', 'finished', self::DAY . ' 15:00:00');

        foreach (['corner' => [12, 7, 5], 'sot' => [8, 6, 2], 'falli' => [26, 12, 14]] as $key => [$total, $h, $a]) {
            $html = $this->html("mercato={$key}");
            $card = $this->card($html, $over);
            $this->assertSame(['total' => $total, 'home' => $h, 'away' => $a], $this->statPanel($card), $key);
            $this->assertStringNotContainsString('Over ', $card, "{$key}: no Over/Under on a finished statistical card");
            $this->assertStringNotContainsString('Under ', $card, "{$key}: no Over/Under on a finished statistical card");
            $this->assertStringContainsString('width: ' . number_format($h / $total * 100, 1, '.', '') . '%', $card, "{$key}: home share of the bar");

            $z = $this->card($html, $zero);   // explicit zeros are real data
            $this->assertSame(0, $this->statPanel($z)['total'], "{$key}: explicit 0+0 is valid");
            $this->assertStringContainsString('class="rb-duel is-empty"', $z);
            $this->assertStringNotContainsString('is-away', $z, 'no division by zero');
            $this->assertStringNotContainsString('is-home', $z, 'no division by zero');

            foreach ([$half, $none] as $m) {  // NULL on a side / no statistic: not available, never a zero
                $c = $this->card($html, $m);
                $this->assertStringContainsString('data-testid="home-final-na"', $c, "{$key} match {$m->id}");
                $this->assertStringContainsString('Dato non disponibile', $c);
                $this->assertStringNotContainsString('home-final-total', $c);
            }
            // the result block is untouched by a missing statistic
            $this->assertStringContainsString('class="rb-result"', $this->card($html, $none));
        }
    }

    public function test_yellows_follow_the_recorded_disputed_rule_and_never_show_contradicted_data(): void
    {
        $recorded = $this->match('serie-a', 'finished', self::DAY . ' 12:00:00');   $this->stat($recorded, ['home_yellow_cards' => 2, 'away_yellow_cards' => 3]);
        $zeroOk = $this->match('serie-a', 'finished', self::DAY . ' 13:00:00');     $this->stat($zeroOk, ['home_yellow_cards' => 0, 'away_yellow_cards' => 0]);   // explicit zeros, nothing contradicts them
        $disputed = $this->match('serie-a', 'finished', self::DAY . ' 14:00:00');   $this->stat($disputed, ['home_yellow_cards' => 0, 'away_yellow_cards' => 0]);   // ... but the events show a yellow card
        $disputed->forceFill(['events_fetched_at' => now()])->save();
        MatchEvent::create(['match_id' => $disputed->id, 'data_source_id' => $this->ds->id, 'event_type' => 'yellow_card', 'minute' => 30, 'player_external_id' => 'p1', 'player_name' => 'X', 'source_event_key' => 'k1']);
        $missing = $this->match('serie-a', 'finished', self::DAY . ' 15:00:00');    $this->stat($missing, ['home_yellow_cards' => null, 'away_yellow_cards' => null]);
        $inferred = $this->match('serie-a', 'finished', self::DAY . ' 16:00:00');   // NULL in the feed, 0-0 only INFERRED from corroborating evidence: not shown as a real value
        $this->stat($inferred, ['home_yellow_cards' => null, 'away_yellow_cards' => null, 'home_fouls' => 10, 'away_fouls' => 11,
            'raw_stats' => ['home' => ['Yellow Cards' => null], 'away' => ['Yellow Cards' => null]]]);
        $inferred->forceFill(['events_fetched_at' => now()])->save();
        MatchEvent::create(['match_id' => $inferred->id, 'data_source_id' => $this->ds->id, 'event_type' => 'goal', 'minute' => 10, 'player_external_id' => 'p2', 'player_name' => 'Y', 'source_event_key' => 'k2']);

        $html = $this->html('mercato=gialli');

        $this->assertSame(['total' => 5, 'home' => 2, 'away' => 3], $this->statPanel($this->card($html, $recorded)));
        $this->assertSame(0, $this->statPanel($this->card($html, $zeroOk))['total'], 'a recorded 0-0 is a real value');
        foreach ([$disputed, $missing, $inferred] as $m) {
            $c = $this->card($html, $m);
            $this->assertStringContainsString('data-testid="home-final-na"', $c, "match {$m->id}");
            $this->assertStringNotContainsString('home-final-total', $c);
        }
    }

    public function test_finished_cards_show_no_probability_label_or_flag_whatever_exists_in_the_database(): void
    {
        $m = $this->match('uefa-champions-league', 'finished', self::DAY . ' 21:00:00', 1, 1);
        $this->stat($m, ['home_corners' => 5, 'away_corners' => 4]);
        Prediction::create(['match_id' => $m->id, 'model_key' => 'candidate47_structural_log', 'purpose' => Prediction::PURPOSE_PUBLIC_LATEST, 'model_version' => '1', 'feature_set_version' => 'x',
            'generated_at' => $m->kickoff_at->copy()->subHour(), 'kickoff_at' => $m->kickoff_at, 'lambda_home' => 1.4, 'lambda_away' => 1.2, 'lambda3' => 0.1,
            'probability_home' => .45, 'probability_draw' => .3, 'probability_away' => .25, 'features_json' => ['a' => 1]]);
        MatchStatPreview::create(['match_id' => $m->id, 'family' => 'corner', 'status' => 'available', 'scope' => 'uefa_extended', 'generated_at' => $m->kickoff_at->copy()->subHours(2), 'kickoff_at' => $m->kickoff_at,
            'mu_home' => 5, 'mu_away' => 4, 'expected_total' => 9, 'lines_json' => ['total' => ['9.5' => ['over' => .4, 'under' => .6]]], 'meta_json' => ['features' => ['h_n10' => 1, 'a_n10' => 1]]]);

        foreach (['', 'mercato=corner'] as $q) {
            $html = $this->html($q);
            $card = $this->card($html, $m);
            foreach (['home-probs', 'home-market"', 'home-prematch', 'Pre-match', 'Sperimentale', 'Fuori campione', 'Storico limitato', '45%'] as $needle) {
                $this->assertStringNotContainsString($needle, $card, "{$q}: {$needle}");
            }
            $this->assertStringNotContainsString('data-testid="home-cols"', $html, 'a competition with only finished matches has no predictive header');
        }
    }

    public function test_the_real_panel_does_not_depend_on_a_prediction_and_works_for_the_national_leagues(): void
    {
        config(['api-football.results_only_competitions' => [88 => 'netherlands-eredivisie'], 'api-football.national_import.league_ids' => [88]]);
        $nat = $this->match('netherlands-eredivisie', 'finished', self::DAY . ' 16:00:00', 2, 2);
        $this->stat($nat, ['home_corners' => 3, 'away_corners' => 9]);

        $goal = $this->card($this->html(), $nat);
        $corner = $this->card($this->html('mercato=corner'), $nat);

        $this->assertSame(['outcome' => 'X', 'btts' => 'Sì', 'verdict' => 'Over 2.5'], $this->goalPanel($goal));
        $this->assertSame(['total' => 12, 'home' => 3, 'away' => 9], $this->statPanel($corner));
        $this->assertStringNotContainsString('Previsione non disponibile', $corner);
        $this->assertStringNotContainsString('Analisi partita', $corner);
    }

    public function test_a_finished_match_without_a_score_shows_dashes_and_an_unavailable_note_not_invented_values(): void
    {
        $m = $this->match('serie-a', 'finished', self::DAY . ' 18:00:00', null, null);

        $card = $this->card($this->html(), $m);

        $this->assertStringContainsString('rb-result rb-result--na', $card);
        $this->assertStringContainsString('data-testid="home-final-na"', $card);
        $this->assertStringNotContainsString('home-final-total', $card);
    }

    public function test_shared_header_only_appears_before_the_first_predictive_match_of_a_mixed_competition(): void
    {
        $fin = $this->match('serie-a', 'finished', self::DAY . ' 12:00:00');
        $sch = $this->match('serie-a', 'scheduled', self::DAY . ' 18:00:00', null, null);
        Prediction::create(['match_id' => $sch->id, 'model_key' => 'candidate47_structural_log', 'purpose' => Prediction::PURPOSE_PUBLIC_LATEST, 'model_version' => '1', 'feature_set_version' => 'x',
            'generated_at' => $sch->kickoff_at->copy()->subHour(), 'kickoff_at' => $sch->kickoff_at, 'lambda_home' => 1.4, 'lambda_away' => 1.2, 'lambda3' => 0.1,
            'probability_home' => .45, 'probability_draw' => .3, 'probability_away' => .25, 'features_json' => ['a' => 1]]);

        $html = $this->html();

        $this->assertSame(1, substr_count($html, 'data-testid="home-cols"'));
        $this->assertGreaterThan(strpos($html, route('matches.show', $fin)), strpos($html, 'data-testid="home-cols"'), 'the finished row (real data) comes first, the predictive header only before the first predictive row');
        $this->assertLessThan(strpos($html, route('matches.show', $sch)), strpos($html, 'data-testid="home-cols"'));
        $this->assertStringContainsString('data-testid="home-final-market"', $this->card($html, $fin));
        $this->assertStringContainsString('data-testid="home-probs"', $this->card($html, $sch));
    }

    public function test_real_data_costs_a_constant_number_of_queries_whatever_the_number_of_finished_matches(): void
    {
        $count = function (string $q) {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->html($q);
            $log = DB::getQueryLog();
            DB::disableQueryLog();

            return $log;
        };
        foreach ([0, 1] as $i) {
            $m = $this->match('serie-a', 'finished', self::DAY . " 1{$i}:00:00");
            $this->stat($m, ['home_corners' => 5, 'away_corners' => 4, 'home_yellow_cards' => 1, 'away_yellow_cards' => 2, 'home_shots_on_target' => 3, 'away_shots_on_target' => 4, 'home_fouls' => 9, 'away_fouls' => 8]);
        }
        $few = [];
        foreach (['goal', 'corner', 'sot', 'falli', 'gialli'] as $k) {
            $few[$k] = count($count("mercato={$k}"));
        }
        for ($i = 2; $i < 12; $i++) {
            $t = Team::create(['name' => "T{$i}", 'country_id' => $this->country->id]);
            $m = $this->match($i % 2 ? 'serie-a' : 'premier-league', 'finished', self::DAY . ' ' . (10 + $i) . ':00:00', 1, 0, $t, $this->b);
            $this->stat($m, ['home_corners' => 5, 'away_corners' => 4, 'home_yellow_cards' => 1, 'away_yellow_cards' => 2, 'home_shots_on_target' => 3, 'away_shots_on_target' => 4, 'home_fouls' => 9, 'away_fouls' => 8]);
        }
        foreach (['goal', 'corner', 'sot', 'falli', 'gialli'] as $k) {
            $log = $count("mercato={$k}");
            $this->assertSame($few[$k], count($log), "{$k}: same queries with 12 finished matches as with 2");
            $this->assertSame([], array_values(array_filter($log, fn ($q) => str_contains($q['query'], 'match_stat_previews'))), 'finished matches read no preview');
        }
    }

    public function test_team_names_never_wrap_and_teams_stay_stacked_with_their_scores(): void
    {
        $long = Team::create(['name' => 'Borussia Mönchengladbach', 'country_id' => $this->country->id]);
        $m = $this->match('bundesliga', 'live', self::DAY . ' 18:00:00', null, null, $long, $this->b);
        $m->update(['current_home_score' => 1, 'current_away_score' => 0, 'live_minute' => 33, 'live_status' => '1H']);

        $html = $this->html();
        $card = $this->card($html, $m);

        // whole name in the markup and in the title, so an ellipsis never hides it
        $this->assertStringContainsString('<span class="n" title="Borussia Mönchengladbach">Borussia Mönchengladbach</span>', $card);
        $this->assertStringNotContainsString('<wbr', $card);
        $this->assertStringContainsString('.rb-row__team span.n { min-width: 0; overflow: hidden; white-space: nowrap; text-overflow: ellipsis;', $html, 'a team name never wraps');
        // teams stay one under the other at every width: each score cell follows ITS team inside the single match grid (team, score, team, score)
        $this->assertStringNotContainsString('.rb-row__match { display: flex;', $html, 'no one-line match layout');
        $this->assertMatchesRegularExpression('/class="rb-row__match">\s*<div class="rb-row__team">.*?<\/div>\s*<div class="rb-row__sc is-live"[^>]*>1<\/div>\s*<div class="rb-row__team">.*?<\/div>\s*<div class="rb-row__sc is-live"[^>]*>0<\/div>/s', $card);
    }

    public function test_finished_cards_use_compact_outcome_and_total_blocks_on_a_fixed_teams_column(): void
    {
        $m = $this->match('serie-a', 'finished', self::DAY . ' 18:00:00', 3, 2);
        $this->stat($m, ['home_corners' => 6, 'away_corners' => 4]);

        $goal = $this->html();
        $this->assertMatchesRegularExpression('/class="rb-out"[^>]*>\s*<div class="rb-out__x12">.*?home-final-outcome.*?<div class="rb-out__goal">.*?home-final-btts.*?home-final-verdict/s', $this->card($goal, $m));
        $this->assertStringNotContainsString('rb-stat', $goal, 'the old total box is gone');

        $corner = $this->card($this->html('mercato=corner'), $m);
        // head-to-head: home value (leading, bold), home bar, centre badge with icon + total, away bar, away value
        $this->assertMatchesRegularExpression('/<b class="rb-duel__n is-lead" data-testid="home-final-home" title="Casa">6<\/b>\s*<span class="rb-duel__track rb-duel__track--home" aria-hidden="true"><i class="is-home" style="width: 60.0%"><\/i><\/span>\s*<span class="rb-duel__total" title="Totale corner"><svg[^>]*>.*?<\/svg><b data-testid="home-final-total">10<\/b><\/span>\s*<span class="rb-duel__track rb-duel__track--away" aria-hidden="true"><i class="is-away" style="width: 40.0%"><\/i><\/span>\s*<b class="rb-duel__n" data-testid="home-final-away" title="Ospite">4<\/b>/s', $corner);
        $this->assertStringContainsString('@media (prefers-reduced-motion: no-preference) { .rb-duel__track i { animation:', $this->html('mercato=corner'), 'the grow animation respects reduced motion');

        // desktop/tablet: fixed teams column, market columns fill the rest (shared header on the same grid)
        $this->assertStringContainsString('.rb-row { grid-template-columns: 4rem var(--rb-teams) minmax(0, 1fr) 1rem; }', $goal);
        $this->assertStringContainsString('.rb-cols__mk { grid-column: 3; display: flex; gap: var(--rb-mgap); min-width: 0; }', $goal);
    }
}
