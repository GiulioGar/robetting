<?php

namespace Tests\Feature;

use App\Console\Commands\ServeLocal;
use App\Services\DataSources\ApiFootball\ApiFootballGoalOddsSyncService;
use App\Services\DataSources\ApiFootball\ApiFootballOddsSyncService;
use Illuminate\Console\OutputStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use ReflectionProperty;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * Every robetting:serve loop tick runs the 1X2 and the GOAL odds sync (each service keeps its own ~3h throttle), so the
 * GOAL verifications no longer age from the startup fetch. A GOAL failure never breaks the tick, and the GOAL evaluation
 * register stays startup-only (not run by the loop). All API services are mocked.
 */
class ServeLocalPeriodicGoalOddsTest extends TestCase
{
    use RefreshDatabase;

    private BufferedOutput $out;

    private function command(): ServeLocal
    {
        $cmd = new ServeLocal();
        $cmd->setLaravel($this->app);
        $cmd->setApplication(Artisan::all()['robetting:serve']->getApplication());
        $this->out = new BufferedOutput();
        $cmd->setOutput(new OutputStyle(new ArrayInput([]), $this->out));
        (new ReflectionProperty(\Illuminate\Console\Command::class, 'input'))->setValue($cmd, new ArrayInput([], $cmd->getDefinition()));

        return $cmd;
    }

    private function summary(array $extra = []): array
    {
        return $extra + ['enabled' => true, 'competitions' => 0, 'api_calls' => 0, 'created' => 0, 'duplicates' => 0, 'skipped' => 0, 'discarded' => 0, 'warnings' => 0, 'errors' => 0, 'skipped_throttle' => 0];
    }

    private function mockOneXTwo(int $times): void
    {
        $this->mock(ApiFootballOddsSyncService::class, function ($m) use ($times) {
            $m->shouldReceive('syncPending')->times($times)->andReturn($this->summary());
        });
    }

    public function test_each_tick_runs_the_1x2_and_the_goal_odds_sync_once(): void
    {
        $this->mockOneXTwo(2);
        $this->mock(ApiFootballGoalOddsSyncService::class, function ($m) {
            $m->shouldReceive('syncPending')->twice()->andReturn(
                $this->summary(['competitions' => 2, 'api_calls' => 5, 'created' => 7]),
                $this->summary(['skipped_throttle' => 8]),
            );
        });

        $cmd = $this->command();
        $cmd->runPeriodicOddsSync();
        $cmd->runPeriodicOddsSync();

        $log = $this->out->fetch();
        $this->assertStringContainsString('[goal-odds] competitions=2  api_calls=5  created=7', $log);
        $this->assertSame(1, substr_count($log, '[goal-odds]'), 'a fully throttled tick makes no call and prints nothing');
        $this->assertStringNotContainsString('[goal-eval]', $log, 'the evaluation register stays startup-only');
    }

    public function test_a_goal_failure_is_reported_and_never_breaks_the_tick(): void
    {
        $this->mockOneXTwo(2);
        $this->mock(ApiFootballGoalOddsSyncService::class, function ($m) {
            $m->shouldReceive('syncPending')->once()->andReturn($this->summary(['competitions' => 1, 'api_calls' => 1, 'errors' => 1]));
            $m->shouldReceive('syncPending')->once()->andThrow(new \RuntimeException('provider down'));
        });

        $cmd = $this->command();
        $cmd->runPeriodicOddsSync();
        $cmd->runPeriodicOddsSync();

        $log = $this->out->fetch();
        $this->assertStringContainsString('[goal-odds] 1 competition(s) FAILED', $log);
        $this->assertStringContainsString('[goal-odds] sync failed: provider down', $log);
    }

    public function test_the_loop_calls_the_periodic_odds_tick_and_not_the_1x2_alone(): void
    {
        $src = file_get_contents(app_path('Console/Commands/ServeLocal.php'));
        $loop = substr($src, strpos($src, 'while (true) {'));
        $loop = substr($loop, 0, strpos($loop, 'return self::SUCCESS;'));

        $this->assertStringContainsString('$this->runPeriodicOddsSync();', $loop);
        $this->assertStringNotContainsString('$this->runOddsSync();', $loop);
        $this->assertStringNotContainsString('runGoalEvaluationsRecord', $loop);
    }
}
