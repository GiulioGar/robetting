<?php

namespace Tests\Unit;

use App\Services\Matches\MatchInsightBuilder as B;
use PHPUnit\Framework\TestCase;

class MatchInsightBuilderTest extends TestCase
{
    private function ctx(array $extra = [], array $x12 = ['home' => 0.36, 'draw' => 0.30, 'away' => 0.34]): array
    {
        return ['home' => 'Inter', 'away' => 'Milan', 'x12' => $x12] + $extra;
    }

    private function keys(array $r): array
    {
        return array_column($r['signals'], 'key');
    }

    public function test_headline_follows_the_gap_between_the_two_most_likely_outcomes(): void
    {
        $this->assertSame('Inter è nettamente favorito: 65% di probabilità di vittoria.', B::build($this->ctx([], ['home' => 0.65, 'draw' => 0.20, 'away' => 0.15]))['headline']);
        $this->assertSame('Inter parte favorito (55%), ma Milan ha comunque le sue possibilità.', B::build($this->ctx([], ['home' => 0.55, 'draw' => 0.25, 'away' => 0.20]))['headline']);
        $this->assertSame('Milan è leggermente favorito: partita aperta.', B::build($this->ctx([], ['home' => 0.28, 'draw' => 0.27, 'away' => 0.45]))['headline']);
        $this->assertSame('Partita equilibrata: le due squadre hanno possibilità simili di vincere.', B::build($this->ctx())['headline']);
        $this->assertStringContainsString('il pareggio è l\'esito più probabile', B::build($this->ctx([], ['home' => 0.30, 'draw' => 0.40, 'away' => 0.30]))['headline']);
    }

    public function test_goal_signals_use_the_audited_thresholds(): void
    {
        $many = B::build($this->ctx(['over25' => 0.66, 'btts' => 0.64]));
        $this->assertSame('up', $many['signals'][0]['tone']);
        $this->assertStringContainsString('segnino entrambe', $many['signals'][0]['text']);
        $this->assertSame('down', B::build($this->ctx(['over25' => 0.51]))['signals'][0]['tone']);
        $this->assertSame([], B::build($this->ctx(['over25' => 0.60]))['signals']);       // ordinary match: nothing to say
    }

    public function test_family_signals_fire_only_past_p80_or_p20_and_only_where_the_audit_validated_them(): void
    {
        $r = B::build($this->ctx(['families' => ['corner' => 10.0, 'sot' => 8.0, 'fouls' => 21.0, 'yellows' => 3.8]]));
        $this->assertEqualsCanonicalizing(['corner', 'fouls'], $this->keys($r));             // low sot not validated, typical yellows
        $fouls = collect($r['signals'])->firstWhere('key', 'fouls');
        $this->assertSame('Partita poco fallosa: ne stimiamo 21,0 (in una partita tipica sono circa 23,1).', $fouls['text']);
        $this->assertSame('#fam-fouls', $fouls['href']);
    }

    public function test_form_merges_both_teams_and_away_winless_record(): void
    {
        $r = B::build($this->ctx(['form' => ['home' => 13, 'away' => 2], 'away_venue_wins' => 0]));
        $form = collect($r['signals'])->firstWhere('key', 'form');
        $this->assertSame('Inter arriva in ottima forma (13 punti nelle ultime 5), mentre Milan attraversa un momento difficile (2 punti nelle ultime 5).', $form['text']);
        $this->assertContains('venue', $this->keys($r));
        $this->assertSame([], B::build($this->ctx(['form' => ['home' => 8, 'away' => null], 'away_venue_wins' => 1]))['signals']);
    }

    public function test_neutral_facts_never_outrank_real_signals_and_never_say_who_is_favoured(): void
    {
        $r = B::build($this->ctx([
            'over25' => 0.70, 'families' => ['fouls' => 26.0, 'yellows' => 4.5], 'form' => ['home' => 12, 'away' => 7],
            'absences' => ['home' => ['out' => 5, 'suspended' => 1], 'away' => ['out' => 1, 'suspended' => 0]],
            'h2h' => ['n' => 4, 'over' => 4, 'btts' => 2], 'schedule' => ['home' => ['rest_days' => 3, 'm14' => 2], 'away' => null],
        ]));
        $this->assertCount(B::MAX_SIGNALS, $r['signals']);
        $this->assertNotContains('absences', $this->keys($r));                                 // 4 real signals take every slot

        $neutral = B::build($this->ctx([
            'absences' => ['home' => ['out' => 5, 'suspended' => 1], 'away' => null],
            'h2h' => ['n' => 4, 'over' => 0, 'btts' => 1], 'schedule' => ['home' => null, 'away' => ['rest_days' => 6, 'm14' => 4]],
        ]));
        $this->assertSame(['absences', 'h2h', 'schedule'], $this->keys($neutral));
        $this->assertSame('Inter senza 5 giocatori, tra cui 1 squalificato.', $neutral['signals'][0]['text']);
        $this->assertSame('Negli ultimi 4 precedenti non si sono mai segnati più di 2 gol.', $neutral['signals'][1]['text']);
        $this->assertSame('Milan: quinta partita in 15 giorni.', $neutral['signals'][2]['text']);
        foreach ($neutral['signals'] as $s) {
            $this->assertSame('info', $s['tone']);
            $this->assertDoesNotMatchRegularExpression('/quindi|vantaggi|svantaggi|consigl|scommess|\bgioca\b|\bpunta\b/i', $s['text']);
        }
    }

    public function test_short_head_to_head_and_missing_data_produce_nothing(): void
    {
        $r = B::build($this->ctx(['h2h' => ['n' => 3, 'over' => 3, 'btts' => 3], 'absences' => ['home' => null, 'away' => null], 'families' => [], 'form' => []]));
        $this->assertSame([], $r['signals']);
    }
}
