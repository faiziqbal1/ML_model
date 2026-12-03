from __future__ import annotations

import csv
import logging
import math
import os
import pickle
from io import BytesIO, StringIO
from pathlib import Path
from typing import Any
from uuid import UUID
from zipfile import BadZipFile

import joblib
import numpy as np
import pandas as pd
import sklearn
from openpyxl.utils.exceptions import InvalidFileException
from sklearn.ensemble import RandomForestClassifier, RandomForestRegressor
from sklearn.compose import ColumnTransformer
from sklearn.impute import SimpleImputer
from sklearn.linear_model import LinearRegression, LogisticRegression
from sklearn.metrics import (
    accuracy_score,
    confusion_matrix,
    f1_score,
    mean_absolute_error,
    mean_squared_error,
    precision_score,
    r2_score,
    recall_score,
)
from sklearn.model_selection import train_test_split
from sklearn.pipeline import Pipeline
from sklearn.preprocessing import OneHotEncoder, StandardScaler
from sklearn.tree import DecisionTreeClassifier, DecisionTreeRegressor
from xlrd.biffh import XLRDError


logger = logging.getLogger(__name__)


class TrainingError(ValueError):
    """Raised when a dataset or training request cannot produce a valid model."""


class DatasetLimitError(TrainingError):
    """Raised when dataset rows, columns, or cells exceed processing limits."""


class PredictionError(ValueError):
    """Raised when prediction input does not match a saved model."""


class PredictionLimitError(PredictionError):
    """Raised when prediction rows, columns, or cells exceed processing limits."""


class ModelArtifactNotFound(FileNotFoundError):
    """Raised when the requested private model artifact is unavailable."""


ARTIFACT_SCHEMA_VERSION = 1


class ModelArtifactError(RuntimeError):
    """Raised when a saved model artifact cannot be safely loaded."""


def _normalize_column_names(columns: Any) -> list[str]:
    return [str(column).replace("\ufeff", "").strip() for column in columns]


def _validate_column_names(columns: list[str], error_type: type[ValueError]) -> None:
    if len(columns) == 0 or any(column == "" for column in columns):
        raise error_type("The dataset has an empty or missing column header.")
    if any(column.lower().startswith("unnamed:") for column in columns):
        raise error_type("The dataset has an invalid unnamed column header.")
    if len(columns) != len(set(columns)):
        raise error_type("The dataset contains duplicate column names.")


def _validate_csv_shape(
    decoded: str,
    max_rows: int | None,
    max_columns: int | None,
    max_cells: int | None,
    error_type: type[ValueError],
    strict: bool = False,
) -> None:
    reader = csv.reader(StringIO(decoded), strict=strict)
    header = next(reader, [])
    column_count = len(header)
    cell_count = column_count
    row_count = 0
    if max_columns is not None and column_count > max_columns:
        raise error_type(f"The dataset exceeds the {max_columns}-column limit.")
    for row in reader:
        row_count += 1
        row_cell_count = len(row)
        column_count = max(column_count, row_cell_count)
        cell_count += row_cell_count
        if max_rows is not None and row_count > max_rows:
            raise error_type(f"The dataset exceeds the {max_rows}-row limit.")
        if max_columns is not None and column_count > max_columns:
            raise error_type(f"The dataset exceeds the {max_columns}-column limit.")
        if max_cells is not None and cell_count > max_cells:
            raise error_type(f"The dataset exceeds the {max_cells}-cell limit.")


def _validate_frame_limits(
    frame: pd.DataFrame,
    max_rows: int | None,
    max_columns: int | None,
    max_cells: int | None,
    error_type: type[ValueError],
) -> None:
    row_count = int(len(frame))
    column_count = int(len(frame.columns))
    cell_count = (row_count + 1) * column_count  # include the header in total-cell accounting
    if max_rows is not None and row_count > max_rows:
        raise error_type(f"The dataset exceeds the {max_rows}-row limit.")
    if max_columns is not None and column_count > max_columns:
        raise error_type(f"The dataset exceeds the {max_columns}-column limit.")
    if max_cells is not None and cell_count > max_cells:
        raise error_type(f"The dataset exceeds the {max_cells}-cell limit.")


def read_dataset(
    contents: bytes,
    filename: str,
    max_rows: int | None = None,
    max_columns: int | None = None,
    max_cells: int | None = None,
) -> pd.DataFrame:
    extension = Path(filename).suffix.lower()
    stream = BytesIO(contents)

    try:
        if extension == ".csv":
            # L-2: match prediction CSV handling: UTF-8 BOM + safe header normalization/validation.
            decoded = contents.decode("utf-8-sig")
            raw_header = next(csv.reader(StringIO(decoded)), [])
            raw_header = _normalize_column_names(raw_header)
            _validate_column_names(raw_header, TrainingError)
            # Count/validate structure before pandas materializes the full CSV; nrows bounds parsed output.
            _validate_csv_shape(decoded, max_rows, max_columns, max_cells, DatasetLimitError)
            stream = BytesIO(contents)
            frame = pd.read_csv(stream, encoding="utf-8-sig", nrows=max_rows + 1 if max_rows is not None else None)
            frame.columns = _normalize_column_names(frame.columns)
            _validate_column_names(frame.columns, TrainingError)
            _validate_frame_limits(frame, max_rows, max_columns, max_cells, DatasetLimitError)
            return frame
        if extension in {".xlsx", ".xls"}:
            frame = pd.read_excel(stream, nrows=max_rows + 1 if max_rows is not None else None)
            frame.columns = _normalize_column_names(frame.columns)
            _validate_column_names(frame.columns, TrainingError)
            _validate_frame_limits(frame, max_rows, max_columns, max_cells, DatasetLimitError)
            return frame
    except TrainingError:
        raise
    except (
        csv.Error,
        ImportError,
        InvalidFileException,
        OSError,
        TypeError,
        ValueError,
        UnicodeDecodeError,
        XLRDError,
        BadZipFile,
        pd.errors.ParserError,
    ) as error:
        raise TrainingError("The uploaded dataset could not be parsed.") from error

    raise TrainingError("Training supports CSV, XLSX, and XLS datasets.")


def train_model(
    frame: pd.DataFrame,
    job_id: UUID,
    target_column: str,
    problem_type: str,
    model_name: str,
    params: dict[str, Any],
    artifacts_dir: Path,
) -> dict[str, Any]:
    if frame.empty or frame.shape[1] < 2:
        raise TrainingError("The dataset must contain rows, a target, and at least one feature.")
    if frame.columns.duplicated().any():
        raise TrainingError("The dataset contains duplicate column names.")
    if target_column not in frame.columns:
        raise TrainingError(f"Target column '{target_column}' was not found in the dataset.")

    requested_features = params.get("features")
    preparation = params.get("preparation") or {}
    if not isinstance(preparation, dict):
        raise TrainingError("preparation must be an object.")

    requested_estimator = params.get("estimator")
    if not isinstance(requested_estimator, str) or requested_estimator.strip() == "":
        requested_estimator = None
    # M-2: never infer the algorithm from the user-facing model_name; only params.estimator selects it.
    estimator_name = str(requested_estimator or "random_forest").strip().lower().replace(" ", "_")
    estimator_name = {
        "linear": "linear_regression",
        "linearregression": "linear_regression",
        "decisiontree": "decision_tree",
        "randomforest": "random_forest",
        "logistic": "logistic_regression",
        "logisticregression": "logistic_regression",
    }.get(estimator_name, estimator_name)

    temporal_validation = params.get("temporal_validation")
    if _temporal_mode(temporal_validation) != "off":
        return _train_temporal(
            frame=frame,
            job_id=job_id,
            target_column=target_column,
            problem_type=problem_type,
            model_name=model_name,
            params=params,
            artifacts_dir=artifacts_dir,
            estimator_name=estimator_name,
            preparation=preparation,
        )

    X_train, X_test, y_train, y_test, feature_schema, preparation_report = _prepare_split_first(
        frame=frame,
        target_column=target_column,
        requested_features=requested_features,
        preparation=preparation,
        problem_type=problem_type,
    )
    feature_names = [item["name"] for item in feature_schema]
    X_train = X_train.loc[:, feature_names].copy()
    X_test = X_test.loc[:, feature_names].copy()
    numeric_columns = [item["name"] for item in feature_schema if item["type"] == "number"]

    try:
        estimator = _create_estimator(estimator_name, problem_type, params)
    except TrainingError:
        raise
    except (TypeError, ValueError) as error:
        raise TrainingError(f"Invalid parameters for {estimator_name}: {error}") from error
    transformers: list[tuple[str, Pipeline, list[str]]] = []
    for column in feature_names:
        if column in numeric_columns:
            strategy = _numeric_imputation_strategy(column, preparation)
            transformers.append(
                (
                    f"numeric_{len(transformers)}",
                    Pipeline([("imputer", SimpleImputer(strategy=strategy)), ("scaler", StandardScaler())]),
                    [column],
                ),
            )
        else:
            transformers.append(
                (
                    f"categorical_{len(transformers)}",
                    Pipeline([("imputer", SimpleImputer(strategy="most_frequent")), ("encoder", OneHotEncoder(handle_unknown="ignore"))]),
                    [column],
                ),
            )

    pipeline = Pipeline(
        [
            ("preprocessor", ColumnTransformer(transformers)),
            ("model", estimator),
        ],
    )

    try:
        pipeline.fit(X_train, y_train)
        predictions = pipeline.predict(X_test)
    except (TypeError, ValueError) as error:
        raise TrainingError(f"Model training failed: {error}") from error

    # M-5: surface non-convergence instead of silently reporting a completed model.
    convergence_warnings: list[str] = []
    if estimator_name == "logistic_regression":
        fitted_model = pipeline.named_steps.get("model")
        n_iter_values = np.atleast_1d(getattr(fitted_model, "n_iter_", [])).astype(float)
        n_iter = int(np.max(n_iter_values)) if n_iter_values.size else 0
        max_iter = int(getattr(fitted_model, "max_iter", 1000))
        converged = n_iter < max_iter
        if not converged:
            convergence_warnings.append(
                f"Logistic regression did not converge: n_iter={n_iter} reached max_iter={max_iter}; metrics/predictions may be unreliable."
            )
    else:
        converged = True

    if problem_type == "classification":
        metrics = {
            "accuracy": _safe_float(accuracy_score(y_test, predictions)),
            "precision_weighted": _safe_float(precision_score(y_test, predictions, average="weighted", zero_division=np.nan)),
            "recall_weighted": _safe_float(recall_score(y_test, predictions, average="weighted", zero_division=np.nan)),
            "f1_weighted": _safe_float(f1_score(y_test, predictions, average="weighted", zero_division=np.nan)),
            # M-4: expose macro + micro alongside weighted; undefined -> null, not 0.
            "precision_macro": _safe_float(precision_score(y_test, predictions, average="macro", zero_division=np.nan)),
            "recall_macro": _safe_float(recall_score(y_test, predictions, average="macro", zero_division=np.nan)),
            "f1_macro": _safe_float(f1_score(y_test, predictions, average="macro", zero_division=np.nan)),
            "precision_micro": _safe_float(precision_score(y_test, predictions, average="micro", zero_division=np.nan)),
            "recall_micro": _safe_float(recall_score(y_test, predictions, average="micro", zero_division=np.nan)),
            "f1_micro": _safe_float(f1_score(y_test, predictions, average="micro", zero_division=np.nan)),
        }
    else:
        metrics = {
            "r2": _safe_float(r2_score(y_test, predictions)),
            "mae": _safe_float(mean_absolute_error(y_test, predictions)),
            "rmse": _safe_float(np.sqrt(mean_squared_error(y_test, predictions))),
        }

    evaluation = _build_evaluation(
        problem_type=problem_type,
        estimator_name=estimator_name,
        y_test=y_test,
        predictions=predictions,
        metrics=metrics,
        train_count=int(len(y_train)),
        test_count=int(len(y_test)),
        test_size=int(preparation_report.get("requested_test_size", len(y_test))),
        stratified=problem_type == "classification",
        no_identical_row_in_train_and_test=_no_identical_row_in_train_and_test(X_train, y_train, X_test, y_test),
    )
    if convergence_warnings:
        evaluation["warnings"].extend(convergence_warnings)
    evaluation["converged"] = converged

    explainability = _build_explainability(
        pipeline=pipeline,
        estimator_name=estimator_name,
        problem_type=problem_type,
        feature_names=[str(column) for column in feature_names],
    )

    artifacts_dir.mkdir(parents=True, exist_ok=True)
    artifact_name = f"{job_id}.joblib"
    artifact_path = artifacts_dir / artifact_name
    temporary_path = artifacts_dir / f".{job_id}.joblib.tmp"
    artifact_existed = artifact_path.exists() or artifact_path.is_symlink()
    if artifact_existed:
        raise TrainingError("The model artifact already exists.")
    temporary_existed = temporary_path.exists() or temporary_path.is_symlink()
    if temporary_existed:
        raise TrainingError("The model artifact temporary file already exists.")
    created_by_this_call = False
    setattr(pipeline, "modelforge_model_id", str(job_id))
    setattr(pipeline, "modelforge_artifact_schema_version", ARTIFACT_SCHEMA_VERSION)
    setattr(pipeline, "modelforge_sklearn_version", sklearn.__version__)
    # feature_schema is training-derived from _prepare_split_first; preserve saved-model compatibility.

    result = {
        "status": "completed",
        "model_id": str(job_id),
        "artifact_path": artifact_name,
        "model_name": model_name,
        "estimator": estimator_name,
        "problem_type": problem_type,
        "target_column": target_column,
        "feature_schema": feature_schema,
        "preparation": preparation_report,
        "training_rows": int(len(y_train)),
        "test_rows": int(len(y_test)),
        "metrics": metrics,
        "evaluation": evaluation,
        "explainability": explainability,
        "feature_importance": explainability.get("feature_importance", []),
    }
    try:
        created_by_this_call = True
        joblib.dump(pipeline, temporary_path)
        os.replace(temporary_path, artifact_path)
        return result
    except BaseException as error:
        # L-3: remove only files created by this call; never remove a pre-existing/successful artifact.
        _cleanup_new_artifact(temporary_path)
        if created_by_this_call and not artifact_existed:
            _cleanup_new_artifact(artifact_path)
        if isinstance(error, (OSError, TypeError, ValueError)):
            raise TrainingError("The trained model could not be saved.") from error
        raise


def _cleanup_new_artifact(artifact_path: Path) -> None:
    try:
        if artifact_path.is_symlink() or artifact_path.exists():
            artifact_path.unlink(missing_ok=True)
    except OSError:
        logger.exception("Failed to remove newly created training artifact/temporary file: %s", artifact_path)


def cleanup_training_artifact(job_id: UUID, artifacts_dir: Path) -> bool:
    """Remove only `<job_id>.joblib`, called for a job known to have created a new artifact."""
    artifacts_root = artifacts_dir.resolve()
    artifact_path = artifacts_dir / f"{job_id}.joblib"
    # Job IDs are UUIDs; still verify the resolved parent and never follow a symlink outside the artifacts root.
    if artifact_path.resolve(strict=False).parent != artifacts_root:
        logger.error("Refusing artifact cleanup outside artifacts directory for job %s.", job_id)
        return False

    try:
        if not artifact_path.is_symlink() and not artifact_path.exists():
            return False
        artifact_path.unlink(missing_ok=True)
        return not artifact_path.exists() and not artifact_path.is_symlink()
    except OSError:
        logger.exception("Failed to remove newly created training artifact for job %s.", job_id)
        return False


def prepare_dataset(
    frame: pd.DataFrame,
    target_column: str,
    requested_features: list[str] | None,
    preparation: dict[str, Any],
    problem_type: str,
    temporal_validation: Any = None,
) -> tuple[pd.DataFrame, list[dict[str, str]], dict[str, Any]]:
    if frame.empty or frame.shape[1] < 2:
        raise TrainingError("The dataset must contain rows, a target, and at least one feature.")
    if frame.columns.duplicated().any():
        raise TrainingError("The dataset contains duplicate column names.")
    if target_column not in frame.columns:
        raise TrainingError(f"Target column '{target_column}' was not found in the dataset.")
    if problem_type not in {"classification", "regression"}:
        raise TrainingError("Problem type must be 'classification' or 'regression'.")

    if _temporal_mode(temporal_validation) != "off":
        return _prepare_temporal_preview(
            frame=frame,
            target_column=target_column,
            requested_features=requested_features,
            preparation=preparation,
            problem_type=problem_type,
            temporal_validation=temporal_validation,
        )

    original_row_count = int(len(frame))
    raw_features = [column for column in frame.columns if column != target_column]
    if requested_features is not None:
        if not isinstance(requested_features, list) or not requested_features:
            raise TrainingError("Select at least one feature column.")
        if any(not isinstance(feature, str) or feature == "" for feature in requested_features):
            raise TrainingError("Feature columns must be non-empty strings.")
        if len(set(requested_features)) != len(requested_features):
            raise TrainingError("Feature columns must not contain duplicates.")
        if target_column in requested_features:
            raise TrainingError("The target column cannot also be a feature.")
        unknown_features = sorted(set(requested_features) - set(raw_features))
        if unknown_features:
            raise TrainingError(f"Unknown feature columns: {', '.join(unknown_features)}.")
        selected_features = list(requested_features)
    else:
        selected_features = list(raw_features)

    if not selected_features:
        raise TrainingError("Select at least one eligible feature column.")

    duplicate_handling = preparation.get("duplicate_handling", "keep")
    if duplicate_handling not in {"keep", "remove_duplicates"}:
        raise TrainingError("duplicate_handling must be 'keep' or 'remove_duplicates'.")
    missing_config = preparation.get("missing", {})
    type_overrides = preparation.get("type_overrides", {})
    if not isinstance(missing_config, dict) or not isinstance(type_overrides, dict):
        raise TrainingError("missing and type_overrides must be objects.")
    unknown_missing = sorted(set(missing_config) - set(frame.columns))
    if unknown_missing:
        raise TrainingError(f"Unknown missing-value columns: {', '.join(unknown_missing)}.")
    unknown_types = sorted(set(type_overrides) - set(frame.columns))
    if unknown_types:
        raise TrainingError(f"Unknown type-override columns: {', '.join(unknown_types)}.")
    for value in type_overrides.values():
        if value not in {"numeric", "categorical"}:
            raise TrainingError("Column types must be 'numeric' or 'categorical'.")

    working = frame.copy(deep=True)
    for column in working.columns:
        if working[column].dtype == object or pd.api.types.is_string_dtype(working[column].dtype):
            working[column] = working[column].map(lambda value: np.nan if isinstance(value, str) and value.strip() == "" else value)

    duplicate_rows = int(working.duplicated(keep="first").sum())
    duplicate_rows_removed = 0

    working = _normalize_missing(working)
    original_after_duplicates = int(len(working))
    missing_target_mask = working[target_column].isna()
    missing_target_removed = int(missing_target_mask.sum())
    working = working.loc[~missing_target_mask].copy()
    if working.empty:
        raise TrainingError("The target column has no usable values.")

    # Validate and convert every target/feature before dropping missing rows so invalid values are never silently discarded.
    columns_to_convert = [target_column, *selected_features]
    for column in columns_to_convert:
        override = type_overrides.get(column)
        inferred = _inferred_column_type(working[column])
        column_type = override or inferred
        if column == target_column and problem_type == "regression":
            column_type = "numeric"
        # L-1: classification labels stay categorical; numeric-looking class labels are not coerced to numbers.
        if column == target_column and problem_type == "classification":
            column_type = "categorical"
        working[column] = _convert_column(working[column], column_type, column)

    # M-1/M-7: detect/remove duplicates after missing-value normalization + type conversion.
    duplicate_rows = int(working.duplicated(keep="first").sum())
    if duplicate_handling == "remove_duplicates":
        before_duplicate_removal = len(working)
        working = working.drop_duplicates(keep="first").copy()
        duplicate_rows_removed = before_duplicate_removal - len(working)

    missing_rows_removed = 0
    missing_values_removed = 0
    for column in selected_features:
        override = type_overrides.get(column)
        column_type = override or _inferred_column_type(working[column])
        strategy = _missing_strategy(column, column_type, missing_config)
        if strategy == "remove_rows":
            mask = working[column].isna()
            rows_before = len(working)
            missing_values_removed += int(mask.sum())
            working = working.loc[~mask].copy()
            missing_rows_removed += rows_before - len(working)

    # Re-check target after type conversion/row filtering; never impute target.
    missing_target_mask = working[target_column].isna()
    extra_target_removed = int(missing_target_mask.sum())
    missing_target_removed += extra_target_removed
    working = working.loc[~missing_target_mask].copy()
    if working.empty:
        raise TrainingError("No rows remain after preparation.")

    selected_features = [column for column in selected_features if column in working.columns]
    prepared = working.loc[:, [target_column, *selected_features]].copy()
    for column in selected_features:
        if not prepared[column].notna().any():
            raise TrainingError(f"Selected feature '{column}' has no usable values.")

    numeric_columns = prepared.loc[:, selected_features].select_dtypes(include=["number"]).columns.tolist()
    feature_schema = [{"name": str(column), "type": "number" if column in numeric_columns else "category"} for column in selected_features]

    missing_values_before = int(sum(int(working[column].isna().sum()) for column in [target_column, *selected_features]))
    missing_values_remaining = int(sum(int(prepared[column].isna().sum()) for column in [target_column, *selected_features]))
    excluded_columns = [str(column) for column in frame.columns if column not in [target_column, *selected_features]]
    warnings: list[str] = []
    if duplicate_rows and duplicate_handling == "keep":
        warnings.append(f"{duplicate_rows} exact duplicate row(s) retained.")
    if missing_target_removed:
        warnings.append(f"{missing_target_removed} row(s) removed because the target is missing.")
    if missing_values_remaining:
        warnings.append(f"{missing_values_remaining} missing value(s) will be handled by model imputation; the target is never imputed.")
    warnings.extend(_leakage_warnings(prepared, target_column, selected_features, problem_type))

    preview_rows = [
        {str(column): _json_scalar(value) for column, value in record.items()}
        for record in prepared.head(10).to_dict(orient="records")
    ]

    report = {
        "original_row_count": original_row_count,
        "resulting_row_count": int(len(prepared)),
        "original_after_duplicates": original_after_duplicates,
        "duplicate_rows": duplicate_rows,
        "duplicate_rows_detected": duplicate_rows,
        "duplicate_rows_removed": duplicate_rows_removed,
        "duplicate_handling": duplicate_handling,
        "missing_values_before": missing_values_before,
        "missing_values_handled": int(missing_values_before - missing_values_remaining),
        "missing_values_remaining": missing_values_remaining,
        "remaining_missing_values": missing_values_remaining,
        "missing_target_removed": missing_target_removed,
        "missing_rows_removed": missing_rows_removed,
        "missing_values_removed": missing_values_removed,
        "rows_removed": original_row_count - int(len(prepared)),
        "target": str(target_column),
        "features": [str(column) for column in selected_features],
        "excluded_columns": excluded_columns,
        "type_overrides": dict(type_overrides),
        "missing_strategies": dict(missing_config),
        "feature_schema": feature_schema,
        "preview_columns": [target_column, *selected_features],
        "preview_rows": preview_rows,
        "warnings": warnings,
        "valid": True,
    }

    return prepared, feature_schema, report


def _leakage_warnings(
    prepared: pd.DataFrame,
    target_column: str,
    selected_features: list[str],
    problem_type: str,
) -> list[str]:
    # M-3: reliably detect obvious proxy leakage; do NOT claim full leakage detection.
    warnings: list[str] = []
    target = prepared[target_column]
    target_obj = target.astype(object)
    target_numeric = pd.to_numeric(target, errors="coerce")
    target_numeric_finite = target_numeric.notna() & np.isfinite(target_numeric.astype(float))
    name_hints = ("target", "label", "outcome", "result", "predicted", "prediction", "actual", "ground_truth", "groundtruth", "leak")
    for feature in selected_features:
        if feature not in prepared.columns:
            continue
        series = prepared[feature]
        lowered = feature.strip().lower()
        if any(hint in lowered for hint in name_hints):
            warnings.append(f"Feature '{feature}' has a name suggesting target/post-outcome information; verify it is known before prediction and not leakage.")
        # exact copy of target (after normalization/conversion)
        if series.astype(object).reset_index(drop=True).equals(target_obj.reset_index(drop=True)):
            warnings.append(f"Feature '{feature}' is identical to target '{target_column}'; this is target leakage.")
            continue
        # perfect numeric association
        feature_numeric = pd.to_numeric(series, errors="coerce")
        feature_numeric_finite = feature_numeric.notna() & np.isfinite(feature_numeric.astype(float))
        mask = target_numeric_finite & feature_numeric_finite
        if int(mask.sum()) >= 3:
            left = feature_numeric[mask].to_numpy(dtype=float)
            right = target_numeric[mask].to_numpy(dtype=float)
            if np.std(left) > 0 and np.std(right) > 0:
                corr = float(np.corrcoef(left, right)[0, 1])
                if math.isfinite(corr) and abs(corr) >= 0.999999:
                    warnings.append(f"Feature '{feature}' has perfect numeric association with target '{target_column}'; verify no target leakage.")
                    continue
        # perfect categorical association (1-1)
        pair = pd.DataFrame({"f": series, "t": target}).dropna()
        if len(pair) >= 3 and pair["f"].nunique() > 1 and pair["t"].nunique() > 1:
            f_to_t = pair.groupby("f", dropna=False)["t"].nunique().max()
            t_to_f = pair.groupby("t", dropna=False)["f"].nunique().max()
            if f_to_t == 1 and t_to_f == 1:
                warnings.append(f"Feature '{feature}' has a one-to-one relationship with target '{target_column}'; verify no target leakage.")
    return warnings


def _prepare_split_first(
    frame: pd.DataFrame,
    target_column: str,
    requested_features: list[str] | None,
    preparation: dict[str, Any],
    problem_type: str,
) -> tuple[pd.DataFrame, pd.DataFrame, pd.Series, pd.Series, list[dict[str, str]], dict[str, Any]]:
    # M-7: raw data is split before any feature type inference/conversion; only X_train is inspected for schema.
    if frame.empty or frame.shape[1] < 2:
        raise TrainingError("The dataset must contain rows, a target, and at least one feature.")
    if frame.columns.duplicated().any():
        raise TrainingError("The dataset contains duplicate column names.")
    if target_column not in frame.columns:
        raise TrainingError(f"Target column '{target_column}' was not found in the dataset.")
    if problem_type not in {"classification", "regression"}:
        raise TrainingError("Problem type must be 'classification' or 'regression'.")

    original_row_count = int(len(frame))
    raw_features = [column for column in frame.columns if column != target_column]
    if requested_features is not None:
        if not isinstance(requested_features, list) or not requested_features:
            raise TrainingError("Select at least one feature column.")
        if any(not isinstance(feature, str) or feature == "" for feature in requested_features):
            raise TrainingError("Feature columns must be non-empty strings.")
        if len(set(requested_features)) != len(requested_features):
            raise TrainingError("Feature columns must not contain duplicates.")
        if target_column in requested_features:
            raise TrainingError("The target column cannot also be a feature.")
        unknown_features = sorted(set(requested_features) - set(raw_features))
        if unknown_features:
            raise TrainingError(f"Unknown feature columns: {', '.join(unknown_features)}.")
        selected_features = list(requested_features)
    else:
        selected_features = list(raw_features)
    if not selected_features:
        raise TrainingError("Select at least one eligible feature column.")

    duplicate_handling = preparation.get("duplicate_handling", "keep")
    if duplicate_handling not in {"keep", "remove_duplicates"}:
        raise TrainingError("duplicate_handling must be 'keep' or 'remove_duplicates'.")
    missing_config = preparation.get("missing", {})
    type_overrides = preparation.get("type_overrides", {})
    if not isinstance(missing_config, dict) or not isinstance(type_overrides, dict):
        raise TrainingError("missing and type_overrides must be objects.")
    unknown_missing = sorted(set(missing_config) - set(frame.columns))
    if unknown_missing:
        raise TrainingError(f"Unknown missing-value columns: {', '.join(unknown_missing)}.")
    unknown_types = sorted(set(type_overrides) - set(frame.columns))
    if unknown_types:
        raise TrainingError(f"Unknown type-override columns: {', '.join(unknown_types)}.")
    if any(value not in {"numeric", "categorical"} for value in type_overrides.values()):
        raise TrainingError("Column types must be 'numeric' or 'categorical'.")

    working = frame.copy(deep=True)
    for column in working.columns:
        if working[column].dtype == object or pd.api.types.is_string_dtype(working[column].dtype):
            working[column] = working[column].map(lambda value: np.nan if isinstance(value, str) and value.strip() == "" else value)
    working = _normalize_missing(working)

    duplicate_rows = int(working.duplicated(keep="first").sum())
    duplicate_rows_removed = 0
    original_after_duplicates = int(len(working))
    missing_target_removed = int(working[target_column].isna().sum())
    working = working.loc[~working[target_column].isna()].copy()
    if working.empty:
        raise TrainingError("The target column has no usable values.")

    target_series = working[target_column]
    if problem_type == "regression":
        target_series = _convert_column(target_series, "numeric", target_column)
        if not np.isfinite(target_series.dropna().astype(float)).all():
            raise TrainingError("Regression targets must contain only finite numeric values.")
    else:
        # Preserve L-1: numeric and numeric-looking classification labels remain categorical.
        target_series = _convert_column(target_series, "categorical", target_column)
    working[target_column] = target_series

    duplicate_rows = int(working.duplicated(keep="first").sum())
    if duplicate_handling == "remove_duplicates":
        before_duplicate_removal = len(working)
        working = working.drop_duplicates(keep="first").copy()
        duplicate_rows_removed = before_duplicate_removal - len(working)

    # Split raw (cleaned/target-normalized) data BEFORE feature type inference. Test rows never affect feature schema.
    test_rows = 1
    stratify = None
    if problem_type == "classification":
        class_counts = working[target_column].value_counts()
        if class_counts.size < 2:
            raise TrainingError("Classification requires at least two target classes.")
        if (class_counts < 2).any():
            raise TrainingError("Each classification target class needs at least two rows.")
        test_rows = max(math.ceil(len(working) * 0.2), int(class_counts.size))
        if len(working) - test_rows < int(class_counts.size):
            raise TrainingError("The dataset is too small for a stratified classification split.")
        stratify = working[target_column]
    else:
        if len(working) < 4:
            raise TrainingError("Regression requires at least four usable rows.")
        test_rows = max(2, math.ceil(len(working) * 0.2))
        if len(working) - test_rows < 2:
            raise TrainingError("Regression requires at least four usable rows.")
    if test_rows < 1 or test_rows >= len(working):
        raise TrainingError("Invalid test size: test_rows must be at least 1 and leave at least one training row.")

    X_raw = working.loc[:, selected_features].copy()
    y_raw = working[target_column].copy()
    try:
        X_train_raw, X_test_raw, y_train, y_test = train_test_split(
            X_raw, y_raw, test_size=test_rows, random_state=42, stratify=stratify,
        )
    except ValueError as error:
        raise TrainingError(f"Unable to split the dataset: {error}") from error

    missing_values_before = int(sum(int(working[column].isna().sum()) for column in [target_column, *selected_features]))
    missing_values_removed = 0
    missing_rows_removed = 0
    # Inference uses only X_train_raw; explicit missing-row policy is applied independently after splitting.
    feature_types = {
        column: type_overrides.get(column) or _inferred_column_type(X_train_raw[column])
        for column in selected_features
    }
    X_train = pd.DataFrame(index=X_train_raw.index)
    X_test = pd.DataFrame(index=X_test_raw.index)
    for column in selected_features:
        column_type = feature_types[column]
        train_values = _convert_column(X_train_raw[column], column_type, column)
        test_values = _convert_column(X_test_raw[column], column_type, column)
        X_train[column] = train_values
        X_test[column] = test_values

    def filter_part(X_part: pd.DataFrame, y_part: pd.Series) -> tuple[pd.DataFrame, pd.Series]:
        nonlocal missing_values_removed, missing_rows_removed
        keep = pd.Series(True, index=X_part.index)
        values_before = sum(int(X_part[column].isna().sum()) for column in selected_features)
        for column in selected_features:
            if _missing_strategy(column, feature_types[column], missing_config) == "remove_rows":
                keep &= ~X_part[column].isna()
        removed = int((~keep).sum())
        if removed:
            missing_rows_removed += removed
            values_after = sum(int(X_part.loc[keep, column].isna().sum()) for column in selected_features)
            missing_values_removed += values_before - values_after
        return X_part.loc[keep].copy(), y_part.loc[keep].copy()

    X_train, y_train = filter_part(X_train, y_train)
    X_test, y_test = filter_part(X_test, y_test)

    # Re-check classification split invariants after train-only conversion + missing-row filtering.
    if problem_type == "classification":
        train_class_counts = y_train.value_counts()
        test_class_counts = y_test.value_counts()
        if train_class_counts.size < 2 or test_class_counts.size < 2:
            raise TrainingError("The dataset is too small for a stratified classification split.")

    for selected in selected_features:
        if not X_train[selected].notna().any():
            raise TrainingError(f"Selected feature '{selected}' has no usable values.")

    X_test, y_test = _drop_test_rows_already_in_train(X_train, y_train, X_test, y_test)

    # Categorical normalization uses training-derived schema only; fitted imputation/encoding remains pipeline.fit(X_train).
    for column in selected_features:
        if feature_types[column] != "numeric":
            X_train[column] = X_train[column].map(lambda value: str(value) if pd.notna(value) else np.nan)
            X_test[column] = X_test[column].map(lambda value: str(value) if pd.notna(value) else np.nan)

    numeric_columns = [column for column in selected_features if feature_types[column] == "numeric"]
    feature_schema = [{"name": str(column), "type": "number" if column in numeric_columns else "category"} for column in selected_features]
    prepared = pd.concat([
        pd.concat([X_train, y_train.rename(target_column)], axis=1),
        pd.concat([X_test, y_test.rename(target_column)], axis=1),
    ], ignore_index=True)
    missing_values_remaining = int(sum(int(prepared[column].isna().sum()) for column in [target_column, *selected_features]))
    warnings: list[str] = []
    if duplicate_rows and duplicate_handling == "keep":
        warnings.append(f"{duplicate_rows} exact duplicate row(s) retained.")
    if missing_target_removed:
        warnings.append(f"{missing_target_removed} row(s) removed because the target is missing.")
    if missing_values_remaining:
        warnings.append(f"{missing_values_remaining} missing value(s) will be handled by model imputation; the target is never imputed.")
    warnings.extend(_leakage_warnings(pd.concat([X_train, y_train.rename(target_column)], axis=1), target_column, selected_features, problem_type))
    preview_frame = pd.concat([X_train, y_train.rename(target_column)], axis=1)
    preview_rows = [{str(column): _json_scalar(value) for column, value in record.items()} for record in preview_frame.head(10).to_dict(orient="records")]
    report = {
        "original_row_count": original_row_count,
        "resulting_row_count": int(len(prepared)),
        "original_after_duplicates": original_after_duplicates,
        "requested_test_size": test_rows,
        "duplicate_rows": duplicate_rows,
        "duplicate_rows_detected": duplicate_rows,
        "duplicate_rows_removed": duplicate_rows_removed,
        "duplicate_handling": duplicate_handling,
        "missing_values_before": missing_values_before,
        "missing_values_handled": int(missing_values_before - missing_values_remaining),
        "missing_values_remaining": missing_values_remaining,
        "remaining_missing_values": missing_values_remaining,
        "missing_target_removed": missing_target_removed,
        "missing_rows_removed": missing_rows_removed,
        "missing_values_removed": missing_values_removed,
        "rows_removed": original_row_count - int(len(prepared)),
        "target": str(target_column),
        "features": [str(column) for column in selected_features],
        "excluded_columns": [str(column) for column in frame.columns if column not in [target_column, *selected_features]],
        "type_overrides": dict(type_overrides),
        "missing_strategies": dict(missing_config),
        "feature_schema": feature_schema,
        "preview_columns": [target_column, *selected_features],
        "preview_rows": preview_rows,
        "warnings": warnings,
        "valid": True,
    }
    return X_train, X_test, y_train, y_test, feature_schema, report


def _inferred_column_type(series: pd.Series) -> str:
    non_missing = series.dropna()
    if non_missing.empty:
        return "categorical"
    if pd.api.types.is_numeric_dtype(series.dtype):
        return "numeric"
    numeric = pd.to_numeric(non_missing, errors="coerce")
    return "numeric" if numeric.notna().all() and np.isfinite(numeric.astype(float)).all() else "categorical"


def _convert_column(series: pd.Series, column_type: str, column: str) -> pd.Series:
    if column_type == "numeric":
        try:
            converted = pd.to_numeric(series, errors="raise")
        except (TypeError, ValueError) as error:
            raise TrainingError(f"Column '{column}' cannot be converted safely to numeric.") from error
        numeric_values = converted.dropna().astype(float)
        if not np.isfinite(numeric_values.to_numpy()).all():
            raise TrainingError(f"Column '{column}' contains non-finite numeric values.")
        return converted.astype(float)
    return series.map(lambda value: np.nan if _is_missing_value(value) else str(value)).astype(object)


def _normalize_missing(frame: pd.DataFrame) -> pd.DataFrame:
    result = frame.copy(deep=True)
    for column in result.columns:
        if result[column].dtype == object or pd.api.types.is_string_dtype(result[column].dtype):
            result[column] = result[column].map(lambda value: np.nan if _is_missing_value(value) else value)
    return result


def _is_missing_value(value: Any) -> bool:
    if value is None or value is pd.NA or value is pd.NaT:
        return True
    if isinstance(value, float) and math.isnan(value):
        return True
    return isinstance(value, str) and value.strip() == ""


def _missing_strategy(column: str, column_type: str, missing_config: dict[str, Any]) -> str:
    strategy = missing_config.get(column, "median" if column_type == "numeric" else "most_frequent")
    allowed = {"mean", "median", "remove_rows"} if column_type == "numeric" else {"most_frequent", "remove_rows"}
    if strategy not in allowed:
        raise TrainingError(f"Invalid missing-value strategy for '{column}'.")
    return str(strategy)


def _numeric_imputation_strategy(column: str, preparation: dict[str, Any]) -> str:
    missing_config = preparation.get("missing", {})
    if not isinstance(missing_config, dict):
        return "median"
    strategy = missing_config.get(column, "median")
    return "mean" if strategy == "mean" else "median"


def _drop_test_rows_already_in_train(
    X_train: pd.DataFrame,
    y_train: pd.Series,
    X_test: pd.DataFrame,
    y_test: pd.Series,
) -> tuple[pd.DataFrame, pd.Series]:
    train_combined = pd.concat([X_train.reset_index(drop=True), y_train.reset_index(drop=True)], axis=1, ignore_index=True)
    test_combined = pd.concat([X_test.reset_index(drop=True), y_test.reset_index(drop=True)], axis=1, ignore_index=True)
    combined = pd.concat([train_combined, test_combined], ignore_index=True)
    already_seen = combined.duplicated(keep="first").to_numpy()
    test_duplicated = test_combined.duplicated(keep="first").to_numpy()
    duplicate_from_train = already_seen[len(train_combined):]
    keep = ~duplicate_from_train & ~test_duplicated
    if keep.all():
        return X_test, y_test
    positions = np.flatnonzero(keep)
    return X_test.iloc[positions].copy(), y_test.iloc[positions].copy()


def _no_identical_row_in_train_and_test(
    X_train: pd.DataFrame,
    y_train: pd.Series,
    X_test: pd.DataFrame,
    y_test: pd.Series,
) -> bool:
    """True iff no test row is identical (features + target) to any training row; nothing is dropped.

    Computed, not hardcoded. A test row identical to another test row alone does not
    violate "no identical row in train and test"; only cross-split duplication does.
    """
    if len(X_train) == 0 or len(X_test) == 0:
        return True
    train_combined = pd.concat([X_train.reset_index(drop=True), y_train.reset_index(drop=True)], axis=1, ignore_index=True)
    test_combined = pd.concat([X_test.reset_index(drop=True), y_test.reset_index(drop=True)], axis=1, ignore_index=True)
    # Cross-split only: a test row is duplicate_from_train iff it matches a TRAINING row.
    # Duplicates occurring only within test are removed from the local matching key set
    # (caller observations are never removed or modified) and must not affect the result.
    test_keys = test_combined.drop_duplicates(keep="first").reset_index(drop=True)
    combined = pd.concat([train_combined, test_keys], ignore_index=True)
    duplicate_from_train = combined.duplicated(keep="first").to_numpy()[len(train_combined):]
    return not bool(duplicate_from_train.any())


def _prepare_temporal_preview(
    *,
    frame: pd.DataFrame,
    target_column: str,
    requested_features: list[str] | None,
    preparation: dict[str, Any],
    problem_type: str,
    temporal_validation: Any,
) -> tuple[pd.DataFrame, list[dict[str, str]], dict[str, Any]]:
    split = prepare_temporal_split(
        frame=frame,
        target_column=target_column,
        requested_features=requested_features,
        preparation=preparation,
        problem_type=problem_type,
        temporal_validation=temporal_validation,
    )
    ordered: pd.DataFrame = split["ordered"]
    selected_features: list[str] = [str(column) for column in split["features"]]
    config: dict[str, Any] = split["config"]
    folds: list[dict[str, Any]] = split["folds"]
    cleaning_stats: dict[str, int] = split["cleaning_stats"]
    excluded_columns: list[str] = split["excluded_columns"]

    prepared = ordered.loc[:, [target_column, *selected_features]].copy()
    type_overrides = preparation.get("type_overrides", {})
    # Preview schema is inferred for the raw prepared preview; distinguished from final-artifact schema.
    preview_feature_schema = [
        {"name": str(column), "type": "number" if (type_overrides.get(column) or _inferred_column_type(prepared[column])) == "numeric" else "category"}
        for column in selected_features
    ]

    # Validate every fold uses the same shared rules; no preprocessing is fitted for preview.
    # No validation fitting: feature inference + conversion for preview happens on raw prepared rows only.
    fold_stats_list: list[dict[str, Any]] = []
    for fold in folds:
        fold_stats: dict[str, Any] = {}
        _prepare_temporal_fold(
            ordered=ordered,
            train_indices=fold["train_indices"],
            test_indices=fold["test_indices"],
            target_column=target_column,
            selected_features=selected_features,
            preparation=preparation,
            problem_type="regression",
            stats_out=fold_stats,
        )
        fold_stats_list.append(fold_stats)

    # Final-artifact feature schema uses _prepare_temporal_training_only (same call as actual training);
    # no validation fitting. This is distinct from the preview schema above.
    artifact_stats: dict[str, Any] = {}
    _artifact_X, _artifact_y, final_artifact_feature_schema = _prepare_temporal_training_only(
        ordered=ordered,
        target_column=target_column,
        selected_features=selected_features,
        preparation=preparation,
        stats_out=artifact_stats,
    )
    feature_schema = final_artifact_feature_schema

    temporal_report = _temporal_validation_report(config, folds, folds)
    preview_rows = [{str(column): _json_scalar(value) for column, value in record.items()} for record in prepared.head(10).to_dict(orient="records")]
    missing_values_remaining = int(sum(int(prepared[column].isna().sum()) for column in [target_column, *selected_features]))
    # requested policy vs actual removal, kept separate; totals across every validated fold + final artifact prep
    requested_remove_rows = sorted({column for stats in [*fold_stats_list, artifact_stats] for column in stats.get("requested_remove_rows", [])})
    total_remove_rows = int(sum(int(stats.get("remove_rows", 0)) for stats in [*fold_stats_list, artifact_stats]))
    total_missing_rows_removed = int(sum(int(stats.get("missing_rows_removed", 0)) for stats in [*fold_stats_list, artifact_stats]))
    total_missing_values_removed = int(sum(int(stats.get("missing_values_removed", 0)) for stats in [*fold_stats_list, artifact_stats]))
    report = {
        **cleaning_stats,
        "resulting_row_count": int(len(prepared)),
        "original_row_count": cleaning_stats["original_row_count"],
        "requested_test_size": folds[-1]["test_row_count"],
        "duplicate_handling": preparation.get("duplicate_handling", "keep"),
        "duplicate_rows": cleaning_stats["duplicate_rows"],
        "duplicate_rows_detected": cleaning_stats["duplicate_rows"],
        "duplicate_rows_removed": cleaning_stats["duplicate_rows_removed"],
        "missing_target_removed": cleaning_stats["missing_target_removed"],
        "missing_rows_removed": total_missing_rows_removed,
        "missing_values_removed": total_missing_values_removed,
        "remove_rows": total_remove_rows,
        "requested_remove_rows": requested_remove_rows,
        "remove_rows_requested": bool(requested_remove_rows),
        "validation_missing_rows_removed": int(sum(int(stats.get("missing_rows_removed", 0)) for stats in fold_stats_list)),
        "validation_missing_values_removed": int(sum(int(stats.get("missing_values_removed", 0)) for stats in fold_stats_list)),
        "validation_remove_rows": int(sum(int(stats.get("remove_rows", 0)) for stats in fold_stats_list)),
        "final_artifact_missing_rows_removed": int(artifact_stats.get("missing_rows_removed", 0)),
        "final_artifact_missing_values_removed": int(artifact_stats.get("missing_values_removed", 0)),
        "final_artifact_remove_rows": int(artifact_stats.get("remove_rows", 0)),
        "missing_values_remaining": missing_values_remaining,
        "remaining_missing_values": missing_values_remaining,
        "rows_removed": cleaning_stats["original_row_count"] - int(len(prepared)),
        "target": str(target_column),
        "features": [str(column) for column in selected_features],
        "excluded_columns": excluded_columns,
        "type_overrides": dict(type_overrides),
        "missing_strategies": dict(preparation.get("missing", {})),
        # schema distinction: preview vs final artifact; feature_schema mirrors final artifact
        "feature_schema": feature_schema,
        "preview_feature_schema": preview_feature_schema,
        "final_artifact_feature_schema": final_artifact_feature_schema,
        "preview_columns": [target_column, *selected_features],
        "preview_rows": preview_rows,
        # preview_* keys mirror the final-artifact values for consumers that scan preview_*
        "preview_feature_schema_valid": True,
        "preview_missing_rows_removed": total_missing_rows_removed,
        "preview_missing_values_removed": total_missing_values_removed,
        "preview_remove_rows": total_remove_rows,
        "preview_requested_remove_rows": requested_remove_rows,
        "preview_row_count": int(len(prepared)),
        "preview_columns_count": int(len(selected_features)),
        "warnings": ["Temporal validation uses verified chronological order; no future data is used for fitting."],
        "valid": True,
        "temporal_validation": temporal_report,
    }
    return prepared, feature_schema, report


def _temporal_mode(temporal_validation: Any) -> str:
    if temporal_validation is None:
        return "off"
    if not isinstance(temporal_validation, dict):
        raise TrainingError("temporal_validation must be an object.")
    mode = temporal_validation.get("mode", "off")
    if mode not in {"off", "holdout", "rolling_origin"}:
        raise TrainingError("temporal_validation.mode must be 'off', 'holdout', or 'rolling_origin'.")
    if mode == "off":
        unknown = sorted(set(temporal_validation) - {"mode"})
        if unknown:
            raise TrainingError(f"Unknown temporal_validation setting(s) for mode=off: {', '.join(unknown)}.")
    return mode


def _validate_temporal_validation(
    temporal_validation: Any,
    problem_type: str,
    frame_columns: list[str],
    target_column: str,
    row_count: int,
) -> dict[str, Any]:
    mode = _temporal_mode(temporal_validation)
    if mode == "off":
        return {"mode": "off"}
    if problem_type != "regression":
        raise TrainingError("Temporal validation is supported only for regression, not classification.")
    if not isinstance(temporal_validation, dict):
        raise TrainingError("temporal_validation must be an object.")

    allowed = {
        "mode", "time_column", "entity_column", "initial_train_window", "test_window", "gap", "n_splits", "step",
        "time_ordering", "duplicate_timestamps",
    }
    unknown = sorted(set(temporal_validation) - allowed)
    if unknown:
        raise TrainingError(f"Unknown temporal_validation setting(s): {', '.join(unknown)}.")

    time_column = temporal_validation.get("time_column")
    if not isinstance(time_column, str) or time_column == "":
        raise TrainingError("temporal_validation.time_column is required.")
    if time_column not in frame_columns:
        raise TrainingError(f"Unknown time column '{time_column}'.")
    if time_column == target_column:
        raise TrainingError("The time column cannot be the target column.")

    entity_column = temporal_validation.get("entity_column")
    if entity_column is not None:
        if not isinstance(entity_column, str) or entity_column == "":
            raise TrainingError("temporal_validation.entity_column must be null or a non-empty string.")
        if entity_column not in frame_columns:
            raise TrainingError(f"Unknown entity column '{entity_column}'.")
        if entity_column == target_column:
            raise TrainingError("The entity column cannot be the target column.")
        if entity_column == time_column:
            raise TrainingError("The entity column cannot be the time column.")

    initial_train_window = _positive_integer(temporal_validation, "initial_train_window", required=True)
    test_window = _positive_integer(temporal_validation, "test_window", required=True)
    gap = _non_negative_integer(temporal_validation, "gap", default=0)
    n_splits = _positive_integer(temporal_validation, "n_splits", default=1, required=False)
    step = _positive_integer(temporal_validation, "step", default=test_window, required=False)
    if mode == "holdout" and n_splits != 1:
        raise TrainingError("Chronological holdout requires temporal_validation.n_splits=1.")
    if mode == "holdout" and "step" in temporal_validation:
        raise TrainingError("Chronological holdout does not use temporal_validation.step.")

    time_ordering = temporal_validation.get("time_ordering", "chronological")
    if time_ordering not in {"chronological", "already_sorted"}:
        raise TrainingError("temporal_validation.time_ordering must be 'chronological' or 'already_sorted'.")
    duplicate_timestamps = temporal_validation.get("duplicate_timestamps", "reject")
    if duplicate_timestamps != "reject":
        raise TrainingError("temporal_validation.duplicate_timestamps must be 'reject'.")

    if mode == "holdout":
        test_start = row_count - test_window
        train_end = test_start - gap
        if train_end < 1:
            raise TrainingError(f"Insufficient temporal data: chronological holdout requires training rows before gap={gap} and test_window={test_window}; {row_count} available.")
        if train_end < initial_train_window:
            raise TrainingError(f"Insufficient temporal data: initial_train_window={initial_train_window}, but only {train_end} training rows precede gap/test; {row_count} available.")
    else:
        last_test_end = initial_train_window + gap + test_window + (n_splits - 1) * step
        if last_test_end > row_count:
            raise TrainingError(
                f"Insufficient temporal data: rolling-origin requires {last_test_end} usable rows "
                f"(initial_train_window + gap + test_window + (n_splits-1)*step); {row_count} available."
            )

    return {
        "mode": mode,
        "time_column": time_column,
        "entity_column": entity_column,
        "initial_train_window": initial_train_window,
        "test_window": test_window,
        "gap": gap,
        "n_splits": n_splits,
        "step": step,
        "time_ordering": time_ordering,
        "duplicate_timestamps": duplicate_timestamps,
    }


def _positive_integer(config: dict[str, Any], name: str, *, required: bool, default: int | None = None) -> int:
    value = config.get(name, default)
    if value is None and not required:
        raise TrainingError(f"temporal_validation.{name} is required.")
    if isinstance(value, bool) or not isinstance(value, int) or value < 1:
        raise TrainingError(f"temporal_validation.{name} must be a positive integer.")
    return value


def _non_negative_integer(config: dict[str, Any], name: str, *, default: int) -> int:
    value = config.get(name, default)
    if isinstance(value, bool) or not isinstance(value, int) or value < 0:
        raise TrainingError(f"temporal_validation.{name} must be a non-negative integer.")
    return value


def _clean_temporal_frame(
    frame: pd.DataFrame,
    target_column: str,
    requested_features: list[str] | None,
    preparation: dict[str, Any],
    temporal_validation: Any,
    problem_type: str,
) -> tuple[pd.DataFrame, list[str], dict[str, Any], dict[str, int], list[str]]:
    if frame.empty or frame.shape[1] < 2:
        raise TrainingError("The dataset must contain rows, a target, and at least one feature.")
    if frame.columns.duplicated().any():
        raise TrainingError("The dataset contains duplicate column names.")
    if target_column not in frame.columns:
        raise TrainingError(f"Target column '{target_column}' was not found in the dataset.")
    if problem_type not in {"classification", "regression"}:
        raise TrainingError("Problem type must be 'classification' or 'regression'.")
    if problem_type != "regression":
        raise TrainingError("Temporal validation is supported only for regression, not classification.")

    raw_features = [column for column in frame.columns if column != target_column]
    if requested_features is not None:
        if not isinstance(requested_features, list) or not requested_features:
            raise TrainingError("Select at least one feature column.")
        if any(not isinstance(feature, str) or feature == "" for feature in requested_features):
            raise TrainingError("Feature columns must be non-empty strings.")
        if len(set(requested_features)) != len(requested_features):
            raise TrainingError("Feature columns must not contain duplicates.")
        if target_column in requested_features:
            raise TrainingError("The target column cannot also be a feature.")
        unknown_features = sorted(set(requested_features) - set(raw_features))
        if unknown_features:
            raise TrainingError(f"Unknown feature columns: {', '.join(unknown_features)}.")
        selected_features = list(requested_features)
    else:
        selected_features = list(raw_features)
    if not selected_features:
        raise TrainingError("Select at least one eligible feature column.")

    duplicate_handling = preparation.get("duplicate_handling", "keep")
    if duplicate_handling not in {"keep", "remove_duplicates"}:
        raise TrainingError("duplicate_handling must be 'keep' or 'remove_duplicates'.")
    missing_config = preparation.get("missing", {})
    type_overrides = preparation.get("type_overrides", {})
    if not isinstance(missing_config, dict) or not isinstance(type_overrides, dict):
        raise TrainingError("missing and type_overrides must be objects.")
    unknown_missing = sorted(set(missing_config) - set(frame.columns))
    if unknown_missing:
        raise TrainingError(f"Unknown missing-value columns: {', '.join(unknown_missing)}.")
    unknown_types = sorted(set(type_overrides) - set(frame.columns))
    if unknown_types:
        raise TrainingError(f"Unknown type-override columns: {', '.join(unknown_types)}.")
    if any(value not in {"numeric", "categorical"} for value in type_overrides.values()):
        raise TrainingError("Column types must be 'numeric' or 'categorical'.")

    working = frame.copy(deep=True)
    for column in working.columns:
        if working[column].dtype == object or pd.api.types.is_string_dtype(working[column].dtype):
            working[column] = working[column].map(lambda value: np.nan if isinstance(value, str) and value.strip() == "" else value)
    working = _normalize_missing(working)

    original_row_count = int(len(frame))
    duplicate_rows = int(working.duplicated(keep="first").sum())
    duplicate_rows_removed = 0
    original_after_duplicates = int(len(working))
    missing_target_removed = int(working[target_column].isna().sum())
    working = working.loc[~working[target_column].isna()].copy()
    if working.empty:
        raise TrainingError("The target column has no usable values.")

    # Validate temporal config + duplicate keys BEFORE duplicate removal can drop rows.
    working = working.reset_index(drop=True)
    config = _validate_temporal_validation(
        temporal_validation,
        problem_type,
        [str(column) for column in frame.columns],
        target_column,
        len(working),
    )
    _validate_temporal_timestamps(working, config)

    working[target_column] = _convert_column(working[target_column], "numeric", target_column)
    if not np.isfinite(working[target_column].dropna().astype(float)).all():
        raise TrainingError("Regression targets must contain only finite numeric values.")

    if duplicate_handling == "remove_duplicates":
        before_duplicate_removal = len(working)
        working = working.drop_duplicates(keep="first").copy()
        duplicate_rows_removed = before_duplicate_removal - len(working)

    working = working.reset_index(drop=True)
    _validate_temporal_timestamps(working, config)

    stats = {
        "original_row_count": original_row_count,
        "original_after_duplicates": original_after_duplicates,
        "duplicate_rows": duplicate_rows,
        "duplicate_rows_removed": duplicate_rows_removed,
        "missing_target_removed": missing_target_removed,
    }
    excluded = [str(column) for column in frame.columns if column not in [target_column, *selected_features]]
    return working, selected_features, config, stats, excluded


def _validate_temporal_timestamps(working: pd.DataFrame, config: dict[str, Any]) -> None:
    time_column = config["time_column"]
    if pd.api.types.is_numeric_dtype(working[time_column].dtype) or pd.api.types.is_bool_dtype(working[time_column].dtype):
        raise TrainingError(f"Time column '{time_column}' must contain valid timestamps, not numeric/boolean values.")
    try:
        parsed = pd.to_datetime(working[time_column], errors="raise", format="mixed")
    except (TypeError, ValueError, OverflowError) as error:
        raise TrainingError(f"Time column '{time_column}' contains invalid timestamps.") from error
    if parsed.isna().any():
        raise TrainingError(f"Time column '{time_column}' contains missing timestamps.")

    entity_column = config["entity_column"]
    keys = pd.DataFrame({"__time__": parsed.reset_index(drop=True)})
    if entity_column is not None:
        if working[entity_column].isna().any():
            raise TrainingError(f"Entity column '{entity_column}' contains missing values.")
        keys["__entity__"] = working[entity_column].astype(str).reset_index(drop=True)
    if keys.duplicated(keep=False).any():
        key_names = f"entity '{entity_column}' + time" if entity_column is not None else "time"
        raise TrainingError(f"Duplicate timestamps are not allowed for {key_names}; duplicate_timestamps=reject.")

    if config["time_ordering"] == "already_sorted":
        ordered = working.assign(__temporal_time__=parsed.to_numpy()).copy()
        if not ordered["__temporal_time__"].is_monotonic_increasing:
            raise TrainingError("time_ordering='already_sorted' requires chronological timestamps.")


def _temporal_sorted_working(working: pd.DataFrame, config: dict[str, Any]) -> pd.DataFrame:
    entity_column = config["entity_column"]
    ordered = working.assign(
        __temporal_original_index__=np.arange(len(working), dtype=int),
        __temporal_time__=pd.to_datetime(working[config["time_column"]], errors="raise", format="mixed").to_numpy(),
    ).copy()
    # entity_column affects ONLY duplicate-timestamp keying; ordering is global chronological
    # across the complete dataset with stable original-order tie-breaking; no per-entity folds.
    if entity_column is not None:
        ordered["__temporal_entity__"] = ordered[entity_column].astype(str)
    sort_columns = ["__temporal_time__", "__temporal_original_index__"]
    if config["time_ordering"] == "chronological":
        ordered = ordered.sort_values(sort_columns, kind="stable")
    ordered.drop(columns=["__temporal_original_index__", "__temporal_time__", "__temporal_entity__"], inplace=True, errors="ignore")
    ordered = ordered.reset_index(drop=True)
    return ordered


def build_temporal_folds(row_count: int, config: dict[str, Any]) -> list[dict[str, Any]]:
    mode = config["mode"]
    initial_train_window = config["initial_train_window"]
    test_window = config["test_window"]
    gap = config["gap"]

    if mode == "holdout":
        test_start = row_count - test_window
        train_end = test_start - gap
        if train_end < initial_train_window:
            raise TrainingError("Insufficient temporal data for chronological holdout.")
        folds = [{
            "fold": 1,
            "train_indices": list(range(0, train_end)),
            "test_indices": list(range(test_start, test_start + test_window)),
            "train_row_count": train_end,
            "test_row_count": test_window,
            "train_start_index": 0,
            "train_end_index": train_end - 1,
            "test_start_index": test_start,
            "test_end_index": test_start + test_window - 1,
        }]
        return folds

    n_splits = config["n_splits"]
    step = config["step"]
    folds = []
    for fold_index in range(n_splits):
        current_train_end = initial_train_window + fold_index * step
        current_test_start = current_train_end + gap
        train_indices = list(range(0, current_train_end))
        test_indices = list(range(current_test_start, current_test_start + test_window))
        if current_train_end < 1 or current_test_start < current_train_end or test_indices[-1] >= row_count:
            raise TrainingError("Invalid temporal fold: training data must precede validation and fit inside available rows.")
        folds.append({
            "fold": fold_index + 1,
            "train_indices": train_indices,
            "test_indices": test_indices,
            "train_row_count": len(train_indices),
            "test_row_count": len(test_indices),
            "train_start_index": train_indices[0],
            "train_end_index": current_train_end - 1,
            "test_start_index": test_indices[0],
            "test_end_index": test_indices[-1],
        })
    return folds


def _temporal_date_ranges(ordered: pd.DataFrame, train_indices: list[int], test_indices: list[int], time_column: str) -> dict[str, Any]:
    times = pd.to_datetime(ordered[time_column], errors="raise", format="mixed")
    return {
        "training_start": times.iloc[train_indices[0]].isoformat(),
        "training_end": times.iloc[train_indices[-1]].isoformat(),
        "validation_start": times.iloc[test_indices[0]].isoformat(),
        "validation_end": times.iloc[test_indices[-1]].isoformat(),
    }


class PreparedFold(tuple):
    """Backward-compatible 5-tuple (X_train, X_test, y_train, y_test, feature_schema) + removal stats.

    Unpacks as a 5-tuple; removal accounting available via `.stats`, `.missing_rows_removed`,
    `.missing_values_removed`, `.remove_rows`, `.requested_remove_rows`.
    """

    def __new__(
        cls,
        X_train: pd.DataFrame,
        X_test: pd.DataFrame,
        y_train: pd.Series,
        y_test: pd.Series,
        feature_schema: list[dict[str, str]],
        stats: dict[str, Any],
    ) -> "PreparedFold":
        obj = super().__new__(cls, (X_train, X_test, y_train, y_test, feature_schema))
        obj.stats = stats  # type: ignore[attr-defined]
        return obj

    @property
    def missing_rows_removed(self) -> int:
        return int(self.stats.get("missing_rows_removed", 0))  # type: ignore[attr-defined]

    @property
    def missing_values_removed(self) -> int:
        return int(self.stats.get("missing_values_removed", 0))  # type: ignore[attr-defined]

    @property
    def remove_rows(self) -> int:
        return int(self.stats.get("remove_rows", 0))  # type: ignore[attr-defined]

    @property
    def requested_remove_rows(self) -> list[str]:
        return list(self.stats.get("requested_remove_rows", []))  # type: ignore[attr-defined]


def _prepare_temporal_fold(
    ordered: pd.DataFrame,
    train_indices: list[int],
    test_indices: list[int],
    target_column: str,
    selected_features: list[str],
    preparation: dict[str, Any],
    problem_type: str,
    stats_out: dict[str, Any] | None = None,
) -> tuple[pd.DataFrame, pd.DataFrame, pd.Series, pd.Series, list[dict[str, str]]]:
    train_raw = ordered.iloc[train_indices].copy()
    test_raw = ordered.iloc[test_indices].copy()
    X_train_raw = train_raw.loc[:, selected_features].copy()
    X_test_raw = test_raw.loc[:, selected_features].copy()
    y_train = train_raw[target_column].copy()
    y_test = test_raw[target_column].copy()

    missing_config = preparation.get("missing", {})
    type_overrides = preparation.get("type_overrides", {})
    feature_types = {
        column: type_overrides.get(column) or _inferred_column_type(X_train_raw[column])
        for column in selected_features
    }
    X_train = pd.DataFrame(index=X_train_raw.index)
    X_test = pd.DataFrame(index=X_test_raw.index)
    for column in selected_features:
        column_type = feature_types[column]
        X_train[column] = _convert_column(X_train_raw[column], column_type, column)
        X_test[column] = _convert_column(X_test_raw[column], column_type, column)

    remove_rows_columns = [
        column for column in selected_features
        if _missing_strategy(column, feature_types[column], missing_config) == "remove_rows"
    ]

    def filter_part(X_part: pd.DataFrame, y_part: pd.Series) -> tuple[pd.DataFrame, pd.Series, int, int]:
        keep = pd.Series(True, index=X_part.index)
        values_before = sum(int(X_part[column].isna().sum()) for column in selected_features)
        for column in remove_rows_columns:
            keep &= ~X_part[column].isna()
        removed = int((~keep).sum())
        removed_values = 0
        if removed:
            values_after = sum(int(X_part.loc[keep, column].isna().sum()) for column in selected_features)
            removed_values = values_before - values_after
        return X_part.loc[keep].copy(), y_part.loc[keep].copy(), removed, removed_values

    X_train, y_train, train_removed, train_removed_values = filter_part(X_train, y_train)
    X_test, y_test, test_removed, test_removed_values = filter_part(X_test, y_test)
    if X_train.empty or X_test.empty:
        raise TrainingError("A temporal fold has no usable rows after preparation.")
    for selected in selected_features:
        if not X_train[selected].notna().any():
            raise TrainingError(f"Selected feature '{selected}' has no usable training values in a temporal fold.")

    for column in selected_features:
        if feature_types[column] != "numeric":
            X_train[column] = X_train[column].map(lambda value: str(value) if pd.notna(value) else np.nan)
            X_test[column] = X_test[column].map(lambda value: str(value) if pd.notna(value) else np.nan)
    numeric_columns = [column for column in selected_features if feature_types[column] == "numeric"]
    feature_schema = [{"name": str(column), "type": "number" if column in numeric_columns else "category"} for column in selected_features]

    removed_rows = train_removed + test_removed
    stats = {
        # requested policy vs actual removal, kept separate
        "requested_remove_rows": list(remove_rows_columns),
        "remove_rows_requested": bool(remove_rows_columns),
        "remove_rows": removed_rows,
        "remove_rows_actual": removed_rows,
        "missing_rows_removed": removed_rows,
        "missing_values_removed": train_removed_values + test_removed_values,
        "missing_rows_removed_train": train_removed,
        "missing_rows_removed_test": test_removed,
        "missing_values_removed_train": train_removed_values,
        "missing_values_removed_test": test_removed_values,
        "training_rows_requested": len(train_indices),
        "training_rows_actual": int(len(X_train)),
        "validation_rows_requested": len(test_indices),
        "validation_rows_actual": int(len(X_test)),
    }
    if stats_out is not None:
        stats_out.update(stats)
    return PreparedFold(X_train, X_test, y_train, y_test, feature_schema, stats)


def _prepare_temporal_training_only(
    ordered: pd.DataFrame,
    target_column: str,
    selected_features: list[str],
    preparation: dict[str, Any],
    stats_out: dict[str, Any] | None = None,
) -> tuple[pd.DataFrame, pd.Series, list[dict[str, str]]]:
    train_raw = ordered.copy()
    X_train_raw = train_raw.loc[:, selected_features].copy()
    y_train = train_raw[target_column].copy()
    missing_config = preparation.get("missing", {})
    type_overrides = preparation.get("type_overrides", {})
    feature_types = {
        column: type_overrides.get(column) or _inferred_column_type(X_train_raw[column])
        for column in selected_features
    }
    X_train = pd.DataFrame(index=X_train_raw.index)
    for column in selected_features:
        X_train[column] = _convert_column(X_train_raw[column], feature_types[column], column)
    remove_rows_columns = [
        column for column in selected_features
        if _missing_strategy(column, feature_types[column], missing_config) == "remove_rows"
    ]
    keep = pd.Series(True, index=X_train.index)
    for column in remove_rows_columns:
        keep &= ~X_train[column].isna()
    values_before = sum(int(X_train[column].isna().sum()) for column in selected_features)
    removed = int((~keep).sum())
    removed_values = 0
    if removed:
        values_after = sum(int(X_train.loc[keep, column].isna().sum()) for column in selected_features)
        removed_values = values_before - values_after
    X_train = X_train.loc[keep].copy()
    y_train = y_train.loc[keep].copy()
    if X_train.empty:
        raise TrainingError("A temporal fold has no usable rows after preparation.")
    for selected in selected_features:
        if not X_train[selected].notna().any():
            raise TrainingError(f"Selected feature '{selected}' has no usable training values in a temporal fold.")
    for column in selected_features:
        if feature_types[column] != "numeric":
            X_train[column] = X_train[column].map(lambda value: str(value) if pd.notna(value) else np.nan)
    numeric_columns = [column for column in selected_features if feature_types[column] == "numeric"]
    feature_schema = [{"name": str(column), "type": "number" if column in numeric_columns else "category"} for column in selected_features]
    if stats_out is not None:
        stats_out.update({
            # requested policy vs actual removal, kept separate
            "requested_remove_rows": list(remove_rows_columns),
            "remove_rows_requested": bool(remove_rows_columns),
            "remove_rows": removed,
            "remove_rows_actual": removed,
            "missing_rows_removed": removed,
            "missing_values_removed": removed_values,
            "training_rows_requested": int(len(train_raw)),
            "training_rows_actual": int(len(X_train)),
        })
    return X_train, y_train, feature_schema


def _regression_metrics(actual: Any, predicted: Any) -> dict[str, float | None]:
    actual_list = list(actual)
    predicted_list = list(predicted)
    if not actual_list:
        return {"r2": None, "mae": None, "rmse": None}
    try:
        r2 = r2_score(actual_list, predicted_list)
    except ValueError:
        r2 = float("nan")
    return {
        "r2": _safe_float(r2),
        "mae": _safe_float(mean_absolute_error(actual_list, predicted_list)),
        "rmse": _safe_float(float(np.sqrt(mean_squared_error(actual_list, predicted_list)))),
    }


def prepare_temporal_split(
    *,
    frame: pd.DataFrame,
    target_column: str,
    requested_features: list[str] | None,
    preparation: dict[str, Any],
    problem_type: str,
    temporal_validation: Any,
) -> dict[str, Any]:
    """Single source of truth for temporal config + chronological splitting.

    Shared by preparation preview (`prepare_dataset`) and actual training
    (`_train_temporal`) so the two never diverge. No preprocessing is fitted
    here; feature conversion/imputation happens per fold on training rows only.
    """
    working, selected_features, config, cleaning_stats, excluded_columns = _clean_temporal_frame(
        frame=frame,
        target_column=target_column,
        requested_features=requested_features,
        preparation=preparation,
        temporal_validation=temporal_validation,
        problem_type=problem_type,
    )
    ordered = _temporal_sorted_working(working, config)
    folds = build_temporal_folds(len(ordered), config)
    return {
        "ordered": ordered,
        "features": selected_features,
        "config": config,
        "folds": folds,
        "cleaning_stats": cleaning_stats,
        "excluded_columns": excluded_columns,
    }


def _apply_temporal_split(
    evaluation: dict[str, Any],
    fold: dict[str, Any],
    config: dict[str, Any],
    train_count: int,
    test_count: int,
    range_info: dict[str, Any],
    *,
    X_train: pd.DataFrame | None = None,
    y_train: pd.Series | None = None,
    X_test: pd.DataFrame | None = None,
    y_test: pd.Series | None = None,
    no_identical_row_in_train_and_test: bool | None = None,
    fold_stats: dict[str, Any] | None = None,
) -> dict[str, Any]:
    total = train_count + test_count
    # Computed, not hardcoded: no identical feature+target row in train and test; nothing is dropped.
    if no_identical_row_in_train_and_test is None:
        if X_train is not None and y_train is not None and X_test is not None and y_test is not None:
            no_identical_row_in_train_and_test = _no_identical_row_in_train_and_test(X_train, y_train, X_test, y_test)
        else:
            no_identical_row_in_train_and_test = True
    overrides = _temporal_split_overrides(
        fold,
        config,
        no_identical_row_in_train_and_test=no_identical_row_in_train_and_test,
        fold_stats=fold_stats,
    )
    overrides["actual_train_count"] = train_count
    overrides["actual_training_size"] = train_count
    overrides["actual_test_count"] = test_count
    overrides["actual_test_size"] = test_count
    overrides["test_size"] = test_count
    overrides["total_count"] = total
    overrides["no_identical_row_in_train_and_test"] = no_identical_row_in_train_and_test
    overrides["actual_test_fraction"] = (test_count / total) if total else None
    overrides["test_fraction"] = overrides["actual_test_fraction"]
    evaluation["split"].update(overrides)
    evaluation["split"].update(range_info)
    evaluation["sample_counts"].update({
        "training": train_count,
        "test": test_count,
        "training_rows": train_count,
        "test_rows": test_count,
        "training_count": train_count,
        "test_count": test_count,
        "test_size": test_count,
        "actual_test_count": test_count,
        "actual_test_size": test_count,
        "actual_train_count": train_count,
        "actual_training_size": train_count,
        "total": total,
        "total_count": total,
        "held_out": test_count,
        "missing_rows_removed": int((fold_stats or {}).get("missing_rows_removed", 0)),
        "missing_values_removed": int((fold_stats or {}).get("missing_values_removed", 0)),
        "remove_rows": int((fold_stats or {}).get("remove_rows", 0)),
    })
    return evaluation


def _train_temporal(
    *,
    frame: pd.DataFrame,
    job_id: UUID,
    target_column: str,
    problem_type: str,
    model_name: str,
    params: dict[str, Any],
    artifacts_dir: Path,
    estimator_name: str,
    preparation: dict[str, Any],
) -> dict[str, Any]:
    temporal_validation = params.get("temporal_validation")
    requested_features = params.get("features")
    split = prepare_temporal_split(
        frame=frame,
        target_column=target_column,
        requested_features=requested_features,
        preparation=preparation,
        problem_type=problem_type,
        temporal_validation=temporal_validation,
    )
    ordered: pd.DataFrame = split["ordered"]
    selected_features: list[str] = [str(column) for column in split["features"]]
    config: dict[str, Any] = split["config"]
    folds: list[dict[str, Any]] = split["folds"]
    cleaning_stats: dict[str, int] = split["cleaning_stats"]
    excluded_columns: list[str] = split["excluded_columns"]
    original_row_count = cleaning_stats["original_row_count"]

    # Validate estimator params once before fitting any fold (no fold sees validation data).
    try:
        _ = _create_estimator(estimator_name, "regression", params)
    except TrainingError:
        raise
    except (TypeError, ValueError) as error:
        raise TrainingError(f"Invalid parameters for {estimator_name}: {error}") from error

    def make_pipeline(feature_schema: list[dict[str, str]], fit_columns: list[str]) -> Pipeline:
        numeric_columns = [item["name"] for item in feature_schema if item["type"] == "number"]
        transformers: list[tuple[str, Pipeline, list[str]]] = []
        for column in fit_columns:
            if column in numeric_columns:
                transformers.append(
                    (
                        f"numeric_{len(transformers)}",
                        Pipeline([("imputer", SimpleImputer(strategy=_numeric_imputation_strategy(column, preparation))), ("scaler", StandardScaler())]),
                        [column],
                    )
                )
            else:
                transformers.append(
                    (
                        f"categorical_{len(transformers)}",
                        Pipeline([("imputer", SimpleImputer(strategy="most_frequent")), ("encoder", OneHotEncoder(handle_unknown="ignore"))]),
                        [column],
                    )
                )
        return Pipeline([("preprocessor", ColumnTransformer(transformers)), ("model", _create_estimator(estimator_name, "regression", params))])

    evaluation_folds: list[dict[str, Any]] = []
    all_actual: list[float] = []
    all_predicted: list[float] = []
    fold_stats_list: list[dict[str, Any]] = []
    for fold in folds:
        fold_stats: dict[str, Any] = {}
        X_train, X_test, y_train, y_test, feature_schema = _prepare_temporal_fold(
            ordered=ordered,
            train_indices=fold["train_indices"],
            test_indices=fold["test_indices"],
            target_column=target_column,
            selected_features=selected_features,
            preparation=preparation,
            problem_type="regression",
            stats_out=fold_stats,
        )
        fold_stats_list.append(fold_stats)
        fold_feature_names = [item["name"] for item in feature_schema]
        pipeline = make_pipeline(feature_schema, fold_feature_names)
        # Preprocessing is fitted ONLY on this fold's training rows; validation rows are never seen.
        pipeline.fit(X_train.loc[:, fold_feature_names], y_train)
        predictions = pipeline.predict(X_test.loc[:, fold_feature_names])
        actual_values = [float(value) for value in y_test]
        predicted_values = [float(value) for value in predictions]
        all_actual.extend(actual_values)
        all_predicted.extend(predicted_values)
        metrics = _regression_metrics(actual_values, predicted_values)
        train_count = int(len(y_train))
        test_count = int(len(y_test))
        range_info = _temporal_date_ranges(
            ordered,
            [int(index) for index in X_train.index.tolist()],
            [int(index) for index in X_test.index.tolist()],
            config["time_column"],
        )
        evaluation = _build_evaluation(
            problem_type="regression",
            estimator_name=estimator_name,
            y_test=y_test,
            predictions=predictions,
            metrics=metrics,
            train_count=train_count,
            test_count=test_count,
            test_size=fold["test_row_count"],
            stratified=False,
        )
        _apply_temporal_split(
            evaluation,
            fold,
            config,
            train_count,
            test_count,
            range_info,
            X_train=X_train.loc[:, fold_feature_names],
            y_train=y_train,
            X_test=X_test.loc[:, fold_feature_names],
            y_test=y_test,
            fold_stats=fold_stats,
        )
        evaluation_folds.append({
            "fold": fold["fold"],
            "training_row_count": train_count,
            "validation_row_count": test_count,
            "requested_training_row_count": fold["train_row_count"],
            "requested_validation_row_count": fold["test_row_count"],
            "train_indices": fold["train_indices"],
            "test_indices": fold["test_indices"],
            **range_info,
            # requested policy vs actual removal, kept separate
            "requested_remove_rows": list(fold_stats.get("requested_remove_rows", [])),
            "remove_rows_requested": bool(fold_stats.get("remove_rows_requested", False)),
            "remove_rows": int(fold_stats.get("remove_rows", 0)),
            "missing_rows_removed": int(fold_stats.get("missing_rows_removed", 0)),
            "missing_values_removed": int(fold_stats.get("missing_values_removed", 0)),
            "metrics": metrics,
            "evaluation": evaluation,
        })

    overall_metrics = _regression_metrics(all_actual, all_predicted)
    final = folds[-1]
    # Separate final artifact fitting AFTER evaluation: all eligible cleaned history.
    artifact_stats: dict[str, Any] = {}
    X_train, y_train, feature_schema = _prepare_temporal_training_only(
        ordered=ordered,
        target_column=target_column,
        selected_features=selected_features,
        preparation=preparation,
        stats_out=artifact_stats,
    )
    feature_names = [item["name"] for item in feature_schema]
    pipeline = make_pipeline(feature_schema, feature_names)
    pipeline.fit(X_train.loc[:, feature_names], y_train)

    actual_folds = [{key: value for key, value in fold.items() if key != "evaluation"} for fold in evaluation_folds]
    temporal_report = _temporal_validation_report(config, folds, actual_folds)
    evaluation_mode = "chronological_holdout" if config["mode"] == "holdout" else "rolling_origin"
    split_strategy = "chronological_holdout" if config["mode"] == "holdout" else "rolling_origin"

    evaluation = _build_evaluation(
        problem_type="regression",
        estimator_name=estimator_name,
        y_test=pd.Series(all_actual, dtype=float),
        predictions=pd.Series(all_predicted, dtype=float),
        metrics=overall_metrics,
        train_count=int(len(y_train)),
        test_count=int(len(all_actual)),
        test_size=int(len(all_actual)),
        stratified=False,
    )
    evaluation["split"].update({
        "strategy": split_strategy,
        "requested_test_fraction": None,
        "actual_test_fraction": None,
        "test_fraction": None,
        "requested_test_size": None,
        "test_size": int(len(all_actual)),
        "actual_test_size": int(len(all_actual)),
        "actual_test_count": int(len(all_actual)),
        "random_state": None,
        "stratified": False,
        "single_holdout": config["mode"] == "holdout",
        "cross_validation": config["mode"] == "rolling_origin",
        "cross_validation_folds": int(config["n_splits"]) if config["mode"] == "rolling_origin" else 1,
        "fit_on": "training_rows_only",
        "training_predictions_used": False,
        "evaluated_on": "chronological_validation",
        "not_equivalent_to_random_split": True,
        "limitation": "Temporal evaluation is not equivalent to random-split performance; no future data is used for fitting.",
    })
    evaluation["evaluation_mode"] = evaluation_mode
    evaluation["metrics"] = overall_metrics
    evaluation["folds"] = evaluation_folds
    evaluation["temporal_validation"] = temporal_report
    evaluation["overall"] = {"n": len(all_actual), "validation_rows": len(all_actual), "metrics": overall_metrics}
    evaluation["not_equivalent_to_random_split"] = True

    missing_remaining = int(sum(int(X_train[column].isna().sum()) for column in feature_names))
    preparation_report = {
        **cleaning_stats,
        "resulting_row_count": int(len(ordered)),
        "requested_test_size": final["test_row_count"],
        "duplicate_handling": preparation.get("duplicate_handling", "keep"),
        "missing_target_removed": cleaning_stats["missing_target_removed"],
        # requested policy vs actual removal, kept separate; totals across every validation fold + final artifact prep
        "requested_remove_rows": sorted({column for stats in [*fold_stats_list, artifact_stats] for column in stats.get("requested_remove_rows", [])}),
        "remove_rows_requested": any(stats.get("remove_rows_requested", False) for stats in [*fold_stats_list, artifact_stats]),
        "remove_rows": int(sum(int(stats.get("remove_rows", 0)) for stats in [*fold_stats_list, artifact_stats])),
        "missing_rows_removed": int(sum(int(stats.get("missing_rows_removed", 0)) for stats in [*fold_stats_list, artifact_stats])),
        "missing_values_removed": int(sum(int(stats.get("missing_values_removed", 0)) for stats in [*fold_stats_list, artifact_stats])),
        # artifact-only scope + validation-only scope, separate from totals
        "final_artifact_missing_rows_removed": int(artifact_stats.get("missing_rows_removed", 0)),
        "final_artifact_missing_values_removed": int(artifact_stats.get("missing_values_removed", 0)),
        "final_artifact_remove_rows": int(artifact_stats.get("remove_rows", 0)),
        "validation_missing_rows_removed": int(sum(int(stats.get("missing_rows_removed", 0)) for stats in fold_stats_list)),
        "validation_missing_values_removed": int(sum(int(stats.get("missing_values_removed", 0)) for stats in fold_stats_list)),
        "validation_remove_rows": int(sum(int(stats.get("remove_rows", 0)) for stats in fold_stats_list)),
        "missing_values_remaining": missing_remaining,
        "remaining_missing_values": missing_remaining,
        "rows_removed": original_row_count - int(len(ordered)),
        "target": str(target_column),
        "features": [str(column) for column in feature_names],
        "excluded_columns": excluded_columns,
        "type_overrides": dict(preparation.get("type_overrides", {})),
        "missing_strategies": dict(preparation.get("missing", {})),
        "feature_schema": feature_schema,
        "final_artifact_feature_schema": feature_schema,
        "preview_columns": [target_column, *feature_names],
        "warnings": ["Temporal validation uses verified chronological order; no future data is used for fitting."],
        "valid": True,
        "temporal_validation": temporal_report,
    }

    explainability = _build_explainability(pipeline=pipeline, estimator_name=estimator_name, problem_type="regression", feature_names=feature_names)
    artifacts_dir.mkdir(parents=True, exist_ok=True)
    artifact_name = f"{job_id}.joblib"
    artifact_path = artifacts_dir / artifact_name
    temporary_path = artifacts_dir / f".{job_id}.joblib.tmp"
    artifact_existed = artifact_path.exists() or artifact_path.is_symlink()
    if artifact_existed:
        raise TrainingError("The model artifact already exists.")
    temporary_existed = temporary_path.exists() or temporary_path.is_symlink()
    if temporary_existed:
        raise TrainingError("The model artifact temporary file already exists.")

    result = {
        "status": "completed",
        "model_id": str(job_id),
        "artifact_path": artifact_name,
        "model_name": model_name,
        "estimator": estimator_name,
        "problem_type": "regression",
        "target_column": target_column,
        "feature_schema": feature_schema,
        "final_artifact_feature_schema": feature_schema,
        "preparation": preparation_report,
        "training_rows": int(len(y_train)),
        "test_rows": int(len(all_actual)),
        "metrics": overall_metrics,
        "evaluation": evaluation,
        "explainability": explainability,
        "feature_importance": explainability.get("feature_importance", []),
        "temporal_validation": temporal_report,
    }

    created_by_this_call = False
    setattr(pipeline, "modelforge_model_id", str(job_id))
    setattr(pipeline, "modelforge_artifact_schema_version", ARTIFACT_SCHEMA_VERSION)
    setattr(pipeline, "modelforge_sklearn_version", sklearn.__version__)
    # Optional metadata only; ARTIFACT_SCHEMA_VERSION stays 1 and legacy artifacts remain loadable.
    setattr(pipeline, "modelforge_temporal_validation", temporal_report)
    try:
        created_by_this_call = True
        joblib.dump(pipeline, temporary_path)
        os.replace(temporary_path, artifact_path)
        return result
    except BaseException as error:
        _cleanup_new_artifact(temporary_path)
        if created_by_this_call and not artifact_existed:
            _cleanup_new_artifact(artifact_path)
        if isinstance(error, (OSError, TypeError, ValueError)):
            raise TrainingError("The trained model could not be saved.") from error
        raise


def _temporal_split_overrides(
    fold: dict[str, Any],
    config: dict[str, Any],
    *,
    no_identical_row_in_train_and_test: bool = True,
    fold_stats: dict[str, Any] | None = None,
) -> dict[str, Any]:
    stats = fold_stats or {}
    return {
        "strategy": "chronological_holdout" if config["mode"] == "holdout" else "rolling_origin",
        "requested_test_fraction": None,
        "actual_test_fraction": None,
        "test_fraction": None,
        "requested_test_size": fold["test_row_count"],
        "test_size": fold["test_row_count"],
        "actual_test_size": fold["test_row_count"],
        "requested_training_size": fold["train_row_count"],
        "actual_training_size": fold["train_row_count"],
        "random_state": None,
        "stratified": False,
        "held_out_only": True,
        "evaluated_on": "chronological_validation",
        "fit_on": "training_rows_only",
        "training_predictions_used": False,
        "single_holdout": config["mode"] == "holdout",
        "cross_validation": config["mode"] == "rolling_origin",
        "cross_validation_folds": config["n_splits"] if config["mode"] == "rolling_origin" else 1,
        "test_size_validated": True,
        # computed, not hardcoded; nothing is dropped for this check
        "no_identical_row_in_train_and_test": bool(no_identical_row_in_train_and_test),
        "baseline_compared": False,
        # requested policy vs actual removal, kept separate
        "requested_remove_rows": list(stats.get("requested_remove_rows", [])),
        "remove_rows_requested": bool(stats.get("remove_rows_requested", False)),
        "remove_rows": int(stats.get("remove_rows", 0)),
        "remove_rows_actual": int(stats.get("remove_rows_actual", stats.get("remove_rows", 0))),
        "missing_rows_removed": int(stats.get("missing_rows_removed", 0)),
        "missing_values_removed": int(stats.get("missing_values_removed", 0)),
        "time_column": config["time_column"],
        "entity_column": config["entity_column"],
        "gap": config["gap"],
        "test_window": config["test_window"],
        "step": config["step"],
        "limitation": "Temporal evaluation is not equivalent to random-split performance; no future data is used.",
    }


def _temporal_validation_report(config: dict[str, Any], folds: list[dict[str, Any]], evaluation_folds: list[dict[str, Any]]) -> dict[str, Any]:
    actual_folds = [{key: value for key, value in fold.items() if key != "evaluation"} for fold in evaluation_folds]
    return {
        **config,
        "enabled": True,
        "requested_folds": folds,
        "actual_folds": actual_folds,
        "fold_count": len(actual_folds),
        "evaluation_mode": "chronological_holdout" if config["mode"] == "holdout" else "rolling_origin",
        "not_equivalent_to_random_split": True,
    }


def _build_explainability(
    pipeline: Pipeline,
    estimator_name: str,
    problem_type: str,
    feature_names: list[str],
) -> dict[str, Any]:
    preprocessor = pipeline.named_steps.get("preprocessor")
    model = pipeline.named_steps.get("model")
    note = "Feature importance shows model reliance or association, NOT proof of causation."
    warnings: list[str] = []
    unavailable_reason = None

    if preprocessor is None or model is None:
        return {
            "schema_version": 1,
            "available": False,
            "algorithm": estimator_name,
            "problem_type": problem_type,
            "feature_importance": [],
            "original_feature_importance": [],
            "transformed_features": [],
            "transformed_importance": [],
            "unavailable_reason": "Fitted preprocessing/model steps are unavailable.",
            "warnings": ["Explainability is unavailable; no values were fabricated."],
            "causation_note": note,
        }

    try:
        raw_transformed_names = list(preprocessor.get_feature_names_out(feature_names))
    except (AttributeError, TypeError, ValueError):
        raw_transformed_names = []
        warnings.append("Could not obtain transformed feature names; original names are preserved where possible.")

    transformed_names = [str(name) for name in raw_transformed_names]
    transformed_metadata = _transformed_feature_metadata(preprocessor, feature_names, transformed_names)
    original_features = [str(column) for column in feature_names]

    if estimator_name in {"random_forest", "decision_tree"}:
        raw_values = np.asarray(getattr(model, "feature_importances_", []), dtype=float).ravel()
        importance_kind = "native_feature_importance"
        direction_kind = "non_negative_importance"
    elif estimator_name in {"linear_regression", "logistic_regression"}:
        raw_values = np.asarray(getattr(model, "coef_", []), dtype=float)
        importance_kind = "coefficient"
        direction_kind = "positive_or_negative_coefficient"
    else:
        raw_values = np.asarray([], dtype=float)
        importance_kind = "unavailable"
        direction_kind = "unavailable"

    expected_count = len(transformed_names) if transformed_names else (original_features and len(original_features) or 0)
    if raw_values.size == 0:
        transformed_values = [None] * len(transformed_names or original_features)
        unavailable_reason = "The fitted estimator does not expose native feature importance or coefficients."
        warnings.append("Explainability values are unavailable; no zero was invented.")
    else:
        transformed_values = [_safe_float(value) for value in raw_values.ravel()]
        if expected_count and len(transformed_values) != expected_count:
            warnings.append(f"Estimator returned {len(transformed_values)} values for {expected_count} transformed feature(s); unmatched values are not mapped.")
        if len(transformed_values) < expected_count:
            transformed_values.extend([None] * (expected_count - len(transformed_values)))
        elif len(transformed_values) > expected_count:
            transformed_values = transformed_values[:expected_count]

    # Logistic regression has one coefficient row per class. Keep class-level values in transformed rows;
    # use maximum absolute class coefficient for original-feature ranking and label mixed directions honestly.
    logistic_class_rows: list[list[float | None]] = []
    logistic_classes: list[str] = []
    if estimator_name == "logistic_regression" and raw_values.size:
        if raw_values.ndim == 1:
            logistic_class_rows = [[_safe_float(value) for value in raw_values]]
        else:
            logistic_class_rows = [[_safe_float(value) for value in row] for row in raw_values]
        logistic_classes = [str(_json_scalar(value)) for value in list(getattr(model, "classes_", []))]
        if logistic_class_rows:
            transformed_values = [_safe_float(value) for value in logistic_class_rows[0]] if len(logistic_class_rows) == 1 else [
                _safe_float(max((abs(value) for value in row if value is not None), default=None))
                for row in zip(*[[None if v is None else v for v in row] for row in logistic_class_rows])
            ]
        # Preserve per-class detail separately; transformed_importance uses max abs for ranking.
        transformed_metadata = _add_logistic_class_values(transformed_metadata, logistic_class_rows, logistic_classes, transformed_names)

    names_for_mapping = transformed_names if transformed_names else [str(column) for column in original_features]
    metadata_for_mapping = transformed_metadata
    if len(metadata_for_mapping) != len(names_for_mapping):
        metadata_for_mapping = [
            {"name": name, "original_feature": _infer_original_feature(name, original_features), "transformed": "unknown", "category_value": None}
            for name in names_for_mapping
        ]

    transformed_importance: list[dict[str, Any]] = []
    for index, name in enumerate(names_for_mapping):
        meta = metadata_for_mapping[index] if index < len(metadata_for_mapping) else {"name": name, "original_feature": _infer_original_feature(name, original_features)}
        value = transformed_values[index] if index < len(transformed_values) else None
        original = str(meta.get("original_feature") or _infer_original_feature(name, original_features))
        transformed_importance.append({
            "name": name,
            "transformed_feature": name,
            "original_feature": original,
            "feature": original,
            "value": value,
            "importance": value if importance_kind != "coefficient" else None,
            "absolute_importance": abs(value) if value is not None else None,
            "magnitude": abs(value) if value is not None else None,
            "coefficient": value if importance_kind == "coefficient" else None,
            "absolute_coefficient": abs(value) if importance_kind == "coefficient" and value is not None else None,
            "direction": _direction(value) if importance_kind != "native_feature_importance" or estimator_name not in {"random_forest", "decision_tree"} else ("positive" if value and value > 0 else "zero" if value == 0 else "unavailable"),
            "transform": meta.get("transform", "unknown"),
            "category_value": meta.get("category_value"),
            "classes": meta.get("classes"),
            "class_coefficients": meta.get("class_coefficients"),
            "available": value is not None,
        })

    grouped: dict[str, list[dict[str, Any]]] = {}
    for row in transformed_importance:
        grouped.setdefault(row["original_feature"], []).append(row)

    feature_importance: list[dict[str, Any]] = []
    for original, rows in grouped.items():
        values = [row["value"] for row in rows if isinstance(row["value"], (int, float)) and math.isfinite(row["value"])]
        absolute_values = [abs(value) for value in values]
        if importance_kind == "native_feature_importance":
            group_value = float(sum(values)) if values else None
            coefficient = None
            max_abs = float(max(absolute_values)) if absolute_values else None
        else:
            group_value = None
            coefficient = float(values[0]) if len(rows) == 1 and len(values) == 1 else None
            max_abs = float(max(absolute_values)) if absolute_values else None
        direction = _group_direction(values, len(rows), importance_kind)
        feature_importance.append({
            "feature": original,
            "original_feature": original,
            "name": original,
            "importance": group_value if importance_kind == "native_feature_importance" else max_abs,
            "relative_importance": None,
            "coefficient": coefficient,
            "absolute_coefficient": max_abs,
            "magnitude": max_abs,
            "score": max_abs,
            "direction": direction,
            "transformed_count": len(rows),
            "transformed_features": [row["name"] for row in rows],
            "transformed": rows,
            "available": bool(values),
        })

    total = sum(row["magnitude"] for row in feature_importance if isinstance(row["magnitude"], (int, float)) and math.isfinite(row["magnitude"]))
    for row in feature_importance:
        value = row["magnitude"]
        row["relative_importance"] = (value / total) if total and value is not None and math.isfinite(value) else None
        row["relative"] = row["relative_importance"]
    feature_importance.sort(key=lambda row: (row["magnitude"] is None, -(row["magnitude"] or 0), row["feature"]))

    if not feature_importance or not any(row["available"] for row in feature_importance):
        warnings.append("No usable feature-importance values are available.")
    if feature_importance and all((row["magnitude"] or 0) == 0 for row in feature_importance if row["available"]):
        warnings.append("All available importance/coefficient magnitudes are zero; model relies equally on no listed feature according to this metric.")
    if estimator_name in {"linear_regression", "logistic_regression"}:
        warnings.append("Coefficient magnitudes are scale-dependent for numeric features; one-hot categorical coefficients are relative to the model's reference category.")
    if estimator_name == "logistic_regression" and len(logistic_classes) > 2:
        warnings.append("Multiclass logistic regression has one coefficient row per class; direction is mixed unless a single transformed value supports it.")

    return {
        "schema_version": 1,
        "available": any(row["available"] for row in feature_importance),
        "algorithm": estimator_name,
        "problem_type": problem_type,
        "importance_kind": importance_kind,
        "direction_kind": direction_kind,
        "feature_importance": feature_importance,
        "original_feature_importance": feature_importance,
        "ranked_features": feature_importance,
        "transformed_features": transformed_importance,
        "transformed_importance": transformed_importance,
        "transformed_coefficients": transformed_importance if importance_kind == "coefficient" else [],
        "transformed_names": names_for_mapping,
        "original_features": original_features,
        "selected_features": original_features,
        "classes": logistic_classes,
        "unavailable_reason": unavailable_reason,
        "warnings": warnings,
        "causation_note": note,
        "not_causation": note,
        "uses_actual_fitted_model": True,
        "uses_training_predictions_only": False,
        "not_separately_trained": True,
    }


def _transformed_feature_metadata(preprocessor: Any, original_features: list[str], transformed_names: list[str]) -> list[dict[str, Any]]:
    metadata: list[dict[str, Any]] = []
    try:
        transformers = getattr(preprocessor, "transformers_", [])
    except (AttributeError, TypeError):
        transformers = []

    for transformer_name, transformer, columns in transformers:
        if transformer == "drop":
            continue
        source_columns = _source_columns(columns)
        source_names = [str(column) for column in source_columns if str(column) in original_features]
        if transformer == "passthrough":
            output_names = source_names
        else:
            try:
                output_names = [str(name) for name in transformer.get_feature_names_out(source_columns)]
            except (AttributeError, TypeError, ValueError):
                output_names = [f"{column}" for column in source_columns]
        prefix = f"{transformer_name}__"
        for output in output_names:
            output_name = str(output)
            if output_name.startswith(prefix):
                output_name = output_name[len(prefix):]
            original = output_name
            category_value = None
            transform = "passthrough" if transformer == "passthrough" else "numeric"
            if len(source_names) == 1 and source_names[0] in original_features:
                original = source_names[0]
            if len(source_names) == 1:
                original = source_names[0]
                if output_name != original:
                    # OneHotEncoder emits `<original>_<category>`; strip original + `_` for category label.
                    if output_name.startswith(original + "_"):
                        category_value = output_name[len(original) + 1:]
                    elif output_name.startswith(original):
                        category_value = output_name[len(original):] or None
                    transform = "categorical_one_hot"
            elif len(source_names) > 1:
                matches = [name for name in source_names if output_name == name or output_name.startswith(name + "_")]
                original = matches[0] if matches else original
                if matches and output_name != original:
                    category_value = output_name[len(original) + 1:]
                    transform = "categorical_one_hot"
            metadata.append({
                "name": f"{prefix}{output_name}",
                "original_feature": original,
                "transform": transform,
                "category_value": category_value,
            })

    if transformed_names:
        by_name = {str(item["name"]): item for item in metadata}
        aligned = [by_name.get(name, {"name": name, "original_feature": _infer_original_feature(name, original_features), "transform": "unknown", "category_value": None}) for name in transformed_names]
        return aligned
    return metadata


def _add_logistic_class_values(transformed_metadata: list[dict[str, Any]], class_rows: list[list[float | None]], classes: list[str], transformed_names: list[str]) -> list[dict[str, Any]]:
    names = transformed_names or [str(item.get("name", "")) for item in transformed_metadata]
    result: list[dict[str, Any]] = []
    for index in range(len(names)):
        meta = dict(transformed_metadata[index]) if index < len(transformed_metadata) else {"name": names[index], "original_feature": _infer_original_feature(names[index], [])}
        meta["classes"] = classes
        meta["class_coefficients"] = [
            {"class": classes[class_index] if class_index < len(classes) else str(class_index), "coefficient": row[index] if index < len(row) else None}
            for class_index, row in enumerate(class_rows)
        ]
        result.append(meta)
    return result


def _source_columns(columns: Any) -> list[Any]:
    if isinstance(columns, slice):
        return []
    if isinstance(columns, str):
        return [columns]
    try:
        return list(columns)
    except TypeError:
        return [columns]


def _infer_original_feature(name: str, original_features: list[str]) -> str:
    stripped = name.split("__", 1)[-1]
    for feature in sorted(original_features, key=len, reverse=True):
        if stripped == feature or stripped.startswith(feature + "_"):
            return feature
    return stripped


def _direction(value: float | None) -> str:
    if value is None:
        return "unavailable"
    if value > 0:
        return "positive"
    if value < 0:
        return "negative"
    return "zero"


def _group_direction(values: list[float], row_count: int, importance_kind: str) -> str:
    if not values:
        return "unavailable"
    if importance_kind == "native_feature_importance":
        return "non_negative" if min(values) >= 0 else "mixed"
    positive = any(value > 0 for value in values)
    negative = any(value < 0 for value in values)
    if positive and negative:
        return "mixed"
    if positive:
        return "positive"
    if negative:
        return "negative"
    return "zero"


def _build_evaluation(
    problem_type: str,
    estimator_name: str,
    y_test: pd.Series,
    predictions: Any,
    metrics: dict[str, float | None],
    train_count: int,
    test_count: int,
    test_size: int,
    stratified: bool,
    no_identical_row_in_train_and_test: bool = True,
) -> dict[str, Any]:
    actual_values = list(y_test)
    predicted_values = list(predictions)
    total = train_count + test_count
    actual_test_fraction = (test_count / total) if total else None
    sample_counts = {
        "total": total,
        "training": train_count,
        "test": test_count,
        "training_rows": train_count,
        "test_rows": test_count,
        "training_count": train_count,
        "test_count": test_count,
        "test_size": test_count,
        "requested_test_size": test_size,
        "actual_test_count": test_count,
        "held_out": test_count,
    }
    split = {
        # L-4: preserve 80/20 + random_state=42, but report ACTUAL post-filter counts, not just configured targets.
        "strategy": "80/20 requested",
        "requested_test_fraction": 0.2,
        "actual_test_fraction": actual_test_fraction,
        "test_fraction": actual_test_fraction,
        "requested_test_size": test_size,
        "test_size": test_count,
        "actual_test_size": test_count,
        "actual_test_count": test_count,
        "actual_train_count": train_count,
        "total_count": total,
        "random_state": 42,
        "stratified": stratified,
        "held_out_only": True,
        "evaluated_on": "held_out_test_set",
        "fit_on": "training_set_only",
        "training_predictions_used": False,
        # M-6 evaluation clarity
        "single_holdout": True,
        "cross_validation": False,
        "test_size_validated": test_count >= 1 and total > test_count,
        "no_identical_row_in_train_and_test": bool(no_identical_row_in_train_and_test),
        "baseline_compared": problem_type == "classification",
        "limitation": "Single 80/20 requested random holdout; actual counts reflect preprocessing/row removal and leakage filtering; not cross-validated; not proof of generalization.",
    }
    warnings: list[str] = []
    if test_count < 10:
        warnings.append(f"Only {test_count} held-out test row(s); metrics may be unstable.")
    evaluation: dict[str, Any] = {
        "schema_version": 1,
        "problem_type": problem_type,
        "algorithm": estimator_name,
        "sample_counts": sample_counts,
        "split": split,
        "metrics": metrics,
        "warnings": warnings,
        "metric_explanations": _metric_explanations(problem_type),
    }

    if problem_type == "classification":
        evaluation.update(_classification_evaluation(actual_values, predicted_values, metrics, test_count, warnings))
    else:
        evaluation.update(_regression_evaluation(actual_values, predicted_values, metrics, test_count, warnings))

    return evaluation


def _classification_evaluation(
    actual_values: list[Any],
    predicted_values: list[Any],
    metrics: dict[str, float | None],
    test_count: int,
    warnings: list[str],
) -> dict[str, Any]:
    labels: list[Any] = []
    seen: set[str] = set()
    for value in [*actual_values, *predicted_values]:
        key = _label(value)
        if key not in seen:
            seen.add(key)
            labels.append(value)

    matrix = confusion_matrix(actual_values, predicted_values, labels=labels)
    label_names = [_label(value) for value in labels]
    actual_series = pd.Series([_label(value) for value in actual_values])
    predicted_series = pd.Series([_label(value) for value in predicted_values])
    support = actual_series.value_counts()
    predicted_counts = predicted_series.value_counts()

    try:
        precision_values = precision_score(actual_values, predicted_values, labels=labels, average=None, zero_division=np.nan)
        recall_values = recall_score(actual_values, predicted_values, labels=labels, average=None, zero_division=np.nan)
        f1_values = f1_score(actual_values, predicted_values, labels=labels, average=None, zero_division=np.nan)
    except ValueError:
        precision_values = [np.nan] * len(labels)
        recall_values = [np.nan] * len(labels)
        f1_values = [np.nan] * len(labels)

    per_class: list[dict[str, Any]] = []
    undefined = False
    for index, label_name in enumerate(label_names):
        precision = _safe_float(precision_values[index])
        recall = _safe_float(recall_values[index])
        f1 = _safe_float(f1_values[index])
        undefined = undefined or precision is None or recall is None or f1 is None
        per_class.append({
            "class": label_name,
            "label": label_name,
            "support": int(support.get(label_name, 0)),
            "actual_count": int(support.get(label_name, 0)),
            "predicted_count": int(predicted_counts.get(label_name, 0)),
            "precision": precision,
            "recall": recall,
            "f1": f1,
            "f1_score": f1,
        })

    cells = []
    for actual_index, actual in enumerate(label_names):
        for predicted_index, predicted in enumerate(label_names):
            count = int(matrix[actual_index][predicted_index])
            cells.append({
                "actual": actual,
                "actual_class": actual,
                "predicted": predicted,
                "predicted_class": predicted,
                "count": count,
                "row_percent": _safe_float(count / max(int(matrix[actual_index].sum()), 1)),
            })

    if undefined:
        warnings.append("Some per-class metrics are undefined; null is shown instead of treating them as zero.")
    if metrics.get("accuracy") is None:
        warnings.append("Accuracy is undefined for this held-out set.")
    if len(label_names) < 2:
        warnings.append("Only one class is present in the held-out set; classification metrics are not reliable.")

    counts = sorted(int(v) for v in support.values)
    imbalance_ratio = (counts[-1] / counts[0]) if counts and counts[0] > 0 else None
    if imbalance_ratio is not None and imbalance_ratio >= 3:
        warnings.append("Classes are imbalanced in the held-out set; weighted metrics can hide minority-class errors; inspect macro + minority recall.")
    if any(int(support.get(name, 0)) < 2 for name in label_names):
        warnings.append("At least one class has fewer than two held-out examples; per-class metrics are unstable.")
    if any(int(predicted_counts.get(name, 0)) == 0 for name in label_names):
        warnings.append("At least one class has no predicted examples; inspect its recall and confusion-matrix row.")
    if test_count < 30:
        warnings.append("Small held-out set; treat classification metrics as preliminary.")

    per_class_recalls = [row["recall"] for row in per_class if row["recall"] is not None]
    majority_baseline = (counts[-1] / test_count) if test_count and counts else None
    return {
        "classes": label_names,
        "class_labels": label_names,
        "confusion_matrix": {
            "labels": label_names,
            "classes": label_names,
            "matrix": matrix.astype(int).tolist(),
            "rows": "actual",
            "columns": "predicted",
            "cells": cells,
        },
        "per_class": per_class,
        # M-4 evaluation clarity
        "precision_macro": metrics.get("precision_macro"),
        "recall_macro": metrics.get("recall_macro"),
        "f1_macro": metrics.get("f1_macro"),
        "minority_recall": min(per_class_recalls) if per_class_recalls else None,
        "majority_class_baseline_accuracy": _safe_float(majority_baseline),
        "class_imbalance_ratio": _safe_float(imbalance_ratio),
        "class_weight": "not set by default; pass params.class_weight for classification balancing",
        "undefined_metrics_as": None,
    }


def _regression_evaluation(
    actual_values: list[Any],
    predicted_values: list[Any],
    metrics: dict[str, float | None],
    test_count: int,
    warnings: list[str],
) -> dict[str, Any]:
    pairs = []
    residuals: list[float] = []
    for index, (actual_raw, predicted_raw) in enumerate(zip(actual_values, predicted_values), start=1):
        try:
            actual = float(actual_raw)
            predicted = float(predicted_raw)
        except (TypeError, ValueError):
            actual = float("nan")
            predicted = float("nan")
        residual = actual - predicted
        if math.isfinite(actual) and math.isfinite(predicted) and math.isfinite(residual):
            residuals.append(residual)
        pairs.append({
            "row": index,
            "actual": _safe_float(actual),
            "predicted": _safe_float(predicted),
            "residual": _safe_float(residual),
            "error": _safe_float(residual),
            "absolute_error": _safe_float(abs(residual)),
            "squared_error": _safe_float(residual * residual),
        })

    if residuals:
        residual_array = np.asarray(residuals, dtype=float)
        residual_mean = float(np.mean(residual_array))
        residual_std = float(np.std(residual_array))
        residual_analysis = {
            "count": len(residuals),
            "mean": _safe_float(residual_mean),
            "std": _safe_float(residual_std),
            "mae": _safe_float(np.mean(np.abs(residual_array))),
            "rmse": _safe_float(np.sqrt(np.mean(residual_array**2))),
            "min": _safe_float(np.min(residual_array)),
            "max": _safe_float(np.max(residual_array)),
            "max_absolute_error": _safe_float(np.max(np.abs(residual_array))),
            "mean_residual": _safe_float(residual_mean),
            "residual_std": _safe_float(residual_std),
            "positive_residuals": int(np.sum(residual_array > 0)),
            "negative_residuals": int(np.sum(residual_array < 0)),
            "zero_residuals": int(np.sum(residual_array == 0)),
        }
    else:
        residual_analysis = {
            "count": 0, "mean": None, "std": None, "mae": None, "rmse": None,
            "min": None, "max": None, "max_absolute_error": None,
            "mean_residual": None, "residual_std": None,
            "positive_residuals": 0, "negative_residuals": 0, "zero_residuals": 0,
        }

    if metrics.get("r2") is None:
        warnings.append("R² is undefined for this held-out set.")
    if metrics.get("r2") is not None and metrics["r2"] < 0:
        warnings.append("R² is negative; the model performs worse than a simple constant baseline on this held-out set.")
    if test_count < 10:
        warnings.append("Small held-out set; regression metrics and residuals are preliminary.")
    if residual_analysis["mean"] is not None and abs(residual_analysis["mean"]) > 0 and residual_analysis["rmse"] is not None and abs(residual_analysis["mean"]) > 0.5 * residual_analysis["rmse"]:
        warnings.append("Residuals have a non-trivial mean; check for systematic bias.")

    return {
        "actual_vs_predicted": pairs,
        "residuals": pairs,
        "residual_analysis": residual_analysis,
    }


def _metric_explanations(problem_type: str) -> dict[str, str]:
    if problem_type == "classification":
        return {
            "accuracy": "Share of held-out records whose predicted class equals the actual class.",
            "precision": "Of records predicted as a class, how many really belong to it; undefined predicted-class cases are null.",
            "recall": "Of records actually in a class, how many were found; missed records count against it.",
            "f1": "Harmonic mean of precision and recall; balances missing cases and false alarms.",
            "f1_score": "Harmonic mean of precision and recall; balances missing cases and false alarms.",
            "confusion_matrix": "Rows are actual classes and columns are predicted classes; diagonal cells are correct predictions.",
            "precision_macro": "Unweighted mean precision across classes; undefined classes are null.",
            "recall_macro": "Unweighted mean recall across classes; undefined classes are null.",
            "f1_macro": "Unweighted mean F1 across classes; undefined classes are null.",
            "minority_recall": "Lowest per-class recall; undefined per-class recalls are omitted.",
            "majority_class_baseline_accuracy": "Accuracy of always predicting the majority class; compare model accuracy against this.",
            "class_weight": "Optional params.class_weight for classification balancing; not enabled by default.",
        }
    return {
        "r2": "Share of target variation explained versus a constant baseline; negative means worse than that baseline.",
        "mae": "Average absolute error in target units; lower is better.",
        "rmse": "Square root of average squared error in target units; penalizes large errors more.",
        "residual": "Actual minus predicted; positive means underprediction and negative means overprediction.",
        "actual_vs_predicted": "Each held-out actual value beside its model prediction; points near the diagonal are closer.",
    }


def _safe_float(value: Any) -> float | None:
    try:
        number = float(value)
    except (TypeError, ValueError):
        return None
    return number if math.isfinite(number) else None


def _label(value: Any) -> str:
    return str(_json_scalar(value))


def _create_estimator(
    estimator_name: str,
    problem_type: str,
    params: dict[str, Any],
) -> Any:
    estimator_parameters = {key: value for key, value in params.items() if key not in {"estimator", "features", "preparation", "temporal_validation"}}

    allowed_parameters = {
        "linear_regression": {"fit_intercept", "positive"},
        "logistic_regression": {"C", "max_iter", "class_weight"},
        "decision_tree": {"max_depth", "min_samples_split", "min_samples_leaf", "class_weight"},
        "random_forest": {"n_estimators", "max_depth", "min_samples_split", "min_samples_leaf", "class_weight"},
    }
    if estimator_name not in allowed_parameters:
        raise TrainingError(f"Unsupported estimator '{estimator_name}'.")

    unsupported_parameters = set(estimator_parameters) - allowed_parameters[estimator_name]
    if unsupported_parameters:
        names = ", ".join(sorted(unsupported_parameters))
        raise TrainingError(f"Unsupported parameters for {estimator_name}: {names}.")

    integer_limits = {
        "n_estimators": (1, 500),
        "max_depth": (1, 100),
        "min_samples_split": (2, 1000),
        "min_samples_leaf": (1, 500),
        "max_iter": (100, 5000),
    }
    for name, (minimum, maximum) in integer_limits.items():
        if name in estimator_parameters:
            value = estimator_parameters[name]
            if isinstance(value, bool) or not isinstance(value, int) or not minimum <= value <= maximum:
                raise TrainingError(f"{name} must be an integer between {minimum} and {maximum}.")

    if "C" in estimator_parameters:
        value = estimator_parameters["C"]
        if isinstance(value, bool) or not isinstance(value, (int, float)) or not 0 < value <= 1000:
            raise TrainingError("C must be a number greater than 0 and no greater than 1000.")

    for name in ("fit_intercept", "positive"):
        if name in estimator_parameters and not isinstance(estimator_parameters[name], bool):
            raise TrainingError(f"{name} must be a boolean.")

    if estimator_name == "linear_regression" and problem_type == "regression":
        return LinearRegression(**estimator_parameters)
    if estimator_name == "logistic_regression" and problem_type == "classification":
        return LogisticRegression(**{"max_iter": 1000, **estimator_parameters})
    if estimator_name == "decision_tree":
        model_type = DecisionTreeClassifier if problem_type == "classification" else DecisionTreeRegressor
        return model_type(random_state=42, **estimator_parameters)
    if estimator_name == "random_forest":
        model_type = RandomForestClassifier if problem_type == "classification" else RandomForestRegressor
        return model_type(**{"n_estimators": 100, "random_state": 42, **estimator_parameters})

    raise TrainingError(f"Estimator '{estimator_name}' is not supported for {problem_type}.")


def load_saved_model(model_id: UUID, artifacts_dir: Path) -> tuple[Pipeline, list[dict[str, str]]]:
    artifacts_root = artifacts_dir.resolve()
    artifact_path = artifacts_dir / f"{model_id}.joblib"
    if artifact_path.is_symlink():
        raise ModelArtifactNotFound("The requested model artifact is unavailable.")

    try:
        resolved_path = artifact_path.resolve(strict=True)
    except FileNotFoundError as error:
        raise ModelArtifactNotFound("The requested model artifact was not found.") from error

    if resolved_path.parent != artifacts_root or not resolved_path.is_file():
        raise ModelArtifactNotFound("The requested model artifact is unavailable.")

    try:
        pipeline = joblib.load(resolved_path)
    except (
        AttributeError,
        EOFError,
        ImportError,
        IndexError,
        KeyError,
        OSError,
        pickle.UnpicklingError,
        TypeError,
        ValueError,
    ) as error:
        raise ModelArtifactError("The saved model artifact could not be loaded.") from error

    if not isinstance(pipeline, Pipeline):
        raise ModelArtifactError("The saved artifact is not a supported model pipeline.")

    stored_model_id = getattr(pipeline, "modelforge_model_id", None)
    if stored_model_id is not None and stored_model_id != str(model_id):
        raise ModelArtifactError("The saved artifact does not belong to the requested model.")

    # L-6: version new artifacts; missing metadata on legacy artifacts is graceful, incompatible metadata is rejected.
    stored_schema_version = getattr(pipeline, "modelforge_artifact_schema_version", None)
    if stored_schema_version is not None and str(stored_schema_version) != str(ARTIFACT_SCHEMA_VERSION):
        raise ModelArtifactError("The saved artifact schema version is incompatible.")
    stored_sklearn_version = getattr(pipeline, "modelforge_sklearn_version", None)
    if stored_sklearn_version is not None and not _sklearn_version_compatible(str(stored_sklearn_version), sklearn.__version__):
        raise ModelArtifactError("The saved artifact was created with an incompatible scikit-learn version.")

    feature_names = getattr(pipeline, "feature_names_in_", None)
    preprocessor = pipeline.named_steps.get("preprocessor")
    transformers = getattr(preprocessor, "transformers_", None)
    if feature_names is None or transformers is None:
        raise ModelArtifactError("The saved model does not contain its training feature schema.")

    feature_types: dict[str, str] = {}
    for transformer_name, _, columns in transformers:
        is_numeric = transformer_name == "numeric" or str(transformer_name).startswith("numeric_")
        is_categorical = transformer_name == "categorical" or str(transformer_name).startswith("categorical_")
        if not is_numeric and not is_categorical:
            continue
        if isinstance(columns, str):
            column_names = [columns]
        else:
            column_names = [str(column) for column in columns]
        feature_type = "number" if is_numeric else "category"
        feature_types.update({column: feature_type for column in column_names})

    schema = [
        {"name": str(column), "type": feature_types[str(column)]}
        for column in feature_names
        if str(column) in feature_types
    ]
    if len(schema) != len(feature_names) or not schema:
        raise ModelArtifactError("The saved model has an incomplete training feature schema.")

    return pipeline, schema


def _sklearn_version_compatible(stored: str, current: str) -> bool:
    def major(version: str) -> str:
        parts = version.strip().split(".")
        return parts[0] if parts and parts[0] else version.strip()

    return major(stored) == major(current)


def read_prediction_csv(
    contents: bytes,
    filename: str,
    max_rows: int,
    max_columns: int | None = None,
    max_cells: int | None = None,
) -> pd.DataFrame:
    if Path(filename).suffix.lower() != ".csv":
        raise PredictionError("Prediction input must be a CSV file.")

    try:
        decoded = contents.decode("utf-8-sig")
        raw_header = next(csv.reader(StringIO(decoded), strict=True), [])
    except (UnicodeDecodeError, csv.Error) as error:
        raise PredictionError("The prediction CSV could not be parsed.") from error
    raw_header = _normalize_column_names(raw_header)
    try:
        _validate_column_names(raw_header, PredictionError)
    except PredictionError as error:
        raise PredictionError(str(error).replace("dataset", "prediction CSV")) from error
    try:
        _validate_csv_shape(decoded, max_rows, max_columns, max_cells, PredictionLimitError, strict=True)
    except csv.Error as error:
        raise PredictionError("The prediction CSV could not be parsed.") from error

    try:
        frame = pd.read_csv(BytesIO(contents), encoding="utf-8-sig", nrows=max_rows + 1, on_bad_lines="error")
    except (
        OSError,
        TypeError,
        ValueError,
        UnicodeDecodeError,
        pd.errors.EmptyDataError,
        pd.errors.ParserError,
    ) as error:
        raise PredictionError("The prediction CSV could not be parsed.") from error

    # Safely normalize headers without changing feature meaning; extra columns remain ignored downstream.
    frame.columns = _normalize_column_names(frame.columns)
    try:
        _validate_column_names(frame.columns, PredictionError)
    except PredictionError as error:
        raise PredictionError(str(error).replace("dataset", "prediction CSV")) from error
    if frame.empty:
        raise PredictionError("The prediction CSV must contain at least one data row.")
    _validate_frame_limits(frame, max_rows, max_columns, max_cells, PredictionLimitError)

    return frame


def predict_frame(
    frame: pd.DataFrame,
    pipeline: Pipeline,
    feature_schema: list[dict[str, str]],
) -> dict[str, Any]:
    feature_names = [feature["name"] for feature in feature_schema]
    missing_columns = [column for column in feature_names if column not in frame.columns]
    if missing_columns:
        missing = ", ".join(missing_columns)
        raise PredictionError(f"Missing required feature columns: {missing}.")

    # Preserve the complete original records (all original columns, in order)
    # so prediction output can be reused as an analytical dataset. ML inference
    # uses only `prediction_frame`, but nothing is dropped from `original`.
    input_columns = [str(column) for column in frame.columns]
    original_records = [
        {str(column): _json_scalar(value) for column, value in record.items()}
        for record in frame.astype(object).where(pd.notna(frame), None).to_dict(orient="records")
    ]

    prediction_frame = frame.loc[:, feature_names].copy()
    for feature in feature_schema:
        column = feature["name"]
        if feature["type"] == "number":
            original_values = prediction_frame[column]
            numeric_source = original_values.map(
                lambda value: np.nan if isinstance(value, str) and value.strip() == "" else value,
            )
            numeric_values = pd.to_numeric(numeric_source, errors="coerce")
            invalid_values = numeric_source.notna() & numeric_values.isna()
            if invalid_values.any():
                invalid_rows = (np.flatnonzero(invalid_values.to_numpy()) + 1).tolist()
                raise PredictionError(f"Feature '{column}' must contain numeric values in all non-missing cells; invalid row(s): {invalid_rows}.")
            if not np.isfinite(numeric_values.dropna().to_numpy()).all():
                invalid_rows = (np.flatnonzero((numeric_values.notna() & ~numeric_values.map(np.isfinite).fillna(False)).to_numpy()) + 1).tolist()
                raise PredictionError(f"Feature '{column}' must contain finite numeric values; invalid row(s): {invalid_rows}.")
            prediction_frame[column] = numeric_values
        else:
            prediction_frame[column] = prediction_frame[column].map(
                lambda value: str(value) if pd.notna(value) and not _is_missing_value(value) else np.nan,
            )

    estimator = pipeline.named_steps.get("model")
    if estimator is None:
        raise ModelArtifactError("The saved model pipeline is incomplete.")

    try:
        predictions = pipeline.predict(prediction_frame)
        supports_probabilities = callable(getattr(estimator, "predict_proba", None))
        probabilities = estimator.predict_proba(
            pipeline.named_steps["preprocessor"].transform(prediction_frame),
        ) if supports_probabilities else None
    except (KeyError, TypeError, ValueError) as error:
        raise PredictionError("Prediction failed due to invalid input or incompatible saved preprocessing.") from error

    rows: list[dict[str, Any]] = []
    classes = getattr(estimator, "classes_", [])
    for index, prediction in enumerate(predictions):
        output: dict[str, Any] = {
            "row": index + 1,
            "prediction": _json_scalar(prediction),
            "probabilities": None,
            "original": original_records[index] if index < len(original_records) else {},
        }
        if probabilities is not None:
            output["probabilities"] = [
                {
                    "class": _json_scalar(class_name),
                    "probability": float(probability),
                }
                for class_name, probability in zip(classes, probabilities[index], strict=True)
            ]
        rows.append(output)

    return {
        "row_count": len(rows),
        "predictions": rows,
        "metadata": {
            "feature_schema": feature_schema,
            "supports_probabilities": probabilities is not None,
            "ignored_columns": [str(column) for column in frame.columns if column not in feature_names],
            "input_columns": input_columns,
        },
    }


def _json_scalar(value: Any) -> Any:
    if isinstance(value, np.generic):
        value = value.item()
    if pd.isna(value):
        return None
    if isinstance(value, float) and not math.isfinite(value):
        return None
    if isinstance(value, (str, int, float, bool)):
        return value
    return str(value)
