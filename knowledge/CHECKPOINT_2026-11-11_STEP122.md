# Robetting — Checkpoint finale, 2026-11-11 (Step 122)

Sessione chiusa con la diagnosi prestazionale (Step 122, nessuna ottimizzazione, nessun commit di codice).
Questo documento **sostituisce come punto di ingresso** `CHECKPOINT_2026-11-09_STEP106.md`, che resta valido per gli Step ≤106. Convenzione: i fatti
verificati sono scritti come tali; le ipotesi sono marcate **[ipotesi]**; ciò che non è stato verificato è marcato **[non verificato]**.

---

## A. Stato generale

**Ambiente**
- Laravel con **PHP 8.4.24 ZTS**. Il `php` nel PATH è 7.4 e non può eseguire il progetto: usare sempre `C:\xampp\php84\php.exe`.
- MariaDB 10.4.28 (XAMPP), CLI `C:\xampp\mysql\bin\mysql.exe -u root robetting`, nessuna password. I test PHPUnit usano MySQL (`robetting_test`).
- Sessioni, cache e code su driver `database`. `APP_ENV=local`, `APP_DEBUG=true`.
- Python 3.12 (`py -3`) per gli esperimenti offline in `tools/scripts/`; artifact versionati in `tools/models/`, fixture golden in `tests/Fixtures/`.

**Esecuzione locale**
- Server: `php artisan serve` (`php -S 127.0.0.1:8000`, processo singolo) più il ciclo `robetting:serve`.
- `robetting:serve` all'avvio fa catch-up risultati, controllo calendario (refresh se l'ultimo `fixture_sync` ha più di 36 ore), sincronizzazione di lineups,
  statistiche, eventi, infortuni (finestra 72 h), quote pre-match 1X2 e GOAL, cattura di dati per learning e previsioni ufficiali; poi aggiorna i risultati ogni 300 s.
- **Non esiste scheduler né cron**: gli aggiornamenti avvengono solo se `robetting:serve` è in esecuzione (lo Step 76 è stato annullato).

**Pagina Match `/matches/{match}`** (`MatchController::show`)
- Modalità `pre_match`, `finished`, `other`. Solo in `pre_match` vengono calcolati i blocchi analitici e le sezioni dei modelli.
- Ordine: previsione e blocchi descrittivi, mercati GOAL e confronto con quote GOAL, poi **CORNER → TIRI IN PORTA → FALLI → CARTELLINI GIALLI**, poi "Quote bookmaker" (1X2 Odds V1).
- Le sezioni sperimentali sono calcolate **live** da artifact versionati: nulla viene salvato e non c'è value engine né confronto con quote bookmaker per questi mercati.

**Cinque famiglie statistiche**
- **Ufficiale:** GOAL (1X2 e mercati gol da Candidate47; le previsioni ufficiali sono registrate e valutate nel learning loop).
- **Sperimentali** (badge "Sperimentale", `status: experimental` nell'artifact): CORNER, TIRI IN PORTA, FALLI, CARTELLINI GIALLI.

---

## B. Modelli statistici

### GOAL (ufficiale)
- Candidate47: 47 feature, Poisson con **Bivariate Poisson λ3=0.15**, Elo e struttura (Structural LOG), finestra Team History Recent promossa (vedi checkpoint precedenti).
- Servizi e pipeline in `app/Services/Prediction/` (calcolatore dei mercati GOAL, comparatore con quote GOAL diagnostico, nessuna raccomandazione).
- Stato: invariato. Gli esperimenti GOAL dopo il freeze (Step 38-41, 103) sono tutti negativi (vedi C).

### CORNER (sperimentale)
- Artifact `tools/models/corner_nb_copula_v1.json` (21 feature, NB2 con L2 alpha 1.0, dispersione per lato, **copula gaussiana rho=-0.2327**, tabella 0..30 per lato, training 2024/25 e 2025/26: 3510 partite).
- Servizi: `app/Services/Prediction/Corner/` (`CornerMath`, `CornerFeatureBuilder`, `CornerModelService`). Golden `tests/Fixtures/corner_golden.json`.
- Mercati in pagina: Over/Under corner totali e per squadra, con quote eque.
- Validazione: 452 partite 2026/27 (Step 83-88): NB batte la baseline; la varianza dei totali è ben calibrata con la copula; il vantaggio della copula sugli Over/Under non è significativo.
- Limiti: discriminazione debole dei totali. Disponibile solo nelle cinque leghe e se entrambe le squadre hanno corner nelle ultime 10 partite.

### TIRI IN PORTA (sperimentale)
- Artifact `tools/models/sot_nb_v1.json` (29 feature, NB2 alpha 1.0, max 40 per lato, 3510 partite). Totali per **convoluzione indipendente** (copula non adottata, Step 99).
- Servizi: `app/Services/Prediction/Sot/`. Golden `tests/Fixtures/sot_golden.json`. Linee: squadra 2,5-6,5, totale 6,5-11,5.
- Limiti noti (holdout 2026/27): media leggermente sottostimata (totale 9,08 contro 9,51) e Over alti sottostimati; nessuna correzione applicata. Le feature per sede aiutano appena (Step 104) e non sono state integrate.

### FALLI (sperimentale)
- Artifact `tools/models/fouls_nb_v1.json` (15 feature, NB2 con **alpha 0,1 casa e 1,0 trasferta**, max 45 per lato, 3510 partite). Totali per **convoluzione indipendente**.
- Servizi: `app/Services/Prediction/Fouls/` (`FoulsFeatureBuilder`, `FoulsModelService`). Golden `tests/Fixtures/fouls_golden.json`. Linee: squadra 8,5-14,5, totale 18,5-28,5.
- Dati: falli commessi e subiti ultime 5 e 10 partite in qualunque competizione, media di lega per sede. Falli quasi sempre presenti (0-1 null per stagione).
- Validazione: batte la baseline di competizione e sede su 2025/26 (differenza di log loss −0,052 casa e −0,047 trasferta, IC95 che esclude lo zero) e come diagnostica su 2026/27 (−0,064 e −0,066).
  Il vantaggio non dipende dall'adattamento alle medie di lega (Step 109).
- Limiti: discriminazione moderata (correlazione circa 0,25-0,39), più debole in Premier League e Bundesliga; calibrazione accettabile sulle soglie individuali.

### CARTELLINI GIALLI (sperimentale)
- Artifact `tools/models/yellows_binomial_v1.json`: **modello C con 23 feature** (15 di storico gialli: ricevuti, provocati, numerosità valide, media di lega; 8 di storico falli), medie da regressione di Poisson con L2 alpha 1,0, distribuzione individuale **Binomiale(N, μ/N) con N=20 casa e N=26 trasferta** (sottodispersa, varianza μ(1−μ/N)), totali per **convoluzione indipendente** esatta 0..46. Training 2024/25 e 2025/26: **3507 partite valide**.
- Servizi: `app/Services/Prediction/Yellows/` (`YellowsFeatureBuilder` con la classificazione degli stati, `YellowsModelService`). Golden `tests/Fixtures/yellows_golden.json`. Linee: squadra 1,5-3,5, totale 2,5-6,5.
- Il servizio non applica clipping: una media non compatibile con N dà `available=false` (`mean_incompatible_with_n`). Esporta con `tools/scripts/yellows_export_artifact.py`.
- Limiti: capacità discriminante debole (correlazione circa 0,12-0,14 sul 2025/26), nessun dato arbitro, dipendenza residua casa/trasferta (rho circa 0,18-0,21) ignorata, quindi la convoluzione sottostima la varianza totale (circa 11% nel 2025/26) e le code alte.
  Considera solo i gialli attribuiti ai giocatori (esclusi staff, rossi e punti ammonizione). Le partite `disputed` e `missing` sono escluse dai dati validi.

**Validazione dei servizi PHP:** parità con Python verificata su partite reali per FALLI (49 partite, differenza 0) e GIALLI (classificazione su 7328 partite, differenza 0; 50 partite di feature, differenza 0). Test mirati: FALLI 15 + 6 di pagina, GIALLI 20 + 9 di pagina. La suite completa **non** è stata rieseguita in questa sessione. Dalla memoria di progetto risulta un test preesistente rotto non causato dai modelli:
`MatchPageSampleTransparencyTest::test_fallback_estimate_is_flagged` **[non riverificato in questa sessione]**.

---

## C. Esperimenti e decisioni (Step 107-121)

| Step | Esito |
|---|---|
| 107-108 | FALLI: NB2 batte la baseline sul 2025/26 e sul 2026/27 (alpha fissati sul training). Coperture verificate: le 357 partite senza falli dello Step 107 erano coppe e UEFA, non le cinque leghe. |
| 109 | FALLI: baseline con media di lega point-in-time non migliora la baseline originale; la NB2 batte entrambe. Calibrazione delle soglie individuali accettabile, varianza senza distorsioni sistematiche. |
| 110 | FALLI totali: **copula scartata**. |
| 111-112 | FALLI: artifact, servizi PHP, sezione in pagina. |
| 113-114 | GIALLI: Poisson A/B/C. C è il migliore ma il segnale è debole; C meno B significativo solo in trasferta (circa −0,005 di log loss in entrambe le stagioni). |
| 115-116 | Semantica NULL/0 e discrepanze con gli eventi (vedi D). |
| 117 | Prova unica sull'arbitro (vedi D). |
| 118 | GIALLI v1: regola dei quattro stati e **binomiale sottodispersa**. |
| 119 | GIALLI totali: **copula scartata**. |
| 120-121 | GIALLI: artifact, servizi PHP, sezione in pagina. |
| 122 | Diagnosi prestazionale (vedi E). |

**Decisioni sulle copule (non ripetere)**
- **FALLI:** dipendenza residua casa/trasferta piccola (correlazione residua circa 0,08; rho 0,083 e 0,080). Differenza di log loss totale (copula meno indipendenza) −0,0012 [−0,0040, +0,0016]; migliore solo nel 33% delle partite; unico IC che esclude lo zero è Over 18,5 con effetto minuscolo; nel 2026/27 il segno si inverte. Si usa la convoluzione indipendente.
- **GIALLI:** dipendenza residua reale (correlazione residua 0,16-0,19; rho 0,18-0,21) ma effetto non robusto: −0,0042 [−0,0108, +0,0021] sul 2025/26 con copula migliore nel 33% delle partite, +0,0013 sul 2026/27. La copula avvicina la varianza totale (4,41 contro 4,19 osservata) ma peggiora le soglie basse; si usa la convoluzione indipendente.

**Decisione sui gialli: binomiale.** Il Poisson sovrastima la varianza (indice di Pearson 0,91-0,92 con 2025/26, 0,76 in trasferta sul 2026/27). La binomiale riporta l'indice di Pearson a circa 1,0 e avvicina le code, con log loss non peggiore (differenza −0,0025 casa e −0,0022 trasferta nel 2025/26, non significative da sole; −0,0068 in trasferta sul 2026/27).
L'effetto sul log loss è piccolo: la scelta si basa soprattutto sulla calibrazione delle varianze. La capacità discriminante resta bassa: **non sviluppare altri modelli dei gialli senza il dato arbitro.**

**Decisioni negative già prese (non ripetere gli esperimenti)**
- Nessuna NB né quasi-Poisson per i gialli (la sottodispersione va nella direzione opposta). Nessuna dispersione per lega o correttivo ricavato dal 2026/27.
- Il modello FALLI NB **non** è input dei gialli: si usano solo le medie storiche grezze dei falli.
- Nessun modello su rossi, booking points o totali di cartellini; nessuna copula per FALLI e GIALLI.
- GOAL: Step 38-41 (COM-Poisson, ricalibrazione λ, gruppi di feature E9, mercati diretti) tutti negativi; Step 103 (medie gol per sede con shrinkage) senza miglioramento. Opponent Latent (OCA) sospeso: non migliora Candidate47.
- 2026/27 è sempre usato come diagnostica già esaminata, mai come holdout indipendente.

---

## D. Qualità dati

**Verificato**
- `ApiFootballMatchStatisticsSyncService::intStat()` non converte 0 in null; i valori null arrivano dal payload e restano in `match_statistics.raw_stats` (`"Yellow Cards": null`).
- Nelle cinque leghe i gialli null compaiono **sempre su entrambe le squadre** (0 casi su un solo lato su 3511 partite; stesso schema per rossi, offsides e parate). Quando una squadra ha un valore positivo l'altra ha uno 0 esplicito.
- 104 partite del 2024/25 e 2025/26 (57 e 47) hanno gialli null su entrambe, con falli, tiri, payload ed eventi acquisiti, e quasi nessun evento di giallo (1 su 104) né giallo nelle statistiche giocatori (1). Gli eventi hanno recall pieno sui gialli: 0 partite con gialli positivi nelle statistiche e zero eventi, su 3407 nel 2024/25 e 2025/26 e 488 nel 2026/27.
- La partita 9017 (Serie A, 2025-02-06) è un **mancante reale** (nessun payload, falli null, 1 evento e 1 giallo nelle statistiche giocatori).
- **Stati** (`yellows_v1_experiment.classify`, replicata in PHP): `recorded` (valori espliciti, zero incluso, senza contraddizioni), `inferred_zero` (entrambi null con payload, falli, eventi acquisiti, nessun giallo di giocatore e nessuna contraddizione nei dati dei giocatori, letto come 0-0), `disputed` (valori espliciti ma contraddetti da eventi o statistiche giocatori), `missing` (tutto il resto). Solo `recorded` e `inferred_zero` sono osservazioni valide, nei target e nelle finestre. Il database originale non è modificato.
  Conteggi nelle cinque leghe: 2024/25 recorded 1699, inferred_zero 56, missing 1; 2025/26 recorded 1705, inferred_zero 47, disputed 3; 2026/27 recorded 470, inferred_zero 3, disputed 27.
- **Giocatori contro staff:** dagli eventi, i gialli senza `player_external_id` sono cartellini a allenatori e staff (motivo tipico "Dissent"). Nessuno nel 2025/26; 1 in agosto 2026, 19 in settembre, 28 in ottobre e 15 a novembre. La partita 6144 (La Liga) contiene un solo giallo allo staff e la sua statistica 0-0 è coerente.
- **Cambiamenti del feed da settembre 2026:** dal 2026-09-04 il payload contiene anche 0 espliciti interi (rossi e gialli) mescolati ai null; nel periodo successivo gli eventi superano più spesso la statistica (69 su 402 partite contro 3 su 95 in agosto). Escludere gli eventi senza ID giocatore risolve 44 partite discrepanti su 77, ne restano 25 in eccesso e 8 in difetto. Il parser degli eventi non ha commit dopo il 31 agosto.
- **Arbitro:** `matches` non ha la colonna `referee` e nessun payload salvato la contiene (controllate le colonne `raw_stats`/`raw_data`). I sincronizzatori fixtures ricevono `fixture.referee` ma non lo leggono.
  Una sola chiamata API (2026-11-11 15:10 UTC, 20 fixtures) ha mostrato: **5 su 5 partite concluse** con arbitro (stringa testuale, senza ID, formato variabile, per esempio "J. Alberola" in La Liga); **0 su 15 partite future** (a 9-58 giorni dal kickoff). Non dice con quanto anticipo l'arbitro compare e il momento della prima osservazione è sconosciuto.
  Costo storico stimato (non eseguito): circa 15 chiamate per lega e stagione, o circa 200 a lotti di 20 id.

**Ipotesi (non provate)**
- **[ipotesi]** I null su entrambe le squadre sono veri 0-0 (fortemente supportata dai dati, non da documentazione del fornitore, che non è stata consultata).
- **[ipotesi]** La statistica `Yellow Cards` conta solo i giocatori.
- **[non verificato]** La causa del cambio di settembre 2026 (feed API o altro) e la spiegazione dei 25 casi residui in eccesso e degli 8 in difetto.
- **[non verificato]** La disponibilità dell'arbitro nelle 72 ore prima del calcio d'inizio.
- Il 2026/27 è un regime dati diverso: i risultati su quella stagione vanno letti con cautela.

---

## E. Prestazioni (Step 122)

Misure **separate**, non sommabili tra loro: provengono da modalità e run diversi.

- **HTTP, richieste ripetute** (server locale): Serie A **5391: 3,93-4,06 s**; Premier League **5764: 4,17-4,33 s**. Una rotta banale (`/up`) costa 0,24-0,58 s.
- **Harness in-process** (controller + view, sessione e cache in memoria): 5391 3,34-3,62 s (SQL 0,49-0,64 s); 5764 5,07-5,25 s (SQL 1,84-2,06 s). La variabilità tra HTTP e harness sulla 5764 dipende dallo stato del buffer pool.
  Costruzione e rendering della view circa 26-32 ms.
- **Per componente** (harness a passi, due run per partita): `buildPreMatchData` è il costo principale (5391: 2,68-2,71 s; 5764: 4,53-4,73 s). Dentro la 5391: previsione pubblica 1,20 s (93 query), `TeamStrengthComparisonCalculator` 0,41-0,43 s, `TeamOpponentQualityCalculator` 0,36-0,44 s per squadra (quasi tutto PHP), statistiche giocatori circa 0,25-0,30 s (circa 1,0 s sulla 5764).
- **Quattro modelli sperimentali** (CORNER, SoT, FALLI, GIALLI): circa **0,45-0,5 s** in tutto (CORNER 0,29 s, GIALLI 0,13-0,15 s alla prima chiamata, SoT 0,03 s, FALLI 0,02 s). CORNER costa quasi solo PHP (copula numerica); i gialli a freddo pagano 126 ms di SQL aggregato.
- **Query:** 236 per richiesta, **146-147 duplicate** (stesso SQL e stessi parametri) con 89-90 distinte. Sulla 5764 le esecuzioni oltre la prima valgono circa 1,03 s di SQL su 1,76 s, in gran parte le query su `match_player_statistics` ripetute 3-4 volte da previsione, `PlayerRecentLoadCalculator`, `TeamAgeProfileCalculator` e `TeamStarterContinuityCalculator`. Un N+1 minore: 20 query `competitions` per `MatchController::__isset`.
- **Ambiente:** `innodb_buffer_pool_size` **16 MB** (`my.ini`) contro `match_player_statistics` (74 MB di dati e 24 di indici) e `match_events` (18 e 23 MB): circa 280-800 letture di pagina per richiesta sulla 5391 e 1200 sulla 5764. **OPcache non è caricato** (`zend_extension=opcache` commentato); nessun Xdebug; `APP_DEBUG` non incide in modo misurabile.
  Il beneficio di OPcache è stato osservato **solo nella simulazione CLI con cache su file** (circa 0,4 s, da 3,34 a 2,92-2,94 s sull'harness della 5391); un test su un server con OPcache non è stato possibile. `php -S` è a processo singolo.
- **Nessuna ottimizzazione è stata ancora effettuata.**

---

## F. Interfaccia

- Le cinque famiglie sono presenti nella pagina Match: GOAL (ufficiale) e le quattro sezioni sperimentali.
- Probabilità e **quote eque** (`FairOdds`, 1/p calcolata sulla probabilità non arrotondata) sono distinte dalle **quote bookmaker**, che hanno una sezione separata. Ogni sezione sperimentale riporta una nota che lo dice e, per i gialli, che il modello considera solo i giocatori.
- Il layout attuale è **provvisorio**. Il redesign completo della pagina è rimandato, senza interventi cosmetici intermedi.

---

## G. Prossime priorità (nessuna implementata)

1. Valutare modifiche controllate alla configurazione locale (`innodb_buffer_pool_size`, OPcache), con misure prima/dopo sulle stesse partite (5391 e 5764).
2. Ridurre le query duplicate condividendo i dati tra previsione e calcolatori nella stessa richiesta.
3. Valutare un eventuale caching dei calcoli pesanti, con particolare attenzione all'invalidazione.
4. Analizzare affidabilità e calibrazione complessiva dei cinque mercati.
5. Riprogettare successivamente la pagina Match.
6. Considerare in futuro la raccolta degli arbitri per CARTELLINI v2 (osservazioni append-only con timestamp della prima osservazione prepartita, senza leakage).

---

## H. Git e ripresa

- **HEAD:** `5ac6736` (Step 121, ultimo commit funzionale). `origin/main` è fermo a `b267ccf`: **22 commit locali non pushati**. Il push va fatto solo su richiesta esplicita.
- **Commit rilevanti** (tutti locali): FALLI `9d5ad21`, `4fa551e`, `08acb51`, `c921a6e`, `50ac19a` (artifact e servizi), `8757aa2` (pagina); GIALLI `bb90a9a`, `83f3a5d`, `52e2723`, `e590af2`, `cc2e048` (artifact e servizi), `5ac6736` (pagina); più i commit precedenti di CORNER/SoT (`6d11322`, `a434e0d`, `7726508`, `322cc1e`, `14d4bfd`, `a9e16a0`, `11d18c8`), `defc993`, `181caae` e il checkpoint `498cebb`.
- **Step 122:** sola diagnosi, nessun commit di codice.
- **File preesistenti non committati (non toccati):** modificato `tools/models/latent_strength_current.json`; non tracciati `tools/scripts/goal_step38_com_poisson_experiment.py`, `goal_step39_lambda_recalibration.py`, `goal_step40_e9_feature_group_experiment.py`, `goal_step41_direct_markets_experiment.py`.
- **Da dove ripartire:** decidere la priorità G1 (configurazione locale, che richiede una scelta esplicita sul cambio di `my.ini` e `php.ini`) e misurare prima/dopo con la stessa metodologia dello Step 122 (script esterni, 5391 e 5764); poi G2. Restano da decidere il push dei 22 commit e il destino dei file non committati elencati sopra.
