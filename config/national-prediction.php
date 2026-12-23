<?php

/**
 * 1X2 model of the national leagues outside the five core ones (NationalResultsModel): results only, one independent fit per league.
 * TRIAL: used only by `robetting:national-1x2-preview` (read-only). Nothing is persisted and no public page reads this file.
 */
return [
    'model_key' => 'national_results_poisson_v1',

    // Leagues on trial (competition slug). Over/Under and G/G are NOT supported: no out-of-sample gain over the league average.
    'competitions' => ['turkey-super-lig'],

    // Shrinkage of attack/defence towards the league average. Tuned ONLY on the five core leagues (744 walk-forward matches of 2026/27,
    // flat optimum 3-5, time decay did not help), never on the leagues above. Do not re-tune on them.
    'ridge' => 4.0,

    // Training window: the season of the match plus this many previous seasons.
    'previous_seasons' => 1,

    // No estimate with fewer training matches than this in the league.
    'min_training_matches' => 100,

    // A team with fewer training matches than this is flagged as limited history (e.g. promoted teams).
    'limited_history_matches' => 20,
];
