<?php

namespace App\Console\Commands;

use App\Models\Competition;
use App\Models\FootballMatch;
use App\Services\Prediction\NationalPredictionService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Check of the results-only 1X2 model on the leagues of config/national-prediction.php. READ-ONLY: prints, never writes.
 * --backtest replays the latest season: each match is estimated only with matches of earlier UTC days, against the league averages to date.
 */
class PreviewNational1x2 extends Command
{
    protected $signature = 'robetting:national-1x2-preview
        {--competition=turkey-super-lig : Competition slug (must be listed in config/national-prediction.php)}
        {--limit=9 : Upcoming matches to print}
        {--backtest : Evaluate the finished matches of the latest season instead of listing the upcoming ones}';

    protected $description = '1X2 estimates or backtest of a national league (read-only)';

    public function handle(NationalPredictionService $service): int
    {
        $slug = (string) $this->option('competition');
        $competition = in_array($slug, (array) config('national-prediction.competitions'), true) ? Competition::where('slug', $slug)->first() : null;
        if ($competition === null) {
            $this->error("Competition not on trial or not found: {$slug}");

            return self::FAILURE;
        }

        $finished = $service->finishedMatches($competition->id);

        return $this->option('backtest') ? $this->backtest($service, $finished) : $this->upcoming($service, $competition->id, $finished);
    }

    private function upcoming(NationalPredictionService $service, int $competitionId, Collection $finished): int
    {
        $now = CarbonImmutable::now();
        $next = FootballMatch::with(['season:id,year_start', 'homeTeam:id,name', 'awayTeam:id,name'])->where('competition_id', $competitionId)
            ->where('status', 'scheduled')->where('kickoff_at', '>', $now)->orderBy('kickoff_at')->orderBy('id')->limit(max(1, (int) $this->option('limit')))->get();
        if ($next->isEmpty()) {
            $this->info('No upcoming matches.');

            return self::SUCCESS;
        }

        $models = [];
        $rows = [];
        foreach ($next as $m) {
            $year = (int) $m->season->year_start;
            $model = $models[$year] ??= $service->fit($service->trainingMatches($finished, $year, $now));
            if ($model === null) {
                $this->error('Not enough training matches.');

                return self::FAILURE;
            }
            $p = $model->predict((int) $m->home_team_id, (int) $m->away_team_id);
            $rows[] = [$m->kickoff_at->copy()->setTimezone('Europe/Rome')->format('d/m/Y H:i'), $m->homeTeam->name . ' - ' . $m->awayTeam->name,
                $this->pct($p['p1']), $this->pct($p['px']), $this->pct($p['p2']), NationalPredictionService::isLimited($p) ? 'limited history' : ''];
        }
        $this->table(['Kickoff', 'Match', '1', 'X', '2', 'Note'], $rows);
        $this->line('Read-only: nothing stored by this command.');

        return self::SUCCESS;
    }

    private function backtest(NationalPredictionService $service, Collection $finished): int
    {
        $year = (int) $finished->max(fn ($m) => (int) $m->season->year_start);
        $loss = $baseLoss = $hits = $n = 0;
        foreach ($finished->filter(fn ($m) => (int) $m->season->year_start === $year)->groupBy(fn ($m) => $m->kickoff_at->format('Y-m-d')) as $day => $dayMatches) {
            $training = $service->trainingMatches($finished, $year, CarbonImmutable::parse($day, 'UTC'));
            $model = $service->fit($training);
            if ($model === null) {
                continue;
            }
            $base = $training->countBy(fn ($m) => $this->outcome($m));
            foreach ($dayMatches as $m) {
                $p = $model->predict((int) $m->home_team_id, (int) $m->away_team_id);
                $probs = ['1' => $p['p1'], 'X' => $p['px'], '2' => $p['p2']];
                $actual = $this->outcome($m);
                $loss -= log($probs[$actual]);
                $baseLoss -= log(max(1, $base->get($actual, 0)) / $training->count());
                $hits += (string) array_search(max($probs), $probs, true) === $actual ? 1 : 0;
                $n++;
            }
        }
        if ($n === 0) {
            $this->error('No match can be evaluated.');

            return self::FAILURE;
        }
        $this->line(sprintf('Season %d: %d matches | log loss model %.4f, league averages %.4f | most likely outcome right %.1f%%', $year, $n, $loss / $n, $baseLoss / $n, 100 * $hits / $n));

        return self::SUCCESS;
    }

    private function outcome(FootballMatch $m): string
    {
        return match ($m->home_score_ft <=> $m->away_score_ft) {
            1 => '1',
            0 => 'X',
            -1 => '2',
        };
    }

    private function pct(float $p): string
    {
        return number_format($p * 100, 1) . '%';
    }
}
