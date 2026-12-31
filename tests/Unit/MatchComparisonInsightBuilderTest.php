<?php

namespace Tests\Unit;

use App\Services\Matches\MatchComparisonInsightBuilder as B;
use PHPUnit\Framework\TestCase;

/** The insight box comments Confronto Squadre on the scope shown on screen: only what is out of the ordinary. */
class MatchComparisonInsightBuilderTest extends TestCase
{
    private function summary(int $w, int $d, int $l, float $gf = 1.5, float $ga = 1.5, int $clean = 3): array
    {
        return ['matches_played' => $w + $d + $l, 'wins' => $w, 'draws' => $d, 'losses' => $l, 'points' => 3 * $w + $d, 'avg_goals_for' => $gf, 'avg_goals_against' => $ga, 'clean_sheets' => $clean];
    }

    private function scope(array $home, array $away, array $over = []): array
    {
        $side = fn (array $s, string $k) => ['summary' => $s, 'technical' => $over['technical'][$k] ?? [],
            'market_trends' => ['full_time_goals' => ['over_2_5' => $over['goals'][$k] ?? ['count' => 9, 'total' => 16, 'percentage' => 56.0]]]];

        return ['key' => 'total', 'season' => ['home' => $side($home, 'home'), 'away' => $side($away, 'away')],
            'split' => ['home' => ['summary' => $over['split']['home'] ?? $this->summary(4, 2, 3)], 'away' => ['summary' => $over['split']['away'] ?? $this->summary(3, 2, 4)]],
            'tooltips' => array_map(fn ($r) => ['last10' => array_map(fn ($x) => ['result' => $x], str_split($r))], $over['form'] ?? ['home' => 'WLDWL', 'away' => 'LWDWL'])];
    }

    private function texts(array $insight): array
    {
        return array_column($insight['signals'], 'text');
    }

    public function test_headline_compares_the_two_seasons(): void
    {
        $h = fn (array $a, array $b) => B::build('Parma', 'Napoli', $this->scope($a, $b))['headline'];

        $this->assertSame('Finora Napoli ha fatto molto meglio: 10 vittorie in 18 partite, contro 3 vittorie in 16 partite di Parma.', $h($this->summary(3, 3, 10), $this->summary(10, 4, 4)));
        $this->assertStringStartsWith('Finora Parma ha fatto un po\' meglio', $h($this->summary(7, 3, 6), $this->summary(5, 4, 7)));
        $this->assertStringStartsWith('Due stagioni simili: 6 vittorie', $h($this->summary(6, 4, 6), $this->summary(6, 3, 7)));
    }

    public function test_ordinary_numbers_give_no_signal_and_few_matches_give_no_comment(): void
    {
        $this->assertSame([], B::build('A', 'B', $this->scope($this->summary(6, 4, 6), $this->summary(6, 4, 6)))['signals']);
        $this->assertNull(B::build('A', 'B', $this->scope($this->summary(2, 1, 1), $this->summary(6, 4, 6))));
    }

    public function test_streak_venue_and_goals(): void
    {
        $r = B::build('Parma', 'Napoli', $this->scope($this->summary(6, 4, 6), $this->summary(6, 4, 6), [
            'form' => ['home' => 'WWDLDLL', 'away' => 'DDDDDDDDDD'],
            'split' => ['home' => $this->summary(1, 2, 5), 'away' => $this->summary(6, 1, 1)],
            'goals' => ['home' => ['count' => 13, 'total' => 16, 'percentage' => 81.0], 'away' => ['count' => 14, 'total' => 18, 'percentage' => 78.0]],
        ]));

        $texts = $this->texts($r);
        $this->assertContains('Napoli non vince da almeno 10 partite.', $texts);   // the longer run wins the topic
        $this->assertContains('Napoli va forte in trasferta: 6 vittorie in 8 partite.', $texts);
        $this->assertContains('Parma fatica in casa: 1 vittoria in 8 partite.', $texts);
        $this->assertContains('Le partite di entrambe hanno molti gol: almeno 3 in 13 su 16 per Parma e in 14 su 18 per Napoli.', $texts);
        $this->assertSame(['confronto'], array_values(array_unique(array_column($r['signals'], 'go'))));
        $this->assertContains('#cs-venue-total', array_column($r['signals'], 'href'));
    }

    public function test_the_streak_names_the_competition_only_in_that_scope(): void
    {
        $scope = $this->scope($this->summary(6, 4, 6), $this->summary(6, 4, 6), ['form' => ['home' => 'WDDLD', 'away' => 'LW']]);

        $this->assertSame(['Parma non vince da 4 partite.'], $this->texts(B::build('Parma', 'Napoli', $scope, 'Serie A')));
        $this->assertSame(['Parma non vince da 4 partite in Serie A.'], $this->texts(B::build('Parma', 'Napoli', ['key' => 'competition'] + $scope, 'Serie A')));
    }

    public function test_attack_defence_and_the_limit_of_four(): void
    {
        $r = B::build('Parma', 'Napoli', $this->scope($this->summary(2, 3, 11, 0.8, 2.3), $this->summary(12, 3, 1, 2.4, 0.7, 9), [
            'technical' => ['home' => ['avg_shot_diff' => -7.0, 'avg_shots_for' => 9.0, 'avg_shots_against' => 16.0, 'avg_yellow_cards' => 2.9]],
            'form' => ['home' => 'LLLLL', 'away' => 'WWWWW'],
        ]));

        $this->assertCount(B::MAX_SIGNALS, $r['signals']);
        $this->assertCount(B::MAX_SIGNALS, array_unique(array_column($r['signals'], 'key')));
        $this->assertContains('Napoli ha una difesa solida: 0,70 gol subiti a partita e 9 partite senza subirne.', $this->texts($r));
    }
}
