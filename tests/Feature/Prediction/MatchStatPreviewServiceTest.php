<?php

namespace Tests\Feature\Prediction;

use App\Models\Competition;
use App\Models\Country;
use App\Models\FootballMatch;
use App\Models\MatchStatPreview;
use App\Models\Season;
use App\Models\Team;
use App\Services\Prediction\CandidateModelService;
use App\Services\Prediction\Corner\CornerModelService;
use App\Services\Prediction\Fouls\FoulsModelService;
use App\Services\Prediction\MatchPredictionService;
use App\Services\Prediction\OfficialPredictionCaptureService;
use App\Services\Prediction\PublicPredictionRefreshService;
use App\Services\Prediction\Sot\SotModelService;
use App\Services\Prediction\StatPreview\MatchStatPreviewService;
use App\Services\Prediction\Yellows\YellowsModelService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Fase 5.1 - match_stat_previews: persistence of the pre-match previews of corner / SoT / fouls / yellows. No API call, model services faked unless stated. */
class MatchStatPreviewServiceTest extends TestCase
{
    use RefreshDatabase;

    private const NOW = '2026-11-28 10:00:00';

    private Country $country;
    private Team $a;
    private Team $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freeze(self::NOW);
        $this->country = Country::create(['name' => 'Italy', 'football_code' => 'IT']);
        $this->a = Team::create(['name' => 'A', 'country_id' => $this->country->id]);
        $this->b = Team::create(['name' => 'B', 'country_id' => $this->country->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function freeze(string $utc): void
    {
        Carbon::setTestNow(Carbon::parse($utc, 'UTC'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse($utc, 'UTC'));
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now();
    }

    private function match(string $slug = 'serie-a', string $status = 'scheduled', string $kickoff = '2026-11-28 18:00:00'): FootballMatch
    {
        $comp = Competition::where('slug', $slug)->first() ?? Competition::create(['country_id' => $this->country->id, 'name' => $slug, 'slug' => $slug, 'format' => 'league', 'is_active' => true]);
        $season = Season::firstOrCreate(['competition_id' => $comp->id, 'year_start' => 2026], ['name' => '2026/27', 'year_end' => 2027]);

        return FootballMatch::create(['competition_id' => $comp->id, 'season_id' => $season->id, 'home_team_id' => $this->a->id, 'away_team_id' => $this->b->id,
            'kickoff_at' => Carbon::parse($kickoff, 'UTC'), 'status' => $status]);
    }

    private function lines(float $over): array
    {
        return ['over' => $over, 'under' => 1 - $over];
    }

    /** Fake result in the exact shape of each real service. */
    private function familyResult(string $family, array $extra = []): array
    {
        $common = ['available' => true, 'model_key' => "{$family}_model", 'model_version' => '1.0.0', 'features' => ['h_n10' => 8, 'a_n10' => 9, 'lg_n' => 120],
            'mu_home' => 4.0, 'mu_away' => 3.5, 'expected_total' => 7.5];
        $team = ['home' => ['3.5' => $this->lines(.6), '4.5' => $this->lines(.3)], 'away' => ['3.5' => $this->lines(.5)]];
        if ($family === 'corner') {
            return $extra + $common + ['over' => ['8.5' => .62, '9.5' => .5, '10.5' => .38], 'under' => ['8.5' => .38, '9.5' => .5, '10.5' => .62],
                'team_lines' => $team, 'copula_rho' => 0.1, 'truncated_mass' => 0.0001];
        }

        return $extra + $common + ['status' => 'experimental', 'team_lines' => $team, 'history' => ['h_mean' => 11.2, 'a_mean' => 10.4],
            'total_lines' => ['8.5' => $this->lines(.55), '24.5' => $this->lines(.41), '3.5' => $this->lines(.66)], 'truncated_mass' => ['total' => 0.0002]];
    }

    /** @param array<string, callable|array> $by family => result array | callable(FootballMatch): array */
    private function fakeServices(array $by = []): void
    {
        foreach (MatchStatPreviewService::FAMILIES as $family => $class) {
            $mock = $this->createMock($class);
            $mock->method('predictForMatch')->willReturnCallback(function (FootballMatch $m) use ($by, $family) {
                $r = $by[$family] ?? $this->familyResult($family);

                return is_callable($r) ? $r($m) : $r;
            });
            $this->app->instance($class, $mock);
        }
    }

    public function test_creates_one_row_per_family_with_metadata_and_refreshes_next_day_without_duplicates(): void
    {
        $this->fakeServices();
        $m = $this->match();
        $svc = app(MatchStatPreviewService::class);

        $out = $svc->refreshForMatch($m, $this->now());

        $this->assertSame(['corner' => 'created', 'sot' => 'created', 'fouls' => 'created', 'yellows' => 'created'], $out);
        $this->assertSame(4, MatchStatPreview::count());
        $corner = MatchStatPreview::where('family', 'corner')->first();
        $this->assertSame('available', $corner->status);
        $this->assertSame('core', $corner->scope);
        $this->assertSame('1.0.0', $corner->model_version);
        $this->assertEqualsWithDelta(4.0, $corner->mu_home, 1e-9);
        $this->assertEqualsWithDelta(7.5, $corner->expected_total, 1e-9);
        $this->assertEquals(self::NOW, $corner->generated_at->format('Y-m-d H:i:s'));
        $this->assertEquals('2026-11-28 18:00:00', $corner->kickoff_at->format('Y-m-d H:i:s'));
        $this->assertSame(['8.5', '9.5', '10.5'], array_keys($corner->lines_json['total']), 'every supported total threshold is stored');
        $this->assertEqualsWithDelta(.5, $corner->totalLine(9.5)['over'], 1e-9);
        $this->assertSame(['3.5', '4.5'], array_keys($corner->lines_json['home']), 'per-team lines too');
        $this->assertSame(0.1, $corner->meta_json['copula_rho']);

        // next Rome day, still before kickoff: updated in place, never duplicated
        $this->freeze('2026-11-29 10:00:00');
        $m->update(['kickoff_at' => Carbon::parse('2026-11-29 18:00:00', 'UTC')]);
        $out2 = $svc->refreshForMatch($m->fresh(), $this->now());

        $this->assertSame(['corner' => 'updated', 'sot' => 'updated', 'fouls' => 'updated', 'yellows' => 'updated'], $out2);
        $this->assertSame(4, MatchStatPreview::count());
        $this->assertEquals('2026-11-29 10:00:00', MatchStatPreview::where('family', 'sot')->first()->generated_at->format('Y-m-d H:i:s'));
    }

    public function test_second_refresh_on_the_same_day_does_nothing(): void
    {
        $this->fakeServices();
        $m = $this->match();
        $svc = app(MatchStatPreviewService::class);
        $svc->refreshForMatch($m, $this->now());
        $before = MatchStatPreview::orderBy('id')->pluck('updated_at', 'id')->all();

        $this->freeze('2026-11-28 14:00:00');
        $out = $svc->refreshForMatch($m, $this->now());

        $this->assertSame(['corner' => 'skipped_today', 'sot' => 'skipped_today', 'fouls' => 'skipped_today', 'yellows' => 'skipped_today'], $out);
        $this->assertSame(4, MatchStatPreview::count());
        $this->assertEquals($before, MatchStatPreview::orderBy('id')->pluck('updated_at', 'id')->all());
    }

    public function test_nothing_is_created_or_overwritten_at_or_after_kickoff(): void
    {
        $this->fakeServices();
        $m = $this->match();
        $svc = app(MatchStatPreviewService::class);
        $svc->refreshForMatch($m, $this->now());
        $frozen = MatchStatPreview::orderBy('id')->get()->map->only(['family', 'generated_at', 'mu_home', 'status'])->all();

        foreach (['2026-11-28 18:00:00', '2026-11-28 18:30:00', '2026-11-29 09:00:00'] as $at) {   // kickoff itself, live, next day
            $this->freeze($at);
            $this->assertSame(['*' => 'skipped_not_prematch'], $svc->refreshForMatch($m, $this->now()));
        }
        $this->assertEquals($frozen, MatchStatPreview::orderBy('id')->get()->map->only(['family', 'generated_at', 'mu_home', 'status'])->all());

        // a match that never had a preview does not get a retroactive one either
        $late = $this->match('serie-a', 'finished', '2026-11-20 18:00:00');
        $this->assertSame(['*' => 'skipped_not_prematch'], $svc->refreshForMatch($late, $this->now()));
        $this->assertSame(0, MatchStatPreview::where('match_id', $late->id)->count());
    }

    public function test_status_other_than_scheduled_is_never_written(): void
    {
        $this->fakeServices();
        foreach (['live', 'finished', 'postponed', 'cancelled', 'suspended'] as $status) {
            $m = $this->match('serie-a', $status);
            $this->assertSame(['*' => 'skipped_not_prematch'], app(MatchStatPreviewService::class)->refreshForMatch($m, $this->now()));
        }
        $this->assertSame(0, MatchStatPreview::count());
    }

    public function test_unsupported_competitions_get_no_preview(): void
    {
        $this->fakeServices();
        config(['api-football.results_only_competitions' => [88 => 'netherlands-eredivisie'], 'api-football.national_import.league_ids' => [88]]);
        foreach (['netherlands-eredivisie', 'hungary-nb-i', 'coppa-italia'] as $slug) {
            $m = $this->match($slug);
            $this->assertSame(['*' => 'skipped_unsupported'], app(MatchStatPreviewService::class)->refreshForMatch($m, $this->now()), $slug);
        }
        $this->assertSame(0, MatchStatPreview::count());
    }

    public function test_unavailable_family_is_stored_without_numbers_and_replaces_a_previous_available_row(): void
    {
        $this->fakeServices();
        $m = $this->match();
        $svc = app(MatchStatPreviewService::class);
        $svc->refreshForMatch($m, $this->now());
        $this->assertTrue(MatchStatPreview::where('family', 'yellows')->first()->isAvailable());

        $this->freeze('2026-11-29 09:00:00');
        $m->update(['kickoff_at' => Carbon::parse('2026-11-29 18:00:00', 'UTC')]);
        $this->fakeServices(['yellows' => ['available' => false, 'reason' => 'mean_incompatible_with_n', 'mu_home' => 9.0, 'mu_away' => 1.0]]);
        $out = app(MatchStatPreviewService::class)->refreshForMatch($m->fresh(), $this->now());

        $this->assertSame('unavailable', $out['yellows']);
        $y = MatchStatPreview::where('family', 'yellows')->first();
        $this->assertSame('unavailable', $y->status);
        $this->assertSame('mean_incompatible_with_n', $y->reason);
        $this->assertNull($y->mu_home);
        $this->assertNull($y->expected_total);
        $this->assertNull($y->lines_json);
        $this->assertNull($y->totalLine(3.5), 'no probabilities from an unavailable row');
        $this->assertEquals('2026-11-29 09:00:00', $y->generated_at->format('Y-m-d H:i:s'), 'the stale available row is not left looking current');
        $this->assertSame(4, MatchStatPreview::count());
    }

    public function test_insufficient_history_with_the_real_services_stores_unavailable_rows_only(): void
    {
        $m = $this->match('premier-league');     // real services, empty statistics: no history, no invented value

        $out = app(MatchStatPreviewService::class)->refreshForMatch($m, $this->now());

        $this->assertSame(['corner' => 'unavailable', 'sot' => 'unavailable', 'fouls' => 'unavailable', 'yellows' => 'unavailable'], $out);
        foreach (MatchStatPreview::all() as $p) {
            $this->assertSame('unavailable', $p->status);
            $this->assertStringStartsWith('insufficient_', (string) $p->reason);
            $this->assertNull($p->mu_home);
            $this->assertNull($p->lines_json);
        }
    }

    public function test_uefa_scope_version_status_and_reliability_metadata_are_preserved(): void
    {
        $this->fakeServices(['fouls' => $this->familyResult('fouls', ['scope' => 'uefa_extended'])]);
        $m = $this->match('uefa-champions-league');

        app(MatchStatPreviewService::class)->refreshForMatch($m, $this->now());

        $f = MatchStatPreview::where('family', 'fouls')->first();
        $this->assertSame('uefa_extended', $f->scope, 'out-of-sample tag kept');
        $this->assertSame('experimental', $f->model_status);
        $this->assertSame('fouls_model', $f->model_key);
        $this->assertSame(11.2, $f->meta_json['history']['h_mean']);
        $this->assertSame(8, $f->meta_json['features']['h_n10']);
        $this->assertSame(0.0002, $f->meta_json['truncated_mass']['total']);
        $this->assertSame('uefa_extended', MatchStatPreview::where('family', 'corner')->first()->scope, 'scope resolved from the competition when the service does not tag it');
    }

    public function test_bulk_read_is_one_query_keyed_by_match_and_family_and_the_unique_key_blocks_duplicates(): void
    {
        $this->fakeServices();
        $svc = app(MatchStatPreviewService::class);
        $ids = [];
        foreach (['18:00:00', '19:00:00', '20:00:00'] as $t) {
            $m = $this->match('serie-a', 'scheduled', "2026-11-28 {$t}");
            $svc->refreshForMatch($m, $this->now());
            $ids[] = $m->id;
        }

        DB::enableQueryLog();
        $all = MatchStatPreviewService::forMatches($ids);
        $one = MatchStatPreviewService::forMatches($ids, ['corner']);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(2, $queries, 'one query per call, whatever the number of matches');
        $this->assertCount(3, $all);
        $this->assertSame(['corner', 'sot', 'fouls', 'yellows'], array_keys($all[$ids[0]]));
        $this->assertSame(['corner'], array_keys($one[$ids[1]]));
        $this->assertSame(12, MatchStatPreview::count());
        $this->assertSame([], MatchStatPreviewService::forMatches([]));

        $this->expectException(QueryException::class);
        MatchStatPreview::create(['match_id' => $ids[0], 'family' => 'corner', 'status' => 'available', 'scope' => 'core', 'generated_at' => now(), 'kickoff_at' => now()]);
    }

    public function test_an_exception_in_one_family_does_not_stop_the_others(): void
    {
        $this->fakeServices(['sot' => fn () => throw new \RuntimeException('boom')]);
        $m = $this->match();

        $out = app(MatchStatPreviewService::class)->refreshForMatch($m, $this->now());

        $this->assertSame(['corner' => 'created', 'sot' => 'error', 'fouls' => 'created', 'yellows' => 'created'], $out);
        $this->assertSame(['corner', 'fouls', 'yellows'], MatchStatPreview::orderBy('id')->pluck('family')->all());
    }

    public function test_preview_failures_never_affect_the_1x2_refresh_and_previews_do_not_depend_on_it(): void
    {
        $this->fakeServices();
        $m = $this->match();
        $eligibility = $this->createMock(OfficialPredictionCaptureService::class);
        $eligibility->method('findEligibleMatches')->willReturn(new Collection([$m]));
        $prediction = $this->createMock(MatchPredictionService::class);
        $prediction->method('predictWithDebug')->willThrowException(new \RuntimeException('no 1X2 here'));   // 1X2 fails for this match
        $refresh = new PublicPredictionRefreshService($prediction, $this->createMock(CandidateModelService::class), $eligibility);

        $counts = $refresh->refresh($this->now(), 3);

        $this->assertSame(['eligible' => 1, 'created' => 0, 'updated' => 0, 'skipped_today' => 0, 'unavailable' => 0, 'errors' => 1], $counts, '1X2 result untouched by the previews');
        $this->assertSame(4, MatchStatPreview::count(), 'previews are generated even when the 1X2 of the match is not available');
        $this->assertSame(['created' => 4], $refresh->lastStatPreviewCounts());

        // now the whole preview service explodes: the 1X2 counts and the refresh itself are unaffected
        $boom = $this->createMock(MatchStatPreviewService::class);
        $boom->method('refreshForMatch')->willThrowException(new \RuntimeException('preview service down'));
        $this->app->instance(MatchStatPreviewService::class, $boom);
        $refresh2 = new PublicPredictionRefreshService($prediction, $this->createMock(CandidateModelService::class), $eligibility);

        $counts2 = $refresh2->refresh($this->now(), 3);

        $this->assertSame(['eligible' => 1, 'created' => 0, 'updated' => 0, 'skipped_today' => 0, 'unavailable' => 0, 'errors' => 1], $counts2);
        $this->assertSame(['error' => 1], $refresh2->lastStatPreviewCounts());
    }

    public function test_main_lines_are_configurable_and_default_to_the_agreed_values(): void
    {
        $this->assertSame(9.5, MatchStatPreviewService::mainLine('corner'));
        $this->assertSame(8.5, MatchStatPreviewService::mainLine('sot'));
        $this->assertSame(24.5, MatchStatPreviewService::mainLine('fouls'));
        $this->assertSame(3.5, MatchStatPreviewService::mainLine('yellows'));
        config(['stat-previews.main_lines.corner' => 10.5]);
        $this->assertSame(10.5, MatchStatPreviewService::mainLine('corner'));
        $this->assertNull(MatchStatPreviewService::mainLine('nope'));
    }

    public function test_stale_detection_applies_only_to_matches_not_yet_started(): void
    {
        $p = new MatchStatPreview(['generated_at' => Carbon::parse('2026-11-26 00:00:00', 'UTC')]);

        $this->assertTrue($p->isStale(now(), false));
        $this->assertFalse($p->isStale(now(), true), 'a frozen preview of a live/finished match is the original pre-match estimate, not stale');
        $this->assertFalse((new MatchStatPreview(['generated_at' => Carbon::parse('2026-11-28 08:00:00', 'UTC')]))->isStale(now(), false));
    }

    public function test_disabled_switch_writes_nothing(): void
    {
        $this->fakeServices();
        config(['stat-previews.enabled' => false]);

        $this->assertSame(['*' => 'disabled'], app(MatchStatPreviewService::class)->refreshForMatch($this->match(), $this->now()));
        $this->assertSame(0, MatchStatPreview::count());
    }
}
