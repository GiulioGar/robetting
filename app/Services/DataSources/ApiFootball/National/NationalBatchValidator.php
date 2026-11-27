<?php

namespace App\Services\DataSources\ApiFootball\National;

/**
 * Step 149 - pure validation of /fixtures?ids= batch items BEFORE anything is written. No DB, no I/O.
 *
 * An item is either rejected entirely (cannot be trusted: unknown / duplicate / unfinished fixture, team ids that disagree with the
 * fixture list) or accepted with a stats_ok flag. Statistics are written only when stats_ok: both teams present, ids matching the
 * fixture, every key counter null / integer / digit string AND at least one real (non-null) value in the payload. A container that
 * holds no value is NOT availability (Step 154): it is reported as stats_empty and never written, otherwise the importer would store an
 * all-NULL row stamped "complete". Statistics classes (stats_state): complete (all four key counters present for both teams), partial
 * (some real values, written as they are: missing ones stay NULL, never zero), empty (containers without values), absent (no container),
 * invalid (team mismatch / bad value). NULL is "missing", never zero.
 */
class NationalBatchValidator
{
    private const FINISHED = ['FT', 'AET', 'PEN'];

    /** Counters the prediction families read; any other type is stored by the importer as-is. */
    private const KEY_TYPES = ['Corner Kicks', 'Shots on Goal', 'Fouls', 'Yellow Cards'];

    /**
     * @param  array<string,mixed>  $fixturesBody  body of /fixtures?league=&season=
     * @param  array<int,array>     $batchBodies   bodies of /fixtures?ids= (each with a `response` list)
     * @return array{accepted: array<int,array>, stats_ok: array<int,bool>, stats_state: array<int,string>, stats_summary: array<string,int>, issues: array<string,int>, samples: array<string,list<int>>, finished_without_detail: int}
     */
    public static function validate(array $fixturesBody, array $batchBodies): array
    {
        $list = [];
        foreach ($fixturesBody['response'] ?? [] as $f) {
            $list[(int) ($f['fixture']['id'] ?? 0)] = $f;
        }

        $accepted = [];
        $statsOk  = [];
        $states   = [];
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
                $states[$id]   = self::statisticsState($item['statistics'] ?? [], $home, $away, $id, $note);
                $statsOk[$id]  = in_array($states[$id], ['complete', 'partial'], true);
            }
        }

        $finished = 0;
        foreach ($list as $id => $f) {
            if (in_array($f['fixture']['status']['short'] ?? '', self::FINISHED, true) && !isset($accepted[$id])) {
                $finished++;
            }
        }

        $summary = ['complete' => 0, 'partial' => 0, 'empty' => 0, 'absent' => 0, 'invalid' => 0];
        foreach ($states as $st) {
            $summary[$st]++;
        }

        return ['accepted' => $accepted, 'stats_ok' => $statsOk, 'stats_state' => $states, 'stats_summary' => $summary, 'issues' => $issues, 'samples' => $samples, 'finished_without_detail' => $finished];
    }

    /** @return 'complete'|'partial'|'empty'|'absent'|'invalid' */
    private static function statisticsState(array $statistics, int $home, int $away, int $id, callable $note): string
    {
        if ($statistics === []) {
            $note('stats_absent', $id);

            return 'absent';
        }

        $teams = array_map(static fn ($e) => (int) ($e['team']['id'] ?? 0), $statistics);
        sort($teams);
        $expect = [$home, $away];
        sort($expect);
        if (count($statistics) !== 2 || $teams !== $expect) {
            $note('stats_incomplete_teams', $id);

            return 'invalid';
        }

        $anyValue = false;
        $keyPresent = [];   // "<team>|<type>" => true when a real value exists
        foreach ($statistics as $entry) {
            $team = (int) ($entry['team']['id'] ?? 0);
            foreach ($entry['statistics'] ?? [] as $s) {
                $type = $s['type'] ?? '';
                $v = $s['value'] ?? null;
                if (in_array($type, self::KEY_TYPES, true) && $v !== null && !is_int($v) && !(is_string($v) && ctype_digit($v))) {
                    $note('stats_invalid_value', $id);

                    return 'invalid';
                }
                if ($v !== null && $v !== '') {
                    $anyValue = true;
                    $keyPresent[$team . '|' . $type] = true;
                }
            }
        }

        if (!$anyValue) {
            $note('stats_empty', $id);

            return 'empty';
        }
        foreach ([$home, $away] as $team) {
            foreach (self::KEY_TYPES as $type) {
                if (!isset($keyPresent[$team . '|' . $type])) {
                    $note('stats_partial', $id);

                    return 'partial';
                }
            }
        }

        return 'complete';
    }
}
