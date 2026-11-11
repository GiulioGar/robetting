"""
Step 111 — export the versioned FOULS artifact (+ a golden fixture) from the configuration frozen in Steps 107-110.

No new choices: direct NB2 for home and away fouls committed (log link, the 15 features of fouls_experiment.FEATS), L2 alpha 0.1 home / 1.0 away
(Step 107, chosen on the training set), train-only median / mean / scale, trained ONCE on 2024/25 + 2025/26 (3510 matches). 2026/27 is used for no
parameter; a few 2026/27 matches only feed the golden fixture (feature vectors, null = missing, and the reference probabilities, computed here with
scipy independently of the PHP recurrence). Totals = convolution of the two independent NB pmfs (no copula, Step 110). Pmfs are truncated at
max_fouls_per_side without renormalisation.

The golden file also carries `feature_check`: Python feature vectors of a spread of real matches (2025/26 and 2026/27) so that the PHP feature
builder can be compared with the Python one against the real database (see the Step 111 checkpoint notes).

Usage:
  py -3 tools/scripts/fouls_export_artifact.py --matches-tsv M.tsv --competitions-tsv C.tsv \
      --artifact tools/models/fouls_nb_v1.json --golden tests/Fixtures/fouls_golden.json
"""
import argparse
import csv
import datetime
import json

import numpy as np
from scipy.stats import nbinom

import corner_experiment as ce
import fouls_experiment as fe

TRAIN_YEARS = (2024, 2025)
ALPHA = {'home': 0.1, 'away': 1.0}
MODEL_VERSION = '1.0.0'
K = 45                                     # max fouls per side kept in the pmfs
TEAM_LINES = (8.5, 10.5, 12.5, 14.5)
TOTAL_LINES = (18.5, 20.5, 22.5, 24.5, 26.5, 28.5)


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
            'home_pmf_0_30': [float(x) for x in ph[:31]], 'away_pmf_0_30': [float(x) for x in pa[:31]], 'total_pmf_0_50': [float(x) for x in tot[:51]]}


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--matches-tsv', required=True)
    ap.add_argument('--competitions-tsv', required=True)
    ap.add_argument('--artifact', required=True)
    ap.add_argument('--golden', required=True)
    a = ap.parse_args()
    with open(a.competitions_tsv, newline='', encoding='utf-8-sig') as f:
        core_ids = {int(r['id']) for r in csv.DictReader(f, delimiter='\t') if r['slug'] in ce.CORE_SLUGS}
    rows = fe.build_dataset(fe.load(a.matches_tsv), core_ids, years=TRAIN_YEARS + (2026,))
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
        w, b, phi = ce.fit_nb(Z[tr], y[tr], ALPHA[side])
        models[side] = {'alpha': ALPHA[side], 'intercept': float(b), 'coefficients': [float(v) for v in w], 'dispersion': float(phi)}

    art = {'model_key': 'fouls_nb', 'model_version': MODEL_VERSION, 'trained_years': list(TRAIN_YEARS), 'training_matches': int(tr.sum()),
           'trained_at': datetime.datetime.now(datetime.timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ'),
           'algorithm': 'NegativeBinomial2 direct on fouls committed (log link, L2 alpha 0.1 home / 1.0 away on standardised features, one global dispersion per side); '
                        'totals = convolution of the two independent NB pmfs (no copula)',
           'status': 'experimental', 'features': fe.FEATS,
           'feature_definition': {'windows': list(fe.WINDOWS),
                                  'note': 'last N finished matches of the team in ANY competition strictly before kickoff; a match contributes only when fouls of BOTH '
                                          'teams are present (a real 0 is a valid value, a missing value never is a 0); averages over the window matches that contribute '
                                          '(null if none); n* = those matches (a real count, 0 if none); ff = fouls committed by the team, fa = fouls suffered (= committed '
                                          'by the opponent); lg_* = competition-season mean of home/away fouls over earlier contributing matches, lg_n their number; '
                                          'home/away context = the home side and the away side use their own model (intercept, coefficients, dispersion)'},
           'imputer': {'strategy': 'median', 'values': [float(v) for v in med]},
           'scaler': {'mean': [float(v) for v in mean], 'scale': [float(v) for v in sd]},
           'home_model': models['home'], 'away_model': models['away'],
           'max_fouls_per_side': K, 'team_lines': list(TEAM_LINES), 'total_lines': list(TOTAL_LINES),
           'known_limits': 'Steps 107-110: moderate discrimination (corr ~0.25-0.39), weaker in Premier League and Bundesliga; dependence home/away (rho ~0.08) ignored '
                           '(no copula); 2026/27 diagnostics only, no correction applied.'}
    with open(a.artifact, 'w', encoding='utf-8') as f:
        json.dump(art, f, indent=1)

    # golden: first / middle / last 2026/27 match, the one with most missing features and the one with the shortest non-empty history (all outside training)
    te_idx = np.where(year == 2026)[0]
    nan_count = np.isnan(X[te_idx]).sum(axis=1)
    n10 = np.nan_to_num(X[te_idx][:, [fe.FEATS.index('h_n10'), fe.FEATS.index('a_n10')]], nan=0.0).min(axis=1)
    short = np.where(n10 > 0, n10, 99)
    picks = [te_idx[0], te_idx[len(te_idx) // 2], te_idx[-1], te_idx[int(np.argmax(nan_count))], te_idx[int(np.argmin(short))]]
    cases = []
    for i in dict.fromkeys(picks):
        mu_h = float(np.exp(Z[i] @ np.array(models['home']['coefficients']) + models['home']['intercept']))
        mu_a = float(np.exp(Z[i] @ np.array(models['away']['coefficients']) + models['away']['intercept']))
        cases.append({'match_id': int(rows[i]['id']), 'features': [None if np.isnan(v) else float(v) for v in X[i]],
                      'expected': reference(mu_h, models['home']['dispersion'], mu_a, models['away']['dispersion'])})
    sel = np.where(np.isin(year, (2025, 2026)))[0]
    spread = sel[np.linspace(0, len(sel) - 1, 40).astype(int)]
    extra = [i for i in np.argsort(-np.isnan(X).sum(axis=1)) if year[i] >= 2025][:5]          # make sure incomplete histories are in
    check = [{'match_id': int(rows[i]['id']), 'features': [None if np.isnan(v) else float(v) for v in X[i]]} for i in dict.fromkeys(list(spread) + extra)]
    with open(a.golden, 'w', encoding='utf-8') as f:
        json.dump({'artifact_model_version': MODEL_VERSION, 'cases': cases, 'feature_check': check}, f, indent=1)
    print(json.dumps({'n_train': int(tr.sum()), 'phi': [models['home']['dispersion'], models['away']['dispersion']],
                      'golden_matches': [c['match_id'] for c in cases], 'golden_missing': [sum(v is None for v in c['features']) for c in cases],
                      'golden_n10': [[c['features'][fe.FEATS.index('h_n10')], c['features'][fe.FEATS.index('a_n10')]] for c in cases],
                      'feature_check': len(check)}))


if __name__ == '__main__':
    main()
