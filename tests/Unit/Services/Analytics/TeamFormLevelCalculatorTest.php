<?php

namespace Tests\Unit\Services\Analytics;

use App\Services\Analytics\TeamFormLevelCalculator;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TeamFormLevelCalculatorTest extends TestCase
{
    private const TEAM = 1;

    private function m(string $kickoff, int $for, int $against, string $status = 'finished', bool $home = true): object
    {
        return (object) [
            'status'        => $status,
            'kickoff_at'    => Carbon::parse($kickoff),
            'home_team_id'  => $home ? self::TEAM : 99,
            'away_team_id'  => $home ? 99 : self::TEAM,
            'home_score_ft' => $home ? $for : $against,
            'away_score_ft' => $home ? $against : $for,
        ];
    }

    /** Five matches, one per week, ending 3 days before the target, with the given W/D/L results. */
    private function run5(string $results)
    {
        $out = collect();
        foreach (str_split($results) as $i => $r) {
            [$f, $a] = ['W' => [2, 0], 'D' => [1, 1], 'L' => [0, 2]][$r];
            $out->push($this->m(Carbon::parse('2026-11-01')->subDays(7 * (4 - $i))->toDateTimeString(), $f, $a, 'finished', $i % 2 === 0));
        }

        return $out;
    }

    private function target(): Carbon
    {
        return Carbon::parse('2026-11-04');
    }

    #[DataProvider('thresholds')]
    public function test_points_map_to_levels(string $results, int $points, string $level): void
    {
        $r = TeamFormLevelCalculator::calculate($this->run5($results), self::TEAM, $this->target());

        $this->assertTrue($r['available']);
        $this->assertSame($points, $r['points']);
        $this->assertSame($level, $r['level']);
    }

    public static function thresholds(): array
    {
        return [
            '15 Eccellente' => ['WWWWW', 15, 'Eccellente'],
            '12 Eccellente' => ['WWWWL', 12, 'Eccellente'],
            '11 Buona'      => ['WWWDD', 11, 'Buona'],
            '9 Buona'       => ['WWWLL', 9, 'Buona'],
            '8 Media'       => ['WWDDL', 8, 'Media'],
            '6 Media'       => ['WWLLL', 6, 'Media'],
            '5 Scarsa'      => ['WDDLL', 5, 'Scarsa'],
            '3 Scarsa'      => ['WLLLL', 3, 'Scarsa'],
            '2 Disastrosa'  => ['DDLLL', 2, 'Disastrosa'],
            '0 Disastrosa'  => ['LLLLL', 0, 'Disastrosa'],
        ];
    }

    public function test_fewer_than_five_matches_is_unavailable(): void
    {
        $r = TeamFormLevelCalculator::calculate($this->run5('WWWWW')->take(-4), self::TEAM, $this->target());

        $this->assertFalse($r['available']);
        $this->assertNull($r['level']);
        $this->assertNull($r['points']);
        $this->assertSame('insufficient_matches', $r['reason']);
    }

    public function test_awarded_walkover_missing_score_and_future_matches_are_not_counted(): void
    {
        $five = $this->run5('WWWWW');
        $extra = collect([
            $this->m('2026-11-02 12:00:00', 0, 3, 'awarded'),
            $this->m('2026-11-02 13:00:00', 0, 3, 'walkover'),
            $this->m('2026-11-05 12:00:00', 0, 3), // after the target kickoff
        ]);
        $nullScore = $this->m('2026-11-03 12:00:00', 0, 0);
        $nullScore->home_score_ft = null;

        $r = TeamFormLevelCalculator::calculate($five->concat($extra)->push($nullScore), self::TEAM, $this->target());

        $this->assertSame(15, $r['points']);
        $this->assertSame('Eccellente', $r['level']);
    }

    public function test_only_the_latest_five_count_and_order_is_irrelevant(): void
    {
        $old = $this->m('2026-09-01 12:00:00', 0, 5); // sixth, older loss
        $r = TeamFormLevelCalculator::calculate($this->run5('WWWWW')->push($old)->reverse()->values(), self::TEAM, $this->target());

        $this->assertSame(15, $r['points']);
    }

    public function test_last_match_more_than_60_days_before_kickoff_is_stale(): void
    {
        $r = TeamFormLevelCalculator::calculate($this->run5('WWWWW'), self::TEAM, Carbon::parse('2026-11-01')->addDays(61));
        $this->assertFalse($r['available']);
        $this->assertSame('stale', $r['reason']);

        $ok = TeamFormLevelCalculator::calculate($this->run5('WWWWW'), self::TEAM, Carbon::parse('2026-11-01')->addDays(60));
        $this->assertTrue($ok['available']);
    }

    public function test_away_perspective_is_handled(): void
    {
        $matches = collect(range(0, 4))->map(fn ($i) => $this->m(Carbon::parse('2026-10-01')->addDays($i * 3)->toDateTimeString(), 1, 0, 'finished', false));

        $this->assertSame(15, TeamFormLevelCalculator::calculate($matches, self::TEAM, $this->target())['points']);
    }
}
