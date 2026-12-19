<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Country;
use App\Models\DataSource;
use App\Models\FootballMatch;
use App\Models\GoalOddsSnapshot;
use App\Models\OddsSnapshot;
use App\Models\Prediction;
use App\Models\Season;
use App\Models\Team;
use App\Services\Odds\HomeValueComparison;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Home "Quota media + VALUE" (experimental, theoretical): EV = p * arithmetic mean odd - 1 > min_ev; at least 5 valid bookmakers of the SAME
 * market/line; fresh/coherent quotes (Osservatorio rules); core-scope scheduled matches only; two aggregated reads, no per-match query.
 */
class HomeValueComparisonTest extends TestCase
{
    use RefreshDatabase;

    private const NOW = '2026-11-21 10:00:00';   // UTC
    private const DAY = '2026-11-21';

    private Country $country;
    private DataSource $ds;
    private Team $a;
    private Team $b;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
        config(['value-comparison.enabled' => true, 'value-comparison.min_bookmakers' => 5, 'value-comparison.min_ev' => 0.0]);
        $this->country = Country::create(['name' => 'Italy', 'football_code' => 'IT']);
        $this->ds = DataSource::firstOrCreate(['slug' => 'api-football'], ['name' => 'API-Football', 'source_type' => 'api']);
        $this->a = Team::create(['name' => 'Napoli', 'country_id' => $this->country->id]);
        $this->b = Team::create(['name' => 'Frosinone', 'country_id' => $this->country->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function match(string $status = 'scheduled', string $slug = 'serie-a', string $at = self::DAY . ' 18:00:00'): FootballMatch
    {
        $comp = Competition::where('slug', $slug)->first() ?? Competition::create(['country_id' => $this->country->id, 'name' => ucwords(str_replace('-', ' ', $slug)), 'slug' => $slug, 'format' => 'league', 'is_active' => true]);
        $season = Season::firstOrCreate(['competition_id' => $comp->id, 'year_start' => 2026], ['name' => '2026/27', 'year_end' => 2027]);

        return FootballMatch::create(['competition_id' => $comp->id, 'season_id' => $season->id, 'home_team_id' => $this->a->id, 'away_team_id' => $this->b->id,
            'kickoff_at' => Carbon::parse($at, 'Europe/Rome')->utc(), 'status' => $status]);
    }

    private function prediction(FootballMatch $m, array $o = []): Prediction
    {
        return Prediction::create(array_merge([
            'match_id' => $m->id, 'model_key' => 'candidate47_structural_log', 'purpose' => Prediction::PURPOSE_PUBLIC_LATEST, 'model_version' => '1.0.0',
            'feature_set_version' => 'core_v1', 'generated_at' => $m->kickoff_at->copy()->subHours(10), 'kickoff_at' => $m->kickoff_at,
            'lambda_home' => 1.5, 'lambda_away' => 1.1, 'lambda3' => 0.1, 'probability_home' => 0.50, 'probability_draw' => 0.30, 'probability_away' => 0.20,
            'features_json' => ['a' => 1.0],
        ], $o));
    }

    private function oneX2(FootballMatch $m, int $bm, array $o = [], int $minutesAgo = 30): OddsSnapshot
    {
        return OddsSnapshot::create(array_merge([
            'match_id' => $m->id, 'data_source_id' => $this->ds->id, 'bookmaker_id' => $bm, 'bookmaker_name' => 'BM' . $bm, 'bet_id' => 1, 'bet_name' => 'Match Winner',
            'home_odd' => 2.10, 'draw_odd' => 3.40, 'away_odd' => 3.60, 'provider_updated_at' => Carbon::now()->subMinutes(90),
            'fetched_at' => Carbon::now()->subMinutes($minutesAgo), 'kickoff_at' => $m->kickoff_at,
        ], $o));
    }

    private function ou(FootballMatch $m, int $bm, float $line = 2.5, float $over = 1.85, float $under = 1.95, int $minutesAgo = 30, bool $complete = true): void
    {
        $obs = (string) Str::uuid();
        foreach (['over' => $over, 'under' => $under] as $sel => $odd) {
            if (! $complete && $sel === 'under') {
                continue;
            }
            GoalOddsSnapshot::create([
                'match_id' => $m->id, 'data_source_id' => $this->ds->id, 'observation_id' => $obs, 'bookmaker_id' => $bm, 'bookmaker_name' => 'BM' . $bm, 'bet_id' => 5, 'bet_name' => 'Goals Over/Under',
                'market' => 'total_goals', 'selection' => $sel, 'line' => $line, 'provider_label' => ucfirst($sel) . ' ' . $line, 'odd' => $odd,
                'provider_updated_at' => Carbon::now()->subMinutes(90), 'fetched_at' => Carbon::now()->subMinutes($minutesAgo), 'kickoff_at' => $m->kickoff_at,
            ]);
        }
    }

    private function fiveBookmakers(FootballMatch $m, int $n = 5): void
    {
        for ($i = 1; $i <= $n; $i++) {
            $this->oneX2($m, $i);
        }
    }

    /** @return array<int, array{x12: ?array, ou: ?array}> */
    private function build(FootballMatch $m, ?float $line = null, ?array $ou = null, ?Prediction $p = null): array
    {
        $m->load('competition');
        $p ??= Prediction::where('match_id', $m->id)->first();

        return app(HomeValueComparison::class)->build(new Collection([$m]), $p ? new Collection([$m->id => $p]) : new Collection(), $ou, $line);
    }

    // ── pure arithmetic ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return list<array<string,string>> */
    private function quotes(array $odds, int $n = 5): array
    {
        return array_fill(0, $n, $odds);
    }

    public function test_positive_negative_and_null_ev(): void
    {
        $r = app(HomeValueComparison::class)->compare(['home' => 0.50, 'draw' => 0.30, 'away' => 0.20], $this->quotes(['home' => '2.100000', 'draw' => '3.000000', 'away' => '3.600000']));
        $this->assertEqualsWithDelta(0.05, $r['home']['ev'], 1e-12);
        $this->assertTrue($r['home']['value']);                     // 0.5 * 2.1 - 1 > 0
        $this->assertEqualsWithDelta(-0.10, $r['draw']['ev'], 1e-12);
        $this->assertFalse($r['draw']['value']);
        $this->assertEqualsWithDelta(-0.28, $r['away']['ev'], 1e-12);
        $this->assertFalse($r['away']['value']);

        $zero = app(HomeValueComparison::class)->compare(['home' => 0.50, 'draw' => 0.30, 'away' => 0.20], $this->quotes(['home' => '2.000000', 'draw' => '3.000000', 'away' => '5.000000']));
        $this->assertSame(0.0, $zero['home']['ev']);               // exactly zero: never a float artefact
        $this->assertFalse($zero['home']['value']);               // strictly greater than the minimum
        $this->assertSame(0.0, $zero['away']['ev']);
        $this->assertFalse($zero['away']['value']);
    }

    public function test_the_spec_example_67_percent_against_an_implied_66_percent_is_value(): void
    {
        $r = app(HomeValueComparison::class)->compare(['home' => 0.67, 'draw' => 0.20, 'away' => 0.13], $this->quotes(['home' => '1.515152', 'draw' => '5.000000', 'away' => '7.000000']));   // 1/1.515152 = 66.0%
        $this->assertEqualsWithDelta(0.66, $r['home']['implied'], 1e-6);
        $this->assertTrue($r['home']['value']);
        $this->assertEqualsWithDelta(1 / 0.67, $r['home']['fair_odd'], 1e-12);
    }

    public function test_precision_a_tiny_positive_ev_is_value_and_a_tiny_negative_is_not(): void
    {
        $c = app(HomeValueComparison::class);
        $pos = $c->compare(['home' => 0.5000001, 'draw' => 0.2999999, 'away' => 0.2], $this->quotes(['home' => '2.000000', 'draw' => '3.000000', 'away' => '5.000000']));
        $this->assertTrue($pos['home']['value']);
        $this->assertFalse($pos['draw']['value']);
        // the mean of unequal odds is exact: (2.1+2.1+2.1+2.1+1.9)/5 = 2.06
        $mean = $c->compare(['home' => 0.5, 'draw' => 0.3, 'away' => 0.2], [['home' => '2.100000', 'draw' => '3.0', 'away' => '5.0'], ['home' => '2.100000', 'draw' => '3.0', 'away' => '5.0'], ['home' => '2.100000', 'draw' => '3.0', 'away' => '5.0'], ['home' => '2.100000', 'draw' => '3.0', 'away' => '5.0'], ['home' => '1.900000', 'draw' => '3.0', 'away' => '5.0']]);
        $this->assertSame(2.06, round($mean['home']['mean_odd'], 12));
        $this->assertEqualsWithDelta(1 / 2.06, $mean['home']['implied'], 1e-12);
    }

    public function test_the_minimum_ev_threshold_is_configurable_and_strict(): void
    {
        $q = $this->quotes(['home' => '2.100000', 'draw' => '3.000000', 'away' => '5.000000']);
        config(['value-comparison.min_ev' => 0.05]);
        $this->assertFalse(app(HomeValueComparison::class)->compare(['home' => 0.50, 'draw' => 0.30, 'away' => 0.20], $q)['home']['value']);   // EV == 0.05, not above
        config(['value-comparison.min_ev' => 0.04]);
        $this->assertTrue(app(HomeValueComparison::class)->compare(['home' => 0.50, 'draw' => 0.30, 'away' => 0.20], $q)['home']['value']);
    }

    public function test_fewer_than_five_valid_bookmakers_or_unusable_probabilities_give_no_comparison(): void
    {
        $c = app(HomeValueComparison::class);
        $this->assertNull($c->compare(['home' => 0.5, 'draw' => 0.3, 'away' => 0.2], $this->quotes(['home' => '2.1', 'draw' => '3.4', 'away' => '3.6'], 4)));
        $this->assertNull($c->compare(['home' => 0.0, 'draw' => 0.3, 'away' => 0.2], $this->quotes(['home' => '2.1', 'draw' => '3.4', 'away' => '3.6'])));
        $this->assertNull($c->compare(['home' => 1.0, 'draw' => 0.3, 'away' => 0.2], $this->quotes(['home' => '2.1', 'draw' => '3.4', 'away' => '3.6'])));
    }

    // ── data validity ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_five_valid_bookmakers_give_the_1x2_comparison_with_all_the_quantities(): void
    {
        $m = $this->match();
        $this->prediction($m);
        $this->fiveBookmakers($m);
        $r = $this->build($m)[$m->id];

        $this->assertNull($r['ou']);
        $h = $r['x12']['home'];
        $this->assertSame(5, $h['bookmakers']);
        $this->assertEqualsWithDelta(2.10, $h['mean_odd'], 1e-9);
        $this->assertEqualsWithDelta(0.50 * 2.10 - 1, $h['ev'], 1e-9);
        $this->assertEqualsWithDelta(1 / 2.10, $h['implied'], 1e-9);
        $this->assertEqualsWithDelta(1 / 0.50, $h['fair_odd'], 1e-9);
        $this->assertTrue($h['value']);
        $this->assertTrue($r['x12']['draw']['value']);          // 0.30 * 3.40 = 1.02
        $this->assertFalse($r['x12']['away']['value']);         // 0.20 * 3.60 = 0.72
    }

    public function test_four_valid_bookmakers_are_not_enough(): void
    {
        $m = $this->match();
        $this->prediction($m);
        $this->fiveBookmakers($m, 4);

        $this->assertSame([], $this->build($m));
    }

    public function test_a_stale_incoherent_or_changed_kickoff_quote_is_excluded_and_never_replaced_by_an_older_one(): void
    {
        $m = $this->match();
        $this->prediction($m);
        $this->fiveBookmakers($m);
        $this->assertNotEmpty($this->build($m));

        // bookmaker 5's LATEST snapshot becomes stale (fetched 8h ago, provider block 9h old): excluded -> 4 left, and its older fresh one is not recovered
        OddsSnapshot::where('bookmaker_id', 5)->delete();
        $this->oneX2($m, 5, ['provider_updated_at' => Carbon::now()->subMinutes(9 * 60)], minutesAgo: 8 * 60);
        $this->assertSame([], $this->build($m));

        // incoherent (odd <= 1) latest snapshot of bookmaker 4
        OddsSnapshot::where('bookmaker_id', 5)->delete();
        $this->oneX2($m, 5);
        $this->assertNotEmpty($this->build($m));
        $this->oneX2($m, 4, ['draw_odd' => 0.9], minutesAgo: 5);
        $this->assertSame([], $this->build($m));
    }

    public function test_a_snapshot_certified_for_another_kickoff_is_excluded(): void
    {
        $m = $this->match();
        $this->prediction($m);
        $this->fiveBookmakers($m);
        OddsSnapshot::where('bookmaker_id', 1)->update(['kickoff_at' => Carbon::parse(self::DAY . ' 19:00:00', 'UTC')]);

        $this->assertSame([], $this->build($m));
    }

    public function test_a_recent_verification_keeps_an_old_unchanged_quote_valid(): void
    {
        $m = $this->match();
        $this->prediction($m);
        for ($i = 1; $i <= 5; $i++) {
            $s = $this->oneX2($m, $i, ['provider_updated_at' => Carbon::now()->subMinutes(15 * 60)], minutesAgo: 8 * 60);
            DB::table('odds_quote_verifications')->insert(['match_id' => $m->id, 'bookmaker_id' => $i, 'market' => '1x2', 'line' => 0, 'snapshot_ref' => (string) $s->id,
                'provider_updated_at' => $s->provider_updated_at, 'kickoff_at' => $m->kickoff_at, 'last_verified_at' => Carbon::now()->subMinutes(20), 'created_at' => now(), 'updated_at' => now()]);
        }

        $this->assertNotEmpty($this->build($m));
    }

    public function test_over_under_needs_five_complete_observations_of_the_same_line(): void
    {
        $m = $this->match();
        $p = $this->prediction($m);
        $goal = ['over' => 0.60, 'under' => 0.40];
        for ($i = 1; $i <= 5; $i++) {
            $this->ou($m, $i, 2.5, 1.80, 2.10);
        }
        $r = $this->build($m, 2.5, [$m->id => $goal], $p)[$m->id];
        $this->assertNull($r['x12']);
        $this->assertSame(2.5, $r['ou']['line']);
        $this->assertEqualsWithDelta(0.60 * 1.80 - 1, $r['ou']['over']['ev'], 1e-9);
        $this->assertTrue($r['ou']['over']['value']);
        $this->assertEqualsWithDelta(0.40 * 2.10 - 1, $r['ou']['under']['ev'], 1e-9);
        $this->assertFalse($r['ou']['under']['value']);

        // the comparison is by line: asking for 1.5 finds no quotes of that line
        $this->assertSame([], $this->build($m, 1.5, [$m->id => $goal], $p));

        // one bookmaker's observation incomplete (only Over stored): 4 complete left -> no comparison
        GoalOddsSnapshot::where('bookmaker_id', 5)->delete();
        $this->ou($m, 5, 2.5, 1.80, 2.10, complete: false);
        $this->assertSame([], $this->build($m, 2.5, [$m->id => $goal], $p));
    }

    public function test_over_under_of_different_lines_are_never_mixed(): void
    {
        $m = $this->match();
        $p = $this->prediction($m);
        for ($i = 1; $i <= 3; $i++) {
            $this->ou($m, $i, 2.5);
        }
        for ($i = 4; $i <= 6; $i++) {
            $this->ou($m, $i, 3.5);
        }

        $this->assertSame([], $this->build($m, 2.5, [$m->id => ['over' => 0.6, 'under' => 0.4]], $p));
        $this->assertSame([], $this->build($m, 3.5, [$m->id => ['over' => 0.6, 'under' => 0.4]], $p));
    }

    // ── eligibility ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_models_outside_the_validated_scope_are_excluded(): void
    {
        $m = $this->match(slug: 'uefa-champions-league');
        $this->prediction($m);
        $this->fiveBookmakers($m);
        $this->assertSame([], $this->build($m));

        $other = $this->match(slug: 'eredivisie');
        $this->prediction($other);
        $this->fiveBookmakers($other);
        $this->assertSame([], $this->build($other));
    }

    public function test_live_finished_started_matches_and_matches_without_a_prediction_have_no_comparison(): void
    {
        foreach (['live', 'finished', 'postponed'] as $status) {
            $m = $this->match($status);
            $this->prediction($m);
            $this->fiveBookmakers($m);
            $this->assertSame([], $this->build($m), $status);
        }

        $started = $this->match('scheduled', at: self::DAY . ' 10:30:00');      // 09:30 UTC: already kicked off at NOW (10:00 UTC)
        $this->prediction($started, ['generated_at' => Carbon::parse(self::DAY . ' 00:00:00', 'UTC')]);
        $this->fiveBookmakers($started);
        $this->assertSame([], $this->build($started));

        $none = $this->match();
        $this->fiveBookmakers($none);
        $this->assertSame([], $this->build($none));
    }

    public function test_a_prediction_of_a_non_official_model_is_excluded(): void
    {
        $m = $this->match();
        $this->prediction($m, ['model_key' => 'full59']);
        $this->fiveBookmakers($m);

        $this->assertSame([], $this->build($m));
    }

    // ── match page sidebar "Quote principali": mean odds only ───────────────────────────────────────────────────────────────────────────────

    public function test_main_quotes_are_the_mean_odds_of_the_valid_bookmakers_per_market(): void
    {
        $m = $this->match();
        foreach ([[2.00, 3.40, 3.60], [2.20, 3.30, 3.40], [2.10, 3.50, 3.50], [2.00, 3.40, 3.80], [2.20, 3.40, 3.70]] as $i => [$h, $d, $a]) {
            $this->oneX2($m, $i + 1, ['home_odd' => $h, 'draw_odd' => $d, 'away_odd' => $a], 30 + $i);
            $this->ou($m, $i + 1, 2.5, 1.80 + $i * 0.05, 2.00);
            $this->ou($m, $i + 1, 3.5, 2.90, 1.40);                       // another line: never mixed in
        }
        $this->btts($m, 1);                                                // a single bookmaker: below the minimum

        $q = app(HomeValueComparison::class)->mainQuotes($m);
        $this->assertEqualsWithDelta(2.10, $q['x12']['odds']['home'], 1e-9);
        $this->assertEqualsWithDelta(3.40, $q['x12']['odds']['draw'], 1e-9);
        $this->assertEqualsWithDelta(3.60, $q['x12']['odds']['away'], 1e-9);
        $this->assertSame(5, $q['x12']['bookmakers']);
        $this->assertSame(Carbon::now()->subMinutes(30)->format('Y-m-d H:i:s'), Carbon::parse($q['x12']['fetched_at'])->format('Y-m-d H:i:s'));   // latest accepted observation
        $this->assertEqualsWithDelta(1.90, $q['ou25']['odds']['over'], 1e-9);
        $this->assertEqualsWithDelta(2.00, $q['ou25']['odds']['under'], 1e-9);
        $this->assertNull($q['btts']);
        $this->assertArrayNotHasKey('ev', $q['x12']['odds']);              // information only: no probability, fair odd or VALUE
    }

    public function test_main_quotes_ignore_the_value_flag_but_not_the_validity_rules(): void
    {
        config(['value-comparison.enabled' => false]);
        $m = $this->match('scheduled', 'uefa-champions-league');            // outside the model scope: quotes are still market information
        $this->fiveBookmakers($m);
        $this->assertNotNull(app(HomeValueComparison::class)->mainQuotes($m)['x12']);

        $stale = $this->match('scheduled', 'serie-a', self::DAY . ' 21:00:00');
        for ($i = 1; $i <= 5; $i++) { $this->oneX2($stale, $i, [], 60 * 24 * 5); }   // too old for the Osservatorio rules
        $this->assertNull(app(HomeValueComparison::class)->mainQuotes($stale));

        $live = $this->match('live');
        $this->fiveBookmakers($live);
        $this->assertNull(app(HomeValueComparison::class)->mainQuotes($live));
    }

    public function test_the_match_page_sidebar_shows_the_main_quotes_box_instead_of_the_match_info(): void
    {
        $pred = $this->createMock(\App\Services\Prediction\MatchPredictionService::class);
        $pred->method('predictWithDebug')->willThrowException(new \RuntimeException('not needed'));
        $this->app->instance(\App\Services\Prediction\MatchPredictionService::class, $pred);
        $m = $this->match();
        $this->fiveBookmakers($m);

        $html = $this->get(route('matches.show', $m))->assertOk()->getContent();
        $box = substr($html, strpos($html, 'data-testid="side-quotes"'));
        $box = substr($box, 0, strpos($box, '</section>'));
        $this->assertStringContainsString('Quote principali', $box);
        $this->assertStringContainsString('data-quote="home">2.10<', $box);
        $this->assertStringContainsString('data-quote="away">3.60<', $box);
        $this->assertStringContainsString('Media di 5 bookmaker', $box);
        $this->assertStringNotContainsString('data-quotes="ou25"', $box);          // no Over/Under quotes stored: row omitted
        $this->assertStringNotContainsStringIgnoringCase('equa', $box);            // no fair odd next to the market quotes
        $this->assertStringNotContainsString('VALUE', $box);
        $this->assertStringNotContainsString('data-testid="side-info"', $html);
    }

    public function test_the_feature_flag_disables_everything(): void
    {
        $m = $this->match();
        $this->prediction($m);
        $this->fiveBookmakers($m);
        config(['value-comparison.enabled' => false]);

        $this->assertSame([], $this->build($m));
    }

    public function test_the_batch_adds_two_queries_whatever_the_number_of_matches(): void
    {
        $matches = [];
        for ($i = 0; $i < 6; $i++) {
            $m = $this->match();
            $this->prediction($m);
            $this->fiveBookmakers($m);
            $this->ou($m, 1);
            $matches[] = $m->load('competition');
        }
        $preds = Prediction::all()->keyBy('match_id');
        $ou = collect($matches)->mapWithKeys(fn ($m) => [$m->id => ['over' => 0.6, 'under' => 0.4]])->all();

        DB::enableQueryLog();
        $r = app(HomeValueComparison::class)->build(new Collection($matches), $preds, $ou, 2.5);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertCount(6, $r);
        $this->assertSame(2, $queries);                        // one 1X2 read + one Over/Under read
    }

    // ── home rendering ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function html(array $q = []): string
    {
        return $this->get(route('home', ['date' => self::DAY] + $q, absolute: false))->assertOk()->getContent();
    }

    private function card(string $html, FootballMatch $m): string
    {
        $this->assertSame(1, preg_match('~<a href="[^"]*/matches/' . $m->id . '"[^>]*data-testid="home-match".*?</a>~s', $html, $mm));

        return $mm[0];
    }

    public function test_the_home_shows_the_mean_odd_in_every_column_and_value_only_on_the_flagged_outcomes(): void
    {
        $m = $this->match();
        $this->prediction($m);
        $this->fiveBookmakers($m);
        for ($i = 1; $i <= 5; $i++) {
            $this->ou($m, $i, 2.5, 1.80, 2.10);
        }
        $card = $this->card($this->html(), $m);

        $this->assertSame(5, substr_count($card, 'data-testid="home-quote"'));            // 1, X, 2, Over, Under: identical structure
        $this->assertSame(5, substr_count($card, 'class="rb-q__slot"'));                  // reserved VALUE slot in every column
        $this->assertSame(3, substr_count($card, 'data-testid="home-value"'));            // home (+5.0%), draw (+2.0%), Over (+8.0%) are positive, away / Under are not
        $this->assertSame(2, substr_count($card, 'data-value="0"'));
        $this->assertStringContainsString('<b data-testid="home-quote-odd">2.10</b>', $card);
        $this->assertStringContainsString('<b data-testid="home-quote-odd">3.60</b>', $card);
        $this->assertStringContainsString('rb-cell--value', $card);
        $this->assertStringNotContainsString('legenda', strtolower($card));
        // the highest probability stays highlighted regardless of VALUE (home 50% is the top 1X2 cell; Over 60% the top O/U option)
        $this->assertSame(1, substr_count($card, 'rb-cell rb-cell--top'));
        $this->assertSame(1, substr_count($card, 'rb-opt rb-opt--top'));
        // the EV percentage is not visible: it only exists inside the hidden tooltip source
        $visible = preg_replace('~<span class="rb-tip__src".*?</span>\s*</span>~s', '', $card);
        $this->assertStringNotContainsString('EV', $visible);
        // the meaning of the odd is stated once per card (phones) and in the shared header (desktop), never repeated in each column
        $this->assertSame(1, substr_count($visible, 'Quota media'));
        $this->assertStringNotContainsString('Q.', $visible);
        $html = $this->html();
        $this->assertSame(1, substr_count($html, 'Probabilità 1X2 <small>· quota media</small>'));
        $this->assertSame(1, substr_count($html, 'GOAL 2.5 <small>· quota media</small>'));
        $this->assertStringContainsString('Quota equa teorica', $card);
        $this->assertStringContainsString('Probabilità implicita della quota media', $card);
        $this->assertStringContainsString('Bookmaker validi', $card);
        $this->assertStringContainsString('Confronto teorico, non un consiglio di gioco.', $card);
    }

    public function test_the_value_help_is_shown_once_per_competition_with_comparisons_and_states_it_is_not_advice(): void
    {
        $m = $this->match();
        $this->prediction($m);
        $this->fiveBookmakers($m);
        $html = $this->html();
        $group = substr($html, strpos($html, 'data-testid="home-group"'));
        $head = substr($group, 0, strpos($group, 'data-testid="home-match"'));

        // one trigger in the shared header (desktop/tablet) and one in the competition head (phones), never inside a match card
        $this->assertSame(2, substr_count($head, 'data-testid="home-value-help"'));
        $this->assertSame(1, substr_count($head, 'rb-vh rb-vh--phone'));
        $this->assertStringNotContainsString('home-value-help', $this->card($html, $m));
        $this->assertMatchesRegularExpression('~Probabilità 1X2 <small>· quota media</small><span class="rb-vh "[^>]*role="button" tabindex="0"[^>]*aria-label="Cosa significa VALUE"~', $head);
        $this->assertStringContainsString('<b>Non è un consiglio di gioco.</b>', $head);
        $this->assertStringContainsString('quota media dei bookmaker', $head);
        $this->assertStringContainsString('js/robetting-value-tip.js', $html);

        config(['value-comparison.enabled' => false]);
        $this->assertStringNotContainsString('home-value-help', $this->html());
    }

    public function test_without_enough_bookmakers_the_card_is_unchanged_and_invents_nothing(): void
    {
        $m = $this->match();
        $this->prediction($m);
        $this->fiveBookmakers($m, 4);
        $card = $this->card($this->html(), $m);

        $this->assertStringNotContainsString('home-quote', $card);
        $this->assertStringNotContainsString('rb-q', $card);
        $this->assertStringNotContainsString('VALUE', $card);
    }

    public function test_live_and_finished_cards_never_show_the_comparison(): void
    {
        $live = $this->match('live');
        $this->prediction($live);
        $this->fiveBookmakers($live);
        $fin = $this->match('finished');
        $fin->update(['home_score_ft' => 1, 'away_score_ft' => 0]);
        $this->fiveBookmakers($fin);
        $html = $this->html();

        $this->assertStringNotContainsString('home-quote', $html);
        $this->assertStringNotContainsString('data-testid="home-value"', $html);
    }

    public function test_the_flag_off_leaves_the_home_without_any_trace(): void
    {
        $m = $this->match();
        $this->prediction($m);
        $this->fiveBookmakers($m);
        config(['value-comparison.enabled' => false]);
        $html = $this->html();

        $this->assertStringNotContainsString('data-testid="home-quote"', $html);
        $this->assertStringNotContainsString('rb-group rb-group--cmp', $html);
    }

    public function test_over_under_comparison_follows_the_selected_threshold_and_is_absent_for_statistical_markets(): void
    {
        $m = $this->match();
        $this->prediction($m);
        $this->fiveBookmakers($m);
        for ($i = 1; $i <= 5; $i++) {
            $this->ou($m, $i, 1.5, 1.30, 3.40);
        }

        $this->assertSame(3, substr_count($this->card($this->html(), $m), 'data-testid="home-quote"'));                              // 2.5: no quotes of that line, 1X2 only
        $this->assertSame(5, substr_count($this->card($this->html(['soglia' => '1.5']), $m), 'data-testid="home-quote"'));          // 1.5: 1X2 + Over/Under
        $this->assertSame(3, substr_count($this->card($this->html(['mercato' => 'corner']), $m), 'data-testid="home-quote"'));      // corner: no bookmaker quotes exist
    }

    /** BTTS observation as the GOAL odds sync stores it: NULL line, yes/no selections. */
    private function btts(FootballMatch $m, int $bm, float $yes = 1.70, float $no = 2.10, bool $complete = true): void
    {
        $obs = (string) Str::uuid();
        foreach (['yes' => $yes, 'no' => $no] as $sel => $odd) {
            if (! $complete && $sel === 'no') {
                continue;
            }
            GoalOddsSnapshot::create([
                'match_id' => $m->id, 'data_source_id' => $this->ds->id, 'observation_id' => $obs, 'bookmaker_id' => $bm, 'bookmaker_name' => 'BM' . $bm, 'bet_id' => 8, 'bet_name' => 'Both Teams Score',
                'market' => 'btts', 'selection' => $sel, 'line' => null, 'provider_label' => ucfirst($sel), 'odd' => $odd,
                'provider_updated_at' => Carbon::now()->subMinutes(90), 'fetched_at' => Carbon::now()->subMinutes(30), 'kickoff_at' => $m->kickoff_at,
            ]);
        }
    }

    public function test_btts_compares_the_model_yes_no_with_the_btts_quotes_only(): void
    {
        $m = $this->match();
        $p = $this->prediction($m);
        for ($i = 1; $i <= 5; $i++) {
            $this->btts($m, $i, 1.70, 2.10);
            $this->ou($m, $i, 2.5, 1.10, 9.00);   // Over/Under quotes of the same match must never leak into G/G
        }
        $m->load('competition');
        $r = app(HomeValueComparison::class)->build(new Collection([$m]), new Collection([$m->id => $p]), [$m->id => ['yes' => 0.62, 'no' => 0.38]], 2.5, null, true)[$m->id]['ou'];

        $this->assertNull($r['line']);
        $this->assertSame(['yes', 'no', 'line'], array_keys($r));
        $this->assertEqualsWithDelta(1.70, $r['yes']['mean_odd'], 1e-9);
        $this->assertEqualsWithDelta(0.62 * 1.70 - 1, $r['yes']['ev'], 1e-9);   // +5.4%
        $this->assertTrue($r['yes']['value']);
        $this->assertEqualsWithDelta(0.38 * 2.10 - 1, $r['no']['ev'], 1e-9);     // -20.2%
        $this->assertFalse($r['no']['value']);
        $this->assertSame(5, $r['yes']['bookmakers']);
    }

    public function test_btts_needs_five_complete_observations(): void
    {
        $m = $this->match();
        $p = $this->prediction($m);
        for ($i = 1; $i <= 4; $i++) {
            $this->btts($m, $i);
        }
        $this->btts($m, 5, complete: false);
        $m->load('competition');

        $r = app(HomeValueComparison::class)->build(new Collection([$m]), new Collection([$m->id => $p]), [$m->id => ['yes' => 0.6, 'no' => 0.4]], 2.5, null, true);
        $this->assertNull($r[$m->id]['ou'] ?? null);
    }

    public function test_the_home_shows_gg_ng_mean_odds_when_g_g_is_selected(): void
    {
        $m = $this->match();
        $this->prediction($m);
        $this->fiveBookmakers($m);
        for ($i = 1; $i <= 5; $i++) {
            $this->btts($m, $i, 1.70, 2.10);
        }
        $card = $this->card($this->html(['soglia' => 'gg']), $m);

        $this->assertSame(5, substr_count($card, 'data-testid="home-quote"'));   // 1, X, 2, GG, NG
        $this->assertStringContainsString('<b data-testid="home-quote-odd">1.70</b>', $card);
        $this->assertStringContainsString('<strong>Goal/No goal · Goal (entrambe segnano)</strong>', $card);
        $this->assertSame(3, substr_count($this->card($this->html(), $m), 'data-testid="home-quote"'));   // 2.5: no Over/Under quotes, 1X2 only
    }

    public function test_the_home_adds_exactly_two_queries_when_the_comparison_is_enabled(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $m = $this->match();
            $this->prediction($m);
            $this->fiveBookmakers($m);
            $this->ou($m, 1);
        }
        $count = function (bool $on) {
            config(['value-comparison.enabled' => $on]);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->html();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        $this->assertSame($count(false) + 2, $count(true));
    }
}
