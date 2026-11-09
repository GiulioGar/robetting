# Robetting — Checkpoint di fine sessione, 2026-11-09 (Step 106)

Sessione chiusa allo Step 106. Lo Step 107 non è avviato. Nessun esperimento oltre quelli elencati.

## Stato per mercato

### GOAL
- Candidate47 ufficiale **invariato** (Poisson, 47 feature, Bivariate Poisson λ3=0.15).
- Step 103 (commit `defc993`): feature gol per sede con shrinkage, **nessun miglioramento**; variante scartata.
- Script: `tools/scripts/goal_venue_experiment.py`.

### CORNER
- NB + copula gaussiana operativo in PHP e nella pagina Match, con Over/Under totali e individuali per squadra (Step 94-95: `6d11322`, `a434e0d`).
- Artifact: `tools/models/corner_nb_copula_v1.json`; servizio `app/Services/Prediction/Corner/CornerModelService.php`.
- **Limite noto**: discriminazione debole dei totali.

### TIRI IN PORTA (SoT)
- NB diretta validata su 2025/26 e 2026/27 (Step 97-98: `7726508`, `322cc1e`). Totali per convoluzione di distribuzioni indipendenti, **senza copula** (Step 99: `14d4bfd`).
- Artifact `tools/models/sot_nb_v1.json` e inferenza PHP verificati con parità Python/PHP (Step 100: `a9e16a0`; fixture `tests/Fixtures/sot_golden.json`).
- Sezione Match "Analisi tiri in porta" (Step 101): **committata**, `11d18c8` (controller `MatchController.php`, vista `matches/show.blade.php`, test `MatchPageSotAnalysisTest.php`). Verificata da `git log`, nessuna modifica fatta in questa sessione di chiusura.
- Script: `tools/scripts/sot_experiment.py`, `sot_validation.py`, `sot_joint.py`, `sot_export_artifact.py`.

### FATTORE CAMPO
- Step 104 (commit `181caae`, `tools/scripts/venue_ablation.py`): le feature per sede aiutano **leggermente** CORNER e SoT. Nessuna modifica ai modelli.

### CARTELLINI
- Step 105: analisi preliminare completata. Gialli con dati parzialmente mancanti (null ~2.7% delle righe statistiche), rossi ambigui (rosso diretto vs doppia ammonizione non distinguibili; rappresentazione null/0 cambiata nel 2026/27), arbitri assenti. **Nessun modello sviluppato.**

### FALLI
- Step 106: 4010 partite analizzate (cinque leghe, 2024/25-2026/27). Media totale 23.51, varianza 32.89 (sovradispersi).
- Stabilità dei falli commessi per squadra elevata (r stagione su stagione 0.79).
- Correlazione dello storico con i falli successivi moderata (r circa 0.24-0.35 secondo definizione).
- Correlazione aggiuntiva con i gialli **debole**; il legame falli-gialli nella stessa partita (0.34) non è utilizzabile come feature prepartita.
- **Nessun modello FALLI implementato.** Analisi solo descrittiva, script nella scratchpad di sessione (non nel repository).

## Limitazioni e cautele
- Distinguere sempre le correlazioni descrittive (Step 105-106) dalle prestazioni predittive validate (solo GOAL, CORNER, SoT lo sono).
- Dati cartellini/falli: valori mancanti non vanno trattati come 0; 9 partite 2026/27 con zero gialli probabilmente mancanti memorizzati come 0; nessun dato arbitro.
- Il redesign della pagina Match è **volutamente rinviato**.

## Riferimenti essenziali
- Commit recenti: `defc993` (Step 103), `181caae` (Step 104), `a9e16a0` (Step 100), `11d18c8` (Step 101).
- Artifact: `tools/models/corner_nb_copula_v1.json`, `tools/models/sot_nb_v1.json`.
- Servizi: `app/Services/Prediction/Corner/`, `app/Services/Prediction/Sot/`.

## Prossimo passo previsto
**Step 107 — primo esperimento predittivo FALLI**: confronto tra una baseline e un modello NB su dati cronologici, senza presumere che il modello migliori automaticamente i CARTELLINI. Da progettare insieme prima dell'esecuzione.

## File non committati e attività in sospeso (non inclusi in questo commit)
- Modificato: `tools/models/latent_strength_current.json`.
- Non tracciati: `tools/scripts/goal_step38_com_poisson_experiment.py`, `goal_step39_lambda_recalibration.py`, `goal_step40_e9_feature_group_experiment.py`, `goal_step41_direct_markets_experiment.py`.
- Nessun push eseguito: i commit locali recenti (Step 94-104) non sono stati pubblicati.
- Pendenti: progettazione Step 107; decisione su cartellini (B/C) rinviata a dopo il modello FALLI; redesign pagina Match.
