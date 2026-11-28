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

## 7. Superfici pubbliche e cicli automatici (Step 152)

**Aggiornato dalla sezione 12:** home e refresh calendario/risultati sono ora governati da due flag; le esclusioni qui sotto restano valide per previsioni, modelli, statistiche e quote.

Le 39 leghe sono dati descrittivi. Esclusioni esplicite (config `national_import.league_ids`, helper `MatchDataScope::nationalImportSlugs()`):
home e navigazione dei giorni (`MatchController::index`), `ApiFootballResultRefreshService` (candidati del loop di serve), `ApiFootballFixtureSyncService::syncAllCompetitions`
(refresh calendario di serve/admin), `PublicMatchPredictionService::predict` (nessun pronostico pubblico). Già fuori: statistiche pending/live, eventi, formazioni, quote,
refresh delle previsioni pubbliche e cattura ufficiale (filtri per scope/slug). La NB I resta com'era.
Le pagine /matches/{id}, /teams/{id}, /competitions/{slug} restano raggiungibili da URL diretto (uso descrittivo).

## 8. Primo blocco: comandi PowerShell

Da una finestra PowerShell separata, dalla radice del progetto. Blocco 1 = Eredivisie (88), Scozia (179), Norvegia (103), Grecia (197), Cechia (345), stagioni 2025 e 2026.

```powershell
cd C:\xampp\htdocs\robetting
$L = 88,179,103,197,345
# 1) preventivo: nessuna chiamata (atteso: 119 chiamate = 20 onboarding + 99 batch)
py -3 tools/scripts/national_batch_acquire.py plan --leagues $L --seasons 2025 2026
# 2) backup (una volta per blocco) e, la prima volta, prova di ripristino in un DB temporaneo
$bk = "storage\app\imports\uefa_census\backups\pre_block1.sql"
& "C:\xampp\mysql\bin\mysqldump.exe" -u root --single-transaction --routines --default-character-set=utf8mb4 --result-file=$bk robetting
# 3) acquisizione: tetto 300/giorno, riserva quota 2000, riprendibile (rilanciare lo stesso comando)
py -3 tools/scripts/national_batch_acquire.py acquire --leagues $L --seasons 2025 2026 --execute --max-calls 300 --reserve 2000
# 4) dry-run di import per ogni lega-stagione (transazione annullata, nessuna scrittura)
foreach ($l in $L) { foreach ($s in 2025,2026) { php artisan robetting:import-national-leagues --league=$l --season=$s --steps=structure,stats,events,lineups,players } }
# 5) import reale (doppia chiave)
$env:API_FOOTBALL_NATIONAL_IMPORT_ALLOW_EXECUTE = 'true'
foreach ($l in $L) { foreach ($s in 2025,2026) { php artisan robetting:import-national-leagues --league=$l --season=$s --steps=structure,stats,events,lineups,players --execute } }
Remove-Item Env:API_FOOTBALL_NATIONAL_IMPORT_ALLOW_EXECUTE
# 6) conteggi di controllo
& "C:\xampp\mysql\bin\mysql.exe" -u root robetting -e "select c.slug, s.year_start, count(*) matches, sum(m.status='finished') finished, sum(ms.match_id is not null) with_stats from matches m join competitions c on c.id=m.competition_id join seasons s on s.id=m.season_id left join match_statistics ms on ms.match_id=m.id where c.slug in ('netherlands-eredivisie','scotland-premiership','norway-eliteserien','greece-super-league-1','czech-republic-czech-liga') group by c.slug, s.year_start order by 1,2"
# 7) consumo API reale: righe del log
(Get-Content storage\app\imports\uefa_census\calls.jsonl | Measure-Object -Line).Lines
```

Nota: `php` deve essere il PHP 8.4 (`C:\xampp\php84\php.exe`); su questa macchina `php` nel PATH è il 7.4: usare il percorso completo o un alias.
Resume: dopo un arresto (tetto, quota, errore) rilanciare il punto 3; il checkpoint (`replay\checkpoint.json`) salta ciò che è già acquisito.
Seconda esecuzione dell'import = nessuna riga aggiunta (idempotente). Per la regressione sui modelli vedi la sezione Isolamento.

### Criteri di arresto

- `acquire` stampa `ABORTED`: leggere il motivo (tetto 300, quota < 2000, HTTP 401/403/429, rete). Non aumentare il tetto per forzare.
- Nel dry-run, `validation:` con `issues` diverse da vuoto (team_mismatch, unknown_fixture, stats_invalid_value) o `finished_without_detail` > 0 senza spiegazione: non eseguire quella lega.
- Dry-run con `fixtures.skipped` > 0 o `teams.created` anomalo: controllare prima il report in `import_reports\`.
- Qualsiasi differenza nella baseline (`prediction_baseline_snapshot.php compare`) dopo il blocco: fermarsi, non estendere.
- Un errore "Allowed memory size" va segnalato (lega-stagione eccezionalmente grande): il comando alza già il limite a 1 GB.

## 9. Regressione automatica dopo ogni blocco (Step 153)

```powershell
C:\xampp\php84\php.exe artisan robetting:verify-national-isolation --leagues=88,179,103,197,345 --scale=1
```
Copia isolata del DB (`robetting_iso_<id>`), baseline (GOAL, CORNER, SoT, FALLI, GIALLI + feature GOAL) con e senza i dati nazionali sulla copia, a orologio congelato.
Stampa solo `comparisons=… differences=… removed_matches=… duration=…`; exit code 0 solo se il campione non è vuoto e non ci sono differenze o errori.
Il DB principale è solo letto (mysqldump); la copia e i file temporanei vengono sempre eliminati (`--keep` per debug). Durata: circa 7 minuti con il DB attuale
(dump e ripristino dominano): lanciarlo in una finestra separata. `--leagues` accetta solo id in `national_import.league_ids`.

## 10. Statistiche vuote (Step 154)

Il validatore distingue `complete` / `partial` / `empty` (contenitori squadra senza alcun valore) / `absent` (nessun contenitore). `empty` e `absent` non scrivono righe
(niente riga tutta NULL marcata completa); `partial` scrive solo i valori reali (i mancanti restano NULL). Il report mostra `stats_ok (complete, partial) stats_empty stats_absent`.
Il checkpoint Python registra le fixture acquisite anche se vuote: nessuna richiesta API ripetuta. Righe gia scritte col vecchio difetto:
`php artisan robetting:repair-national-empty-statistics` (dry-run in sola lettura; `--execute` cancella solo righe con ogni metrica NULL e raw_stats vuoto; idempotente). Fare prima un backup.

## 11. Dati nazionali nei modelli (Step 158)

Dal Step 158 le 39 leghe nazionali **entrano** nelle finestre storiche dei modelli (ultime 5/10 di CORNER/SoT/FALLI/GIALLI, calendario e RECENT_ALL del GOAL, feature da formazioni/assenze) come qualsiasi altra competizione.
Sono ancora escluse: Team History, Elo, Candidate47 (scope UNKNOWN, definizione del training), home, loop di serve, pronostici pubblici. `robetting:verify-national-isolation`
(sezione 9) non e piu un controllo valido (si aspetta 0 differenze): non eseguirlo come regressione. Una finestra e fatta di partite **giocate**, non di partite con statistiche:
una squadra con molte partite nazionali senza statistiche (es. Sabah FA) puo avere poche osservazioni valide (n5/n10 bassi); gli avvisi di storico limitato restano.

## 12. Pubblicazione in home e refresh calendario/risultati (flag)

Due flag indipendenti in `config/api-football.php` > `national_import` (env, default `true`; entrambi `false` = comportamento Step 152):

| Flag (env) | Effetto |
|---|---|
| `public_visibility` (`API_FOOTBALL_NATIONAL_PUBLIC_VISIBILITY`) | home + navigazione giorni elencano le leghe nel blocco "Altre competizioni" (`FootballMatch::scopeVisibleOnHome`, `MatchDataScope::nationalImportHiddenFromHomeSlugs()`) |
| `refresh_calendar_results` (`API_FOOTBALL_NATIONAL_REFRESH_CALENDAR_RESULTS`) | `serve` aggiorna calendario (`fixtures?league&season`, solo se l'ultimo sync ha >36h) e risultati (`fixtures?ids`, lotti da 20) (`scopeInResultRefresh`, `nationalImportExcludedFromRefreshSlugs()`) |

`league_ids` e `nationalImportSlugs()` NON cambiano: restano "nessun pronostico, fuori da Team History/Elo/Candidate47 e dalle finestre CORNER/SoT/FALLI/GIALLI/GOAL-input" (`scopeNotNationalImport`, non toccato). Statistiche, eventi, formazioni, quote, infortuni: invariati (nessun refresh).

**Candidati del refresh risultati (anche per le pubbliche):** mai `finished/awarded/walkover` ne `cancelled`; tick ordinario solo con kickoff nelle ultime 48 h (`RECENT_WINDOW_HOURS`); catch-up all'avvio: `scheduled/live` ferme senza risultato di qualsiasi eta, gli stati `postponed/abandoned/suspended/interrupted/tbd/unknown` solo se recenti (<48 h). Una partita rinviata/cancellata con nuova data rientra da sola: il refresh calendario non salta le non definitive e la riporta a `scheduled` con il nuovo kickoff.

**Costo stimato:** ~146 chiamate/giorno medie (max ~254) contro ~78 delle sole pubbliche; calendario +39 chiamate per refresh (~ogni 36 h, solo all'avvio di serve). Quota 7.500/giorno. Le 39 leghe hanno tutte `season_external_id` 2026 (verificato); una lega senza SEI per la stagione e saltata senza chiamata.

**Rischio futuro (copertura statistica):** le nuove partite nazionali ricevono il risultato ma NESSUNA statistica (il refresh statistico resta escluso). Dato che Step 158 le include nelle finestre storiche (n5/n10), man mano che le partite nuove si accumulano i campioni validi per squadra calano (righe senza statistiche non contano). Mitigazione: import controllato periodico (`national_batch_acquire --refresh-fixtures` + `robetting:import-national-leagues`), poi `robetting:verify-national-isolation`; monitorare con gli script di copertura (sezione 10).

**Riavvio di `robetting:serve` (manuale):** il processo in esecuzione ha ancora il codice precedente. Dopo il deploy: 1) controllare `.env` (flag assenti = `true`); 2) fermare il processo `artisan robetting:serve` esistente (PowerShell: `Get-CimInstance Win32_Process | ? CommandLine -match 'robetting:serve'` poi `Stop-Process -Id <pid>`); 3) `php artisan config:clear`; 4) riavviare `php artisan robetting:serve` (un'unica istanza). All'avvio il catch-up recupera i risultati mancanti; il calendario si aggiorna solo se l'ultimo sync ha >36 h. Non lasciare due istanze attive.
