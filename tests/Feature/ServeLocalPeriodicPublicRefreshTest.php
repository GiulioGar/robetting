<?php

namespace Tests\Feature;

use App\Console\Commands\ServeLocal;
use App\Services\Prediction\PublicPredictionRefreshService;
use Carbon\CarbonImmutable;
use Illuminate\Console\OutputStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use ReflectionProperty;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;

/**
 * Step 145 — periodic (12h) PUBLIC_LATEST refresh check while robetting:serve stays up.
 * Same command/30-day horizon as startup; never retried on every tick; errors never break the loop.
 */
class ServeLocalPeriodicPublicRefreshTest extends TestCase
{
    use RefreshDatabase;

    private const T0 = 1_800_000_000;
    private const COUNTS = ['eligible' => 0, 'created' => 0, 'updated' => 0, 'skipped_today' => 0, 'unavailable' => 0, 'errors' => 0];

    private function command(?int $lastAttempt = self::T0): ServeLocal
    {
        $cmd = new ServeLocal();
        $cmd->setLaravel($this->app);
        $cmd->setApplication(Artisan::all()['robetting:serve']->getApplication());
        $cmd->setOutput(new OutputStyle(new ArrayInput([]), new NullOutput()));
        // callSilently() reads the parent command's input (context()); give it a real, empty one.
        (new ReflectionProperty(\Illuminate\Console\Command::class, 'input'))->setValue($cmd, new ArrayInput([], $cmd->getDefinition()));
        (new ReflectionProperty(ServeLocal::class, 'lastPublicRefreshAt'))->setValue($cmd, $lastAttempt);

        return $cmd;
    }

    private function expectRefreshCalls(int $times): void
    {
        $this->mock(PublicPredictionRefreshService::class, function ($mock) use ($times) {
            $mock->shouldReceive('refresh')
                ->times($times)
                ->withArgs(fn ($now, $days) => $now instanceof CarbonImmutable && $days === 30)
                ->andReturn(self::COUNTS);
        });
    }

    public function test_not_rerun_before_the_12h_cadence_expires(): void
    {
        $this->expectRefreshCalls(0);
        $cmd = $this->command();

        $this->assertFalse($cmd->runPeriodicPublicPredictionsRefresh(self::T0 + 300));
        $this->assertFalse($cmd->runPeriodicPublicPredictionsRefresh(self::T0 + ServeLocal::PUBLIC_REFRESH_INTERVAL_SECONDS - 1));
    }

    public function test_runs_once_when_due_then_waits_another_full_interval(): void
    {
        $this->expectRefreshCalls(1);
        $cmd = $this->command();
        $due = self::T0 + ServeLocal::PUBLIC_REFRESH_INTERVAL_SECONDS;

        $this->assertTrue($cmd->runPeriodicPublicPredictionsRefresh($due));
        $this->assertFalse($cmd->runPeriodicPublicPredictionsRefresh($due + 300));
        $this->assertFalse($cmd->runPeriodicPublicPredictionsRefresh($due + ServeLocal::PUBLIC_REFRESH_INTERVAL_SECONDS - 1));
    }

    public function test_refresh_error_does_not_throw_and_is_not_retried_on_the_next_tick(): void
    {
        $this->mock(PublicPredictionRefreshService::class, function ($mock) {
            $mock->shouldReceive('refresh')->once()->andThrow(new \RuntimeException('boom'));
        });
        $cmd = $this->command();
        $due = self::T0 + ServeLocal::PUBLIC_REFRESH_INTERVAL_SECONDS;

        $this->assertTrue($cmd->runPeriodicPublicPredictionsRefresh($due));      // invoked, error swallowed
        $this->assertFalse($cmd->runPeriodicPublicPredictionsRefresh($due + 300)); // no retry storm
    }

    public function test_official_and_public_cadences_are_independent(): void
    {
        $this->expectRefreshCalls(1);
        $cmd = $this->command();
        // Official capture timestamp far in the past would be due, but this method only concerns the public refresh.
        (new ReflectionProperty(ServeLocal::class, 'lastOfficialCaptureAt'))->setValue($cmd, 0);

        $this->assertFalse($cmd->runPeriodicPublicPredictionsRefresh(self::T0 + 60));
        $this->assertTrue($cmd->runPeriodicPublicPredictionsRefresh(self::T0 + ServeLocal::PUBLIC_REFRESH_INTERVAL_SECONDS));
    }
}
