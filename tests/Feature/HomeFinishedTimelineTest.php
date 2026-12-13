<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Country;
use App\Models\DataSource;
use App\Models\FootballMatch;
use App\Models\MatchEvent;
use App\Models\Season;
use App\Models\Team;
use App\Services\Matches\HomeFinishedTimeline;
use Database\Seeders\ApiFootballDataSourceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Home, finished matches: goal / red-card timeline between the result and the statistics, the honest halves fallback and the
 * winner emphasis. A timeline is drawn only when the recorded goals reproduce the final score (own_goal credited to the
 * benefiting team); otherwise the halves summary from the stored scores. One events query for the whole page.
 */
class HomeFinishedTimelineTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-11-28';

    private Country $country;
    private Team $a;
    private Team $b;
    private DataSource $ds;
    private int $key = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-29 12:00:00', 'Europe/Rome'));
        $this->seed(ApiFootballDataSourceSeeder::class);
        $this->ds = DataSource::where('slug', 'api-football')->firstOrFail();
        $this->country = Country::create(['name' => 'Italy', 'football_code' => 'IT']);
        $this->a = Team::create(['name' => 'Napoli', 'country_id' => $this->country->id]);
        $this->b = Team::create(['name' => 'Frosinone', 'country_id' => $this->country->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function match(int $hg, int $ag, ?int $hht = null, ?int $aht = null, string $at = '18:00:00'): FootballMatch
    {
        $comp = Competition::where('slug', 'serie-a')->first() ?? Competition::create(['country_id' => $this->country->id, 'name' => 'Serie A', 'slug' => 'serie-a', 'format' => 'league', 'is_active' => true]);
        $season = Season::firstOrCreate(['competition_id' => $comp->id, 'year_start' => 2026], ['name' => '2026/27', 'year_end' => 2027]);

        return FootballMatch::create(['competition_id' => $comp->id, 'season_id' => $season->id, 'home_team_id' => $this->a->id, 'away_team_id' => $this->b->id,
            'kickoff_at' => Carbon::parse(self::DAY . ' ' . $at, 'Europe/Rome')->utc(), 'status' => 'finished',
            'home_score_ft' => $hg, 'away_score_ft' => $ag, 'home_score_ht' => $hht, 'away_score_ht' => $aht]);
    }

    private function event(FootballMatch $m, string $type, int $minute, Team $team, string $player = 'P', ?string $label = null, array $detail = []): void
    {
        MatchEvent::create(['match_id' => $m->id, 'data_source_id' => $this->ds->id, 'event_type' => $type, 'minute' => $minute, 'minute_label' => $label ?? (string) $minute,
            'team_id' => $team->id, 'player_external_id' => 'x' . $this->key, 'player_name' => $player, 'detail' => $detail, 'source_event_key' => 'k' . $this->key++]);
    }

    private function build(FootballMatch ...$m): array
    {
        return app(HomeFinishedTimeline::class)->build(collect($m));
    }

    public function test_goals_and_red_cards_are_placed_by_minute_and_side_when_they_reproduce_the_score(): void
    {
        $m = $this->match(2, 1, 1, 0);
        $this->event($m, 'goal', 18, $this->a, 'Osimhen');
        $this->event($m, 'goal', 45, $this->b, 'Rossi', '45+2', ['api_detail' => 'Penalty']);
        $this->event($m, 'red_card', 60, $this->b, 'Bianchi');
        $this->event($m, 'own_goal', 81, $this->a, 'Verdi');   // own goal: the provider credits the BENEFITING team

        $t = $this->build($m)[$m->id];

        $this->assertSame('events', $t['mode']);
        $this->assertSame(90, $t['end']);
        $this->assertSame([['home', 'goal', 20.0], ['away', 'goal', 50.0], ['away', 'red', 66.7], ['home', 'goal', 90.0]],
            array_map(fn ($k) => [$k['side'], $k['kind'], $k['pos']], $t['marks']));
        $this->assertSame("45+2' Gol Rossi (rigore)", $t['marks'][1]['title']);
        $this->assertSame("81' Gol Verdi (autogol)", $t['marks'][3]['title']);
        $this->assertSame("60' Espulsione Bianchi", $t['marks'][2]['title']);
    }

    public function test_events_that_do_not_reproduce_the_score_fall_back_to_the_halves_summary(): void
    {
        $missing = $this->match(2, 0, 0, 0);
        $this->event($missing, 'goal', 70, $this->a);   // one goal missing from the feed

        $t = $this->build($missing)[$missing->id];

        $this->assertSame(['mode' => 'halves', 'first' => [0, 0], 'second' => [2, 0], 'tag' => null], $t);
    }

    public function test_halves_tags_only_when_they_really_happened_and_nothing_without_half_time_scores(): void
    {
        $comeback = $this->match(2, 1, 0, 1, '12:00:00');
        $rout = $this->match(1, 4, 0, 3, '13:00:00');
        $plain = $this->match(1, 0, 1, 0, '14:00:00');
        $noHt = $this->match(3, 1, null, null, '15:00:00');

        $t = $this->build($comeback, $rout, $plain, $noHt);

        $this->assertSame('Rimonta', $t[$comeback->id]['tag']);
        $this->assertSame('Goleada', $t[$rout->id]['tag']);
        $this->assertNull($t[$plain->id]['tag']);
        $this->assertArrayNotHasKey($noHt->id, $t, 'no events and no half-time score: nothing is drawn');
    }

    public function test_a_goalless_draw_is_an_empty_axis_and_extra_time_extends_the_axis_to_120(): void
    {
        $nil = $this->match(0, 0, 0, 0, '12:00:00');
        $et = $this->match(1, 0, 0, 0, '13:00:00');
        $this->event($et, 'goal', 105, $this->a);

        $t = $this->build($nil, $et);

        $this->assertSame(['mode' => 'events', 'end' => 90, 'marks' => []], $t[$nil->id]);
        $this->assertSame(120, $t[$et->id]['end']);
        $this->assertSame(87.5, $t[$et->id]['marks'][0]['pos']);
    }

    public function test_shootout_penalties_are_neither_drawn_nor_counted_and_the_axis_shows_extra_time(): void
    {
        $m = $this->match(1, 1, 0, 0);
        $this->event($m, 'goal', 59, $this->b);
        $this->event($m, 'goal', 90, $this->a, 'P', '90+7');
        foreach ([1, 2, 3] as $i) {
            $this->event($m, 'goal', 120, $i % 2 ? $this->a : $this->b, 'P', '120+' . $i, ['comments' => 'Penalty Shootout']);
        }

        $t = $this->build($m)[$m->id];

        $this->assertSame('events', $t['mode']);
        $this->assertSame(120, $t['end']);
        $this->assertCount(2, $t['marks']);
    }

    public function test_close_goals_of_the_same_side_are_stacked_on_a_second_lane_never_moved_in_time(): void
    {
        $m = $this->match(3, 0, 0, 0);
        $this->event($m, 'goal', 60, $this->a);
        $this->event($m, 'goal', 63, $this->a);
        $this->event($m, 'goal', 80, $this->a);

        $marks = $this->build($m)[$m->id]['marks'];

        $this->assertSame([[66.7, 0], [70.0, 1], [88.9, 0]], array_map(fn ($k) => [$k['pos'], $k['lane']], $marks));
    }

    public function test_the_home_renders_timeline_halves_and_winner_with_one_events_query(): void
    {
        $tl = $this->match(2, 1, 1, 0, '12:00:00');
        $this->event($tl, 'goal', 18, $this->a, 'Osimhen');
        $this->event($tl, 'goal', 50, $this->b, 'Rossi');
        $this->event($tl, 'goal', 77, $this->a, 'Kvara');
        $halves = $this->match(1, 3, 1, 0, '15:00:00');
        $draw = $this->match(1, 1, 0, 0, '18:00:00');

        DB::enableQueryLog();
        $html = $this->get('/?date=' . self::DAY)->assertOk()->getContent();
        $eventQueries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from `match_events`'))->count();
        DB::disableQueryLog();

        $card = fn (FootballMatch $m) => substr($html, $p = strpos($html, 'href="' . route('matches.show', $m) . '"'), strpos($html, '</a>', $p) - $p);

        $c = $card($tl);
        $this->assertStringContainsString('data-testid="home-timeline" role="img" aria-label="18&#039; Gol Osimhen, 50&#039; Gol Rossi, 77&#039; Gol Kvara"', $c);
        $this->assertSame(3, substr_count($c, 'class="rb-tl__mk '));
        $this->assertStringContainsString('<div class="rb-row__team is-win">', $c);
        $this->assertStringContainsString('<div class="rb-row__team is-loss">', $c);

        $h = $card($halves);
        $this->assertStringContainsString('data-testid="home-halves"', $h);
        $this->assertStringContainsString('aria-label="Primo tempo 1 a 0, secondo tempo 0 a 3, Rimonta"', $h);
        $this->assertStringContainsString('data-testid="home-halves-tag">Rimonta<', $h);

        $d = $card($draw);
        $this->assertStringNotContainsString('is-win', $d, 'a draw highlights nobody');
        $this->assertStringNotContainsString('is-loss', $d);

        $this->assertLessThanOrEqual(1, $eventQueries, 'one events query for the whole page');
        $this->assertStringContainsString('@media (prefers-reduced-motion: no-preference) { .rb-tl__mk { animation:', $html);
    }
}
