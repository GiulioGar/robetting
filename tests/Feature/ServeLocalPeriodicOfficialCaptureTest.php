<?php

namespace Tests\Feature;

use App\Console\Commands\ServeLocal;
use App\Services\Prediction\OfficialPredictionCaptureService;
use Illuminate\Console\OutputStyle;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Mockery;
use ReflectionProperty;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;

/**
 * Step 134 — periodic (12h) official predictions capture while robetting:serve stays up.
 * Same command/72h window as startup; never retried on every tick; stale snapshot skips without breaking the loop.
 */
class ServeLocalPeriodicOfficialCaptureTest extends TestCase
{
    use RefreshDatabase;

    private const T0 = 1_800_000_000;

    private function command(bool $snapshotCurrent = true, ?int $lastAttempt = self::T0): ServeLocal
    {
        $cmd = new class($snapshotCurrent) extends ServeLocal {
            public function __construct(private bool $current)
            {
                parent::__construct();
            }

            protected function ensureLatentSnapshotCurrent(): bool
            {
                return $this->current;
            }
        };
        $cmd->setLaravel($this->app);
        $cmd->setApplication(Artisan::all()['robetting:serve']->getApplication());
        $cmd->setOutput(new OutputStyle(new ArrayInput([]), new NullOutput()));

        // callSilently() reads the parent command's input (context()); give it a real, empty one.
        $input = new ArrayInput([], $cmd->getDefinition());
        (new ReflectionProperty(\Illuminate\Console\Command::class, 'input'))->setValue($cmd, $input);

        $prop = new ReflectionProperty(ServeLocal::class, 'lastOfficialCaptureAt');
        $prop->setValue($cmd, $lastAttempt);

        return $cmd;
    }

    private function expectCaptureCalls(int $times): void
    {
        $this->mock(OfficialPredictionCaptureService::class, function ($mock) use ($times) {
            $mock->shouldReceive('findEligibleMatches')
                ->times($times)
                ->with(Mockery::any(), 72)
                ->andReturn(new EloquentCollection());
        });
    }

    public function test_not_rerun_before_the_12h_cadence_expires(): void
    {
        $this->expectCaptureCalls(0);
        $cmd = $this->command();

        $this->assertFalse($cmd->runPeriodicOfficialCapture(self::T0 + 1));
        $this->assertFalse($cmd->runPeriodicOfficialCapture(self::T0 + ServeLocal::OFFICIAL_CAPTURE_INTERVAL_SECONDS - 1));
    }

    public function test_runs_once_when_due_then_waits_another_full_interval(): void
    {
        $this->expectCaptureCalls(1);
        $cmd = $this->command();
        $due = self::T0 + ServeLocal::OFFICIAL_CAPTURE_INTERVAL_SECONDS;

        $this->assertTrue($cmd->runPeriodicOfficialCapture($due));
        $this->assertFalse($cmd->runPeriodicOfficialCapture($due + 300));
        $this->assertFalse($cmd->runPeriodicOfficialCapture($due + ServeLocal::OFFICIAL_CAPTURE_INTERVAL_SECONDS - 1));
    }

    public function test_stale_snapshot_skips_capture_without_error_and_does_not_retry_every_tick(): void
    {
        $this->expectCaptureCalls(0);
        $cmd = $this->command(snapshotCurrent: false);
        $due = self::T0 + ServeLocal::OFFICIAL_CAPTURE_INTERVAL_SECONDS;

        $this->assertFalse($cmd->runPeriodicOfficialCapture($due));
        $this->assertFalse($cmd->runPeriodicOfficialCapture($due + 300));
    }

    public function test_capture_failure_does_not_throw_and_is_not_retried_immediately(): void
    {
        $this->mock(OfficialPredictionCaptureService::class, function ($mock) {
            $mock->shouldReceive('findEligibleMatches')->once()->andThrow(new \RuntimeException('boom'));
        });
        $cmd = $this->command();
        $due = self::T0 + ServeLocal::OFFICIAL_CAPTURE_INTERVAL_SECONDS;

        $this->assertTrue($cmd->runPeriodicOfficialCapture($due));
        $this->assertFalse($cmd->runPeriodicOfficialCapture($due + 60));
    }
}
