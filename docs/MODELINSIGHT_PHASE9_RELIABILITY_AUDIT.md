# ModelInsight Phase 9A — Model Reliability Audit

**Scope:** focused, read-only review of ML training, preprocessing, evaluation, inference, model artifact loading/handling, and training/prediction error handling. No ML/training code was changed in Phase 9A; fixes are recommended for Phase 9B. No new dependencies. Organization isolation and security posture were not weakened. `docs/MODELINSIGHT_AUDIT.md` was not modified.

**Files inspected (relevant only):**
- `services/ml/app/training.py`
- `services/ml/app/main.py`
- `services/ml/app/config.py`
- `services/ml/requirements.txt`
- `apps/api/app/Services/MlJobService.php`
- `apps/api/app/Services/MlPredictionService.php`
- `apps/api/app/Http/Controllers/Api/PredictionController.php`
- `apps/api/app/Http/Controllers/Api/ProjectController.php`
- `services/ml/tests/test_training.py` (behavior reference)

## What is already done well (verified, not findings)

- **No preprocessing leakage:** `SimpleImputer`, `StandardScaler`, `OneHotEncoder`, and categorical string conversion are inside the scikit-learn `Pipeline` and fit on `X_train` only (`training.py` `_create_estimator`/pipeline `fit(X_train, y_train)` lines ~179-208). Train/test split uses `random_state=42`.
- **Target handling:** target is removed from features; target cannot be requested as a feature (`prepare_dataset` lines ~300-315, ~389-390); targets are never imputed; rows with missing target are dropped (`_normalize_missing`, `_convert_column`, `prepare_dataset` lines ~350-387); regression targets require finite numeric values (`train_model` lines ~110-116).
- **Invalid/infinite data rejected:** numeric conversion `pd.to_numeric(errors="raise")` + `np.isfinite` checks (`_convert_column` lines ~455-465); prediction rejects missing required features, non-numeric/infinite numeric cells, duplicate/empty headers, oversize input, and too many rows (`predict_frame` lines ~1227-1267, `read_prediction_csv` lines ~1186-1224); non-finite metric/output values become `null`, not misleading numbers (`_safe_float` lines ~1051-1056, `_json_scalar` lines ~1313-1322).
- **Correct problem-type handling:** `problem_type` ∈ {classification, regression}; estimator/problem-type compatibility enforced (`_create_estimator` lines ~1063-1117); prediction uses the **saved** `problem_type`, not output-value guessing (`PredictionController` `isUsableModel`, `model_metadata` `is_classifier`/`is_regressor`, `MlJobService::summary`); numeric and string classification labels are preserved as classes (test `test_numeric_classification_labels_remain_classification`); `predict_proba` only when supported and `classes_` are aligned (`predict_frame` lines ~1273-1299).
- **Safe artifact loading:** atomic `joblib.dump` + `os.replace`, temp cleanup (`training.py` lines ~246-264); `load_saved_model` rejects symlink, escapes via `resolve(strict=True)` + `parent == artifacts_root`, requires `*.joblib`, validates `Pipeline`, `modelforge_model_id`, complete `feature_names_in_`/`transformers_` schema (`training.py` lines ~1120-1183); Laravel `isUsableModel` requires `status=completed`, `artifact_path == id.joblib`, valid `problem_type`/`estimator`, `model_id` match, organization-scoped `findModel` (`PredictionController` lines ~357-397); `artifact_path` stripped from public output (`MlJobService::safeResult`).
- **Sensible small-dataset guards:** classification needs ≥2 classes, each class ≥2 rows, stratified split feasible (`train_model` lines ~142-156); regression needs ≥4 usable rows; non-finite/single-class test sets produce warnings + `null`, not fake metrics; `test_count < 10` warning; no fabricated feature importance.
- **Reproducibility:** `random_state=42` for split + tree/RF estimators; `OneHotEncoder(handle_unknown="ignore")`, `zero_division=0`, `n_estimators=100`, `max_iter=1000`; no `n_jobs` randomness; pinned deps (`scikit-learn==1.8.0`, `pandas==2.3.3`, `numpy==2.3.2`, `joblib==1.5.1`); `joblib.dump` + `os.replace`; `modelforge_model_id`.
- **Failure safety:** ML `TrainingError`→422, unexpected→500 with sanitized message; `train_model` only writes artifact on success; Laravel `MlJobService::submit` `catch(\Throwable)`→`fail(...'Training failed safely; retry is allowed.')`, checks dataset file + token, validates completed response, no permanent block (`failed`/`completed` don't block duplicates); `PredictionController::store` `markPredictionRunFailed`, `catch(\Throwable)`, failed runs not exportable; `MlPredictionService::decodeResponse` sanitized `MlPredictionException`; `_authorize_service` `hmac.compare_digest`, token-not-configured→503; prediction schema re-validated (`isValidFeatureSchema`); `PredictionRun` failure recorded.
- **Correct classification metrics:** accuracy, weighted + per-class precision/recall/F1, confusion matrix (rows=actual, cols=predicted, `zero_division=0`, `null` for undefined per-class), imbalance/small-test/no-prediction warnings; regression R², MAE, RMSE + residual analysis + negative-R²/systematic-bias warnings; explicit `metric_explanations`; `not causation`.

---

## Findings (prioritized)

### Critical
None found in the scoped ML training/prediction/artifact paths after review. The verified strengths above mitigate data leakage, artifact confusion, invalid-data, and failure-safety risks.

### High
None found in scope. Artifact `joblib` deserialization is safe **only because** artifacts are server-generated in a private `artifacts_dir` with strict path checks (see M-9); no untrusted artifact ingestion path was found.

---

### Medium

**M-1. Exact duplicate rows retained + random split can leak identical records into train and test; duplicate removal runs before normalization/conversion.**
- **Location:** `services/ml/app/training.py` `prepare_dataset` lines ~322-354 (`duplicate_handling` default `"keep"`, `working.duplicated(keep="first")`, `drop_duplicates`, called before `_normalize_missing`/`_convert_column`/missing-target removal); `train_model` `train_test_split` lines ~148-165.
- **Problem:** With default `duplicate_handling="keep"`, identical (features+target) rows can be randomly placed in both train and test, inflating held-out metrics. `remove_duplicates` drops only full-row exact duplicates detected *before* missing-value normalization/type conversion, so rows that become identical after `_normalize_missing`/`_convert_column` are not removed; feature-identical rows with different targets are not removed; no group/entity/time split. Code only *warns* (`duplicate_rows retained`, `_convert_column`-safe).
- **Impact:** Held-out metrics can be overstated; business predictions on genuinely new entities may underperform the reported evaluation. `remove_duplicates` gives a false sense of cleanliness.
- **Minimal fix:** Normalize missing + convert types first, then drop exact duplicates; for honest evaluation default exact-duplicate removal for train/test separation or assert no identical `(features,target)` spans both splits; support group/time-aware split keys; keep `keep` only with explicit warning. No algorithm change.

**M-2. Estimator selection conflates `model_name` with `params.estimator`; empty `estimator` not normalized.**
- **Location:** `services/ml/app/training.py` `_create_estimator` call site lines ~118-134 (`requested_estimator = params.get("estimator")`, `estimator_name = str(requested_estimator or model_name).strip().lower().replace(" ", "_")`, `if requested_estimator is None and estimator_name not in {known}: estimator_name = "random_forest"`).
- **Problem:** If `params.estimator` is absent **and** `model_name` normalizes to `decision_tree`, `random_forest`, `logistic_regression`, or `linear_regression`, that estimator is used instead of the intended default `random_forest`. The reset to `random_forest` only fires when `requested_estimator is None` **and** name is unknown; `requested_estimator=""` (empty string, not `None`, e.g. API `params.estimator: ""`) skips the reset and can raise `Unsupported estimator`. Laravel passes optional `params.estimator`, so direct callers without it are affected; current UI sends an explicit estimator.
- **Impact:** Unintended algorithm selection → different model + metrics + artifact; possible training failure. Hard to reproduce from `model_name`.
- **Minimal fix:** `estimator_name = str(params.get("estimator") or "random_forest").strip().lower().replace(" ", "_")` + alias map; **never inspect `model_name`**; treat `""`/`null` as missing; validate against `allowed_parameters`. No algorithm change.

**M-3. Target/proxy leakage not detected; only literal target-as-feature is blocked.**
- **Location:** `services/ml/app/training.py` `prepare_dataset` lines ~300-315, ~389-390 (`if target_column in requested_features: raise`); `_convert_column`.
- **Problem:** No check for a feature that is a copy/1-1 transform of target, a derived-after-outcome field, a perfect predictor, or a row key correlated with target. `_build_explainability` explicitly says "NOT proof of causation," but nothing prevents leakage.
- **Impact:** Inflated evaluation + unrealistic business predictions at inference when the leaky feature isn't available/reliable.
- **Minimal fix:** Add a leakage scan: reject/strongly warn on features identical to target or perfectly associated (numeric corr ±1 / categorical 1-1); flag post-outcome/ID-like names; require explicit user confirmation; document; keep target excluded. No algorithm change.

**M-4. Class imbalance not corrected; weighted metrics + `zero_division=0` can hide minority failure.**
- **Location:** `services/ml/app/training.py` `_create_estimator` lines ~1063-1117 (no `class_weight`; `LogisticRegression(max_iter=1000, ...)`, `RandomForest*(n_estimators=100, random_state=42, ...)`); `train_model` metrics lines ~212-218 (`*_weighted`, `zero_division=0`); `_classification_evaluation` lines ~865-957 (`average="weighted"`, imbalance warning, per-class `null`); `train_model` `stratify=target`.
- **Problem:** Stratified split preserves ratios but does not balance training; `class_weight` not exposed; weighted average + `zero_division=0` can make poor minority performance look acceptable; accuracy/weighted can be dominated by majority. Warnings are emitted but no correction.
- **Impact:** Minority-class recall/false negatives hidden; business decisions on rare-but-important classes unreliable.
- **Minimal fix:** Expose `class_weight` (`"balanced"` for classification); always report per-class + macro + minority recall + a majority-class baseline; keep weighted too; surface `zero_division` undefined as `null`, not `0`. No algorithm change required to at least report.

**M-5. Logistic regression convergence not checked; model saved despite `ConvergenceWarning`.**
- **Location:** `services/ml/app/training.py` `_create_estimator` `LogisticRegression(**{"max_iter": 1000, **params})` line ~1109; `pipeline.fit(X_train, y_train)` lines ~206-210; `max_iter` allowed 100-5000 line ~1084-1090.
- **Problem:** scikit-learn `ConvergenceWarning` is not captured/raised; no `n_iter_ >= max_iter` check; metrics computed and artifact saved anyway.
- **Impact:** Non-converged logistic model reported as `completed`; business predictions + metrics unreliable; no user warning.
- **Minimal fix:** After fit, inspect `model.n_iter_`; if `>= max_iter`, emit warning or `TrainingError`; surface convergence status in `evaluation.warnings`; optionally scale already applied. No algorithm change.

**M-6. Single 80/20 random holdout; no baseline / no cross-validation; `test_size` can exceed 20%.**
- **Location:** `services/ml/app/training.py` `train_model` lines ~148-165; `_build_evaluation` lines ~833-842 (`strategy="80/20"`, `test_fraction=0.2`, `test_size=test_rows`); `test_rows = max(ceil(len*0.2), class_counts.size)` / `max(2, ceil(len*0.2))`.
- **Problem:** Metrics rely on one small random split; `random_state=42` aids reproducibility but not robustness; no naive baseline; no CV; `test_fraction=0.2` reported while `test_size` can be `class_counts`-bumped or `2`. For tiny data, metrics are unstable (warned but not corrected).
- **Impact:** Reported performance may not generalize; single split can be lucky/unlucky; users may over-trust.
- **Minimal fix:** Offer k-fold CV (or repeated holdout) for stable estimates; add naive baseline (majority-class accuracy / mean-predictor R²/MAE); report actual `test_fraction`; keep 80/20 as fallback. No algorithm change.

**M-7. Type inference + numeric conversion + duplicate removal use the full dataset before split.**
- **Location:** `services/ml/app/training.py` `_inferred_column_type` lines ~445-452; `_convert_column` called over all rows `prepare_dataset` lines ~359-366; `_normalize_missing`; `drop_duplicates` before split; `_missing_strategy` `remove_rows` drops rows before split.
- **Problem:** Column numeric-vs-categorical inference, finite validation, numeric coercion, missing-row removal, and duplicate removal use test rows too. Fitted preprocessing (`SimpleImputer`/`StandardScaler`/`OneHotEncoder`) is **not** leaked (fit on `X_train` only), but schema selection and row filtering are not restricted to train. A numeric-looking test value can force a column numeric; conversion-invalid rows can be discarded globally.
- **Impact:** Minor preprocessing leakage; schema can depend on test; evaluation slightly optimistic. Not model-statistic leakage.
- **Minimal fix:** Infer/validate type on training subset only; perform split first, then fit all preprocessing on train; keep validation-only rejection separate. No algorithm change.

---

### Low

**L-1. Numeric classification targets converted to `float`; numeric-looking string class labels normalized to numbers.**
- **Location:** `services/ml/app/training.py` `_inferred_column_type` + `_convert_column` `prepare_dataset` (no forcing `categorical` for `problem_type=="classification"`; only regression target forced `numeric`, lines ~363-366); `_json_scalar`; `classes_`.
- **Problem:** Numeric `0/1` ints → `0.0/1.0`; string `"0"/"1"` classification targets inferred `numeric` → converted; predicted class representation may differ from original while `problem_type` stays `classification`. `1.0 == 1`, and `_label` stringifies, so metrics aren't wrong, but output representation can surprise.
- **Impact:** Class-label representation changes; downstream string matching on original label may fail. Not a correctness issue per `test_numeric_classification_labels_remain_classification`.
- **Minimal fix:** For `classification`, force target `column_type="categorical"` (string) unless explicitly numeric; preserve original label; document.

**L-2. Training CSV parsing lacks BOM/header normalization and explicit encoding; inconsistent with prediction.**
- **Location:** `services/ml/app/training.py` `read_dataset` lines ~54-76 (`pd.read_csv(stream)` no `encoding="utf-8-sig"`, no header `.strip()`, no `dtype=str`); `pd.read_excel`. Prediction `read_prediction_csv` lines ~1186-1224 (`utf-8-sig`, header strip, duplicate/empty checks).
- **Problem:** A training CSV with UTF-8 BOM, leading/trailing header whitespace, or numeric Excel header may produce `target_column not found` / mismatched schema; training is stricter-later but not normalized. Excel numeric headers become non-string `feature_names_in_`, risking schema/prediction mismatch.
- **Impact:** Training fails or schema mismatch on otherwise valid data; reproducibility.
- **Minimal fix:** `encoding="utf-8-sig"`; normalize header `str(...).replace("\ufeff","").strip()`; reject duplicate/empty headers; coerce feature names to `str`. No algorithm change.

**L-3. Orphan artifact on failed completion; no artifact cleanup for unusable jobs.**
- **Location:** `services/ml/app/training.py` `train_model` writes artifact lines ~246-264 then returns; `apps/api/app/Services/MlJobService.php` `submit` validates response then `fail` lines ~106-135, `fail` lines ~382-396. `_create_estimator` `params` filtering.
- **Problem:** ML writes `*.joblib` before Laravel validates response; if Laravel `fail`s (invalid response/DB/etc.) artifact remains on disk. Not used because `isUsableModel` requires `status=completed` + `artifact_path`, but disk clutter; no signed artifact. (`_create_estimator` rejects unsupported `params` keys, but `MlJobService::$mlParams` only strips business fields `business_objective`/`problem_type_reason`/`algorithm_reason`/`suggested_config`; current `ProjectController` filters `params`, and `algorithm`/`user_id` are not placed in `params`, so this is defense-in-depth, not currently exploitable; `load_saved_model` + `modelforge_model_id` + organization scope protect.)
- **Impact:** Disk usage; orphan artifacts; defense-in-depth gap. `algorithm`/`user_id` passed inside `params` would make ML training **fail safely**, not corrupt a model.
- **Minimal fix:** ML `DELETE /models/{id}` + Laravel cleanup on `fail`; `array_diff_key` strip `algorithm`,`user_id`,`organization_id`,`project_id`,`dataset_id`,`job_id`,`artifact_path` before sending `params`; optional artifact signature. No algorithm change.

**L-4. `_build_evaluation` `split.strategy="80/20"` + `test_fraction=0.2` not actual for stratified/small splits.** `training.py` lines ~148-165, ~833-842. **Impact:** Reporting accuracy. **Minimal fix:** `test_fraction = test_rows / total`; `strategy` reflects actual.

**L-5. `_build_evaluation` `y_train` parameter unused.** `training.py` `_build_evaluation` lines ~808-862. **Impact:** none functionally; minor clarity. **Minimal fix:** remove param. (Not a correctness issue; included for completeness.)

**L-6. No artifact schema-version / `modelforge` version pin inside artifact beyond `modelforge_model_id`.** `training.py` `setattr(pipeline,"modelforge_model_id",...)`, `load_saved_model`. **Impact:** across sklearn upgrades, pickle may not load; `ModelArtifactError`. Deps pinned. **Minimal fix:** store `sklearn_version`, `schema_version`, `problem_type`, `target`, `preparation` inside artifact; check on load. (`problem_type` currently stored on `MlJob.result`, not inside artifact; `model_metadata` uses `is_classifier`.)

---

## Summary

- **Critical:** 0. **High:** 0. **Medium:** 7. **Low:** 6.
- The pipeline already has strong preprocessing-leakage protection (fit on train only), safe missing/invalid handling, correct classification/regression split, saved `problem_type`, robust artifact loading, sanitized error handling, reproducibility (`random_state=42`), and pinned deps. Remaining risks are **evaluation honesty** (duplicate/group/time leakage, no baseline/CV, class imbalance, tiny test, convergence, proxy target leakage, `test_fraction`), **algorithm-selection correctness** (`model_name` fallback + empty `estimator`), **schema normalization** (training CSV/BOM/numeric headers + `params` filtering), **representation** (numeric classification target→float), and **artifact lifecycle** (orphan + no version/signature).
- **No ML reliability fixes implemented in Phase 9A.** Recommended minimal Phase 9B changes above; no new dependencies; no ML algorithm changes; preserve organization isolation.

**Layout change (Phase 9A, non-ML):** `apps/web/src/App.tsx` Overview `process-overview` training-section grid placement changed from a narrow right column to `w-full lg:col-span-2`, so **Submit training job** uses full available content width; `w-full` + existing responsive inner grids + `gap-6` spacing keep selected sections comfortable on desktop and smaller screens; existing functionality/routes/components unchanged. `npm run build` ✅, `npm run lint` ✅ (warnings only, no errors).
