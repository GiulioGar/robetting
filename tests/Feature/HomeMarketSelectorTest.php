<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Country;
use App\Models\FootballMatch;
use App\Models\MatchStatistic;
use App\Models\MatchStatPreview;
use App\Models\Prediction;
use App\Models\Season;
use App\Models\Team;
use App\Models\DataSource;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** UI/UX phase 5.3 - global market selector of the home (GOAL / Corner / Tiri in porta / Falli / Gialli) fed by match_stat_previews. DB only. */
class HomeMarketSelectorTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-11-28';

    private Country $country;
    private Team $a;
    private Team $b;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-27 12:00:00', 'Europe/Rome'));
        $this->country = Country::create(['name' => 'Italy', 'football_code' => 'IT']);
        $this->a = Team::create(['name' => 'Napoli', 'country_id' => $this->country->id]);
        $this->b = Team::create(['name' => 'Frosinone', 'country_id' => $this->country->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function match(string $slug = 'serie-a', string $status = 'scheduled', string $at = self::DAY . ' 18:00:00', ?int $hg = null, ?int $ag = null): FootballMatch
    {
        $comp = Competition::where('slug', $slug)->first() ?? Competition::create(['country_id' => $this->country->id, 'name' => $slug, 'slug' => $slug, 'format' => 'league', 'is_active' => true]);
        $season = Season::firstOrCreate(['competition_id' => $comp->id, 'year_start' => 2026], ['name' => '2026/27', 'year_end' => 2027]);

        return FootballMatch::create(['competition_id' => $comp->id, 'season_id' => $season->id, 'home_team_id' => $this->a->id, 'away_team_id' => $this->b->id,
            'kickoff_at' => Carbon::parse($at, 'Europe/Rome')->utc(), 'status' => $status, 'home_score_ft' => $hg, 'away_score_ft' => $ag]);
    }

    private function prediction(FootballMatch $m): Prediction
    {
        return Prediction::create(['match_id' => $m->id, 'model_key' => 'candidate47_structural_log', 'purpose' => Prediction::PURPOSE_PUBLIC_LATEST, 'model_version' => '1.0.0',
            'feature_set_version' => 'core_v1', 'generated_at' => $m->kickoff_at->copy()->subHour(), 'kickoff_at' => $m->kickoff_at, 'lambda_home' => 1.5, 'lambda_away' => 1.1,
            'lambda3' => 0.1, 'probability_home' => 0.50, 'probability_draw' => 0.30, 'probability_away' => 0.20, 'features_json' => ['a' => 1.0]]);
    }

    /** Over decreases with the line: first line .80, then -.07 each; corner 9.5 therefore = 73%? (see lines()). */
    private function lines(string $family): array
    {
        $cfg = config("stat-previews.lines.{$family}");
        $out = [];
        foreach ($cfg as $i => $line) {
            $over = round(0.80 - 0.07 * $i, 2);
            $out[number_format($line, 1, '.', '')] = ['over' => $over, 'under' => round(1 - $over, 2)];
        }

        return $out;
    }

    private function preview(FootballMatch $m, string $family, array $o = []): MatchStatPreview
    {
        $f = $family === 'yellows' ? ['h_ny10' => 9, 'a_ny10' => 9] : ['h_n10' => 9, 'a_n10' => 9];

        return MatchStatPreview::create($o + ['match_id' => $m->id, 'family' => $family, 'status' => 'available', 'scope' => 'core', 'generated_at' => $m->kickoff_at->copy()->subHours(2),
            'kickoff_at' => $m->kickoff_at, 'model_key' => "{$family}_model", 'model_version' => '1.0.0', 'model_status' => $family === 'corner' ? null : 'experimental',
            'mu_home' => 4.0, 'mu_away' => 3.5, 'expected_total' => 7.5, 'lines_json' => ['total' => $this->lines($family), 'home' => [], 'away' => []], 'meta_json' => ['features' => $f]]);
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

    private function seedFamilies(FootballMatch $m): void
    {
        $this->prediction($m);
        foreach (['corner', 'sot', 'fouls', 'yellows'] as $f) {
            $this->preview($m, $f);
        }
    }

    public function test_default_is_goal_2_5_and_the_selector_sits_between_calendar_and_competitions(): void
    {
        $m = $this->match();
        $this->seedFamilies($m);

        $html = $this->html();

        $this->assertLessThan(strpos($html, 'data-testid="home-market-selector"'), strpos($html, 'data-testid="home-calendar"'));
        $this->assertLessThan(strpos($html, 'data-competition="serie-a"'), strpos($html, 'data-testid="home-market-selector"'));
        foreach (['GOAL', 'Corner', 'Tiri in porta', 'Falli', 'Cartellini gialli'] as $label) {
            $this->assertMatchesRegularExpression('/data-market-option="[a-z]+"[^>]*>' . preg_quote($label, '/') . '</', $html);
        }
        $this->assertMatchesRegularExpression('/is-active" href="[^"]*" data-market-option="goal" aria-current="true"/', $html);
        $this->assertMatchesRegularExpression('/is-active" href="[^"]*" data-line-option="2.5" aria-current="true"/', $html);
        $this->assertStringContainsString('>GOAL 2.5</span></div>', $html, 'shared header');
        $this->assertStringContainsString('data-market="goal"', $this->card($html, $m));
    }

    public function test_each_family_shows_its_own_default_line_from_config_and_its_stored_probabilities(): void
    {
        $m = $this->match();
        $this->seedFamilies($m);
        $expect = ['corner' => ['Corner', '9.5', 1], 'sot' => ['Tiri in porta', '8.5', 2], 'falli' => ['Falli', '24.5', 3], 'gialli' => ['Gialli', '3.5', 1]];
        // lines() puts Over = .80 - .07 * index of the line in the supported list; corner 9.5 idx1 -> 73%, sot 8.5 idx2 -> 66%, fouls 24.5 idx3 -> 59%, yellows 3.5 idx1 -> 73%
        $over = ['corner' => '73%', 'sot' => '66%', 'falli' => '59%', 'gialli' => '73%'];

        foreach ($expect as $key => [$short, $line, $idx]) {
            $html = $this->html("mercato={$key}");
            $card = $this->card($html, $m);
            $this->assertStringContainsString("{$short} {$line}</span></div>", $html, "{$key}: header");
            $this->assertStringContainsString("data-market=\"{$key}\"", $card);
            $this->assertStringContainsString('rb-opt__v">' . $over[$key], $card, "{$key}: Over from the stored line");
            $this->assertStringContainsString("Over {$line} {$over[$key]}", $card);
            $this->assertStringContainsString('1 50%', $card, '1X2 stays visible whatever the market');
        }
    }

    public function test_threshold_selection_uses_only_supported_lines_and_invalid_input_falls_back_safely(): void
    {
        $m = $this->match();
        $this->seedFamilies($m);

        $html = $this->html('mercato=corner&soglia=10.5');
        $this->assertStringContainsString('Corner 10.5</span></div>', $html);
        $this->assertSame(['8.5', '9.5', '10.5'], $this->chipLines($html), 'corner offers only its three supported lines');
        $this->assertStringContainsString('rb-opt__v">66%', $this->card($html, $m), 'corner 10.5 is the third line: Over .80-.14 = 66%');
        $this->assertStringContainsString('rb-opt__v">34%', $this->card($html, $m));

        $this->assertSame(['6.5', '7.5', '8.5', '9.5', '10.5', '11.5'], $this->chipLines($this->html('mercato=sot')));
        $this->assertSame(['0.5', '1.5', '2.5', '3.5', '4.5'], $this->chipLines($this->html('mercato=goal')));
        $this->assertSame(['2.5', '3.5', '4.5', '5.5', '6.5'], $this->chipLines($this->html('mercato=gialli')));

        // fallbacks: unsupported line of that market, junk, arrays, unknown market
        $this->assertStringContainsString('Corner 9.5</span></div>', $this->html('mercato=corner&soglia=7.5'));
        $this->assertStringContainsString('Corner 9.5</span></div>', $this->html('mercato=corner&soglia=abc'));
        $this->assertStringContainsString('Corner 9.5</span></div>', $this->html('mercato=corner&soglia[]=10.5'));
        $this->assertStringContainsString('>GOAL 2.5</span></div>', $this->html('mercato=nonsense&soglia=10.5'));
        $this->assertStringContainsString('>GOAL 2.5</span></div>', $this->html('mercato[]=corner'));
        $this->assertStringContainsString('>GOAL 3.5</span></div>', $this->html('mercato=goal&soglia=3.5'));
        $this->assertStringContainsString('>GOAL 2.5</span></div>', $this->html('mercato=goal&soglia=2.7'));
    }

    /** @return list<string> */
    private function chipLines(string $html): array
    {
        preg_match_all('/data-line-option="([0-9.]+)"/', $html, $mm);

        return $mm[1];
    }

    public function test_market_and_threshold_survive_calendar_navigation_and_changing_family_resets_the_threshold(): void
    {
        $this->seedFamilies($this->match());

        $html = $this->html('mercato=sot&soglia=9.5');
        $cal = substr($html, strpos($html, 'data-testid="home-calendar"'), strpos($html, 'data-testid="home-market-selector"') - strpos($html, 'data-testid="home-calendar"'));

        $this->assertStringContainsString('data-url="' . e(route('home', ['mercato' => 'sot', 'soglia' => '9.5'])) . '"', $html, 'client-side calendar base url');
        $this->assertGreaterThanOrEqual(7 + 2 + 1, substr_count($cal, 'mercato=sot'), '7 day links + 2 arrows + today');
        $this->assertSame(substr_count($cal, 'mercato=sot'), substr_count($cal, 'soglia=9.5'));
        $this->assertStringContainsString('name="mercato" value="sot"', $cal, 'date picker keeps the selection');
        $this->assertStringContainsString('name="soglia" value="9.5"', $cal);

        // switching family drops the old threshold: the destination uses ITS default (no soglia param)
        preg_match('/href="([^"]*)" data-market-option="corner"/', $html, $m);
        $this->assertStringContainsString('mercato=corner', html_entity_decode($m[1]));
        $this->assertStringNotContainsString('soglia', $m[1]);
        // and the default market (goal / default line) leaves the calendar links clean
        $clean = $this->html();
        $this->assertStringNotContainsString('mercato=', substr($clean, strpos($clean, 'data-testid="home-calendar"'), 3000));
        // same market, non-default line is carried
        $this->assertStringContainsString('soglia=3.5', substr($this->html('soglia=3.5'), strpos($this->html('soglia=3.5'), 'data-testid="home-calendar"'), 3000));
    }

    public function test_1x2_and_the_selected_market_are_available_independently(): void
    {
        $onlyX12 = $this->match('serie-a', 'scheduled', self::DAY . ' 15:00:00');
        $this->prediction($onlyX12);
        $onlyMarket = $this->match('serie-a', 'scheduled', self::DAY . ' 18:00:00');
        $this->preview($onlyMarket, 'corner');
        $none = $this->match('serie-a', 'scheduled', self::DAY . ' 20:45:00');

        $html = $this->html('mercato=corner');

        $a = $this->card($html, $onlyX12);
        $this->assertStringContainsString('data-testid="home-probs"', $a);
        $this->assertStringContainsString('data-testid="home-market-na"', $a, '1X2 yes, market no');
        $b = $this->card($html, $onlyMarket);
        $this->assertStringContainsString('data-testid="home-x12-na"', $b, '1X2 no, market yes');
        $this->assertStringContainsString('data-testid="home-market"', $b);
        $this->assertStringContainsString('rb-opt__v">73%', $b);
        $c = $this->card($html, $none);
        $this->assertStringContainsString('Analisi partita', $c);
        $this->assertStringContainsString('Previsione non disponibile', $c);
    }

    public function test_unusable_snapshots_are_never_shown(): void
    {
        $unavailable = $this->match('serie-a', 'scheduled', self::DAY . ' 12:00:00');
        $this->preview($unavailable, 'corner', ['status' => 'unavailable', 'reason' => 'insufficient_corner_history', 'mu_home' => null, 'mu_away' => null, 'expected_total' => null, 'lines_json' => null]);
        $afterKickoff = $this->match('serie-a', 'scheduled', self::DAY . ' 13:00:00');
        $this->preview($afterKickoff, 'corner', ['generated_at' => $afterKickoff->kickoff_at->copy()->addMinutes(5)]);
        $moved = $this->match('serie-a', 'scheduled', self::DAY . ' 14:00:00');
        $this->preview($moved, 'corner', ['kickoff_at' => $moved->kickoff_at->copy()->subHours(3)]);        // generated for another kickoff
        $stale = $this->match('serie-a', 'scheduled', self::DAY . ' 15:00:00');
        $this->preview($stale, 'corner', ['generated_at' => Carbon::now()->subDays(3)]);                    // 72h old, match not started
        $national = $this->match('hungary-nb-i', 'scheduled', self::DAY . ' 16:00:00');
        $this->preview($national, 'corner');                                                                 // unsupported competition even if a row existed
        $ok = $this->match('serie-a', 'scheduled', self::DAY . ' 17:00:00');
        $this->preview($ok, 'corner');

        $html = $this->html('mercato=corner');

        foreach ([$unavailable, $afterKickoff, $moved, $stale, $national] as $m) {
            $card = $this->card($html, $m);
            $this->assertStringNotContainsString('data-testid="home-market"', $card, "match {$m->id}");
        }
        $this->assertStringContainsString('data-testid="home-market"', $this->card($html, $ok));
    }

    public function test_frozen_prematch_snapshots_of_live_and_finished_matches_stay_valid_and_are_labelled(): void
    {
        $live = $this->match('serie-a', 'live', self::DAY . ' 12:00:00');
        $this->preview($live, 'corner', ['generated_at' => $live->kickoff_at->copy()->subDays(5)]);     // much older than 36h: still the original pre-match estimate
        $fin = $this->match('serie-a', 'finished', self::DAY . ' 15:00:00', 1, 0);
        $this->preview($fin, 'corner', ['generated_at' => $fin->kickoff_at->copy()->subDays(5)]);

        $html = $this->html('mercato=corner');

        foreach ([$live, $fin] as $m) {
            $card = $this->card($html, $m);
            $this->assertStringContainsString('data-testid="home-market"', $card);
            $this->assertStringContainsString('Pre-match', $card);
        }
    }

    public function test_actual_outcome_of_a_statistical_market_needs_real_data_and_missing_is_not_zero(): void
    {
        $this->seed(\Database\Seeders\ApiFootballDataSourceSeeder::class);
        $ds = DataSource::where('slug', 'api-football')->firstOrFail();
        config(['imports.statistics_source_priority' => ['api-football']]);
        $stat = function (FootballMatch $m, $h, $a) use ($ds) {
            MatchStatistic::create(['match_id' => $m->id, 'data_source_id' => $ds->id, 'home_corners' => $h, 'away_corners' => $a]);
        };
        $over = $this->match('serie-a', 'finished', self::DAY . ' 12:00:00', 1, 0);   $stat($over, 7, 5);      // 12 > 9.5
        $under = $this->match('serie-a', 'finished', self::DAY . ' 13:00:00', 1, 0);  $stat($under, 4, 3);     // 7 < 9.5
        $nullHalf = $this->match('serie-a', 'finished', self::DAY . ' 14:00:00', 1, 0); $stat($nullHalf, 6, null);
        $zero = $this->match('serie-a', 'finished', self::DAY . ' 15:00:00', 1, 0);   $stat($zero, 0, 0);       // 0+0 = not recorded in these feeds
        $noStats = $this->match('serie-a', 'finished', self::DAY . ' 16:00:00', 1, 0);
        foreach ([$over, $under, $nullHalf, $zero, $noStats] as $m) {
            $this->preview($m, 'corner');
        }

        $html = $this->html('mercato=corner');
        $panelActual = fn (FootballMatch $m) => preg_match_all('/rb-opt [^"]*rb-opt--actual[^>]*data-actual="1"[^>]*><span class="rb-opt__l">(Over|Under)</', $this->card($html, $m), $mm) ? $mm[1] : [];

        $this->assertSame(['Over'], $panelActual($over));
        $this->assertSame(['Under'], $panelActual($under));
        $this->assertSame([], $panelActual($nullHalf), 'one side missing: no outcome');
        $this->assertSame([], $panelActual($zero), '0+0 treated as not recorded');
        $this->assertSame([], $panelActual($noStats), 'no statistics at all: no outcome, not Under');

        // GOAL uses the final score, which is always real data: 1-0 = 1 goal = Under 2.5
        $goal = $this->html();
        $this->assertSame(0, preg_match('/rb-opt--actual/', $this->card($goal, $over)), 'no GOAL panel without a stored 1X2 row');
    }

    public function test_experimental_out_of_sample_and_limited_history_labels_are_kept_and_corner_null_status_is_not_validation(): void
    {
        $core = $this->match('serie-a', 'scheduled', self::DAY . ' 15:00:00');
        $this->preview($core, 'corner');                                           // model_status NULL (corner artifact carries no status)
        $uefa = $this->match('uefa-champions-league', 'scheduled', self::DAY . ' 18:00:00');
        $this->preview($uefa, 'corner', ['scope' => 'uefa_extended']);
        $limited = $this->match('serie-a', 'scheduled', self::DAY . ' 20:45:00');
        $this->preview($limited, 'corner', ['meta_json' => ['features' => ['h_n10' => 3, 'a_n10' => 9]]]);
        $both = $this->match('uefa-europa-league', 'scheduled', self::DAY . ' 21:00:00');
        $this->preview($both, 'corner', ['scope' => 'uefa_extended', 'meta_json' => ['features' => ['h_n10' => 2, 'a_n10' => 9]]]);

        $html = $this->html('mercato=corner');

        $c = $this->card($html, $core);
        $this->assertStringContainsString('Sperimentale', $c, 'NULL model_status does not make Corner validated');
        $this->assertStringNotContainsString('Fuori campione', $c);
        $this->assertStringNotContainsString('Storico limitato', $c);
        $this->assertStringContainsString('Fuori campione', $this->card($html, $uefa));
        $this->assertStringContainsString('Storico limitato', $this->card($html, $limited));
        $b = $this->card($html, $both);   // out of sample AND limited: both kept, as separate tags
        $this->assertStringContainsString('>Fuori campione</span>', $b);
        $this->assertStringContainsString('>Storico limitato</span>', $b);
        // GOAL market keeps the previous behaviour: no statistical-family flags
        $this->prediction($core);
        $this->assertStringNotContainsString('home-market-flags', $this->card($this->html(), $core));
    }

    private function group(string $html, string $slug): string
    {
        $from = strpos($html, 'data-competition="' . $slug . '"');
        $this->assertNotFalse($from, $slug);
        $next = strpos($html, '<section class="rb-group"', $from);

        return substr($html, $from, $next === false ? null : $next - $from);
    }

    public function test_flags_common_to_the_competition_move_to_the_shared_header_and_individual_warnings_stay_on_the_card(): void
    {
        $core = $this->match('serie-a', 'scheduled', self::DAY . ' 15:00:00');
        $this->preview($core, 'corner');
        $limited = $this->match('serie-a', 'scheduled', self::DAY . ' 18:00:00');
        $this->preview($limited, 'corner', ['meta_json' => ['features' => ['h_n10' => 3, 'a_n10' => 9]]]);
        $uefa = $this->match('uefa-champions-league', 'scheduled', self::DAY . ' 21:00:00');
        $this->preview($uefa, 'corner', ['scope' => 'uefa_extended']);
        $this->prediction($uefa);

        $html = $this->html('mercato=corner');
        $serie = $this->group($html, 'serie-a');
        $cl = $this->group($html, 'uefa-champions-league');

        // shared header: Sperimentale always for a statistical market, Fuori campione only when EVERY card of the competition is out of sample
        preg_match('/data-testid="home-cols-flags">(.*?)<\/span><\/span><\/span>/s', $serie, $h1);
        $this->assertStringContainsString('Sperimentale', $h1[1]);
        $this->assertStringNotContainsString('Fuori campione', $h1[1], 'core league: not out of sample');
        $this->assertStringNotContainsString('home-cols-flags-x12', $serie);
        $this->assertStringContainsString('Sperimentale</span><span class="rb-mkt__tag rb-mkt__tag--exp" title="Modello addestrato sulle 5 leghe principali e applicato alle coppe UEFA fuori campione.">Fuori campione', $cl);
        $this->assertStringContainsString('home-cols-flags-x12', $cl, 'UEFA 1X2 is experimental too: flagged once in the 1X2 column header');

        // the per-card copies of the common flags are marked so phones (no shared header) still show them
        $this->assertMatchesRegularExpression('/rb-mkt__tag--exp rb-flag--common"[^>]*>Sperimentale/', $this->card($html, $core));
        $this->assertMatchesRegularExpression('/rb-mkt__tag--exp rb-flag--common"[^>]*>Fuori campione/', $this->card($html, $uefa));
        // a limited history is individual: only on the card concerned, never marked as common
        $this->assertStringContainsString('data-testid="home-limited"', $this->card($html, $limited));
        $this->assertStringNotContainsString('home-limited', $this->card($html, $core));
        $this->assertDoesNotMatchRegularExpression('/rb-flag--common[^>]*data-testid="home-limited"/', $this->card($html, $limited));
        // GOAL: no statistical-family flags in the header
        $this->assertStringNotContainsString('home-cols-flags"', $this->group($this->html(), 'serie-a'));
    }

    public function test_selector_has_its_title_and_the_thresholds_on_a_separate_row(): void
    {
        $html = $this->html('mercato=sot');

        $this->assertStringContainsString('<h2 class="rb-mk__title" id="rb-mk-title">Mercati statistici</h2>', $html);
        $this->assertLessThan(strpos($html, 'rb-mk__row rb-mk__row--lines'), strpos($html, 'rb-mk__row rb-mk__row--market'));
        $this->assertStringContainsString('Soglia Over/Under', $html);
        // the rows exist (and are the same ones) for every market: the structure, hence the height, does not depend on it
        foreach (['goal', 'corner', 'sot', 'falli', 'gialli'] as $mk) {
            $h = $this->html("mercato={$mk}");
            $this->assertSame(1, substr_count($h, 'class="rb-mk__row rb-mk__row--market"'));
            $this->assertSame(1, substr_count($h, 'class="rb-mk__row rb-mk__row--lines"'));
            $this->assertSame(5, substr_count($h, 'data-market-option='));
        }
    }

    public function test_national_leagues_get_no_market_and_keep_the_analysis_label(): void
    {
        config(['api-football.results_only_competitions' => [88 => 'netherlands-eredivisie'], 'api-football.national_import.league_ids' => [88]]);
        $nat = $this->match('netherlands-eredivisie');
        $this->preview($nat, 'corner');                                         // even a stray row must not surface

        foreach (['', 'mercato=corner', 'mercato=falli'] as $q) {
            $card = $this->card($this->html($q), $nat);
            $this->assertStringContainsString('Analisi partita', $card, $q);
            $this->assertStringNotContainsString('data-testid="home-market"', $card);
            $this->assertStringNotContainsString('data-testid="home-probs"', $card);
        }
    }

    public function test_the_selector_costs_one_query_and_never_grows_with_matches_nor_runs_feature_builders(): void
    {
        $first = $this->match('serie-a', 'scheduled', self::DAY . ' 10:00:00');
        $this->seedFamilies($first);

        $count = function (string $q) {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->html($q);
            $log = DB::getQueryLog();
            DB::disableQueryLog();

            return $log;
        };
        $goal = $count('mercato=goal');
        $corner1 = $count('mercato=corner');
        $this->assertSame(count($goal) + 1, count($corner1), 'exactly one extra query (match_stat_previews) for a statistical market');
        $this->assertCount(1, array_filter($corner1, fn ($q) => str_contains($q['query'], 'match_stat_previews')));

        for ($i = 11; $i < 23; $i++) {
            $this->seedFamilies($this->match($i % 2 ? 'serie-a' : 'premier-league', 'scheduled', self::DAY . " {$i}:30:00"));
        }
        $corner13 = $count('mercato=corner');
        $this->assertSame(count($corner1), count($corner13), 'same number of queries with 13 matches as with 1');
        foreach (['match_statistics', 'match_lineups', 'match_events', 'match_player_statistics'] as $table) {
            $this->assertSame([], array_values(array_filter($corner13, fn ($q) => str_contains($q['query'], $table))), "no {$table} read on the home when nothing is finished");
        }
    }

    public function test_finished_matches_add_a_constant_number_of_queries_for_the_real_statistic(): void
    {
        $count = function () {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->html('mercato=corner');
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        foreach ([0, 1] as $i) {
            $m = $this->match('serie-a', 'finished', self::DAY . " 1{$i}:00:00", 1, 0);
            $this->preview($m, 'corner');
        }
        $few = $count();
        for ($i = 2; $i < 12; $i++) {
            $m = $this->match('serie-a', 'finished', self::DAY . ' ' . (10 + $i) . ':00:00', 1, 0);
            $this->preview($m, 'corner');
        }

        $this->assertSame($few, $count(), 'statistics are read in one batch, not per finished match');
    }

    public function test_the_home_is_read_only_and_generates_nothing(): void
    {
        $m = $this->match();
        $this->seedFamilies($m);
        $before = [MatchStatPreview::count(), Prediction::count(), MatchStatPreview::max('updated_at'), Prediction::max('updated_at')];

        foreach (['', 'mercato=corner', 'mercato=gialli&soglia=4.5'] as $q) {
            $this->html($q);
        }

        $this->assertEquals($before, [MatchStatPreview::count(), Prediction::count(), MatchStatPreview::max('updated_at'), Prediction::max('updated_at')]);
    }

    public function test_configured_lines_match_the_model_artifacts(): void
    {
        $dir = base_path('tools/models');
        $art = fn (string $f) => json_decode((string) file_get_contents("{$dir}/{$f}.json"), true);

        $this->assertSame($art('corner_nb_copula_v1')['thresholds'], config('stat-previews.lines.corner'));
        $this->assertSame($art('sot_nb_v1')['total_lines'], config('stat-previews.lines.sot'));
        $this->assertSame($art('fouls_nb_v1')['total_lines'], config('stat-previews.lines.fouls'));
        $this->assertSame($art('yellows_binomial_v1')['total_lines'], config('stat-previews.lines.yellows'));
        foreach (['corner', 'sot', 'fouls', 'yellows'] as $f) {
            $this->assertContains((float) config("stat-previews.main_lines.{$f}"), array_map('floatval', config("stat-previews.lines.{$f}")), "{$f} default line is a supported line");
        }
    }
}
