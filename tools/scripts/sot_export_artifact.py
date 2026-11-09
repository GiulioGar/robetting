"""
Step 100 — export the versioned SHOTS-ON-TARGET artifact (+ a golden fixture) from the configuration frozen in Steps 97-99.

No new choices: direct NB2 for home and away SoT (log link, 29 features from sot_experiment.FEATS), L2 alpha = 1.0 (Step 98), train-only median /
mean / scale, trained ONCE on 2024/25 + 2025/26. 2026/27 is not used for any parameter; a few 2026/27 matches only feed the golden fixture
(feature vectors, null = missing, and the reference probabilities, computed here with scipy independently of the PHP recurrence).
Totals are the convolution of the two independent NB pmfs (no copula, Step 99). Pmfs are truncated at max_sot_per_side without renormalisation.

Usage:
  py -3 tools/scripts/sot_export_artifact.py --matches-tsv M.tsv --competitions-tsv C.tsv \
      --artifact tools/models/sot_nb_v1.json --golden tests/Fixtures/sot_golden.json
"""
import argparse
import csv
import datetime
import json

import numpy as np
from scipy.stats import nbinom

import corner_experiment as ce
import sot_experiment as se

TRAIN_YEARS = (2024, 2025)
ALPHA = 1.0
MODEL_VERSION = '1.0.0'
K = 40                                     # max SoT per side kept in the pmfs
TEAM_LINES = (2.5, 3.5, 4.5, 5.5, 6.5)
TOTAL_LINES = (6.5, 7.5, 8.5, 9.5, 10.5, 11.5)


def nb_pmf(mu, phi, k=K):
    r = 1.0 / phi
    return nbinom.pmf(np.arange(k + 1), r, r / (r + mu))


def reference(mu_h, phi_h, mu_a, phi_a):
    ph, pa = nb_pmf(mu_h, phi_h), nb_pmf(mu_a, phi_a)
    tot = np.convolve(ph, pa)
    under = lambda pmf, t: float(pmf[:int(np.floor(t)) + 1].sum())
    return {'mu_home': float(mu_h), 'mu_away': float(mu_a), 'expected_total': float(mu_h + mu_a),
            'home_over': {str(t): 1.0 - under(ph, t) for t in TEAM_LINES}, 'away_over': {str(t): 1.0 - under(pa, t) for t in TEAM_LINES},
            'total_over': {str(t): 1.0 - under(tot, t) for t in TOTAL_LINES},
            'truncated_mass': {'home': float(1 - ph.sum()), 'away': float(1 - pa.sum()), 'total': float(1 - tot.sum())},
            'home_pmf_0_20': [float(x) for x in ph[:21]], 'away_pmf_0_20': [float(x) for x in pa[:21]], 'total_pmf_0_30': [float(x) for x in tot[:31]]}


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--matches-tsv', required=True)
    ap.add_argument('--competitions-tsv', required=True)
    ap.add_argument('--artifact', required=True)
    ap.add_argument('--golden', required=True)
    a = ap.parse_args()
    with open(a.competitions_tsv, newline='', encoding='utf-8-sig') as f:
        core_ids = {int(r['id']) for r in csv.DictReader(f, delimiter='\t') if r['slug'] in ce.CORE_SLUGS}
    rows = se.build_dataset(se.load(a.matches_tsv), core_ids, years=TRAIN_YEARS + (2026,))
    year = np.array([r['year'] for r in rows])
    tr = np.isin(year, TRAIN_YEARS)
    X = np.array([r['x'] for r in rows])
    med = np.nanmedian(X[tr], axis=0)
    Xi = np.where(np.isnan(X), med, X)
    mean, sd = Xi[tr].mean(axis=0), Xi[tr].std(axis=0)
    sd[sd == 0] = 1.0
    Z = (Xi - mean) / sd
    models = {}
    for side in ('home', 'away'):
        y = np.array([r['y'][side] for r in rows], float)
        w, b, phi = ce.fit_nb(Z[tr], y[tr], ALPHA)
        models[side] = {'intercept': float(b), 'coefficients': [float(v) for v in w], 'dispersion': float(phi)}

    art = {'model_key': 'sot_nb', 'model_version': MODEL_VERSION, 'trained_years': list(TRAIN_YEARS), 'training_matches': int(tr.sum()),
           'trained_at': datetime.datetime.now(datetime.timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ'),
           'algorithm': 'NegativeBinomial2 direct on shots on target (log link, L2 alpha=1.0 on standardised features, one global dispersion per side); '
                        'totals = convolution of the two independent NB pmfs (no copula)',
           'status': 'experimental', 'alpha': ALPHA, 'features': se.FEATS,
           'feature_definition': {'windows': list(se.WINDOWS), 'venue_window': 10,
                                  'note': 'last N finished matches of the team in ANY competition strictly before kickoff; a match contributes only when BOTH teams '
                                          'have shots on target AND total shots; averages over the window matches that contribute (null if none); n* = those matches '
                                          '(a real count, 0 if none); tf/ta = SoT for/against, sf/sa = total shots for/against; v* = last 10 home matches (home team) / '
                                          'away matches (away team); lg_* = competition-season mean SoT home/away over earlier contributing matches, lg_n their number'},
           'imputer': {'strategy': 'median', 'values': [float(v) for v in med]},
           'scaler': {'mean': [float(v) for v in mean], 'scale': [float(v) for v in sd]},
           'home_model': models['home'], 'away_model': models['away'],
           'max_sot_per_side': K, 'team_lines': list(TEAM_LINES), 'total_lines': list(TOTAL_LINES),
           'known_limits': 'Step 98/99 holdout 2026/27: mean SoT slightly underestimated (total 9.08 vs 9.51), Over probabilities for high totals underestimated; no correction applied.'}
    with open(a.artifact, 'w', encoding='utf-8') as f:
        json.dump(art, f, indent=1)

    # golden cases: first / middle / last 2026/27 match and the 2026/27 match with the most missing features (all outside training)
    te_idx = np.where(year == 2026)[0]
    nan_count = np.isnan(X[te_idx]).sum(axis=1)
    picks = [te_idx[0], te_idx[len(te_idx) // 2], te_idx[-1], te_idx[int(np.argmax(nan_count))]]
    cases = []
    for i in dict.fromkeys(picks):
        mu_h = float(np.exp(Z[i] @ np.array(models['home']['coefficients']) + models['home']['intercept']))
        mu_a = float(np.exp(Z[i] @ np.array(models['away']['coefficients']) + models['away']['intercept']))
        cases.append({'match_id': int(rows[i]['id']), 'features': [None if np.isnan(v) else float(v) for v in X[i]],
                      'expected': reference(mu_h, models['home']['dispersion'], mu_a, models['away']['dispersion'])})
    with open(a.golden, 'w', encoding='utf-8') as f:
        json.dump({'artifact_model_version': MODEL_VERSION, 'cases': cases}, f, indent=1)
    print(json.dumps({'n_train': int(tr.sum()), 'phi': [models['home']['dispersion'], models['away']['dispersion']],
                      'golden_matches': [c['match_id'] for c in cases], 'golden_missing': [sum(v is None for v in c['features']) for c in cases]}))


if __name__ == '__main__':
    main()
