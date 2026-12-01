import sys, os, json, math, datetime, io
sys.stdout.reconfigure(encoding="utf-8")
import numpy as np
import pandas as pd
import openpyxl

XLSX = sys.argv[1] if len(sys.argv) > 1 else r"..\..\dataset.xlsx"
OUT = os.path.join(os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__)))), "src", "rules")

def to_num(v):
    if v is None:
        return None
    if isinstance(v, (int, float)):
        return float(v)
    s = str(v).strip().replace("\u00a0", "").replace(" ", "").replace(",", ".")
    if s in ("", "-", "—"):
        return None
    try:
        return float(s)
    except ValueError:
        return None

def parse_date(v):
    if v is None or v == "":
        return None
    if isinstance(v, datetime.datetime):
        return v.date()
    if isinstance(v, datetime.date):
        return v
    s = str(v).strip()
    for fmt in ("%Y-%m-%d", "%d.%m.%Y", "%d.%m.%y", "%Y/%m/%d", "%d/%m/%Y"):
        try:
            return datetime.datetime.strptime(s, fmt).date()
        except ValueError:
            pass
    return None

def norm_name(v):
    if v is None:
        return ""
    s = str(v).strip().lower().replace("ё", "е")
    return " ".join(s.split())

wb = openpyxl.load_workbook(XLSX, read_only=True, data_only=True)

# ---------------------------------------------------------------- registry
reg_names = {}
ws = wb["Реестр"]
it = ws.iter_rows(values_only=True)
next(it)
for r in it:
    inv, name = to_num(r[0]), r[2]
    if inv is not None and name:
        reg_names.setdefault(norm_name(name), int(inv))

# ---------------------------------------------------------------- milk tests
tests = []
ws = wb["Контрольные дойки"]
it = ws.iter_rows(values_only=True)
next(it)
for r in it:
    animal, date, milk, fat, protein, scc, dim = r[:7]
    d, m = parse_date(date), to_num(milk)
    a = to_num(animal)
    if a is None or d is None or m is None:
        continue
    tests.append({"animal": int(a), "date": d, "milk": m, "scc": to_num(scc), "dim": to_num(dim)})
df = pd.DataFrame(tests).sort_values(["animal", "date"]).drop_duplicates(["animal", "date"], keep="last").reset_index(drop=True)
print("tests:", len(df), "animals:", df.animal.nunique())

# ---------------------------------------------------------------- mastitis cases
cases = []
ws = wb["Ветжурнал"]
it = ws.iter_rows(values_only=True)
next(it)
for r in it:
    date, animal, diag = r[0], r[1], r[2]
    d = parse_date(date)
    if d is None or not diag or "мастит" not in str(diag).lower():
        continue
    a = to_num(animal)
    if a is None:
        a = reg_names.get(norm_name(animal))
    if a is None:
        continue
    cases.append({"animal": int(a), "date": d})
cases_df = pd.DataFrame(cases).drop_duplicates()
print("mastitis cases matched:", len(cases_df), "animals:", cases_df.animal.nunique())

# ---------------------------------------------------------------- risk table
df = df.sort_values(["animal", "date"]).reset_index(drop=True)
by_animal = {a: g[["date"]].values.flatten() for a, g in cases_df.groupby("animal")}
def mastitis_within(animal, start, days=45):
    arr = by_animal.get(animal)
    if arr is None or len(arr) == 0:
        return 0
    for c in arr:
        delta = (c - start).days
        if 0 < delta <= days:
            return 1
    return 0

mask = df.scc.notna()
df["mastitis45"] = [
    mastitis_within(int(a), d) if ok else 0
    for a, d, ok in zip(df.animal, df.date, mask)
]
print("tests with SCC:", int(mask.sum()), "mastitis within 45d:", int(df.mastitis45.sum()))

bands = [(0, 399, "<400"), (400, 799, "400-799"), (800, 1499, "800-1499"), (1500, 10**9, ">=1500")]
risk = []
for lo, hi, label in bands:
    sub = df[mask & (df.scc >= lo) & (df.scc <= hi)]
    if len(sub) == 0:
        continue
    rate = float(sub.mastitis45.mean())
    risk.append({"label": label, "from": lo, "to": None if hi > 10**8 else hi,
                 "tests": int(len(sub)), "cases": int(sub.mastitis45.sum()),
                 "rate": round(rate, 4)})
    print(f"  {label:9s} n={len(sub):5d} cases={int(sub.mastitis45.sum()):4d} rate={rate*100:.1f}%")

# ---------------------------------------------------------------- model
d = df.copy()
d["prev_milk"] = d.groupby("animal")["milk"].shift(1)
d["prev_date"] = d.groupby("animal")["date"].shift(1)
d["prev_dim"] = d.groupby("animal")["dim"].shift(1)
d = d[d.prev_milk.notna()].copy()
d["gap"] = (pd.to_datetime(d.date) - pd.to_datetime(d.prev_date)).dt.days
d = d[(d.gap > 0) & (d.gap < 250)]
d["dim"] = d.dim.fillna(d.prev_dim + d.gap)
d = d[d.dim.notna() & (d.dim > 0) & (d.dim < 700)]
# a new lactation resets DIM: the previous test belongs to another curve
d = d[(d.prev_dim.isna()) | (d.dim > d.prev_dim)]
d = d[d.gap <= 120]
d = d[(d.milk >= 2) & (d.milk <= 70) & (d.prev_milk >= 2) & (d.prev_milk <= 70)]
d["log_prev"] = np.log(d.prev_milk)
print("model rows:", len(d), "animals:", d.animal.nunique())

def design(frame, cubic=False):
    dim = frame.dim.values / 100.0
    cols = [np.ones(len(frame)), frame.log_prev.values, dim, dim ** 2]
    if cubic:
        cols.append(dim ** 3)
    cols.append((frame.gap.values / 30.0))
    return np.column_stack(cols)

cut = datetime.date(2026, 1, 1)
train = d.date < cut
if (~train).sum() < 500:
    dates = np.sort(d.date.unique())
    cut = dates[int(len(dates) * 0.8)]
    train = d.date < cut
print("cut:", cut, "train:", int(train.sum()), "test:", int((~train).sum()))

def fit_eval(cubic):
    X = design(d, cubic)
    Xtr, Xte = X[train.values], X[~train.values]
    ytr, yte = d.milk.values[train.values], d.milk.values[~train.values]
    beta, *_ = np.linalg.lstsq(Xtr, ytr, rcond=None)
    pred = Xte @ beta
    err = pred - yte
    return beta, {
        "mae": float(np.mean(np.abs(err))),
        "mape": float(np.mean(np.abs(err) / yte) * 100),
        "rmse": float(math.sqrt(np.mean(err ** 2))),
    }, (pred, yte, d[~train].prev_milk.values)

beta_q, m_q, _ = fit_eval(False)
beta_c, m_c, (pred, yte, prev) = fit_eval(True)
print("quadratic:", {k: round(v, 2) for k, v in m_q.items()})
print("cubic    :", {k: round(v, 2) for k, v in m_c.items()})
naive_mae = float(np.mean(np.abs(prev - yte)))
naive_mape = float(np.mean(np.abs(prev - yte) / yte) * 100)
print(f"naive prev: MAE {naive_mae:.2f} MAPE {naive_mape:.1f}%")

use_cubic = m_c["mae"] < m_q["mae"] - 0.02
beta = beta_c if use_cubic else beta_q
metrics = m_c if use_cubic else m_q

# ---------------------------------------------------------------- export
forecast = {
    "version": 1,
    "target": "milk_kg at a control test",
    "formula": "milk = b0 + b1*ln(prev_milk) + b2*(dim/100) + b3*(dim/100)^2 [+ b4*(dim/100)^3] + b5*(gap/30)",
    "features": (["1", "ln_prev_milk", "dim_100", "dim_100_sq", "dim_100_cube", "gap_30"] if use_cubic
                 else ["1", "ln_prev_milk", "dim_100", "dim_100_sq", "gap_30"]),
    "coefficients": [round(float(b), 6) for b in beta],
    "clip": {"min": 3.0, "max": 45.0},
    "fallback_gap_days": 30,
    "trained_on": {
        "tests": int(len(d)),
        "animals": int(d.animal.nunique()),
        "period": [str(d.date.min()), str(d.date.max())],
        "cutoff": str(cut),
    },
    "metrics": {
        "mae": round(metrics["mae"], 2),
        "mape": round(metrics["mape"], 1),
        "rmse": round(metrics["rmse"], 2),
        "baseline_prev_mae": round(naive_mae, 2),
        "baseline_prev_mape": round(naive_mape, 1),
    },
    "note": "Одношаговый прогноз следующей контрольной дойки по предыдущей; считается локально в PHP.",
}
risk_doc = {
    "version": 1,
    "definition": "P(запись о мастите в течение 45 дней после контрольной дойки)",
    "trained_on": {"tests": int(mask.sum()), "cases": int(df.mastitis45.sum()),
                   "period": [str(df.date.min()), str(df.date.max())]},
    "bands": risk,
}
for name, doc in (("milk_forecast.json", forecast), ("mastitis_risk.json", risk_doc)):
    io.open(OUT + "\\" + name, "w", encoding="utf-8", newline="\n").write(
        json.dumps(doc, ensure_ascii=False, indent=2) + "\n")
    print("written", name)
print(json.dumps(forecast["metrics"], ensure_ascii=False))
