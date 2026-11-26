<?php

namespace App\Services\DataSources\ApiFootball\National;

/**
 * Step 149 - pure validation of /fixtures?ids= batch items BEFORE anything is written. No DB, no I/O.
 *
 * An item is either rejected entirely (cannot be trusted: unknown / duplicate / unfinished fixture, team ids that disagree with the
 * fixture list) or accepted with a stats_ok flag. Statistics are written only when stats_ok: both teams present, ids matching the
 * fixture, every key counter null / integer / digit string. Absent or partial statistics are reported, never turned into zeros and
 * never written (an incomplete answer must not create or overwrite a statistics row).
 */
class NationalBatchValidator
{
    private const FINISHED = ['FT', 'AET', 'PEN'];

    /** Counters the prediction families read; any other type is stored by the importer as-is. */
    private const KEY_TYPES = ['Corner Kicks', 'Shots on Goal', 'Fouls', 'Yellow Cards'];

    /**
     * @param  array<string,mixed>  $fixturesBody  body of /fixtures?league=&season=
     * @param  array<int,array>     $batchBodies   bodies of /fixtures?ids= (each with a `response` list)
     * @return array{accepted: array<int,array>, stats_ok: array<int,bool>, issues: array<string,int>, samples: array<string,list<int>>, finished_without_detail: int}
     */
    public static function validate(array $fixturesBody, array $batchBodies): array
    {
        $list = [];
        foreach ($fixturesBody['response'] ?? [] as $f) {
            $list[(int) ($f['fixture']['id'] ?? 0)] = $f;
        }

        $accepted = [];
        $statsOk  = [];
        $issues   = [];
        $samples  = [];
        $note = function (string $k, int $id) use (&$issues, &$samples): void {
            $issues[$k] = ($issues[$k] ?? 0) + 1;
            if (count($samples[$k] ?? []) < 5) {
                $samples[$k][] = $id;
            }
        };

        foreach ($batchBodies as $body) {
            foreach ($body['response'] ?? [] as $item) {
                $id = (int) ($item['fixture']['id'] ?? 0);
                if ($id === 0 || !isset($list[$id])) {
                    $note('unknown_fixture', $id);
                    continue;
                }
                if (isset($accepted[$id])) {
                    $note('duplicate_fixture', $id);
                    continue;
                }
                if (!in_array($item['fixture']['status']['short'] ?? '', self::FINISHED, true)) {
                    $note('not_finished', $id);
                    continue;
                }
                $home = (int) ($list[$id]['teams']['home']['id'] ?? -1);
                $away = (int) ($list[$id]['teams']['away']['id'] ?? -2);
                if ((int) ($item['teams']['home']['id'] ?? -3) !== $home || (int) ($item['teams']['away']['id'] ?? -4) !== $away) {
                    $note('team_mismatch', $id);
                    continue;
                }

                $accepted[$id] = $item;
                $statsOk[$id]  = self::statisticsValid($item['statistics'] ?? [], $home, $away, $id, $note);
            }
        }

        $finished = 0;
        foreach ($list as $id => $f) {
            if (in_array($f['fixture']['status']['short'] ?? '', self::FINISHED, true) && !isset($accepted[$id])) {
                $finished++;
            }
        }

        return ['accepted' => $accepted, 'stats_ok' => $statsOk, 'issues' => $issues, 'samples' => $samples, 'finished_without_detail' => $finished];
    }

    private static function statisticsValid(array $statistics, int $home, int $away, int $id, callable $note): bool
    {
        if ($statistics === []) {
            $note('stats_absent', $id);

            return false;
        }

        $teams = array_map(static fn ($e) => (int) ($e['team']['id'] ?? 0), $statistics);
        sort($teams);
        $expect = [$home, $away];
        sort($expect);
        if (count($statistics) !== 2 || $teams !== $expect) {
            $note('stats_incomplete_teams', $id);

            return false;
        }

        foreach ($statistics as $entry) {
            foreach ($entry['statistics'] ?? [] as $s) {
                if (!in_array($s['type'] ?? '', self::KEY_TYPES, true)) {
                    continue;
                }
                $v = $s['value'] ?? null;
                if ($v !== null && !is_int($v) && !(is_string($v) && ctype_digit($v))) {
                    $note('stats_invalid_value', $id);

                    return false;
                }
            }
        }

        return true;
    }
}
