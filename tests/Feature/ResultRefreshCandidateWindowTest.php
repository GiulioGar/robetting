<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Country;
use App\Models\FootballMatch;
use App\Models\Season;
use App\Models\Team;
use App\Services\DataSources\ApiFootball\ApiFootballResultRefreshService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Result refresh candidates: definitive/cancelled never polled, problematic statuses and ordinary ticks bounded to 48h, catch-up recovers stuck matches. No API call. */
class ResultRefreshCandidateWindowTest extends TestCase
{
    use RefreshDatabase;

    private Competition $comp;
    private Season $season;
    private Team $a;
    private Team $b;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-27 12:00:00', 'UTC'));
        $c = Country::create(['name' => 'Italy', 'football_code' => 'IT']);
        $this->comp = Competition::create(['country_id' => $c->id, 'name' => 'Serie A', 'slug' => 'serie-a', 'format' => 'league', 'is_active' => true]);
        $this->season = Season::create(['competition_id' => $this->comp->id, 'name' => '2026/27', 'year_start' => 2026, 'year_end' => 2027]);
        $this->a = Team::create(['name' => 'A', 'country_id' => $c->id]);
        $this->b = Team::create(['name' => 'B', 'country_id' => $c->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function match(string $status, string $kickoffUtc): int
    {
        return FootballMatch::create(['competition_id' => $this->comp->id, 'season_id' => $this->season->id, 'home_team_id' => $this->a->id,
            'away_team_id' => $this->b->id, 'kickoff_at' => Carbon::parse($kickoffUtc, 'UTC'), 'status' => $status])->id;
    }

    private function ids(bool $catchUp): array
    {
        $m = new \ReflectionMethod(ApiFootballResultRefreshService::class, 'findCandidateMatchIds');
        $m->setAccessible(true);

        return $m->invoke(app(ApiFootballResultRefreshService::class), $catchUp)->all();
    }

    public function test_ordinary_tick_polls_recent_non_final_matches_batch_size_unchanged(): void
    {
        $live = $this->match('live', '2026-11-27 11:00:00');
        $pending = $this->match('scheduled', '2026-11-27 09:00:00');
        $soon = $this->match('scheduled', '2026-11-27 12:04:00');          // kickoff within the +5 minute lead
        $later = $this->match('scheduled', '2026-11-27 12:10:00');

        $ids = $this->ids(false);

        $this->assertEqualsCanonicalizing([$live, $pending, $soon], $ids);
        $this->assertNotContains($later, $ids);
        $this->assertSame(20, (new \ReflectionClassConstant(ApiFootballResultRefreshService::class, 'BATCH_SIZE'))->getValue());
    }

    public function test_definitive_and_cancelled_matches_are_never_polled(): void
    {
        foreach (['finished', 'awarded', 'walkover', 'cancelled'] as $status) {
            $this->match($status, '2026-11-27 10:00:00');
            $this->match($status, '2026-01-10 10:00:00');
        }

        $this->assertSame([], $this->ids(false));
        $this->assertSame([], $this->ids(true));
    }

    public function test_ordinary_tick_stops_after_48_hours_for_every_status(): void
    {
        foreach (['scheduled', 'live', 'postponed', 'abandoned', 'suspended', 'interrupted', 'unknown', 'tbd'] as $status) {
            $recent = $this->match($status, '2026-11-25 13:00:00');        // 47h ago
            $old = $this->match($status, '2026-11-25 11:00:00');           // 49h ago
            $ids = $this->ids(false);
            $this->assertContains($recent, $ids, "$status within 48h");
            $this->assertNotContains($old, $ids, "$status older than 48h");
        }
    }

    public function test_catch_up_recovers_old_scheduled_and_live_matches_but_not_old_problematic_ones(): void
    {
        $oldScheduled = $this->match('scheduled', '2026-10-01 18:00:00');
        $oldLive = $this->match('live', '2026-10-01 18:00:00');
        $problematic = [];
        foreach (['postponed', 'abandoned', 'suspended', 'interrupted', 'unknown', 'tbd'] as $status) {
            $problematic[$status] = [$this->match($status, '2026-10-01 18:00:00'), $this->match($status, '2026-11-26 18:00:00')];
        }

        $ids = $this->ids(true);

        $this->assertContains($oldScheduled, $ids, 'a result missed while serve was off is recovered');
        $this->assertContains($oldLive, $ids);
        foreach ($problematic as $status => [$old, $recent]) {
            $this->assertNotContains($old, $ids, "old $status costs no call");
            $this->assertContains($recent, $ids, "recent $status is still checked");
        }
    }

    public function test_a_rescheduled_match_comes_back_when_the_calendar_moves_it_to_a_near_date(): void
    {
        $id = $this->match('postponed', '2026-10-01 18:00:00');
        $this->assertNotContains($id, $this->ids(false));

        // what the calendar refresh does: new kickoff + status scheduled (REFRESH mode does not skip non-definitive matches)
        FootballMatch::find($id)->update(['kickoff_at' => Carbon::parse('2026-11-27 11:00:00', 'UTC'), 'status' => 'scheduled']);

        $this->assertContains($id, $this->ids(false));
    }
}
