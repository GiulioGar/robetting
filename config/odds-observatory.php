<?php

/**
 * Home "Osservatorio Quote" (sidebar): reads ONLY the stored snapshots (odds_snapshots, goal_odds_snapshots). It never calls the API and
 * never changes how the snapshots are collected.
 */
return [
    // Feature flag: on by default only in the local environment, off elsewhere unless ODDS_OBSERVATORY_ENABLED=true.
    'enabled' => filter_var(env('ODDS_OBSERVATORY_ENABLED', env('APP_ENV', 'production') === 'local'), FILTER_VALIDATE_BOOL),

    // Bookmaker ids (API-Football) in order of preference: the FIRST one with a valid observation for a market wins, per market.
    // Bet365 is the primary source; the others are the configurable fallbacks. Names shown on the page are the ones stored in the snapshot.
    'bookmakers' => [8 /* Bet365 */, 4 /* Pinnacle */, 7 /* William Hill */, 3 /* Betfair */, 32 /* Betano */, 36 /* BetVictor */],

    // Verification of stored quotes (Fase 6A.4). The snapshots are append-only and de-duplicated, so `fetched_at` is the time of the last CHANGE;
    // odds_quote_verifications keeps the last time the provider actually returned the same valid quote.
    //  - record_verifications: WRITE side. The 1X2 / GOAL sync services record verifications. Off by default: enable it only AFTER the
    //    `odds_quote_verifications` migration has been applied (activation procedure), otherwise the sync would hit a missing table.
    //  - use_verification: READ side. The observatory measures freshness from the last verification of the displayed observation.
    'record_verifications' => filter_var(env('ODDS_RECORD_VERIFICATIONS', false), FILTER_VALIDATE_BOOL),
    'use_verification' => filter_var(env('ODDS_OBSERVATORY_USE_VERIFICATION', false), FILTER_VALIDATE_BOOL),

    // Oldest accepted observation: now - fetched_at (when Robetting received the quote). Older quotes are not shown as current.
    // With use_verification the same limit applies to the last verification of the displayed observation.
    'max_age_hours' => (float) env('ODDS_OBSERVATORY_MAX_AGE_HOURS', 6),

    // Oldest accepted provider-side update time (provider_updated_at, when the snapshot carries it). It lags fetched_at by ~3 h on average,
    // so it has its own, wider limit: a block the provider itself has not refreshed for longer than this is treated as stale.
    // It is NOT applied to an observation that is effectively verified (use_verification): a stable quote keeps its provider timestamp for
    // many hours (p90 of the gap between provider updates ≈ 23 h), while the verification already proves the provider still returns it.
    'provider_max_age_hours' => (float) env('ODDS_OBSERVATORY_PROVIDER_MAX_AGE_HOURS', 12),

    // Matches listed: every scheduled match kicking off within the next 24 hours (fixed window; no cap on the number of matches).
    // The box scrolls internally; "visible_events" only drives whether the "scroll for more" hint is shown (≈ rows that fit).
    'visible_events' => (int) env('ODDS_OBSERVATORY_VISIBLE_EVENTS', 6),

    // Over/Under total line of the box.
    'ou_line' => 2.5,

    // Plausibility of a complete market: sum of the implied probabilities (1/odd) must sit in this range, every odd must be > 1.
    'overround_min' => 0.98,
    'overround_max' => 1.35,
];
