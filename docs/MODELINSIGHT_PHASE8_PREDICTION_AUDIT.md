# ModelInsight Milestone 8A — Prediction Workflow Audit

**Audit only. No code changed.** `docs/MODELINSIGHT_AUDIT.md` unchanged. Scope limited to Prediction Studio, prediction routes/navigation, Laravel prediction API/services, model feature schema, `PredictionRun`, Python inference, result/history/detail/export UI, validation, permissions, organization scope, and relevant tests. No external AI, dependencies, ML changes, or comprehensive repository scan.

## Current workflow

1. `App.tsx` `activePage='predictions'` (`workspacePages['predictions']`, `process-overview` shortcuts; `view_models` required). Fetch organization `GET /organizations/{organization}/models`, `GET /organizations/{organization}/models/{modelId}`, `GET /organizations/{organization}/predictions`, `POST /organizations/{organization}/predictions`, `GET /organizations/{organization}/predictions/{predictionId}`, `GET .../export`.
2. `PredictionController::models` returns only completed, usable `MlJob(job_type=training)` in same organization; `isUsableModel` requires `status`, `result.status`, `model_id`, `artifact_path={id}.joblib`, classification/regression, estimator, target; `modelSummary` exposes IDs/name/algorithm/problem/target/metrics/evaluation/explainability/feature-importance/rows/project/dataset, no `artifact_path`; `model()` validates `feature_schema`; `MlPredictionService::modelMetadata` calls token-protected `GET /models/{id}`.
3. User selects model; sees algorithm/problem/target/trained, training/test counts, `feature_schema` (`name`, `number|category`), existing `ModelEvaluation`, `ModelExplainability`; can open Training Jobs via `model_id`. No per-feature examples/template is shown.
4. User uploads `.csv`, max **20 MB**, `accept`, optional name; `parseCsvPreview` (BOM strip, quoted CSV, max 7 preview rows); client checks at least header+row, trimmed required names, `predictionFileError`; backend rechecks CSV/extension/size/parse/duplicate columns/empty/max rows/model/permission. Extra columns allowed/preserved; `ignored_columns` returned but not prominently displayed. **No actual prediction preview before submission.**
5. `POST` creates `PredictionRun` `processing`, then `MlPredictionService::predict` sends original file to token-protected `POST /predict`. `read_prediction_csv` uses pandas; `load_saved_model` safely resolves `{model_id}.joblib`; `predict_frame` reorders required features, preserves **all original columns**, uses `SimpleImputer`/`OneHotEncoder` saved pipeline, emits numeric/category conversions, `prediction`, `probabilities`, `original`, `feature_schema`, `ignored_columns`, `input_columns`. `PredictionRun` completes with persisted `result`, `row_count`, timestamps, or `failed` + `error_message`.
6. `PredictionResults` shows `Report`, `Table`, `Chart`, `Analysis`; `original` + appended `prediction`, probabilities, original extra columns, run/model/target/input, counts, numeric summaries, distribution/highest/lowest, pagination, `N/A`-style formatting. `PredictionRun` history shows status/model/input/rows/timestamps. `show` returns saved result. `export` streams CSV `row,...original,prediction,probability_*`. No artifact/storage paths exposed.
7. Calls are **synchronous**; no queue/partial batch. `PredictionRun.status` `processing|completed|failed`. `MlPredictionException` maps 422/413/404/502/503; Python `PredictionError`→422, artifact errors safe. Failed `MlPredictionException` saves `failed`. Unexpected exceptions are not consistently converted (below).

## What already works

- **Model selection/usability:** completed+artifact+schema validated; no incomplete/failed model; saved fitted pipeline reused; no retraining; classification vs regression + probabilities preserved; schema restored. `PredictionWorkflowTest`, Python `test_model_metadata...`, `test_missing_features...`, `test_classification...`, `test_regression...`.
- **Traceability basis:** `model_id=ml_job_id`, `model_name`, `organization_id`, `ml_job`, `project_id/name`, `dataset_id/name`, `target_column`, `algorithm`, `problem_type`, `PredictionRun.id`, `user_id`, `input_filename`, `started/completed`, `result.metadata`, `original`, `ignored_columns`, `input_columns`, `training/test_rows`, `trained_at`.
- **Validation:** active membership + `OrganizationAccessService`; `view_models`, `run_predictions`, `view_prediction_history`; `PredictionRun` org scoped; `ml_job` org scoped; `model_id` org check; no cross-org model/history; `EnsureActiveUser`; `read_prediction_csv` duplicate/empty/max; `PredictionError`; numeric `to_numeric`, finite checks; invalid numeric vs missing; missing columns; safe `feature_schema`; no `artifact_path` output; `load_saved_model` artifact ID/symlink/root checks; `Content-Type`; generated export filename.
- **Feature preservation/inference:** `feature_schema`, `original`, `ignored_columns`, `input_columns`, order, `SimpleImputer`, `OneHotEncoder`, `StandardScaler`, saved `preprocessor`, no extra target use; original data not changed. Existing tests verify feature order, missing, extra, originals, probabilities, numeric classification/regression.
- **Batch output:** `fputcsv` quoting; `null`→empty; original values preserved; probabilities optional; `original` separators; `PredictionResults` table/charts no fabricated output; `row`; `PAGE_SIZE=25`; `N/A`; `PredictionRun` history + saved details + export. `original` retained.
- **Prediction-specific audit persistence:** `PredictionRun` exists, org/user/model/input/result/error/timestamps; no separate prediction audit needed for basic history.

## Critical / High / Medium gaps

### Critical

- **C1 — `view_models` users can be blocked by `view_prediction_history`.** `App.tsx` `useEffect` runs `Promise.all([models, predictions])`; `/predictions` requires `view_prediction_history`, while page needs only `view_models`, but history UI is permission-hidden. A custom/role-limited user may get rejected Promise and no models. Split conditional fetch/`Promise.allSettled`; load models independently. `App.tsx`, `PredictionController::history`.
- **C2 — numeric classification is treated as regression.** `PredictionResults.tsx` `predictionNumeric = numericPreds >= half`, no `metadata.problem_type==='regression'`; numeric class labels produce `prediction` numeric + average/min/max/sum/highest/lowest/numeric chart/histogram. Gate regression metrics on `problem_type`, preserve numeric class label output. `PredictionResults.tsx`, `PredictionController`, Python class output.
- **C3 — failed prediction can remain `processing`.** `PredictionController::store` catches only `MlPredictionException`, not unexpected `Throwable`; `PredictionRun::update` completed/failed isn't transactional; `MlPredictionService`/DB failures can leave `processing`, no `error_message`. Catch safe `Throwable`, mark `failed`, never claim success, ensure no partial `completed`; DB transaction appropriate; recover stale `processing`. `PredictionController`, `MlPredictionService`, `PredictionRun`.
- **C4 — CSV spreadsheet injection.** `fputcsv` safely quotes CSV but does not neutralize spreadsheet formulas (`=`, `+`, `-`, `@`, tab/CR variants) in original/prediction/class/probability/header cells. Export safe CSV + spreadsheet-safe cells; preserve values in DB. `PredictionController::export`, `App.exportPrediction`, `PredictionResults`.
- **C5 — business output does not clearly distinguish prediction vs actual.** `prediction` is appended; `original` may retain target/`actual`, no explicit `not actual/ground truth`, no optional actual validation/`predicted` naming. `PredictionResults`, `PredictionController`, `PredictionStudio`.

### High

- **H1 — feature schema is insufficient for confident CSV preparation.** Names + `number/category` only; no human label/description, `required`, numeric format/finite rules, categorical values/reference, `NaN`, `null`, missing policy, trimming/header case, BOM, extra-column policy, sample row, downloadable template. No wrong-type/missing-warning preview. `App.tsx`, `PredictionStudio`, `PredictionFeature`, `feature_schema`, `predict_frame`.
- **H2 — CSV header/parser mismatch.** Frontend `header.trim()` + checks vs backend pandas no `skipinitialspace`/`encoding='utf-8-sig'`; `parseCsvPreview` strips BOM. Preview can pass but backend fail. Header whitespace/BOM alignment + backend authority. `parseCsvPreview`, `read_prediction_csv`.
- **H3 — failure is all-or-nothing without actionable per-row/per-batch diagnostics.** One bad row rejects whole batch, no row-specific output/error CSV, `row` number guidance, no partial safe output. Safe `failed` run + clear counts/reasons + optional row diagnostics. `PredictionController`, `predict_frame`, `read_prediction_csv`.
- **H4 — `ignored_columns` is not clearly shown.** Stored and returned, not highlighted; users can't tell extra data preserved vs ignored vs conflict. Display extras + `original`. `PredictionResults`, `PredictionController`.
- **H5 — `PredictionResults` output collisions.** appended `prediction` overwrites original `prediction` in flat rows; `row` can collide; export can duplicate `prediction`/`row`; `probability_*` can collide. Stable reserved output names; preserve originals separately. `PredictionResults.tsx`, `PredictionController::export`, `PredictionRun`.
- **H6 — prediction history is minimal and unbounded.** `get()->map`, no search/filter/sort/status/model/dataset/date, pagination, `started_at`, duration, user, model/target/algorithm/problem/dataset; `PredictionResults` table paginated but history isn't. `PredictionController::history/runSummary`, `PredictionRun`, `App`.
- **H7 — traceability is incomplete.** IDs/model/project/dataset names exist on model, but run/history lacks `organization_id`, `mlJob`, `model_name` output in `PredictionResults`, `problem_type/algorithm/target`, dataset through model, `training job` link, `user`, `started`, `duration`; no dedicated prediction route. `runSummary`, `PredictionResults`, `PredictionRun`, `App`, `TrainingJobsWorkspace`.
- **H8 — `predictionNumeric` not authoritative.** `original` `prediction` etc numeric influences analysis; `problem_type` ignored. `PredictionResults`.
- **H9 — nontechnical explanation/uncertainty is insufficient.** no concise `what predicted`, `not actual`, `not causation`, `N/A`, missing/imputation explanation in results; regression has no uncertainty/interval; classification has probabilities but no confidence guidance; per-row `original`. `ModelExplainability` model-level exists but `PredictionResults` lacks context. `PredictionResults`, `PredictionStudio`.
- **H10 — no `view_prediction_history`-independent history UX.** separate `Prediction history` hidden if no permission; model data can still be usable; refresh uses `Promise.all`. `App`, `workspacePages`, `PredictionController`.

### Medium

- **M1 — `PredictionRun` type/API `problem_type/algorithm/target` not in `runSummary`.** `PredictionResults` gets these in `result.metadata`, but history does not. `PredictionController::runSummary`, frontend `PredictionRun`.
- **M2 — no `started_at` output.** persisted `started_at`, only `created/completed`; no duration. `PredictionRun`, `runSummary`.
- **M3 — no output `user_id`.** persisted `user_id`, not returned. `PredictionRun`, `runSummary`.
- **M4 — no prediction detail route.** inline `selectedPrediction`, no `/predictions/{id}`. `App`, `routes/api.php`.
- **M5 — `null`/missing/`Infinity` presentation inconsistency.** `_json_scalar` nulls NaN but doesn't sanitize `Infinity`; `PredictionController::export` `null→''`; `PredictionResults` blank. No universal `N/A`/`not provided`. `_json_scalar`, `PredictionController`, `PredictionResults`.
- **M6 — `original` extras vs `ignored` not in schema.** `ignored_columns`, no policy. `PredictionResults`.
- **M7 — no `not actual` and optional actual ground-truth reconciliation.** `PredictionResults` can't show predicted vs actual unless original target retained; no `actual` input; no validation error summary. `PredictionResults`, `PredictionController`.
- **M8 — regression/classification output hierarchy.** `PredictionResults` `predictionNumeric` heuristic; regression/classification `metadata` available but not fully used. `PredictionResults`.
- **M9 — `failed` result view/export incomplete.** `Prediction history` + `error_message`; `selectedPrediction` `failed`; no `processing` explanation/export safe failure. `App`, `PredictionController`.
- **M10 — CSV history not expanded; no explicit `Content-Length`.** generated filename safe; `PredictionController::export` uses Laravel `streamDownload` to set `Content-Disposition`; `Content-Type` set; `App` also sets `link.download`. `PredictionController::export`, `App.exportPrediction`.
- **M11 — no `role=alert`/`aria` full audit for prediction result regions.** partial `role=status/alert`; no separate `aria-live`; no explicit empty invalid `original`; `PredictionResults`. `App`.
- **M12 — `PredictionResults` `fmt`/aggregation `0` conventions.** `aggregate` returns 0 no values; numeric stats null; `N/A`; no `NaN`. `PredictionResults`.
- **M13 — `PredictionRun` `input_filename` original safe base name but not displayed `original`.** `basename`, not exported. `PredictionController`, `PredictionRun`.
- **M14 — no `PredictionRun` retention/delete/audit editing (not necessarily gap).** persistent history; no `view_prediction_history` output. no code change.

## Ranked improvements

1. **P1 permissions** C1/H10; independent model/history fetch.
2. **P1 inference safety** C3 + H3; no stuck/failed inconsistency; per-row diagnostics.
3. **P1 output correctness** C2/H8 + H5 + M5; regression-only numeric metrics; predicted vs actual; collision-safe outputs; `null`.
4. **P1 CSV safe** C4 + H2 + H4; schema/template/validation + safe export.
5. **P1 business clarity** C5/H9 + H1 + M1/M2; required schema + `not actual/not causation`.
6. **P1 traceability** H7; model→training→dataset→prediction; no artifact.
7. **P2 history** H6; pagination/filter/sort/status + `started/duration/user`.
8. **P2 navigation** M4; prediction route.
9. **P2 accessibility** M11.

## Exact files involved

- Frontend `apps/web/src/App.tsx` (`Prediction`, `PredictionRun`, `PredictionModel`, `PredictionFeature`, `PredictionRunDetails`, `PredictionStudio`, `selectPredictionFile`, `submitPrediction`, `refreshPredictionHistory`, `openPredictionRun`, `exportPrediction`, `useEffect`, `parseCsvPreview`, `workspacePages`, `process-overview`, `estimators`); `apps/web/src/PredictionResults.tsx` (`PredictionRow`, `PredictionRun`, `PredictionResultsPayload`, `predictionNumeric`, `original`, `PREDICTION_FIELD`, `ReportView`, `TableView`, `ChartView`, `AnalysisView`, `PAGE_SIZE`, `fmt`); `apps/web/src/ProcessOverview.tsx`; `apps/web/src/TrainingJobsWorkspace.tsx`; `apps/web/src/ModelEvaluation.tsx`; `apps/web/src/ModelExplainability.tsx`.
- API `apps/api/routes/api.php`; `apps/api/app/Http/Controllers/Api/PredictionController.php` (`models`, `model`, `history`, `store`, `show`, `export`, `authorizeOrganization`, `findModel`, `isUsableModel`, `isValidFeatureSchema`, `modelSummary`, `runSummary`); `apps/api/app/Services/MlPredictionService.php`; `apps/api/app/Services/OrganizationAccessService.php`; `apps/api/app/Models/PredictionRun.php`; `apps/api/app/Models/MlJob.php`; `apps/api/app/Models/Organization.php`; `apps/api/app/Models/Dataset.php`; `apps/api/app/Models/Project.php`; `apps/api/app/Models/User.php`; `apps/api/app/Http/Middleware/EnsureActiveUser.php`; `apps/api/database/migrations/2026_11_15_125000_create_prediction_runs_table.php`.
- ML `services/ml/app/main.py` (`/models/{id}`, `/predict`, `_authorize_service`, `PredictionError`, `ModelArtifact*`, `max_*`); `services/ml/app/training.py` (`load_saved_model`, `read_prediction_csv`, `predict_frame`, `_json_scalar`, `feature_schema`, saved `preprocessor`, `feature_names_in_`, `predict_proba`, `classes_`, `ModelArtifactNotFound`, `ModelArtifactError`); `services/ml/app/config.py` (`Settings`, `get_settings`, `max_upload_bytes`, `max_rows_per_job`, `artifacts_dir`, service token).
- Tests `apps/api/tests/Feature/PredictionWorkflowTest.php`; `services/ml/tests/test_training.py`; `apps/web` no dedicated prediction test runner currently.
- Optional `docs/MODELINSIGHT_AUDIT.md` reference only; no edits.

## Recommended implementation order

### Milestone 8B — prediction reliability, schema, clear output, traceability

1. **Permission-safe loading:** independent `/models`, `/predictions`; `view_models` vs `view_prediction_history`; `Promise.allSettled`; no `models` blocking. No `artifact`.
2. **Feature schema + CSV contract:** required feature list, `number/category`, missing policy, `NaN/Infinity`, `null`, `N/A`, header trim/BOM, duplicate, extra `ignored`, optional sample/template; align frontend/backend; no silent actual target as predictor. `feature_schema` unchanged; no ML algorithm change.
3. **Safe failure:** `PredictionRun processing→completed|failed`; catch `Throwable`; `MlPredictionException`; no partial `completed`; `error_message`; `completed_at`; no sensitive message; optional stale `processing`. Transaction where possible. Keep failed history.
4. **Row/batch diagnostics:** stable `row`, required row number, invalid value/feature, missing/extra summary, safe no partial output; all-or-nothing preserved. No per-row ML training changes.
5. **Output correctness/clarity:** `problem_type==='regression'` gates numeric metrics; numeric classification labels separate; no invented zeros; `N/A`; `not actual`; `original` + `prediction`; optional `actual` reconciliation; `not causation` model-level; preserve probabilities; `ignored_columns`.
6. **Collision-safe fields:** `prediction`, `original`, `probabilities`, `row`, `probability_*`, `prediction_original_*`; no `prediction` overwrite. Keep backward compatibility.
7. **Traceability:** `runSummary` `organization_id`, `model_id`, `model_name`, `ml_job_id`, `problem_type`, `algorithm`, `target_column`, `dataset` via model, `project`, `started_at`, `completed_at`, `duration`, `user_id`, `status`; model→Training Job/Prediction Studio links; no artifact path.
8. **Nontechnical report:** plain `Predicted ...`, `not actual`, what numeric/category/probabilities mean, no guarantee/causation, `not provided`, data quality; no `original` fabrication.
9. **Tests** permissions/custom roles/inactive/cross-org; model `null`; `processing`; unexpected `Throwable`; no partial; `original`; `ignored`; numeric classification; `null`; collisions; traceability; `no artifact`.

### Milestone 8C — prediction history, navigation, safe exports

1. **`PredictionRun` history API:** `organization` scoped `view_prediction_history`; `per_page`, `page`, `search`, `status`, `model_id`, `dataset_id`, `problem_type`, date, sort; compact summary no `result` full for list; no artifact. `PredictionRun` relations `mlJob`, `organization`, `user`, `mlJob.dataset/project`.
2. **Dedicated routes:** `/predictions/:id` `view_prediction_history`, list/context return; `react-router` existing. `PredictionResults` reuse; no duplicate.
3. **Safe CSV export:** stable schema; `row`, original safe names, `prediction`, probabilities; `null/N/A`; `UTF-8`; `Content-Type`, `Content-Disposition`, `Content-Length` optional; spreadsheet formula sanitization; CRLF via `fputcsv`; stream; `no artifact`; `completed` only; `organization` + `view_prediction_history`. Separate `successful` vs `original` `prediction`; no duplicate `prediction`. No `actual` invention.
4. **History UI:** status/filter/search/sort/pagination; `started/duration`; `user`; `model/target/problem/algorithm/dataset`; failed reason; export; no `PredictionResults` full payload for list. `view_prediction_history`. no `artifact`.
5. **Accessibility/UX:** `aria-live`, `role`, keyboard, focus, `N/A`, loading/error/empty, `ignored`, no color-only.
6. **Tests:** pagination/filter/sort/scope/permission; no full `result` list; `no artifact`; export safe formula/quotes/null; original safe names; no collision; `Content-Type`; `Content-Disposition`; regression/classification; `no partial`; `failed`. No ML pipeline changes.

**Do not modify ML training/evaluation/explainability; no new dependency; no schema change unless justified; no `artifact_path`/storage output; no commit/push.**
