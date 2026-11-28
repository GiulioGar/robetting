<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Fase 6A.4 - the odds_quote_verifications migration is additive and reversible (runs only on the TEST database). */
class OddsQuoteVerificationMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const FILE = 'database/migrations/2026_11_28_000001_create_odds_quote_verifications_table.php';

    public function test_the_table_has_the_proposed_schema_and_a_unique_key_per_match_bookmaker_market_line(): void
    {
        $this->assertTrue(Schema::hasTable('odds_quote_verifications'));
        foreach (['id', 'match_id', 'bookmaker_id', 'market', 'line', 'snapshot_ref', 'provider_updated_at', 'kickoff_at', 'last_verified_at', 'created_at', 'updated_at'] as $c) {
            $this->assertTrue(Schema::hasColumn('odds_quote_verifications', $c), $c);
        }
        $this->assertSame(11, count(Schema::getColumnListing('odds_quote_verifications')), 'no extra columns');

        $unique = collect(DB::select("SHOW INDEX FROM odds_quote_verifications WHERE Non_unique = 0 AND Key_name <> 'PRIMARY'"))->pluck('Column_name')->all();
        $this->assertSame(['match_id', 'bookmaker_id', 'market', 'line'], $unique);
    }

    public function test_the_migration_is_reversible_and_touches_no_existing_table(): void
    {
        // Safety net: migrate/rollback below must only ever run against the dedicated test schema, never the operational one.
        $schema = DB::connection()->getDatabaseName();
        $this->assertSame('robetting_test', $schema, 'migration test must run on the test database only');
        $tables = fn () => collect(Schema::getTableListing($schema, false))->sort()->values()->all();   // this schema only

        $tablesBefore = collect($tables())->reject(fn ($t) => $t === 'odds_quote_verifications')->values()->all();
        $snapshotColumns = [Schema::getColumnListing('odds_snapshots'), Schema::getColumnListing('goal_odds_snapshots')];

        $migration = require base_path(self::FILE);
        $migration->down();
        $this->assertFalse(Schema::hasTable('odds_quote_verifications'));
        $this->assertSame($tablesBefore, $tables(), 'down() removes only its own table');

        $migration->up();
        $this->assertTrue(Schema::hasTable('odds_quote_verifications'));
        $this->assertSame($snapshotColumns, [Schema::getColumnListing('odds_snapshots'), Schema::getColumnListing('goal_odds_snapshots')], 'the snapshot tables are untouched');
    }

    public function test_a_second_row_for_the_same_key_is_rejected_by_the_database(): void
    {
        $country = \App\Models\Country::create(['name' => 'Italy', 'football_code' => 'IT']);
        $c = \App\Models\Competition::create(['country_id' => $country->id, 'name' => 'Serie A', 'slug' => 'serie-a', 'format' => 'league', 'is_active' => true]);
        $s = \App\Models\Season::create(['competition_id' => $c->id, 'year_start' => 2026, 'name' => '2026', 'year_end' => 2027]);
        $t1 = \App\Models\Team::create(['name' => 'A', 'country_id' => $country->id]);
        $t2 = \App\Models\Team::create(['name' => 'B', 'country_id' => $country->id]);
        $m = \App\Models\FootballMatch::create(['competition_id' => $c->id, 'season_id' => $s->id, 'home_team_id' => $t1->id, 'away_team_id' => $t2->id, 'kickoff_at' => now()->addDay(), 'status' => 'scheduled']);
        $row = ['match_id' => $m->id, 'bookmaker_id' => 8, 'market' => '1x2', 'line' => 0, 'snapshot_ref' => '1', 'kickoff_at' => now()->addDay(), 'last_verified_at' => now(), 'created_at' => now(), 'updated_at' => now()];

        DB::table('odds_quote_verifications')->insert($row);
        $this->expectException(QueryException::class);
        DB::table('odds_quote_verifications')->insert($row);
    }
}
