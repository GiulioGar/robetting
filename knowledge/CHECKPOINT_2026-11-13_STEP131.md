# Robetting — Checkpoint, 2026-11-13 (Step 131)

Aggiunge gli Step 123-131 a `CHECKPOINT_2026-11-11_STEP122.md` (che resta valido per tutto il resto: ambiente, modelli, decisioni, qualità dati). Non lo sostituisce.
Convenzione: **[non verificato]** = non verificato; "non archiviato" = risultato esistente ma fuori dal repository (non equivale a esperimento mai eseguito).

## A. Prestazioni (Step 123-130)

| Step | Intervento | Esito |
|---|---|---|
| 123 | Cache request-scoped (opt-in) delle letture `match_player_statistics` (`PlayerStatsRequestCache`), attiva solo durante `buildPreMatchData` | Commit `36150f8`. Query da 238 a 228. Risparmio piccolo. Risultati statistici invariati. |
| 124-125 | MariaDB `innodb_buffer_pool_size` da 16 MB a 256 MB | Persistente in `C:\xampp\mysql\bin\my.ini` e applicato dinamicamente (nessun riavvio). Backup `my.ini.bak_2026-11-13_pre_buffer_pool_256M`. Forte riduzione dei tempi SQL sulla Premier League. Nessuna modifica al database applicativo. |
| 126-128 | OPcache | Configurazione PHP 8.4 dedicata, **fuori dal repository**: `C:\xampp\php84\conf.robetting\opcache.ini` e `C:\xampp\php84\robetting-serve.cmd` (avvio con `PHP_INI_SCAN_DIR`). Riduzione HTTP 10-13% nel benchmark isolato. Eliminate due istanze duplicate di `robetting:serve`: dopo lo Step 128 ne resta una. **La verifica diretta degli hit OPcache sul server principale non è stata completata.** |
| 129 | `TeamOpponentQualityCalculator`: replay Elo condiviso casa/trasferta | Commit `fcc2e4b`. Componente da circa 735 a 365 ms. Output identici. |
| 130 | `TeamEloCalculator::replayAndCapture`: righe grezze invece di modelli Eloquent/Carbon | Commit `37fa8c4`. `predict()` da circa 1,16 a 0,47 s (partita 5391) e da 1,40 a 0,70 s (5764). Feature, probabilità e risultati identici (JSON byte-identico, Elo `===`). Ultimi tempi HTTP: circa 1,89 s Serie A e 2,12 s Premier League. |

Note: i confronti HTTP tra giornate diverse **non sono benchmark A/B controllati**; le misure A/B rigorose sono quelle in-process (stesso processo, vecchio codice caricato da `git show HEAD:`). `calculateRatingsBefore` (percorso a singola partita) usa ancora Eloquent: non toccato.

## B. Audit qualità statistica (Step 131, sola lettura, nessun commit)

Fonti: checkpoint, memoria, metadati degli artifact, intestazioni degli script. Nessun calcolo nuovo.

| Famiglia | Artifact attivo | Evidenza | Criticità | Verifica ancora utile |
|---|---|---|---|---|
| GOAL (ufficiale) | Candidate47 v1.1.0 (`prediction_engine_candidate47_team_history_recent.json`), addestrato il 20/10 su 3511 partite | Media: batte le baseline di lega (Δ log loss casa −0,051, trasferta −0,043, IC che esclude lo zero, 5 leghe). Bias lambda trasferta +0,098 [+0,042; +0,154]; BP λ3 non meglio dei Poisson indipendenti sul totale (ΔNLL +0,0034). | Il 2025/26 è sviluppo/diagnosi ed è in-sample per v1.1.0; le valutazioni out-of-sample del 2025/26 usano lambda da un fit solo 2024/25 (procedura uguale, **artifact diverso** da quello attivo). Nessun holdout indipendente. | **Valutare le previsioni ufficiali registrate prima del kickoff** (`robetting:evaluate-official-predictions`); esito B-P1 a fine stagione. |
| CORNER | `corner_nb_copula_v1` (NB2, 21 feature, copula ρ=−0,2327) | Media: su 452 partite 2026/27 batte la baseline (−0,018 casa, −0,034 trasferta); varianza totali calibrata (11,62 vs 11,64). | Discriminazione dei totali debole; vantaggio della copula sugli Over non significativo; squilibrio casa/trasferta nel 2026/27. | Calibrazione per soglia con IC (se già prodotta, recuperarla). |
| SoT | `sot_nb_v1` (NB2, 29 feature, totali per convoluzione indipendente) | Validato offline (Step 97-99, dev 2025/26 e final 2026/27 su 500 partite). **I JSON dettagliati dei risultati non sono archiviati nel repository**: non è una prova di debolezza del modello. | Documentato: media totale sottostimata (9,08 vs 9,51) e alcuni Over totali alti sottostimati; nessuna correzione applicata. | Consolidare i risultati degli Step 97-99 (recuperare gli output o rieseguire solo se non esistono più) e la calibrazione dei totali. |
| FALLI | `fouls_nb_v1` (NB2, 15 feature) | Medio-alta: vantaggio sulle baseline anche per i conteggi individuali (2025/26 −0,052/−0,047, 2026/27 −0,064/−0,066, IC che esclude lo zero). Step 109-110 hanno già valutato calibrazione delle soglie e dei totali; copula scartata. | Discriminazione moderata (0,25-0,39), più debole in PL e Bundesliga. | Eventuale consolidamento scritto della calibrazione dei totali (Step 110). |
| GIALLI | `yellows_binomial_v1` (23 feature, Binomiale sottodispersa, totali per convoluzione) | **v1 operativa e sperimentale (non abbandonata).** Varianza individuale ben calibrata (Pearson ≈ 1); log loss non peggiore. | Discriminazione debole (0,12-0,14); varianza dei totali sottostimata ~11% (ρ residuo ~0,2 ignorato); dati NULL/0 e differenze statistiche/eventi (vedi checkpoint 11/11, sezione D); 2026/27 è un regime dati diverso; nessun dato arbitro. | Consolidare la calibrazione dei totali. Arbitro: sviluppo futuro. |

**Valutazioni generali**
- **Nessun holdout indipendente** per i quattro modelli sperimentali (2026/27 usato come validazione o diagnostica; 2025/26 usato nello sviluppo). L'unico campione quasi indipendente è quello prospettico delle previsioni GOAL ufficiali.
- Individuali e totali vanno valutati separatamente: per SoT, FALLI e GIALLI i totali derivano da convoluzione indipendente.
- Tutte le evidenze sono **statistiche** (log loss, correlazione, varianza). **Nessun modello ha dimostrato un vantaggio economico rispetto alle quote bookmaker**: per CORNER, SoT, FALLI e GIALLI non esistono quote nel DB; per GOAL il comparatore è solo diagnostico.

## C. Decisioni architetturali

- Non proseguire per ora con le ottimizzazioni prestazionali.
- Non modificare le formule dei modelli senza evidenze statistiche.
- Nessuna cache persistente aggiuntiva (la cache dello Step 123 è request-scoped).
- Redesign della pagina Match ancora rinviato.
- Raccolta dei dati arbitro: sviluppo futuro, non integrato (vedi checkpoint 11/11).

## D. Priorità per la prossima sessione

A. Valutare le previsioni ufficiali GOAL registrate prospetticamente, senza modificare il modello.
B. Consolidare i risultati già disponibili sulla calibrazione dei totali SoT, FALLI e GIALLI, recuperando prima le evidenze esistenti, senza ripetere esperimenti inutilmente.
C. Decidere eventuali correzioni ai modelli solo dopo aver verificato l'affidabilità delle probabilità.

## E. Git e ripresa

- **HEAD:** `37fa8c4` (Step 130) prima del commit di questo checkpoint. Commit di codice della sessione: `36150f8`, `fcc2e4b`, `37fa8c4` (Step 123/129/130), sopra `90fbe34` (checkpoint 11/11). Gli Step 124-128 non hanno commit (configurazione esterna al repository). Step 131: nessun commit.
- `origin/main` è a `90fbe34`: tutti i commit successivi sono locali, **non pushati** (push solo su richiesta esplicita).
- **File estranei non committati (preservati):** modificato `tools/models/latent_strength_current.json`; non tracciati `tools/scripts/goal_step38_com_poisson_experiment.py`, `goal_step39_lambda_recalibration.py`, `goal_step40_e9_feature_group_experiment.py`, `goal_step41_direct_markets_experiment.py`.
- **Da dove ripartire:** priorità D-A (valutazione read-only delle previsioni ufficiali GOAL), poi D-B. Decidere in seguito push e destino dei file non committati.
