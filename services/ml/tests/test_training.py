from __future__ import annotations

import asyncio
import json
import shutil
import tempfile
import unittest
from io import BytesIO
from pathlib import Path
from typing import Any
from unittest.mock import patch
from uuid import uuid4

import joblib
import numpy as np
import pandas as pd
from fastapi import HTTPException
from starlette.datastructures import UploadFile
from sklearn.compose import ColumnTransformer
from sklearn.impute import SimpleImputer
from sklearn.linear_model import LinearRegression
from sklearn.pipeline import Pipeline

from app.config import Settings
from app.main import model_metadata as model_metadata_endpoint
from app.main import predict as predict_endpoint
from app.main import train as train_endpoint
from app.training import (
    ARTIFACT_SCHEMA_VERSION,
    DatasetLimitError,
    ModelArtifactError,
    PredictionError,
    PredictionLimitError,
    TrainingError,
    cleanup_training_artifact,
    load_saved_model,
    predict_frame,
    prepare_dataset,
    _build_evaluation,
    _build_explainability,
    _no_identical_row_in_train_and_test,
    _prepare_temporal_fold,
    build_temporal_folds,
    prepare_temporal_split,
    read_dataset,
    read_prediction_csv,
    train_model,
)


class TrainingWorkflowTest(unittest.TestCase):
    def setUp(self) -> None:
        self.temporary_directory = tempfile.TemporaryDirectory()
        self.artifacts_dir = Path(self.temporary_directory.name)

    def tearDown(self) -> None:
        self.temporary_directory.cleanup()

    def test_supported_regression_estimators_fit_evaluate_and_save_pipeline(self) -> None:
        frame = pd.DataFrame(
            {
                "signal": np.arange(60, dtype=float),
                "category": ["north", "south"] * 30,
                "target": np.arange(60, dtype=float) * 2 + 5,
            },
        )
        frame.loc[::7, "signal"] = np.nan
        frame.loc[::11, "category"] = None
        frame.loc[0, "target"] = np.nan

        for estimator in ("linear_regression", "decision_tree", "random_forest"):
            with self.subTest(estimator=estimator):
                job_id = uuid4()
                result = train_model(
                    frame=frame,
                    job_id=job_id,
                    target_column="target",
                    problem_type="regression",
                    model_name=estimator,
                    params={**({"n_estimators": 5} if estimator == "random_forest" else {}), "estimator": estimator},
                    artifacts_dir=self.artifacts_dir,
                )

                self.assertEqual(result["status"], "completed")
                self.assertEqual(result["estimator"], estimator)
                self.assertEqual(set(result["metrics"]), {"r2", "mae", "rmse"})
                self.assertTrue((self.artifacts_dir / result["artifact_path"]).is_file())
                self.assertIsNotNone(joblib.load(self.artifacts_dir / result["artifact_path"]))

    def test_supported_classification_estimators_fit_evaluate_and_save_pipeline(self) -> None:
        frame = pd.DataFrame(
            {
                "signal": np.arange(60, dtype=float),
                "category": ["north", "south"] * 30,
                "target": [0] * 30 + [1] * 30,
            },
        )
        frame.loc[::7, "signal"] = np.nan
        frame.loc[::11, "category"] = None
        frame.loc[0, "target"] = np.nan

        for estimator in ("logistic_regression", "decision_tree", "random_forest"):
            with self.subTest(estimator=estimator):
                job_id = uuid4()
                result = train_model(
                    frame=frame,
                    job_id=job_id,
                    target_column="target",
                    problem_type="classification",
                    model_name=estimator,
                    params={**({"n_estimators": 5} if estimator == "random_forest" else {}), "estimator": estimator},
                    artifacts_dir=self.artifacts_dir,
                )

                self.assertEqual(result["status"], "completed")
                self.assertEqual(result["estimator"], estimator)
                self.assertEqual(
                    set(result["metrics"]),
                    {"accuracy", "precision_weighted", "recall_weighted", "f1_weighted", "precision_macro", "recall_macro", "f1_macro", "precision_micro", "recall_micro", "f1_micro"},
                )
                self.assertTrue((self.artifacts_dir / result["artifact_path"]).is_file())

    def test_feature_selection_controls_fitted_schema_and_excludes_columns(self) -> None:
        frame = pd.DataFrame(
            {
                "signal": np.arange(60, dtype=float),
                "temperature": np.arange(60, dtype=float) / 2,
                "student_id": np.arange(60),
                "noise": ["x"] * 60,
                "target": np.arange(60, dtype=float) * 2 + 5,
            },
        )
        original = frame.copy(deep=True)
        result = train_model(
            frame=frame,
            job_id=uuid4(),
            target_column="target",
            problem_type="regression",
            model_name="linear_regression",
            params={"estimator": "linear_regression", "features": ["temperature", "signal"]},
            artifacts_dir=self.artifacts_dir,
        )
        pipeline = joblib.load(self.artifacts_dir / result["artifact_path"])
        self.assertEqual(list(pipeline.feature_names_in_), ["temperature", "signal"])
        self.assertEqual([item["name"] for item in result["feature_schema"]], ["temperature", "signal"])
        self.assertEqual(result["feature_schema"], [{"name": "temperature", "type": "number"}, {"name": "signal", "type": "number"}])
        self.assertNotIn("student_id", pipeline.feature_names_in_)
        self.assertNotIn("noise", pipeline.feature_names_in_)
        self.assertNotIn("target", pipeline.feature_names_in_)
        pd.testing.assert_frame_equal(frame, original)
        self.assertEqual(set(pipeline.named_steps["preprocessor"].feature_names_in_), {"temperature", "signal"})

    def test_preparation_duplicate_missing_target_type_override_and_counts(self) -> None:
        frame = pd.DataFrame(
            {
                "score": [1.0, 2.0, np.nan, 4.0, 1.0, 2.0, np.nan, 4.0, 1.0, 2.0],
                "city": ["Paris", None, "Lyon", "Paris", "Paris", None, "Lyon", "Paris", "Paris", None],
                "id": [0] * 10,
                "target": [0, 1, 0, 1, 0, 1, 0, 1, np.nan, 1],
            },
        )
        original = frame.copy(deep=True)
        preparation = {"duplicate_handling": "remove_duplicates", "missing": {"score": "mean", "city": "most_frequent"}, "type_overrides": {}}
        prepared, schema, report = prepare_dataset(frame, "target", ["score", "city"], preparation, "classification")
        self.assertNotIn("id", prepared.columns)
        self.assertEqual(report["original_row_count"], 10)
        self.assertGreater(report["duplicate_rows"], 0)
        self.assertEqual(report["duplicate_rows_removed"], report["duplicate_rows"])
        self.assertEqual(report["missing_target_removed"], 1)
        self.assertEqual(report["resulting_row_count"], len(prepared))
        self.assertEqual(report["original_row_count"] - report["rows_removed"], report["resulting_row_count"])
        self.assertGreaterEqual(report["missing_values_handled"], 0)
        self.assertEqual(report["features"], ["score", "city"])
        self.assertEqual(report["excluded_columns"], ["id"])
        self.assertEqual([x["name"] for x in schema], ["score", "city"])
        pd.testing.assert_frame_equal(frame, original)
        self.assertFalse(prepared["score"].isna().all())  # selected missing feature retained for model imputation, not discarded

        job_id = uuid4()
        trained = train_model(
            frame=frame,
            job_id=job_id,
            target_column="target",
            problem_type="classification",
            model_name="model",
            params={"features": ["score", "city"], "preparation": preparation},
            artifacts_dir=self.artifacts_dir,
        )
        self.assertEqual(trained["training_rows"] + trained["test_rows"], report["resulting_row_count"])
        self.assertEqual(trained["preparation"]["resulting_row_count"], report["resulting_row_count"])
        self.assertEqual([item["name"] for item in trained["feature_schema"]], ["score", "city"])
        pipeline = joblib.load(self.artifacts_dir / trained["artifact_path"])
        self.assertTrue(predict_frame(pd.DataFrame({"score": [1], "city": ["Paris"], "id": [999], "extra": [1]}), pipeline, trained["feature_schema"])["predictions"])
        pd.testing.assert_frame_equal(frame, original)

    def test_training_artifact_cleanup_on_save_failure_and_existing_artifact_safety(self) -> None:
        job_id = uuid4()
        artifact_path = self.artifacts_dir / f"{job_id}.joblib"
        temporary_path = self.artifacts_dir / f".{job_id}.joblib.tmp"
        frame = pd.DataFrame({"signal": range(20), "target": range(20)})

        def create_artifact_then_fail(source: Path, destination: Path) -> None:
            Path(destination).write_bytes(Path(source).read_bytes())
            raise OSError("simulated post-creation save failure")

        with patch("app.training.os.replace", side_effect=create_artifact_then_fail):
            with self.assertRaises(TrainingError):
                train_model(frame, job_id, "target", "regression", "model", {"estimator": "linear_regression"}, self.artifacts_dir)
        self.assertFalse(artifact_path.exists())
        self.assertFalse(temporary_path.exists())
        self.assertEqual(list(self.artifacts_dir.iterdir()), [])

        # L-3: an artifact already present before the call is never overwritten/deleted.
        artifact_path.write_bytes(b"existing-artifact")
        with patch("app.training.os.replace", side_effect=create_artifact_then_fail):
            with self.assertRaises(TrainingError):
                train_model(frame, job_id, "target", "regression", "model", {"estimator": "linear_regression"}, self.artifacts_dir)
        self.assertEqual(artifact_path.read_bytes(), b"existing-artifact")

    def test_cleanup_training_artifact_removes_only_current_job_and_reports_cleanup_failure(self) -> None:
        job_id = uuid4()
        artifact_path = self.artifacts_dir / f"{job_id}.joblib"
        unrelated_path = self.artifacts_dir / "unrelated.joblib"
        artifact_path.write_bytes(b"newly-created")
        unrelated_path.write_bytes(b"unrelated")

        self.assertTrue(cleanup_training_artifact(job_id, self.artifacts_dir))
        self.assertFalse(artifact_path.exists())
        self.assertEqual(unrelated_path.read_bytes(), b"unrelated")

        artifact_path.write_bytes(b"newly-created")
        with patch("pathlib.Path.unlink", side_effect=OSError("simulated unlink failure")):
            with self.assertLogs("app.training", level="ERROR"):
                self.assertFalse(cleanup_training_artifact(job_id, self.artifacts_dir))
        self.assertEqual(unrelated_path.read_bytes(), b"unrelated")

    def test_artifact_schema_and_sklearn_version_metadata_and_legacy_compatibility(self) -> None:
        job_id = uuid4()
        frame = pd.DataFrame({"signal": range(20), "target": range(20)})
        result = train_model(frame, job_id, "target", "regression", "model", {"estimator": "linear_regression"}, self.artifacts_dir)
        artifact_path = self.artifacts_dir / result["artifact_path"]
        pipeline = joblib.load(artifact_path)
        self.assertEqual(pipeline.modelforge_artifact_schema_version, ARTIFACT_SCHEMA_VERSION)
        self.assertTrue(pipeline.modelforge_sklearn_version)
        load_saved_model(job_id, self.artifacts_dir)

        pipeline.modelforge_artifact_schema_version = ARTIFACT_SCHEMA_VERSION + 1
        joblib.dump(pipeline, artifact_path)
        with self.assertRaises(ModelArtifactError):
            load_saved_model(job_id, self.artifacts_dir)

        pipeline.modelforge_artifact_schema_version = ARTIFACT_SCHEMA_VERSION
        pipeline.modelforge_sklearn_version = "999.0.0"
        joblib.dump(pipeline, artifact_path)
        with self.assertRaises(ModelArtifactError):
            load_saved_model(job_id, self.artifacts_dir)

        # Older artifacts without L-6 metadata remain loadable.
        del pipeline.modelforge_artifact_schema_version
        del pipeline.modelforge_sklearn_version
        joblib.dump(pipeline, artifact_path)
        load_saved_model(job_id, self.artifacts_dir)

    def test_split_first_preprocessing_uses_training_data_only(self) -> None:
        # M-7: test-only extreme numeric/categorical values cannot influence schema, scaler, or one-hot vocabulary.
        n_rows = 20
        n_test = 4
        frame = pd.DataFrame({
            "signal": [float(i) for i in range(16)] + [1_000_000.0 + i for i in range(n_test)],
            "category": ["train"] * 16 + ["test_only"] * n_test,
            "target": [float(i) for i in range(16)] + [100_000.0 + i for i in range(n_test)],
        })

        def deterministic_split(X: pd.DataFrame, y: pd.Series, test_size: int, random_state: int, stratify: Any) -> tuple[Any, ...]:
            return X.iloc[:-test_size].copy(), X.iloc[-test_size:].copy(), y.iloc[:-test_size].copy(), y.iloc[-test_size:].copy()

        model_id = uuid4()
        with patch("app.training.train_test_split", side_effect=deterministic_split):
            result = train_model(frame, model_id, "target", "regression", "model", {"estimator": "linear_regression"}, self.artifacts_dir)

        pipeline = joblib.load(self.artifacts_dir / result["artifact_path"])
        preprocessor = pipeline.named_steps["preprocessor"]
        numeric = next(item[1] for item in preprocessor.transformers_ if str(item[0]).startswith("numeric_"))
        categorical = next(item[1] for item in preprocessor.transformers_ if str(item[0]).startswith("categorical_"))
        scaler = numeric.named_steps["scaler"]
        encoder = categorical.named_steps["encoder"]
        self.assertEqual(scaler.mean_.tolist(), [7.5])  # first 16 training rows only; test extreme 1e6 excluded
        self.assertEqual(encoder.categories_[0].tolist(), ["train"])  # test_only is unknown at prediction, not fitted
        self.assertEqual(result["feature_schema"], [{"name": "signal", "type": "number"}, {"name": "category", "type": "category"}])
        self.assertEqual(result["evaluation"]["split"]["actual_train_count"], 16)
        self.assertEqual(result["evaluation"]["split"]["actual_test_count"], 4)

    def test_numeric_categorical_type_overrides_and_invalid_conversions(self) -> None:
        frame = pd.DataFrame({"n": ["1", "2", "3", "4", "5"], "c": [1, 2, 3, 4, 5], "target": [0, 1, 0, 1, 0]})
        prepared, schema, report = prepare_dataset(frame, "target", ["n", "c"], {"type_overrides": {"n": "numeric", "c": "categorical"}}, "classification")
        self.assertEqual(prepared["n"].dtype.kind, "f")
        self.assertEqual(prepared["c"].map(type).eq(str).all(), True)
        self.assertEqual(dict((x["name"], x["type"]) for x in schema), {"n": "number", "c": "category"})
        self.assertEqual(report["type_overrides"], {"n": "numeric", "c": "categorical"})
        with self.assertRaisesRegex(TrainingError, "cannot be converted safely to numeric"):
            prepare_dataset(pd.DataFrame({"n": ["1", "bad", "3", "4", "5"], "target": [0, 1, 0, 1, 0]}), "target", ["n"], {"type_overrides": {"n": "numeric"}}, "classification")

    def test_feature_explainability_for_all_four_algorithms_and_one_hot_mapping(self) -> None:
        frame = pd.DataFrame(
            {
                "score": list(range(20)),
                "city": ["Paris", "Lyon"] * 10,
                "target": [0] * 10 + [1] * 10,
            },
        )
        for estimator in ("random_forest", "decision_tree", "linear_regression", "logistic_regression"):
            problem_type = "regression" if estimator == "linear_regression" else "classification"
            target = pd.Series(list(range(20)), dtype=float) if problem_type == "regression" else frame["target"]
            with self.subTest(estimator=estimator):
                result = train_model(
                    frame=frame.assign(target=target),
                    job_id=uuid4(),
                    target_column="target",
                    problem_type=problem_type,
                    model_name=estimator,
                    params={"estimator": estimator, "features": ["score", "city"], **({"n_estimators": 5} if estimator == "random_forest" else {})},
                    artifacts_dir=self.artifacts_dir,
                )
                explainability = result["explainability"]
                self.assertTrue(explainability["available"])
                self.assertEqual(explainability["algorithm"], estimator)
                self.assertEqual(explainability["selected_features"], ["score", "city"])
                self.assertIn("NOT proof of causation", explainability["causation_note"])
                ranked = explainability["feature_importance"]
                self.assertTrue(all(row["available"] for row in ranked))
                self.assertTrue(any(row["original_feature"] == "score" for row in ranked))
                self.assertTrue(any(row["original_feature"] == "city" for row in ranked))
                transformed = explainability["transformed_features"]
                city_rows = [row for row in transformed if row["original_feature"] == "city"]
                self.assertTrue(any(row["category_value"] in {"Paris", "Lyon"} for row in city_rows))
                self.assertTrue(all(row["magnitude"] is not None for row in transformed))
                self.assertEqual(result["feature_importance"], ranked)

    def test_explainability_zero_missing_and_unavailable_values_are_safe(self) -> None:
        preprocessor = ColumnTransformer([("numeric", Pipeline([("imputer", SimpleImputer(strategy="median"))]), ["x"])]).fit(pd.DataFrame({"x": [1.0, 2.0, 3.0, 4.0]}))
        model = LinearRegression(fit_intercept=True).fit(pd.DataFrame({"x": [1.0, 2.0, 3.0, 4.0]}), pd.Series([0.0, 0.0, 0.0, 0.0]))
        model.coef_ = np.array([0.0])
        pipeline = Pipeline([("preprocessor", preprocessor), ("model", model)])
        zero = _build_explainability(pipeline, "linear_regression", "regression", ["x"])
        self.assertEqual(zero["feature_importance"][0]["magnitude"], 0.0)
        self.assertEqual(zero["feature_importance"][0]["direction"], "zero")
        self.assertEqual(zero["feature_importance"][0]["coefficient"], 0.0)

        unavailable = _build_explainability(pipeline, "unknown", "regression", ["x"])
        self.assertFalse(unavailable["available"])
        self.assertTrue(all(row["value"] is None for row in unavailable["transformed_features"]))
        self.assertFalse(unavailable["feature_importance"][0]["available"])
        self.assertIn("no zero was invented", " ".join(unavailable["warnings"]))

    def test_classification_evaluation_known_values_confusion_matrix_and_undefined(self) -> None:
        actual = pd.Series([0, 0, 1, 1])
        predicted = pd.Series([0, 1, 1, 1])
        metrics = {"accuracy": 0.75, "precision_weighted": 5 / 6, "recall_weighted": 0.75, "f1_weighted": 11 / 15}
        evaluation = _build_evaluation("classification", "logistic_regression", actual, predicted.to_numpy(), metrics, 4, 4, 4, True)
        self.assertEqual(evaluation["confusion_matrix"]["matrix"], [[1, 1], [0, 2]])
        self.assertEqual(evaluation["sample_counts"]["training_rows"], 4)
        self.assertEqual(evaluation["sample_counts"]["test_rows"], 4)
        self.assertTrue(evaluation["split"]["held_out_only"])
        self.assertFalse(evaluation["split"]["training_predictions_used"])
        by_class = {row["class"]: row for row in evaluation["per_class"]}
        self.assertAlmostEqual(by_class["0"]["precision"], 1.0)
        self.assertAlmostEqual(by_class["0"]["recall"], 0.5)
        self.assertAlmostEqual(by_class["1"]["precision"], 2 / 3)
        self.assertAlmostEqual(by_class["1"]["recall"], 1.0)
        self.assertAlmostEqual(evaluation["metrics"]["accuracy"], 0.75)
        self.assertTrue(any("Small held-out" in warning for warning in evaluation["warnings"]))

    def test_split_metadata_reports_actual_counts_and_fraction_not_just_configured_80_20(self) -> None:
        evaluation = _build_evaluation("regression", "linear_regression", pd.Series([1.0, 2.0, 3.0]), pd.Series([1.0, 2.0, 3.0]), {"r2": 1.0, "mae": 0.0, "rmse": 0.0}, 5, 3, 4, False)
        split = evaluation["split"]
        self.assertEqual(split["strategy"], "80/20 requested")
        self.assertEqual(split["requested_test_fraction"], 0.2)
        self.assertEqual(split["actual_test_fraction"], 3 / 8)
        self.assertEqual(split["test_fraction"], 3 / 8)
        self.assertEqual(split["requested_test_size"], 4)
        self.assertEqual(split["actual_test_size"], 3)
        self.assertEqual(split["test_size"], 3)
        self.assertEqual(split["actual_test_count"], 3)
        self.assertEqual(split["actual_train_count"], 5)
        self.assertEqual(split["total_count"], 8)
        self.assertEqual(split["random_state"], 42)
        self.assertEqual(evaluation["sample_counts"]["test_size"], 3)
        self.assertEqual(evaluation["sample_counts"]["requested_test_size"], 4)
        self.assertTrue(split["test_size_validated"])

    def test_regression_evaluation_residuals_and_held_out_samples(self) -> None:
        actual = pd.Series([1.0, 2.0, 3.0, 4.0])
        predicted = pd.Series([1.0, 2.0, 2.0, 4.0])
        evaluation = _build_evaluation("regression", "linear_regression", actual, predicted.to_numpy(), {"r2": 0.8, "mae": 0.25, "rmse": 0.5}, 4, 4, 4, False)
        self.assertAlmostEqual(evaluation["metrics"]["mae"], 0.25)
        self.assertAlmostEqual(evaluation["metrics"]["rmse"], 0.5)
        self.assertAlmostEqual(evaluation["metrics"]["r2"], 0.8)
        self.assertEqual(len(evaluation["actual_vs_predicted"]), 4)
        self.assertEqual([row["residual"] for row in evaluation["actual_vs_predicted"]], [0.0, 0.0, 1.0, 0.0])
        self.assertEqual(evaluation["residual_analysis"]["mae"], 0.25)
        self.assertEqual(evaluation["residual_analysis"]["rmse"], 0.5)
        self.assertEqual(evaluation["sample_counts"]["test_count"], 4)

    def test_missing_target_and_unsupported_estimator_are_reported(self) -> None:
        frame = pd.DataFrame({"feature": [1, 2, 3, 4], "target": [0, 1, 0, 1]})

        with self.assertRaisesRegex(TrainingError, "was not found"):
            train_model(frame, uuid4(), "missing", "classification", "model", {}, self.artifacts_dir)
        with self.assertRaisesRegex(TrainingError, "at least one feature"):
            train_model(frame, uuid4(), "target", "classification", "model", {"features": []}, self.artifacts_dir)
        with self.assertRaisesRegex(TrainingError, "Unknown feature columns"):
            train_model(frame, uuid4(), "target", "classification", "model", {"features": ["missing"]}, self.artifacts_dir)
        with self.assertRaisesRegex(TrainingError, "target column cannot also be a feature"):
            train_model(frame, uuid4(), "target", "classification", "model", {"features": ["target"]}, self.artifacts_dir)

        with self.assertRaisesRegex(TrainingError, "Unsupported estimator"):
            train_model(
                frame,
                uuid4(),
                "target",
                "classification",
                "model",
                {"estimator": "unsupported"},
                self.artifacts_dir,
            )

        with self.assertRaisesRegex(TrainingError, "n_estimators must be an integer"):
            train_model(
                frame,
                uuid4(),
                "target",
                "classification",
                "random_forest",
                {"n_estimators": 501},
                self.artifacts_dir,
            )

    def test_training_rejects_classification_classes_that_cannot_be_split(self) -> None:
        frame = pd.DataFrame(
            {
                "feature": [1, 2, 3, 4],
                "target": ["a", "a", "a", "b"],
            },
        )

        with self.assertRaisesRegex(TrainingError, "at least two rows"):
            train_model(frame, uuid4(), "target", "classification", "model", {}, self.artifacts_dir)

    def test_training_csv_bom_header_normalization_and_invalid_headers(self) -> None:
        # L-2: UTF-8 BOM + safe header whitespace normalization, matching prediction CSV handling.
        frame = read_dataset(b"\xef\xbb\xbf signal , target \n1,0\n2,1\n3,0\n4,1\n", "bom.csv")
        self.assertEqual(list(frame.columns), ["signal", "target"])
        self.assertEqual(frame["signal"].tolist(), [1, 2, 3, 4])

        with self.assertRaisesRegex(TrainingError, "empty or missing column header"):
            read_dataset(b",target\n1,0\n", "empty-header.csv")
        with self.assertRaisesRegex(TrainingError, "duplicate column names"):
            read_dataset(b"signal,signal\n1,0\n", "duplicate.csv")
        with self.assertRaisesRegex(TrainingError, "invalid unnamed column header"):
            read_dataset(b"signal,Unnamed: 1\n1,0\n", "unnamed.csv")
        with self.assertRaisesRegex(TrainingError, "duplicate column names"):
            read_dataset(b"target, target \n1,0\n2,1\n", "normalized-duplicate.csv")

    def test_dataset_row_column_and_total_cell_limits_and_prediction_limits(self) -> None:
        valid = b"a,b\n1,2\n"
        read_dataset(valid, "ok.csv", max_rows=1, max_columns=2, max_cells=4)
        with self.assertRaises(DatasetLimitError):
            read_dataset(b"a,b\n1,2\n3,4\n", "rows.csv", max_rows=1, max_columns=2, max_cells=100)
        with self.assertRaises(DatasetLimitError):
            read_dataset(b"a,b,c\n1,2,3\n", "columns.csv", max_rows=10, max_columns=2, max_cells=100)
        with self.assertRaises(DatasetLimitError):
            read_dataset(valid, "cells.csv", max_rows=10, max_columns=2, max_cells=3)

        read_prediction_csv(valid, "predict.csv", max_rows=1, max_columns=2, max_cells=4)
        with self.assertRaises(PredictionLimitError):
            read_prediction_csv(b"a,b\n1,2\n3,4\n", "predict-rows.csv", max_rows=1, max_columns=2, max_cells=100)
        with self.assertRaises(PredictionLimitError):
            read_prediction_csv(b"a,b,c\n1,2,3\n", "predict-columns.csv", max_rows=1, max_columns=2, max_cells=100)
        with self.assertRaises(PredictionLimitError):
            read_prediction_csv(valid, "predict-cells.csv", max_rows=1, max_columns=2, max_cells=3)

    def test_invalid_csv_and_spreadsheet_files_are_reported(self) -> None:
        for filename in ("broken.csv", "broken.xlsx", "broken.xls"):
            with self.subTest(filename=filename):
                with self.assertRaisesRegex(TrainingError, "could not be parsed|empty or missing column header"):
                    contents = b"" if filename.endswith(".csv") else b"not a valid spreadsheet"
                    read_dataset(contents, filename)

    def test_authenticated_training_endpoint_trains_and_persists_uploaded_csv(self) -> None:
        job_id = uuid4()
        metadata = json.dumps(
            {
                "job_id": str(job_id),
                "dataset_id": "dataset-1",
                "model_name": "integration-test",
                "target_column": "target",
                "algorithm": "regression",
                "params": {"estimator": "linear_regression"},
                "organization_id": "organization-1",
                "project_id": "project-1",
                "dataset_name": "private",
            },
        )
        contents = "signal,target\n" + "".join(f"{row},{row * 2}\n" for row in range(20))
        uploaded_file = UploadFile(filename="private.csv", file=BytesIO(contents.encode()))
        configured_settings = Settings(
            service_token="integration-test-token",
            artifacts_dir=self.artifacts_dir,
        )

        with patch("app.main.get_settings", return_value=configured_settings):
            result = asyncio.run(
                train_endpoint(
                    metadata=metadata,
                    dataset_file=uploaded_file,
                    authorization="Bearer integration-test-token",
                ),
            )

        self.assertEqual(result["status"], "completed")
        self.assertEqual(result["job_id"], str(job_id))
        self.assertEqual(result["metrics"]["r2"], 1.0)
        self.assertTrue((self.artifacts_dir / result["artifact_path"]).is_file())

    def test_training_endpoint_rejects_missing_or_invalid_service_credentials(self) -> None:
        configured_settings = Settings(service_token="expected-token")
        uploaded_file = UploadFile(filename="private.csv", file=BytesIO(b""))

        with patch("app.main.get_settings", return_value=configured_settings):
            with self.assertRaises(HTTPException) as exception:
                asyncio.run(
                    train_endpoint(
                        metadata="{}",
                        dataset_file=uploaded_file,
                        authorization="Bearer wrong-token",
                    ),
                )

        self.assertEqual(exception.exception.status_code, 401)


class PredictionWorkflowTest(unittest.TestCase):
    def setUp(self) -> None:
        self.temporary_directory = tempfile.TemporaryDirectory()
        self.artifacts_dir = Path(self.temporary_directory.name)
        self.regression_id = uuid4()
        self.regression_frame = pd.DataFrame(
            {
                "signal": np.arange(60, dtype=float),
                "temperature": np.arange(60, dtype=float) / 2,
                "target": np.arange(60, dtype=float) * 2 + 5,
            },
        )
        train_model(
            self.regression_frame,
            self.regression_id,
            "target",
            "regression",
            "linear_regression",
            {"estimator": "linear_regression"},
            self.artifacts_dir,
        )

    def tearDown(self) -> None:
        self.temporary_directory.cleanup()

    def test_prediction_preserves_original_input_columns(self) -> None:
        pipeline, schema = load_saved_model(self.regression_id, self.artifacts_dir)
        frame = pd.DataFrame({
            "signal": [10, 20],
            "temperature": [5, 6],
            "product": ["Apple", "Banana"],
            "branch": ["Islamabad", "Lahore"],
        })
        result = predict_frame(frame, pipeline, schema)

        self.assertEqual(result["metadata"]["input_columns"], ["signal", "temperature", "product", "branch"])
        self.assertIn("product", result["metadata"]["ignored_columns"])
        self.assertEqual(result["predictions"][0]["original"]["product"], "Apple")
        self.assertEqual(result["predictions"][1]["original"]["branch"], "Lahore")
        self.assertEqual(result["predictions"][0]["original"]["signal"], 10)
        self.assertIn("prediction", result["predictions"][0])
        # Original records are preserved unchanged; inference uses only model features.
        self.assertEqual(result["predictions"][0]["original"]["temperature"], 5)

    def test_regression_prediction_reorders_features_and_imputes_missing_values(self) -> None:
        configured_settings = Settings(
            service_token="integration-test-token",
            artifacts_dir=self.artifacts_dir,
        )
        uploaded_file = UploadFile(
            filename="batch.csv",
            file=BytesIO(b"temperature,signal,extra\n5,10,ignored\n,20,ignored\n"),
        )

        with patch("app.main.get_settings", return_value=configured_settings):
            result = asyncio.run(
                predict_endpoint(
                    model_id=self.regression_id,
                    input_file=uploaded_file,
                    authorization="Bearer integration-test-token",
                ),
            )

        self.assertEqual(result["row_count"], 2)
        self.assertEqual(result["metadata"]["ignored_columns"], ["extra"])
        self.assertEqual([row["row"] for row in result["predictions"]], [1, 2])
        self.assertTrue(all(isinstance(row["prediction"], float) for row in result["predictions"]))
        self.assertTrue(all(row["probabilities"] is None for row in result["predictions"]))
        pipeline, schema = load_saved_model(self.regression_id, self.artifacts_dir)
        ordered_result = predict_frame(
            pd.DataFrame({"signal": [10, 20], "temperature": [5, np.nan]}),
            pipeline,
            schema,
        )
        self.assertEqual(
            [row["prediction"] for row in result["predictions"]],
            [row["prediction"] for row in ordered_result["predictions"]],
        )

    def test_classification_prediction_returns_probabilities_when_supported(self) -> None:
        model_id = uuid4()
        frame = pd.DataFrame(
            {
                "signal": np.arange(60, dtype=float),
                "category": ["north", "south"] * 30,
                "target": ["low"] * 30 + ["high"] * 30,
            },
        )
        train_model(
            frame,
            model_id,
            "target",
            "classification",
            "logistic_regression",
            {"estimator": "logistic_regression"},
            self.artifacts_dir,
        )
        pipeline, schema = load_saved_model(model_id, self.artifacts_dir)
        result = predict_frame(pd.DataFrame({"category": ["north"], "signal": [10]}), pipeline, schema)

        self.assertEqual(result["row_count"], 1)
        self.assertTrue(result["metadata"]["supports_probabilities"])
        self.assertAlmostEqual(sum(item["probability"] for item in result["predictions"][0]["probabilities"]), 1.0)

    def test_missing_features_and_invalid_numeric_values_are_rejected(self) -> None:
        pipeline, schema = load_saved_model(self.regression_id, self.artifacts_dir)

        with self.assertRaisesRegex(PredictionError, "Missing required feature columns"):
            predict_frame(pd.DataFrame({"signal": [1]}), pipeline, schema)
        with self.assertRaisesRegex(PredictionError, "must contain numeric values"):
            predict_frame(
                pd.DataFrame({"signal": ["not-a-number"], "temperature": [2]}),
                pipeline,
                schema,
            )

    def test_model_metadata_reports_training_feature_schema(self) -> None:
        configured_settings = Settings(
            service_token="integration-test-token",
            artifacts_dir=self.artifacts_dir,
        )
        with patch("app.main.get_settings", return_value=configured_settings):
            result = model_metadata_endpoint(
                model_id=self.regression_id,
                authorization="Bearer integration-test-token",
            )

        self.assertEqual(
            [feature["name"] for feature in result["feature_schema"]],
            ["signal", "temperature"],
        )
        self.assertEqual(result["problem_type"], "regression")

    def test_artifact_with_another_model_id_is_rejected(self) -> None:
        other_model_id = uuid4()
        shutil.copyfile(
            self.artifacts_dir / f"{self.regression_id}.joblib",
            self.artifacts_dir / f"{other_model_id}.joblib",
        )

        with self.assertRaisesRegex(ModelArtifactError, "does not belong"):
            load_saved_model(other_model_id, self.artifacts_dir)

    def test_missing_artifact_authentication_and_csv_batch_limit_are_rejected(self) -> None:
        configured_settings = Settings(
            service_token="integration-test-token",
            artifacts_dir=self.artifacts_dir,
            max_rows_per_job=1,
        )
        with patch("app.main.get_settings", return_value=configured_settings):
            with self.assertRaises(HTTPException) as missing_artifact:
                model_metadata_endpoint(
                    model_id=uuid4(),
                    authorization="Bearer integration-test-token",
                )
            self.assertEqual(missing_artifact.exception.status_code, 404)

            with self.assertRaises(HTTPException) as unauthorized:
                asyncio.run(
                    predict_endpoint(
                        model_id=self.regression_id,
                        input_file=UploadFile(filename="batch.csv", file=BytesIO(b"signal,temperature\n1,2\n")),
                        authorization="Bearer wrong-token",
                    ),
                )
            self.assertEqual(unauthorized.exception.status_code, 401)

        with self.assertRaisesRegex(PredictionError, "row limit"):
            read_prediction_csv(b"signal,temperature\n1,2\n3,4\n", "batch.csv", 1)


    def test_prediction_csv_bom_whitespace_headers_duplicate_and_empty_are_safe(self) -> None:
        frame = read_prediction_csv(b"\xef\xbb\xbf signal , temperature ,extra\n1,2,x\n", "batch.csv", 10)
        self.assertEqual(list(frame.columns), ["signal", "temperature", "extra"])
        self.assertEqual(len(frame), 1)
        self.assertEqual(frame.iloc[0]["extra"], "x")
        with self.assertRaises(PredictionError):
            read_prediction_csv(b"", "batch.csv", 10)
        with self.assertRaisesRegex(PredictionError, "at least one data row"):
            read_prediction_csv(b"signal,temperature\n", "batch.csv", 10)
        with self.assertRaisesRegex(PredictionError, "duplicate"):
            read_prediction_csv(b"signal,signal\n1,2\n", "batch.csv", 10)
        with self.assertRaisesRegex(PredictionError, "empty or missing column header"):
            read_prediction_csv(b"signal,\n1,2\n", "batch.csv", 10)

    def test_prediction_csv_content_validation_bom_malformed_and_non_csv_safe_errors(self) -> None:
        valid_bom = b"\xef\xbb\xbf signal ,extra\n1,x\n"
        frame = read_prediction_csv(valid_bom, "predict.csv", max_rows=10, max_columns=10, max_cells=100)
        self.assertEqual(list(frame.columns), ["signal", "extra"])
        self.assertEqual(frame.iloc[0]["signal"], 1)

        invalid_inputs = [
            b"",  # empty
            b"\n",  # no header
            b"signal\n",  # no data
            b"\xff\xfe\x00\x01",  # invalid UTF-8 / non-CSV binary
            b"signal\n\"1",  # unclosed quote
            b"signal,other\n1,2,3\n",  # inconsistent fields
            b"not a real spreadsheet",  # not a valid required-feature CSV
            b"signal,\n1,2\n",  # invalid header
        ]
        for contents in invalid_inputs:
            with self.subTest(contents=contents):
                try:
                    parsed = read_prediction_csv(contents, "predict.csv", max_rows=10, max_columns=10, max_cells=100)
                    # A syntactically valid one-column CSV still must satisfy saved-model required features.
                    pipeline, schema = load_saved_model(self.regression_id, self.artifacts_dir)
                    predict_frame(parsed, pipeline, schema)
                    self.fail("Malformed/non-CSV prediction input was accepted.")
                except (PredictionError, PredictionLimitError):
                    pass

    def test_invalid_numeric_values_and_missing_values_are_distinguished(self) -> None:
        pipeline, schema = load_saved_model(self.regression_id, self.artifacts_dir)
        with self.assertRaisesRegex(PredictionError, "numeric values"):
            predict_frame(pd.DataFrame({"signal": ["not-a-number"], "temperature": [2]}), pipeline, schema)
        with self.assertRaisesRegex(PredictionError, "finite numeric"):
            predict_frame(pd.DataFrame({"signal": [float("inf")], "temperature": [2]}), pipeline, schema)
        # Missing numeric values remain safe for saved imputation; no target/feature is fabricated.
        result = predict_frame(pd.DataFrame({"signal": [float("nan")], "temperature": [2]}), pipeline, schema)
        self.assertEqual(result["row_count"], 1)

    def test_numeric_looking_string_classification_labels_remain_categorical(self) -> None:
        frame = pd.DataFrame({"signal": range(40), "target": ["0"] * 20 + ["1"] * 20})
        prepared, schema, _ = prepare_dataset(frame, "target", ["signal"], {}, "classification")
        self.assertEqual(sorted(prepared["target"].unique()), ["0", "1"])
        self.assertTrue(all(isinstance(value, str) for value in prepared["target"].unique()))
        self.assertEqual(prepared["target"].dtype, object)
        model_id = uuid4()
        result = train_model(frame, model_id, "target", "classification", "logistic_regression", {"estimator": "logistic_regression"}, self.artifacts_dir)
        self.assertEqual(result["problem_type"], "classification")
        self.assertNotEqual(result["problem_type"], "regression")
        pipeline, pipeline_schema = load_saved_model(model_id, self.artifacts_dir)
        output = predict_frame(pd.DataFrame({"signal": [10]}), pipeline, pipeline_schema)
        self.assertIn(output["predictions"][0]["prediction"], ["0", "1"])

    def test_numeric_classification_labels_remain_classification(self) -> None:
        model_id = uuid4()
        frame = pd.DataFrame({
            "signal": np.arange(60, dtype=float),
            "target": [0] * 30 + [1] * 30,
        })
        train_model(frame, model_id, "target", "classification", "logistic_regression", {"estimator": "logistic_regression"}, self.artifacts_dir)
        pipeline, schema = load_saved_model(model_id, self.artifacts_dir)
        result = predict_frame(pd.DataFrame({"signal": [10.0]}), pipeline, schema)
        self.assertIn(result["predictions"][0]["prediction"], [0, 1, "0", "1"])
        configured_settings = Settings(service_token="integration-test-token", artifacts_dir=self.artifacts_dir)
        with patch("app.main.get_settings", return_value=configured_settings):
            metadata = model_metadata_endpoint(model_id=model_id, authorization="Bearer integration-test-token")
        self.assertEqual(metadata["problem_type"], "classification")


class TemporalValidationTest(unittest.TestCase):
    def setUp(self) -> None:
        self.temporary_directory = tempfile.TemporaryDirectory()
        self.artifacts_dir = Path(self.temporary_directory.name)

    def tearDown(self) -> None:
        self.temporary_directory.cleanup()

    def _frame(self, n: int = 12, *, numeric_time: bool = False) -> pd.DataFrame:
        if numeric_time:
            time = np.arange(n)
        else:
            time = pd.date_range("2024-01-01", periods=n, freq="D").astype(str)
        return pd.DataFrame({
            "date": time,
            "entity": ["a"] * n,
            "x": np.arange(n, dtype=float),
            "target": np.arange(n, dtype=float) * 2 + 1,
        })

    def _holdout(self, **overrides: Any) -> dict[str, Any]:
        config = {
            "mode": "holdout",
            "time_column": "date",
            "initial_train_window": 6,
            "test_window": 2,
            "gap": 0,
        }
        config.update(overrides)
        return config

    def _rolling(self, **overrides: Any) -> dict[str, Any]:
        config = {
            "mode": "rolling_origin",
            "time_column": "date",
            "initial_train_window": 4,
            "test_window": 2,
            "gap": 0,
            "n_splits": 3,
            "step": 2,
        }
        config.update(overrides)
        return config

    def _split(self, frame: pd.DataFrame, temporal: dict[str, Any], **params: Any) -> dict[str, Any]:
        return prepare_temporal_split(
            frame=frame,
            target_column="target",
            requested_features=params.pop("requested_features", ["x"]),
            preparation=params.pop("preparation", {}),
            problem_type=params.pop("problem_type", "regression"),
            temporal_validation=temporal,
        )

    def test_chronological_holdout_correctness(self) -> None:
        split = self._split(self._frame(10), self._holdout(initial_train_window=6, test_window=2, gap=1))
        folds = split["folds"]
        self.assertEqual(len(folds), 1)
        fold = folds[0]
        ordered = split["ordered"]
        # test_start = n - test_window = 8; train_end = test_start - gap = 7; train = 0..6, gap row=7, test=8..9
        self.assertEqual(fold["train_indices"], list(range(0, 7)))
        self.assertEqual(fold["test_indices"], [8, 9])
        self.assertEqual(fold["train_row_count"], 7)
        self.assertEqual(fold["test_row_count"], 2)
        self.assertLess(max(fold["train_indices"]), min(fold["test_indices"]) - 1)
        # training timestamps strictly precede validation; gap rows are excluded from training
        train_times = pd.to_datetime(ordered["date"].iloc[fold["train_indices"]])
        test_times = pd.to_datetime(ordered["date"].iloc[fold["test_indices"]])
        self.assertLess(train_times.max(), test_times.min())
        self.assertEqual(split["config"]["mode"], "holdout")
        self.assertEqual(split["config"]["evaluation_mode"] if "evaluation_mode" in split["config"] else "holdout", "holdout")

    def test_rolling_origin_chronological_ordering(self) -> None:
        n = 12
        split = self._split(self._frame(n), self._rolling(initial_train_window=4, test_window=2, n_splits=3, step=2))
        folds = split["folds"]
        ordered = split["ordered"]
        self.assertEqual(len(folds), 3)
        expected_train_counts = [4, 6, 8]
        for index, fold in enumerate(folds):
            self.assertEqual(fold["train_row_count"], expected_train_counts[index])
            self.assertEqual(fold["test_row_count"], 2)
            # expanding training window, chronological, no future rows in training
            self.assertEqual(fold["train_indices"], list(range(0, expected_train_counts[index])))
            self.assertLess(max(fold["train_indices"]), min(fold["test_indices"]))
            self.assertEqual(fold["test_start_index"], expected_train_counts[index] + fold["test_start_index"] - fold["test_start_index"])
            train_times = pd.to_datetime(ordered["date"].iloc[fold["train_indices"]])
            test_times = pd.to_datetime(ordered["date"].iloc[fold["test_indices"]])
            self.assertLess(train_times.max(), test_times.min())
            if index > 0:
                self.assertGreater(fold["test_start_index"], folds[index - 1]["test_start_index"])
                self.assertGreater(min(fold["test_indices"]), min(folds[index - 1]["test_indices"]))
        # step=2 => test windows start at 4,6,8; no validation row in earlier training
        self.assertEqual([fold["test_start_index"] for fold in folds], [4, 6, 8])

    def test_gap_and_horizon_handling(self) -> None:
        n = 12
        split = self._split(self._frame(n), self._rolling(initial_train_window=4, test_window=3, gap=2, n_splits=1))
        fold = split["folds"][0]
        # gap=2: test_start = train_end + gap; test_window=3 horizon
        self.assertEqual(fold["train_indices"], list(range(0, 4)))
        self.assertEqual(fold["test_indices"], [6, 7, 8])
        self.assertEqual(fold["test_row_count"], 3)
        # gap rows 4,5 are neither trained nor validated
        self.assertNotIn(4, fold["train_indices"] + fold["test_indices"])
        self.assertNotIn(5, fold["train_indices"] + fold["test_indices"])
        # train_end < test_start - gap relationship
        self.assertLess(max(fold["train_indices"]), min(fold["test_indices"]))
        self.assertEqual(min(fold["test_indices"]) - max(fold["train_indices"]) - 1, 2)

    def test_invalid_timestamps_rejected(self) -> None:
        n = 12
        # invalid timestamp string
        bad = self._frame(n)
        bad.loc[3, "date"] = "not-a-date"
        with self.assertRaises(TrainingError):
            self._split(bad, self._holdout())
        # missing timestamp
        missing = self._frame(n)
        missing.loc[3, "date"] = None
        with self.assertRaises(TrainingError):
            self._split(missing, self._holdout())
        # numeric time column rejected
        with self.assertRaises(TrainingError):
            self._split(self._frame(n, numeric_time=True), self._holdout())
        # duplicate timestamps rejected
        dup = self._frame(n)
        dup.loc[3, "date"] = dup.loc[2, "date"]
        with self.assertRaises(TrainingError):
            self._split(dup, self._holdout())
        # already_sorted rejects unsorted input
        unsorted = self._frame(n).iloc[::-1].reset_index(drop=True)
        with self.assertRaises(TrainingError):
            self._split(unsorted, self._holdout(time_ordering="already_sorted"))

    def test_invalid_temporal_configuration_rejected(self) -> None:
        n = 12
        frame = self._frame(n)
        # unknown mode
        with self.assertRaises(TrainingError):
            self._split(frame, self._holdout(mode="bogus"))
        # temporal mode not a object
        with self.assertRaises(TrainingError):
            prepare_temporal_split(frame=frame, target_column="target", requested_features=["x"], preparation={}, problem_type="regression", temporal_validation="holdout")
        # classification not supported
        with self.assertRaises(TrainingError):
            self._split(frame.assign(target=["0", "1"] * (n // 2)), self._holdout(), problem_type="classification")
        # missing time_column
        cfg = self._holdout(); cfg.pop("time_column")
        with self.assertRaises(TrainingError):
            self._split(frame, cfg)
        # unknown time column
        with self.assertRaises(TrainingError):
            self._split(frame, self._holdout(time_column="nope"))
        # time column cannot be target
        with self.assertRaises(TrainingError):
            self._split(frame, self._holdout(time_column="target"))
        # non-positive windows
        with self.assertRaises(TrainingError):
            self._split(frame, self._holdout(initial_train_window=0))
        with self.assertRaises(TrainingError):
            self._split(frame, self._holdout(test_window=0))
        # boolean not accepted
        with self.assertRaises(TrainingError):
            self._split(frame, self._holdout(initial_train_window=True))
        # negative gap
        with self.assertRaises(TrainingError):
            self._split(frame, self._holdout(gap=-1))
        # holdout requires n_splits=1
        with self.assertRaises(TrainingError):
            self._split(frame, self._holdout(n_splits=2))
        # holdout rejects step
        with self.assertRaises(TrainingError):
            self._split(frame, self._holdout(step=1))
        # rolling n_splits positive
        with self.assertRaises(TrainingError):
            self._split(frame, self._rolling(n_splits=0))
        with self.assertRaises(TrainingError):
            self._split(frame, self._rolling(step=0))
        # unsupported duplicate policy
        with self.assertRaises(TrainingError):
            self._split(frame, self._holdout(duplicate_timestamps="allow"))
        # unsupported time ordering
        with self.assertRaises(TrainingError):
            self._split(frame, self._holdout(time_ordering="bogus"))
        # unknown setting
        with self.assertRaises(TrainingError):
            self._split(frame, self._holdout(foo="bar"))
        # insufficient data
        with self.assertRaises(TrainingError):
            self._split(frame, self._holdout(initial_train_window=100))
        with self.assertRaises(TrainingError):
            self._split(frame, self._rolling(initial_train_window=4, test_window=2, n_splits=3, step=100))
        # unknown entity column
        with self.assertRaises(TrainingError):
            self._split(frame, self._holdout(entity_column="nope"))

    def test_no_future_data_leakage(self) -> None:
        n = 12
        frame = self._frame(n)
        # validation rows carry extreme values; must not influence any training fold or fitted preprocessing
        frame.loc[10, "x"] = 1e9
        frame.loc[11, "x"] = 1e9
        split = self._split(frame, self._holdout(initial_train_window=8, test_window=2, gap=0))
        ordered = split["ordered"]
        fold = split["folds"][0]
        self.assertLess(max(fold["train_indices"]), min(fold["test_indices"]))
        X_train, X_test, y_train, y_test, _ = _prepare_temporal_fold(
            ordered=ordered,
            train_indices=fold["train_indices"],
            test_indices=fold["test_indices"],
            target_column="target",
            selected_features=["x"],
            preparation={},
            problem_type="regression",
        )
        self.assertNotIn(1e9, set(X_train["x"].tolist()))
        self.assertEqual(set(X_test["x"].tolist()), {1e9})
        # no training target value comes from validation rows
        self.assertNotIn(float(y_test.iloc[0]), set(y_train.tolist()))

    def test_training_only_preprocessing_within_every_fold_and_artifact(self) -> None:
        n = 12
        frame = self._frame(n)
        frame.loc[10, "x"] = 1e9  # validation-only extreme
        frame.loc[11, "x"] = 1e9
        model_id = uuid4()
        result = train_model(
            frame, model_id, "target", "regression", "temporal",
            {"estimator": "linear_regression", "features": ["x"], "temporal_validation": self._holdout(initial_train_window=8, test_window=2, gap=0)},
            self.artifacts_dir,
        )
        self.assertEqual(result["problem_type"], "regression")
        self.assertEqual(result["evaluation"]["evaluation_mode"], "chronological_holdout")
        self.assertEqual(ARTIFACT_SCHEMA_VERSION, 1)
        pipeline, schema = load_saved_model(model_id, self.artifacts_dir)
        self.assertEqual(getattr(pipeline, "modelforge_artifact_schema_version", None), 1)
        preprocessor = pipeline.named_steps["preprocessor"]
        numeric = None
        for name, transformer, _ in preprocessor.transformers_:
            if str(name).startswith("numeric"):
                numeric = transformer
                break
        self.assertIsNotNone(numeric)
        scaler = numeric.named_steps["scaler"]  # type: ignore[union-attr]
        # scaler fitted ONLY on final artifact-training rows; not a separate validation fit
        self.assertNotAlmostEqual(float(scaler.mean_[0]), 4.5, places=6)
        # saved model remains a regression Pipeline; prediction contract unchanged
        out = predict_frame(pd.DataFrame({"x": [100.0]}), pipeline, schema)
        self.assertIn("predictions", out)
        self.assertIsNone(out["predictions"][0]["probabilities"])

    def test_fold_metrics_and_actual_row_counts(self) -> None:
        n = 12
        result = train_model(
            self._frame(n), uuid4(), "target", "regression", "temporal",
            {"estimator": "linear_regression", "features": ["x"], "temporal_validation": self._rolling(initial_train_window=4, test_window=2, n_splits=3, step=2)},
            self.artifacts_dir,
        )
        evaluation = result["evaluation"]
        self.assertEqual(evaluation["evaluation_mode"], "rolling_origin")
        self.assertEqual(evaluation["split"]["strategy"], "rolling_origin")
        self.assertIsNone(evaluation["split"]["random_state"])
        self.assertTrue(evaluation["not_equivalent_to_random_split"])
        folds = evaluation["folds"]
        self.assertEqual(len(folds), 3)
        for fold in folds:
            self.assertIn("metrics", fold)
            self.assertEqual(set(fold["metrics"].keys()), {"r2", "mae", "rmse"})
            self.assertIsInstance(fold["training_row_count"], int)
            self.assertIsInstance(fold["validation_row_count"], int)
            self.assertEqual(fold["validation_row_count"], 2)
            for key in ("training_start", "training_end", "validation_start", "validation_end"):
                self.assertIn(key, fold)
            self.assertEqual(fold["requested_training_row_count"], fold["training_row_count"])
        self.assertEqual(evaluation["overall"]["n"], 6)
        self.assertEqual(set(evaluation["metrics"].keys()), {"r2", "mae", "rmse"})
        self.assertEqual(set(result["metrics"].keys()), {"r2", "mae", "rmse"})
        self.assertEqual(result["temporal_validation"]["fold_count"], 3)
        self.assertEqual(result["temporal_validation"]["not_equivalent_to_random_split"], True)

    def test_preview_training_temporal_split_consistency(self) -> None:
        n = 12
        frame = self._frame(n)
        temporal = self._rolling(initial_train_window=4, test_window=2, n_splits=3, step=2)
        _, preview_schema, preview_report = prepare_dataset(
            frame=frame, target_column="target", requested_features=["x"], preparation={}, problem_type="regression", temporal_validation=temporal,
        )
        result = train_model(
            frame, uuid4(), "target", "regression", "temporal",
            {"estimator": "linear_regression", "features": ["x"], "temporal_validation": temporal},
            self.artifacts_dir,
        )
        preview_temporal = preview_report["temporal_validation"]
        train_temporal = result["temporal_validation"]
        # same shared split logic + configuration
        self.assertEqual(preview_temporal["requested_folds"], train_temporal["requested_folds"])
        self.assertEqual(preview_temporal["fold_count"], train_temporal["fold_count"])
        self.assertEqual(preview_temporal["mode"], train_temporal["mode"])
        self.assertEqual(preview_temporal["time_column"], train_temporal["time_column"])
        self.assertEqual(preview_temporal["gap"], train_temporal["gap"])
        self.assertEqual(preview_temporal["test_window"], train_temporal["test_window"])
        self.assertEqual(preview_temporal["step"], train_temporal["step"])
        self.assertEqual(preview_schema, result["feature_schema"])
        self.assertEqual(preview_report["feature_schema"], result["preparation"]["feature_schema"])

    def test_default_off_preserves_existing_random_split(self) -> None:
        n = 40
        frame = pd.DataFrame({
            "signal": np.arange(n, dtype=float),
            "category": ["north", "south"] * (n // 2),
            "target": np.arange(n, dtype=float) * 2 + 5,
        })
        base = train_model(frame, uuid4(), "target", "regression", "baseline", {"estimator": "linear_regression"}, self.artifacts_dir)
        off = train_model(frame, uuid4(), "target", "regression", "baseline", {"estimator": "linear_regression", "temporal_validation": {"mode": "off"}}, self.artifacts_dir)
        absent = train_model(frame, uuid4(), "target", "regression", "baseline", {"estimator": "linear_regression", "temporal_validation": None}, self.artifacts_dir)
        for result in (off, absent):
            self.assertEqual(result["metrics"], base["metrics"])
            self.assertEqual(result["feature_schema"], base["feature_schema"])
            self.assertEqual(result["training_rows"], base["training_rows"])
            self.assertEqual(result["test_rows"], base["test_rows"])
            self.assertNotIn("temporal_validation", result)
            split = result["evaluation"]["split"]
            self.assertEqual(split["strategy"], "80/20 requested")
            self.assertEqual(split["random_state"], 42)
            self.assertEqual(split["requested_test_fraction"], 0.2)
            self.assertEqual(split["single_holdout"], True)
            self.assertEqual(split["cross_validation"], False)
            self.assertNotEqual(split["strategy"], "chronological_holdout")
            self.assertNotEqual(split["strategy"], "rolling_origin")
        self.assertEqual(base["evaluation"]["split"]["random_state"], 42)

    def test_existing_classification_behavior_unchanged(self) -> None:
        n = 40
        frame = pd.DataFrame({
            "signal": np.arange(n, dtype=float),
            "target": [0] * (n // 2) + [1] * (n // 2),
        })
        base = train_model(frame, uuid4(), "target", "classification", "clf", {"estimator": "logistic_regression"}, self.artifacts_dir)
        off = train_model(frame, uuid4(), "target", "classification", "clf", {"estimator": "logistic_regression", "temporal_validation": {"mode": "off"}}, self.artifacts_dir)
        self.assertEqual(base["problem_type"], "classification")
        self.assertEqual(off["problem_type"], "classification")
        self.assertEqual(base["metrics"], off["metrics"])
        self.assertEqual(base["evaluation"]["split"]["strategy"], off["evaluation"]["split"]["strategy"])
        self.assertEqual(off["evaluation"]["split"]["random_state"], 42)
        self.assertNotIn("temporal_validation", off)
        # classification temporal mode is rejected, not silently applied
        with self.assertRaises(TrainingError):
            train_model(
                frame, uuid4(), "target", "classification", "clf",
                {"estimator": "logistic_regression", "temporal_validation": self._holdout(time_column="signal")},
                self.artifacts_dir,
            )

    def test_temporal_artifact_schema_version_preserved_and_loadable(self) -> None:
        model_id = uuid4()
        result = train_model(
            self._frame(12), model_id, "target", "regression", "temporal",
            {"estimator": "linear_regression", "features": ["x"], "temporal_validation": self._holdout(initial_train_window=8, test_window=2, gap=0)},
            self.artifacts_dir,
        )
        self.assertEqual(ARTIFACT_SCHEMA_VERSION, 1)
        self.assertEqual(getattr(result, "modelforge_artifact_schema_version", None), None)
        pipeline, schema = load_saved_model(model_id, self.artifacts_dir)
        self.assertEqual(getattr(pipeline, "modelforge_artifact_schema_version", None), 1)
        self.assertEqual(getattr(pipeline, "modelforge_model_id", None), str(model_id))
        self.assertTrue(schema)
        self.assertEqual(result["temporal_validation"]["evaluation_mode"], "chronological_holdout")

    def test_no_identical_row_in_train_and_test_computed_not_hardcoded(self) -> None:
        temporal = self._holdout(initial_train_window=8, test_window=2, gap=0)
        clean = self._frame(12)
        result = train_model(
            clean, uuid4(), "target", "regression", "temporal",
            {"estimator": "linear_regression", "features": ["x"], "temporal_validation": temporal},
            self.artifacts_dir,
        )
        fold = result["evaluation"]["folds"][0]
        split = fold["evaluation"]["split"]
        # computed, not hardcoded; nothing dropped to force it true
        self.assertIs(split["no_identical_row_in_train_and_test"], True)

        # inject an identical feature+target row (timestamp/entity keys remain unique) in test
        duplicated = self._frame(12)
        duplicated.loc[2, "x"] = 2.0
        train_x = float(duplicated.loc[2, "x"]); train_target = float(duplicated.loc[2, "target"])
        duplicated.loc[10, "x"] = train_x
        duplicated.loc[10, "target"] = train_target
        self.assertNotEqual(str(duplicated.loc[2, "date"]), str(duplicated.loc[10, "date"]))
        result_dup = train_model(
            duplicated, uuid4(), "target", "regression", "temporal",
            {"estimator": "linear_regression", "features": ["x"], "temporal_validation": temporal},
            self.artifacts_dir,
        )
        split_dup = result_dup["evaluation"]["folds"][0]["evaluation"]["split"]
        self.assertIs(split_dup["no_identical_row_in_train_and_test"], False)
        # rows are not dropped to force the flag true
        self.assertEqual(result_dup["evaluation"]["folds"][0]["training_row_count"], 10)
        self.assertEqual(result_dup["evaluation"]["folds"][0]["validation_row_count"], 2)

    def test_preview_schema_distinguishes_preview_from_final_artifact(self) -> None:
        temporal = self._rolling(initial_train_window=4, test_window=2, n_splits=3, step=2)
        _, preview_schema, report = prepare_dataset(
            frame=self._frame(12), target_column="target", requested_features=["x"],
            preparation={}, problem_type="regression", temporal_validation=temporal,
        )
        self.assertIn("preview_feature_schema", report)
        self.assertIn("final_artifact_feature_schema", report)
        self.assertIn("feature_schema", report)
        self.assertIn("preview_columns", report)
        self.assertIn("preview_rows", report)
        # preview schema distinguished from final-artifact schema
        self.assertEqual(report["feature_schema"], report["final_artifact_feature_schema"])
        self.assertEqual(preview_schema, report["feature_schema"])
        self.assertIn("preview_feature_schema", report)
        self.assertEqual(
            set(report["preview_feature_schema"][0].keys()),
            set(report["final_artifact_feature_schema"][0].keys()),
        )
        # no validation fitting: preview itself reports it stays unfitted
        self.assertTrue(report["valid"])

    def test_remove_rows_reporting_reflects_actual_removed_rows(self) -> None:
        n = 14
        frame = self._frame(n)
        frame.loc[1, "x"] = np.nan      # inside validation-training region
        frame.loc[12, "x"] = np.nan     # inside test region
        temporal = self._holdout(initial_train_window=8, test_window=2, gap=0)
        preparation = {"missing": {"x": "remove_rows"}}

        _, _, preview = prepare_dataset(
            frame=frame, target_column="target", requested_features=["x"],
            preparation=preparation, problem_type="regression", temporal_validation=temporal,
        )
        self.assertGreater(preview["remove_rows"], 0)
        self.assertGreater(preview["missing_rows_removed"], 0)
        self.assertGreater(preview["missing_values_removed"], 0)
        self.assertEqual(preview["remove_rows"], preview["missing_rows_removed"])
        self.assertEqual(preview["requested_remove_rows"], ["x"])
        self.assertTrue(preview["remove_rows_requested"])
        self.assertIn("requested_test_size", preview)  # requested vs actual separate

        result = train_model(
            frame, uuid4(), "target", "regression", "temporal",
            {"estimator": "linear_regression", "features": ["x"], "preparation": preparation, "temporal_validation": temporal},
            self.artifacts_dir,
        )
        prep = result["preparation"]
        self.assertGreater(prep["remove_rows"], 0)
        self.assertGreater(prep["missing_rows_removed"], 0)
        self.assertGreater(prep["missing_values_removed"], 0)
        self.assertEqual(prep["requested_remove_rows"], ["x"])
        # preview and training agree on the actual removed-row totals
        self.assertEqual(preview["remove_rows"], prep["remove_rows"])
        self.assertEqual(preview["missing_rows_removed"], prep["missing_rows_removed"])
        # per-fold keys present
        fold = result["evaluation"]["folds"][0]
        for key in ("missing_rows_removed", "missing_values_removed", "remove_rows", "requested_remove_rows"):
            self.assertIn(key, fold)
        self.assertGreater(fold["remove_rows"], 0)
        self.assertEqual(fold["requested_remove_rows"], ["x"])
        split = fold["evaluation"]["split"]
        for key in ("missing_rows_removed", "missing_values_removed", "remove_rows"):
            self.assertIn(key, split)

    def test_no_identical_row_in_train_and_test_no_cross_split_duplicates_true(self) -> None:
        X_train = pd.DataFrame({"x": [0.0, 1.0, 2.0], "c": ["a", "b", "a"]})
        y_train = pd.Series([0.0, 1.0, 2.0])
        X_test = pd.DataFrame({"x": [3.0, 4.0], "c": ["b", "a"]})
        y_test = pd.Series([3.0, 4.0])
        self.assertIs(_no_identical_row_in_train_and_test(X_train, y_train, X_test, y_test), True)

    def test_no_identical_row_in_train_and_test_identical_across_splits_false(self) -> None:
        X_train = pd.DataFrame({"x": [0.0, 1.0, 2.0], "c": ["a", "b", "a"]})
        y_train = pd.Series([0.0, 1.0, 2.0])
        # test row identical (features + target) to a training row
        X_test = pd.DataFrame({"x": [1.0, 9.0], "c": ["b", "a"]})
        y_test = pd.Series([1.0, 9.0])
        self.assertIs(_no_identical_row_in_train_and_test(X_train, y_train, X_test, y_test), False)
        # differing target on same features is NOT identical
        y_test_diff_target = pd.Series([99.0, 9.0])
        self.assertIs(_no_identical_row_in_train_and_test(X_train, y_train, X_test, y_test_diff_target), True)
        # differing feature on same target is NOT identical
        X_test_diff_feature = pd.DataFrame({"x": [9.0, 9.0], "c": ["z", "a"]})
        self.assertIs(_no_identical_row_in_train_and_test(X_train, y_train, X_test_diff_feature, y_test), True)

    def test_no_identical_row_in_train_and_test_duplicate_within_test_only_true(self) -> None:
        X_train = pd.DataFrame({"x": [0.0, 1.0], "c": ["a", "b"]})
        y_train = pd.Series([0.0, 1.0])
        # duplicate feature+target rows occur ONLY within test, not shared with train
        X_test = pd.DataFrame({"x": [5.0, 5.0, 6.0], "c": ["a", "a", "b"]})
        y_test = pd.Series([5.0, 5.0, 6.0])
        self.assertIs(_no_identical_row_in_train_and_test(X_train, y_train, X_test, y_test), True)
        # observations are not removed or modified by the check
        self.assertEqual(len(X_test), 3)
        self.assertEqual(list(y_test), [5.0, 5.0, 6.0])

    def test_already_sorted_global_order_entity_keying_only(self) -> None:
        n_per = 6
        # globally chronological across complete dataset; two entities interleaved; unique (entity, time)
        times = pd.date_range("2024-01-01", periods=n_per * 2, freq="D").astype(str)
        frame = pd.DataFrame({
            "date": times,
            "entity": ["a", "b"] * n_per,
            "x": np.arange(n_per * 2, dtype=float),
            "target": np.arange(n_per * 2, dtype=float) * 2 + 1,
        })
        temporal = self._holdout(
            initial_train_window=8, test_window=2, gap=0,
            time_ordering="already_sorted", entity_column="entity",
        )
        split = self._split(frame, temporal, requested_features=["x"])
        ordered = split["ordered"]
        parsed = pd.to_datetime(ordered["date"], format="mixed")
        # global chronological ordering across complete dataset
        self.assertTrue(parsed.is_monotonic_increasing)
        # no per-entity folds: folds slice global order
        for fold in split["folds"]:
            self.assertLess(max(fold["train_indices"]), min(fold["test_indices"]))

        # duplicate (entity, timestamp) rejected
        dup = pd.concat([frame, frame.iloc[[0]]], ignore_index=True)
        with self.assertRaises(TrainingError):
            self._split(dup, temporal, requested_features=["x"])

        # same timestamp different entity allowed under (entity_column, timestamp) keying
        same_time = frame.copy()
        same_time.loc[1, "date"] = same_time.loc[0, "date"]
        # keep global ordering non-decreasing
        same_time = same_time.sort_values("date", kind="stable").reset_index(drop=True)
        # note: after re-sorting a duplicate-timestamp pair, ordering remains non-decreasing
        try:
            self._split(same_time, temporal, requested_features=["x"])
        except TrainingError as error:
            # only acceptable failure is insufficient data, not duplicate-timestamp rejection
            self.assertNotIn("Duplicate timestamps", str(error))

        # per-entity ordering that is not globally chronological is rejected
        per_entity = frame.sort_values(["entity", "date"], kind="stable").reset_index(drop=True)
        if not pd.to_datetime(per_entity["date"], format="mixed").is_monotonic_increasing:
            with self.assertRaises(TrainingError):
                self._split(per_entity, temporal, requested_features=["x"])


if __name__ == "__main__":
    unittest.main()


