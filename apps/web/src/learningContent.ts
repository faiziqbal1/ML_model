export type LearningTopic = {
  id: string
  title: string
  summary: string
  details: string[]
  example?: string
}

export const mlLearningTourSteps: LearningTopic[] = [
  {
    id: 'welcome',
    title: 'Welcome to ModelInsight',
    summary: 'Machine learning finds patterns in your historical data so you can estimate or predict outcomes for new records.',
    details: [
      'You keep control: choose the business question, target, useful inputs, data cleaning, algorithm, and confirmation before training.',
      'Models learn from past data; they do not know future business events perfectly.',
      'You can skip this tour and reopen it anytime. It never starts training or changes your data.',
    ],
    example: 'A retail team can estimate units sold from price, promotion, store, season, and traffic—or classify a customer as likely to churn or not.',
  },
  {
    id: 'problem-types',
    title: 'Regression vs Classification',
    summary: 'Regression predicts a number. Classification predicts a category or label.',
    details: [
      'Regression examples: units likely to sell, revenue, expected price, delivery time, product demand, salary.',
      'Classification examples: customer likely to leave or stay, invoice likely late or on time, suspicious transaction, product category, loan risk category.',
      'Problem type follows your objective and target column. The same dataset can support different types if you choose a different target.',
      'ModelInsight recommends a problem type where it can, but you can choose and confirm.',
    ],
    example: 'Sales data can estimate numeric Units_Sold (Regression) or predict whether a customer will churn (Classification), depending on target and objective.',
  },
  {
    id: 'target-features',
    title: 'Target vs Features',
    summary: 'Target = what you want to predict. Features = information used to make the prediction.',
    details: [
      'Choose a target that is present, reliable, and aligns with your business question.',
      'Use relevant features available before you need the prediction. Do not use the target as a feature.',
      'Avoid ID-like columns unless they truly carry business meaning; exclude leakage such as outcomes recorded after the event.',
    ],
    example: 'Target: Units_Sold. Features: Store, Category, Selling_Price, Discount_Percent, Promotion, Day_Of_Week, Season, Foot_Traffic, Competitor_Price.',
  },
  {
    id: 'data-quality',
    title: 'Data preparation and quality',
    summary: 'Good models start with enough clean history and understanding of missing values, duplicates, types, and quality warnings.',
    details: [
      'ModelInsight prepares a copy; your original dataset is not changed.',
      'Missing targets are removed; missing feature values can be imputed. Duplicates can be kept or removed. Types can be reviewed.',
      'Small samples, constant columns, ID-like fields, severe missingness, duplicates, invalid rows, and leakage can hurt reliability.',
      'Review preparation previews and warnings before training.',
    ],
  },
  {
    id: 'training',
    title: 'What training does',
    summary: 'Training uses historical rows so the selected algorithm can learn patterns connecting features to the target.',
    details: [
      'Supported algorithms include Linear Regression, Logistic Regression, Decision Tree, and Random Forest where compatible.',
      'Numeric features are scaled; categorical features are one-hot encoded inside the saved preprocessing pipeline.',
      'Training does not guarantee perfect future predictions, and a confirmed draft is not actual training until you submit.',
    ],
  },
  {
    id: 'evaluation',
    title: 'Testing and evaluation',
    summary: 'ModelInsight evaluates on held-out data the model did not train on. Metrics estimate performance; they do not guarantee future results.',
    details: [
      'Regression metrics include R², MAE, and RMSE. Classification metrics include accuracy, weighted precision/recall/F1, confusion matrix, per-class results.',
      'N/A means undefined or unavailable, not zero. Warnings and sample size matter.',
      'A good test result does not prove business value, causation, or performance on future/different data.',
    ],
  },
  {
    id: 'explainability',
    title: 'Explainability is not causation',
    summary: 'Feature importance and coefficients explain model reliance or association; they do not prove cause and effect.',
    details: [
      'Tree models show native feature importance. Linear models show signed coefficients and magnitude.',
      'One-hot/transformed columns are mapped back to original features; unavailable results are shown honestly.',
      'Use explanations to check plausibility and data quality, not to claim a feature must be changed to cause a better outcome.',
    ],
  },
  {
    id: 'prediction',
    title: 'How predictions work',
    summary: 'A trained model reuses saved preprocessing and feature schema to estimate or classify new records containing required inputs.',
    details: [
      'Provide required feature values in the expected meaning; missing or invalid inputs are handled or rejected according to the saved pipeline.',
      'Classification can include class probabilities; regression returns numeric estimates. Prediction is not guaranteed fact.',
      'Prediction support requires a valid trained model and does not change the original dataset.',
    ],
  },
]

export const mlGlossary: LearningTopic[] = [
  { id: 'machine-learning', title: 'Machine Learning', summary: 'Teaching a model patterns from historical data to estimate outcomes on new data.', details: ['Not a guarantee; quality depends on data and problem fit.'] },
  { id: 'regression', title: 'Regression', summary: 'Predict a numeric value.', details: ['Examples: revenue, units sold, price, delivery time.'], example: 'How many units will sell?' },
  { id: 'classification', title: 'Classification', summary: 'Predict a category or label.', details: ['Examples: churn vs stay, late vs on-time, suspicious vs normal.'], example: 'Will this invoice be paid late?' },
  { id: 'target', title: 'Target', summary: 'The column/outcome the model is trained to predict.', details: ['It must be meaningful, sufficiently available, and not also a feature.'] },
  { id: 'features', title: 'Features', summary: 'Input columns used to predict the target.', details: ['Choose relevant information available before prediction; avoid target leakage and ID-like noise.'] },
  { id: 'training', title: 'Training', summary: 'Fitting an algorithm on historical data.', details: ['The user confirms configuration before a training job starts.'] },
  { id: 'evaluation', title: 'Evaluation', summary: 'Checking performance on held-out test data not used for training.', details: ['N/A is not zero. Metrics do not guarantee future performance.'] },
  { id: 'model', title: 'Trained Model', summary: 'A saved pipeline that reuses preprocessing and fitted patterns to predict new records.', details: ['Can estimate or classify; cannot know uncertain future facts perfectly.'] },
  { id: 'data-preparation', title: 'Data Preparation', summary: 'Cleaning a copy: duplicate handling, missing values, type overrides, and safe training rows.', details: ['Original data is not changed; missing targets are not imputed.'] },
  { id: 'one-hot', title: 'One-hot encoding', summary: 'Turning categories into model-readable transformed columns.', details: ['Explainability maps transformed columns back to original features.'] },
  { id: 'feature-importance', title: 'Feature Importance', summary: 'How strongly the fitted model relies on a feature.', details: ['Association/model reliance, not causation.'] },
  { id: 'coefficient', title: 'Coefficient', summary: 'Signed weight in linear/logistic models.', details: ['Sign shows association direction; magnitude depends on scale; not causation.'] },
  { id: 'not-causation', title: 'Not causation', summary: 'Feature importance/coefficients do not prove a feature causes the target.', details: ['Confounding, leakage, and correlation can mislead.'] },
  { id: 'holdout', title: 'Held-out test data', summary: 'Data reserved for evaluation, not training.', details: ['Helps estimate generalization; does not guarantee future results.'] },
  { id: 'na', title: 'N/A', summary: 'Undefined, missing, or unavailable.', details: ['Not the same as zero.'] },
]

export const problemTypeEducation = {
  regression: {
    label: 'Regression',
    short: 'Predict a numeric value.',
    examples: ['Units likely to sell', 'Revenue', 'Delivery time', 'Product demand', 'Salary', 'Expected price'],
  },
  classification: {
    label: 'Classification',
    short: 'Predict a category, label, or outcome.',
    examples: ['Customer likely to leave or stay', 'Invoice likely paid late or on time', 'Suspicious transaction', 'Product category', 'Loan risk category'],
  },
  sameDatasetNote: 'The same dataset can support different ML problem types if you select a different target column and objective.',
}
