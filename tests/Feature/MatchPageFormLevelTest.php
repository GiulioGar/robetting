<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Country;
use App\Models\FootballMatch;
use App\Models\Season;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Recent-form indicator in the match header: counts results from any competition, n.d. with too few matches. */
class MatchPageFormLevelTest extends TestCase
{
    use RefreshDatabase;

    public function test_form_badges_use_results_of_any_competition_and_show_nd_when_insufficient(): void
    {
        $country = Country::create(['name' => 'Italy', 'code' => 'IT']);
        $league  = Competition::create(['name' => 'Serie A', 'slug' => 'serie-a-form', 'country_id' => $country->id]);
        $other   = Competition::create(['name' => 'NB I', 'slug' => 'nb-i-form', 'country_id' => $country->id]);
        $season  = fn (Competition $c) => Season::create(['competition_id' => $c->id, 'name' => '2026/27', 'year_start' => 2026, 'year_end' => 2027]);
        $sLeague = $season($league);
        $sOther  = $season($other);
        $home = Team::create(['name' => 'Napoli', 'country_id' => $country->id]);
        $away = Team::create(['name' => 'Frosinone', 'country_id' => $country->id]);
        $opp  = Team::create(['name' => 'Opp', 'country_id' => $country->id]);

        $make = fn (Competition $c, Season $s, int $h, int $a, $when, string $status, ?int $hs, ?int $as) => FootballMatch::create([
            'competition_id' => $c->id, 'season_id' => $s->id, 'home_team_id' => $h, 'away_team_id' => $a,
            'kickoff_at' => $when, 'status' => $status, 'home_score_ft' => $hs, 'away_score_ft' => $as,
        ]);

        // Home team: 5 wins, three of them in a results-only competition.
        foreach ([1, 2] as $d) {
            $make($league, $sLeague, $home->id, $opp->id, now()->subDays($d * 5), 'finished', 2, 0);
        }
        foreach ([3, 4, 5] as $d) {
            $make($other, $sOther, $opp->id, $home->id, now()->subDays($d * 5), 'finished', 0, 1);
        }
        // Away team: only 4 finished matches → n.d.
        foreach ([1, 2, 3, 4] as $d) {
            $make($league, $sLeague, $away->id, $opp->id, now()->subDays($d * 5), 'finished', 0, 3);
        }

        $match = $make($league, $sLeague, $home->id, $away->id, now()->addDays(2), 'scheduled', null, null);
        $html  = $this->get(route('matches.show', $match))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/data-form="home" data-form-level="Eccellente"[^>]*>.*?15\/15/s', $html);
        $this->assertStringContainsString('data-form="away" data-form-level="n.d."', $html);
        $this->assertStringContainsString('Forma n.d.', $html);
        $this->assertStringContainsString('Non considera la forza degli avversari.', $html);

        // Pill tooltips: one card per match, oldest -> newest, with opponent, score, competition and venue.
        $details = $this->get(route('matches.show', $match))->viewData('formLevels')['home']['details'];
        $this->assertCount(5, $details);
        $this->assertSame(['V', 'V', 'V', 'V', 'V'], array_column($details, 'result'));
        $this->assertSame('NB I', $details[0]['competition']);
        $this->assertFalse($details[0]['at_home']);
        $this->assertSame(['Opp', 'Napoli', 0, 1], [$details[0]['home'], $details[0]['away'], $details[0]['home_score'], $details[0]['away_score']]);
        $this->assertSame('Serie A', $details[4]['competition']);
        $this->assertTrue($details[4]['at_home']);
        $this->assertSame(10, substr_count($html, 'data-ftip>'));                      // 5 pills x (hero + standings strip) for the home team
        $this->assertStringContainsString('aria-label="Vittoria: Napoli 2-0 Opp', $html);
        $this->assertStringContainsString('NB I · In trasferta', $html);
    }
}
