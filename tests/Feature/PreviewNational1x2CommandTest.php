<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Country;
use App\Models\FootballMatch;
use App\Models\Prediction;
use App\Models\Season;
use App\Models\Team;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class PreviewNational1x2CommandTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<Team> */
    private array $teams;
    private Competition $league;
    private Season $season;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-24 12:00:00');
        config(['national-prediction.min_training_matches' => 6]);
        $country = Country::create(['name' => 'Turkey', 'football_code' => 'TR']);
        $this->league = Competition::create(['country_id' => $country->id, 'name' => 'Super Lig', 'slug' => 'turkey-super-lig', 'format' => 'league', 'is_active' => true]);
        $this->season = Season::create(['competition_id' => $this->league->id, 'name' => '2026/27', 'year_start' => 2026, 'year_end' => 2027]);
        $this->teams = array_map(fn ($n) => Team::create(['name' => $n, 'country_id' => $country->id]), ['Alfa', 'Beta', 'Gamma', 'Delta']);
        $day = 0;
        foreach ($this->teams as $i => $home) {
            foreach ($this->teams as $j => $away) {
                if ($i !== $j) {
                    $this->match($home, $away, Carbon::parse('2026-10-01 18:00:00')->addDays($day++), 'finished', max(0, $j - $i) + 1, max(0, $i - $j));
                }
            }
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function match(Team $home, Team $away, Carbon $at, string $status, ?int $h = null, ?int $a = null): FootballMatch
    {
        return FootballMatch::create(['competition_id' => $this->league->id, 'season_id' => $this->season->id, 'home_team_id' => $home->id, 'away_team_id' => $away->id,
            'kickoff_at' => $at, 'status' => $status, 'home_score_ft' => $h, 'away_score_ft' => $a]);
    }

    private function runPreview(array $options = []): string
    {
        $this->assertSame(0, Artisan::call('robetting:national-1x2-preview', $options));

        return Artisan::output();
    }

    public function test_it_lists_upcoming_matches_without_writing_anything(): void
    {
        $this->match($this->teams[0], $this->teams[3], Carbon::parse('2027-01-15 17:00:00'), 'scheduled');

        $out = $this->runPreview();

        $this->assertStringContainsString('Alfa - Delta', $out);
        $this->assertStringContainsString('limited history', $out);
        $this->assertSame(0, Prediction::count());
    }

    public function test_backtest_uses_only_matches_of_earlier_days(): void
    {
        $before = $this->runPreview(['--backtest' => true]);
        $this->assertStringContainsString('6 matches', $before, 'the first six matches are only training');

        // Same day as the last evaluated match: it is evaluated too, but must not enter the training of that day.
        $last = FootballMatch::orderByDesc('kickoff_at')->first();
        $same = $this->match($this->teams[0], $this->teams[1], $last->kickoff_at->copy()->subHours(3), 'finished', 9, 0);
        $a = $this->runPreview(['--backtest' => true]);
        $last->update(['home_score_ft' => $last->home_score_ft + 5, 'away_score_ft' => $last->away_score_ft + 5]);   // same outcome, other goals
        $b = $this->runPreview(['--backtest' => true]);

        $this->assertStringContainsString('7 matches', $a);
        $this->assertSame($a, $b, 'goals of a match never influence the estimates of its own day');
        $this->assertNotNull($same);
    }

    public function test_a_league_that_is_not_on_trial_is_refused(): void
    {
        $this->artisan('robetting:national-1x2-preview', ['--competition' => 'serie-a'])->assertFailed();
    }
}
