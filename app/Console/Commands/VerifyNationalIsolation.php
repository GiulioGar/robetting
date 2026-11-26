<?php

namespace App\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

/**
 * Step 153 - proves that importing national leagues does not move the five models. Reuses tools/scripts/prediction_baseline_snapshot.php.
 *
 *  1. copies the CURRENT database into a throw-away database (robetting_iso_<random>); the main database is only read (mysqldump);
 *  2. freezes the clock, computes the baseline (GOAL, CORNER, SoT, FALLI, GIALLI + the 276 GOAL features) WITH the national data;
 *  3. on the COPY ONLY, removes the matches of the given leagues and every row that depends on them;
 *  4. recomputes the baseline on the same matches at the same frozen instant and compares the two;
 *  5. drops the copy and the temporary files (always, also on error).
 *
 * Exit code 0 only when the comparison ran on a non-empty sample and found no difference. Nothing is written to the main database,
 * no saved prediction is touched, no API call is made. Leagues must be listed in api-football.national_import.league_ids.
 */
class VerifyNationalIsolation extends Command
{
    protected $signature = 'robetting:verify-national-isolation
                            {--leagues= : comma-separated API league ids of the national leagues to remove on the copy (e.g. 88,179,103)}
                            {--scale=1 : sample size multiplier of prediction_baseline_snapshot.php (1 = ~25 matches)}
                            {--mysql-bin= : directory of mysql / mysqldump (default: XAMPP on Windows, PATH elsewhere)}
                            {--keep : keep the temporary database and files (debugging)}';

    protected $description = 'Compare the five models with and without the national-league import on an isolated copy of the database';

    private const TEMP_PREFIX = 'robetting_iso_';

    private string $mainDb = '';
    private string $tempDb = '';
    private string $connection = '';
    /** @var list<string> */
    private array $tempFiles = [];

    public function handle(): int
    {
        $t0 = microtime(true);
        $this->connection = (string) config('database.default');
        $this->mainDb = (string) config("database.connections.{$this->connection}.database");
        $leagues = array_values(array_filter(array_map('intval', explode(',', (string) $this->option('leagues')))));

        if (config("database.connections.{$this->connection}.driver") !== 'mysql') {
            return $this->refuse('only the mysql driver is supported');
        }
        $allowed = array_map('intval', (array) config('api-football.national_import.league_ids', []));
        if ($leagues === [] || array_diff($leagues, $allowed) !== []) {
            return $this->refuse('--leagues is required and every id must be in api-football.national_import.league_ids');
        }

        $this->tempDb = self::TEMP_PREFIX . bin2hex(random_bytes(4));
        try {
            self::assertSafeTemporaryName($this->tempDb, $this->mainDb);
            $this->createCopy();

            Carbon::setTestNow(Carbon::now());            // one frozen instant for both runs
            $scale = max(1, (int) $this->option('scale'));
            $this->useDatabase($this->tempDb);
            $with = $this->baseline($leagues, $scale, 'with');
            $removed = $this->removeNational($leagues);
            $without = $this->baseline($leagues, $scale, 'without');

            $r = self::compare($with, $without);
        } catch (\Throwable $e) {
            $this->cleanup();
            $this->error('ERROR: ' . $e->getMessage());

            return self::FAILURE;
        }
        $this->cleanup();

        $this->line(sprintf('comparisons=%d differences=%d removed_matches=%d duration=%ds', $r['comparisons'], count($r['different']), $removed, round(microtime(true) - $t0)));
        foreach (array_slice($r['different'], 0, 8) as $d) {
            $this->line("  DIFF {$d}");
        }

        return ($r['comparisons'] > 0 && $r['different'] === []) ? self::SUCCESS : self::FAILURE;
    }

    /** The temporary name must be ours and never the main database. */
    public static function assertSafeTemporaryName(string $temp, string $main): void
    {
        if ($temp === $main || !preg_match('/^' . self::TEMP_PREFIX . '[a-f0-9]{8}$/', $temp)) {
            throw new \RuntimeException("unsafe temporary database name '{$temp}'");
        }
    }

    /**
     * @param  array<int|string,array<string,mixed>>  $a  matches of the baseline file WITH the national data
     * @param  array<int|string,array<string,mixed>>  $b  matches of the baseline file WITHOUT it
     * @return array{comparisons:int, different:list<string>}
     */
    public static function compare(array $a, array $b): array
    {
        $diff = [];
        $n = 0;
        foreach ($a as $id => $row) {
            foreach (['goal', 'corner', 'sot', 'fouls', 'yellows', 'features'] as $fam) {
                $n++;
                if (($row[$fam]['sha1'] ?? null) !== ($b[$id][$fam]['sha1'] ?? 'missing')) {
                    $diff[] = "{$id}/{$fam}";
                }
            }
        }
        // a match present in only one run is also a difference
        foreach (array_diff_key($b, $a) as $id => $_) {
            $diff[] = "{$id}/only_without";
        }

        return ['comparisons' => $n, 'different' => $diff];
    }

    private function createCopy(): void
    {
        $bin = $this->binDir();
        $cfg = (array) config("database.connections.{$this->connection}");
        $env = ['MYSQL_PWD' => (string) ($cfg['password'] ?? '')];
        $host = ['-h', (string) ($cfg['host'] ?? '127.0.0.1'), '-P', (string) ($cfg['port'] ?? 3306), '-u', (string) ($cfg['username'] ?? 'root')];
        $file = storage_path('app/imports/uefa_census/' . $this->tempDb . '.sql');
        $this->tempFiles[] = $file;
        @mkdir(dirname($file), 0775, true);

        DB::connection($this->connection)->statement("CREATE DATABASE `{$this->tempDb}` CHARACTER SET utf8mb4");
        $q = fn (string $s) => '"' . $s . '"';
        $dump = Process::timeout(1800)->env($env)->run($q($bin . 'mysqldump') . ' ' . implode(' ', $host) . ' --single-transaction --default-character-set=utf8mb4 --result-file=' . $q($file) . ' ' . $q($this->mainDb));
        if (!$dump->successful()) {
            throw new \RuntimeException('mysqldump failed: ' . trim(substr($dump->errorOutput(), 0, 200)));
        }
        $load = Process::timeout(1800)->env($env)->run($q($bin . 'mysql') . ' ' . implode(' ', $host) . ' --default-character-set=utf8mb4 ' . $q($this->tempDb) . ' < ' . $q($file));
        if (!$load->successful()) {
            throw new \RuntimeException('restore into the temporary database failed: ' . trim(substr($load->errorOutput(), 0, 200)));
        }
        @unlink($file);
    }

    private function binDir(): string
    {
        $dir = (string) ($this->option('mysql-bin') ?: '');
        if ($dir === '' && PHP_OS_FAMILY === 'Windows' && is_file('C:\\xampp\\mysql\\bin\\mysqldump.exe')) {
            $dir = 'C:\\xampp\\mysql\\bin';
        }

        return $dir === '' ? '' : rtrim($dir, '/\\') . DIRECTORY_SEPARATOR;
    }

    /** Points the default connection at $db (the temporary copy, or back to the main database). */
    private function useDatabase(string $db): void
    {
        config(["database.connections.{$this->connection}.database" => $db]);
        DB::purge($this->connection);
        DB::reconnect($this->connection);
    }

    /** @return array<int|string,array<string,mixed>> */
    private function baseline(array $leagues, int $scale, string $label): array
    {
        $this->assertOnCopy();
        $rel = 'storage/app/imports/uefa_census/' . $this->tempDb . "_{$label}.json";
        $this->tempFiles[] = base_path($rel);
        app(\App\Services\Analytics\PlayerStatsRequestCache::class)->flush();
        putenv('BASELINE_OUT=' . $rel);
        putenv('BASELINE_SCALE=' . $scale);
        putenv('BASELINE_LEAGUES=' . implode(',', $leagues));

        ob_start();
        try {
            (function (): void {
                include base_path('tools/scripts/prediction_baseline_snapshot.php');
            })();
        } finally {
            ob_end_clean();
        }

        return json_decode((string) file_get_contents(base_path($rel)), true)['matches'] ?? [];
    }

    private function removeNational(array $leagues): int
    {
        $this->assertOnCopy();
        $db = DB::connection($this->connection);
        $dsId = $db->table('data_sources')->where('slug', 'api-football')->value('id');
        $competitionIds = $db->table('competition_external_ids')->where('data_source_id', $dsId)->whereIn('external_id', array_map('strval', $leagues))->pluck('competition_id')->all();
        if ($competitionIds === []) {
            throw new \RuntimeException('none of the given leagues exists in the database');
        }
        $matchCount = $db->table('matches')->whereIn('competition_id', $competitionIds)->count();
        if ($matchCount === 0) {
            throw new \RuntimeException('the given leagues have no imported matches: nothing to exclude');
        }

        $tables = $db->table('information_schema.columns')->where('table_schema', $this->tempDb)->where('column_name', 'match_id')->where('table_name', '!=', 'matches')->pluck('table_name')->all();
        $db->statement('SET FOREIGN_KEY_CHECKS=0');
        $db->statement('CREATE TEMPORARY TABLE _iso_matches AS SELECT id FROM matches WHERE competition_id IN (' . implode(',', array_map('intval', $competitionIds)) . ')');
        foreach ($tables as $t) {
            $db->statement("DELETE FROM `{$t}` WHERE match_id IN (SELECT id FROM _iso_matches)");
        }
        $db->statement('DELETE FROM matches WHERE id IN (SELECT id FROM _iso_matches)');
        $db->statement('DROP TEMPORARY TABLE _iso_matches');
        $db->statement('SET FOREIGN_KEY_CHECKS=1');

        return $matchCount;
    }

    /** Every write of this command happens on the copy: refuse to continue if the default connection is not the temporary database. */
    private function assertOnCopy(): void
    {
        $current = (string) DB::connection($this->connection)->getDatabaseName();
        self::assertSafeTemporaryName($this->tempDb, $this->mainDb);
        if ($current !== $this->tempDb || $current === $this->mainDb) {
            throw new \RuntimeException("connection is on '{$current}', not on the temporary copy - aborting");
        }
    }

    private function cleanup(): void
    {
        Carbon::setTestNow();
        try {
            $this->useDatabase($this->mainDb);
            if (!$this->option('keep') && $this->tempDb !== '') {
                self::assertSafeTemporaryName($this->tempDb, $this->mainDb);
                DB::connection($this->connection)->statement("DROP DATABASE IF EXISTS `{$this->tempDb}`");
            }
        } catch (\Throwable $e) {
            $this->warn('cleanup problem: ' . $e->getMessage() . " (drop {$this->tempDb} manually)");
        }
        if (!$this->option('keep')) {
            foreach ($this->tempFiles as $f) {
                @unlink($f);
            }
        }
    }

    private function refuse(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
