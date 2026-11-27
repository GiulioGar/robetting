<?php

namespace App\Console\Commands;

use App\Models\DataSource;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Step 154 - removes the statistics rows that the national import wrote while the API held NO statistics ("empty containers": every metric
 * NULL, raw_stats {home:[],away:[]}, yet stamped fetched_at / stats_schema_version = complete). Deleting the row restores the state the
 * corrected importer produces for such fixtures: no statistics row.
 *
 * Safety: DRY-RUN by default (read-only); only rows of the national-import leagues; only rows with EVERY data column NULL and a raw_stats
 * without any real value (empty, or structured with only nulls; a zero IS a value) - a row with any real value is never touched. Idempotent: a second run finds nothing. Nothing is written without --execute.
 */
class RepairNationalEmptyStatistics extends Command
{
    protected $signature = 'robetting:repair-national-empty-statistics
                            {--league=* : API league ids (default: all national_import.league_ids)}
                            {--execute : actually delete the rows found (default is a read-only report)}';

    protected $description = 'Find (and with --execute delete) all-NULL statistics rows falsely stamped complete by the national import';

    private const NON_DATA = ['id', 'match_id', 'data_source_id', 'raw_stats', 'fetched_at', 'stats_schema_version', 'created_at', 'updated_at'];

    public function handle(): int
    {
        $allowed = array_map('strval', (array) config('api-football.national_import.league_ids', []));
        $leagues = array_map('strval', (array) $this->option('league')) ?: $allowed;
        if (array_diff($leagues, $allowed) !== []) {
            $this->error('every --league must be in api-football.national_import.league_ids');

            return self::FAILURE;
        }

        $ds = DataSource::where('slug', 'api-football')->value('id');
        $dataColumns = array_values(array_diff(Schema::getColumnListing('match_statistics'), self::NON_DATA));
        $rows = $this->emptyRowsQuery($ds, $leagues, $dataColumns)
            ->select('ce.external_id as league', 's.year_start as season', 'ms.id as stat_id', 'ms.raw_stats')
            ->get()
            ->filter(fn ($r) => !self::rawHasRealValue($r->raw_stats))
            ->values();

        $perLeague = [];
        foreach ($rows as $r) {
            $k = "{$r->league}/{$r->season}";
            $perLeague[$k] = ($perLeague[$k] ?? 0) + 1;
        }
        ksort($perLeague);

        $this->line(($this->option('execute') ? 'EXECUTE' : 'DRY-RUN (read-only)') . ' empty_rows=' . $rows->count() . ' ' . json_encode($perLeague));

        if ($this->option('execute') && $rows->isNotEmpty()) {
            $deleted = 0;
            foreach ($rows->pluck('stat_id')->chunk(500) as $chunk) {
                $deleted += DB::table('match_statistics')->whereIn('id', $chunk->all())->delete();
            }
            $this->info("deleted={$deleted}");
        }

        return self::SUCCESS;
    }

    /**
     * True when raw_stats holds at least one real value anywhere. A structured payload whose every statistic is null (or empty) has none
     * (Step 155: {"home":{"Fouls":null,...},"away":{...}}). Zero (0, "0", 0.0) IS a real value: such a row is never selected.
     */
    public static function rawHasRealValue(mixed $raw): bool
    {
        return self::anyRealValue(is_string($raw) ? json_decode($raw, true) : $raw);
    }

    private static function anyRealValue(mixed $data): bool
    {
        if ($data === null || $data === '' || $data === []) {
            return false;
        }
        if (!is_array($data)) {
            return true;
        }
        foreach ($data as $v) {
            if (self::anyRealValue($v)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $leagues @param list<string> $dataColumns */
    private function emptyRowsQuery($dataSourceId, array $leagues, array $dataColumns)
    {
        $q = DB::table('match_statistics as ms')
            ->join('matches as m', 'm.id', '=', 'ms.match_id')
            ->join('seasons as s', 's.id', '=', 'm.season_id')
            ->join('competition_external_ids as ce', function ($j) use ($dataSourceId) {
                $j->on('ce.competition_id', '=', 'm.competition_id')->where('ce.data_source_id', $dataSourceId);
            })
            ->where('ms.data_source_id', $dataSourceId)
            ->whereIn('ce.external_id', $leagues);
        foreach ($dataColumns as $c) {
            $q->whereNull("ms.{$c}");
        }

        return $q;
    }
}
