-- Step 118: read-only evidence export for yellows_v1_experiment.py (mysql -B robetting < this > m118.tsv). Writes nothing.
SELECT m.id, m.kickoff_at, m.competition_id, m.season_id, s.year_start, m.home_team_id, m.away_team_id,
 ms.home_fouls, ms.away_fouls, ms.home_yellow_cards, ms.away_yellow_cards,
 (ms.raw_stats IS NOT NULL) raw_present,
 (JSON_CONTAINS_PATH(ms.raw_stats,'one','$.home."Yellow Cards"') AND JSON_TYPE(JSON_EXTRACT(ms.raw_stats,'$.home."Yellow Cards"'))='NULL') raw_home_null,
 (JSON_CONTAINS_PATH(ms.raw_stats,'one','$.away."Yellow Cards"') AND JSON_TYPE(JSON_EXTRACT(ms.raw_stats,'$.away."Yellow Cards"'))='NULL') raw_away_null,
 (m.events_fetched_at IS NOT NULL) events_fetched, COALESCE(ev.n,0) n_events, COALESCE(ev.yp,0) yel_player_ev, COALESCE(ev.ys,0) yel_staff_ev,
 COALESCE(pl.n,0) pl_rows, pl.y pl_yellow
FROM matches m JOIN seasons s ON s.id=m.season_id
LEFT JOIN match_statistics ms ON ms.match_id=m.id
LEFT JOIN (SELECT match_id, COUNT(*) n, SUM(event_type='yellow_card' AND player_external_id IS NOT NULL AND player_external_id<>'') yp, SUM(event_type='yellow_card' AND (player_external_id IS NULL OR player_external_id='')) ys FROM match_events GROUP BY match_id) ev ON ev.match_id=m.id
LEFT JOIN (SELECT match_id, COUNT(*) n, SUM(cards_yellow) y FROM match_player_statistics GROUP BY match_id) pl ON pl.match_id=m.id
WHERE m.status='finished' AND m.home_score_ft IS NOT NULL AND m.away_score_ft IS NOT NULL AND s.year_start<=2026
;
