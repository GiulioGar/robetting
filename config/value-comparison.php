<?php

/**
 * Home "Quota media + VALUE" comparison (experimental, display only).
 *
 * VALUE is a THEORETICAL mathematical flag: the ROBETTING probability p of an outcome times the arithmetic mean of the valid bookmaker odds
 * is above 1 (EV = p * mean_odd - 1 > min_ev). It is NOT a certification of the model's predictive reliability and NOT evidence that the
 * mean odd is actually obtainable. Reads only stored snapshots (odds_snapshots, goal_odds_snapshots, odds_quote_verifications): no API call.
 */
return [
    // Feature flag: on by default only in the local environment, off elsewhere unless VALUE_COMPARISON_ENABLED=true.
    'enabled' => filter_var(env('VALUE_COMPARISON_ENABLED', env('APP_ENV', 'production') === 'local'), FILTER_VALIDATE_BOOL),

    // Minimum number of valid bookmakers for the SAME market (and line): fewer -> no comparison at all (no quote, no VALUE).
    'min_bookmakers' => (int) env('VALUE_COMPARISON_MIN_BOOKMAKERS', 5),

    // Minimum theoretical EV for the VALUE flag (strictly greater than). 0.0 = any positive EV.
    'min_ev' => (float) env('VALUE_COMPARISON_MIN_EV', 0.0),
];
