# Confronto quote medie e indicatore VALUE (home) — audit e implementazione

Data audit: 2026-11-29. Implementazione sperimentale: 2026-11-30 (non committata fino ad approvazione).

## Cosa è VALUE
Un flag **matematico teorico**: per un esito con probabilità ROBETTING `p` (non arrotondata) e quota media bookmaker `m` (media aritmetica delle quote valide),
`EV = p·m − 1`; VALUE se `EV > min_ev` (config, default 0, confronto stretto). **Non** certifica l'affidabilità predittiva del modello e **non** prova che `m`
sia una quota ottenibile. `1/m` (probabilità implicita della quota media) **non** è il consenso depurato dal margine (che resta in `MarketConsensusService`).

## Audit (2026-11-29) — componenti riutilizzabili
`MarketConsensusService` (1X2, mediana de-vigged), `GoalMarketComparator` (consenso a due vie, EV su quota migliore), `ModelMarketDiagnostics`, `FairOdds`,
`HomeOddsObservatory` (lettura verificata in blocco), `odds_quote_verifications`, `goal_market_evaluations` + `GoalEvaluationOutcomeService` (backtest GOAL),
`MatchController::publicPredictions()/goalOverUnder()` (previsioni della home in una query).

## Copertura reale (29/11)
- Quote 1X2: 31.805 snapshot, 364 partite (5 leghe + 3 UEFA), 10 bookmaker. GOAL: 127.182 righe, 309 partite, 6-9 bookmaker per linea.
- Prossimi 7 giorni: 330 partite programmate, 60 con previsione `public_latest`, 54 con ≥3 bookmaker freschi (tutte nelle 5 leghe; UEFA senza quote fino a ~8-10/12).
- Corner, tiri in porta, falli, gialli: nessuna quota nel DB.
- Verifiche: storia dal 28/11; GOAL riverificate solo allo startup di `serve` (le O/U invecchiano oltre 6 h).

## Evidenze di backtest esistenti (campioni piccoli, selezioni dipendenti: l'unità indipendente è la partita)
| Verifica | Campione | Esito |
|---|---|---|
| GOAL, Brier modello vs consenso | 84 partite | 0,1820 vs 0,1737 (modello peggiore in ogni mercato) |
| GOAL, ROI con EV>0 (quota migliore) | 696 sel. | −30,6% (EV≤0: +7,0%) |
| 1X2, Brier / log loss modello vs consenso | 130 partite | 0,5590 vs 0,5433 / 0,949 vs 0,927 |
| 1X2, ROI con EV>0 | 185 sel. (quota migliore) / 119 (quota media) | −12,7% / −39,8% |
| 1X2, scarto >3 pp vs consenso | 81 sel. | ≈ −30% |
| 1X2, scarto ≤ 0 | 201 sel. (quota media) | +3,9% |

**Conseguenza**: con i dati attuali il flag EV>0 sulla quota media seleziona in media esiti che rendono meno degli altri (vedi anche il pareggio sovrastimato dal modello:
0,233 previsto vs 0,200 reale). VALUE va letto come confronto teorico, non come segnale validato. Validazioni necessarie prima di attribuirgli valore operativo:
test di informazione incrementale vs consenso (H-C3), ROI su quote ottenibili con IC bootstrap per partita (≥300 partite indipendenti, stabilità tra metà campione),
closing line value, registro prospettico 1X2 (oggi inesistente).

## Implementazione
- `config/value-comparison.php`: `enabled` (env `VALUE_COMPARISON_ENABLED`, default attivo solo con `APP_ENV=local`), `min_bookmakers` (5), `min_ev` (0.0).
- `app/Services/Odds/HomeValueComparison.php`: due letture aggregate (1X2 + Over/Under della soglia selezionata, con join su `odds_quote_verifications`), nessuna query per partita.
  Validità quote = stesse regole dell'Osservatorio (`HomeOddsObservatory::assessVerified`, ora `public`): solo l'ultima osservazione di ogni bookmaker, mai recuperata una più vecchia.
  Aritmetica con bcmath sulle quote decimali (EV esattamente 0 resta 0).
- Ammissione: partita `scheduled` e non iniziata, competizione in scope CORE (UEFA/sperimentali/fuori campione esclusi), previsione `candidate47_structural_log`, ≥5 bookmaker validi per stesso mercato/linea. Over/Under solo con mercato GOAL selezionato.
- UI: `home-quote-line.blade.php` (Quota media + slot VALUE riservato), CSS in `matches/index.blade.php`, `public/js/robetting-value-tip.js` (tooltip toccabile), icona `public/images/branding/value-mascot.svg` (icona vettoriale, #176344).
- Test: `tests/Feature/HomeValueComparisonTest.php`; `phpunit.xml` fissa `VALUE_COMPARISON_ENABLED=false`.
- Misurato il 30/11 sulle 330 partite dei prossimi 7 giorni: 54 con confronto 1X2 e 54 con Over/Under 2.5; VALUE su 53/162 selezioni 1X2 e 30/108 Over/Under 2.5; 2 query aggiuntive, ~180 ms (330 partite).
