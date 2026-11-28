<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Country;
use App\Models\DataSource;
use App\Models\FootballMatch;
use App\Models\GoalOddsSnapshot;
use App\Models\OddsQuoteVerification;
use App\Models\OddsSnapshot;
use App\Models\Season;
use App\Models\Team;
use App\Services\Odds\HomeOddsObservatory;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Fase 6A.4 - the observatory measures freshness from the last effective verification (config odds-observatory.use_verification):
 * usable only for the displayed observation (same snapshot_ref) and the match's current kickoff; the provider age limit is waived only
 * for effectively verified observations; unverified ones keep the conservative rules; an older snapshot is never recovered.
 */
class HomeOddsObservatoryVerificationTest extends TestCase
{
    use RefreshDatabase;

    private const NOW = '2026-11-28 12:00:00';   // UTC (13:00 Rome)

    private Country $country;
    private DataSource $ds;
    private int $teamSeq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
        $this->country = Country::create(['name' => 'Italy', 'football_code' => 'IT']);
        $this->ds = DataSource::firstOrCreate(['slug' => 'api-football'], ['name' => 'API-Football', 'source_type' => 'api']);
        config(['odds-observatory.use_verification' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function match(string $slug = 'serie-a', string $at = '2026-11-28 20:45:00'): FootballMatch
    {
        $comp = Competition::where('slug', $slug)->first() ?? Competition::create(['country_id' => $this->country->id, 'name' => ucwords(str_replace('-', ' ', $slug)), 'slug' => $slug, 'format' => 'league', 'is_active' => true]);
        $season = Season::firstOrCreate(['competition_id' => $comp->id, 'year_start' => 2026], ['name' => '2026/27', 'year_end' => 2027]);
        $teams = [Team::create(['name' => 'Team ' . (++$this->teamSeq), 'country_id' => $this->country->id]), Team::create(['name' => 'Team ' . (++$this->teamSeq), 'country_id' => $this->country->id])];

        return FootballMatch::create(['competition_id' => $comp->id, 'season_id' => $season->id, 'home_team_id' => $teams[0]->id, 'away_team_id' => $teams[1]->id,
            'kickoff_at' => Carbon::parse($at, 'Europe/Rome')->utc(), 'status' => 'scheduled']);
    }

    /** $providerAgo: minutes before NOW the provider updated the block (null = no provider time) */
    private function oneX2(FootballMatch $m, int $minutesAgo = 30, ?int $providerAgo = 90, array $o = [], int $bm = 8, string $name = 'Bet365'): OddsSnapshot
    {
        return OddsSnapshot::create(array_merge([
            'match_id' => $m->id, 'data_source_id' => $this->ds->id, 'bookmaker_id' => $bm, 'bookmaker_name' => $name, 'bet_id' => 1, 'bet_name' => 'Match Winner',
            'home_odd' => 2.10, 'draw_odd' => 3.40, 'away_odd' => 3.60, 'provider_updated_at' => $providerAgo === null ? null : Carbon::now()->subMinutes($providerAgo),
            'fetched_at' => Carbon::now()->subMinutes($minutesAgo), 'kickoff_at' => $m->kickoff_at,
        ], $o));
    }

    private function ou(FootballMatch $m, int $minutesAgo = 30, ?int $providerAgo = 90, array $o = [], float $over = 1.85, float $under = 1.95): string
    {
        $obs = (string) Str::uuid();
        foreach (['over' => $over, 'under' => $under] as $sel => $odd) {
            GoalOddsSnapshot::create(array_merge([
                'match_id' => $m->id, 'data_source_id' => $this->ds->id, 'observation_id' => $obs, 'bookmaker_id' => 8, 'bookmaker_name' => 'Bet365', 'bet_id' => 5, 'bet_name' => 'Goals Over/Under',
                'market' => 'total_goals', 'selection' => $sel, 'line' => 2.5, 'provider_label' => ucfirst($sel) . ' 2.5', 'odd' => $odd,
                'provider_updated_at' => $providerAgo === null ? null : Carbon::now()->subMinutes($providerAgo), 'fetched_at' => Carbon::now()->subMinutes($minutesAgo), 'kickoff_at' => $m->kickoff_at,
            ], $o));
        }

        return $obs;
    }

    private function verify(FootballMatch $m, string $ref, int $minutesAgo, array $o = [], string $market = '1x2', float $line = 0.0): OddsQuoteVerification
    {
        return OddsQuoteVerification::create(array_merge([
            'match_id' => $m->id, 'bookmaker_id' => 8, 'market' => $market, 'line' => $line, 'snapshot_ref' => $ref,
            'provider_updated_at' => Carbon::now()->subMinutes(600), 'kickoff_at' => $m->kickoff_at, 'last_verified_at' => Carbon::now()->subMinutes($minutesAgo),
        ], $o));
    }

    private function events(): array
    {
        return app(HomeOddsObservatory::class)->build()['events'];
    }

    private function market(string $key): ?array
    {
        $e = $this->events();

        return $e === [] ? null : $e[0]['markets'][$key];
    }

    public function test_an_old_unchanged_quote_verified_recently_is_shown_even_with_a_provider_block_older_than_12_hours(): void
    {
        $m = $this->match();
        $snap = $this->oneX2($m, minutesAgo: 8 * 60, providerAgo: 9 * 60 + 30);        // changed 8h ago, provider block 9.5h old
        $this->ou($m, minutesAgo: 30);                                                      // keeps the match listed
        $this->verify($m, (string) $snap->id, minutesAgo: 20, o: ['provider_updated_at' => $snap->provider_updated_at]);
        config(['odds-observatory.provider_max_age_hours' => 6]);                          // would reject a 9.5h provider block

        $x = $this->market('1x2');
        $this->assertNotNull($x);
        $this->assertSame('Bet365', $x['bookmaker']);
        $this->assertSame('2026-11-28 04:00:00', $x['fetched_at']->format('Y-m-d H:i:s'), 'original detection time preserved');
        $this->assertSame('2026-11-28 11:40:00', $x['verified_at']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-28 02:30:00', $x['provider_updated_at']->format('Y-m-d H:i:s'), 'provider timestamp still available');
    }

    public function test_the_same_data_is_excluded_when_the_flag_is_off(): void
    {
        $m = $this->match();
        $snap = $this->oneX2($m, minutesAgo: 8 * 60);
        $this->verify($m, (string) $snap->id, minutesAgo: 20);
        config(['odds-observatory.use_verification' => false]);

        $this->assertSame([], $this->events(), 'legacy rule: 8h > 6h');
    }

    public function test_a_verification_older_than_the_freshness_window_does_not_help(): void
    {
        $m = $this->match();
        $snap = $this->oneX2($m, minutesAgo: 9 * 60);
        $this->verify($m, (string) $snap->id, minutesAgo: 6 * 60 + 1);

        $this->assertSame([], $this->events());
    }

    public function test_a_verification_pointing_to_another_observation_is_not_usable(): void
    {
        $m = $this->match();
        $old = $this->oneX2($m, minutesAgo: 9 * 60, o: ['home_odd' => 2.50]);
        $latest = $this->oneX2($m, minutesAgo: 8 * 60);                      // newer, equally stale
        $this->verify($m, (string) $old->id, minutesAgo: 10);               // fresh verification, but of the OLD observation

        $this->assertSame([], $this->events(), 'the displayed (latest) observation is not the verified one');

        OddsQuoteVerification::query()->update(['snapshot_ref' => (string) $latest->id]);
        $this->assertNotNull($this->market('1x2'), 'once the pointer matches the displayed observation it is usable');
    }

    public function test_a_verification_for_another_kickoff_is_not_usable(): void
    {
        $m = $this->match();
        $snap = $this->oneX2($m, minutesAgo: 8 * 60);
        $this->verify($m, (string) $snap->id, minutesAgo: 10, o: ['kickoff_at' => Carbon::parse('2026-11-28 21:45:00', 'Europe/Rome')->utc()]);

        $this->assertSame([], $this->events());
    }

    public function test_the_match_kickoff_changing_after_the_snapshot_excludes_it_whatever_the_verification(): void
    {
        $m = $this->match();
        $snap = $this->oneX2($m, minutesAgo: 20);
        $this->verify($m, (string) $snap->id, minutesAgo: 5);
        $m->update(['kickoff_at' => Carbon::parse('2026-11-28 22:00:00', 'Europe/Rome')->utc()]);

        $this->assertSame([], $this->events());
    }

    public function test_impossible_verification_times_are_ignored(): void
    {
        $m = $this->match();
        $snap = $this->oneX2($m, minutesAgo: 8 * 60);

        $this->verify($m, (string) $snap->id, minutesAgo: -30);                                         // in the future
        $this->assertSame([], $this->events());

        OddsQuoteVerification::query()->update(['last_verified_at' => Carbon::now()->subMinutes(9 * 60)]);   // before the snapshot itself
        $this->assertSame([], $this->events());

        OddsQuoteVerification::query()->update(['last_verified_at' => $m->kickoff_at->copy()->addMinute()]); // after the kickoff
        $this->assertSame([], $this->events());
    }

    public function test_observations_without_a_verification_keep_the_conservative_rules_including_the_provider_limit(): void
    {
        $fresh = $this->match();
        $this->oneX2($fresh, minutesAgo: 30, providerAgo: 90);
        $this->assertNotNull($this->market('1x2'));
        $this->assertNull($this->market('1x2')['verified_at']);

        $stale = $this->match('la-liga');
        $this->oneX2($stale, minutesAgo: 30, providerAgo: 13 * 60);                          // provider block 13h old, never verified
        $this->assertCount(1, $this->events(), 'unverified + provider > 12h stays excluded');

        $old = $this->match('bundesliga');
        $this->oneX2($old, minutesAgo: 7 * 60, providerAgo: 7 * 60 + 30);                    // unverified and 7h old
        $this->assertCount(1, $this->events());
    }

    public function test_the_provider_limit_is_waived_only_for_valid_verified_observations(): void
    {
        // verified but implausible margin (incoherent): excluded, the verification does not rescue it
        $m = $this->match();
        $bad = $this->oneX2($m, minutesAgo: 30, providerAgo: 13 * 60, o: ['home_odd' => 1.10, 'draw_odd' => 1.10, 'away_odd' => 1.10]);
        $this->verify($m, (string) $bad->id, minutesAgo: 5);
        $this->assertSame([], $this->events());

        // verified and coherent, provider block 13h old: shown
        $ok = $this->match('la-liga');
        $good = $this->oneX2($ok, minutesAgo: 30, providerAgo: 13 * 60);
        $this->verify($ok, (string) $good->id, minutesAgo: 5);
        $this->assertCount(1, $this->events());
    }

    public function test_an_older_snapshot_is_never_recovered_to_get_around_the_exclusion_of_the_latest_one(): void
    {
        $m = $this->match();
        $this->oneX2($m, minutesAgo: 120, o: ['home_odd' => 2.20, 'draw_odd' => 3.30, 'away_odd' => 3.50]);   // older, coherent, inside 6h
        $this->oneX2($m, minutesAgo: 30, o: ['home_odd' => 1.10, 'draw_odd' => 1.10, 'away_odd' => 1.10]);     // latest: implausible

        $this->assertSame([], $this->events(), 'flag on: only the latest observation of a bookmaker is eligible');

        config(['odds-observatory.use_verification' => false]);
        $this->assertSame(2.20, $this->market('1x2')['home'], 'legacy behaviour (flag off) unchanged');
    }

    public function test_over_under_verification_uses_the_observation_id_and_the_same_rules(): void
    {
        $m = $this->match();
        $this->oneX2($m, minutesAgo: 30);                                                    // keeps the match listed
        $obs = $this->ou($m, minutesAgo: 8 * 60, providerAgo: 13 * 60);
        $this->assertNull($this->market('ou25'));                                           // stale and unverified

        $this->verify($m, 'not-this-observation', minutesAgo: 10, market: 'total_goals', line: 2.5);
        $this->assertNull($this->market('ou25'), 'pointer mismatch');

        OddsQuoteVerification::query()->update(['snapshot_ref' => $obs]);
        $ou = $this->market('ou25');
        $this->assertNotNull($ou);
        $this->assertSame(1.85, $ou['over']);
        $this->assertSame('2026-11-28 04:00:00', $ou['fetched_at']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-28 11:50:00', $ou['verified_at']->format('Y-m-d H:i:s'));

        // an incomplete observation (one side only) is excluded even if verified
        GoalOddsSnapshot::where('observation_id', $obs)->where('selection', 'under')->delete();
        $this->assertNull($this->market('ou25'));
    }

    public function test_another_line_or_market_verification_is_not_mixed_in(): void
    {
        $m = $this->match();
        $snap = $this->oneX2($m, minutesAgo: 8 * 60);
        $this->verify($m, (string) $snap->id, minutesAgo: 10, market: 'btts');                     // other market
        $this->verify($m, (string) $snap->id, minutesAgo: 10, market: 'total_goals', line: 1.5);    // other line
        $this->assertSame([], $this->events());
    }

    public function test_the_page_distinguishes_detection_verification_and_provider_times_and_hides_a_redundant_verification(): void
    {
        $m = $this->match();
        $snap = $this->oneX2($m, minutesAgo: 8 * 60, providerAgo: 9 * 60);
        $this->ou($m, minutesAgo: 30, providerAgo: 90);
        $this->verify($m, (string) $snap->id, minutesAgo: 20, o: ['provider_updated_at' => $snap->provider_updated_at]);
        config(['odds-observatory.enabled' => true]);

        $on = $this->get(route('home', absolute: false))->assertOk()->getContent();
        $box = substr($on, strpos($on, 'data-testid="odds-observatory"'));
        $box = substr($box, 0, strpos($box, '</section>'));
        $this->assertStringContainsString('<b>Bet365</b> · rilevata 05:00', $box);       // 04:00 UTC
        $this->assertStringContainsString('verificata 12:40', $box);                     // 11:40 UTC
        $this->assertStringContainsString('agg. 04:00', $box);                           // provider 03:00 UTC
        $this->assertSame(1, substr_count($box, 'data-testid="odds-verified"'), 'only the verified market shows a verification (O/U was just detected)');
    }

    public function test_query_budget_is_still_three_reads_with_verification_for_one_fifteen_and_more_events(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('home', absolute: false))->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $day = $this->match('serie-a', '2026-11-28 15:00:00');
        $off = $count();
        config(['odds-observatory.enabled' => true]);
        $s = $this->oneX2($day, minutesAgo: 8 * 60);
        $this->verify($day, (string) $s->id, minutesAgo: 10);
        $this->ou($day);
        $one = $count();
        foreach (range(1, 14) as $i) {
            $m = $this->match($i % 2 ? 'la-liga' : 'premier-league', '2026-11-28 ' . (16 + intdiv($i, 4)) . ':' . sprintf('%02d', $i * 3) . ':00');
            $snap = $this->oneX2($m, minutesAgo: 7 * 60);
            $this->verify($m, (string) $snap->id, minutesAgo: 15);
            $this->ou($m);
        }
        $fifteen = $count();
        foreach (range(1, 6) as $i) {
            $m = $this->match('bundesliga', '2026-11-28 22:' . sprintf('%02d', $i * 5) . ':00');
            $this->oneX2($m);
            $this->ou($m);
        }
        $more = $count();

        $this->assertSame($off + 3, $one);
        $this->assertSame($one, $fifteen);
        $this->assertSame($one, $more);
        $this->assertCount(21, $this->events());
    }
}
