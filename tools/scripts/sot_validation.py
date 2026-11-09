"""
Step 98 — final validation of the direct NB model of SHOTS ON TARGET on the untouched 2026/27 sample (offline only).

Reuses sot_experiment.py unchanged (dataset, features, summarize, NB fit). Procedure, fixed before 2026/27 is looked at:
  1. alpha in {1, 3, 10} (L2 penalty on standardised features, added to the MEAN NB NLL; NOT the NB dispersion, which is a separate parameter
     estimated by maximum likelihood inside fit_nb) is chosen on a chronological split INSIDE 2024/25 only (first 70% fit, last 30% score),
     one alpha shared by home and away (smallest summed validation log loss);
  2. the choice is frozen, the NB is refitted on 2024/25 + 2025/26 (preprocessing statistics from the same training years);
  3. NB and the per-competition-mean baseline (NB with a train dispersion) are scored on the same 2026/27 matches.
Nothing is tuned on 2026/27; per-league anomalies are only reported.

Usage: py -3 tools/scripts/sot_validation.py --matches-tsv M.tsv --competitions-tsv C.tsv --out R.json
"""
import argparse
import csv
import json
import time

import numpy as np

import corner_experiment as ce
import corner_joint as cj
import sot_experiment as se

ALPHAS = (1.0, 3.0, 10.0)
TRAIN_YEARS, TEST_YEAR = (2024, 2025), 2026


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--matches-tsv', required=True)
    ap.add_argument('--competitions-tsv', required=True)
    ap.add_argument('--out', required=True)
    a = ap.parse_args()
    t0 = time.perf_counter()
    with open(a.competitions_tsv, newline='', encoding='utf-8-sig') as f:
        comps = {int(r['id']): r['slug'] for r in csv.DictReader(f, delimiter='\t')}
    core_ids = {i for i, s in comps.items() if s in ce.CORE_SLUGS}
    rows = se.build_dataset(se.load(a.matches_tsv), core_ids, years=TRAIN_YEARS + (TEST_YEAR,))
    year = np.array([r['year'] for r in rows])
    comp = np.array([r['comp'] for r in rows])
    tr, te = np.isin(year, TRAIN_YEARS), year == TEST_YEAR
    Y = {s: np.array([r['y'][s] for r in rows], float) for s in ('home', 'away')}

    # 1 — alpha on 2024/25 only
    y24 = np.where(year == 2024)[0]
    cut = y24[int(len(y24) * 0.7)]
    idx = np.arange(len(rows))
    fit24, val24 = (year == 2024) & (idx < cut), (year == 2024) & (idx >= cut)
    X = np.array([r['x'] for r in rows])
    med24 = np.nanmedian(X[year == 2024], axis=0)
    Xi = np.where(np.isnan(X), med24, X)
    m24, s24 = Xi[year == 2024].mean(axis=0), Xi[year == 2024].std(axis=0)
    s24[s24 == 0] = 1.0
    Z24 = (Xi - m24) / s24
    scores = {}
    for al in ALPHAS:
        tot = {}
        for side in ('home', 'away'):
            w, b, phi = ce.fit_nb(Z24[fit24], Y[side][fit24], al)
            tot[side] = float(-ce.nb_logpmf(Y[side][val24], np.exp(Z24[val24] @ w + b), phi).mean())
        scores[al] = {**tot, 'sum': tot['home'] + tot['away']}
    alpha = min(scores, key=lambda k: scores[k]['sum'])

    # 2/3 — freeze, refit on 2024/25 + 2025/26 with training-only preprocessing
    med = np.nanmedian(X[tr], axis=0)
    Xi = np.where(np.isnan(X), med, X)
    mean, sd = Xi[tr].mean(axis=0), Xi[tr].std(axis=0)
    sd[sd == 0] = 1.0
    Z = (Xi - mean) / sd
    out = {'n_train': int(tr.sum()), 'n_test': int(te.sum()), 'alpha_grid': list(ALPHAS), 'alpha_inner_scores_2024_25': scores,
           'alpha_chosen': alpha, 'sides': {}, 'by_league': {}}
    for side in ('home', 'away'):
        y = Y[side]
        base = np.zeros(len(rows))
        for c in np.unique(comp):
            sel = comp == c
            base[sel] = y[tr & sel].mean() if (tr & sel).any() else y[tr].mean()
        phi_a = ce.fit_nb_dispersion(y[tr], base[tr])
        w, b, phi_b = ce.fit_nb(Z[tr], y[tr], alpha)
        mu_b = np.exp(Z @ w + b)
        pmfs = {'A': se.nb_pmf_matrix(base[te], phi_a, se.Y_MAX), 'B': se.nb_pmf_matrix(mu_b[te], phi_b, se.Y_MAX)}
        yt = y[te]
        res = {k: se.summarize(v, yt) for k, v in pmfs.items()}
        so = {k: {**se.strip(res[k]), 'dispersion': d} for k, d in (('A', phi_a), ('B', phi_b))}
        d = res['B']['logloss_each'] - res['A']['logloss_each']
        so['delta_logloss_B_minus_A'] = {'mean': float(d.mean()), 'ci95': cj.paired_ci(d), 'B_better_share': float((d < 0).mean())}
        so['delta_over_logloss_B_minus_A'] = {}
        for t in se.LINES:
            yo = (yt > t).astype(float)
            ll = lambda p: -(yo * np.log(p) + (1 - yo) * np.log(1 - p))
            dd = ll(res['B']['over_p'][str(t)]) - ll(res['A']['over_p'][str(t)])
            so['delta_over_logloss_B_minus_A'][str(t)] = {'mean': float(dd.mean()), 'ci95': cj.paired_ci(dd)}
        out['sides'][side] = so
        # per-league diagnostics (report only)
        ct = comp[te]
        for c in np.unique(ct):
            m = ct == c
            e = out['by_league'].setdefault(comps[int(c)], {'n': int(m.sum())})
            e[side] = {'obs_mean': float(yt[m].mean()), 'pred_mean_B': float(res['B']['mu'][m].mean()), 'pred_mean_A': float(res['A']['mu'][m].mean()),
                       'logloss_B': float(res['B']['logloss_each'][m].mean()), 'logloss_A': float(res['A']['logloss_each'][m].mean()),
                       'corr_B': ce.corr(res['B']['mu'][m], yt[m])}
    out['seconds'] = round(time.perf_counter() - t0, 1)
    with open(a.out, 'w', encoding='utf-8') as f:
        json.dump(out, f, indent=1)
    print(json.dumps({k: out[k] for k in ('n_train', 'n_test', 'alpha_chosen', 'seconds')}))


if __name__ == '__main__':
    main()
