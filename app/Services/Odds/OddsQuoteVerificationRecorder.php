<?php

namespace App\Services\Odds;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Persistence of the last effective verification of stored quotes (odds_quote_verifications).
 *
 * One entry = "at $verified_at the provider returned, valid and complete, exactly the observation $snapshot_ref of this
 * (match, bookmaker, market, line), for a match with this kickoff". The caller only builds entries for quotes it has just parsed as
 * valid and complete and that passed the pre-match gate; absent / incomplete / invalid quotes and failed syncs never reach here.
 *
 * Writes are ONE aggregated upsert per call (the caller passes a whole page, inside the same transaction as the snapshots) and the
 * whole record moves together: snapshot_ref, provider_updated_at and kickoff_at follow last_verified_at, and only when the incoming
 * verification is STRICTLY newer than the stored one. An older or concurrent write that arrives late therefore changes nothing — it can
 * neither move the pointer back nor mix its timestamps with another observation's. (MariaDB/MySQL evaluate ON DUPLICATE KEY assignments
 * left to right, so last_verified_at is assigned last: every other column compares against the value it had before this statement.)
 */
class OddsQuoteVerificationRecorder
{
    private const CHUNK = 400;

    public function enabled(): bool
    {
        return (bool) config('odds-observatory.record_verifications', false);
    }

    /**
     * @param  list<array{match_id:int, bookmaker_id:int, market:string, line:?float, snapshot_ref:string, provider_updated_at:?CarbonInterface, kickoff_at:CarbonInterface, verified_at:CarbonInterface}>  $entries
     * @return int number of entries submitted (after collapsing repeated keys)
     */
    public function record(array $entries): int
    {
        $byKey = [];
        foreach ($entries as $e) {
            $line = number_format((float) ($e['line'] ?? 0.0), 1, '.', '');
            $key = $e['match_id'] . '|' . $e['bookmaker_id'] . '|' . $e['market'] . '|' . $line;
            // the same key twice in one batch (a bookmaker repeated in a response): the latest verification wins
            if (! isset($byKey[$key]) || $e['verified_at']->gt($byKey[$key]['verified_at'])) {
                $byKey[$key] = $e + ['_line' => $line];
            }
        }
        if ($byKey === []) {
            return 0;
        }

        $now = now()->utc()->format('Y-m-d H:i:s');
        foreach (array_chunk(array_values($byKey), self::CHUNK) as $chunk) {
            $rows = [];
            $bindings = [];
            foreach ($chunk as $e) {
                $rows[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
                array_push(
                    $bindings,
                    (int) $e['match_id'],
                    (int) $e['bookmaker_id'],
                    (string) $e['market'],
                    $e['_line'],
                    (string) $e['snapshot_ref'],
                    $e['provider_updated_at']?->copy()->utc()->format('Y-m-d H:i:s'),
                    $e['kickoff_at']->copy()->utc()->format('Y-m-d H:i:s'),
                    $e['verified_at']->copy()->utc()->format('Y-m-d H:i:s'),
                    $now,
                    $now,
                );
            }

            $newer = 'VALUES(last_verified_at) > last_verified_at';
            DB::statement(
                'INSERT INTO odds_quote_verifications (match_id, bookmaker_id, market, line, snapshot_ref, provider_updated_at, kickoff_at, last_verified_at, created_at, updated_at) VALUES '
                . implode(', ', $rows)
                . " ON DUPLICATE KEY UPDATE snapshot_ref = IF($newer, VALUES(snapshot_ref), snapshot_ref),"
                . " provider_updated_at = IF($newer, VALUES(provider_updated_at), provider_updated_at),"
                . " kickoff_at = IF($newer, VALUES(kickoff_at), kickoff_at),"
                . " updated_at = IF($newer, VALUES(updated_at), updated_at),"
                . " last_verified_at = IF($newer, VALUES(last_verified_at), last_verified_at)",
                $bindings,
            );
        }

        return count($byKey);
    }
}
