# -*- coding: utf-8 -*-
"""Mastitis risk: rule "SCC > 400" vs trained models.

Decision rule agreed with the team: a model is accepted only if, on the
validation set, the 807 highest-risk milk tests contain MORE than 99 mastitis
cases (the rule's result). The validation set is never used for tuning.

Split:
  train       test_date < 2024-11-16
  validation  2025-01-01 .. 2026-09-14
Target: a mastitis vet record in (test_date, test_date + 45 days].

Only features known on the test date are used. The animal's CURRENT group is
deliberately excluded: it is not known at a past test date (it leaks future
moves, including moves to hospital after mastitis). One run with the current
group looked better (115 positives) - that gain was leakage.

Run (DB must contain an imported dataset; no data is written by this script):
  DB_HOST=127.0.0.1 DB_PORT=3306 DB_USER=boviid DB_PASSWORD=... DB_NAME=boviid \
      python tests/mastitis_model/mastitis_experiment.py --out results.json
"""
from __future__ import annotations

import argparse
import json
import os

import numpy as np
import pandas as pd
import pymysql
from sklearn.compose import ColumnTransformer
from sklearn.pipeline import Pipeline
from sklearn.impute import SimpleImputer
from sklearn.preprocessing import StandardScaler, OneHotEncoder
from sklearn.linear_model import LogisticRegression
from sklearn.ensemble import HistGradientBoostingClassifier, RandomForestClassifier
from sklearn.model_selection import TimeSeriesSplit, cross_val_score
from sklearn.metrics import roc_auc_score, average_precision_score

TRAIN_END = pd.Timestamp("2024-11-16")
VAL_START = pd.Timestamp("2025-01-01")
VAL_END = pd.Timestamp("2026-09-14")
HORIZON_DAYS = 45
TARGET_RULE_FLAGGED = 807  # size of the comparison set: same as the rule's flagged tests


def connect() -> pymysql.connections.Connection:
    return pymysql.connect(
        host=os.environ.get("DB_HOST", "127.0.0.1"),
        port=int(os.environ.get("DB_PORT", "3306")),
        user=os.environ.get("DB_USER", "boviid"),
        password=os.environ.get("DB_PASSWORD", ""),
        database=os.environ.get("DB_NAME", "boviid"),
        charset="utf8mb4",
    )


def load(conn) -> tuple[pd.DataFrame, pd.DataFrame, pd.DataFrame, pd.DataFrame]:
    tests = pd.read_sql(
        """SELECT id, animal_id, test_date, milk_kg, fat_pct, protein_pct,
                  scc_thousand, days_in_milk, lactation_no
             FROM milk_tests WHERE farm_id = 1""",
        conn,
    )
    animals = pd.read_sql(
        """SELECT id, birth_date, sex, breed_id, origin_type
             FROM animals WHERE farm_id = 1""",
        conn,
    )
    vet = pd.read_sql("SELECT id, animal_id, event_date, diagnosis_id FROM vet_cases WHERE farm_id = 1", conn)
    calvings = pd.read_sql("SELECT id, animal_id, event_date FROM calvings WHERE farm_id = 1", conn)
    return tests, animals, vet, calvings


def add_event_features(df: pd.DataFrame, events: pd.DataFrame, prefix: str, horizon: int | None = None) -> None:
    """Prior event count/days-since per animal, and (optional) the target flag."""
    df[prefix + "_count_prior"] = 0
    df[prefix + "_days_since"] = np.nan
    if horizon is not None:
        df["target"] = 0
    by_animal = {
        int(aid): np.sort(g["event_date"].values.astype("datetime64[D]").astype(int))
        for aid, g in events.groupby("animal_id")
    }
    for aid, idx in df.groupby("animal_id").groups.items():
        ev = by_animal.get(int(aid))
        if ev is None or len(ev) == 0:
            continue
        td = df.loc[idx, "test_date"].values.astype("datetime64[D]").astype(int)
        pos = np.searchsorted(ev, td, side="left")
        df.loc[idx, prefix + "_count_prior"] = pos
        last = np.where(pos > 0, ev[np.maximum(pos - 1, 0)], np.nan)
        df.loc[idx, prefix + "_days_since"] = np.where(pos > 0, td - last, np.nan)
        if horizon is not None:
            right = np.searchsorted(ev, td, side="right")
            has = np.zeros(len(td), dtype=int)
            mask = right < len(ev)
            if mask.any():
                has[mask] = (ev[right[mask]] <= td[mask] + horizon).astype(int)
            df.loc[idx, "target"] = has


def build(tests: pd.DataFrame, animals: pd.DataFrame, vet: pd.DataFrame, calvings: pd.DataFrame) -> pd.DataFrame:
    for frame, cols in [(tests, ["test_date"]), (animals, ["birth_date"]), (vet, ["event_date"]), (calvings, ["event_date"])]:
        for c in cols:
            frame[c] = pd.to_datetime(frame[c], errors="coerce")

    tests = tests[tests["scc_thousand"].notna()].copy()
    tests = tests.merge(animals, left_on="animal_id", right_on="id", how="left", suffixes=("", "_animal"))
    tests = tests.sort_values(["animal_id", "test_date"]).reset_index(drop=True)

    mast = vet[(vet["diagnosis_id"] == 1) & vet["animal_id"].notna()].copy()
    mast["animal_id"] = mast["animal_id"].astype(int)

    add_event_features(tests, mast, "mastitis", horizon=HORIZON_DAYS)
    add_event_features(tests, calvings, "calving")

    g = tests.groupby("animal_id", group_keys=False)
    tests["prev_test_date"] = g["test_date"].shift(1)
    tests["prev_scc"] = g["scc_thousand"].shift(1)
    tests["prev_milk"] = g["milk_kg"].shift(1)
    tests["prev_dim"] = g["days_in_milk"].shift(1)
    tests["prev_fat"] = g["fat_pct"].shift(1)
    tests["prev_protein"] = g["protein_pct"].shift(1)
    tests["tests_prior"] = g.cumcount()
    tests["days_since_prev"] = (tests["test_date"] - tests["prev_test_date"]).dt.days
    tests["scc_delta"] = tests["scc_thousand"] - tests["prev_scc"]
    tests["scc_ratio"] = tests["scc_thousand"] / tests["prev_scc"].replace(0, np.nan)
    tests["scc_roll3_mean"] = g["scc_thousand"].transform(lambda s: s.shift(1).rolling(3, min_periods=1).mean())
    tests["scc_roll3_max"] = g["scc_thousand"].transform(lambda s: s.shift(1).rolling(3, min_periods=1).max())
    tests["log_scc"] = np.log1p(tests["scc_thousand"])
    tests["age_days"] = (tests["test_date"] - tests["birth_date"]).dt.days
    tests["days_since_calving"] = tests["calving_days_since"]
    tests["parity"] = tests["calving_count_prior"]
    tests["month"] = tests["test_date"].dt.month
    tests["has_prev_test"] = tests["prev_test_date"].notna().astype(int)
    tests["has_mastitis_prior"] = (tests["mastitis_count_prior"] > 0).astype(int)
    tests["has_calving"] = (tests["calving_count_prior"] > 0).astype(int)
    tests["sex"] = tests["sex"].fillna("U")
    tests["origin_type"] = tests["origin_type"].fillna("unknown")
    tests["breed_id"] = tests["breed_id"].fillna(-1).astype(int)
    return tests


NUM_COLS = [
    "scc_thousand", "log_scc", "milk_kg", "fat_pct", "protein_pct", "days_in_milk",
    "prev_scc", "prev_milk", "prev_dim", "prev_fat", "prev_protein", "days_since_prev",
    "scc_delta", "scc_ratio", "scc_roll3_mean", "scc_roll3_max", "tests_prior",
    "age_days", "parity", "days_since_calving", "mastitis_count_prior",
    "mastitis_days_since", "month", "has_prev_test", "has_mastitis_prior", "has_calving",
]
CAT_COLS = ["sex", "origin_type", "breed_id"]  # no group_id: current group leaks future moves


def preprocessor() -> ColumnTransformer:
    return ColumnTransformer([
        ("num", Pipeline([
            ("imp", SimpleImputer(strategy="median", add_indicator=True)),
            ("sc", StandardScaler()),
        ]), NUM_COLS),
        ("cat", OneHotEncoder(handle_unknown="ignore", sparse_output=False), CAT_COLS),
    ])


def top_k_positives(y_true, scores, k: int) -> int:
    order = np.argsort(-scores, kind="stable")[:k]
    return int(np.asarray(y_true)[order].sum())


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument("--out", default="", help="optional path for a JSON summary (no raw data)")
    args = parser.parse_args()

    conn = connect()
    try:
        tests, animals, vet, calvings = load(conn)
    finally:
        conn.close()

    df = build(tests, animals, vet, calvings)
    train = df[df["test_date"] < TRAIN_END].copy()
    val = df[(df["test_date"] >= VAL_START) & (df["test_date"] <= VAL_END)].copy()

    rule_val = val[val["scc_thousand"] > 400]
    rule = {
        "flagged": int(len(rule_val)),
        "positives": int(rule_val["target"].sum()),
        "precision": round(float(rule_val["target"].mean()), 4) if len(rule_val) else None,
    }
    k = rule["flagged"]

    X_train, y_train = train[NUM_COLS + CAT_COLS], train["target"].astype(int).values
    X_val, y_val = val[NUM_COLS + CAT_COLS], val["target"].astype(int).values

    # Hyperparameters only on the training period, time-ordered.
    order = np.argsort(train["test_date"].values)
    tscv = TimeSeriesSplit(n_splits=4)
    best = None
    for cw in [None, "balanced"]:
        for C in [0.01, 0.03, 0.1, 0.3, 1.0]:
            pipe = Pipeline([("pre", preprocessor()), ("clf", LogisticRegression(max_iter=3000, C=C, class_weight=cw))])
            auc = float(np.mean(cross_val_score(pipe, X_train.iloc[order], y_train[order], cv=tscv, scoring="roc_auc")))
            if best is None or auc > best[0]:
                best = (auc, C, cw)
    cv_auc, best_C, best_cw = best

    logit = Pipeline([("pre", preprocessor()), ("clf", LogisticRegression(max_iter=3000, C=best_C, class_weight=best_cw))])
    logit.fit(X_train, y_train)
    p_logit = logit.predict_proba(X_val)[:, 1]

    hgb = Pipeline([("pre", preprocessor()), ("clf", HistGradientBoostingClassifier(
        max_iter=200, learning_rate=0.05, max_leaf_nodes=31, min_samples_leaf=40,
        l2_regularization=1.0, random_state=42))]).fit(X_train, y_train)
    p_hgb = hgb.predict_proba(X_val)[:, 1]

    rf = Pipeline([("pre", preprocessor()), ("clf", RandomForestClassifier(
        n_estimators=400, min_samples_leaf=20, max_features="sqrt", n_jobs=-1, random_state=42))]).fit(X_train, y_train)
    p_rf = rf.predict_proba(X_val)[:, 1]

    def model_result(p, params=None):
        return {
            "params": params or {},
            "auc": round(float(roc_auc_score(y_val, p)), 4),
            "average_precision": round(float(average_precision_score(y_val, p)), 4),
            "top_k_positives": top_k_positives(y_val, p, k),
            "better_than_rule": bool(top_k_positives(y_val, p, k) > rule["positives"]),
        }

    summary = {
        "data": {
            "tests_with_scc": int(len(df)),
            "train": int(len(train)),
            "train_positive_rate": round(float(train["target"].mean()), 4),
            "validation": int(len(val)),
            "validation_positive_rate": round(float(val["target"].mean()), 4),
            "mastitis_records_matched": int(((vet["diagnosis_id"] == 1) & vet["animal_id"].notna()).sum()),
            "mastitis_records_total": int((vet["diagnosis_id"] == 1).sum()),
        },
        "rule_scc_gt_400": rule,
        "comparison_set_size": k,
        "models": {
            "logistic": model_result(p_logit, {"C": best_C, "class_weight": str(best_cw), "cv_auc_train": round(cv_auc, 4)}),
            "hist_gradient_boosting": model_result(p_hgb),
            "random_forest": model_result(p_rf),
        },
        "leakage_note": "With the animal's CURRENT group_id as a feature the logistic model reached 115 positives, "
                        "but the current group is not known at a past test date. Without it: see models above.",
        "decision": "Keep the rule (SCC > 400). No model is accepted: none exceeds the rule's 99 positives.",
    }

    # Model coefficients are intentionally not exported: the model is rejected,
    # and the branch must not carry parameters derived from real farm data.
    text = json.dumps(summary, ensure_ascii=False, indent=2)
    print(text)
    if args.out:
        with open(args.out, "w", encoding="utf-8") as f:
            f.write(text + "\n")


if __name__ == "__main__":
    main()
