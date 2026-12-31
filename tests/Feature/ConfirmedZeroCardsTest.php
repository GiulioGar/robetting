<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Country;
use App\Models\DataSource;
use App\Models\FootballMatch;
use App\Models\MatchEvent;
use App\Models\MatchStatistic;
use App\Models\Season;
use App\Models\Team;
use App\Services\Matches\ConfirmedZeroCards;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Card counts left NULL by the provider become 0-0 only when the definitive match events confirm it; source rows never change. */
class ConfirmedZeroCardsTest extends TestCase
{
    use RefreshDatabase;

    private DataSource $ds;
    private Competition $c;
    private Season $s;
    private Team $a;
    private Team $b;

    protected function setUp(): void
    {
        parent::setUp();
        $country = Country::create(['name' => 'Italy', 'code' => 'IT']);
        $this->ds = DataSource::create(['slug' => 'api-football', 'name' => 'Api Football', 'source_type' => 'api']);
        $this->c = Competition::create(['name' => 'Serie A', 'slug' => 'serie-a', 'country_id' => $country->id]);
        $this->s = Season::create(['competition_id' => $this->c->id, 'name' => '2026/27', 'year_start' => 2026, 'year_end' => 2027]);
        $this->a = Team::create(['name' => 'Parma', 'country_id' => $country->id]);
        $this->b = Team::create(['name' => 'Napoli', 'country_id' => $country->id]);
    }

    /** @param list<string> $events */
    private function stat(array $cards, array $events, bool $fetched = true): MatchStatistic
    {
        static $day = 0;
        $m = FootballMatch::create([
            'competition_id' => $this->c->id, 'season_id' => $this->s->id, 'home_team_id' => $this->a->id, 'away_team_id' => $this->b->id,
            'kickoff_at' => now()->subDays(++$day), 'status' => 'finished', 'home_score_ft' => 1, 'away_score_ft' => 0,
        ]);
        $m->forceFill(['events_fetched_at' => $fetched ? now() : null])->save();
        foreach ($events as $i => $type) {
            MatchEvent::create(['match_id' => $m->id, 'data_source_id' => $this->ds->id, 'event_type' => $type, 'minute' => 10 + $i, 'team_id' => $this->a->id, 'source_event_key' => "k{$i}"]);
        }

        return MatchStatistic::create(['match_id' => $m->id, 'data_source_id' => $this->ds->id] + $cards)->refresh();
    }

    private function apply(MatchStatistic $s): array
    {
        $r = ConfirmedZeroCards::apply(collect([$s->match_id => $s]))->get($s->match_id);

        return [$r->home_yellow_cards, $r->away_yellow_cards, $r->home_red_cards, $r->away_red_cards];
    }

    public function test_missing_cards_become_zero_only_when_events_confirm_none(): void
    {
        $yellows = ['home_yellow_cards' => 2, 'away_yellow_cards' => 1];

        $this->assertSame([2, 1, 0, 0], $this->apply($this->stat($yellows, ['goal', 'yellow_card'])));
        $this->assertSame([0, 0, 0, 0], $this->apply($this->stat([], ['goal'])));
        $this->assertSame([2, 1, null, null], $this->apply($this->stat($yellows, ['goal', 'red_card'])), 'a red card event contradicts the zero');
        $this->assertSame([2, 1, null, null], $this->apply($this->stat($yellows, [])), 'no events stored: nothing confirmed');
        $this->assertSame([2, 1, null, null], $this->apply($this->stat($yellows, ['goal'], false)), 'event list not definitive yet');
        $this->assertSame([2, 1, 1, null], $this->apply($this->stat($yellows + ['home_red_cards' => 1], ['goal'])), 'missing on one side only: left alone');
    }

    public function test_team_page_averages_count_the_confirmed_zeros(): void
    {
        $this->stat(['home_yellow_cards' => 2, 'away_yellow_cards' => 1, 'home_red_cards' => 1, 'away_red_cards' => 0], ['red_card']);
        $this->stat(['home_yellow_cards' => 1, 'away_yellow_cards' => 1], ['goal']);

        $t = $this->get(route('teams.show', $this->a))->assertOk()->viewData('seasonAnalytics')['technical'];

        $this->assertSame(0.5, $t['avg_red_cards']);   // 1 red in 2 matches, not in 1
        $this->assertSame(1.5, $t['avg_yellow_cards']);
    }

    public function test_original_rows_are_not_modified(): void
    {
        $s = $this->stat([], ['goal']);

        $this->assertSame([0, 0, 0, 0], $this->apply($s));

        $this->assertNull($s->home_red_cards);
        $this->assertFalse($s->isDirty());
        $this->assertNull($s->fresh()->home_red_cards);
    }
}
