# ModelInsight System Guide

**How to use ModelInsight to generate results + full capability / vulnerability / scaling report**

- Project root: `C:\wamp64\www\ML_model`
- This file is standalone. You can open it, print it, or copy it.
- No production code, tests, configuration, migrations, dependencies, or existing data were changed to create this guide.
- Current app names in code: `ModelInsight` frontend, `ModelForge` / `ML_model` API + ML service.
- Evidence is from current code plus supplied runtime/test evidence. No new full production/security/load test was run for this document.
- “Done” means implemented; “verified” means specific evidence exists; “not proven” is not necessarily broken.

---

# 1. User flowchart

```mermaid
flowchart TD
    A[Start] --> B[Sign in or create account]
    B --> C{Verified?}
    C -- No --> C1[Check email and verify]
    C1 --> D
    C -- Yes --> D[Create or join organization]
    D --> E[Create project]
    E --> F[Upload training data CSV XLSX or XLS]
    F --> G[Choose target column e.g. units_sold]
    G --> H[Prepare dataset]
    H --> I{Data checks valid?}
    I -- No --> I1[Fix missing target invalid numbers duplicate headers wrong column types]
    I1 --> H
    I -- Yes --> J[Review data warnings]
    J --> K[Choose task Regression or Classification]
    K --> L[Choose algorithm Linear Regression Logistic Regression Decision Tree Random Forest]
    L --> M[Train model named RetailSmoke]
    M --> N{Training completed?}
    N -- No --> N1[Review error warnings and data]
    N1 --> H
    N -- Yes --> O[Review model metrics warnings feature schema and limitations]
    O --> P[Create prediction CSV with required feature columns]
    P --> Q{CSV valid?}
    Q -- No --> Q1[Add missing columns fix numeric values remove bad rows fix headers]
    Q1 --> P
    Q -- Yes --> R[Open Prediction Studio]
    R --> S[Select completed model]
    S --> T[Upload one-row or multi-row CSV]
    T --> U[Run predictions]
    U --> V{Prediction completed?}
    V -- No --> V1[Review safe error keep PredictionRun failed and fix input]
    V1 --> P
    V -- Yes --> W[View predictions original input probabilities and metadata]
    W --> X[View Prediction History]
    X --> Y[Open Prediction Detail]
    Y --> Z[Export safe CSV]
    Z --> AA[Done result ready]
```

## Simple script anyone can follow

1. **Sign in and verify email.**
2. **Create or join your organization.**
3. **Create a project.**
4. **Upload training data** (`CSV`, `XLSX`, or `XLS`; max **20 MiB**; other limits apply).
5. **Choose target column**, e.g. `units_sold`.
6. **Prepare dataset**, review warnings, and confirm valid data.
7. **Choose task**: `regression` for numeric output or `classification` for category/label output.
8. **Choose algorithm**: `linear_regression`, `logistic_regression`, `decision_tree`, or `random_forest`.
9. **Train model**, e.g. `RetailSmoke`.
10. **Review result**: `MlJob=completed`, metrics, feature schema, warnings. Small synthetic test data is **not** proof of real accuracy.
11. **Make prediction CSV** with required feature columns; prediction input is **CSV only**; target column is not required.
12. **Open Prediction Studio**, select completed model, upload prediction CSV, **Run predictions**.
13. **View `PredictionRun=completed`**, `row_count`, `predictions`, `original`, `probabilities` where supported. Regression `probabilities=null`.
14. **Open Prediction History**, inspect detail, **Export CSV**.
15. **Stop. Result is ready.**

## Required permissions

- `upload_datasets`
- `manage_projects`
- `train_models`
- `view_models`
- `run_predictions`
- `view_prediction_history`

Ask your organization administrator for these permissions.

## Simple retail example

Training target: **`units_sold`** numeric.

Training CSV columns:

```csv
date,store_id,sku,product_category,price,promotion,day_of_week,units_sold
2026-01-05,S1,SKU-1,food,4.99,0,monday,12
2026-01-06,S1,SKU-1,food,4.99,0,tuesday,14
2026-01-07,S1,SKU-1,food,4.99,0,wednesday,13
2026-01-08,S1,SKU-1,food,4.99,1,thursday,18
2026-01-09,S1,SKU-1,food,4.99,1,friday,21
2026-01-10,S1,SKU-1,food,4.49,0,saturday,25
2026-01-11,S1,SKU-1,food,4.49,0,sunday,19
2026-01-12,S1,SKU-1,food,4.99,0,monday,13
```

Prediction CSV, no target required:

```csv
date,store_id,sku,product_category,price,promotion,day_of_week
2026-01-13,S1,SKU-1,food,4.99,0,tuesday
```

Model task `regression`, estimator `random_forest`. Saved feature names must match. Extra columns can be preserved in `original` but are not used for inference. `probabilities=null` for regression.

---

# 2. Full system report

## Executive summary

ModelInsight is a working **multi-tenant SaaS-style ML prototype**, not a production-hardened scale platform.

Current system can:
- create organizations/projects;
- manage organization-scoped users/roles;
- upload safe CSV/XLSX/XLS datasets;
- profile datasets;
- prepare datasets;
- impute missing values;
- encode categories;
- split train/test data;
- train regression/classification;
- evaluate;
- persist private `joblib` models;
- run CSV prediction;
- preserve `original`, `prediction`, `probabilities`, `metadata`;
- save `PredictionRun` history;
- inspect prediction detail/model;
- export safe CSV;
- apply organization permissions;
- verify email;
- use active user checks;
- apply targeted rate limits;
- recover stale training jobs manually;
- optionally use backend `Idempotency-Key` prediction protection in current `11.4.7A` code.

Most important scale blockers:
1. synchronous ML inside HTTP;
2. no production queue/backpressure;
3. no stale `PredictionRun` recovery;
4. no complete system-wide session expiry;
5. no payment-protected SaaS billing;
6. subscription expiry not enforced;
7. no core ML quota/metering;
8. no global tenant DB scope;
9. no `APP_DEBUG=false` proof in production;
10. no `joblib` artifact signing/protection beyond path checks;
11. token in `localStorage`;
12. no CSP/security-header proof;
13. no full concurrency/load/security test;
14. no retention/backup policy;
15. known unresolved `PredictionWorkflowTest::test_prediction_idempotency_key_and_payload_scope`.

---

## Architecture

### Frontend
- React 19 SPA.
- Vite 8.
- TypeScript 7.
- `apps/web`.
- Routes via `react-router-dom`.
- `PredictionStudio`, `PredictionHistory`, `PredictionDetail`, `PredictionResults`, `TrainingPreview`, `TrainingJobsWorkspace`, `ModelEvaluation`, `ModelExplainability`, `DatasetInspection`, `ReportsWorkspace`, `OrganizationRole` UI.
- No React `dangerouslySetInnerHTML`, `eval`, or `innerHTML` usage found.
- No production `ErrorBoundary`.
- `Prediction` uses `predictionBusyRef` to prevent repeated click in current UI; no `Idempotency-Key` sent by React currently.
- Token stored in `localStorage` as `modelforge_token`.
- No `Content-Security-Policy` in app code.

### Laravel API
- Laravel 13.
- PHP 8.3+; PHP 8.4 observed.
- `apps/api`.
- Sanctum 4.
- Spatie Permission 8.
- `auth:sanctum`, `active`, `verified`.
- `Prediction`, `Project`, `Dataset`, `Organization`, `MlJob`, `PredictionRun`, `SavedReport`, `Report`.
- Explicit organization filters.
- No global Eloquent tenant scope.
- `OrganizationScopedBelongsTo`, `OrganizationScopedHasMany`.
- `DB::transaction`, `lockForUpdate`.
- `PredictionRun` authoritative reload `whereKey + organization_id`.
- `PredictionRun::TERMINAL_STATUSES`, `MlJob::TERMINAL_STATUSES`.
- `CsvCell::sanitize`.
- `XlsxZipPreflight`.
- `PredictionRun` `processing→completed|failed`.
- `MlJob` `queued→running→completed|failed`.
- `PredictionRun` `completed/failed` terminal.
- `MlJob` `completed/failed` terminal.

### ML service
- Python FastAPI 0.116.
- Uvicorn.
- pandas 2.3.3.
- NumPy 2.3.2.
- scikit-learn 1.8.0.
- joblib 1.5.1.
- openpyxl 3.1.5.
- xlrd 2.0.2.
- `python-multipart`.
- `ML_SERVICE_TOKEN`, `hmac.compare_digest`.
- `ML_ARTIFACTS_DIR`.
- `POST /prepare`.
- `POST /train`.
- `GET /models/{id}`.
- `POST /predict`.
- `DELETE /training/{job_id}/artifact/cleanup`.
- `GET /health`.
- No OpenTelemetry/metrics.
- Synchronous Laravel calls.

### Local database / containers
- observed local `modelforge` MySQL.
- Laravel README local SQLite option.
- PostgreSQL 16 + Redis 7 in `docker-compose.yml`.
- No production API/ML containers in `docker-compose.yml`.
- `docker-compose` defaults `modelforge:modelforge`, Redis no password, ports exposed; local/dev only.
- Redis not proven used by app.
- DB `jobs` exists but ML not queued.

---

## Current Phase status

### Phase 11.3
Closed: safe CSV/XLS/XLSX, `CsvCell`, `XlsxZipPreflight`, `SpreadsheetValidationException`, strict readers, no parser fallback, safe errors, resource limits, upload safety, `MlJobService`, artifacts, `PredictionRun`, throttles.

### Phase 11.4.1
Training lifecycle safe.
- `MlJobService::submit`
- `queued/running/completed/failed`
- `MlJob::TERMINAL_STATUSES`
- `MlJob::isTerminal`
- `MlJobService::fail` non-throwing/idempotent/no recursion
- safe `failed`
- `finished_at`
- `safeResult`
- no terminal overwrite
- `ConnectionException`, `Throwable`
- no lock during Python

Artifacts:
- `<job_id>.joblib`
- temp `.tmp`
- `os.replace`
- `_cleanup_new_artifact`
- `BaseException`, `OSError`
- `artifactCreated`
- no preexisting/completed deletion
- `ML_ARTIFACTS_DIR`
- `cleanup_training_artifact`
- `DELETE /training/{job_id}/artifact/cleanup`
- `ML_SERVICE_TOKEN`

Atomic duplicate:
- `DB::transaction`
- `Project::lockForUpdate`
- `MlJobService`
- `job_type=training`
- `queued/running`
- org/user/project/dataset scope
- exact normalized training signature
- `DuplicateTrainingSubmission`
- no `params.algorithm` override
- `algorithm`
- no lock during Python

Responses:
- synchronous `201 completed`, `422 failed`
- safe `message`, `job_id`, `job`, `result`
- `409 duplicate`
- `PredictionRun` `201/422`

### Phase 11.4.2
- `training:detect-stale-jobs`
- `training:recover-job`
- `--age-minutes`
- `--confirmed-not-running`
- `lockForUpdate`
- re-read
- `queued/running`
- `failed`
- `RECOVERY_ERROR`
- `finished_at`
- preserve `result/started_at`
- no artifact/Python changes
- no scheduler

### Phase 11.4.3
Prediction reliability audit; no production changes required by audit itself.

### Phase 11.4.4
- `PredictionRun::TERMINAL_STATUSES`
- `PredictionRun::isTerminal`
- `PredictionRun`
- `completePredictionRun`
- `markPredictionRunFailed`
- `DB::transaction`
- `lockForUpdate`
- `where status=processing`
- update result checks
- `MlPredictionException`
- safe **500**
- no terminal overwrite
- no locks during Python

### Phase 11.4.5
- `PredictionRun` `new`, `save`, `created`
- no duplicate recovery
- `authoritativePredictionRun`
- `whereKey`
- `organization_id`
- `status=completed`
- `results`
- safe **500**
- no `fresh()??run`
- no in-memory fabrication
- `PredictionRun::created` safe; `$run` before `save`

### Phase 11.4.6
- `MlPredictionService`
- `isValidPredictionResponse`
- `modelMetadata`
- `isValidFeatureSchema`
- `number/category`
- non-empty unique names
- `model_id`
- `row_count`
- count
- `predictions`
- `original`
- `probabilities`
- `metadata`
- `PredictionController`
- safe `Python detail`
- safe **502**
- no `ModelArtifact` changes
- `PredictionRun` `processing→completed|failed`, safe **422/502**, no 201 unless persisted `completed`

### Phase 11.4.6A
- `supports_probabilities` required semantics checked
- `supports=true + null` rejected
- `supports=false + non-null` rejected
- `probabilities=null` valid only when not supported
- strict `supports_probabilities` bool

### Phase 11.4.6B — Classification Probability Validation
Verified focused tests:
- `test_service_rejects_supports_probabilities_true_with_null_probabilities`
- `test_controller_rejects_supports_probabilities_true_with_null_probabilities`
- `test_supports_probabilities_matches_every_prediction_row`
- `test_malformed_python_responses_are_rejected_safely`

Result: **4 passed, 0 failed, 80 assertions.**

Validation:
- `supports_probabilities`
- `isValidProbabilities`
- `probability`
- `class`
- finite `[0,1]`
- non-empty distribution
- `sum≈1` tolerance **1e-6**
- `probabilities=null` handling
- cross-row identical class-key sets
- Python `predict_proba`
- `zip(..., strict=True)`
- valid regression/classification preserved
- no production change in 11.4.6B
- **no remaining required 11.4.6/11.4.6B production gap identified**

### Phase 11.4.6D/E/F/G
- `original` structure validation
- `isValidOriginal`
- string keys; scalar-or-null values; malformed `original` safe **502**
- cross-row class consistency
- `modelMetadata`
- invalid `supports_probabilities` **502**
- `PredictionController::isValidFeatureSchema`
- `model_id`, `feature_schema`, `number|category`, non-empty unique names
- no duplicate weakening

### Current 11.4.7A work in tree — not a closed verified milestone
- `PredictionRun.idempotency_key`
- `PredictionRun.payload_fingerprint`
- nullable
- `prediction_runs_idempotency_unique`
- `(organization_id,user_id,idempotency_key)`
- `2026_12_03_000000_add_idempotency_to_prediction_runs_table`
- `PredictionRun::$fillable`
- optional `Idempotency-Key`
- SHA-256 `payload_fingerprint`
- includes org, user, model, `name`, `input_filename`, `name` option, actual file bytes
- same org/user/key + same payload returns existing run without Python
- mismatch **422**
- existing `processing|completed|failed` no new inference
- no key no dedup
- short DB transaction + `lockForUpdate`
- no DB lock during Python
- `QueryException` race recheck
- no-key still `idempotency_key=null`, `payload_fingerprint` set
- **known unresolved test remains; no claim 11.4.7 closed**

---

## Exact current ML capability

### Estimators
Current `_create_estimator` only supports:
- `linear_regression` — regression only; `fit_intercept`, `positive`
- `logistic_regression` — classification only; `C`, `max_iter`, `class_weight`, default `max_iter=1000`
- `decision_tree` — regression + classification; `max_depth`, `min_samples_split`, `min_samples_leaf`, `class_weight`, `random_state=42`
- `random_forest` — regression + classification; `n_estimators=100`, `max_depth`, `min_samples_split`, `min_samples_leaf`, `class_weight`, `random_state=42`

Default `params.estimator=random_forest`.
`model_name` does not select estimator.
No `params.algorithm` override.

Not currently supported:
- `gradient_boosting`
- `xgboost`
- `lightgbm`
- `svm`
- `knn`
- neural networks
- ensembles
- autoML
- time-series-native model
- clustering
- anomaly detection
- hyperparameter search
- model comparison
- calibration model
- no arbitrary `random_state`
- no target transformation
- no class `label encoder`

Integer limits:
- `n_estimators` 1..500
- `max_depth` 1..100
- `min_samples_split` 2..1000
- `min_samples_leaf` 1..500
- `max_iter` 100..5000
- `C>0 <=1000`

### Preprocessing
- `ColumnTransformer`
- `SimpleImputer`
- numeric `mean/median/etc`
- `StandardScaler`
- categorical `most_frequent`
- `OneHotEncoder(handle_unknown='ignore')`
- `Pipeline`
- training-derived `feature_schema`
- `type_overrides=numeric/categorical`
- `duplicate_handling=keep/remove_duplicates`
- `missing=mean/median/remove_rows/most_frequent`
- no automatic target imputation
- no automatic `date` parsing / lag / seasonality / rolling features
- no automatic target-leakage removal beyond warnings + `_drop_test_rows_already_in_train`
- no feature transformation studio
- no saved preprocessing edits after model trained

### Split/evaluation
- `train_test_split`
- `random_state=42`
- test ~20%
- regression total usable >=4; test >=2 + train >=2
- classification >=2 classes; >=2 rows/class; stratified; enough train/test class representation
- no time-ordered holdout
- no cross-validation
- no future leakage guarantee
- `_drop_test_rows_already_in_train`

Regression metrics:
- `r2`
- `mae`
- `rmse`

Classification metrics:
- `accuracy`
- `precision_weighted`
- `recall_weighted`
- `f1_weighted`
- `precision_macro`
- `recall_macro`
- `f1_macro`
- `precision_micro`
- `recall_micro`
- `f1_micro`

Also:
- `_build_evaluation`
- `confusion_matrix`
- per-class precision/recall/F1
- actual vs predicted
- residuals
- residual analysis
- `converged`
- warnings
- `_build_explainability`
- `feature_importance`
- `permutation_importance`
- feature mappings
- `artifact_schema_version`
- `modelforge_model_id`
- `modelforge_sklearn_version`

No `roc_auc`, `log_loss`, PR-AUC, Brier score, calibration metric, confidence intervals, baseline guarantee, drift metric, production accuracy tracking.

### Prediction output
- `PredictionRun`
- `model_id`
- `ml_job_id`
- `organization_id`
- `row_count`
- `status`
- `results`
- `predictions`
- `row`
- `prediction`
- `original`
- `probabilities`
- `metadata`
- `feature_schema`
- `supports_probabilities`
- `ignored_columns`
- `input_columns`
- `model_name`, `algorithm`, `problem_type`, `target_column`, `metrics`, `evaluation`, `warnings`
- `original` all original columns preserved
- `original` scalar-or-null when validated
- `PredictionRun.result` stores `predictions` + `metadata`
- no artifact exposure
- regression `probabilities=null`
- classification `probabilities=null` only if not supported
- strict complete distribution when supported

### Prediction input
- `POST /organizations/{organization}/predictions`
- `throttle:prediction`
- `model_id` UUID
- `name` optional max255
- `file` max20480KB `.csv`
- `run_predictions`
- strict `utf-8-sig`
- safe header normalization
- no duplicate/empty header
- no empty data row
- `on_bad_lines=error`
- no XLS/XLSX prediction
- required saved feature names
- extra columns preserved in `original` / `ignored_columns`, not inference
- invalid numeric rejected
- numeric missing allowed for imputation
- category unknown ignored
- target not required
- safe **422/413/502/500**
- safe `PredictionRun=failed`

---

## API surface

Public:
- `GET /api/health`
- `POST /api/register`
- `POST /api/login`
- `GET /api/email/verify/{id}/{hash}` signed
- `GET /api/plans`
- `GET /api/features`

Authenticated `auth:sanctum + active + verified`:
- `GET /api/user`
- `POST /api/logout`
- `POST /api/email/verification-notification`
- `GET /api/dashboard`
- `GET /api/organizations/{organization}/dashboard`
- `GET /api/invitations`
- `POST /api/invitations/{invitation}/accept`
- `POST /api/invitations/{invitation}/reject`
- `GET|POST /api/organizations`
- `GET|PATCH /api/organizations/{organization}`
- `PATCH /api/organizations/{organization}/settings`
- `GET|POST /api/organizations/{organization}/users`
- `PATCH|DELETE /api/organizations/{organization}/users/{user}`-like membership routes: `PATCH /api/organizations/{organization}/memberships/{membership}`, `DELETE .../memberships/{membership}`
- `GET /api/organizations/{organization}/roles`
- `POST|PATCH|DELETE /api/organizations/{organization}/roles...`
- `GET /api/organizations/{organization}/permissions`
- organization invitations
- notifications
- announcements
- saved reports
- `GET /api/organizations/{organization}/subscription`
- `POST /api/organizations/{organization}/subscription`
- `GET /api/organizations/{organization}/entitlements`
- `POST /api/organizations/{organization}/usage`
- `GET /api/organizations/{organization}/jobs`
- `GET /api/organizations/{organization}/jobs/{job}`
- `GET /api/organizations/{organization}/models`
- `GET /api/organizations/{organization}/models/{modelId}`
- `GET /api/organizations/{organization}/predictions`
- `POST /api/organizations/{organization}/predictions`
- `GET /api/organizations/{organization}/predictions/{predictionId}`
- `GET /api/organizations/{organization}/predictions/{predictionId}/export`
- `GET|POST /api/projects`
- `GET /api/projects/{project}`
- `GET /api/projects/{project}/jobs`
- `GET /api/projects/{project}/jobs/{job}`
- `POST /api/projects/{project}/prepare`
- `POST /api/projects/{project}/train`
- `GET|POST /api/datasets`
- `GET /api/datasets/{dataset}`
- `DELETE /api/organizations/{organization}/datasets/{dataset}`

### Throttles
- login `5/min`
- register `5/min`
- `dataset-upload` `10/min`
- `dataset-prepare` `10/min`
- `training` `5/min`
- `prediction` `10/min`
- invitations/membership targeted
- no global API throttle

### Roles/permissions
`organization_owner`, `organization_admin`, `organization_member`, custom organization roles.
Permissions include:
`view_company_profile`, `edit_company_profile`, `manage_company_settings`, `view_users`, `invite_users`, `manage_users`, `assign_roles`, `manage_projects`, `view_datasets`, `upload_datasets`, `delete_datasets`, `train_models`, `view_models`, `run_predictions`, `view_prediction_history`, `manage_announcements`, `manage_notifications`, `view_reports`, `manage_reports`.

---

## Data safety

### Dataset limits
- `MAX_ROWS=250000`
- `MAX_COLUMNS=1000`
- `MAX_CELLS=1000000`
- max **20 MiB**
- **413**
- CSV `utf-8-sig`
- strict CSV
- safe header
- no duplicate header
- no formula execution
- XLSX preflight
- XLS/XLSX safe
- XLSX invalid rejection
- no parser fallback
- no artifact for invalid spreadsheet
- `original` safe
- `CsvCell::sanitize`
- safe CSV output

### XLSX preflight
- `MAX_ZIP_ENTRY_COUNT=1000`
- `MAX_ENTRY_UNCOMPRESSED_BYTES=16MiB`
- `MAX_TOTAL_UNCOMPRESSED_BYTES=64MiB`
- `MAX_COMPRESSION_RATIO=100`
- `MAX_WORKBOOK_XML_BYTES=2MiB`
- `MAX_WORKSHEET_XML_BYTES=8MiB`
- `MAX_WORKSHEETS=50`
- no encryption
- no unsafe names
- no extraction
- required ZIP members
- `ZipArchive::CHECKCONS`
- no trusting compressed size
- no formula execution
- no cached formula trust

### CSV injection
- null empty
- bool
- scalar
- JSON fallback
- trim leading whitespace/control
- `= + - @` nonnumeric prefix `'`
- `\t` `\r`
- generated + original collision safe
- safe `ReportController`, `PredictionController`, dataset output

### Artifact safety
- `artifact_path=<id>.joblib`
- `joblib.dump` + `os.replace`
- no artifact URL
- no artifact API
- no `artifact_path` public
- `safeResult`
- `resolve(strict=True)`
- artifacts root containment
- `.joblib`
- no symlink
- `modelforge_model_id`
- schema version
- `ML_SERVICE_TOKEN`
- current-job cleanup
- no preexisting/successful artifact deletion
- **no signature/encryption**
- **artifact dir must be trusted/private**

---

## Critical warnings

### Critical scaling
- synchronous `/train`, `/prepare`, `/predict`, `/models`; no async `PredictionRun`; no queue; no cancellation; no retry worker
- `MlJob queued` but actual Python called in HTTP
- training timeout `ML_TRAINING_TIMEOUT_SECONDS` default `600`
- prediction `services.ml.prediction_timeout_seconds` fallback `services.ml.timeout_seconds` default `600`
- no tenant concurrency / CPU / memory / disk / output quota
- no production backpressure
- no `PredictionRun` stale recovery
- `MlJob` stale recovery manual + `--confirmed-not-running`; no scheduler
- no real multi-worker concurrency proof
- no DB `CHECK`, no composite tenant FK, no global scope
- no org active check consistently
- no retention/backup
- no artifact retention
- no model versioning/rollback/drift
- no full pagination everywhere
- no DB index plan
- no `LIKE` fulltext; parameterized but wildcards possible
- no `PredictionRun` DB transaction insert+inference+finalization
- no `PredictionRun` `failed_at`, no `PredictionRun` retry
- no `MlJob` model-level terminal guard
- no `MlJob` version
- no `Prediction` cache
- no `CSP`
- no production readiness health
- no memory/PHP/Python/proxy size reconciliation
- no `DB::afterCommit`, queue, `read replica`, `sharding`, `tenant partition`
- no system-wide expiry
- no `OPTIMIZE/VACUUM`, pool sizing, `pulse`, `telescope`, metrics

### Dataset quality warnings
- small held-out set; metrics unstable
- `R²` negative; worse than constant baseline
- duplicate rows retained/reported or removed
- missing target removed; not imputed
- missing feature values imputed
- no usable target invalid
- selected feature no usable training value invalid
- invalid numeric target invalid
- unknown category ignored
- no automatic `units_sold` parsing beyond numeric requirement
- no future leakage prevention
- no `target` imputation
- class imbalance; rare class rejection
- logistic nonconvergence
- no confidence interval
- no business action guarantee

### Synthetic retail evidence
Phase 12.1C passed after local schema sync.
- dedicated synthetic org/project
- no real company data
- no retraining/upload repeat
- `PredictionRun=01a23adf-9033-72f4-b958-e297bbefea77`
- `PredictionRun=completed`
- `row_count=1`
- one prediction `15.89`
- `probabilities=null`
- `original` preserved
- `RetailSmoke` regression `random_forest`
- `training_rows=6`, `test_rows=2`
- `r2=-0.20872231404958683`
- `mae=5.115`
- `rmse=6.046804941454619`
- history/detail/model/export passed
- safe CSV `row,date,store_id,sku,product_category,price,promotion,day_of_week,prediction`
- no artifact path
- not real accuracy evidence

---

## Security / vulnerability report

### Confirmed/strongly supported risks

#### Critical — billing bypass
`POST /organizations/{organization}/subscription` `activateSubscription`:
- requires `manage_company_settings`
- **no payment verification**
- sets `status=active`
- `started_at=now`
- `ends_at=+1 month`
- `trial_ends_at`
- `price`, `currency=USD`, `metadata.source=api`
- `EntitlementService::hasFeature` reads subscription
- **org owner/admin can self-activate paid plan**
- **must not activate paid plans without server-verified payment in production**

#### Critical — expiry not enforced
- `whereIn(status,['trial','active'])`
- no `ends_at`
- no `trial_ends_at`
- no expiry scheduler
- no core `hasFeature` / `recordUsage` on actual ML work
- **active subscription not proven; core ML can occur without subscription**

#### Critical — `APP_DEBUG`
- `Prediction` `catch QueryException throw`
- `APP_DEBUG=true` can expose SQL/path/trace
- observed in Phase 12.1A
- **`APP_DEBUG=false`, `APP_ENV=production`, safe 500 required**

#### Critical — `joblib`
- `joblib.load`
- no artifact signature/integrity
- path checks not cryptographic safety
- **only trusted server-generated artifacts; no untrusted artifact upload; no shared writable artifact dir**

#### High — token/XSS
- `localStorage`
- `*` token abilities
- `createToken(...,['*'])`
- no `HttpOnly` API token
- no CSP
- no explicit XSS sanitizer
- React escaping helps
- no `dangerouslySetInnerHTML`, `eval`, `innerHTML` found
- no `Secure` production token policy proof
- **short scoped tokens, no localStorage, `HttpOnly+Secure+SameSite`, CSRF if cookies, CSP**

#### High — session expiry gaps
- `SANCTUM_EXPIRATION` default `10080` minutes / **7 days**
- `expires_at`
- `SESSION_LIFETIME=120`
- `SESSION_EXPIRE_ON_CLOSE=false`
- database session driver
- no inactivity timeout
- no absolute unified lifetime
- no refresh token
- no global revocation event
- no distributed invalidation test
- `logout` deletes all user tokens
- frontend removes local token
- **separate system-wide session-expiry milestone required**

#### High — tenant authorization inconsistency
- no global DB tenant scope
- explicit filters strong for `PredictionRun`, `MlJob`, `Dataset`, `Project`
- some endpoints require active membership only, not granular permission
- `subscription`, `project list/show`, `dataset list/show`, `organization show`, `entitlements` examples
- no `view_projects` or `view_subscription` permission
- custom role may lack `view_datasets`/`view_models` but still read some metadata
- no `Organization.status=active` check in `membership`
- no DB composite `(organization_id,ml_job_id)` FK
- no DB user/org membership DB trigger
- `PredictionRun.user` not org checked itself
- **strong cross-org tests + DB constraints + org status + granular permissions required**

#### High — no payment / abuse
- no core usage metering
- no org quota
- no concurrency quota
- no global throttle
- no disk/artifact quota
- no output quota
- no paid `hasFeature`
- `POST /usage` admin manual; not automatic ML usage
- no rate-limiter production proof

#### High — no production security posture
- `APP_KEY` not audited in repo
- no `FORCE_HTTPS`
- no `TrustProxies` production proof
- `CORS_ALLOWED_ORIGINS` local default; `allowed_methods=*`; `allowed_headers=*`; `max_age=0`; `supports_credentials=false`
- `SANCTUM_STATEFUL_DOMAINS` local default
- `SESSION_ENCRYPT=false`
- `MAIL` production not proven
- no audit for role/subscription/artifact changes
- no `Cache-Control` output policy proof
- no secure cookie production proof
- no CSP/HSTS/XFO/XCTO

#### Medium — data/privacy
- PII not scrubbed
- `original` preserves all columns
- no app-level encryption at rest
- no tenant keys
- no backup/restore
- no secure deletion
- no retention
- no audit
- no privacy output policy
- no full redaction
- no artifact encryption

#### Medium — API reliability
- `QueryException` rethrow
- `APP_DEBUG`
- `Prediction` `created` event path not fully transactional
- no `PredictionRun` DB trigger
- no `PredictionRun` `CHECK`
- no `payload_fingerprint` DB check
- no `idempotency_key` max in app
- no `MlJob` DB status check
- no full artifact signing
- `safePythonErrorMessage` + denylist; `false && preg_match` dead code not itself vulnerability
- no `failed` if `PredictionRun::save` fails; no `PredictionRun` if insert fails

### Not currently confirmed vulnerabilities
- no obvious SQL injection; parameterized builder
- no obvious XSS `dangerouslySetInnerHTML`, `eval`, `innerHTML`
- no artifact path exposure in current API
- no cross-org `whereKey` without org in `PredictionRun`
- no `params.algorithm` override
- no Python call with DB lock held
- no untrusted `joblib` upload
- no untrusted spreadsheet formula execution
- no formula-unsafe CSV in inspected `CsvCell` paths
- no ML token in frontend
- no terminal `PredictionRun` overwrite
- no `fresh()??run`
- no in-memory fabrication
- no `Auth::forgetGuards` production issue; test-only

---

## Existing test coverage

### Laravel
`apps/api/tests/Feature` includes:
- `PredictionWorkflowTest`
- `ProjectTrainingWorkflowTest`
- `TrainingJobRecoveryTest`
- `TrainingJobsWorkspaceTest`
- `DatasetUploadAndAnalysisTest`
- `DatasetDeletionLifecycleTest`
- `OrganizationRateLimitTest`
- `OrganizationRoleTest`
- `OrganizationManagementTest`
- `TenantRelationshipConsistencyTest`
- `SubscriptionEntitlementTest`
- `ReportTest`
- `DashboardAnalyticsTest`
- `AuthAndOrganizationFlowTest`
- `UserStatusAuthTest`
- `NotificationCentreTest`
- `ExampleTest`
and `tests/Unit/ExampleTest`.

### Python
`services/ml/tests/test_training.py`.
- four algorithms
- missing target
- invalid header
- artifact safety
- prediction order/imputation
- invalid numeric
- model id artifact
- auth
- `PredictionLimit`
- safe CSV

### Frontend
- `suggestions.test.ts`
- `rolePermissions.test.ts`
- `notificationSync.test.ts`
- no production `App.tsx` test

### Specific evidence
- **11.4.6B** 4/80
- **PredictionWorkflowTest last** `26 passed / 1 failed,228 assertions`
- scoped Pint passed in supplied history
- Phase 12.1C synthetic smoke passed
- no full suite rerun for this guide
- no `npm build`, `composer test`, Python test, migration, production migration check, Pint in this guide

### Unresolved separate backlog
`PredictionWorkflowTest::test_prediction_idempotency_key_and_payload_scope`
- `PredictionWorkflowTest.php:366`
- no-key intentional submissions
- expected `PredictionRun::count()=4`
- actual `2`
- not `11.4.6B`
- no production fix in read-only report

---

## Known not implemented / left

- production queue
- `PredictionRun` stale recovery
- full system-wide session expiry
- `PredictionRun` async
- no `PredictionRun` retry
- no cancellation
- no stale `processing` sweeper
- no distributed lock test
- no multi-worker test
- no payment
- no billing webhook
- no quota/metering
- no subscription expiry scheduler
- no `hasFeature` core gate
- no `recordUsage` core automatic
- no `admin`
- no `SSO`, `SCIM`, `2FA`
- no model registry/versioning/rollback
- no drift
- no retraining scheduler
- no `PredictionRun` production accuracy
- no time-series model
- no auto feature engineering
- no `CV`
- no `ROC-AUC`, `PR-AUC`, `log_loss`, calibration metric
- no `GradientBoosting`
- no `model_comparison` actual
- no `hyperparameter_tuning` actual
- no `advanced_metrics` gate
- no `priority_processing`
- no `bulk_predictions` core
- no `gradient_boosting`
- no `XLS` prediction
- no `original` full `PredictionRun` export privacy policy
- no `dataset` `PredictionRun` encryption
- no `artifact` signing
- no `backup`
- no `retention`
- no `organization` deletion
- no `user` deletion
- no `data export`
- no `audit`
- no `CSP`
- no `read replicas`, `sharding`, `DB indexing`, `fulltext`, `queue`
- no `Pint`/test run for this guide
- no full production security test

---

## Production checklist

1. `APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY`, `APP_URL`, safe logs.
2. `php artisan migrate` before code; verify `prediction_runs` `idempotency_key`, `payload_fingerprint`, `prediction_runs_idempotency_unique`; backup; no `migrate:fresh`.
3. `composer install --no-dev`.
4. `php artisan config:cache`, `route:cache`, `view:cache`, `event:cache`.
5. strong `ML_SERVICE_TOKEN`; same both services; no frontend token; no `.env` commit; rotation.
6. private `ML_ARTIFACTS_DIR`; trusted `ML_SERVICE_URL`; TLS; no shared writable artifact; no untrusted artifact.
7. `CORS_ALLOWED_ORIGINS`; `SANCTUM_*`; `SESSION_*`; `MAIL`; `SANCTUM_TOKEN_PREFIX`.
8. web server + PHP-FPM + `memory_limit`, `max_execution_time`, `client_max_body_size`, proxy timeouts, Python worker sizing.
9. **fix unresolved `test_prediction_idempotency...`.**
10. **system-wide session-expiry milestone**.
11. remove no-payment paid subscription activation; verify payment.
12. subscription expiry + scheduler.
13. core `hasFeature` + usage + org quota + concurrency.
14. **production queue + backpressure + cancellation + retries + stale `PredictionRun`**.
15. CSP + secure token storage + `HttpOnly` + `Secure` + `SameSite` + CSRF.
16. org status + granular permissions + tenant DB constraints + global test.
17. backups + retention + secure deletion.
18. readiness health + monitoring + audit + `Pulse`/`Horizon`-equivalent.
19. full tests + Python + frontend build + `Pint` + migration + security scan + concurrency + performance + backup restore.
20. real-company data validation + legal/privacy review.

---

## Final bottom line

Current code has strong correctness, safe error handling, tenant filtering, CSV/XLSX safety, artifact path safety, `PredictionRun` terminal-state handling, probability validation, and synthetic end-to-end retail proof. Phase 11.4.6B is covered by **4 passed / 80 assertions**. Phase 12.1C synthetic retail smoke passed. No additional Phase 11.4.6 gap is identified.

It is **not ready to claim production multi-company scale** until:
- `test_prediction_idempotency...` is resolved;
- system-wide session expiry is implemented;
- production security config is proven;
- synchronous ML is made scalable;
- stale `PredictionRun` processing is handled;
- SaaS payment/quota/expiry is secured;
- real concurrency/performance/security testing is done.
