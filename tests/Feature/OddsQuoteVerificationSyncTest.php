<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Country;
use App\Models\DataSource;
use App\Models\FootballMatch;
use App\Models\GoalOddsSnapshot;
use App\Models\MatchExternalId;
use App\Models\OddsQuoteVerification;
use App\Models\OddsSnapshot;
use App\Models\Season;
use App\Models\Team;
use App\Services\DataSources\ApiFootball\ApiFootballGoalOddsSyncService;
use App\Services\DataSources\ApiFootball\ApiFootballOddsSyncService;
use App\Services\Odds\OddsQuoteVerificationRecorder;
use Carbon\Carbon;
use Database\Seeders\ApiFootballDataSourceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LogicException;
use RuntimeException;
use Tests\TestCase;

/**
 * Fase 6A.4 - persistence of the last effective verification of stored quotes (odds_quote_verifications), written by the 1X2 and GOAL
 * sync services (Http::fake, never a real call). Snapshots stay append-only; verifications are monotonic and recorded only for
 * valid, complete quotes of a successful response.
 */
class OddsQuoteVerificationSyncTest extends TestCase
{
    use RefreshDatabase;

    private const T0 = '2026-11-28 12:00:00';

    private DataSource $ds;
    private Country $country;
    private Team $home;
    private Team $away;
    private array $payload = [];
    private int $status = 200;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::T0, 'UTC'));
        $this->seed(ApiFootballDataSourceSeeder::class);
        $this->ds = DataSource::where('slug', 'api-football')->firstOrFail();
        config([
            'api-football.api_key' => 'test-key', 'api-football.base_url' => 'https://v3.football.api-sports.io',
            'api-football.odds.enabled' => true, 'api-football.goal_odds.enabled' => true,
            'api-football.core_leagues' => [135 => 'serie-a'], 'api-football.additional_competitions' => [],
            'odds-observatory.record_verifications' => true,
        ]);
        $this->country = Country::create(['name' => 'Italy', 'football_code' => 'IT']);
        $this->home = Team::create(['name' => 'Inter', 'type' => 'club', 'is_active' => true]);
        $this->away = Team::create(['name' => 'Milan', 'type' => 'club', 'is_active' => true]);
        Http::fake(fn () => Http::response($this->payload, $this->status));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function fixture(string $ext = '5001', ?Carbon $kickoff = null, string $status = 'scheduled'): FootballMatch
    {
        $c = Competition::firstOrCreate(['slug' => 'serie-a'], ['country_id' => $this->country->id, 'name' => 'Serie A', 'format' => 'league', 'is_active' => true]);
        $s = Season::firstOrCreate(['competition_id' => $c->id, 'year_start' => 2026], ['name' => '2026', 'year_end' => 2027, 'is_current' => true]);
        $m = FootballMatch::create(['competition_id' => $c->id, 'season_id' => $s->id, 'home_team_id' => $this->home->id, 'away_team_id' => $this->away->id,
            'kickoff_at' => $kickoff ?? now()->addDays(2), 'status' => $status]);
        MatchExternalId::create(['match_id' => $m->id, 'data_source_id' => $this->ds->id, 'external_id' => $ext]);

        return $m;
    }

    private function bet(int $id, string $name, array $pairs): array
    {
        $values = [];
        foreach ($pairs as $label => $odd) {
            $values[] = ['value' => (string) $label, 'odd' => (string) $odd];
        }

        return ['id' => $id, 'name' => $name, 'values' => $values];
    }

    private function winner(array $o = ['Home' => '2.10', 'Draw' => '3.40', 'Away' => '3.60']): array
    {
        return $this->bet(1, 'Match Winner', $o);
    }

    private function goalBets(string $over25 = '1.90'): array
    {
        return [
            $this->bet(5, 'Goals Over/Under', ['Over 2.5' => $over25, 'Under 2.5' => '1.95', 'Over 2.25' => '1.70', 'Under 2.25' => '2.20']),
            $this->bet(8, 'Both Teams Score', ['Yes' => '1.70', 'No' => '2.10']),
        ];
    }

    /** @param list<array{id:int,name:string,bets:array}> $bookmakers */
    private function respond(string $fixtureId, array $bookmakers, ?string $update = '2026-11-28T10:00:00+00:00'): void
    {
        $item = ['league' => ['id' => 135, 'season' => 2026], 'fixture' => ['id' => (int) $fixtureId], 'update' => $update, 'bookmakers' => $bookmakers];
        $this->payload = ['errors' => [], 'results' => 1, 'paging' => ['current' => 1, 'total' => 1], 'response' => [$item]];
    }

    private function bm(array $bets, int $id = 8, string $name = 'Bet365'): array
    {
        return ['id' => $id, 'name' => $name, 'bets' => $bets];
    }

    private function sync1x2(): array
    {
        return app(ApiFootballOddsSyncService::class)->syncPending(null, true);
    }

    private function syncGoal(): array
    {
        return app(ApiFootballGoalOddsSyncService::class)->syncPending(null, true);
    }

    private function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse($time, 'UTC'));
    }

    // ── 1X2 ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_new_1x2_observation_is_verified_at_its_own_fetch_time_pointing_to_the_snapshot(): void
    {
        $m = $this->fixture();
        $this->respond('5001', [$this->bm([$this->winner()])]);
        $this->sync1x2();

        $snap = OddsSnapshot::firstOrFail();
        $v = OddsQuoteVerification::firstOrFail();
        $this->assertSame(1, OddsQuoteVerification::count());
        $this->assertSame($m->id, $v->match_id);
        $this->assertSame(8, $v->bookmaker_id);
        $this->assertSame('1x2', $v->market);
        $this->assertSame(0.0, $v->line);
        $this->assertSame((string) $snap->id, $v->snapshot_ref);
        $this->assertEquals($snap->fetched_at, $v->last_verified_at);
        $this->assertEquals($snap->provider_updated_at, $v->provider_updated_at);
        $this->assertEquals($m->kickoff_at, $v->kickoff_at);
    }

    public function test_unchanged_quotes_extend_the_verification_without_a_new_snapshot_and_without_touching_the_snapshot(): void
    {
        $this->fixture();
        $this->respond('5001', [$this->bm([$this->winner()])]);
        $this->sync1x2();
        $snap = OddsSnapshot::firstOrFail();
        $firstFetched = $snap->fetched_at->copy();

        $this->at('2026-11-28 16:00:00');
        $r = $this->sync1x2();

        $this->assertSame(0, $r['created']);
        $this->assertSame(1, $r['duplicates']);
        $this->assertSame(1, OddsSnapshot::count(), 'append-only: no new snapshot for a duplicate');
        $this->assertEquals($firstFetched, $snap->fresh()->fetched_at, 'the original timestamp is preserved');
        $v = OddsQuoteVerification::firstOrFail();
        $this->assertSame((string) $snap->id, $v->snapshot_ref);
        $this->assertSame('2026-11-28 16:00:00', $v->last_verified_at->format('Y-m-d H:i:s'));
        $this->assertSame(1, OddsQuoteVerification::count());
    }

    public function test_changed_quotes_append_a_snapshot_and_move_the_pointer(): void
    {
        $this->fixture();
        $this->respond('5001', [$this->bm([$this->winner()])]);
        $this->sync1x2();

        $this->at('2026-11-28 15:00:00');
        $this->respond('5001', [$this->bm([$this->winner(['Home' => '2.00', 'Draw' => '3.50', 'Away' => '3.70'])])], '2026-11-28T14:30:00+00:00');
        $this->sync1x2();

        $this->assertSame(2, OddsSnapshot::count());
        $latest = OddsSnapshot::orderByDesc('id')->first();
        $v = OddsQuoteVerification::firstOrFail();
        $this->assertSame((string) $latest->id, $v->snapshot_ref);
        $this->assertSame('2026-11-28 15:00:00', $v->last_verified_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-28 14:30:00', $v->provider_updated_at->format('Y-m-d H:i:s'));
    }

    public function test_a_changed_kickoff_is_a_new_observation_even_with_identical_quotes(): void
    {
        $m = $this->fixture();
        $this->respond('5001', [$this->bm([$this->winner()])]);
        $this->sync1x2();
        $old = OddsSnapshot::firstOrFail();

        $this->at('2026-11-28 14:00:00');
        $newKickoff = Carbon::parse('2026-11-30 19:45:00', 'UTC');
        $m->update(['kickoff_at' => $newKickoff]);
        $r = $this->sync1x2();

        $this->assertSame(1, $r['created']);
        $this->assertSame(0, $r['duplicates']);
        $this->assertSame(2, OddsSnapshot::count());
        $new = OddsSnapshot::orderByDesc('id')->first();
        $this->assertEquals($newKickoff, $new->kickoff_at, 'certified against the kickoff known at fetch time');
        $this->assertNotEquals($newKickoff, $old->fresh()->kickoff_at, 'the old observation keeps the kickoff it was certified for');
        $v = OddsQuoteVerification::firstOrFail();
        $this->assertSame((string) $new->id, $v->snapshot_ref);
        $this->assertEquals($newKickoff, $v->kickoff_at);

        // and from now on identical quotes are duplicates again
        $this->at('2026-11-28 18:00:00');
        $this->assertSame(1, $this->sync1x2()['duplicates']);
        $this->assertSame(2, OddsSnapshot::count());
    }

    public function test_no_verification_is_recorded_while_the_flag_is_off(): void
    {
        config(['odds-observatory.record_verifications' => false]);
        $this->fixture();
        $this->respond('5001', [$this->bm([$this->winner()])]);
        $this->sync1x2();
        $this->at('2026-11-28 16:00:00');
        $this->sync1x2();

        $this->assertSame(1, OddsSnapshot::count());
        $this->assertSame(0, OddsQuoteVerification::count());
    }

    public function test_absent_incomplete_skipped_and_failed_responses_never_verify(): void
    {
        $this->fixture();
        $this->respond('5001', [$this->bm([$this->winner()])]);
        $this->sync1x2();
        $v0 = OddsQuoteVerification::firstOrFail()->last_verified_at->copy();

        // incomplete market (no Draw): not stored, not verified
        $this->at('2026-11-28 14:00:00');
        $this->respond('5001', [$this->bm([$this->winner(['Home' => '2.10', 'Away' => '3.60'])])]);
        $r = $this->sync1x2();
        $this->assertSame(1, $r['warnings']);
        $this->assertEquals($v0, OddsQuoteVerification::firstOrFail()->last_verified_at);

        // odd <= 1 is invalid
        $this->respond('5001', [$this->bm([$this->winner(['Home' => '1.00', 'Draw' => '3.40', 'Away' => '3.60'])])]);
        $this->sync1x2();
        $this->assertEquals($v0, OddsQuoteVerification::firstOrFail()->last_verified_at);

        // bookmaker absent from the response / bet absent for the bookmaker
        $this->respond('5001', [$this->bm([$this->winner()], 4, 'Pinnacle')]);
        $this->sync1x2();
        $this->assertEquals($v0, OddsQuoteVerification::where('bookmaker_id', 8)->firstOrFail()->last_verified_at, 'Bet365 was not returned: not verified');
        $this->assertSame(2, OddsQuoteVerification::count(), 'Pinnacle is a new, valid observation');

        // fixture absent
        $this->respond('9999', [$this->bm([$this->winner()])]);
        $this->sync1x2();
        $this->assertEquals($v0, OddsQuoteVerification::where('bookmaker_id', 8)->firstOrFail()->last_verified_at);

        // failed request
        $this->status = 500;
        $r = $this->sync1x2();
        $this->assertSame(1, $r['errors']);
        $this->assertEquals($v0, OddsQuoteVerification::where('bookmaker_id', 8)->firstOrFail()->last_verified_at);
        $this->assertSame(1, OddsSnapshot::where('bookmaker_id', 8)->count());
    }

    public function test_a_block_updated_after_the_kickoff_is_skipped_and_not_verified(): void
    {
        $this->fixture('5001', now()->addHours(3));
        $this->respond('5001', [$this->bm([$this->winner()])], '2026-11-28T16:00:00+00:00');   // provider update after the 15:00 kickoff
        $r = $this->sync1x2();

        $this->assertSame(1, $r['skipped']);
        $this->assertSame(0, OddsSnapshot::count());
        $this->assertSame(0, OddsQuoteVerification::count());
    }

    public function test_snapshots_and_verifications_of_a_page_commit_or_roll_back_together(): void
    {
        $this->fixture();
        $this->respond('5001', [$this->bm([$this->winner()])]);
        $broken = new class extends OddsQuoteVerificationRecorder {
            public function record(array $entries): int
            {
                throw new RuntimeException('verification write failed');
            }
        };
        $this->app->instance(OddsQuoteVerificationRecorder::class, $broken);

        try {
            $this->sync1x2();
            $this->fail('the failure must surface');
        } catch (RuntimeException $e) {
            $this->assertSame('verification write failed', $e->getMessage());
        }
        $this->assertSame(0, OddsSnapshot::count(), 'no snapshot without its verification');
        $this->assertSame(0, OddsQuoteVerification::count());
    }

    // ── GOAL ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_goal_observations_are_verified_per_market_and_line_pointing_to_the_observation_id(): void
    {
        $this->fixture();
        $this->respond('5001', [$this->bm($this->goalBets())]);
        $r = $this->syncGoal();

        $this->assertSame(2, $r['created']);      // total 2.5 + btts (2.25 discarded)
        $this->assertSame(2, OddsQuoteVerification::count());
        $over = GoalOddsSnapshot::where('market', 'total_goals')->where('selection', 'over')->firstOrFail();
        $v = OddsQuoteVerification::where('market', 'total_goals')->firstOrFail();
        $this->assertSame(2.5, $v->line);
        $this->assertSame($over->observation_id, $v->snapshot_ref);
        $this->assertEquals($over->fetched_at, $v->last_verified_at);
        $btts = OddsQuoteVerification::where('market', 'btts')->firstOrFail();
        $this->assertSame(0.0, $btts->line);
        $this->assertSame(GoalOddsSnapshot::where('market', 'btts')->value('observation_id'), $btts->snapshot_ref);
        $this->assertSame(0, OddsQuoteVerification::where('line', 2.25)->count(), 'a discarded (asian) line is never verified');
    }

    public function test_goal_unchanged_extends_verification_without_new_rows_and_a_changed_pair_moves_the_pointer(): void
    {
        $this->fixture();
        $this->respond('5001', [$this->bm($this->goalBets())]);
        $this->syncGoal();
        $rows = GoalOddsSnapshot::count();
        $obs = OddsQuoteVerification::where('market', 'total_goals')->value('snapshot_ref');

        $this->at('2026-11-28 17:00:00');
        $r = $this->syncGoal();
        $this->assertSame(0, $r['created']);
        $this->assertSame(2, $r['duplicates']);
        $this->assertSame($rows, GoalOddsSnapshot::count(), 'append-only');
        $v = OddsQuoteVerification::where('market', 'total_goals')->firstOrFail();
        $this->assertSame($obs, $v->snapshot_ref);
        $this->assertSame('2026-11-28 17:00:00', $v->last_verified_at->format('Y-m-d H:i:s'));

        $this->at('2026-11-28 20:00:00');
        $this->respond('5001', [$this->bm($this->goalBets('1.80'))], '2026-11-28T19:30:00+00:00');
        $this->syncGoal();
        $v = OddsQuoteVerification::where('market', 'total_goals')->firstOrFail();
        $this->assertNotSame($obs, $v->snapshot_ref);
        $this->assertSame(GoalOddsSnapshot::where('market', 'total_goals')->orderByDesc('id')->value('observation_id'), $v->snapshot_ref);
    }

    public function test_goal_incomplete_pair_and_failed_sync_never_verify_and_a_changed_kickoff_is_a_new_observation(): void
    {
        $m = $this->fixture();
        $this->respond('5001', [$this->bm($this->goalBets())]);
        $this->syncGoal();
        $before = OddsQuoteVerification::where('market', 'total_goals')->firstOrFail()->last_verified_at->copy();

        // incomplete pair (only Over): the pair is dropped as a whole, the old verification is untouched
        $this->at('2026-11-28 14:00:00');
        $this->respond('5001', [$this->bm([$this->bet(5, 'Goals Over/Under', ['Over 2.5' => '1.90'])])]);
        $this->syncGoal();
        $this->assertEquals($before, OddsQuoteVerification::where('market', 'total_goals')->firstOrFail()->last_verified_at);

        $this->status = 500;
        $this->assertSame(1, $this->syncGoal()['errors']);
        $this->assertEquals($before, OddsQuoteVerification::where('market', 'total_goals')->firstOrFail()->last_verified_at);
        $this->status = 200;

        // kickoff moved, identical quotes
        $this->respond('5001', [$this->bm($this->goalBets())]);
        $newKickoff = Carbon::parse('2026-12-01 20:00:00', 'UTC');
        $m->update(['kickoff_at' => $newKickoff]);
        $r = $this->syncGoal();
        $this->assertSame(2, $r['created']);
        $this->assertSame(0, $r['duplicates']);
        $v = OddsQuoteVerification::where('market', 'total_goals')->firstOrFail();
        $this->assertEquals($newKickoff, $v->kickoff_at);
        $this->assertSame(GoalOddsSnapshot::where('market', 'total_goals')->orderByDesc('id')->value('observation_id'), $v->snapshot_ref);
    }

    // ── Recorder: monotonic, whole-record, concurrent / out-of-order safe ──────────────────────────────────────────────────────────────

    private function entry(FootballMatch $m, string $ref, string $verifiedAt, ?string $provider, string $kickoff = '2026-11-30 17:00:00', string $market = '1x2', ?float $line = null): array
    {
        return ['match_id' => $m->id, 'bookmaker_id' => 8, 'market' => $market, 'line' => $line, 'snapshot_ref' => $ref,
            'provider_updated_at' => $provider ? Carbon::parse($provider, 'UTC') : null, 'kickoff_at' => Carbon::parse($kickoff, 'UTC'), 'verified_at' => Carbon::parse($verifiedAt, 'UTC')];
    }

    public function test_an_older_or_concurrent_update_cannot_move_any_part_of_the_record_back(): void
    {
        $m = $this->fixture();
        $rec = app(OddsQuoteVerificationRecorder::class);

        $rec->record([$this->entry($m, '100', '2026-11-28 15:00:00', '2026-11-28 14:00:00')]);
        // arrives late with an older verification, another pointer, another provider time and another kickoff: nothing changes
        $rec->record([$this->entry($m, '99', '2026-11-28 13:00:00', '2026-11-28 12:00:00', '2026-11-29 18:00:00')]);
        $v = OddsQuoteVerification::firstOrFail();
        $this->assertSame('100', $v->snapshot_ref);
        $this->assertSame('2026-11-28 15:00:00', $v->last_verified_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-28 14:00:00', $v->provider_updated_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-30 17:00:00', $v->kickoff_at->format('Y-m-d H:i:s'));

        // same timestamp, different pointer: not strictly newer, ignored too
        $rec->record([$this->entry($m, '98', '2026-11-28 15:00:00', null)]);
        $this->assertSame('100', OddsQuoteVerification::firstOrFail()->snapshot_ref);

        // strictly newer: the WHOLE record moves together
        $rec->record([$this->entry($m, '101', '2026-11-28 16:00:00', '2026-11-28 15:30:00', '2026-11-30 19:45:00')]);
        $v = OddsQuoteVerification::firstOrFail();
        $this->assertSame('101', $v->snapshot_ref);
        $this->assertSame('2026-11-28 16:00:00', $v->last_verified_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-28 15:30:00', $v->provider_updated_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-30 19:45:00', $v->kickoff_at->format('Y-m-d H:i:s'));
        $this->assertSame(1, OddsQuoteVerification::count());
    }

    public function test_a_batch_is_one_aggregated_statement_and_collapses_repeated_keys_keeping_the_latest(): void
    {
        $m = $this->fixture();
        $rec = app(OddsQuoteVerificationRecorder::class);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $n = $rec->record([
            $this->entry($m, '1', '2026-11-28 15:00:00', null),
            $this->entry($m, '2', '2026-11-28 15:05:00', null),                                         // same key, later: wins
            $this->entry($m, 'u1', '2026-11-28 15:00:00', null, market: 'total_goals', line: 2.5),
            $this->entry($m, 'u2', '2026-11-28 15:00:00', null, market: 'btts'),
        ]);
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(3, $n);
        $this->assertCount(1, $log, 'one upsert for the whole page');
        $this->assertSame(3, OddsQuoteVerification::count());
        $this->assertSame('2', OddsQuoteVerification::where('market', '1x2')->value('snapshot_ref'));
        $this->assertSame(0, $rec->record([]));
    }

    public function test_snapshots_stay_append_only_and_the_verification_table_does_not_change_that(): void
    {
        $this->fixture();
        $this->respond('5001', [$this->bm([$this->winner()])]);
        $this->sync1x2();
        $this->respond('5001', [$this->bm($this->goalBets())]);
        $this->syncGoal();

        $this->expectException(LogicException::class);
        OddsSnapshot::firstOrFail()->update(['home_odd' => 9.99]);
    }

    public function test_goal_snapshots_stay_append_only(): void
    {
        $this->fixture();
        $this->respond('5001', [$this->bm($this->goalBets())]);
        $this->syncGoal();

        $this->expectException(LogicException::class);
        GoalOddsSnapshot::firstOrFail()->update(['odd' => 9.99]);
    }
}
