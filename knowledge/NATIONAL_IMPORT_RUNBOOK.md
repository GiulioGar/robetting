# Import dei campionati nazionali (Step 149-151) - runbook

Obiettivo: due stagioni (2025, 2026) dei 39 campionati nazionali delle squadre UEFA 2026/27, come dati **results-only** (scope UNKNOWN) con
statistiche tecniche, eventi, formazioni e giocatori dove l'API li copre. Nessun dato entra nei modelli: vedi "Isolamento".

Tutto si esegue **fuori da Claude Code**, in un terminale a parte, dalla radice del progetto. Nessuno step Python scrive nel DB; nessuno step
Laravel chiama l'API (rigioca file su disco con i servizi di import esistenti).

## File

| Cosa | Dove |
|---|---|
| Acquisizione API (Python) | `tools/scripts/national_batch_acquire.py` (usa `uefa_domestic_census.py` per client, cache, quota) |
| Censimento / manifest | `tools/scripts/uefa_domestic_census.py` -> `storage/app/imports/uefa_census/leagues_manifest.json` |
| Import (Laravel) | `php artisan robetting:import-national-leagues` |
| Replay, checkpoint, cache, log, report | `storage/app/imports/uefa_census/` (ignorata da git) |
| Baseline previsioni | `tools/scripts/prediction_baseline_snapshot.php` |

## 1. Preventivo (nessuna chiamata)

```
py -3 tools/scripts/national_batch_acquire.py plan --scope league_phase            # 34 leghe (108 squadre in league stage)
py -3 tools/scripts/national_batch_acquire.py plan --scope all --details all        # 39 leghe, anche eventi/formazioni dove manca la stat.
py -3 tools/scripts/national_batch_acquire.py plan --leagues 88 94 --seasons 2025    # singola selezione
```
Il risultato e in `replay/plan.json` (per lega-stagione: onboarding = leagues+teams, batch da 20).

## 2. Acquisizione (chiama l'API: SOLO con --execute)

```
py -3 tools/scripts/national_batch_acquire.py acquire --leagues 88 --seasons 2025 2026 --execute --max-calls 60 --reserve 2000
```
- `--max-calls` e il tetto delle richieste reali di QUESTA esecuzione (ogni tentativo conta). Tetto giornaliero consigliato: **300**.
- `--reserve 2000` ferma l'esecuzione se la quota giornaliera residua (header `x-ratelimit-requests-remaining`) scende sotto 2000: la quota (7.500/giorno)
  e condivisa con `robetting:serve`, che ne usa poche centinaia. Il contatore dell'API non e monotono (piu server): fidarsi del totale, non di una lettura.
- Limite al minuto: <= 120 richieste/minuto (intervallo minimo 0,5 s).
- Si ferma da solo su tetto, riserva quota, HTTP 401/403/429, errori di rete ripetuti.
- **Resume**: `replay/checkpoint.json` e scritto dopo ogni batch; rilanciare lo stesso comando riprende dai fixture mancanti. Ogni risposta e anche in `cache/`.
- Log esatto dei consumi: `calls.jsonl` (una riga per richiesta reale: `wc -l` = chiamate totali).
- `--details stats` (default): batch solo dove la copertura dichiara le statistiche; `--details all` aggiunge eventi/formazioni degli 11 campionati senza statistiche.

## 3. Verifica batch vs endpoint singoli (poche chiamate)

```
py -3 tools/scripts/national_batch_acquire.py verify --leagues 144 --seasons 2025 --singles 2 --execute --max-calls 6
```
Esito Step 151: formazioni e statistiche giocatore uguali; **gli eventi sono uguali tranne il contatore delle sostituzioni** ("Substitution N"), che nel batch
continua a crescere tra le partite della stessa richiesta. `ReplayApiFootballClient::normalizeSubstitutions` lo ricostruisce per squadra (identico al singolo).

## 4. Import in Laravel (una lega-stagione per volta)

```
php artisan robetting:import-national-leagues --league=88 --season=2025 --steps=structure,stats,events,lineups,players          # DRY-RUN: transazione annullata
$env:API_FOOTBALL_NATIONAL_IMPORT_ALLOW_EXECUTE='true'; php artisan robetting:import-national-leagues --league=88 --season=2025 --steps=structure,stats,events,lineups,players --execute
```
- Dry-run di default (esegue tutto e fa rollback; il report dice cosa scriverebbe). Per scrivere servono `--execute` **e** `API_FOOTBALL_NATIONAL_IMPORT_ALLOW_EXECUTE=true`.
- `--limit-matches=N` per piccoli lotti dei passi di dettaglio. Idempotente: rilanciare non aggiunge righe (stat/eventi/giocatori hanno i loro sentinelle).
- Prima di ogni blocco: `mysqldump` + verifica di ripristino (come negli Step 150/151). Report: `import_reports/`.
- Nota: le formazioni vengono riscritte a ogni run (stesse righe, nessun duplicato).

## 5. Leghe con calendario 2026/27 incompleto (15, flag `partial_fixture_list_2026` nel manifest)

Il calendario pubblicato e piu corto della stagione precedente (es. fase finale non ancora definita). Procedura: importare ora; poi, ogni 2-4 settimane:
```
py -3 tools/scripts/national_batch_acquire.py acquire --leagues <ids> --seasons 2026 --refresh-fixtures --execute --max-calls 40 --reserve 2000
php artisan robetting:import-national-leagues --league=<id> --season=2026 --steps=structure,stats,events,lineups,players --execute
```
`--refresh-fixtures` costa 1 chiamata per lega-stagione e scarica solo i batch dei fixture conclusi nuovi (il checkpoint conosce gia gli altri).

## 6. Isolamento dai modelli (non modificare senza decisione)

- Le 39 leghe sono in `results_only_competitions` (scope UNKNOWN): fuori da Team History, Elo, Candidate47.
- `FootballMatch::notNationalImport()` (config `national_import.league_ids`) le esclude dai punti che scandiscono "qualsiasi competizione": finestre last-N
  di CORNER/SoT/FALLI/GIALLI, calendario e finestra RECENT_ALL dell'aggregatore, feature da formazioni (`core_continuity_*`, `core_age_profile_*`) e
  impatto assenze (`forModel=true` dall'aggregatore). La pagina Match le vede (statistiche descrittive).
- NB I (Ungheria) e fuori da questa esclusione: gia visibile a quelle finestre prima dell'import, comportamento invariato.
- Verifica di regressione dopo ogni blocco: copia del DB, baseline con e senza i dati nazionali, confronto identico:
  `BASELINE_SCALE=2 BASELINE_OUT=... DB_DATABASE=<copia> php artisan tinker --execute="include 'tools/scripts/prediction_baseline_snapshot.php';"` poi
  `php tools/scripts/prediction_baseline_snapshot.php compare A.json B.json`.
