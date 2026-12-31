<?php

namespace Tests\Feature;

use App\Console\Commands\ServeLocal;
use App\Services\DataSources\ApiFootball\ApiFootballMatchPlayerStatisticsSyncService;
use App\Services\DataSources\ApiFootball\MatchDataScope;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * robetting:serve keeps the player statistics of recent matches (core leagues and cups) up to date (they had silently stopped in September 2026
 * because only a manual command fetched them): at startup and then at most hourly, bounded in age and number, fail-safe.
 */
class ServeLocalPlayerStatsTest extends TestCase
{
    private BufferedOutput $out;

    private function command(): ServeLocal
    {
        $cmd = new ServeLocal();
        $cmd->setLaravel($this->app);
        $cmd->setApplication(Artisan::all()['robetting:serve']->getApplication());
        $cmd->setOutput(new OutputStyle(new ArrayInput([]), $this->out = new BufferedOutput()));

        return $cmd;
    }

    public function test_runs_bounded_and_at_most_once_an_hour(): void
    {
        $this->mock(ApiFootballMatchPlayerStatisticsSyncService::class, function ($m) {
            $m->shouldReceive('syncPending')->twice()->with(60, 30, 60, [MatchDataScope::CORE, MatchDataScope::TEAM_HISTORY])
                ->andReturn(['status' => 'ok', 'candidates' => 3, 'synced' => 3, 'failed' => 0, 'api_calls' => 3]);
        });
        $cmd = $this->command();

        $this->assertTrue($cmd->runPeriodicPlayerStats(1_000_000));
        $this->assertFalse($cmd->runPeriodicPlayerStats(1_000_300));
        $this->assertTrue($cmd->runPeriodicPlayerStats(1_003_600));

        $this->assertStringContainsString('[player-stats] candidates=3  synced=3  failed=0  api_calls=3', $this->out->fetch());
    }

    public function test_a_failure_is_reported_and_retried_only_an_hour_later(): void
    {
        $this->mock(ApiFootballMatchPlayerStatisticsSyncService::class, function ($m) {
            $m->shouldReceive('syncPending')->once()->andThrow(new \RuntimeException('provider down'));
        });
        $cmd = $this->command();

        $this->assertTrue($cmd->runPeriodicPlayerStats(1_000_000));
        $this->assertFalse($cmd->runPeriodicPlayerStats(1_000_300));

        $this->assertStringContainsString('[player-stats] sync failed: provider down', $this->out->fetch());
    }

    public function test_startup_and_loop_both_call_it(): void
    {
        $src = file_get_contents(app_path('Console/Commands/ServeLocal.php'));

        $this->assertSame(2, substr_count($src, '$this->runPeriodicPlayerStats();'));
        // at startup it must run before the official predictions capture, which reads the continuity features
        $this->assertLessThan(strpos($src, '$this->runOfficialPredictionsCapture();'), strpos($src, '$this->runPeriodicPlayerStats();' . "\n\n" . '        $this->info(\'[startup] Syncing pending injuries'));
    }
}
