<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Country;
use App\Models\DataSource;
use App\Models\FootballMatch;
use App\Models\GoalOddsSnapshot;
use App\Models\OddsSnapshot;
use App\Models\Season;
use App\Models\Team;
use App\Services\Odds\HomeOddsObservatory;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Fase 6A - home "Osservatorio Quote": selection, bookmaker priority/fallback, incomplete/incoherent/stale/kickoff-changed snapshots, flag, query budget. DB only. */
class HomeOddsObservatoryTest extends TestCase
{
    use RefreshDatabase;

    private const NOW = '2026-11-28 12:00:00';   // UTC = 13:00 Europe/Rome, Saturday: "today" = 28/11, "tomorrow" = 29/11

    private Country $country;
    private DataSource $ds;
    private int $teamSeq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
        $this->country = Country::create(['name' => 'Italy', 'football_code' => 'IT']);
        $this->ds = DataSource::firstOrCreate(['slug' => 'api-football'], ['name' => 'API-Football', 'source_type' => 'api']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function team(): Team
    {
        return Team::create(['name' => 'Team ' . (++$this->teamSeq), 'country_id' => $this->country->id]);
    }

    /** $at is Europe/Rome local time */
    private function match(string $slug = 'serie-a', string $at = '2026-11-28 20:45:00', string $status = 'scheduled'): FootballMatch
    {
        $comp = Competition::where('slug', $slug)->first() ?? Competition::create(['country_id' => $this->country->id, 'name' => ucwords(str_replace('-', ' ', $slug)), 'slug' => $slug, 'format' => 'league', 'is_active' => true]);
        $season = Season::firstOrCreate(['competition_id' => $comp->id, 'year_start' => 2026], ['name' => '2026/27', 'year_end' => 2027]);

        return FootballMatch::create(['competition_id' => $comp->id, 'season_id' => $season->id, 'home_team_id' => $this->team()->id, 'away_team_id' => $this->team()->id,
            'kickoff_at' => Carbon::parse($at, 'Europe/Rome')->utc(), 'status' => $status]);
    }

    private function oneX2(FootballMatch $m, int $bm = 8, string $name = 'Bet365', array $o = [], int $minutesAgo = 30): OddsSnapshot
    {
        return OddsSnapshot::create(array_merge([
            'match_id' => $m->id, 'data_source_id' => $this->ds->id, 'bookmaker_id' => $bm, 'bookmaker_name' => $name, 'bet_id' => 1, 'bet_name' => 'Match Winner',
            'home_odd' => 2.10, 'draw_odd' => 3.40, 'away_odd' => 3.60, 'provider_updated_at' => Carbon::now()->subMinutes($minutesAgo + 60),
            'fetched_at' => Carbon::now()->subMinutes($minutesAgo), 'kickoff_at' => $m->kickoff_at,
        ], $o));
    }

    /** One complete Over/Under 2.5 observation (two rows, one observation_id). */
    private function ou(FootballMatch $m, int $bm = 8, string $name = 'Bet365', array $o = [], int $minutesAgo = 30, float $over = 1.85, float $under = 1.95): string
    {
        $obs = (string) Str::uuid();
        foreach (['over' => $over, 'under' => $under] as $sel => $odd) {
            GoalOddsSnapshot::create(array_merge([
                'match_id' => $m->id, 'data_source_id' => $this->ds->id, 'observation_id' => $obs, 'bookmaker_id' => $bm, 'bookmaker_name' => $name, 'bet_id' => 5, 'bet_name' => 'Goals Over/Under',
                'market' => 'total_goals', 'selection' => $sel, 'line' => 2.5, 'provider_label' => ucfirst($sel) . ' 2.5', 'odd' => $odd,
                'provider_updated_at' => Carbon::now()->subMinutes($minutesAgo + 60), 'fetched_at' => Carbon::now()->subMinutes($minutesAgo), 'kickoff_at' => $m->kickoff_at,
            ], $o));
        }

        return $obs;
    }

    private function full(FootballMatch $m): void
    {
        $this->oneX2($m);
        $this->ou($m);
    }

    private function events(): array
    {
        return app(HomeOddsObservatory::class)->build()['events'];
    }

    private function ids(): array
    {
        return array_column($this->events(), 'match_id');
    }

    public function test_the_component_is_disabled_by_default_outside_the_local_environment(): void
    {
        $this->assertFalse(config('odds-observatory.enabled'), 'testing env: off unless ODDS_OBSERVATORY_ENABLED is set');
    }

    public function test_only_scheduled_matches_in_the_next_24_effective_hours_are_selected(): void
    {
        // NOW = 12:00 UTC (13:00 Rome): the window is (12:00 UTC 28/11, 12:00 UTC 29/11]
        $today = $this->match('serie-a', '2026-11-28 20:45:00');
        $edgeIn = $this->match('serie-a', '2026-11-29 13:00:00');          // exactly +24h (12:00 UTC): in
        $edgeOut = $this->match('serie-a', '2026-11-29 13:01:00');         // +24h 1min: out, although still "tomorrow" in Rome
        $justAfterNow = $this->match('serie-a', '2026-11-28 13:01:00');    // +1min: in
        $past = $this->match('serie-a', '2026-11-28 12:00:00');            // 11:00 UTC < now: out
        $live = $this->match('serie-a', '2026-11-28 19:00:00', 'live');
        $finished = $this->match('serie-a', '2026-11-28 21:00:00', 'finished');
        $postponed = $this->match('serie-a', '2026-11-28 21:15:00', 'postponed');
        foreach ([$today, $edgeIn, $edgeOut, $justAfterNow, $past, $live, $finished, $postponed] as $m) {
            $this->full($m);
        }

        $this->assertEqualsCanonicalizing([$today->id, $edgeIn->id, $justAfterNow->id], $this->ids());
    }

    public function test_round_robin_across_competitions_with_no_cap_and_chronological_order_inside_each(): void
    {
        $ligue = $this->match('ligue-1', '2026-11-28 15:00:00');
        $serieB = $this->match('serie-a', '2026-11-28 18:00:00');
        $serieA = $this->match('serie-a', '2026-11-28 18:00:00');    // same competition and kickoff: match id decides
        $ucl = $this->match('uefa-champions-league', '2026-11-29 12:00:00');
        $other = $this->match('eredivisie', '2026-11-28 14:00:00');
        foreach ([$ligue, $serieB, $serieA, $ucl, $other] as $m) {
            $this->full($m);
        }

        // Round 1: one per competition (UEFA, Serie A, Ligue 1, then the unlisted one); round 2: the second Serie A match. Nothing is cut.
        $this->assertSame([$ucl->id, $serieB->id, $ligue->id, $other->id, $serieA->id], $this->ids());

        // A partial match does not displace or reorder anything: it is listed in its competition's round
        $partial = $this->match('premier-league', '2026-11-28 13:30:00');
        $this->oneX2($partial);
        $this->assertSame([$ucl->id, $partial->id, $serieB->id, $ligue->id, $other->id, $serieA->id], $this->ids());
    }

    public function test_many_events_are_all_listed_without_a_limit(): void
    {
        foreach (range(1, 20) as $i) {
            $this->full($this->match($i % 2 ? 'serie-a' : 'la-liga', '2026-11-28 ' . (14 + intdiv($i, 3)) . ':' . sprintf('%02d', ($i * 7) % 60) . ':00'));
        }

        $this->assertCount(20, $this->events());
    }

    public function test_round_robin_does_not_invent_events_and_keeps_chronological_order_inside_a_competition(): void
    {
        $late = $this->match('serie-a', '2026-11-28 23:00:00');
        $early = $this->match('serie-a', '2026-11-28 18:00:00');
        $pl = $this->match('premier-league', '2026-11-29 11:00:00');
        foreach ([$late, $early, $pl] as $m) {
            $this->full($m);
        }

        $this->assertSame([$pl->id, $early->id, $late->id], $this->ids());      // PL (priority) / Serie A early / Serie A late: nothing else
    }

    public function test_partial_matches_are_listed_and_the_missing_market_is_flagged_not_invented(): void
    {
        $a = $this->match('serie-a', '2026-11-28 18:00:00');
        $this->full($a);
        $b = $this->match('la-liga', '2026-11-28 19:00:00');
        $this->oneX2($b);
        $c = $this->match('bundesliga', '2026-11-28 20:00:00');
        $this->ou($c);

        $events = $this->events();
        $this->assertSame([$a->id, $b->id, $c->id], array_column($events, 'match_id'));
        $this->assertNull($events[1]['markets']['ou25']);
        $this->assertNotNull($events[1]['markets']['1x2']);
        $this->assertNull($events[2]['markets']['1x2']);
    }

    public function test_bet365_wins_and_the_fallback_follows_the_configured_order_independently_per_market(): void
    {
        $m = $this->match();
        $this->oneX2($m, 4, 'Pinnacle', ['home_odd' => 2.00]);
        $this->oneX2($m, 8, 'Bet365', ['home_odd' => 2.20]);
        $this->oneX2($m, 3, 'Betfair', ['home_odd' => 2.30]);
        $this->ou($m, 4, 'Pinnacle');                                    // Over/Under: Bet365 absent -> the first fallback (Pinnacle)
        $this->ou($m, 7, 'William Hill');

        $e = $this->events()[0];
        $this->assertSame('Bet365', $e['markets']['1x2']['bookmaker']);
        $this->assertSame(2.20, $e['markets']['1x2']['home']);
        $this->assertSame('Pinnacle', $e['markets']['ou25']['bookmaker']);

        config(['odds-observatory.bookmakers' => [3, 8]]);               // the order is configuration, and unknown bookmakers (Pinnacle, William Hill) are never used
        $e = $this->events()[0];
        $this->assertSame('Betfair', $e['markets']['1x2']['bookmaker']);
        $this->assertNull($e['markets']['ou25'], 'no configured bookmaker has Over/Under: not borrowed from a non-configured one');
    }

    public function test_a_bookmaker_that_is_not_in_the_list_is_never_used(): void
    {
        $m = $this->match();
        $this->oneX2($m, 11, '1xBet');
        $this->ou($m, 11, '1xBet');

        $this->assertSame([], $this->events());
    }

    public function test_incomplete_or_implausible_markets_are_unavailable_and_the_fallback_takes_over(): void
    {
        $m = $this->match();
        $this->oneX2($m, 8, 'Bet365', ['away_odd' => 1.0]);              // odd not > 1
        $this->oneX2($m, 4, 'Pinnacle');
        $obs = $this->ou($m, 8, 'Bet365');
        GoalOddsSnapshot::where('observation_id', $obs)->where('selection', 'under')->delete();   // only Over left: incomplete
        $this->ou($m, 4, 'Pinnacle', [], 30, 1.80, 2.00);

        $e = $this->events()[0];
        $this->assertSame('Pinnacle', $e['markets']['1x2']['bookmaker']);
        $this->assertSame('Pinnacle', $e['markets']['ou25']['bookmaker']);
        $this->assertSame(1.80, $e['markets']['ou25']['over']);

        $n = $this->match('serie-a', '2026-11-28 21:00:00');
        $this->oneX2($n, 8, 'Bet365', ['home_odd' => 1.2, 'draw_odd' => 1.2, 'away_odd' => 1.2]);   // implied sum 2.5: not a market
        $this->assertNotContains($n->id, $this->ids());
    }

    public function test_an_incoherent_over_under_observation_is_ignored_and_an_older_coherent_one_of_the_same_bookmaker_is_used(): void
    {
        $m = $this->match();
        $this->oneX2($m);
        $good = $this->ou($m, 8, 'Bet365', [], 120, 1.70, 2.10);          // older but complete
        // newer observation mixes: Over from one observation, Under from another instant (different fetched_at) -> not one coherent pair
        $obs = (string) Str::uuid();
        GoalOddsSnapshot::create(['match_id' => $m->id, 'data_source_id' => $this->ds->id, 'observation_id' => $obs, 'bookmaker_id' => 8, 'bookmaker_name' => 'Bet365', 'bet_id' => 5, 'bet_name' => 'x',
            'market' => 'total_goals', 'selection' => 'over', 'line' => 2.5, 'provider_label' => 'Over 2.5', 'odd' => 1.5, 'fetched_at' => Carbon::now()->subMinutes(10), 'kickoff_at' => $m->kickoff_at]);
        GoalOddsSnapshot::create(['match_id' => $m->id, 'data_source_id' => $this->ds->id, 'observation_id' => $obs, 'bookmaker_id' => 8, 'bookmaker_name' => 'Bet365', 'bet_id' => 5, 'bet_name' => 'x',
            'market' => 'total_goals', 'selection' => 'under', 'line' => 2.5, 'provider_label' => 'Under 2.5', 'odd' => 2.6, 'fetched_at' => Carbon::now()->subMinutes(11), 'kickoff_at' => $m->kickoff_at]);

        $ou = $this->events()[0]['markets']['ou25'];
        $this->assertSame(1.70, $ou['over']);
        $this->assertSame(2.10, $ou['under']);
        $this->assertNotNull($good);
    }

    public function test_other_lines_and_other_markets_are_not_read_as_over_under_2_5(): void
    {
        $m = $this->match();
        $this->ou($m, 8, 'Bet365', ['line' => 3.5]);
        $this->ou($m, 8, 'Bet365', ['market' => 'btts']);

        $this->assertSame([], $this->events());
    }

    public function test_stale_observations_are_not_shown_as_current_fetched_at_and_provider_time_are_judged_separately(): void
    {
        $fresh = $this->match('serie-a', '2026-11-28 18:00:00');
        $this->full($fresh);                                               // 30 minutes old
        $old = $this->match('serie-a', '2026-11-28 19:00:00');
        $this->oneX2($old, 8, 'Bet365', [], 7 * 60);                       // received 7 h ago > 6 h
        $this->ou($old, 8, 'Bet365', [], 7 * 60);
        $providerOld = $this->match('serie-a', '2026-11-28 20:00:00');
        $this->oneX2($providerOld, 8, 'Bet365', ['provider_updated_at' => Carbon::now()->subHours(13)]);   // we fetched it now, but the provider block is 13 h old
        $this->ou($providerOld, 8, 'Bet365', ['provider_updated_at' => Carbon::now()->subHours(13)]);
        $noProvider = $this->match('serie-a', '2026-11-28 21:00:00');
        $this->oneX2($noProvider, 8, 'Bet365', ['provider_updated_at' => null]);

        $ids = $this->ids();
        $this->assertContains($fresh->id, $ids);
        $this->assertNotContains($old->id, $ids);
        $this->assertNotContains($providerOld->id, $ids);
        $this->assertContains($noProvider->id, $ids, 'a missing provider time is not a reason to hide a fresh fetch');

        $e = collect($this->events())->firstWhere('match_id', $fresh->id);
        $this->assertTrue($e['markets']['1x2']['fetched_at']->eq(Carbon::now()->subMinutes(30)));
        $this->assertTrue($e['markets']['1x2']['provider_updated_at']->eq(Carbon::now()->subMinutes(90)));

        config(['odds-observatory.max_age_hours' => 8]);                   // the age limit is configurable
        $this->assertContains($old->id, $this->ids());
    }

    public function test_snapshots_of_a_changed_kickoff_or_not_certified_pre_match_are_excluded(): void
    {
        $moved = $this->match('serie-a', '2026-11-28 21:00:00');
        $this->oneX2($moved, 8, 'Bet365', ['kickoff_at' => $moved->kickoff_at->copy()->subDay()]);       // taken when the match was another day
        $this->ou($moved, 8, 'Bet365', ['kickoff_at' => $moved->kickoff_at->copy()->addHours(2)]);
        $late = $this->match('serie-a', '2026-11-28 20:00:00');
        $this->oneX2($late, 8, 'Bet365', ['kickoff_at' => Carbon::now()->subMinutes(40)]);               // fetched_at >= stored kickoff: not pre-match
        $okAfterMove = $this->match('serie-a', '2026-11-28 22:00:00');
        $this->oneX2($okAfterMove, 8, 'Bet365', ['kickoff_at' => $okAfterMove->kickoff_at->copy()->addHour()], 200);   // old one with the OLD kickoff
        $this->oneX2($okAfterMove, 4, 'Pinnacle');                                                       // current one with the right kickoff

        $this->assertSame([$okAfterMove->id], $this->ids());
        $this->assertSame('Pinnacle', $this->events()[0]['markets']['1x2']['bookmaker']);
    }

    public function test_page_is_unchanged_when_the_flag_is_off_and_renders_the_box_with_source_and_timestamps_when_on(): void
    {
        $m = $this->match('serie-a', '2026-11-28 20:45:00');
        $this->full($m);

        $off = $this->get(route('home', absolute: false))->assertOk()->getContent();
        $this->assertStringNotContainsString('odds-observatory', $off);
        $this->assertStringContainsString('data-testid="home-tips"', $off);

        config(['odds-observatory.enabled' => true]);
        $on = $this->get(route('home', absolute: false))->assertOk()->getContent();
        $box = substr($on, strpos($on, 'data-testid="odds-observatory"'));
        $box = substr($box, 0, strpos($box, '</section>'));

        $this->assertStringContainsString('Osservatorio Quote', $box);
        $this->assertStringContainsString('Prossime 24h', $box);
        $this->assertStringContainsString('data-obs-filter', $box);
        $this->assertStringContainsString('Tutte le competizioni', $box);
        $this->assertStringContainsString('data-comp="' . $m->competition_id . '"', $box);
        $this->assertStringContainsString('1 evento', $box);
        $this->assertStringContainsString('Serie A', $box);
        $this->assertSame(1, substr_count($box, 'data-testid="odds-event"'));
        $this->assertStringContainsString('2.10', $box);
        $this->assertStringContainsString('1.85', $box);
        $this->assertStringContainsString('data-obs-scroll', $box);
        $this->assertStringNotContainsString('data-obs-more', $box, 'no scroll hint with fewer events than the visible ones');
        $this->assertStringContainsString('<b>Bet365</b> · rilevata 12:30', $box);          // 11:30 UTC = 12:30 Rome
        $this->assertStringContainsString('agg. 11:30', $box);                   // provider 10:30 UTC
        $this->assertSame(2, substr_count($box, 'data-testid="odds-source"'), 'bookmaker and time for each market');
        $this->assertStringContainsString('API-Football', $box);
        $this->assertStringContainsString('vietato ai minori', $box);
        $this->assertStringContainsString('href="' . route('matches.show', $m) . '"', $box);
        $this->assertStringNotContainsString('href="http', str_replace('href="' . url('/'), 'href="', $box), 'no external link to a bookmaker (internal links only)');
        $this->assertDoesNotMatchRegularExpression('/scommetti|bonus|iscriviti|registrati|offerta/i', preg_replace('/senza alcuna offerta di scommessa/', '', $box));
        $this->assertStringContainsString('robetting-odds.js', $on);
    }

    public function test_more_events_than_the_visible_ones_show_the_scroll_hint_the_filter_and_a_focusable_list(): void
    {
        foreach (['serie-a', 'la-liga', 'serie-a', 'la-liga', 'serie-a', 'la-liga', 'serie-a'] as $i => $slug) {
            $this->full($this->match($slug, '2026-11-28 ' . (15 + $i) . ':00:00'));
        }
        $this->full($this->match('bundesliga', '2026-11-28 22:00:00'));
        $this->match('ligue-1', '2026-11-28 21:00:00');                      // no stored quotes: not listed, not offered by the filter
        config(['odds-observatory.enabled' => true]);
        $html = $this->get(route('home', absolute: false))->assertOk()->getContent();

        $this->assertSame(8, substr_count($html, 'data-testid="odds-event"'));
        $this->assertStringContainsString('<span data-obs-more>', $html);
        $this->assertStringContainsString('8 eventi', $html);
        $this->assertStringContainsString('scorri per vedere gli altri', $html);
        $this->assertStringContainsString('data-obs-list', $html);
        $this->assertStringContainsString('tabindex="0"', $html);
        $sel = substr($html, strpos($html, 'data-obs-filter'));
        $sel = substr($sel, 0, strpos($sel, '</select>'));
        $this->assertSame(4, substr_count($sel, '<option'), 'all + the three competitions that have events (by competition_id)');
        $this->assertStringNotContainsString('Ligue 1', $sel);
        config(['odds-observatory.visible_events' => 8]);
        $this->assertStringNotContainsString('<span data-obs-more>', $this->get(route('home', absolute: false))->getContent());
    }

    public function test_unavailable_market_is_flagged_discreetly_and_with_no_valid_data_nothing_is_invented(): void
    {
        config(['odds-observatory.enabled' => true]);
        $empty = $this->get(route('home', absolute: false))->assertOk()->getContent();
        $this->assertStringContainsString('data-testid="odds-empty"', $empty);
        $this->assertStringNotContainsString('data-testid="odds-event"', $empty);

        $m = $this->match();
        $this->oneX2($m);
        $html = $this->get(route('home', absolute: false))->assertOk()->getContent();
        $this->assertStringContainsString('Over/Under 2.5 non disponibile', $html);
        $this->assertStringNotContainsString('1X2 non disponibile', $html);
    }

    public function test_extra_query_budget_is_three_reads_whatever_the_number_of_events(): void
    {
        $day = $this->match('serie-a', '2026-11-28 15:00:00');             // keeps the day's own logo read in both measurements
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('home', absolute: false))->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        $off = $count();
        config(['odds-observatory.enabled' => true]);
        $this->full($day);
        $one = $count();
        foreach (['la-liga', 'bundesliga'] as $slug) {
            $this->full($this->match($slug, '2026-11-28 18:00:00'));
        }
        $three = $count();
        foreach (range(1, 12) as $i) {
            $this->full($this->match($i % 2 ? 'serie-a' : 'premier-league', '2026-11-28 ' . (16 + intdiv($i, 4)) . ':' . sprintf('%02d', $i * 3) . ':00'));
        }
        $fifteen = $count();
        foreach (range(1, 6) as $i) {
            $this->full($this->match('ligue-1', '2026-11-28 22:' . sprintf('%02d', $i * 5) . ':00'));
        }
        $twentyOne = $count();

        $this->assertSame($off + 3, $one, 'candidates + 1X2 + Over/Under; crests ride on the existing logo read');
        $this->assertSame($one, $three, 'no N+1');
        $this->assertSame($one, $fifteen, '15 events: same budget');
        $this->assertSame($one, $twentyOne, 'more than 15 events: same budget');
    }
}
