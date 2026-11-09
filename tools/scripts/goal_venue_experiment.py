"""
Step 103 — does the team-specific HOME / AWAY goal record improve Candidate47? (offline, one variant, nothing official is touched)

BASE      = the Candidate47 Team History benchmark exactly as in compare_candidate47_recent_modes.py (47 features, MISSING30 gating, median
            imputation + StandardScaler fit on TRAIN only, PoissonRegressor(alpha=1.0) x2, Bivariate Poisson lambda3=0.15, train seasons 28-32 =
            2024/25, test seasons 23-27 = 2025/26). Reused verbatim through compare_candidate47_recent_modes / candidate47_feature_pipeline.
VARIANT   = BASE + 4 venue features, nothing else changed:
              h_vgf / h_vga : goals FOR / AGAINST of the home team in its last <=10 HOME matches
              a_vgf / a_vga : goals FOR / AGAINST of the away team in its last <=10 AWAY matches
            Matches: Team History eligible (CORE + TEAM_HISTORY scope, any competition/season), strictly before the target kickoff
            (th_matches.csv, a read-only export of TeamHistoryMatchEligibility). Window length 10 as in the CORNER / SoT venue features, fixed a priori.
            Shrinkage toward the SAME team's general recent average g (the existing core_recent_*_avg_goals_for/against, last-10 Team History window):
                feature = g + n / (n + k) * (venue_avg - g)          n = venue matches in the window (explicit count, kept in the output)
            n = 0 gives exactly g (no venue information, nothing is imputed); g missing -> NaN -> TRAIN median like every other feature.
            k = sigma^2 / tau^2 is estimated on the TRAINING matches only (method of moments, see estimate_k); no test information, no search.
Metrics (test only, nothing selected on it): 1X2 log loss / Brier / accuracy, Poisson goal log loss per side, Over 2.5 and BTTS (Brier / log loss from the
Bivariate Poisson joint), 5-bin calibration, paired bootstrap CIs of the per-match differences, and the split by size of the team's home/away divergence
(threshold = 75th percentile of the TRAINING rows).

Usage: py -3 tools/scripts/goal_venue_experiment.py --th-matches th_matches.csv --out R.json
"""
import argparse
import bisect
import csv
import json
import math
import time
from collections import defaultdict
from datetime import datetime

import numpy as np

import compare_candidate47_recent_modes as cmp

DATASET = cmp.ROOT / 'tools/datasets/dataset_core_v1_team_history_2024_2025.csv'
VENUE_WINDOW = 10
NEW_FEATS = ['h_vgf', 'h_vga', 'a_vgf', 'a_vga']
MAXG = cmp.MAX_GOALS


def ts(s):
    return datetime.fromisoformat(s).timestamp()


def load_th(path):
    home, away = defaultdict(list), defaultdict(list)       # team -> [(ts, gf, ga)] chronological, by the venue the team played at
    with open(path, newline='', encoding='utf-8') as f:
        rows = sorted(csv.DictReader(f), key=lambda r: (ts(r['kickoff_at']), int(r['match_id'])))
    for r in rows:
        t, hg, ag = ts(r['kickoff_at']), int(r['home_goals']), int(r['away_goals'])
        home[int(r['home_team_id'])].append((t, hg, ag))
        away[int(r['away_team_id'])].append((t, ag, hg))
    keys = {side: {tid: [e[0] for e in v] for tid, v in d.items()} for side, d in (('h', home), ('a', away))}
    return {'h': home, 'a': away}, keys


def venue_window(hist, keys, side, team, kickoff):
    es, ks = hist[side].get(team, []), keys[side].get(team, [])
    w = es[:bisect.bisect_left(ks, kickoff)][-VENUE_WINDOW:]
    if not w:
        return None, None, 0
    return sum(e[1] for e in w) / len(w), sum(e[2] for e in w) / len(w), len(w)


def estimate_k(train_rows):
    """Method of moments on the TRAINING target matches: sigma^2 = pooled within-cell variance of a team's goals at a venue,
    tau^2 = variance of the true home-vs-away deviation theta_t, from D_t = mean_home_GF - mean_away_GF = delta + 2*theta_t + noise,
    Var(D) = 4 tau^2 + sigma^2 (1/n_h + 1/n_a). k = sigma^2 / tau^2 (infinite when tau^2 <= 0)."""
    cells = defaultdict(list)
    for r in train_rows:
        cells[(int(r['home_team_id']), 'h')].append(int(r['label_home_goals']))
        cells[(int(r['away_team_id']), 'a')].append(int(r['label_away_goals']))
    ss = df = 0.0
    for v in cells.values():
        if len(v) > 1:
            m = sum(v) / len(v)
            ss += sum((x - m) ** 2 for x in v)
            df += len(v) - 1
    sigma2 = ss / df
    D, noise = [], []
    for tid in {t for t, _ in cells}:
        h, a = cells.get((tid, 'h'), []), cells.get((tid, 'a'), [])
        if len(h) >= 10 and len(a) >= 10:
            D.append(sum(h) / len(h) - sum(a) / len(a))
            noise.append(sigma2 * (1 / len(h) + 1 / len(a)))
    var_d = float(np.var(D, ddof=1))
    tau2 = (var_d - float(np.mean(noise))) / 4.0
    return {'sigma2': sigma2, 'n_teams': len(D), 'var_D': var_d, 'mean_noise': float(np.mean(noise)), 'tau2': tau2,
            'k': (sigma2 / tau2) if tau2 > 0 else float('inf')}


def shrink(g, v, n, k):
    if g is None:
        return None
    if n == 0 or v is None:
        return g
    w = 0.0 if math.isinf(k) else n / (n + k)
    return g + w * (v - g)


def venue_columns(rows, hist, keys, k):
    """4 shrunk features + raw venue averages / counts per row (same order as `rows`)."""
    out = []
    for r in rows:
        t = ts(r['kickoff_at'])
        hid, aid = int(r['home_team_id']), int(r['away_team_id'])
        hgf, hga, hn = venue_window(hist, keys, 'h', hid, t)
        agf, aga, an = venue_window(hist, keys, 'a', aid, t)
        g = lambda f: r[f]
        out.append({'h_vgf': shrink(g('core_recent_home_avg_goals_for'), hgf, hn, k), 'h_vga': shrink(g('core_recent_home_avg_goals_against'), hga, hn, k),
                    'a_vgf': shrink(g('core_recent_away_avg_goals_for'), agf, an, k), 'a_vga': shrink(g('core_recent_away_avg_goals_against'), aga, an, k),
                    'hn': hn, 'an': an, 'raw_h_gf': hgf, 'raw_a_gf': agf})
    return out


# ── probabilities ─────────────────────────────────────────────────────────────────────────────────────────
def bp_joint(lh, la, l3=cmp.LAMBDA3):
    """Same Karlis-Ntzoufras joint as cmp.bp_1x2, normalised over 0..MAX_GOALS; returns the matrix."""
    lh, la = max(lh, 1e-6), max(la, 1e-6)
    l3 = min(l3, min(lh, la) * 0.9999)
    l1, l2 = lh - l3, la - l3
    lr = math.log(l3) - math.log(l1) - math.log(l2)
    P = np.zeros((MAXG + 1, MAXG + 1))
    for x in range(MAXG + 1):
        lpx = x * math.log(l1) - cmp._logfact[x]
        for y in range(MAXG + 1):
            lpy = y * math.log(l2) - cmp._logfact[y]
            inner = 1.0 + sum(math.exp(cmp._logfact[x] - cmp._logfact[k] - cmp._logfact[x - k] + cmp._logfact[y] - cmp._logfact[k] - cmp._logfact[y - k]
                                       + cmp._logfact[k] + k * lr) for k in range(1, min(x, y) + 1))
            P[x, y] = math.exp(-(l1 + l2 + l3) + lpx + lpy) * inner
    return P / P.sum()


def market_arrays(lam_h, lam_a, y_h, y_a, idx):
    n = len(idx)
    A = {k: np.zeros(n) for k in ('ll1x2', 'brier', 'correct', 'pH', 'over25', 'btts', 'pois_h', 'pois_a')}
    for j, i in enumerate(idx):
        P = bp_joint(lam_h[i], lam_a[i])
        g = np.arange(MAXG + 1)
        pH, pD, pA = np.tril(P, -1).sum(), np.trace(P), np.triu(P, 1).sum()          # rows = home goals
        hg, ag = int(y_h[i]), int(y_a[i])
        o = 0 if hg > ag else (1 if hg == ag else 2)
        p = (pH, pD, pA)
        A['ll1x2'][j] = -math.log(max(p[o], 1e-12))
        A['brier'][j] = sum((p[c] - (1.0 if c == o else 0.0)) ** 2 for c in range(3))
        A['correct'][j] = float(int(np.argmax(p)) == o)
        A['pH'][j] = pH
        A['over25'][j] = P[(g[:, None] + g[None, :]) >= 3].sum()
        A['btts'][j] = P[1:, 1:].sum()
        A['pois_h'][j] = -(hg * math.log(max(lam_h[i], 1e-9)) - lam_h[i] - cmp._logfact[min(hg, MAXG)])
        A['pois_a'][j] = -(ag * math.log(max(lam_a[i], 1e-9)) - lam_a[i] - cmp._logfact[min(ag, MAXG)])
    return A


def bin_ll(p, y):
    p = np.clip(p, 1e-12, 1 - 1e-12)
    return -(y * np.log(p) + (1 - y) * np.log(1 - p))


def ece5(p, y):
    order = np.argsort(p)
    return float(sum(len(c) / len(p) * abs(p[c].mean() - y[c].mean()) for c in np.array_split(order, 5)))


def boot_ci(d, resamples=2000, seed=103):
    rng = np.random.default_rng(seed)
    n = len(d)
    m = np.array([d[rng.integers(0, n, n)].mean() for _ in range(resamples)])
    return float(np.percentile(m, 2.5)), float(np.percentile(m, 97.5))


def cmp_pair(a, b):
    d = b - a                                                # variant - base, negative = variant better
    return {'base': float(a.mean()), 'variant': float(b.mean()), 'delta': float(d.mean()), 'ci95': boot_ci(d), 'variant_better_share': float((d < 0).mean())}


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--th-matches', required=True)
    ap.add_argument('--out', required=True)
    a = ap.parse_args()
    t0 = time.perf_counter()
    raw_rows = cmp.load_dataset(DATASET, 'BASE')
    # the pipeline's raw rows do not carry the team ids: take them from the dataset CSV (same match_id order check)
    with open(DATASET, newline='', encoding='utf-8') as f:
        ids = {r['match_id']: r for r in csv.DictReader(f)}
    for r in raw_rows:
        src = ids[str(r['match_id'])]
        r['home_team_id'], r['away_team_id'] = src['home_team_id'], src['away_team_id']
    X, y_h, y_a, season = cmp.build_matrix(raw_rows)
    train, test = np.isin(season, list(cmp.TRAIN_SEASONS)), np.isin(season, list(cmp.TEST_SEASONS))
    t_load = time.perf_counter() - t0

    kinfo = estimate_k([r for r, m in zip(raw_rows, train) if m])
    k = kinfo['k']
    hist, keys = load_th(a.th_matches)
    vc = venue_columns(raw_rows, hist, keys, k)
    V = np.array([[np.nan if c[f] is None else c[f] for f in NEW_FEATS] for c in vc])
    Xv = np.hstack([X, V])

    lam_b = cmp.fit_and_predict(X, y_h, y_a, train, test)
    lam_v = cmp.fit_and_predict(Xv, y_h, y_a, train, test)
    idx = np.where(test)[0]
    A, B = market_arrays(*lam_b, y_h, y_a, idx), market_arrays(*lam_v, y_h, y_a, idx)
    over, btts = ((y_h[idx] + y_a[idx]) >= 3).astype(float), ((y_h[idx] > 0) & (y_a[idx] > 0)).astype(float)
    home_win = (y_h[idx] > y_a[idx]).astype(float)

    res = {'n_train': int(train.sum()), 'n_test': int(test.sum()), 'k_estimation': kinfo,
           'weights_at_n': {str(n): (0.0 if math.isinf(k) else n / (n + k)) for n in (1, 3, 5, 10)},
           'venue_count_test': {'home_mean_n': float(np.mean([vc[i]['hn'] for i in idx])), 'away_mean_n': float(np.mean([vc[i]['an'] for i in idx])),
                                'share_n_lt5_home': float(np.mean([vc[i]['hn'] < 5 for i in idx])), 'share_n_lt5_away': float(np.mean([vc[i]['an'] < 5 for i in idx]))},
           'missing_new_feats_test': {f: float(np.isnan(V[idx, j]).mean()) for j, f in enumerate(NEW_FEATS)},
           'metrics': {}, 'calibration': {}, 'subgroups': {}}
    res['metrics']['1x2_logloss'] = cmp_pair(A['ll1x2'], B['ll1x2'])
    res['metrics']['1x2_brier'] = cmp_pair(A['brier'], B['brier'])
    res['metrics']['1x2_accuracy'] = {'base': float(A['correct'].mean()), 'variant': float(B['correct'].mean())}
    res['metrics']['poisson_logloss_home_goals'] = cmp_pair(A['pois_h'], B['pois_h'])
    res['metrics']['poisson_logloss_away_goals'] = cmp_pair(A['pois_a'], B['pois_a'])
    for name, key, y in (('over25', 'over25', over), ('btts', 'btts', btts)):
        res['metrics'][f'{name}_logloss'] = cmp_pair(bin_ll(A[key], y), bin_ll(B[key], y))
        res['metrics'][f'{name}_brier'] = cmp_pair((np.clip(A[key], 1e-12, 1 - 1e-12) - y) ** 2, (np.clip(B[key], 1e-12, 1 - 1e-12) - y) ** 2)
    for name, key, y in (('home_win', 'pH', home_win), ('over25', 'over25', over), ('btts', 'btts', btts)):
        res['calibration'][name] = {'obs_rate': float(y.mean()), 'base': {'mean_pred': float(A[key].mean()), 'ece5': ece5(A[key], y)},
                                    'variant': {'mean_pred': float(B[key].mean()), 'ece5': ece5(B[key], y)}}
    res['mean_lambda'] = {'obs_home': float(y_h[idx].mean()), 'obs_away': float(y_a[idx].mean()), 'base_home': float(lam_b[0][idx].mean()),
                          'base_away': float(lam_b[1][idx].mean()), 'variant_home': float(lam_v[0][idx].mean()), 'variant_away': float(lam_v[1][idx].mean())}

    # divergence between the venue record and the general record (threshold from TRAINING rows only)
    def divergence(i):
        c, r = vc[i], raw_rows[i]
        d = 0.0
        if c['hn'] >= 3 and r['core_recent_home_avg_goals_for'] is not None:
            d += abs(c['raw_h_gf'] - r['core_recent_home_avg_goals_for'])
        if c['an'] >= 3 and r['core_recent_away_avg_goals_for'] is not None:
            d += abs(c['raw_a_gf'] - r['core_recent_away_avg_goals_for'])
        return d
    thr = float(np.percentile([divergence(i) for i in np.where(train)[0]], 75))
    hi = np.array([divergence(i) >= thr for i in idx])
    res['subgroups']['divergence_threshold_train_p75'] = thr
    for label, m in (('high_divergence', hi), ('low_divergence', ~hi)):
        res['subgroups'][label] = {'n': int(m.sum()), '1x2_logloss': cmp_pair(A['ll1x2'][m], B['ll1x2'][m]),
                                   'poisson_home': cmp_pair(A['pois_h'][m], B['pois_h'][m]), 'poisson_away': cmp_pair(A['pois_a'][m], B['pois_a'][m])}
    lown = np.array([min(vc[i]['hn'], vc[i]['an']) < 5 for i in idx])
    res['subgroups']['venue_n_lt5_either_team'] = {'n': int(lown.sum()), '1x2_logloss': cmp_pair(A['ll1x2'][lown], B['ll1x2'][lown])}
    res['seconds'] = {'dataset_load': round(t_load, 1), 'total': round(time.perf_counter() - t0, 1)}
    with open(a.out, 'w', encoding='utf-8') as f:
        json.dump(res, f, indent=1)
    print(json.dumps({'k': k if not math.isinf(k) else 'inf', 'tau2': kinfo['tau2'], 'seconds': res['seconds']}))


if __name__ == '__main__':
    main()
