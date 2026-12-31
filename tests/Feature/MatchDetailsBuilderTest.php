<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Country;
use App\Models\DataSource;
use App\Models\FootballMatch;
use App\Models\MatchEvent;
use App\Models\MatchPlayerStatistic;
use App\Models\MatchStatistic;
use App\Models\Player;
use App\Models\Season;
use App\Models\Team;
use App\Services\Matches\MatchDetailsBuilder as B;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Plain-language levels and averages behind "Statistiche Dettagliate". */
class MatchDetailsBuilderTest extends TestCase
{
    use RefreshDatabase;

    public function test_workload_levels_from_rested_to_very_tired(): void
    {
        $level = fn (?int $rest, int $m14, int $m30) => B::workload(['rest_days' => $rest, 'matches_last_7_days' => 0, 'matches_last_14_days' => $m14, 'matches_last_30_days' => $m30]);

        $this->assertNull($level(null, 0, 0));
        $this->assertSame('Riposata', $level(7, 1, 4)['label']);
        $this->assertSame('Carico normale', $level(3, 2, 5)['label']);
        $this->assertSame('Affaticata', $level(3, 3, 5)['label']);
        $this->assertSame([1, 'Molto affaticata'], [$level(2, 4, 7)['level'], $level(2, 4, 7)['label']]);
        $this->assertSame('1 giorno di riposo e 1 partita nelle ultime 2 settimane', $level(1, 1, 1)['reason']);
        $this->assertSame('20 giorni di riposo e nessuna partita nelle ultime 2 settimane', $level(20, 0, 1)['reason']);
    }

    public function test_player_roles_and_total_weight_of_the_absences(): void
    {
        $labels = array_map(fn ($u) => B::playerRole($u)['label'], [0.9, 0.75, 0.6, 0.3, 0.1, 0.0, null]);
        $this->assertSame(['Presenza fissa', 'Presenza fissa', 'Titolare', 'Rotazione', 'Riserva', 'Mai impiegato', 'Non valutabile'], $labels);

        $weight = fn (?float ...$shares) => B::absenceWeight(array_map(fn ($u) => B::playerRole($u), $shares))['label'];
        $this->assertSame('Nessuna assenza importante', $weight(0.1, 0.0));
        $this->assertSame('Assenze leggere', $weight(0.6));
        $this->assertSame('Assenze importanti', $weight(0.9, 0.3));
        $this->assertSame('Assenze pesanti', $weight(0.9, 0.9));
        $this->assertSame('Peso non valutabile', $weight(null));   // unknown is not "nobody important"
    }

    public function test_strength_ranks_the_teams_inside_their_competition(): void
    {
        $ratings = [1 => 1700.0, 2 => 1650.0, 3 => 1600.0, 4 => 1550.0, 5 => 1500.0, 6 => 1400.0, 99 => 2000.0];
        $s = B::strength($ratings, [1, 2, 3, 4, 5, 6], 1, 6);

        $this->assertSame([6, 1, 6], [$s['teams'], $s['home']['rank'], $s['away']['rank']]);   // team 99 plays elsewhere
        $this->assertSame([100.0, 0.0], [$s['home']['position'], $s['away']['position']]);
        $this->assertSame('Tra le più deboli', $s['away']['label']);
        $this->assertNull(B::strength($ratings, [1, 2, 3, 4, 5, 6], 1, 7), 'a team without rating is not placed on the scale');
        $this->assertNull(B::strength($ratings, [1, 2, 3], 1, 2), 'too few teams');

        $rows = array_map(fn ($id) => ['match_id' => $id, 'venue' => 'C'], [10, 11, 12]);
        $elo = fn (float ...$v) => array_combine([10, 11, 12], array_map(fn ($x) => ['home_elo' => 1.0, 'away_elo' => $x], $v));
        $hard = B::opponents($rows, $elo(1700, 1680, 1550), $s);
        $this->assertSame('Più difficili della media', $hard['label']);
        $this->assertSame([2, 3, 3], array_column($hard['matches'], 'difficulty'));   // newest first
        $this->assertSame('Più facili della media', B::opponents($rows, $elo(1400, 1450, 1550), $s)['label']);
        $this->assertNull(B::opponents(array_slice($rows, 0, 2), $elo(1700, 1680, 1550), $s));
    }

    public function test_usual_eleven_and_playing_style_come_from_the_stored_matches(): void
    {
        $country = Country::create(['name' => 'Italy', 'code' => 'IT']);
        $ds = DataSource::create(['slug' => 'api-football', 'name' => 'Api Football', 'source_type' => 'api']);
        $c = Competition::create(['name' => 'Serie A', 'slug' => 'serie-a', 'country_id' => $country->id]);
        $s = Season::create(['competition_id' => $c->id, 'name' => '2026/27', 'year_start' => 2026, 'year_end' => 2027, 'is_current' => true]);
        [$a, $b] = array_map(fn ($n) => Team::create(['name' => $n, 'country_id' => $country->id]), ['Napoli', 'Parma']);
        $line = ['G', 'D', 'D', 'D', 'D', 'M', 'M', 'M', 'F', 'F', 'F', 'F'];
        $players = array_map(fn ($i) => Player::create(['name' => "Player $i"]), range(0, 11));
        $matches = collect();
        foreach ([1, 2, 3] as $n) {
            $m = FootballMatch::create(['competition_id' => $c->id, 'season_id' => $s->id, 'home_team_id' => $a->id, 'away_team_id' => $b->id,
                'kickoff_at' => now()->subDays(30 - $n), 'status' => 'finished', 'home_score_ft' => 1, 'away_score_ft' => 1]);
            $matches->push($m);
            MatchStatistic::create(['match_id' => $m->id, 'data_source_id' => $ds->id, 'fetched_at' => now(), 'home_possession' => 60, 'away_possession' => 40,
                'home_passes_total' => 500, 'home_passes_accurate' => 400, 'away_passes_total' => 300, 'away_passes_accurate' => 210,
                'home_goalkeeper_saves' => 3, 'away_goalkeeper_saves' => 1, 'home_expected_goals' => $n === 1 ? 1.5 : null, 'away_expected_goals' => $n === 1 ? 0.5 : null]);
            foreach ($players as $i => $p) {
                $sub = $i === ($n === 3 ? 10 : 11);   // the last match swaps player 10 and player 11
                MatchPlayerStatistic::create(['match_id' => $m->id, 'player_id' => $p->id, 'team_id' => $a->id, 'data_source_id' => $ds->id, 'games_minutes' => $sub ? null : 90,
                    'games_substitute' => $sub, 'games_position' => $line[$i], 'duels_total' => $sub ? null : 10, 'duels_won' => $sub ? null : 6, 'tackles_total' => $i === 1 ? 4 : null]);
            }
        }
        $stats = MatchStatistic::all()->keyBy('match_id');
        $ids = $matches->reverse()->pluck('id')->values();

        $xi = B::usualEleven($a->id, $ids);
        $this->assertSame(3, $xi['matches']);
        $this->assertSame(['F' => 3, 'M' => 3, 'D' => 4, 'G' => 1], array_map('count', $xi['lines']));
        $this->assertSame([$players[8]->id, $players[9]->id, $players[10]->id], array_column($xi['lines']['F'], 'player_id'));
        $this->assertSame([$ids[0] => 1, $ids[1] => 0, $ids[2] => null], $xi['changes']);
        $this->assertSame([], B::usualEleven($b->id, $ids)['lines']);

        // Goals: home at 10', away at 90' (stoppage). The third match has an incomplete feed and is not counted: too few matches left.
        $goal = fn ($m, $team, $minute, $k, $detail = []) => MatchEvent::create(['match_id' => $m->id, 'data_source_id' => $ds->id, 'event_type' => 'goal',
            'minute' => $minute, 'team_id' => $team->id, 'source_event_key' => "k$k", 'detail' => $detail]);
        foreach ($matches as $k => $m) {
            $goal($m, $a, 10, "a$k");
            if ($k < 2) {
                $goal($m, $b, 90, "b$k");
            }
        }
        $this->assertNull(B::goalTiming($a->id, $matches));
        $goal($matches[2], $b, 90, 'b2');
        $goal($matches[2], $b, 120, 's', ['comments' => 'Penalty Shootout']);
        $t = B::goalTiming($a->id, $matches);
        $this->assertSame([3, 0, 0, 0, 0, 0], $t['for']);
        $this->assertSame([0, 0, 0, 0, 0, 3], $t['against']);
        $this->assertSame([3, 3, 0, 0, null], [$t['matches'], $t['first'], $t['first_won'], $t['conceded_first'], $t['peak_for']]);
        $this->assertSame([0, 3], [B::goalTiming($b->id, $matches)['first'], B::goalTiming($b->id, $matches)['conceded_first']]);

        // Leaders: 0 is "not rated"; whoever played the latest match for another team is left out.
        MatchPlayerStatistic::where('player_id', $players[2]->id)->update(['games_rating' => 7.5, 'goals_scored' => 2]);
        MatchPlayerStatistic::where('player_id', $players[3]->id)->update(['games_rating' => 0]);
        MatchPlayerStatistic::where('player_id', $players[4]->id)->update(['games_rating' => 9, 'goals_scored' => 5]);
        MatchPlayerStatistic::where('player_id', $players[4]->id)->where('match_id', $matches[2]->id)->update(['team_id' => $b->id]);
        $l = B::leaders($a->id, $matches);
        $this->assertSame([$players[2]->id], array_column($l['rated'], 'player_id'));
        $this->assertSame(7.5, $l['team_rating']);
        $goals = collect($l['categories'])->firstWhere('key', 'goals');
        $this->assertSame([[$players[2]->id, 6]], array_map(fn ($x) => [$x['player_id'], $x['value']], $goals['top']));
        $this->assertNull(B::leaders($a->id, collect()));
        MatchPlayerStatistic::where('player_id', $players[4]->id)->update(['team_id' => $a->id]);

        $style = collect(B::style($a->id, $matches, $b->id, $matches, $stats))->keyBy('key');
        $rows = collect($style['possession']['rows'])->keyBy('key');
        $this->assertSame([60.0, 40.0], [$rows['possession']['home'], $rows['possession']['away']]);
        $this->assertEqualsWithDelta(80, $rows['pass_accuracy']['home'], 0.001);
        $keeper = collect($style['keeper']['rows'])->keyBy('key');
        $this->assertEqualsWithDelta(75, $keeper['save_rate']['home'], 0.001);   // 3 saves, 1 goal conceded
        // Parma has no player data and xG exists for one match only: those rows are left out, never shown as zero.
        $this->assertFalse($style->has('defence'));
        $this->assertFalse($style->has('attack'));
    }
}
