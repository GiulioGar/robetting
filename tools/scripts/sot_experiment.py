"""
Step 97 — first predictive experiment for SHOTS ON TARGET (SoT) of home / away, offline only.

Reuses the CORNER experiment machinery (corner_experiment.window_stats / fit_nb / nb_logpmf / fit_nb_dispersion, corner_joint.binary_metrics /
paired_ci); nothing in Laravel, the DB or the other models is touched. Input: the same read-only matches TSV export used for the corner steps,
with the extra columns home_shots, away_shots, home_shots_on_target, away_shots_on_target (+ the competitions TSV).

Point-in-time features per side (team over its last 5 / 10 finished matches in ANY competition strictly before kickoff, averages over the matches
WITH data, None when none, plus explicit counts; venue = last 10 home matches of the home team / last 10 away matches of the away team):
  SoT for / against, total shots for / against (windows 5 and 10), venue SoT for / against, + competition-season mean SoT home / away and its count.

Models (home and away fitted separately, train = 2024/25 ONLY, test = 2025/26, 2026/27 never touched):
  A  baseline : per competition and side mean of the train SoT, NB with a train dispersion.
  B  direct   : NB2 on SoT (log link, L2 penalty `alpha` on STANDARDISED features, added to the MEAN NLL: 0.5*alpha*||w||^2).
  C  two-part : total shots S ~ NB2 (same features), SoT | S ~ Beta-Binomial(S, p, kappa) with logit(p) linear in the same features
                (kappa -> inf is the plain binomial; kappa is estimated on train and reported). At inference only the PREDICTED pmf of S is used
                (mixture over s = 0..S_MAX), never the real shots of the match. S = 0 -> SoT = 0 with probability 1.
alpha is NOT copied from the CORNER step: it is chosen ONCE per model from {0.01, 0.1, 1.0} on a chronological split INSIDE the training set
(first 70% fit, last 30% score) and the model is then refitted on the whole training set. The test set never selects anything.

Usage: py -3 tools/scripts/sot_experiment.py --matches-tsv M.tsv --competitions-tsv C.tsv --out R.json
"""
import argparse
import csv
import json
import math
import time

import numpy as np
from scipy.optimize import minimize
from scipy.special import gammaln, betaln
from scipy.stats import nbinom, rankdata

import corner_experiment as ce
import corner_joint as cj

TRAIN_YEAR, TEST_YEAR = 2024, 2025
ALPHAS = (0.01, 0.1, 1.0)
LINES = (2.5, 3.5, 4.5, 5.5, 6.5)
S_MAX, Y_MAX = 60, 30
WINDOWS = (5, 10)
FEATS = [f'{s}_{k}' for s in ('h', 'a') for k in
         ('tf5', 'ta5', 'sf5', 'sa5', 'n5', 'tf10', 'ta10', 'sf10', 'sa10', 'n10', 'vtf', 'vta', 'vn')] + ['lg_home', 'lg_away', 'lg_n']


def _f(v):
    return None if v in ('', 'NULL', None) else float(v)


def load(path):
    out = []
    with open(path, newline='', encoding='utf-8-sig') as f:
        for r in csv.DictReader(f, delimiter='\t'):
            out.append({'id': int(r['id']), 'ko': r['kickoff_at'], 'comp': int(r['competition_id']), 'season': int(r['season_id']),
                        'year': int(r['year_start']), 'home': int(r['home_team_id']), 'away': int(r['away_team_id']),
                        'sh': (_f(r['home_shots']), _f(r['away_shots'])), 'sot': (_f(r['home_shots_on_target']), _f(r['away_shots_on_target']))})
    return sorted(out, key=lambda m: (m['ko'], m['id']))


def build_dataset(matches, core_ids, years):
    """Entries use the keys expected by corner_experiment.window_stats: tf/ta = SoT for/against, sf/sa = shots for/against."""
    import bisect
    from collections import defaultdict
    team, league = defaultdict(list), defaultdict(list)
    for m in matches:
        ok = all(v is not None for v in m['sot']) and all(v is not None for v in m['sh'])
        for tid, venue, i in ((m['home'], 'H', 0), (m['away'], 'A', 1)):
            o = 1 - i
            team[tid].append({'ko': m['ko'], 'venue': venue, 'tf': m['sot'][i] if ok else None, 'ta': m['sot'][o] if ok else None,
                              'sf': m['sh'][i] if ok else None, 'sa': m['sh'][o] if ok else None})
        if ok:
            league[(m['comp'], m['season'])].append((m['ko'], m['sot'][0], m['sot'][1]))
    kos = {t: [e['ko'] for e in es] for t, es in team.items()}
    lg_ko = {k: [r[0] for r in v] for k, v in league.items()}
    lg_cum = {k: (np.concatenate([[0], np.cumsum([r[1] for r in v])]), np.concatenate([[0], np.cumsum([r[2] for r in v])])) for k, v in league.items()}
    rows = []
    for m in matches:
        if m['comp'] not in core_ids or m['year'] not in years or any(v is None for v in m['sot']) or any(v is None for v in m['sh']):
            continue
        f = {}
        for side, tid, venue in (('h', m['home'], 'H'), ('a', m['away'], 'A')):
            es, ks = team[tid], kos[tid]
            for n in WINDOWS:
                f[f'{side}_tf{n}'], f[f'{side}_ta{n}'], f[f'{side}_n{n}'] = ce.window_stats(es, ks, m['ko'], n, fkey='tf', akey='ta')
                f[f'{side}_sf{n}'], f[f'{side}_sa{n}'], _ = ce.window_stats(es, ks, m['ko'], n, fkey='sf', akey='sa')
            f[f'{side}_vtf'], f[f'{side}_vta'], f[f'{side}_vn'] = ce.window_stats(es, ks, m['ko'], 10, venue, fkey='tf', akey='ta')
        key = (m['comp'], m['season'])
        i = bisect.bisect_left(lg_ko.get(key, []), m['ko'])
        f['lg_n'] = i
        f['lg_home'] = float(lg_cum[key][0][i]) / i if i else None
        f['lg_away'] = float(lg_cum[key][1][i]) / i if i else None
        rows.append({'id': m['id'], 'comp': m['comp'], 'year': m['year'], 'ko': m['ko'], 'x': [np.nan if f[k] is None else float(f[k]) for k in FEATS],
                     'y': {'home': m['sot'][0], 'away': m['sot'][1]}, 's': {'home': m['sh'][0], 'away': m['sh'][1]}})
    return rows


# ── distributions ─────────────────────────────────────────────────────────────────────────────────────────
def nb_pmf_matrix(mu, phi, kmax):
    r = 1.0 / phi
    return nbinom.pmf(np.arange(kmax + 1)[None, :], r, (r / (r + mu))[:, None] if np.ndim(mu) else r / (r + mu))


def bb_logpmf(y, n, a, b):
    """Beta-binomial log pmf, y <= n integer arrays (broadcasting), n = 0 -> y = 0 with probability 1."""
    y, n = np.asarray(y, float), np.asarray(n, float)
    ok = (y <= n)
    yy, nn = np.where(ok, y, 0.0), n
    lp = gammaln(nn + 1) - gammaln(yy + 1) - gammaln(nn - yy + 1) + betaln(yy + a, nn - yy + b) - betaln(a, b)
    return np.where(ok, lp, -np.inf)


def fit_bb(Z, k, n, alpha):
    """logit(p) = Z w + b, one global kappa (concentration), mean beta-binomial NLL + 0.5*alpha*||w||^2; rows with n = 0 carry no information."""
    sel = n > 0
    Zs, ks, ns = Z[sel], k[sel], n[sel]
    d = Z.shape[1]

    def obj(p):
        w, b, lk = p[:d], p[d], p[d + 1]
        pr = 1.0 / (1.0 + np.exp(-np.clip(Zs @ w + b, -20, 20)))
        kap = math.exp(lk)
        return -bb_logpmf(ks, ns, pr * kap, (1 - pr) * kap).mean() + 0.5 * alpha * float(w @ w)

    p0 = np.concatenate([np.zeros(d), [math.log(ks.sum() / ns.sum() / (1 - ks.sum() / ns.sum()))], [math.log(50.0)]])
    res = minimize(obj, p0, method='L-BFGS-B', bounds=[(None, None)] * (d + 1) + [(math.log(1.0), math.log(1e4))])
    return res.x[:d], res.x[d], math.exp(res.x[d + 1])


def sot_pmf_two_part(mu_s, phi_s, p, kappa):
    """Predicted pmf of SoT, shape (n_matches, Y_MAX+1): mixture over the PREDICTED distribution of total shots."""
    ps = nb_pmf_matrix(mu_s, phi_s, S_MAX)                              # (n, S_MAX+1)
    ps = ps / ps.sum(axis=1, keepdims=True)
    s = np.arange(S_MAX + 1)[None, :, None]
    y = np.arange(Y_MAX + 1)[None, None, :]
    a, b = (p * kappa)[:, None, None], ((1 - p) * kappa)[:, None, None]
    out = np.empty((len(mu_s), Y_MAX + 1))
    for i0 in range(0, len(mu_s), 200):
        sl = slice(i0, i0 + 200)
        lp = bb_logpmf(y, s, a[sl], b[sl])                              # (chunk, S_MAX+1, Y_MAX+1)
        out[sl] = (ps[sl][:, :, None] * np.exp(lp)).sum(axis=1)
    return out


# ── evaluation ────────────────────────────────────────────────────────────────────────────────────────────
def summarize(pmf, y):
    yi = y.astype(int)
    p_y = np.maximum(pmf[np.arange(len(yi)), np.minimum(yi, pmf.shape[1] - 1)], 1e-300)
    k = np.arange(pmf.shape[1])
    mu = pmf @ k
    var = pmf @ (k ** 2) - mu ** 2
    order = np.argsort(mu)
    q = [float(y[c].mean()) for c in np.array_split(order, 5)]
    res = {'logloss_each': -np.log(p_y), 'mu': mu,
           'logloss': float(-np.log(p_y).mean()), 'mae': float(np.abs(y - mu).mean()), 'pred_mean': float(mu.mean()), 'obs_mean': float(y.mean()),
           'pred_var_total': float(var.mean() + mu.var()), 'obs_var': float(y.var()), 'pred_mean_sd': float(mu.std()),
           'corr': ce.corr(mu, y), 'spearman': float(np.corrcoef(rankdata(mu), rankdata(y))[0, 1]), 'quintile_obs': q, 'q5_minus_q1': q[-1] - q[0],
           'mass_check': float(pmf.sum(axis=1).min()), 'over': {}, 'over_p': {}}
    cdf = np.cumsum(pmf, axis=1)
    for t in LINES:
        po = np.clip(1.0 - cdf[:, int(math.floor(t))], 1e-12, 1 - 1e-12)
        res['over'][str(t)] = cj.binary_metrics(po, (y > t).astype(float))
        res['over_p'][str(t)] = po
    return res


def strip(r):
    return {k: v for k, v in r.items() if k not in ('logloss_each', 'mu', 'over_p')}


def run(rows):
    year = np.array([r['year'] for r in rows])
    tr, te = year == TRAIN_YEAR, year == TEST_YEAR
    comp = np.array([r['comp'] for r in rows])
    X = np.array([r['x'] for r in rows])
    med = np.nanmedian(X[tr], axis=0)
    Xi = np.where(np.isnan(X), med, X)
    mean, sd = Xi[tr].mean(axis=0), Xi[tr].std(axis=0)
    sd[sd == 0] = 1.0
    Z = (Xi - mean) / sd
    tr_idx = np.where(tr)[0]
    cut = tr_idx[int(len(tr_idx) * 0.7)]
    inner_fit, inner_val = tr & (np.arange(len(rows)) < cut), tr & (np.arange(len(rows)) >= cut)

    out = {'n_train': int(tr.sum()), 'n_test': int(te.sum()), 'n_features': len(FEATS), 'alpha_grid': list(ALPHAS), 'sides': {}}
    for side in ('home', 'away'):
        y = np.array([r['y'][side] for r in rows], float)
        s = np.array([r['s'][side] for r in rows], float)
        info, pm = {}, {}

        # A — baseline
        base = np.zeros(len(rows))
        for c in np.unique(comp):
            sel = comp == c
            base[sel] = y[tr & sel].mean() if (tr & sel).any() else y[tr].mean()
        phi_a = ce.fit_nb_dispersion(y[tr], base[tr])
        pm['A'] = (nb_pmf_matrix(base[te], phi_a, Y_MAX), {'dispersion': phi_a})

        # B — direct NB (alpha selected inside the training set)
        sc = {}
        for a in ALPHAS:
            w, b, phi = ce.fit_nb(Z[inner_fit], y[inner_fit], a)
            sc[a] = float(-ce.nb_logpmf(y[inner_val], np.exp(Z[inner_val] @ w + b), phi).mean())
        aB = min(sc, key=sc.get)
        w, b, phi_b = ce.fit_nb(Z[tr], y[tr], aB)
        mu_b = np.exp(Z @ w + b)
        pm['B'] = (nb_pmf_matrix(mu_b[te], phi_b, Y_MAX), {'alpha': aB, 'inner_scores': sc, 'dispersion': phi_b})

        # C — two part: shots NB x beta-binomial SoT | shots
        sc = {}
        for a in ALPHAS:
            w, b, phi = ce.fit_nb(Z[inner_fit], s[inner_fit], a)
            sc[a] = float(-ce.nb_logpmf(s[inner_val], np.exp(Z[inner_val] @ w + b), phi).mean())
        aS = min(sc, key=sc.get)
        ws, bs, phi_s = ce.fit_nb(Z[tr], s[tr], aS)
        mu_s = np.exp(Z @ ws + bs)
        sc2 = {}
        for a in ALPHAS:
            wp, bp, kp = fit_bb(Z[inner_fit], y[inner_fit], s[inner_fit], a)
            pv = 1 / (1 + np.exp(-(Z[inner_val] @ wp + bp)))
            sel = s[inner_val] > 0
            sc2[a] = float(-bb_logpmf(y[inner_val][sel], s[inner_val][sel], (pv * kp)[sel], ((1 - pv) * kp)[sel]).mean())
        aP = min(sc2, key=sc2.get)
        wp, bp, kappa = fit_bb(Z[tr], y[tr], s[tr], aP)
        p_all = 1 / (1 + np.exp(-(Z @ wp + bp)))
        pm['C'] = (sot_pmf_two_part(mu_s[te], phi_s, p_all[te], kappa),
                   {'alpha_shots': aS, 'alpha_prob': aP, 'inner_shots': sc, 'inner_prob': sc2, 'shots_dispersion': phi_s, 'kappa': kappa,
                    'kappa_at_upper_bound': bool(kappa > 9.9e3), 'train_mean_p': float(y[tr].sum() / s[tr].sum()),
                    'pred_p_sd_test': float(p_all[te].std()), 'shots_pred_mean_sd_test': float(mu_s[te].std())})

        yt = y[te]
        res = {k: summarize(v[0], yt) for k, v in pm.items()}
        side_out = {k: {**strip(res[k]), **v[1]} for k, v in pm.items()}
        for a_, b_ in (('B', 'A'), ('C', 'B'), ('C', 'A')):
            d = res[a_]['logloss_each'] - res[b_]['logloss_each']
            side_out[f'delta_logloss_{a_}_minus_{b_}'] = {'mean': float(d.mean()), 'ci95': cj.paired_ci(d), 'first_better_share': float((d < 0).mean())}
            side_out[f'delta_over_logloss_{a_}_minus_{b_}'] = {}
            for t in LINES:
                yo = (yt > t).astype(float)
                ll = lambda p: -(yo * np.log(p) + (1 - yo) * np.log(1 - p))
                dd = ll(res[a_]['over_p'][str(t)]) - ll(res[b_]['over_p'][str(t)])
                side_out[f'delta_over_logloss_{a_}_minus_{b_}'][str(t)] = {'mean': float(dd.mean()), 'ci95': cj.paired_ci(dd)}
        out['sides'][side] = side_out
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
    rows = build_dataset(load(a.matches_tsv), core_ids, years=(TRAIN_YEAR, TEST_YEAR))
    res = run(rows)
    res['seconds'] = round(time.perf_counter() - t0, 1)
    with open(a.out, 'w', encoding='utf-8') as f:
        json.dump(res, f, indent=1)
    print(json.dumps({'n_train': res['n_train'], 'n_test': res['n_test'], 'seconds': res['seconds']}))


if __name__ == '__main__':
    main()
