<?php

namespace Tests\Unit;

use App\Services\Matches\MatchInsightBuilder;
use PHPUnit\Framework\TestCase;

class MatchInsightBuilderTest extends TestCase
{
    private function form(int $points, int $matches = 5): array
    {
        return ['available' => true, 'points' => $points, 'matches' => $matches];
    }

    public function test_favourite_wording_follows_the_gap_between_the_two_wins(): void
    {
        $strong = MatchInsightBuilder::build('Inter', 'Milan', ['home' => 0.50, 'draw' => 0.25, 'away' => 0.25]);
        $this->assertSame('Inter parte favorito, ma Milan ha comunque le sue possibilità.', $strong[0]);

        $slight = MatchInsightBuilder::build('Inter', 'Milan', ['home' => 0.32, 'draw' => 0.30, 'away' => 0.38]);
        $this->assertSame('Milan è leggermente favorito: partita aperta.', $slight[0]);

        $even = MatchInsightBuilder::build('Inter', 'Milan', ['home' => 0.36, 'draw' => 0.30, 'away' => 0.34]);
        $this->assertSame('Partita equilibrata: le due squadre hanno possibilità simili di vincere.', $even[0]);

        $draw = MatchInsightBuilder::build('Inter', 'Milan', ['home' => 0.30, 'draw' => 0.40, 'away' => 0.30]);
        $this->assertStringContainsString('il pareggio è l\'esito più probabile', $draw[0]);
    }

    public function test_goal_sentence_uses_over_2_5_and_both_teams_to_score(): void
    {
        $x = ['home' => 0.4, 'draw' => 0.3, 'away' => 0.3];
        $this->assertSame('Ci aspettiamo una partita con diversi gol e che segnino entrambe le squadre.', MatchInsightBuilder::build('A', 'B', $x, ['over25' => 0.62, 'btts' => 0.65])[1]);
        $this->assertSame('Ci aspettiamo una partita con pochi gol, con almeno una delle due squadre che potrebbe non segnare.', MatchInsightBuilder::build('A', 'B', $x, ['over25' => 0.38, 'btts' => 0.35])[1]);
        $this->assertSame('Il numero di gol atteso è nella media.', MatchInsightBuilder::build('A', 'B', $x, ['over25' => 0.5, 'btts' => 0.5])[1]);
        $this->assertCount(1, MatchInsightBuilder::build('A', 'B', $x, []));   // no goal data: no goal sentence
    }

    public function test_form_sentence_only_for_clear_cases_with_five_matches(): void
    {
        $x = ['home' => 0.4, 'draw' => 0.3, 'away' => 0.3];
        $both = MatchInsightBuilder::build('A', 'B', $x, [], ['home' => $this->form(13), 'away' => $this->form(12)]);
        $this->assertSame('Entrambe le squadre arrivano in ottima forma.', $both[1]);

        $mixed = MatchInsightBuilder::build('A', 'B', $x, [], ['home' => $this->form(13), 'away' => $this->form(3)]);
        $this->assertSame('A arriva in ottima forma (13 punti nelle ultime 5), mentre B arriva in un momento difficile (3 punti nelle ultime 5).', $mixed[1]);

        $this->assertCount(1, MatchInsightBuilder::build('A', 'B', $x, [], ['home' => $this->form(8), 'away' => $this->form(7)]));   // average form: nothing to say
        $this->assertCount(1, MatchInsightBuilder::build('A', 'B', $x, [], ['home' => $this->form(13, 3)]));                      // fewer than 5 matches
    }

    public function test_no_betting_wording(): void
    {
        $all = implode(' ', MatchInsightBuilder::build('A', 'B', ['home' => 0.6, 'draw' => 0.2, 'away' => 0.2], ['over25' => 0.7, 'btts' => 0.7], ['home' => $this->form(15), 'away' => $this->form(0)]));
        foreach (['scommett', 'gioca', 'punta', 'consigl', 'sicur'] as $w) {
            $this->assertStringNotContainsStringIgnoringCase($w, $all);
        }
    }
}
