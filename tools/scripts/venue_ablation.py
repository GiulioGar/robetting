"""
Step 104 — ablation of the venue-specific feature group in the CORNER and SHOTS-ON-TARGET (SoT) NB models (offline only).

For each model, A = the current model with ALL its features, B = the same model WITHOUT the venue group:
  CORNER : h_vfor, h_vag, h_vn, a_vfor, a_vag, a_vn           (21 -> 15 features)
  SoT    : h_vtf, h_vta, h_vn, a_vtf, a_vta, a_vn             (29 -> 23 features)
Everything else is unchanged: target, algorithm (corner_experiment.fit_nb: NB2, log link, L2 alpha = 1.0 on standardised features, one global
dispersion), train-only median / mean / scale computed on the retained columns, fixed chronological split train = 2024/25, test = 2025/26.
Nothing is tuned and 2026/27 is not used. Home and away are reported separately; differences are paired per match (B minus A: positive = the
venue features help), bootstrap 95% CI.
CORNER also reports the expected total (mu_home + mu_away); SoT the individual Over lines 2.5-6.5 (no copula, no totals here).

Usage: py -3 tools/scripts/venue_ablation.py --matches-tsv M.tsv --competitions-tsv C.tsv --out R.json
"""
import argparse
import csv
import json
import math
import time

import numpy as np
from scipy.stats import rankdata

import corner_experiment as ce
import sot_experiment as se

SPLIT = {'train': 2024, 'test': 2025}
CORNER_VENUE = ['h_vfor', 'h_vag', 'h_vn', 'a_vfor', 'a_vag', 'a_vn']
SOT_VENUE = ['h_vtf', 'h_vta', 'h_vn', 'a_vtf', 'a_vta', 'a_vn']
LINES = (2.5, 3.5, 4.5, 5.5, 6.5)


def boot_ci(d, resamples=2000, seed=104):
    rng = np.random.default_rng(seed)
    n = len(d)
    m = np.array([d[rng.integers(0, n, n)].mean() for _ in range(resamples)])
    return [float(np.percentile(m, 2.5)), float(np.percentile(m, 97.5))]


def fit_predict(X, y, tr, cols):
    """NB2 on the selected columns, preprocessing from TRAIN only; returns (mu for every row, dispersion)."""
    Xs = X[:, cols]
    med = np.nanmedian(Xs[tr], axis=0)
    Xi = np.where(np.isnan(Xs), med, Xs)
    mean, sd = Xi[tr].mean(axis=0), Xi[tr].std(axis=0)
    sd[sd == 0] = 1.0
    Z = (Xi - mean) / sd
    w, b, phi = ce.fit_nb(Z[tr], y[tr], ce.ALPHA)
    return np.exp(Z @ w + b), phi


def side_report(y, mu_a, phi_a, mu_b, phi_b):
    ll_a, ll_b = -ce.nb_logpmf(y, mu_a, phi_a), -ce.nb_logpmf(y, mu_b, phi_b)
    d = ll_b - ll_a

    def disc(mu):
        q = [float(y[c].mean()) for c in np.array_split(np.argsort(mu), 5)]
        return {'corr': ce.corr(mu, y), 'spearman': float(np.corrcoef(rankdata(mu), rankdata(y))[0, 1]), 'q1': q[0], 'q5': q[-1], 'q5_minus_q1': q[-1] - q[0],
                'mu_sd': float(mu.std())}
    return {'logloss': {'A_full': float(ll_a.mean()), 'B_reduced': float(ll_b.mean()), 'B_minus_A': float(d.mean()), 'ci95': boot_ci(d), 'A_better_share': float((d > 0).mean())},
            'mae': {'A_full': float(np.abs(y - mu_a).mean()), 'B_reduced': float(np.abs(y - mu_b).mean())},
            'discrimination': {'A_full': disc(mu_a), 'B_reduced': disc(mu_b)},
            'dispersion': {'A_full': phi_a, 'B_reduced': phi_b}, 'pred_mean': {'A_full': float(mu_a.mean()), 'B_reduced': float(mu_b.mean()), 'obs': float(y.mean())}}


def run_model(name, rows, feats, venue):
    year = np.array([r['year'] for r in rows])
    tr, te = year == SPLIT['train'], year == SPLIT['test']
    X = np.array([r['x'] for r in rows])
    keep = [i for i, f in enumerate(feats) if f not in venue]
    full = list(range(len(feats)))
    ys = {s: np.array([r['y'][s] if 'y' in r else (r['yh'] if s == 'home' else r['ya']) for r in rows], float) for s in ('home', 'away')}
    out = {'n_train': int(tr.sum()), 'n_test': int(te.sum()), 'n_features_full': len(full), 'n_features_reduced': len(keep), 'sides': {}}
    mus = {}
    for s in ('home', 'away'):
        mu_a, phi_a = fit_predict(X, ys[s], tr, full)
        mu_b, phi_b = fit_predict(X, ys[s], tr, keep)
        mus[s] = (mu_a, mu_b)
        out['sides'][s] = side_report(ys[s][te], mu_a[te], phi_a, mu_b[te], phi_b)
        if name == 'sot':
            for tag, (mu, phi) in (('A', (mu_a[te], phi_a)), ('B', (mu_b[te], phi_b))):
                cdf = np.cumsum(se.nb_pmf_matrix(mu, phi, se.Y_MAX), axis=1)
                out['sides'][s].setdefault('_over', {})[tag] = {str(t): np.clip(1 - cdf[:, int(math.floor(t))], 1e-12, 1 - 1e-12) for t in LINES}
    if name == 'sot':
        for s in ('home', 'away'):
            yo = ys[s][te]
            ov = out['sides'][s].pop('_over')
            res = {}
            for t in LINES:
                z = (yo > t).astype(float)
                ll = lambda p: -(z * np.log(p) + (1 - z) * np.log(1 - p))
                dl, db = ll(ov['B'][str(t)]) - ll(ov['A'][str(t)]), (ov['B'][str(t)] - z) ** 2 - (ov['A'][str(t)] - z) ** 2
                res[str(t)] = {'logloss_B_minus_A': float(dl.mean()), 'logloss_ci95': boot_ci(dl), 'brier_B_minus_A': float(db.mean()), 'brier_ci95': boot_ci(db),
                               'brier_A': float(((ov['A'][str(t)] - z) ** 2).mean()), 'brier_B': float(((ov['B'][str(t)] - z) ** 2).mean())}
            out['sides'][s]['over_lines'] = res
    if name == 'corner':
        yt = (ys['home'] + ys['away'])[te]
        ta, tb = (mus['home'][0] + mus['away'][0])[te], (mus['home'][1] + mus['away'][1])[te]
        ae_a, ae_b = np.abs(yt - ta), np.abs(yt - tb)

        def disc(mu):
            q = [float(yt[c].mean()) for c in np.array_split(np.argsort(mu), 5)]
            return {'corr': ce.corr(mu, yt), 'q5_minus_q1': q[-1] - q[0], 'mu_sd': float(mu.std()), 'pred_mean': float(mu.mean())}
        out['total_expected'] = {'obs_mean': float(yt.mean()), 'mae': {'A_full': float(ae_a.mean()), 'B_reduced': float(ae_b.mean()),
                                 'B_minus_A': float((ae_b - ae_a).mean()), 'ci95': boot_ci(ae_b - ae_a)}, 'A_full': disc(ta), 'B_reduced': disc(tb)}
    return out


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--matches-tsv', required=True)
    ap.add_argument('--competitions-tsv', required=True)
    ap.add_argument('--out', required=True)
    a = ap.parse_args()
    t0 = time.perf_counter()
    with open(a.competitions_tsv, newline='', encoding='utf-8-sig') as f:
        core_ids = {int(r['id']) for r in csv.DictReader(f, delimiter='\t') if r['slug'] in ce.CORE_SLUGS}
    res = {'corner': run_model('corner', ce.build_dataset(ce.load_matches(a.matches_tsv), core_ids, years=(2024, 2025)), ce.FEATURES, CORNER_VENUE),
           'sot': run_model('sot', se.build_dataset(se.load(a.matches_tsv), core_ids, years=(2024, 2025)), se.FEATS, SOT_VENUE)}
    res['seconds'] = round(time.perf_counter() - t0, 1)
    with open(a.out, 'w', encoding='utf-8') as f:
        json.dump(res, f, indent=1)
    print(json.dumps({'seconds': res['seconds']}))


if __name__ == '__main__':
    main()
