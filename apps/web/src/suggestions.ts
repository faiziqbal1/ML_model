export type MlProblemType = 'classification' | 'regression'
export type SuggestionKind = 'prediction' | 'exploratory' | 'unsupported' | 'needs_data'

export type Capability = {
  value: string
  label: string
  problemTypes: MlProblemType[]
  summary: string
  suitableWhen: string
}

export const ML_CAPABILITIES: Capability[] = [
  {
    value: 'linear_regression',
    label: 'Linear Regression',
    problemTypes: ['regression'],
    summary: 'A simple numeric prediction using weighted inputs.',
    suitableWhen: 'Numeric target; relationships are reasonably represented as a linear pattern; baseline model.',
  },
  {
    value: 'logistic_regression',
    label: 'Logistic Regression',
    problemTypes: ['classification'],
    summary: 'A simple category prediction with signed class coefficients.',
    suitableWhen: 'Categorical/binary target; interpretable baseline; clean numeric/categorical features.',
  },
  {
    value: 'decision_tree',
    label: 'Decision Tree',
    problemTypes: ['classification', 'regression'],
    summary: 'A readable tree of decision rules.',
    suitableWhen: 'Simple rules are useful; some nonlinearity; interpretability matters.',
  },
  {
    value: 'random_forest',
    label: 'Random Forest',
    problemTypes: ['classification', 'regression'],
    summary: 'Many trees combined for robust prediction.',
    suitableWhen: 'Mixed/nonlinear data; good default; native feature importance is available.',
  },
]

export type DiscoveryColumn = {
  name?: string
  type?: string
  missing_count?: number
  missing?: number
  unique_count?: number
  sample_values?: string[]
  top_values?: Array<{ value?: string; count?: number }>
  min?: number | null
  max?: number | null
  mean?: number | null
}

export type DiscoveryDataset = {
  name?: string
  metadata?: {
    row_count?: number
    column_count?: number
    columns?: string[]
    column_info?: DiscoveryColumn[]
    data_types?: Record<string, string>
    missing_values?: Record<string, number>
    duplicate_rows?: number
    invalid_rows?: number
    quality_warnings?: Array<{ message?: string; column?: string }>
  } | null
}

export type TargetCandidate = {
  column: string
  type: 'numeric' | 'categorical'
  score: number
  suitable: boolean
  problemType: MlProblemType
  reasons: string[]
  notRecommendedReason?: string
  missingCount: number
  uniqueCount: number
}

export type SuggestedQuestion = {
  id: string
  kind: SuggestionKind
  title: string
  objective: string
  whyUseful: string
  target?: string
  problemType?: MlProblemType
  problemTypeWhy?: string
  features?: string[]
  featureReasons?: Record<string, string>
  excluded?: string[]
  algorithm?: string
  algorithmWhy?: string
  expectedOutput?: string
  businessAction?: string
  limitations: string[]
  missingInfo?: string[]
  suggestedConfig?: Record<string, unknown>
}

const ID_LIKE = /(^|[_\s-])(id|uuid|guid|key|index|identifier)($|[_\s-])|id$|uuid$|identifier/i
const NUMERIC_REGRESSION_WORDS = ['how many', 'number', 'numeric', 'revenue', 'sales', 'units', 'quantity', 'price', 'salary', 'amount', 'total', 'cost', 'duration', 'time', 'score', 'demand']
const CLASSIFICATION_WORDS = ['category', 'class', 'classify', 'label', 'churn', 'leave', 'late', 'on time', 'risk', 'suspicious', 'fraud', 'yes', 'no', 'likely', 'whether', 'outcome']
const EXPLORATORY_WORDS = ['explore', 'summary', 'summarize', 'distribution', 'trend', 'compare', 'segment', 'relationship', 'correlation', 'describe', 'report', 'pattern']
const UNSUPPORTED_WORDS = ['cause', 'causation', 'prove', 'guarantee', 'future external', 'weather forecast', 'external data', 'without data', 'magic']

export function isIdLikeColumnName(column: string): boolean {
  const normalized = column.toLowerCase().replace(/[^a-z0-9]+/g, '')
  return ID_LIKE.test(column) || normalized === 'id' || normalized.endsWith('id') || normalized === 'uuid' || normalized.endsWith('uuid') || normalized.includes('identifier') || normalized === 'index' || normalized.endsWith('index') || normalized === 'key' || normalized.endsWith('key')
}

function columnNames(dataset: DiscoveryDataset | null | undefined): string[] {
  return dataset?.metadata?.columns ?? dataset?.metadata?.column_info?.map((c) => c.name ?? '').filter(Boolean) ?? []
}

function columnInfo(dataset: DiscoveryDataset | null | undefined, name: string): DiscoveryColumn {
  const fromBackend = dataset?.metadata?.column_info?.find((c) => c.name === name)
  return fromBackend ?? {
    name,
    type: dataset?.metadata?.data_types?.[name] ?? 'string',
    missing_count: dataset?.metadata?.missing_values?.[name] ?? 0,
    unique_count: undefined,
    sample_values: [],
  }
}

function isNumeric(info: DiscoveryColumn, dataset: DiscoveryDataset | null | undefined, name: string): boolean {
  return info.type === 'numeric' || info.type === 'number' || dataset?.metadata?.data_types?.[name] === 'numeric'
}

function missingCount(info: DiscoveryColumn, dataset: DiscoveryDataset | null | undefined, name: string): number {
  return Number(info.missing_count ?? info.missing ?? dataset?.metadata?.missing_values?.[name] ?? 0) || 0
}

function rowCount(dataset: DiscoveryDataset | null | undefined): number {
  return Number(dataset?.metadata?.row_count ?? 0) || 0
}

function uniqueCount(info: DiscoveryColumn, fallback: number): number {
  return Number(info.unique_count ?? fallback) || 0
}

function isBinary(info: DiscoveryColumn, numeric: boolean): boolean {
  if (info.unique_count === 2) return true
  const samples = info.sample_values ?? []
  const top = info.top_values?.map((t) => t.value ?? '') ?? []
  const values = [...samples, ...top].map((v) => String(v).trim().toLowerCase())
  if (numeric) return values.some((v) => v === '0') && values.some((v) => v === '1')
  return info.unique_count === 2
}

export function capabilityFor(value: string | undefined, problemType: MlProblemType): Capability | undefined {
  return ML_CAPABILITIES.find((c) => c.value === value && c.problemTypes.includes(problemType))
}

export function capabilitiesFor(problemType: MlProblemType): Capability[] {
  return ML_CAPABILITIES.filter((c) => c.problemTypes.includes(problemType))
}

export function recommendProblemType(dataset: DiscoveryDataset | null | undefined, target: string | undefined, objective?: string): { problemType: MlProblemType; why: string } {
  const obj = (objective ?? '').toLowerCase()
  if (CLASSIFICATION_WORDS.some((w) => obj.includes(w))) return { problemType: 'classification', why: 'Objective wording asks for a category/likelihood/label.' }
  if (NUMERIC_REGRESSION_WORDS.some((w) => obj.includes(w)) && !CLASSIFICATION_WORDS.some((w) => obj.includes(w))) return { problemType: 'regression', why: 'Objective wording asks for a numeric amount, count, value, or time.' }
  if (!target) return { problemType: 'classification', why: 'No target selected yet; choose target to confirm.' }
  const info = columnInfo(dataset, target)
  const numeric = isNumeric(info, dataset, target)
  const binary = isBinary(info, numeric)
  if (binary) return { problemType: 'classification', why: `Target '${target}' has two outcomes; predict a category.` }
  if (numeric) return { problemType: 'regression', why: `Target '${target}' is numeric; predict a number unless you intentionally group it.` }
  return { problemType: 'classification', why: `Target '${target}' is categorical; predict a label.` }
}

export function recommendAlgorithm(problemType: MlProblemType, featureCount: number, binary = false): { algorithm: string; why: string } {
  if (problemType === 'classification' && binary && featureCount <= 8) return { algorithm: 'logistic_regression', why: 'Binary target + manageable inputs; simple signed-coefficient baseline. Not guaranteed best.' }
  return { algorithm: 'random_forest', why: 'Robust default for mixed/nonlinear data; native feature importance; not guaranteed best.' }
}

function supportedFeatureColumns(dataset: DiscoveryDataset | null | undefined, target?: string): string[] {
  return columnNames(dataset).filter((name) => name && name !== target && !isIdLikeColumnName(name)).filter((name) => {
    const info = columnInfo(dataset, name)
    const rows = rowCount(dataset)
    const missing = missingCount(info, dataset, name)
    const unique = uniqueCount(info, Number.POSITIVE_INFINITY)
    if (unique === 1) return false
    if (rows > 0 && missing >= rows) return false
    if (rows > 0 && missing / rows > 0.5) return false
    return true
  })
}

function relevantFeatures(features: string[], objective: string, target?: string): string[] {
  const obj = objective.toLowerCase()
  const ranked = [...features].sort((a, b) => {
    const aHit = obj.includes(a.toLowerCase()) ? -1 : 0
    const bHit = obj.includes(b.toLowerCase()) ? -1 : 0
    return aHit - bHit
  })
  return ranked.filter((f) => f !== target)
}

export function scoreTargetCandidate(dataset: DiscoveryDataset | null | undefined, target: string): TargetCandidate {
  const names = columnNames(dataset)
  const info = columnInfo(dataset, target)
  const rows = rowCount(dataset)
  const numeric = isNumeric(info, dataset, target)
  const missing = missingCount(info, dataset, target)
  const unique = uniqueCount(info, rows > 0 ? rows : 0)
  const reasons: string[] = []
  let score = 50
  let suitable = true
  let notRecommendedReason: string | undefined

  if (!names.includes(target)) { suitable = false; notRecommendedReason = 'Column not found in dataset.' }
  if (isIdLikeColumnName(target)) { suitable = false; score -= 35; notRecommendedReason = 'ID-like column; likely not a business target.'; reasons.push('ID-like name') }
  if (unique === 1) { suitable = false; score -= 35; notRecommendedReason = 'Constant column; no outcome variation.'; reasons.push('constant') }
  if (rows > 0 && missing >= rows) { suitable = false; score -= 40; notRecommendedReason = 'All target values missing.'; reasons.push('all missing') }
  else if (rows > 0 && missing / rows > 0.3) { score -= 15; reasons.push('many missing values') }
  if (unique === 0) { suitable = false; score -= 35; notRecommendedReason = 'No usable target values.' }
  if (rows > 0 && unique === rows && !numeric) { suitable = false; score -= 30; notRecommendedReason = 'Every value is unique; likely identifier, not a reliable target.'; reasons.push('unique per row') }
  if (rows > 0 && unique === rows && numeric) { score -= 10; reasons.push('many unique numeric values; verify regression target') }

  const recommendation = recommendProblemType(dataset, target)
  if (/units?|sold|sales|revenue|churn|late|risk|suspicious|outcome|target|demand|price|amount|category|label/i.test(target)) { score += 10; reasons.push('business-outcome-like name') }
  if (numeric) { score += 8; reasons.push('numeric target') } else { score += 5; reasons.push('categorical target') }
  if (isBinary(info, numeric)) { score += 8; reasons.push('two outcomes') }
  const supporting = supportedFeatureColumns(dataset, target)
  if (supporting.length === 0) { suitable = false; score -= 30; notRecommendedReason = 'No usable supporting feature columns.'; reasons.push('no supporting features') } else { score += Math.min(12, supporting.length * 2); reasons.push(`${supporting.length} possible feature(s)`) }

  return { column: target, type: numeric ? 'numeric' : 'categorical', score, suitable, problemType: recommendation.problemType, reasons, notRecommendedReason, missingCount: missing, uniqueCount: unique }
}

export function suggestBusinessQuestions(dataset: DiscoveryDataset | null | undefined, objective = ''): SuggestedQuestion[] {
  const suggestions: SuggestedQuestion[] = []
  const columns = columnNames(dataset)
  if (columns.length === 0) {
    return [{ id: 'no-schema', kind: 'unsupported', title: 'No usable schema yet', objective, whyUseful: 'Dataset inspection has no columns.', limitations: ['Upload/inspect a valid dataset first.'], missingInfo: ['Columns and rows'] }]
  }

  const candidates = columns.map((c) => scoreTargetCandidate(dataset, c)).filter((c) => c.suitable).sort((a, b) => b.score - a.score)
  const max = Math.min(4, candidates.length)
  for (let i = 0; i < max; i++) {
    const candidate = candidates[i]
    const info = columnInfo(dataset, candidate.column)
    const features = relevantFeatures(supportedFeatureColumns(dataset, candidate.column), objective || candidate.column, candidate.column).slice(0, 12)
    const binary = isBinary(info, candidate.type === 'numeric')
    const problemType = recommendProblemType(dataset, candidate.column, objective || candidate.column)
    const algorithm = recommendAlgorithm(problemType.problemType, features.length, binary)
    const kind = features.length > 0 ? 'prediction' : 'needs_data'
    const title = problemType.problemType === 'regression'
      ? `Estimate ${candidate.column}`
      : `Predict ${candidate.column}`
    const featureReasons = Object.fromEntries(features.map((f) => [f, relevantFeatureReason(f, objective, candidate.column)]))
    const limitations = limitationsFor(dataset, candidate, features)
    suggestions.push({
      id: `predict-${candidate.column}`,
      kind,
      title,
      objective: problemType.problemType === 'regression'
        ? `What numeric value is likely for ${candidate.column}, given available conditions?`
        : `Which ${candidate.type === 'categorical' ? 'category/outcome' : 'class'} is likely for ${candidate.column}, given available conditions?`,
      whyUseful: `Uses actual column '${candidate.column}'. ${candidate.reasons.join('; ')}. Prediction only; not causation.`,
      target: candidate.column,
      problemType: problemType.problemType,
      problemTypeWhy: problemType.why,
      features,
      featureReasons,
      excluded: columns.filter((c) => c !== candidate.column && !features.includes(c)),
      algorithm: algorithm.algorithm,
      algorithmWhy: algorithm.why,
      expectedOutput: 'Trained model + held-out evaluation + explainability where supported + prediction on new records. Not guaranteed; not actual training until confirmed.',
      businessAction: problemType.problemType === 'regression'
        ? (/units?|sold|demand/i.test(candidate.column)
          ? 'Use estimated demand as one input when planning inventory and replenishment; prediction alone does not determine quantity to purchase; not guaranteed.'
          : 'Use the estimate as one input to planning; verify business constraints before acting; not guaranteed.')
        : 'Use predicted category to prioritize; verify before acting. Prediction alone does not determine business decision; not guaranteed.',
      limitations,
      suggestedConfig: { target: candidate.column, problem_type: problemType.problemType, features, algorithm: algorithm.algorithm },
    })
  }

  suggestions.push({
    id: 'exploratory-patterns',
    kind: 'exploratory',
    title: 'Explore patterns without training a model',
    objective: 'Summarize, compare segments, review trends, inspect relationships, or identify data-quality patterns.',
    whyUseful: 'Useful when you do not yet have a clear prediction target or want descriptive analytics.',
    limitations: ['Exploratory analysis is not model training; no prediction is guaranteed; no causation inferred.'],
    missingInfo: [],
    suggestedConfig: { kind: 'exploratory', reports: true },
  })

  return suggestions
}

function relevantFeatureReason(feature: string, objective: string, target: string): string {
  if (objective.toLowerCase().includes(feature.toLowerCase())) return `Name matches objective/context; available before predicting ${target}.`
  return `Relevant available input; not target, not ID-like, not constant/all-missing; helps explain variation in ${target}.`
}

function limitationsFor(dataset: DiscoveryDataset | null | undefined, target: TargetCandidate, features: string[]): string[] {
  const limits = ['Recommendation is transparent/rule-based, not external AI; user remains in control.', 'Not guaranteed performance; not causation.']
  if ((dataset?.metadata?.row_count ?? 0) < 20) limits.push('Small sample; training/evaluation may be unreliable.')
  if (target.missingCount > 0) limits.push(`Target has ${target.missingCount} missing value(s); rows with missing target are removed.`)
  if (features.length < 2) limits.push('Few supporting features; more relevant data may improve results.')
  if ((dataset?.metadata?.duplicate_rows ?? 0) > 0) limits.push(`${dataset?.metadata?.duplicate_rows} duplicate row(s) detected; review duplicate handling.`)
  if ((dataset?.metadata?.invalid_rows ?? 0) > 0) limits.push('Invalid rows detected; review data quality.')
  return limits
}

export function assessObjective(objective: string, dataset: DiscoveryDataset | null | undefined): SuggestedQuestion {
  const obj = objective.trim()
  const lower = obj.toLowerCase()
  const columns = columnNames(dataset)
  if (!obj) return { id: 'empty-objective', kind: 'unsupported', title: 'Enter an objective', objective: obj, whyUseful: 'A business objective is required to assess feasibility.', limitations: ['No objective entered.'], missingInfo: ['Business objective'] }

  if (UNSUPPORTED_WORDS.some((w) => lower.includes(w))) {
    return { id: 'unsupported-objective', kind: 'unsupported', title: 'Objective may not be supported', objective: obj, whyUseful: 'Current supported ML cannot prove causation, guarantee outcomes, or use external data not in the dataset.', limitations: ['Unsupported/causation/external-data objective.'], missingInfo: ['Clear supported prediction target or exploratory analysis'], suggestedConfig: { kind: 'unsupported' } }
  }

  if (EXPLORATORY_WORDS.some((w) => lower.includes(w)) && !lower.includes('predict')) {
    return { id: 'custom-exploratory', kind: 'exploratory', title: 'Exploratory analysis, not model training', objective: obj, whyUseful: 'Dataset can be summarized/compared/explored; no prediction target required.', limitations: ['Descriptive analytics only; no causation; not model training.'], missingInfo: [], suggestedConfig: { kind: 'exploratory' } }
  }

  const mentionedTarget = columns.filter((c) => lower.includes(c.toLowerCase())).sort((a, b) => lower.indexOf(a.toLowerCase()) - lower.indexOf(b.toLowerCase()))[0]
  const generated = suggestBusinessQuestions(dataset, obj).filter((s) => s.kind === 'prediction')
  const candidate = mentionedTarget ? scoreTargetCandidate(dataset, mentionedTarget) : generated[0] ? scoreTargetCandidate(dataset, generated[0].target ?? '') : undefined
  if (!candidate || !candidate.suitable || !candidate.column) {
    return { id: 'custom-needs-data', kind: 'needs_data', title: 'Objective needs more data or a clearer target', objective: obj, whyUseful: 'Could not verify a plausible target + supporting features in this dataset.', target: mentionedTarget, limitations: ['Do not recommend prediction without required target/supporting information.'], missingInfo: ['Clear target column present in dataset', 'At least one usable supporting feature', 'Sufficient non-missing history'], suggestedConfig: { kind: 'needs_data' } }
  }

  const features = relevantFeatures(supportedFeatureColumns(dataset, candidate.column), obj, candidate.column).slice(0, 12)
  const problemType = recommendProblemType(dataset, candidate.column, obj)
  const info = columnInfo(dataset, candidate.column)
  const algorithm = recommendAlgorithm(problemType.problemType, features.length, isBinary(info, candidate.type === 'numeric'))
  const kind: SuggestionKind = features.length > 0 ? 'prediction' : 'needs_data'
  return {
    id: 'custom-objective',
    kind,
    title: kind === 'prediction' ? `Custom objective: predict ${candidate.column}` : 'Custom objective needs more data',
    objective: obj,
    whyUseful: 'Rule-based assessment matched wording + schema; user can review/modify. No external AI.',
    target: candidate.column,
    problemType: problemType.problemType,
    problemTypeWhy: problemType.why,
    features,
    featureReasons: Object.fromEntries(features.map((f) => [f, relevantFeatureReason(f, obj, candidate.column)])),
    excluded: columns.filter((c) => c !== candidate.column && !features.includes(c)),
    algorithm: algorithm.algorithm,
    algorithmWhy: algorithm.why,
    expectedOutput: 'Trained model + evaluation + explainability + predictions after confirmation; not guarantee.',
    businessAction: 'Review suggested configuration; adjust before draft/confirm.',
    limitations: kind === 'prediction' ? limitationsFor(dataset, candidate, features) : ['Need usable supporting features.'],
    missingInfo: kind === 'prediction' ? [] : ['Supporting feature columns'],
    suggestedConfig: { target: candidate.column, problem_type: problemType.problemType, features, algorithm: algorithm.algorithm },
  }
}
