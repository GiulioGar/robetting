<?php

namespace App\Services\DataSources\ApiFootball\National;

use App\Services\DataSources\ApiFootball\ApiFootballClient;
use App\Services\DataSources\ApiFootball\ApiFootballException;
use App\Services\DataSources\ApiFootball\ApiFootballResponse;

/**
 * Step 149 - offline drop-in for ApiFootballClient: serves the responses acquired by tools/scripts/national_batch_acquire.py
 * (league / teams / fixtures bodies + /fixtures?ids= batch items) so the EXISTING importers (league, teams, fixtures, statistics,
 * events, lineups, player statistics) run unchanged, with zero HTTP requests. Anything not available throws ApiFootballException,
 * which those services already treat as a recoverable per-fixture failure.
 *
 * A batch item of /fixtures?ids= carries `statistics`, `events`, `lineups`, `players` in the same shape as the single endpoints
 * (verified for `statistics` in Step 148), so each single endpoint is answered from the matching key of the item.
 */
class ReplayApiFootballClient extends ApiFootballClient
{
    private const ITEM_KEY = [
        'fixtures/statistics' => 'statistics',
        'fixtures/events'     => 'events',
        'fixtures/lineups'    => 'lineups',
        'fixtures/players'    => 'players',
    ];

    public int $served = 0;

    /**
     * @param  array<string,mixed>  $leagues         body of GET /leagues?id=&season=
     * @param  array<string,mixed>  $teams           body of GET /teams?league=&season=
     * @param  array<string,mixed>  $fixtures        body of GET /fixtures?league=&season=
     * @param  array<int,array>     $itemsByFixture  fixture id => batch item (already validated)
     */
    public function __construct(
        private readonly array $leagues,
        private readonly array $teams,
        private readonly array $fixtures,
        private readonly array $itemsByFixture,
    ) {}

    public function get(string $endpoint, array $params = []): ApiFootballResponse
    {
        $endpoint = trim($endpoint, '/');
        $this->served++;

        if ($endpoint === 'leagues') {
            return $this->wrap($this->leagues['response'] ?? []);
        }
        if ($endpoint === 'teams') {
            return $this->wrap($this->teams['response'] ?? []);
        }
        if ($endpoint === 'fixtures') {
            return $this->wrap($this->fixtures['response'] ?? []);
        }
        if (isset(self::ITEM_KEY[$endpoint])) {
            $id = (int) ($params['fixture'] ?? 0);
            if (!isset($this->itemsByFixture[$id])) {
                throw new ApiFootballException("replay: no acquired data for fixture {$id}");
            }

            $rows = $this->itemsByFixture[$id][self::ITEM_KEY[$endpoint]] ?? [];

            return $this->wrap($endpoint === 'fixtures/events' ? self::normalizeSubstitutions($rows) : $rows);
        }

        throw new ApiFootballException("replay: endpoint '{$endpoint}' is not available offline");
    }

    /**
     * Step 151 - the substitution counter in `detail` ("Substitution N") is only correct on the single /fixtures/events endpoint
     * (N = the team's own substitution number). Inside a /fixtures?ids= batch it keeps counting across the fixtures of the request
     * (seen up to "Substitution 34"), which would corrupt stored details and the idempotency key (the key contains the detail) and
     * make a later single-endpoint sync duplicate every substitution. Rebuild the per-team counter in event order, which reproduces
     * the single endpoint exactly (verified on real fixtures, see national_batch_acquire.py verify).
     *
     * @param  array<int,array<string,mixed>>  $events
     * @return array<int,array<string,mixed>>
     */
    public static function normalizeSubstitutions(array $events): array
    {
        $count = [];
        foreach ($events as $i => $e) {
            if (($e['type'] ?? '') !== 'subst') {
                continue;
            }
            $team = (int) ($e['team']['id'] ?? 0);
            $count[$team] = ($count[$team] ?? 0) + 1;
            $events[$i]['detail'] = 'Substitution ' . $count[$team];
        }

        return $events;
    }

    /** @param array<int,mixed> $response */
    private function wrap(array $response): ApiFootballResponse
    {
        return new ApiFootballResponse($response, ['current' => 1, 'total' => 1], count($response), null, null, null, null);
    }
}
