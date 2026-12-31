<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Country;
use App\Models\DataSource;
use App\Models\FootballMatch;
use App\Models\MatchPlayerStatistic;
use App\Models\Player;
use App\Models\PlayerAbsence;
use App\Models\Season;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Statistiche Dettagliate: five plain blocks for everybody, technical E1-E12 blocks only with ?debug_stats=1. */
class MatchPageDetailsPaneTest extends TestCase
{
    use RefreshDatabase;

    private DataSource $ds;
    private Competition $c;
    private Season $s;
    private Team $home;
    private Team $away;
    private Team $other;
    private FootballMatch $match;

    protected function setUp(): void
    {
        parent::setUp();
        $country = Country::create(['name' => 'Italy', 'code' => 'IT']);
        $this->ds = DataSource::create(['slug' => 'api-football', 'name' => 'Api Football', 'source_type' => 'api']);
        $this->c = Competition::create(['name' => 'Serie A', 'slug' => 'serie-a', 'country_id' => $country->id]);
        $this->s = Season::create(['competition_id' => $this->c->id, 'name' => '2026/27', 'year_start' => 2026, 'year_end' => 2027, 'is_current' => true]);
        [$this->home, $this->away, $this->other] = array_map(fn ($n) => Team::create(['name' => $n, 'country_id' => $country->id]), ['Napoli', 'Parma', 'Lecce']);
        $this->match = $this->fixture($this->home, $this->away, 2, 'scheduled');
    }

    private function fixture(Team $h, Team $a, int $inDays, string $status): FootballMatch
    {
        return FootballMatch::create([
            'competition_id' => $this->c->id, 'season_id' => $this->s->id, 'home_team_id' => $h->id, 'away_team_id' => $a->id,
            'kickoff_at' => now()->addDays($inDays), 'status' => $status,
            'home_score_ft' => $status === 'finished' ? 1 : null, 'away_score_ft' => $status === 'finished' ? 0 : null,
        ]);
    }

    private function played(FootballMatch $m, Player $p, ?int $minutes): void
    {
        MatchPlayerStatistic::create(['match_id' => $m->id, 'player_id' => $p->id, 'team_id' => $this->home->id, 'data_source_id' => $this->ds->id,
            'games_minutes' => $minutes, 'games_substitute' => false]);
    }

    private function section(string $html, string $id): string
    {
        $this->assertStringContainsString('data-testid="' . $id . '"', $html);
        $from = substr($html, strpos($html, 'data-testid="' . $id . '"'));

        return substr($from, 0, strpos($from, '</section>'));
    }

    public function test_public_page_has_plain_blocks_and_no_technical_text(): void
    {
        $html = $this->get(route('matches.show', $this->match))->assertOk()->getContent();

        foreach (['dt-rest', 'dt-players', 'dt-lineup', 'dt-absences'] as $id) {
            $this->section($html, $id);
        }
        foreach (['E1–E12', 'half-life', 'Structural', 'Copertura lineup', 'Rating Elo', 'analysis-details', 'Assenza pesata'] as $technical) {
            $this->assertStringNotContainsString($technical, $html);
        }
        // both teams still at the starting rating: no made-up strength comparison
        $this->assertStringNotContainsString('data-testid="dt-strength"', $html);

        $this->get(route('matches.show', [$this->match, 'debug_stats' => 1]))->assertSee('data-testid="analysis-details"', false)->assertSee('Rating Elo');
    }

    public function test_most_used_players_skip_who_no_longer_plays_and_flag_the_absent(): void
    {
        $sold = Player::create(['name' => 'Sold Player']);
        $star = Player::create(['name' => 'Star Player', 'position' => 'Attacker']);
        $out  = Player::create(['name' => 'Injured Player']);
        $this->played($this->fixture($this->home, $this->other, -90, 'finished'), $sold, 90);
        foreach ([-40, -30, -20, -10, -5] as $d) {
            $m = $this->fixture($this->home, $this->other, $d, 'finished');
            $this->played($m, $star, 90);
            $this->played($m, $out, 60);
        }
        $this->match->forceFill(['injuries_fetched_at' => now()])->save();
        PlayerAbsence::create(['match_id' => $this->match->id, 'player_id' => $out->id, 'team_id' => $this->home->id, 'data_source_id' => $this->ds->id,
            'absence_type' => 'Missing Fixture', 'reason' => 'Knee Injury']);

        $r = $this->get(route('matches.show', $this->match))->assertOk();

        $this->assertSame(['Star Player', 'Injured Player'], array_column($r->viewData('keyPlayers')['home'], 'name'));
        $this->assertSame([450, 300], array_column($r->viewData('keyPlayers')['home'], 'minutes'));
        $this->assertSame([false, true], array_column($r->viewData('keyPlayers')['home'], 'absent'));
        $players = $this->section($r->getContent(), 'dt-players');
        $this->assertStringNotContainsString('Sold Player', $players);
        $this->assertStringContainsString('Attaccante · titolare 5 volte su 5', $players);
        $this->assertStringContainsString('Dati sui giocatori non disponibili.', $players);   // Parma
        $absences = $this->section($r->getContent(), 'dt-absences');
        $this->assertStringContainsString('Injured Player', $absences);
        $this->assertStringContainsString('Presenza fissa', $absences);
        $this->assertStringContainsString('Infortunio al ginocchio', $absences);
        $this->assertStringContainsString('Nessuna assenza segnalata.', $absences);
    }

    public function test_missing_absence_list_is_never_shown_as_nobody_out(): void
    {
        $absences = $this->section($this->get(route('matches.show', $this->match))->getContent(), 'dt-absences');

        $this->assertStringContainsString('Elenco degli assenti non ancora disponibile.', $absences);
        $this->assertStringNotContainsString('Nessuna', $absences);
    }
}
