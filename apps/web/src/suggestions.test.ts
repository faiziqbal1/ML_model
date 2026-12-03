import test from 'node:test'
import assert from 'node:assert/strict'

import { ML_CAPABILITIES, assessObjective, recommendAlgorithm, recommendProblemType, scoreTargetCandidate, suggestBusinessQuestions } from './suggestions.ts'

const retail = {
  name: 'retail',
  metadata: {
    row_count: 100,
    columns: ['Store_ID', 'Category', 'Selling_Price', 'Discount_Percent', 'Promotion', 'Day_Of_Week', 'Season', 'Foot_Traffic', 'Competitor_Price', 'Units_Sold'],
    data_types: { Store_ID: 'string', Category: 'string', Selling_Price: 'numeric', Discount_Percent: 'numeric', Promotion: 'numeric', Day_Of_Week: 'string', Season: 'string', Foot_Traffic: 'numeric', Competitor_Price: 'numeric', Units_Sold: 'numeric' },
    column_info: [
      { name: 'Store_ID', type: 'string', missing_count: 0, unique_count: 100 },
      { name: 'Category', type: 'string', missing_count: 0, unique_count: 4 },
      { name: 'Selling_Price', type: 'numeric', missing_count: 0, unique_count: 30 },
      { name: 'Discount_Percent', type: 'numeric', missing_count: 0, unique_count: 5 },
      { name: 'Promotion', type: 'numeric', missing_count: 0, unique_count: 2 },
      { name: 'Day_Of_Week', type: 'string', missing_count: 0, unique_count: 7 },
      { name: 'Season', type: 'string', missing_count: 0, unique_count: 4 },
      { name: 'Foot_Traffic', type: 'numeric', missing_count: 0, unique_count: 40 },
      { name: 'Competitor_Price', type: 'numeric', missing_count: 0, unique_count: 25 },
      { name: 'Units_Sold', type: 'numeric', missing_count: 0, unique_count: 50 },
    ],
  },
}

test('capability registry matches supported algorithms and problem types', () => {
  assert.deepEqual(ML_CAPABILITIES.map((c) => c.value), ['linear_regression', 'logistic_regression', 'decision_tree', 'random_forest'])
  assert.ok(ML_CAPABILITIES.find((c) => c.value === 'linear_regression')?.problemTypes.includes('regression'))
  assert.ok(!ML_CAPABILITIES.find((c) => c.value === 'linear_regression')?.problemTypes.includes('classification'))
  assert.ok(ML_CAPABILITIES.find((c) => c.value === 'logistic_regression')?.problemTypes.includes('classification'))
})

test('target scoring excludes ID-like, constant, missing, unique, unsupported and no-support targets', () => {
  assert.equal(scoreTargetCandidate(retail, 'Store_ID').suitable, false)
  assert.equal(scoreTargetCandidate({ metadata: { row_count: 2, columns: ['a', 'x'], column_info: [{ name: 'x', type: 'string', unique_count: 1 }, { name: 'a', type: 'numeric' }] } }, 'x').suitable, false)
  assert.equal(scoreTargetCandidate({ metadata: { row_count: 2, columns: ['a', 'x'], column_info: [{ name: 'x', type: 'string', missing_count: 2, unique_count: 0 }, { name: 'a', type: 'numeric' }] } }, 'x').suitable, false)
  assert.equal(scoreTargetCandidate({ metadata: { row_count: 2, columns: ['x'], column_info: [{ name: 'x', type: 'string', unique_count: 2 }] } }, 'x').suitable, false)
})

test('problem type recommendation handles numeric, categorical, binary, and objective', () => {
  assert.equal(recommendProblemType(retail, 'Units_Sold').problemType, 'regression')
  assert.equal(recommendProblemType(retail, 'Category').problemType, 'classification')
  assert.equal(recommendProblemType(retail, 'Promotion').problemType, 'classification')
  assert.equal(recommendProblemType(retail, 'Category', 'predict numeric units sold').problemType, 'regression')
  assert.match(recommendProblemType(retail, 'Category').why, /different target|category|Category/i)
})

test('dataset-aware retail suggestion includes target, features, algorithm, action and limits', () => {
  const suggestions = suggestBusinessQuestions(retail)
  const prediction = suggestions.find((s) => s.kind === 'prediction' && s.target === 'Units_Sold')
  if (!prediction) throw new Error('Missing Units_Sold prediction suggestion')
  assert.equal(prediction.target, 'Units_Sold')
  assert.equal(prediction.problemType, 'regression')
  assert.ok((prediction.features?.length ?? 0) > 0)
  assert.ok(!prediction.features?.includes('Store_ID'))
  assert.ok(!prediction.features?.includes('Units_Sold'))
  assert.ok(suggestions.some((s) => s.kind === 'exploratory'))
  assert.match(prediction.businessAction ?? '', /not guaranteed/i)
})

test('custom objective assessment does not recommend unsupported prediction', () => {
  const unsupported = assessObjective('prove causation and guarantee future revenue with external weather data', retail)
  assert.equal(unsupported.kind, 'unsupported')
  const exploratory = assessObjective('compare segments and summarize trends', retail)
  assert.equal(exploratory.kind, 'exploratory')
  const custom = assessObjective('Estimate Units_Sold given pricing promotion and foot traffic', retail)
  assert.equal(custom.kind, 'prediction')
  assert.equal(custom.target, 'Units_Sold')
})

test('algorithm recommendation is compatible and not guaranteed', () => {
  assert.equal(recommendAlgorithm('classification', 2, true).algorithm, 'logistic_regression')
  assert.match(recommendAlgorithm('regression', 5).why, /not guaranteed best/i)
})
