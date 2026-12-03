# ModelInsight user guide

ModelInsight helps non-technical business users use their own historical data to find patterns and make estimates. It keeps you in control: inspect data, choose a business question, select target/features, review preparation, confirm a **draft**, then view results and predictions. It does not require ML expertise, external AI, or causation claims.

## What machine learning is here

A trained model learns patterns from historical data and applies saved preprocessing to new records. It can estimate a number or predict a category. It is not a guarantee, does not know future facts perfectly, and needs enough relevant, high-quality data.

## Problem types

- **Regression — predict a numeric value.** Examples: units likely to sell, revenue, delivery time, product demand, salary, expected price.
- **Classification — predict a category/label/outcome.** Examples: customer likely to leave or stay, invoice likely late or on-time, suspicious transaction, product category, loan risk category.

ModelInsight explains/recommends problem type from objective and target. **The same dataset can support different ML problem types depending on which target and objective you choose.** You can override suggestions.

## Target vs features

- **Target:** what the model predicts.
- **Features:** input columns used to predict target. Choose relevant information available before prediction. Do not use target as feature; avoid ID-like noise and target leakage.

## Data quality and preparation

Missing values, duplicates, wrong types, invalid rows, constant/ID-like columns, small samples, and leakage can reduce reliability. Preparation works on a copy; original data is unchanged. Missing targets are removed; missing features can be imputed; duplicate handling and type overrides are reviewable. Review previews/warnings before training.

## Training

Training fits a compatible algorithm on historical data. Supported: Linear Regression, Logistic Regression, Decision Tree, Random Forest where compatible. Numeric features are scaled; categorical features are one-hot encoded in saved preprocessing. A **draft training preview is not actual training** and not a guarantee.

## Testing/evaluation

Held-out data not used for training evaluates performance. Regression: R², MAE, RMSE. Classification: accuracy, weighted precision/recall/F1, confusion matrix, per-class. **N/A means undefined/unavailable, not zero.** Metrics do not guarantee future business results.

## Explainability

Feature importance/coefficients show model reliance/association. Tree models use native importance; linear models use signed coefficients + magnitude; one-hot/transformed values map back to original features; unavailable stays unavailable. **Not proof of causation.**

## Predictions

A trained model reuses saved preprocessing/feature schema on new data with required inputs to produce numeric estimates or categories (+ probabilities where supported). Invalid/missing inputs are handled or rejected. Prediction is not guaranteed fact. Prediction support does not change original data.

## Training Jobs workspace

Use Training Jobs to find organization-authorized jobs, filter/search/sort, open details, review objective/configuration/data/features/evaluation/explainability/errors/warnings/technical details, and return safely. Internal artifact paths/secrets are not shown.
