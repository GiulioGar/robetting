<?php

namespace Tests\Feature;

use App\Console\Commands\VerifyNationalIsolation;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Step 153 - guards and comparison logic of robetting:verify-national-isolation (the dump/restore itself is exercised by the real run). */
class VerifyNationalIsolationCommandTest extends TestCase
{
    private function row(string $sha): array
    {
        return array_fill_keys(['goal', 'corner', 'sot', 'fouls', 'yellows', 'features'], ['sha1' => $sha]);
    }

    public function test_compare_counts_six_comparisons_per_match_and_lists_differences(): void
    {
        $a = ['1' => $this->row('x'), '2' => $this->row('y')];
        $b = ['1' => $this->row('x'), '2' => array_merge($this->row('y'), ['sot' => ['sha1' => 'changed']])];

        $r = VerifyNationalIsolation::compare($a, $b);

        $this->assertSame(12, $r['comparisons']);
        $this->assertSame(['2/sot'], $r['different']);
        $this->assertSame([], VerifyNationalIsolation::compare($a, $a)['different']);
    }

    public function test_a_match_missing_from_one_run_is_a_difference(): void
    {
        $r = VerifyNationalIsolation::compare(['1' => $this->row('x')], ['1' => $this->row('x'), '9' => $this->row('z')]);

        $this->assertSame(['9/only_without'], $r['different']);
    }

    public function test_temporary_database_name_can_never_be_the_main_database(): void
    {
        VerifyNationalIsolation::assertSafeTemporaryName('robetting_iso_0a1b2c3d', 'robetting');
        $this->addToAssertionCount(1);

        foreach ([['robetting', 'robetting'], ['robetting_iso_0a1b2c3d', 'robetting_iso_0a1b2c3d'], ['robetting_test', 'robetting'], ['robetting_iso_ZZ', 'robetting']] as [$temp, $main]) {
            try {
                VerifyNationalIsolation::assertSafeTemporaryName($temp, $main);
                $this->fail("'{$temp}' must be refused");
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_command_refuses_unknown_or_missing_leagues_without_creating_anything(): void
    {
        config(['api-football.national_import.league_ids' => [88]]);

        $this->artisan('robetting:verify-national-isolation')->assertExitCode(1);
        $this->artisan('robetting:verify-national-isolation', ['--leagues' => '135'])->assertExitCode(1);   // a core league is not removable
        $this->artisan('robetting:verify-national-isolation', ['--leagues' => '88,135'])->assertExitCode(1);

        $this->assertSame([], DB::select("SHOW DATABASES LIKE 'robetting\_iso\_%'"));
    }
}
