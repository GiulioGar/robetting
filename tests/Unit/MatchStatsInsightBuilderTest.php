<?php

namespace Tests\Unit;

use App\Services\Matches\MatchStatsInsightBuilder as B;
use PHPUnit\Framework\TestCase;

/** The insight box comments the numbers of Statistiche Dettagliate: only what is out of the ordinary, never invented. */
class MatchStatsInsightBuilderTest extends TestCase
{
    private function style(array $rows): array
    {
        return [['key' => 'x', 'title' => 'x', 'rows' => array_map(fn ($k, $v) => ['key' => $k, 'home' => $v[0], 'away' => $v[1]], array_keys($rows), $rows)]];
    }

    private function timing(array $for, array $against, int $first, int $matches = 16): array
    {
        return ['matches' => $matches, 'for' => $for, 'against' => $against, 'first' => $first];
    }

    private function texts(?array $insight): string
    {
        return implode(' | ', array_column($insight['signals'], 'text'));
    }

    public function test_headline_describes_possession_and_chances(): void
    {
        $h = fn (array $rows) => B::build('Parma', 'Napoli', ['style' => $this->style($rows)])['headline'];

        $this->assertSame('Napoli tiene di più il pallone (51% contro 40%) e crea più occasioni (1,70 contro 0,92 gol attesi).', $h(['possession' => [40, 51], 'xg' => [0.92, 1.7]]));
        $this->assertSame('Napoli tiene di più il pallone, ma Parma crea più occasioni (1,80 contro 1,30 gol attesi).', $h(['possession' => [40, 51], 'xg' => [1.8, 1.3]]));
        $this->assertStringContainsString('si somigliano', $h(['possession' => [49, 51], 'xg' => [1.4, 1.5]]));
    }

    public function test_signals_fire_only_when_out_of_the_ordinary(): void
    {
        $normal = ['timing' => ['home' => $this->timing([3, 3, 3, 3, 3, 3], [3, 3, 3, 3, 3, 3], 8), 'away' => null],
            'style' => $this->style(['save_rate' => [68, 69], 'xg_against' => [1.6, 1.5]])];
        $this->assertNull(B::build('Parma', 'Napoli', $normal));

        $late = ['timing' => ['home' => $this->timing([0, 0, 4, 4, 0, 4], [2, 3, 3, 4, 8, 10], 4), 'away' => null]];
        $text = $this->texts(B::build('Parma', 'Napoli', $late));
        $this->assertStringContainsString('Parma soffre nel finale: 10 dei 30 gol subiti sono arrivati dopo il 75° minuto.', $text);
        $this->assertStringContainsString('ha segnato per prima solo in 4 partite su 16', $text);
    }

    public function test_a_missing_key_player_comes_first_and_topics_are_never_repeated(): void
    {
        $leaders = ['rated' => [['player_id' => 7, 'rating' => 7.17]], 'categories' => [['key' => 'goals', 'top' => [['player_id' => 9, 'value' => 6], ['player_id' => 7, 'value' => 3]]]]];
        $details = [
            'players' => [7 => ['name' => 'Junior Messias', 'absent' => true], 9 => ['name' => 'M. Osmajić', 'absent' => false]],
            'leaders' => ['home' => null, 'away' => $leaders],
            'workload' => ['home' => ['level' => 1, 'label' => 'Molto affaticata', 'reason' => '2 giorni di riposo e 4 partite nelle ultime 2 settimane'], 'away' => ['level' => 2, 'label' => 'Affaticata', 'reason' => 'x']],
            'style' => $this->style(['save_rate' => [80, 60], 'xg_against' => [2.2, 2.0], 'tackles' => [19, 19], 'dribbles' => [9, 9]]),
        ];
        $r = B::build('Cagliari', 'Genoa', $details, ['home' => 6.0, 'away' => null]);

        $this->assertCount(B::MAX_SIGNALS, $r['signals']);
        $this->assertCount(B::MAX_SIGNALS, array_unique(array_column($r['signals'], 'key')));
        $this->assertStringContainsString('Cagliari arriva molto affaticata: 2 giorni di riposo', $this->texts($r));
        $this->assertStringContainsString('Genoa deve fare a meno di Junior Messias, il giocatore con il voto medio più alto (7,17).', $this->texts($r));

        $details['players'][9]['absent'] = true;
        $this->assertStringContainsString('M. Osmajić, il suo miglior marcatore (6 gol)', $this->texts(B::build('Cagliari', 'Genoa', $details)));
    }

    public function test_no_data_no_comment(): void
    {
        $this->assertNull(B::build('A', 'B', []));
    }
}
