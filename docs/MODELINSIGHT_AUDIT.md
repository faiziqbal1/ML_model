# ModelInsight — Comprehensive Audit, Gap Register & Roadmap

**Scope:** audit only. The three "Additional Product Requirements" (ML Learning Tour; Dataset-aware Business Questions & Training Draft; Training Jobs Workspace & Results Presentation) are recorded as product gaps and folded into this audit, gap register and roadmap. **Nothing here is implemented.** No source files were changed, no dependencies added, no migrations created.

**Product name note.** Requirements call the product **ModelInsight**; the repo currently ships as **ML_model / ModelForge** (`docs/architecture.md` "ModelForge architecture", `Start-ModelForge.cmd`, localStorage keys `modelforge_*`, CSS/logo strings). Recommendation (see roadmap): pick one user-facing name; until then this audit uses "ModelInsight" per requirements and "current app" for what exists. Naming choice is not blocking.

---

## 1. Scope & method

Inspected (read-only) in `C:\wamp64\www\ML_model`:

- Frontend SPA `apps/web` (React 19 + TS + Vite + `recharts`; `react-router-dom@7` **installed but unused**; navigation is state `WorkspacePage` + `localStorage`): `App.tsx`, `ModelEvaluation.tsx`, `ModelExplainability.tsx`, `ModelExplainability` wiring, `DatasetInspection.tsx`, `ReportsWorkspace.tsx`, `PredictionResults.tsx`, `ProcessOverview.tsx`, `Dashboard.tsx`, `main.tsx`.
- Backend `apps/api` (Laravel 12, PHP 8.4, Sanctum, SQLite/Postgres): `ProjectController`, `PredictionController`, `DatasetController`, `ReportController`, `DashboardController`, `MlJobService`, `MlPredictionService`, `DatasetAnalysisService`, `OrganizationAccessService`, `OrganizationInvitationController`, `MlJob`, `Dataset`, `Project`, `PredictionRun`, `SavedReport`, `EnsureActiveUser`, `ml_jobs` migration, `OrganizationAccessService::PERMISSIONS`, routes.
- ML service `services/ml` (FastAPI, scikit-learn, pandas, joblib; no SHAP): `app/training.py` (`train_model`, `prepare_dataset`, `_create_estimator`, `_build_evaluation`, `_build_explainability`, `_transformed_feature_metadata`, `_infer_original_feature`, `_safe_float`, `_json_scalar`, `predict_frame`, `load_saved_model`, `/train`, `/prepare`, `/predict`), `app/main.py`.
- Tests: `apps/api/tests/Feature`, `services/ml/tests`, `apps/web` lint/build; `docs/architecture.md`, `README.md`, `AGENTS.md`.
- Cross-checked requirement terms against code (`tour/onboarding/tutorial`, `objective`, `draft`, `suggest`, `search/filter/sort/pagination`, `route`, `duration`, `job` fields).

**Baseline verified state (from completed phases, not re-run as a mutation):** Phase 1 inspection/preview/quality; Phase 2 feature/target selection; Phase 3 duplicate/missing/type preparation + `/prepare` preview + persisted `preparation`; Phase 4A held-out evaluation (`evaluation`, `metrics`, `metric_explanations`, confusion matrix, per-class, actual-vs-predicted, residuals, warnings, `null` metrics, 80/20 `random_state=42`, stratified classification, `random_state=42` estimators); Phase 4B explainability (`explainability`, `feature_importance`, native tree importance, signed linear/logistic coefficients, one-hot→original mapping, grouped + transformed rows, `relative_importance`, direction, `NOT proof of causation`, old-model `null`/`[]`); prediction studio; `feature_schema`; `training_rows`/`test_rows`; `feature_importance`. Multi-tenancy: `organization_id`, `organization_memberships`, active membership, `OrganizationAccessService`, `EnsureActiveUser`, org-scoped queries, no artifact-path exposure in model outputs. Tests at audit time: **Laravel 36 passed / 285 assertions; Python ML 21 passed; `npm run build` + `npm run lint` pass; Pint passes.** Nothing committed/pushed.

---

## 2. Current-state map (relevant to the three requirements)

**Dataset upload & inspection.** `POST /api/datasets` → `DatasetAnalysisService::analyze` → `metadata` JSON. Produces `row_count`, `column_count`, `columns`, `column_info` (`name`,`type`,`missing(_count)`,`unique_count`,`sample_values`, numeric `min/max/mean`, categorical `top_values`), `data_types`, `missing_values`, `missing_total`, `duplicate_rows`, `invalid_rows`, `preview`, `preview_rows`, `quality_warnings`. Non-blocking warnings for unreadable file, empty, duplicate headers, ragged rows, all-missing, partial missing, constant column, duplicates. `DatasetInspection.tsx` renders it read-only; **"Inspection only … training behavior is unaffected."** **No suggestions, no target candidates, no problem-type hint, no business-question generation.**

**Descriptive analytics vs prediction.** `ReportsWorkspace.tsx` + `ReportController` produce descriptive dataset reports (`numeric`,`categorical`,`missing`,`insights`,`sample`,**"not model predictions; no causation inferred"**); saved reports; separate from training. Good precedent to reuse for the "distinguish prediction vs descriptive analytics" requirement. `ProcessOverview.tsx` already links datasets→models→predictions→reports.

**Training form (current).** Single inline `<form onSubmit={submitTraining}>` in `App.tsx`. Order: dataset select → **target column select** (any column; `applyTargetSelection` removes target from features, restores previous target) → feature checkboxes (all eligible default; ID-like name hint only; target never feature; `isIdLikeColumn`; Select all/Clear) → preparation (`duplicate_handling`, per-column `type_overrides` numeric/categorical with inferred default, per-column missing `mean/median/remove_rows` numeric / `most_frequent/remove_rows` categorical; target rows with missing target removed, never imputed; "applied to a copy; original never changed") → **"Preparation preview"** via `POST /projects/{project}/prepare` (`/prepare` same logic; counts original/resulting/duplicates/missing/excluded/type-overrides/errors/warnings/preview rows; `normalizePreparation`; `assertPreparationMapsAreObjects`) → model name → **problem type `<select>`** (Classification/Regression; default `classification`; **no inference from target; no explanation**) → estimator `<select>` (`estimators[problemType]`) → **"Training summary"** (target, selected features, excluded, problem type, algorithm) → submit `POST /projects/{project}/train`. **There is no separate draft/confirm step, no business-objective field, no "not actual training" review screen, and no suggested configuration.** Advanced estimator params (`C`,`max_iter`,`fit_intercept`,`positive`,`max_depth`,`min_samples_*`,`n_estimators`) exist in the ML service but are **not exposed** in the current form.

**Supported ML capabilities (grounding for suggestions).** `_create_estimator`: `linear_regression` (regression only; `fit_intercept`,`positive`), `logistic_regression` (classification only; `C`,`max_iter`, default `max_iter=1000`), `decision_tree` (classification/regression; `max_depth`,`min_samples_split`,`min_samples_leaf`,`random_state=42`), `random_forest` (classification/regression; `n_estimators=100`,`max_depth`,`min_samples_*`,`random_state=42`). UI `estimators` mirrors exactly 4. Numeric→`SimpleImputer`+`StandardScaler`, categorical→`SimpleImputer`+`OneHotEncoder`, per-column `ColumnTransformer`, `SimpleImputer`, `OneHotEncoder`, `StandardScaler`, `original` dataset untouched, `feature_schema`, `preparation` persisted in `result`. Unknown/unsupported estimator → `TrainingError`. **No external AI/LLM, no NLP, no auto-target, no auto-algorithm.**

**Training jobs (current).** `MlJob` table: `id`,`organization_id`,`project_id`,`dataset_id`,`job_type='training'`,`status`,`model_name`,`target_column`,`params`(json),`result`(json),`error_message`,`queued_at`,`started_at`,`finished_at`,`timestamps`. Statuses `queued/running/completed/failed`. `MlJobService::submit` is **synchronous**: insert queued → set running → call ML `/train` → `completed` + full `result`, or `failed` + `error_message`; `job_type='training'`. `GET /api/projects/{project}/jobs` (`ProjectController::jobs`): active-membership check only (**not `view_models`**), returns `id,status,job_type,model_name,target_column,result,created_at`, **ordered desc, no pagination/filter/sort/search, no `params`, no `dataset`, no `error_message`, no `queued/started/finished`, no duration, no `organization_id/project_id/dataset_id`**, full `result`. **No `GET .../jobs/{job}` detail route; no org-wide jobs endpoint; no async polling (job is created already-completed/failed because submit blocks).** Frontend renders **inline under "Project jobs"** in the training page; `hasResults=isCompletedWithResults`; full `ModelEvaluation` + `ModelExplainability` inline per job; no separate page/route/tab; artifact `artifact_path` displayed; no quick preview; no search/filter/sort/pagination; empty/loading/error minimal; `refreshJobs`. Separate **Models** page (`/organizations/{org}/models`, `PredictionController::models`, `isUsableModel`, `modelSummary`, `view_models`) lists only usable completed models for prediction; separate **Reports**; `react-router-dom` unused; `activePage` + `localStorage`; `responsive` partial (`sm:` grids, `overflow-x-auto`, `max-h`, sticky); dashboard already aggregates `total_trained_models/successful_training/failed_runs/recent_activity`.

**Existing evaluation/explainability (reuse for job detail).** `ModelEvaluation.tsx`: `ModelEvaluationData`, `metric_explanations`, warnings, `split`, sample counts, confusion matrix, per-class, actual-vs-predicted, residuals, `residual_analysis`, `Stat` help, `fmt N/A`, `training/testRows`. `ModelExplainability.tsx`: `ModelExplainabilityData`, `ExplainabilityRow`, chart+table, magnitude/relative/direction, transformed mapping, `causation_note`, `not_causation`, `unavailable`, `warnings`, coefficient caveats, old-model fallback. `ModelEvaluation` already mounts `ModelExplainability`. API exposes `evaluation`,`explainability`,`feature_importance`,`metrics`,`training_rows`,`test_rows`,`feature_schema`,`preparation`,`estimator`,`problem_type`,`model_id`,`message`. Phase 4A/4B `NOT proof of causation`, `unavailable`, zero/negative/missing safe handling, `null` metrics.

**Education (current).** No in-app tour/onboarding for ML; only "Create your organization to finish onboarding." No help/`aria-describedby` tooltips/`?` help; `title=` used sparsely; no accessible reference guide page; `docs/architecture.md` is developer-facing. Problem type = bare `<option>Classification/Regression</option>`. Some plain-language microcopy already exists (preparation notes, "not model predictions; no causation inferred", `metric_explanations`, `causation_note`, `unavailable_reason`, `N/A`). No `help` workspace page in `workspacePages`. **This is Requirement 1's core gap.**

## 3. Requirement 1 — ML Learning Tour & Problem Type Education

### 3.1 What already exists and can be reused
- Business-oriented microcopy is scattered in place: preparation ("applied to a copy; original never changed"), missing-target policy, "not model predictions; no causation inferred", `metric_explanations`, `causation_note`/`not_causation`, `unavailable_reason`, `N/A`, `NOT proof of causation`, `feature_importance` "association, not causation".
- `ModelEvaluation` `Stat help`, `metricLabels`, `metric_explanations`, `labels`, `explanations`, `aria-label`, `role="note"`, `role="alert"`.
- `DatasetInspection` quality-warnings panel; `ReportsWorkspace` descriptive framing; `ProcessOverview` end-to-end flow; `estimators` + `estimatorLabels`; `isIdLikeColumn`; `inferredColumnType`; target/feature reconciliation; `workspacePages` + `navigateWorkspace` to add a **Help/Guide** page without new routing infra; `react-router-dom` available.
- `docs/architecture.md` ML workflow + authorization model as source text; `README` as reference.
- Org onboarding pattern ("Create your organization to finish onboarding", owner, memberships, `EnsureActiveUser`) for optional first-run flow; permission-gating `hasPermission`.

### 3.2 What is genuinely missing
- No guided initial **tour** and no always-available **accessible reference guide**; no contextual `?` help on ML terms; nothing optional/skippable/revisitable.
- No in-app explanation of: what ML is here; what users can achieve; **Regression vs Classification**; predicting a number vs a category; **target column**; **features/input columns**; why target+features are selected; what **training** does; what **testing/evaluation** means (+held-out split, metrics, `N/A`, warnings); what a trained model can/cannot do; how **predictions** are generated (`feature_schema`, imputation/one-hot reuse, `run_predictions`, probabilities, `original` retained); **limitations**; **data quality**; model = patterns from data, not guarantees; **not causation**.
- **Problem type is not explained in relation to the dataset/target.** It is a bare select, defaults `classification`, is not inferred from target type/cardinality, and the "same dataset can support different problem types depending on target" point is absent. Feature "ID-like · consider excluding" hint exists but no education around it.
- Business-oriented examples in requirement (Regression: units sold, revenue, expected price; Classification: churn, suspicious transaction, late invoice) not present; no per-dataset grounding (Requirement 1 target/feature explanation; full dataset-aware suggestions are Requirement 2).

### 3.3 Usability / architectural issues
- Education is fragmented; no single source of truth → risk of inconsistent wording; nothing links `DatasetInspection` → target choice → problem-type rationale → evaluation reading → prediction limits.
- No progressive disclosure layer for novice vs expert; experienced users have no "skip/don't show again"; nothing revisitable.
- `react-router-dom` unused, so a real `/help` route isn't wired; state-page approach must add a `WorkspacePage` id (+ optional `HelpCenter` route). No i18n; copy is hardcoded English.
- No testable content model; nothing asserts required topics.

### 3.4 Proposed solution (placement & approach)
A layered, optional education system; **no external AI dependency**; reusable copy + components.
1. **Accessible reference guide** — new `HelpCenter.tsx` + `workspacePages` `help` page (+ optional `react-router` `/help`; `aria`, headings, searchable sections, `docs/user-guide.md` source). Sections covering every listed topic + business examples; always revisitable; not forced.
2. **Optional first-run tour** — dismissible, `localStorage` "don't show again", replayable from Help; focus-managed, keyboard, `aria-live`, reduced-motion; **not forced**; reuse org-onboarding gating. Tour points at existing controls; doesn't create training.
3. **Contextual help** — `InfoHint`/`TermHelp` `?` popovers + `aria-describedby` on Problem type, Target, Features, Preparation, Estimator, Evaluation, Explainability, Prediction; per-field microcopy retained.
4. **Dataset-aware problem-type education** (Requirement 1 tie-in; full suggestions are Requirement 2) — under the Problem-type control show, for the **chosen target on this dataset**: inferred type (`inferredColumnType`), unique count, missing, sample/top values, and a short "why Regression vs Classification for *this* column" note; show both options' examples; note **same dataset → different problem types depending on target**; keep user in control; no auto-forcing.
5. **Workflow-integrated explanations** — reuse Phase 4A `metric_explanations`/`causation_note`; explain what will happen before training (Requirement 2 draft); explain results inside Requirement 3 job detail (Evaluation/Explainability tabs).
6. **Glossary** of Regression, Classification, Target, Features, Training, Evaluation, `feature_schema`, imputation/one-hot, coefficient/importance, `R²/MAE/RMSE`, precision/recall/F1, confusion matrix, residual, holdout, `N/A`, data quality, not-causation.

### 3.5 Priority
**High.** Core audience = business owners/managers/operational users without ML background; currently the app assumes ML vocabulary. Reuse is high; effort is mostly content + components. (Cross-reference Requirement 1.)

### 3.6 Dependencies
- None external. Builds on `ModelEvaluation`, `ModelExplainability`, `DatasetInspection`, `inferredColumnType`, `workspacePages`, `hasPermission`, org onboarding. Content grounding benefits from Requirement 2's target-candidate + capability data; can ship standalone. Independent of Requirement 3 but plugs into its job-detail sections.

### 3.7 Incremental implementation phase
- **Phase 5A:** `docs/user-guide.md` + `HelpCenter` page + `help` workspace id + `InfoHint` + glossary + revisitable tour skeleton (skippable/replayable). No backend change.
- **Phase 5B:** contextual help on training/eval/predict; dataset-aware problem-type note for chosen target; business examples; integrate metric/explainability help.
- **Phase 5C:** first-run tour trigger + persistence; accessibility pass; content tests. (Problem-type *suggestions* are Requirement 2, not blocked.)

### 3.8 Acceptance criteria
- Every listed topic covered in plain business language; Regression/Classification examples (units sold, revenue, price; churn, suspicious transaction, late invoice) included; "target vs features", "training", "evaluation/testing", "what a model can/can't do", "how predictions are generated", "limitations", "data quality" covered.
- Problem type explained **for the selected target on the current dataset**; not generic only; explicitly states **same dataset can yield different problem types with different targets**.
- Experienced users can skip; guide revisitable; no forced full tutorial; optional first-run not blocking; keyboard/`aria`; not relying on color alone; `N/A`/unavailable explained; no claim of causation; consistent terms with backend.
- No new dependencies; no change to training/evaluation/prediction semantics; permission gating preserved.

### 3.9 Testing requirements
- Content checks: required topics present; glossary entries; examples; not-causation.
- RTL/unit: `InfoHint` toggle/`aria-describedby`; tour skip/replay/persist; `help` page renders; problem-type note reacts to target + inferred type; classification-vs-regression wording; no external network; no regression to existing a11y.
- E2E smoke: novice path reaches guide; experienced path skips; works with keyboard; `npm run build`/`lint`; no new tests broken.

## 4. Requirement 2 — Dataset-aware Business Questions & Training Draft

### 4.1 What already exists and can be reused
- **Schema/quality inspection** (`DatasetAnalysisService`, `DatasetInspection`): `columns`, `column_info`, `data_types`, `unique_count`, `missing`, `sample_values`, `top_values`, numeric `min/max/mean`, `row_count`, `duplicate_rows`, `invalid_rows`, `quality_warnings`, preview. Sufficient grounding; no second inspection needed.
- **Target/feature scaffolding**: target select excludes nothing but target can't be feature (`applyTargetSelection`, `POST /train` validation rejects target-as-feature & unknown features), `inferredColumnType`, `isIdLikeColumn`, `featureCandidates`, `selectedFeatures`, `POST /projects/{project}/prepare` (`featureCandidates`, `array_diff`, returns `features`/`excluded_columns`, errors/warnings, `valid`), `feature_schema`, saved `preparation`.
- **Capability truth** (`_create_estimator`, UI `estimators`, `PROBLEM` mapping): exactly 4 algorithms; problem-type↔algorithm constraints; allowed params; `TrainingError`. No external AI; no NLP.
- **Preparation** (`/prepare` + `prepare_dataset` + `normalizePreparation` + `assertPreparationMapsAreObjects`): `duplicate_handling`, `missing`, `type_overrides`, counts, excluded, `original` untouched, preview rows; `MlJobService::prepare`.
- **Descriptive analytics reuse**: `ReportsWorkspace` + `ReportController` ("not model predictions; no causation inferred"), saved reports; `ProcessOverview`; `Dashboard`. Use to label suggestions **exploratory** vs **prediction**.
- **Pre-training review pieces already partly present**: "Preparation preview", "Training summary", target/feature/excluded lists, problem type, algorithm, `POST /prepare`, `POST /train` payload, `model_name`.
- **Education content** (Requirement 1) for explaining why target/features/problem type/algorithm chosen.
- **Post-training outputs** for "expected output" + "what you can do after": `evaluation`, `explainability`, `feature_schema`, `model_summary`, prediction studio, `run_predictions`.
- Org gating `train_models`, `manage_projects`, `view_datasets`, `view_models`.

### 4.2 What is genuinely missing
- **No proactive dataset-aware business questions.** Nothing inspects schema to suggest understandable questions; no retail/other examples; nothing checks "is a target present & supporting features available before recommending prediction"; no `suggestion` payload.
- **No distinction surfaced between prediction tasks and descriptive analytics** in the training flow (Reports are separate but not cross-linked from suggestions); no "exploratory analysis, not model training" labeling.
- **No user-defined business objective.** No natural-language objective input; nothing assesses feasibility; nothing suggests target/problem type/features/algorithm/data limitations/missing info/expected output; nothing lets user pick a suggested question; no `business_objective` field; **no external AI assumed** (requirement forbids; none present).
- **No Draft Training / Training Preview confirmation stage.** Submit goes straight from form to `POST /train`. There's a *data-prep* preview and a compact "Training summary" but no single review/confirm screen covering business objective, target, problem type + why, features + why, excluded + why, dataset & preparation summary, algorithm + why, training approach, evaluation approach, expected output, what user can do after, limitations/warnings; no "go back/modify"; no explicit "this is not actual training / not a guarantee". "Do not duplicate existing controls" requires integrating with existing feature/preparation controls.
- **Problem-type "why" and algorithm "why" not produced.** No rationale attached to `problemType`/`estimator`; no `suggested_*`.
- **Potential target detection absent.** No ranking of likely targets; no rule excluding ID-like/constant/all-missing/`unique_count==row_count`, no classification-vs-regression hint per target; no minimum-support/leakage warnings; no check that required supporting info exists; **nothing prevents a suggestion when target/support is insufficient** (must be added).
- **Business objective not persisted** (nothing to reuse; `params`/`result`, `project.description`, `SavedReport` exist).

### 4.3 Usability / architectural issues
- Flat single form; users must already know ML; `problemType` default `classification` can silently mis-suggest; ID-like only flagged, not excluded.
- No central **capability registry**; suggestion logic would risk drifting from `_create_estimator`/UI `estimators`. Need one source reused by suggestions + draft + UI.
- Preparation preview is separate button; draft must reuse it, not re-implement. Avoid duplicating feature/prep controls (requirement).
- Currently no validation preventing degenerate targets (constant, ID, all-missing target) beyond ML `TrainingError` later.
- `MlJobService::submit` is synchronous; draft is pre-submit only — no async effect; no change required.
- Naming collision: `params.algorithm` carries problem type; `params.estimator` carries algorithm. Suggestion output should use clear names and keep current `POST /train` contract. Not renaming existing keys.

### 4.4 Proposed solution
Add a **suggestion layer** (pure, rule-based; reuse inspection + capability registry; no LLM) and a **draft/confirm stage** reusing existing controls.
1. **Capability registry** (single source): 4 algorithms, problem-type applicability, hyperparams, prep, what output; mirrored to frontend; used by `_create_estimator`, UI, suggestions, draft.
2. **Potential-target scoring** per column using `data_types`, `unique_count`, `missing`, `row_count`, `sample_values`, `isIdLikeColumn`, target-not-feature, constant/all-missing exclusion; output `suitable` + reasons + `not_recommended_reason`; **never require a target** — only suggest prediction if a plausible target + ≥1 supporting feature exist.
3. **Problem-type recommendation** per chosen target: numeric target with continuous values → Regression; small discrete/categorical/2-class → Classification; include confidence + reason + "same dataset, different target → different type"; user can override.
4. **Dataset-aware business-question suggestions**: grounded templates parameterized by actual column names/types (e.g. `Predict {numeric_col}`→Regression; `Predict whether {binary/categorical_col}...`→Classification; `Estimate {numeric}... given {features}`; identify patterns/compare segments→**exploratory**), no hardcoded industry-only list, retail example illustrative; each suggestion maps to `{objective, target, problem_type, features, algorithm, expected_output, limitations}` or is labeled **exploratory analysis, not model training**; link exploratory to `ReportsWorkspace`.
5. **User-defined business objective**: free-text objective field; **rule-based** assessor (keyword + schema matching; "exploratory vs prediction"; find candidate target; infer problem type; pick supported algorithm; list data limitations/missing info/unsupported) returning suggested config; user reviews/edits; **optional LLM later** (explicitly not required; no external AI dependency added now). If unsupported → say so + suggest closest supported or exploratory alternative; "Do not recommend a prediction if the dataset lacks required target or supporting information."
6. **Draft Training / Training Preview**: new review step between current form and `POST /train`, **reusing** dataset inspection + preparation preview + target/feature controls + `problemType`/`estimator` (no duplication). Draft shows all listed items; `not actual training`; `not a guarantee`; `go back/modify`; `confirm`; clearly separate `exploratory` vs `prediction`. Pull dataset+prep summary from `/prepare` + inspection; `warnings`. Only on confirm call existing `POST /train`.
7. **Persistence**: keep draft client-side initially; optional `business_objective` + `suggested_config` stored in `MlJob.params`/`result` (json, no migration) and project `description`; **no schema change required** to meet requirement. (Listed for later; not implemented.)

### 4.5 Priority
**High** (Req1-class usability; directly serves novice users; reduces misconfigured training). Suggestions sub-feature can ship independently of draft; draft reuses existing `/prepare`.

### 4.6 Dependencies
- Requirement 1 education content + capability registry.
- `DatasetAnalysisService` outputs; `/prepare`; `prepare_dataset`; `feature_schema`; `POST /train` contract (unchanged); `isIdLikeColumn`/`inferredColumnType`; `estimators`; `train_models`; `MlJob.params`. `ReportsWorkspace` for exploratory route. No new ML dependency; no migration required; LLM explicitly optional later.

### 4.7 Incremental implementation phase
- **Phase 5B:** capability registry + pure `suggest.ts`/`SuggestionService` (target scoring, problem-type rec, algorithm rec, feature/exclusion rec, exploratory labeling); tests; no UI break.
- **Phase 5C-a:** "Suggested questions" panel after dataset inspection (grounded; pick-one; user-defined objective box + rule-based assessment; exploratory-vs-prediction; link to Reports).
- **Phase 5C-b:** insert **Draft Training / Training Preview** review-confirm step; reuse existing controls + `/prepare` + prep preview + training summary; show all listed items; not-training/not-guarantee; back/modify/confirm; `business_objective` persisted in `params`.
- **Phase 5C-c:** problem-type "why" + algorithm "why"; missing-info/limitations; recommended-not-forced.

### 4.8 Acceptance criteria
- Suggestions **grounded in actual uploaded data**; no industry-only hardcoding; retail example achievable; supports business-question types listed; suggested config `{target,problem_type,features,algorithm,limitations,missing_info,expected_output}`.
- **No prediction recommended** when target missing/unusable or insufficient supporting info; **exploratory analytics clearly distinguished** from model training; route exploratory to Reports.
- User can pick suggested question **or** enter own natural-language objective; system assesses feasibility; user can review/modify before training; nothing trains without explicit confirm.
- Draft lists every required item; **not actual training**; **not guarantee**; back/modify; no duplication of existing controls; reuse `/prepare` + preview.
- Works with **no external AI**; no new dependency; no migration required; org `train_models` preserved; no sensitive/path exposure; preparation semantics & Phase 1-4A/4B outputs unchanged; target-never-feature; original untouched.
- Clear "unknown/unsupported" states; `null`/empty safe.

### 4.9 Testing requirements
- Pure-function tests: target scoring incl. exclusions (ID-like, constant, all-missing, target==feature, `unique_count==row_count`, missing); problem-type inference numeric vs categorical vs binary vs high-cardinality; algorithm applicability (Linear→regression only; Logistic→classification only; tree/forest both); feature relevance; exploratory labeling; no-prediction-when-unsupported; objective assessor (feasible / unsupported / missing target / suggests reuse); capability registry matches `_create_estimator`.
- Laravel feature tests if any persistence added (`business_objective`, `params`); `train_models` 403; org isolation; `/prepare` reuse; `POST /train` unchanged shape.
- Frontend tests: suggested-question rendering grounded in columns; user-objective path; draft shows all items; back→modify→confirm; `not training`/`not guarantee`; no duplicate controls; `POST /train` only after confirm; a11y; `npm run build`/`lint`.
- Python ML regression: unchanged `prepare_dataset`, `_create_estimator`, `feature_schema`, evaluation/explainability; suggestion layer must not alter training.

## 5. Requirement 3 — Training Jobs Workspace & Results Presentation

### 5.1 What already exists and can be reused
- **Data model**: `ml_jobs` with `organization_id`,`project_id`,`dataset_id`,`job_type`,`status`,`model_name`,`target_column`,`params`,`result`,`error_message`,`queued_at`,`started_at`,`finished_at`, timestamps; `MlJob` relations `organization/project/dataset`; `HasUuids`. Enough for list + detail + duration + config without migration.
- **API**: `GET /api/projects/{project}/jobs` (membership-scoped, ordered desc); `POST /train`; `POST /prepare`; `MlJobService`; separate `GET /organizations/{org}/models` (`modelSummary`, `isUsableModel`); predictions `PredictionRun`; reports. **No `view_models` on `jobs`.**
- **Results already rich**: `result` carries `metrics`, `evaluation` (Phase 4A incl `metric_explanations`, confusion/per-class/actual-vs-predicted/residuals/warnings/sample counts/split), `explainability`, `feature_importance`, `feature_schema`, `preparation`, `training_rows`, `test_rows`, `estimator`, `problem_type`, `model_id`, `message`, `status`, `training/...`. 
- **Reusable UI**: `ModelEvaluation`, `ModelExplainability`, `DatasetInspection`, `metricLabels`, `displayJobStatus`, `jobStatusClasses`, `isCompletedWithResults`, `estimatorLabels`, `Stat`, `fmt`, `fmtMetric`, `PredictionResults`, `ReportsWorkspace`, `ProcessOverview`, `Dashboard`, `role=alert/note`, `aria-label`, `aria-current`, responsive `sm:`, `overflow-x-auto`, `max-h`, sticky, `details/summary`, empty/loading states.
- **Auth/tenancy**: `organization_memberships`, active membership, `OrganizationAccessService`, `view_models`,`train_models`,`view_reports`, `EnsureActiveUser`, org-scoped `findModel`, no artifact-path exposure in `modelSummary`. `workspacePages` `models`,`process-overview`,`reports`; `react-router-dom` available.
- **Separation today**: jobs (incl. failed/queued) vs Models (usable completed only) vs Reports — concepts already distinct, just not workspace-ized.

### 5.2 What is genuinely missing
- **No dedicated Training Jobs workspace.** Jobs are inline in the training page; **no separate page/route/tab; no selected-job detail; no new-browser-tab**; no removal of full report from under main screen (currently full `ModelEvaluation`+`ModelExplainability` inline per job → excessive scrolling/crowding; **not one excessively long page but still un-sectioned, unfiltered**).
- **No Training Jobs list across org.** Only per-project `GET jobs`; no org-wide list; no per-project list view independent of training form; no `training-jobs` `WorkspacePage`.
- **List UX.** No search, filter (status/problem type/algorithm/dataset/project/date), sort, pagination; no compact quick preview; no key metric; no key warnings; no short explanation; no "View details"; no View-details action; no duration; no dataset name; no `params`; no `error_message`; no `queued/started/finished`; no `organization/project/dataset` ids; no summary projection; returns **full `result`** for every job.
- **Job detail sections missing.** No Overview/business objective, Training configuration, Dataset & preparation, Features & target, Evaluation, Explainability, Error analysis, Warnings & limitations, Technical details; **no tabs/section nav**; no per-section persistence; no relevant-only filtering; no classification-vs-regression tailoring at workspace level (though `ModelEvaluation` adapts); no **"only display sections relevant/supported"**.
- **Quick preview missing.**
- **Adaptive layout incomplete.** Partial responsive; no adaptive container width; large metric dumps (`grid-cols-2 sm:grid-cols-4`, all metrics); tables `min-w-max`/`min-w-[52rem]` inside scroll; preview table `min-w-max`; no card alternative; no pagination; `max-h` scroll used; limited pagination/loading/error/empty; no virtualization; accessibility partial (`aria`/`role` used but not comprehensive; no skip-links/focus management/`aria-live` for async; color plus text mostly). 
- **Artifact path displayed** in inline job (`artifact_path`) — review against "no sensitive-data exposure" expectation; **not** a leak in `modelSummary`, but inline job shows it; keep out of new workspace by default (Technical details, admin-only).
- **`react-router-dom` unused**; no URL-addressable job; no `window.open`/new-tab.
- **`job_type` is always `training`.**
- **Jobs endpoint lacks `view_models`.**

### 5.3 Usability / architectural issues
- Cognitive overload: every job renders full evaluation + explainability + raw tables inline; no progressive disclosure beyond `details`.
- Mixing training-form + jobs + datasets in one screen; no IA separation; "Project jobs" under training.
- `GET jobs` returns full `result` → payload size, no projection; no pagination → large datasets/orgs.
- Status UX for synchronous submit; no `queued_at`-based queued view; no duration; no async refresh contract.
- `WorkspacePage` single active page + localStorage; no nested routes; `react-router-dom` dead dependency.
- `artifact_path` exposure; `model_id` shown; no per-job permission beyond membership.
- Terminology `algorithm` (`problem_type`) vs `estimator`, `job_type`, `model_name` vs `name`; job `result` schema evolving (old jobs missing `evaluation`/`explainability` → `unavailable`, must keep graceful fallback).
- Not wired to Requirement 1 education or Requirement 2 draft/business objective.

### 5.4 Proposed solution
A **dedicated Training Jobs workspace**, non-breaking, reusing existing components; keep inline project summary minimal and link out. **Not implemented.**
1. **Training Jobs list** — new `training-jobs` `WorkspacePage` (+ optional router route `/training-jobs`); org-wide list; row/card: Job name, Dataset, Target, Problem type, Algorithm, Status, Created, **Duration** (`finished-started`, else `—`; `queued/started` shown), key metrics (R²/MAE/RMSE vs accuracy/precision/recall/F1; `N/A`), key warnings count, short explanation, **View details**. Search + filter (status, problem type, algorithm, dataset, project, date) + sort + **pagination**; empty/loading/error; org scoping + `view_models`.
2. **Job detail workspace** — separate page/route (or `activeJobId` + `navigateWorkspace`; **new browser tab** `window.open`/`Link target=_blank`), not under training screen; reuse `ModelEvaluation`+`ModelExplainability`. **Tabs/sections:** Overview (+business objective), Training configuration (`params`, algorithm, hyperparams, split, random_state, features, `model_name`), Dataset & preparation (`dataset`, inspection reuse, `preparation`, counts, excluded, type overrides, missing, duplicates), Features & target (`feature_schema`, original/transformed, selected/excluded, target-never-feature), Evaluation (Phase 4A; classification vs regression appropriate; held-out), Explainability (Phase 4B), Error analysis (confusion/per-class/actual-vs-predicted/residuals), Warnings & limitations (`warnings`, `unavailable`, not-causation, data quality), Technical details (`job_type`,`result` schema, `message`, timestamps, `error_message`, artifact **name only**, no path/sensitive data; collapsed). **Only show relevant + supported sections.**
3. **Quick preview** — non-blocking side panel/dialog/peek on list (and link from inline): status, problem type, target, algorithm, key metric(s), key warnings, short explanation, **Open full details**.
4. **Adaptive layout** — responsive width; hierarchy; metric cards; **paginated** tables; expandable details; separate detailed report; sticky table headers; horizontal scroll + card fallback; `overflow`; not narrow; consistent `fmt N/A`; async `role=status`/`aria-live`, focus management, keyboard, `aria-expanded`, `aria-label`, no color-only, reduced motion; large-dataset paging + `max-h` + virtualization candidate; `ReportsWorkspace`/`DatasetInspection` patterns reused.
5. **API (additive; no breaking change)** — keep `GET /api/projects/{project}/jobs`; add `GET /api/projects/{project}/jobs/{job}`; add org-wide `GET /api/organizations/{organization}/jobs`; **summary projection** + `?search&status&problem_type&algorithm&dataset_id&project_id&from&to&sort&order&page&per_page`; return `params`,`dataset`,`organization_id`,`project_id`,`dataset_id`,`error_message`,`queued_at`,`started_at`,`finished_at`,`duration`,`has_warnings`,`key_metrics`,`short_explanation`,`relevant_sections`,`relevant`; full `result` in **detail**; **`view_models` permission**; preserve membership + `EnsureActiveUser`; **no artifact path/sensitive data**; `feature_importance`/`explainability` fallbacks; **no migration** (json + existing columns; compute duration).
6. **Naming & router** — align job/list field names with `modelSummary` (`name`,`algorithm`,`problem_type`,`target_column`) while keeping `model_name`/`job_type`; optionally adopt `react-router` for addressable routes (already a dependency). Consider `ModelInsight` naming (see note).
7. **Req1/Req2 tie-in** — Overview references business objective; `not training/not guarantee`; education inside sections; `exploratory` distinction.

### 5.5 Priority
**High.** Directly addresses reported "excessively long … crowded" pain; high reuse; no schema change. List (5.4.1) and detail (5.4.2) first; quick preview + layout/a11y next; API additive last-but-enabling. Should follow Req1 (education) and Req2 (draft/business objective) content but not blocked by them.

### 5.6 Dependencies
- Requirement 1 education content; Requirement 2 `business_objective`/`params`; Phase 4A `ModelEvaluation`; Phase 4B `ModelExplainability`; `DatasetInspection`; `ReportsWorkspace`; `MlJob` + existing columns; `OrganizationAccessService::view_models`; `MlJobService`; `react-router-dom` (already installed); `recharts`; no new dependency; no migration.

### 5.7 Incremental implementation phase
- **Phase 6A:** additive API (detail + org list + projection + filters + pagination + permission + timestamps/duration + `params/dataset`); no breaking change.
- **Phase 6B:** `training-jobs` list page + search/filter/sort/pagination + status + duration + key metrics + **View details**; keep current inline as compact link.
- **Phase 6C:** job **detail workspace** + **tabs** + relevant-only + reuse evaluation/explainability + education; router/new-tab.
- **Phase 6D:** **quick preview** + adaptive layout + pagination + **accessibility** + large-dataset + artifact-path removal from list/detail + `aria-live`.
- **Phase 6E:** optional router adoption + `ModelInsight` naming; align Reports/Prediction links.

### 5.8 Acceptance criteria
- Dedicated Training Jobs list (org-wide) + per-project; appropriate summary incl. name/dataset/target/problem type/algorithm/status/created/duration/key metrics; View details.
- Search/filter/sort/pagination (justified); org scoping + `view_models` + active membership + inactive blocked; **no artifact path/sensitive data**; no breaking change to `POST /train`,`GET jobs`,Models,Prediction.
- Separate detail workspace (route/tab/new-tab); **not under main training screen**; tabbed sections listed; only relevant + supported; classification vs regression appropriate; `evaluation`/`explainability` reused; `feature_schema`/`preparation`; old jobs graceful (`unavailable`,`N/A`, no fabrication); failed jobs show `error_message`.
- Quick preview fields + open-full.
- Responsive, adaptive, hierarchy, metric cards, tables, pagination, expandable, separate report, loading/error/empty, large datasets, accessibility; not excessive scrolling/narrow.
- No new dependency; no migration; `job_type` preserved; `params`/`result` compatibility; Req1/Req2 integrated; existing features preserved.

### 5.9 Testing requirements
- Laravel feature: list projection; ordering; filters; sort; pagination; empty; failed; `params`; `dataset`; `error_message`; `duration`; org isolation (no cross-tenant); `view_models` 403; inactive 403; active membership; no `artifact_path`; detail route; `evaluation`/`explainability` null fallback; `POST /train`,`GET jobs`,`models`,`predictions` regression.
- Frontend: list rendering incl. empty/loading/error; search/filter/sort/pagination; key metric correct per problem type + `N/A`; `N/A`; status; duration; **View details**; quick preview; tabs; relevant-only; classification vs regression; `ModelEvaluation`+`ModelExplainability` reuse; `unavailable`; not-causation; new-tab; a11y keyboard/`aria`/`aria-live`/focus; responsive; `npm run build`/`lint`.
- Python ML regression: `evaluation`,`explainability`,`feature_schema`,`preparation`,`training/test_rows`,`prediction` unchanged.

## 6. Consolidated Gap Register

Severity: **Critical** (blocks core users) / **High** / **Medium** / **Low**. Status: **Gap** / **Partial** / **Exists (reuse)**. "Already covered" = do not duplicate; see cited section. Not implemented.

| ID | Requirement | Area | Current state | Gap / issue | Severity | Priority | Dependencies | Proposed phase | Status |
|----|-------------|------|---------------|-------------|----------|----------|--------------|----------------|--------|
| G1 | R1 | Education | No ML tour/guide; no contextual help; no accessible reference guide; `docs/architecture.md` dev-only; org onboarding only | Novice users assume ML vocabulary; nothing revisitable/optional | High | High | `workspacePages`,`react-router`,Req1 content | 5A/5B/5C | Gap |
| G2 | R1 | Problem type | Bare `<select>`, default `classification`, no inference, no per-target explanation | Problem type not explained w.r.t. dataset/target | High | High | `inferredColumnType`,target info,G1 | 5B + Req2 | Gap |
| G3 | R1 | Same dataset → types | Not stated | Missing key insight | Medium | High | G2 | 5B | Gap |
| G4 | R1 | Concepts coverage | Fragments (`metric_explanations`,`causation`,prep notes,`unavailable`) | What ML/can do/target/features/training/eval/prediction/limits/data-quality not holistically taught | High | High | G1,Phase4A/4B | 5A/5B | Gap |
| G5 | R1 | Optional/non-forcing | No skip/replay/persist; nothing | Experienced users can't bypass; guide not always available | Medium | Medium | `localStorage`,`hasPermission` | 5C | Gap |
| G6 | R1 | Business examples | None in app | No churn/suspicious/late-invoice; no sales/revenue examples | Medium | Medium | G1 | 5A/5B | Gap |
| G7 | R1 | Not-causation | `causation_note`,`not_causation`,"not model predictions; no causation inferred" | Underlying text exists; not part of a taught guide | Low | Medium | G4 | 5B | Partial |
| G8 | R2 | Business questions | None | No proactive dataset-aware suggestions; no grounding check; no "not recommend if no target/support" | High | High | inspection,capability registry,G1 | 5B | Gap |
| G9 | R2 | User objective | No field; no NL assessment | Can't choose suggested or own objective; no feasibility; no suggested config | High | High | G8,`params`,G1 | 5C-a | Gap |
| G10 | R2 | Suggested config | Only `isIdLikeColumn`,`inferredColumnType`; no target scoring | No suggested target/problem type/features/algorithm/limitations/missing info/expected output | High | High | `_create_estimator`,`estimators`,inspection | 5B | Gap |
| G11 | R2 | Prediction vs exploratory | `ReportsWorkspace`+"not model predictions; no causation inferred" separate | Not surfaced in suggestions; no exploratory labeling | Medium | High | `ReportController`,`ReportsWorkspace`,`ProcessOverview` | 5C-a | Partial |
| G12 | R2 | Capability grounding | `_create_estimator`+`estimators`+UI | No single registry; suggestions would drift | Medium | High | `_create_estimator` | 5B | Partial |
| G13 | R2 | Draft Training Preview | Prep preview + "Training summary"; no confirm step; submit→`POST /train` | No review/confirm; missing items; no back/modify; no not-training/not-guarantee; no business objective | High | High | `/prepare`,`prepare_dataset`,G1,G9 | 5C-b | Gap |
| G14 | R2 | Draft contents | Partial (target/features/excluded/type/problem/algorithm; prep counts) | No objective, why-problem-type, why-feature, why-algorithm, training approach, eval approach, expected output, what-next, limitations, not-training, not-guarantee | High | High | G10,G13,Phase4A/4B | 5C-b | Gap |
| G15 | R2 | No duplication | `/prepare`+controls reusable | Draft must reuse, not re-add controls | Low | High | G13 | 5C-b | note |
| G16 | R2 | Persist objective | `params`/`result` json; `project.description` | Not stored today; propose `business_objective` in `params` (no migration) | Medium | Medium | `MlJob.params`,G9,G13 | 5C-c | Gap |
| G17 | R2 | Target/feature hygiene | target-never-feature; `featureCandidates`; `/prepare` checks; ID-like hint | ID-like only flagged; no degenerate-target guard; no leakage warning; no support check | Medium | High | G10 | 5B | Partial |
| G18 | R3 | Dedicated jobs list | inline `Project jobs`; `GET jobs` per project | No dedicated workspace; no org-wide; no `training-jobs` page | High | High | `MlJob`,`OrganizationAccessService`,`workspacePages`,router | 6A/6B | Gap |
| G19 | R3 | List summary | `id,status,job_type,model_name,target_column,result,created_at` | No dataset/project/duration/key metric/warnings/short explanation; full `result`; no projection | High | High | `queued_at`,`started_at`,`finished_at`,`dataset`,`params` | 6A/6B | Gap |
| G20 | R3 | Search/filter/sort/pagination | ordered desc only | None; noted "where justified" | Medium | High | 6A API + 6B UI | 6A/6B | Gap |
| G21 | R3 | Job detail workspace | inline full `ModelEvaluation`+`ModelExplainability` | No separate page/route/tab; no sections; no new-browser-tab | High | High | `ModelEvaluation`,`ModelExplainability`,router | 6C | Gap |
| G22 | R3 | Sections | partial inline (algorithm/problem/metrics/eval) | No Overview/objective,Training config,Dataset&prep,Features&target,Evaluation,Explainability,Error analysis,Warnings&limitations,Technical details; no relevant-only | High | High | Phase4A/4B,`preparation`,`feature_schema`,G9 | 6C | Gap |
| G23 | R3 | Classification vs regression report | `ModelEvaluation` adapts | Workspace-level sectioning/tailoring not applied | Medium | Medium | `ModelEvaluation` | 6C | Partial |
| G24 | R3 | Quick preview | none | No compact peek; no open-full | Medium | Medium | 6B list + `modelSummary` pattern | 6D | Gap |
| G25 | R3 | Adaptive layout | partial responsive/`overflow`/`max-h`/sticky | No adaptive width, paginated tables, card fallback, large-dataset handling | Medium | Medium | `DatasetInspection`,`ReportsWorkspace`,`ModelEvaluation` | 6D | Partial |
| G26 | R3 | Loading/error/empty | partial (`role=alert`, `refresh`, empty) | Inconsistent; no `aria-live`/focus; no async contract | Medium | Medium | 6A/6B | 6D | Partial |
| G27 | R3 | Accessibility | `aria-*`,`role`,`title`,keyboard,no-color-only partial | No tabs/focus management, no `aria-live`, no skip-links, incomplete labeling | Medium | Medium | 6C/6D | 6D | Partial |
| G28 | R3 | Routing | `react-router-dom` installed, unused; `WorkspacePage`+`localStorage` | No addressable job route; no new-tab | Medium | Medium | `main.tsx`,`App` | 6C/6E | Gap |
| G29 | R3 | Permissions/isolation | jobs checks membership only; others `view_models`; org-scoped | **`GET jobs` not `view_models`**; preserve `EnsureActiveUser` | Medium | High | `OrganizationAccessService`,`MlJob` | 6A | Partial |
| G30 | R3 | Sensitive data | `modelSummary` no path; `PredictionController` checks | **inline job displays `artifact_path`**; ensure new workspace omits; no sensitive data | Medium | High | `modelSummary`,`isUsableModel`,artifact `{id}.joblib` | 6A/6D | Partial |
| G31 | R3 | API shape | full `result`; `MlJob` has `params`,`error_message`,timestamps,`dataset` | Not returned by `jobs`; no `duration`; no `name`/`algorithm` alignment | Medium | High | `MlJob`,`MlJobService` | 6A | Gap |
| G32 | R3 | Job fields | `queued_at/started_at/finished_at`,`error_message`,`params`,`job_type`,`model_name` | Not exposed in `jobs`; `job_type` always `training` | Medium | High | `ml_jobs` | 6A | Gap |
| G33 | R3 | Old/partial results | `evaluation`/`explainability` `null`,`[]`; `unavailable`; `N/A`; `isUsableModel` | Keep graceful fallback; no fabrication; relevant-only | Low | High | Phase4A/4B,`isUsableModel` | 6C/6D | Exists |
| G34 | R3 | Reuse evaluation/explainability | `ModelEvaluation`,`ModelExplainability`,`ReportsWorkspace`,`PredictionResults`,`ProcessOverview`,`Dashboard`,`DatasetInspection` | Not workspace-organized; must reuse not rebuild | Low | High | existing components | 6C/6D | Exists |
| G35 | R3 | No new dependency/migration | `react-router-dom`,`recharts`,json columns,existing `MlJob` | Keep; no schema change required | Low | High | 6A | all | note |
| G36 | R1/R3 | Education inside workspace | `metric_explanations`,`causation`; no section help | Tie Req1 help + Req2 objective + "not training/guarantee" into job detail/list | Medium | Medium | G1,G4,G9,G21,G22 | 5B/6C | Gap |
| G37 | Naming | ModelInsight vs ModelForge | README/docs `ModelForge`, `modelforge_*`, `Start-ModelForge.cmd`, app `ML_model`; requirements say ModelInsight | Inconsistent user/product name | Low | Low | docs,localStorage keys (non-breaking rename),`Start-ModelForge.cmd` preserved | 6E | Gap |
| G38 | R1/R2/R3 | i18n/a11y baseline | hardcoded English; partial aria | No i18n; baseline a11y needed across new UI | Low | Low | content layer | 5C/6D | note |

**Already covered / reuse (not duplicated):** Phase 1 inspection + `quality_warnings` + preview; Phase 2 feature/target selection + `feature_schema`; Phase 3 preparation + `/prepare` + `preparation` + `original` untouched; Phase 4A evaluation + `metric_explanations` + `N/A`; Phase 4B `ModelExplainability` + `explainability` + `feature_importance` + not-causation + unavailable; prediction studio; `ReportsWorkspace` exploratory + not-causation; `Dashboard` totals; `ProcessOverview`; org auth/tenancy + `EnsureActiveUser` + no artifact leakage. Gaps G7/G23/G33/G34 are enhancements of existing pieces, not re-implementations.

## 7. Proposed roadmap (incremental, non-breaking; **not implemented**)

Ordered by user impact + reuse; no new dependency; no migration required; preserve all current contracts & phases. Requirements **do not** ask to implement; this is sequencing.

- **Phase 5A — Education foundation (Req1).** `docs/user-guide.md` + `HelpCenter` + `help` `WorkspacePage` (+ optional router `/help`) + `InfoHint` + glossary + revisitable optional tour skeleton (skip/replay/`localStorage`). No backend. *(G1,G4,G6,G38)*
- **Phase 5B — Dataset-aware suggestions (Req2a + Req1 tie-in).** Capability registry; pure `suggest`/`SuggestionService`; target scoring + exclusions; problem-type & algorithm recommendations; feature/exclusion; exploratory labeling + Reports link; grounded business-question templates; problem-type "why"; no external AI. *(G2,G3,G8,G10,G11,G12,G17,G36; partial G7)*
- **Phase 5C — Business objective + Draft Training (Req2b + Req1/Req3 tie-in).** Optional natural-language objective + rule-based feasibility; suggested config; pick-suggested or own; **Draft Training / Training Preview** review-confirm reusing `/prepare`+preview+controls; `not actual training`/`not guarantee`; back/modify/confirm; `business_objective` in `params` (no migration); education integrated. *(G9,G13,G14,G15,G16,G36; builds G8/G10)*
- **Phase 6A — Jobs API (Req3a; enables Req3).** Additive `GET /projects/{project}/jobs/{job}` + org-wide `GET /organizations/{org}/jobs`; summary projection; `params`,`dataset`,`organization/project/dataset ids`,`error_message`,timestamps,`duration`,`has_warnings`,`key_metrics`,`short_explanation`,`relevant_sections`; filters/search/sort/pagination; `view_models`; membership + `EnsureActiveUser`; **no artifact path**; no breaking change. *(G18,G19,G20,G29,G30,G31,G32,G35)*
- **Phase 6B — Training Jobs list workspace (Req3a).** `training-jobs` `WorkspacePage`/router route; org-wide list; summary row/card incl. name/dataset/target/problem type/algorithm/status/created/duration/key metrics; search/filter/sort/pagination; empty/loading/error; **View details**; keep inline `Project jobs` minimal + link. *(G18,G19,G20)*
- **Phase 6C — Job detail workspace (Req3b).** Separate page/route (+ optional new browser tab); tabs/sections listed; relevant-only; classification-vs-regression; **reuse `ModelEvaluation` + `ModelExplainability`**; `feature_schema`+`preparation`; `feature_importance`; warnings/limitations; technical collapsed; old/partial graceful; Req1/Req2 content; failed `error_message`. *(G21,G22,G23,G28,G33,G34,G36)*
- **Phase 6D — Quick preview + adaptive layout + a11y (Req3c).** Quick preview + open-full; responsive width; hierarchy; metric cards; paginated tables + sticky + scroll + card fallback; expandable; separate report; loading/error/empty; large datasets; keyboard/`aria`/`aria-live`/focus/no-color-only; remove `artifact_path` from list/detail; reduced motion. *(G24,G25,G26,G27,G30,G38)*
- **Phase 6E — Convergence.** Adopt `react-router` (already dependency) for addressable job routes; align names (`name/algorithm/problem_type`); optional `ModelInsight` naming (keep `Start-ModelForge.cmd`; non-breaking `modelforge_*`→migration-free alias); link Req1 help + Req2 draft + Req3 workspace + `ReportsWorkspace` + Prediction + `ProcessOverview`. *(G28,G37)*

**Cross-cutting (every phase):** no new external AI; no new dependency; no schema/migration requirement; preserve multi-tenant org isolation + `organization_memberships` + active membership + `EnsureActiveUser` + `OrganizationAccessService`; `train_models`/`view_models`/`view_reports`; no artifact-path/sensitive-data exposure; no change to `POST /train`,`/prepare`,`GET jobs`,Models,Prediction,Python `_create_estimator`,`prepare_dataset`,`feature_schema`,Phase 4A/4B payloads; original dataset untouched; `random_state=42`,80/20,stratified classification; `N/A`/`unavailable`,no fabricated zeros; not-causation; `PredictionFeature`,old-model graceful; `workspacePages` permission; i18n-ready copy; tests (Laravel feature, Python unit, frontend RTL/E2E, a11y) + `npm run build`/`lint` + Pint; **no commit/push** (requirement); no unrelated refactoring.

**Dependencies summary:** Req1 → Req2 (objective/education) → Req2 → Req3 (`business_objective`, evaluation/explainability shown in job detail); Req3 depends on Phase 4A/4B + `MlJob` + `OrganizationAccessService`; none block current `POST /train`; `react-router-dom`,`recharts`,`DatasetInspection`,`ReportsWorkspace`,`ModelEvaluation`,`ModelExplainability`,`Dashboard`,`ProcessOverview`,`MlJobService`,`OrganizationAccessService`,`DatasetAnalysisService`,`_create_estimator`,`feature_schema` reused.

---

## 8. Cross-cutting constraints honored (preserve)

Multi-tenant `organization_id` + scoped queries; `organization_memberships` + active; `EnsureActiveUser`; `OrganizationAccessService` roles `organization_owner/organization_admin/organization_member` + custom roles + `train_models/view_models/view_reports/...`; **not** frontend-only; no self-escalation; inactive blocked; no artifact-path/sensitive data in new outputs; `original` dataset preserved; Phase 1-3 prep preserved; `params.preparation`,`feature_schema`,`prepare_dataset`,`SimpleImputer`,`OneHotEncoder`,`StandardScaler`,`original` unchanged; Phase 4A unchanged; Phase 4B unchanged + not-causation + unavailable + old-model `null/[]`; predictions + `feature_schema` + `feature_importance` reused; `MlJob.result`; no migration; no new dependency; `Start-ModelForge.cmd` preserved; no commit/push; no unrelated refactoring; graceful old-job/missing-data.

---

## 9. Audit outputs

- This file integrates Requirements 1-3 as sections **3/4/5**, per-requirement analysis (existing/reuse, genuinely missing, usability/architectural issues, proposed solution, **priority**, **dependencies**, **incremental phase**, **acceptance criteria**, **testing**), **consolidated Gap Register** (§6), and **proposed roadmap** (§7), avoiding duplicates (explicitly marked `Exists (reuse)` / `Already covered`). 
- **Do not implement during this audit.** No code, schema, dependency, migration, or test changes were made; no commit/push.

<!-- Audit complete. -->





