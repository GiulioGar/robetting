<?php

namespace App\Console\Commands;

use App\Models\Competition;
use App\Models\FootballMatch;
use App\Services\Prediction\NationalResultsModel;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Trial of the results-only 1X2 model on the leagues of config/national-prediction.php. READ-ONLY: prints, never writes.
 * --backtest replays the latest season: each match is estimated only with matches of earlier UTC days, against the league averages to date.
 */
class PreviewNational1x2 extends Command
{
    protected $signature = 'robetting:national-1x2-preview
        {--competition=turkey-super-lig : Competition slug (must be listed in config/national-prediction.php)}
        {--limit=9 : Upcoming matches to print}
        {--backtest : Evaluate the finished matches of the latest season instead of listing the upcoming ones}';

    protected $description = 'Trial 1X2 estimates of a national league (read-only, nothing is stored or published)';

    public function handle(): int
    {
        $slug = (string) $this->option('competition');
        $competition = in_array($slug, (array) config('national-prediction.competitions'), true) ? Competition::where('slug', $slug)->first() : null;
        if ($competition === null) {
            $this->error("Competition not on trial or not found: {$slug}");

            return self::FAILURE;
        }

        $matches = FootballMatch::query()->with(['season:id,year_start', 'homeTeam:id,name', 'awayTeam:id,name'])
            ->where('competition_id', $competition->id)->whereNotNull('kickoff_at')->orderBy('kickoff_at')->orderBy('id')->get();
        $finished = $matches->filter(fn ($m) => $m->status === 'finished' && $m->home_score_ft !== null && $m->away_score_ft !== null)->values();

        return $this->option('backtest') ? $this->backtest($finished) : $this->upcoming($matches, $finished);
    }

    private function upcoming(Collection $matches, Collection $finished): int
    {
        $now = CarbonImmutable::now();
        $next = $matches->filter(fn ($m) => $m->status === 'scheduled' && $m->kickoff_at->gt($now))->take(max(1, (int) $this->option('limit')));
        if ($next->isEmpty()) {
            $this->info('No upcoming matches.');

            return self::SUCCESS;
        }

        $models = [];
        $rows = [];
        foreach ($next as $m) {
            $year = (int) $m->season->year_start;
            $model = $models[$year] ??= $this->fit($this->training($finished, $year, $now));
            if ($model === null) {
                $this->error('Not enough training matches.');

                return self::FAILURE;
            }
            $p = $model->predict((int) $m->home_team_id, (int) $m->away_team_id);
            $limited = min($p['home_matches'], $p['away_matches']) < (int) config('national-prediction.limited_history_matches');
            $rows[] = [$m->kickoff_at->copy()->setTimezone('Europe/Rome')->format('d/m/Y H:i'), $m->homeTeam->name . ' - ' . $m->awayTeam->name,
                $this->pct($p['p1']), $this->pct($p['px']), $this->pct($p['p2']), $limited ? 'limited history' : ''];
        }
        $this->table(['Kickoff', 'Match', '1', 'X', '2', 'Note'], $rows);
        $this->line('Read-only trial: nothing stored, nothing published.');

        return self::SUCCESS;
    }

    private function backtest(Collection $finished): int
    {
        $year = (int) $finished->max(fn ($m) => (int) $m->season->year_start);
        $loss = $baseLoss = $hits = $n = 0;
        foreach ($finished->filter(fn ($m) => (int) $m->season->year_start === $year)->groupBy(fn ($m) => $m->kickoff_at->format('Y-m-d')) as $day => $dayMatches) {
            $training = $this->training($finished, $year, CarbonImmutable::parse($day, 'UTC'));
            $model = $this->fit($training);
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

    /** Finished matches strictly before the cutoff, in the season of the predicted match and the configured previous ones. */
    private function training(Collection $finished, int $year, CarbonImmutable $before): Collection
    {
        $from = $year - (int) config('national-prediction.previous_seasons');

        return $finished->filter(fn ($m) => $m->kickoff_at->lt($before) && $m->season->year_start >= $from && $m->season->year_start <= $year);
    }

    private function fit(Collection $training): ?NationalResultsModel
    {
        return $training->count() < max(1, (int) config('national-prediction.min_training_matches')) ? null : NationalResultsModel::fit(
            $training->map(fn ($m) => ['home' => (int) $m->home_team_id, 'away' => (int) $m->away_team_id, 'home_goals' => (int) $m->home_score_ft, 'away_goals' => (int) $m->away_score_ft]),
            (float) config('national-prediction.ridge'),
        );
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
