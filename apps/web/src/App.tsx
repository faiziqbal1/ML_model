import { useCallback, useEffect, useMemo, useRef, useState, type FormEvent } from 'react'
import { useLocation, useNavigate } from 'react-router-dom'

import AnnouncementsManage, { AnnouncementsPanel } from './AnnouncementsManage'
import BusinessQuestionDiscovery from './BusinessQuestionDiscovery'
import Dashboard from './Dashboard'
import DatasetDeletionDialog from './DatasetDeletionDialog'
import ConfirmationDialog from './ConfirmationDialog'
import DatasetInfoStrip from './DatasetInfoStrip'
import DatasetInspection from './DatasetInspection'
import HelpCenter from './HelpCenter'
import InfoHint from './InfoHint'
import MLLearningTour from './MLLearningTour'
import ModelEvaluation, { type ModelEvaluationData } from './ModelEvaluation'
import ModelHistory from './ModelHistory'
import type { ModelExplainabilityData } from './ModelExplainability'
import NotificationCentre from './NotificationCentre'
import NotificationsManage from './NotificationsManage'
import PredictionHistory from './PredictionHistory'
import PredictionDetail from './PredictionDetail'
import ProcessOverview from './ProcessOverview'
import ReportsWorkspace from './ReportsWorkspace'
import { ML_CAPABILITIES, type SuggestedQuestion } from './suggestions'
import RoleEditor from './RoleEditor'
import TrainingJobsWorkspace from './TrainingJobsWorkspace'
import TrainingPreview from './TrainingPreview'


const API_URL = import.meta.env.VITE_API_URL ?? 'http://127.0.0.1:8000/api'
const inputClass =
  'mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-slate-100 outline-none focus:border-cyan-400'
const buttonClass =
  'rounded-lg bg-cyan-500 px-4 py-2 text-sm font-semibold text-slate-950 transition hover:bg-cyan-300 disabled:cursor-not-allowed disabled:opacity-50'

const estimators = {
  regression: ML_CAPABILITIES.filter((capability) => capability.problemTypes.includes('regression')).map((capability) => ({ value: capability.value, label: capability.label })),
  classification: ML_CAPABILITIES.filter((capability) => capability.problemTypes.includes('classification')).map((capability) => ({ value: capability.value, label: capability.label })),
}

const estimatorLabels = Object.fromEntries(
  [...estimators.regression, ...estimators.classification].map(({ value, label }) => [value, label]),
)
function isIdLikeColumn(column: string): boolean {
  const normalized = column.toLowerCase().replace(/[^a-z0-9]+/g, '')
  return normalized === 'id' || normalized.endsWith('id') || normalized === 'uuid' || normalized.endsWith('uuid') || normalized.includes('identifier') || normalized === 'index' || normalized.endsWith('index') || normalized === 'key' || normalized.endsWith('key')
}

type PreparationConfig = {
  duplicate_handling: 'keep' | 'remove_duplicates'
  missing: Record<string, string>
  type_overrides: Record<string, 'numeric' | 'categorical'>
}
export type DatasetUsage = {
  training_jobs?: number
  trained_models?: number
  prediction_activity?: number
  predictions?: number
  reports?: number
  has_training?: boolean
  has_trained_model?: boolean
  has_prediction_activity?: boolean
  has_report?: boolean
  protected?: boolean
  status?: string
}
type PreparationPreview = {
  valid?: boolean
  errors?: string[]
  warnings?: string[]
  original_row_count?: number
  resulting_row_count?: number
  duplicate_rows?: number
  duplicate_rows_removed?: number
  duplicate_rows_detected?: number
  missing_values_handled?: number
  missing_values_remaining?: number
  missing_target_removed?: number
  missing_rows_removed?: number
  missing_values_removed?: number
  rows_removed?: number
  features?: string[]
  excluded_columns?: string[]
  type_overrides?: Record<string, string>
  preview_columns?: string[]
  preview_rows?: Array<Record<string, unknown>>
}

function inferredColumnType(dataset: Dataset | undefined, column: string): 'numeric' | 'categorical' {
  const info = dataset?.metadata?.column_info?.find((item) => item.name === column)
  if (info?.type === 'numeric') return 'numeric'
  return dataset?.metadata?.data_types?.[column] === 'numeric' ? 'numeric' : 'categorical'
}

type User = {
  id: number
  name: string
  email: string
  email_verified_at?: string | null
  can_create_organization?: boolean
}
type Organization = {
  id: string
  name: string
  slug: string
  role: string
  status: string
  registration_policy: string
  logo_url: string | null
  description: string | null
  industry: string | null
  contact_email: string | null
  phone: string | null
  address: string | null
  timezone: string
  created_at: string
  settings?: { announcements_enabled?: boolean; notifications_enabled?: boolean } | null
}
export type WorkspacePage =
  | 'dashboard' | 'notifications' | 'announcements'
  | 'company' | 'settings' | 'users' | 'permissions' | 'users-invitations'
  | 'announcements-manage' | 'notifications-manage'
  | 'process-overview' | 'predictions' | 'prediction-history' | 'models'
  | 'reports' | 'help' | 'training-jobs'
type CompanyMember = {
  id: string
  user_id: number
  name: string
  email: string
  role: string
  status: string
  membership_status?: string
  joined_at: string | null
}
type OrganizationInvitation = {
  id: string
  organization_id?: string
  organization_name?: string
  email: string
  role: string
  status: string
  expires_at: string
}
type CompanyPermissions = {
  current_role: string
  current_permissions: string[]
  roles: Array<{ role: string; permissions: string[]; id?: string; is_system?: boolean }>
  permission_keys?: string[]
  permission_modules?: Record<string, string[]>
}
const workspacePages: Array<{ id: WorkspacePage; label: string; permission?: string }> = [
  { id: 'dashboard', label: 'Dashboard' },
  { id: 'notifications', label: 'Notifications' },
  { id: 'announcements', label: 'Announcements' }, // legacy view (not in nav); rendered if reached
  { id: 'company', label: 'Company Profile', permission: 'view_company_profile' },
  { id: 'settings', label: 'Company Settings', permission: 'manage_company_settings' },
  { id: 'users', label: 'Users', permission: 'view_users' },
  { id: 'permissions', label: 'Roles & Permissions', permission: 'assign_roles' },
  { id: 'users-invitations', label: 'Invitations', permission: 'view_users' },
  { id: 'announcements-manage', label: 'Announcements', permission: 'manage_announcements' },
  { id: 'notifications-manage', label: 'Notification Management', permission: 'manage_notifications' },
  { id: 'process-overview', label: 'Overview' },
  { id: 'predictions', label: 'Prediction', permission: 'view_models' },
  { id: 'prediction-history', label: 'Prediction History', permission: 'view_prediction_history' },
  { id: 'models', label: 'Models', permission: 'view_models' },
  { id: 'training-jobs', label: 'Training Jobs', permission: 'view_models' },
  { id: 'reports', label: 'Reports', permission: 'view_reports' },
  { id: 'help', label: 'Learning guide' },
]

type NavGroup = { id: string; label: string; pages: WorkspacePage[]; subgroups?: Array<{ label: string; pages: WorkspacePage[] }> }
const navGroups: NavGroup[] = [
  { id: 'dashboard', label: 'Dashboard', pages: ['dashboard', 'notifications', 'help'] },
  {
    id: 'setup', label: 'Setup', pages: [],
    subgroups: [
      { label: 'Company Master', pages: ['company', 'settings'] },
      { label: 'User Management', pages: ['users', 'permissions', 'users-invitations'] },
      { label: 'General Setup', pages: ['announcements-manage', 'notifications-manage'] },
    ],
  },
  { id: 'process', label: 'Process', pages: ['process-overview', 'predictions', 'prediction-history', 'models', 'training-jobs'] },
  { id: 'reports', label: 'Reports', pages: ['reports'] },
]
type Project = {
  id: string
  organization_id: string
  name: string
  description: string | null
  dataset_count: number
}
type Dataset = {
  id: string
  organization_id: string
  project_id: string | null
  name: string
  status: string
  metadata: {
    row_count?: number
    column_count?: number
    columns?: string[]
    data_types?: Record<string, string>
    column_info?: Array<{ name?: string; type?: string }>
  } | null
  created_at?: string | null
  project?: string | null
  project_name?: string | null
  usage?: DatasetUsage | null
  usage_status?: string
  can_delete?: boolean
  deletion_restricted?: boolean
  deletion_reason?: string | null
}
type TrainingResult = {
  status?: string
  model_id?: string
  estimator?: string
  problem_type?: 'classification' | 'regression'
  metrics?: Record<string, number | null>
  evaluation?: ModelEvaluationData | null
  explainability?: ModelExplainabilityData | null
  feature_importance?: ModelExplainabilityData['feature_importance']
  training_rows?: number | null
  test_rows?: number | null
  message?: string
  source?: string
}
type MlJob = {
  id: string
  status: string
  job_type: string
  model_name: string
  target_column: string | null
  result: TrainingResult | null
  created_at: string
}
type PredictionFeature = { name: string; type: 'number' | 'category' }
export type PredictionModel = {
  id: string
  name: string
  algorithm: string
  problem_type: 'classification' | 'regression'
  target_column: string
  metrics: Record<string, number | null>
  evaluation?: ModelEvaluationData | null
  explainability?: ModelExplainabilityData | null
  feature_importance?: ModelExplainabilityData['feature_importance']
  training_rows?: number | null
  test_rows?: number | null
  trained_at: string | null
  features?: PredictionFeature[]
  supports_probabilities?: boolean
  project_id?: string | null
  dataset_id?: string | null
  project_name?: string | null
  dataset_name?: string | null
}
type PredictionProbability = { class: string | number | boolean | null; probability: number }
type PredictionRow = {
  row: number
  prediction: string | number | boolean | null
  probabilities: PredictionProbability[] | null
  original?: Record<string, string | number | boolean | null>
}
type PredictionRun = {
  id: string
  name: string
  model_id: string
  model_name: string | null
  input_filename: string
  row_count: number | null
  status: string
  error_message: string | null
  created_at: string
  completed_at: string | null
  organization_id?: string
  ml_job_id?: string | null
  training_job_id?: string | null
  dataset_id?: string | null
  dataset_name?: string | null
  model_type?: string | null
  algorithm?: string | null
  problem_type?: string | null
  prediction_type?: string | null
  target_column?: string | null
  project_id?: string | null
  project_name?: string | null
  total_input_rows?: number | null
  total_rows?: number | null
  successful_rows?: number | null
  failed_rows?: number | null
  started_at?: string | null
  duration_seconds?: number | null
}
type PredictionRunDetails = {
  prediction_run: PredictionRun
  results: {
    predictions: PredictionRow[]
    metadata: {
      algorithm: string
      problem_type: 'classification' | 'regression'
      target_column: string
      feature_schema: PredictionFeature[]
      supports_probabilities: boolean
      model_id?: string
      ignored_columns?: string[]
      input_columns?: string[]
    }
  } | null
}
type ApiError = { message?: string; errors?: Record<string, string[]> }

function parseCsvPreview(text: string, maxRows = 7): string[][] {
  const rows: string[][] = []
  let row: string[] = []
  let field = ''
  let quoted = false
  const source = text.replace(/^\uFEFF/, '')

  for (let index = 0; index < source.length && rows.length < maxRows; index += 1) {
    const character = source[index]
    if (quoted) {
      if (character === '"' && source[index + 1] === '"') {
        field += '"'
        index += 1
      } else if (character === '"') {
        quoted = false
      } else {
        field += character
      }
    } else if (character === '"' && field.length === 0) {
      quoted = true
    } else if (character === ',') {
      row.push(field)
      field = ''
    } else if (character === '\n' || character === '\r') {
      if (character === '\r' && source[index + 1] === '\n') index += 1
      row.push(field)
      if (row.some((cell) => cell.length > 0)) rows.push(row)
      row = []
      field = ''
    } else {
      field += character
    }
  }

  if (rows.length < maxRows && (field.length > 0 || row.length > 0)) {
    row.push(field)
    if (row.some((cell) => cell.length > 0)) rows.push(row)
  }
  return rows
}

function displayJobStatus(status: string): string {
  const labels: Record<string, string> = {
    queued: 'Pending',
    pending: 'Pending',
    running: 'Processing',
    processing: 'Processing',
    completed: 'Completed',
    failed: 'Failed',
  }
  return labels[status] ?? status
}

function isWorkspacePage(page: string | null): page is WorkspacePage {
  return workspacePages.some((item) => item.id === page)
}

function NavButton({ id, label, active, onClick }: { id: WorkspacePage; label: string; active: boolean; onClick: (p: WorkspacePage) => void }) {
  return (
    <button
      aria-current={active ? 'page' : undefined}
      className={`shrink-0 rounded-lg px-3 py-2.5 text-left text-sm transition ${active ? 'bg-cyan-400 font-semibold text-slate-950' : 'text-slate-300 hover:bg-slate-800 hover:text-white'}`}
      onClick={() => onClick(id)}
      type="button"
    >
      {label}
    </button>
  )
}

function isCompletedWithResults(job: MlJob): boolean {
  const result = job.result
  const metrics = result?.metrics
  return Boolean(
    job.status === 'completed' &&
      result?.status === 'completed' &&
      result.model_id &&
      result.estimator &&
      result.problem_type &&
      metrics &&
      Object.keys(metrics).length > 0 &&
      Object.values(metrics).every((value) => value === null || Number.isFinite(value)),
  )
}

async function request<T>(
  path: string,
  token: string | null,
  options: RequestInit = {},
): Promise<T> {
  const headers = new Headers(options.headers)
  headers.set('Accept', 'application/json')
  if (token) headers.set('Authorization', `Bearer ${token}`)
  if (options.body && !(options.body instanceof FormData)) {
    headers.set('Content-Type', 'application/json')
  }

  const response = await fetch(`${API_URL}${path}`, { ...options, headers })
  const data = (await response.json().catch(() => ({}))) as T & ApiError

  if (!response.ok) {
    const validationMessage = data.errors ? Object.values(data.errors).flat()[0] : undefined
    throw new Error(validationMessage ?? data.message ?? `Request failed (${response.status})`)
  }

  return data
}

function App() {
  const routerNavigate = useNavigate()
  const location = useLocation()
  const [token, setToken] = useState(() => localStorage.getItem('modelforge_token'))
  const [user, setUser] = useState<User | null>(null)
  const [organizations, setOrganizations] = useState<Organization[]>([])
  const [projects, setProjects] = useState<Project[]>([])
  const [datasets, setDatasets] = useState<Dataset[]>([])
  const [, setJobs] = useState<MlJob[]>([])
  const [predictionModels, setPredictionModels] = useState<PredictionModel[]>([])
  const [selectedModelId, setSelectedModelId] = useState('')
  const [selectedModel, setSelectedModel] = useState<PredictionModel | null>(null)
  const [predictionRuns, setPredictionRuns] = useState<PredictionRun[]>([])
  const [selectedPrediction, setSelectedPrediction] = useState<PredictionRunDetails | null>(null)
  const [modelHistoryModel, setModelHistoryModel] = useState<PredictionModel | null>(null)
  const [predictionFile, setPredictionFile] = useState<File | null>(null)
  const [predictionPreview, setPredictionPreview] = useState<string[][]>([])
  const [predictionFileError, setPredictionFileError] = useState('')
  const [predictionName, setPredictionName] = useState('')
  const [predictionBusy, setPredictionBusy] = useState(false)
  const [predictionDetailBusy, setPredictionDetailBusy] = useState(false)
  const [modelsBusy, setModelsBusy] = useState(false)
  const [predictionHistoryBusy, setPredictionHistoryBusy] = useState(false)
  const [predictionHistoryError, setPredictionHistoryError] = useState('')
  const [predictionHistoryMeta, setPredictionHistoryMeta] = useState({ current_page: 1, last_page: 1, per_page: 50, total: 0 })
  const [predictionHistorySearch, setPredictionHistorySearch] = useState('')
  const [predictionHistoryStatus, setPredictionHistoryStatus] = useState('')
  const [predictionHistoryModelId, setPredictionHistoryModelId] = useState('')
  const [predictionHistoryPage, setPredictionHistoryPage] = useState(1)
  const [exportBusy, setExportBusy] = useState(false)
  const [organizationId, setOrganizationId] = useState('')
  const [workspaceLoaded, setWorkspaceLoaded] = useState(false)
  const [activePage, setActivePage] = useState<WorkspacePage>('dashboard')
  const [members, setMembers] = useState<CompanyMember[]>([])
  const [userModalOpen, setUserModalOpen] = useState(false)
  const [editingMember, setEditingMember] = useState<CompanyMember | null>(null)
  const [datasetPendingDelete, setDatasetPendingDelete] = useState<Dataset | null>(null)
  const [memberDeleteTarget, setMemberDeleteTarget] = useState<CompanyMember | null>(null)
  const [invitationDeleteTarget, setInvitationDeleteTarget] = useState<OrganizationInvitation | null>(null)
  const [datasetDeletionBusy, setDatasetDeletionBusy] = useState(false)
  const [datasetDeletionFeedback, setDatasetDeletionFeedback] = useState('')
  const [organizationInvitations, setOrganizationInvitations] = useState<OrganizationInvitation[]>([])
  const [userInvitations, setUserInvitations] = useState<OrganizationInvitation[]>([])
  const [companyPermissions, setCompanyPermissions] = useState<CompanyPermissions | null>(null)
  const [projectId, setProjectId] = useState('')
  const [datasetId, setDatasetId] = useState('')
  const [targetColumn, setTargetColumn] = useState('')
  const [selectedFeatures, setSelectedFeatures] = useState<string[]>([])
  const [duplicateHandling, setDuplicateHandling] = useState<'keep' | 'remove_duplicates'>('keep')
  const [missingStrategies, setMissingStrategies] = useState<Record<string, string>>({})
  const [typeOverrides, setTypeOverrides] = useState<Record<string, 'numeric' | 'categorical'>>({})
  const [preparationPreview, setPreparationPreview] = useState<PreparationPreview | null>(null)
  const [problemType, setProblemType] = useState<'classification' | 'regression'>('classification')
  const [estimator, setEstimator] = useState('random_forest')
  const [businessObjective, setBusinessObjective] = useState('')
  const [lastSuggestion, setLastSuggestion] = useState<SuggestedQuestion | null>(null)
  const [modelName, setModelName] = useState('baseline-model')
  const [showDraftPreview, setShowDraftPreview] = useState(false)
  const [authMode, setAuthMode] = useState<'login' | 'register'>('login')
  const [busy, setBusy] = useState(false)
  const [trainingBusy, setTrainingBusy] = useState(false)
  const [pendingActions, setPendingActions] = useState<Set<string>>(() => new Set())
  const [openAccordion, setOpenAccordion] = useState<string | null>(null)
  const [openSubgroup, setOpenSubgroup] = useState<string | null>(null)
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')
  const actionLocksRef = useRef(new Set<string>())
  const workspaceLoadRef = useRef<{ token: string; promise: Promise<void> } | null>(null)
  const predictionRequestRef = useRef(0)
  const predictionDetailRequestRef = useRef(0)
  const predictionBusyRef = useRef(false)
  const predictionFileRequestRef = useRef(0)
  const activeWorkspaceRef = useRef({ organizationId, token })
  activeWorkspaceRef.current = { organizationId, token }
  const invitationContextRef = useRef({
    id: new URLSearchParams(window.location.search).get('invitation') ?? '',
    token: new URLSearchParams(window.location.search).get('token') ?? '',
  })

  useEffect(() => {
    if (location.pathname === '/training-jobs' || location.pathname.startsWith('/training-jobs/')) setActivePage('training-jobs')
    if (location.pathname === '/prediction-history') setActivePage('prediction-history')
  }, [location.pathname])

  useEffect(() => {
    if (!notice) return
    const timeout = window.setTimeout(() => setNotice(''), 3500)
    return () => window.clearTimeout(timeout)
  }, [notice])

  useEffect(() => {
    if (!error) return
    const timeout = window.setTimeout(() => setError(''), 4500)
    return () => window.clearTimeout(timeout)
  }, [error])

  const selectedDataset = useMemo(
    () => datasets.find((dataset) => dataset.id === datasetId),
    [datasets, datasetId],
  )
  const availableEstimators = estimators[problemType]

  async function runAction(key: string, action: () => Promise<void>): Promise<void> {
    if (actionLocksRef.current.has(key)) return
    actionLocksRef.current.add(key)
    setPendingActions((current) => new Set(current).add(key))

    try {
      await action()
    } finally {
      actionLocksRef.current.delete(key)
      setPendingActions((current) => {
        const next = new Set(current)
        next.delete(key)
        return next
      })
    }
  }

  const isPending = (key: string) => pendingActions.has(key)

  const loadWorkspace = useCallback((activeToken: string): Promise<void> => {
    const existingLoad = workspaceLoadRef.current
    if (existingLoad?.token === activeToken) return existingLoad.promise

    const loadPromise = (async () => {
      const [organizationData, projectData, datasetData, userData, invitationData] = await Promise.all([
        request<Organization[]>('/organizations', activeToken),
        request<Project[]>('/projects', activeToken),
        request<Dataset[]>('/datasets', activeToken),
        request<User>('/user', activeToken),
        request<OrganizationInvitation[]>('/invitations', activeToken),
      ])

      const organizationKey = `modelforge_organization_${userData.id}`
      const savedOrganizationId = localStorage.getItem(organizationKey)
      const activeOrganization = organizationData.length === 1
        ? organizationData[0]
        : organizationData.find((organization) => organization.id === savedOrganizationId)
      const activeOrganizationId = activeOrganization?.id ?? ''

      if (activeOrganizationId) localStorage.setItem(organizationKey, activeOrganizationId)
      else localStorage.removeItem(organizationKey)

      setOrganizations(organizationData)
      setProjects(projectData)
      setDatasets(datasetData)
      setUser(userData)
      setUserInvitations(invitationData)
      setOrganizationId(activeOrganizationId)
      const savedPage = localStorage.getItem(`modelforge_page_${userData.id}_${activeOrganizationId}`)
      setActivePage(invitationContextRef.current.id ? 'users' : isWorkspacePage(savedPage) ? savedPage : 'dashboard')
      setProjectId((current) =>
        projectData.some((project) => project.id === current && project.organization_id === activeOrganizationId)
          ? current
          : projectData.find((project) => project.organization_id === activeOrganizationId)?.id ?? '',
      )
      setWorkspaceLoaded(true)
    })()

    workspaceLoadRef.current = { token: activeToken, promise: loadPromise }
    void loadPromise.then(
      () => {
        if (workspaceLoadRef.current?.promise === loadPromise) workspaceLoadRef.current = null
      },
      () => {
        if (workspaceLoadRef.current?.promise === loadPromise) workspaceLoadRef.current = null
      },
    )
    return loadPromise
  }, [])

  useEffect(() => {
    if (!token) return

    loadWorkspace(token).catch((requestError: Error) => {
      setError(requestError.message)
      if (requestError.message.includes('Unauthenticated')) {
        localStorage.removeItem('modelforge_token')
        setToken(null)
      }
    })
  }, [loadWorkspace, token])

  useEffect(() => {
    if (!token || !projectId) {
      setJobs([])
      return
    }

    request<MlJob[]>(`/projects/${projectId}/jobs`, token)
      .then(setJobs)
      .catch((requestError: Error) => setError(requestError.message))
  }, [projectId, token])

  useEffect(() => {
    if (!token || !organizationId || (activePage !== 'predictions' && activePage !== 'prediction-history' && activePage !== 'models' && activePage !== 'process-overview')) return

    let active = true
    setModelsBusy(true)
    void (async () => {
      try {
        // Model access (view_models) is independent of optional history access.
        const canViewPredictionHistory = companyPermissions?.current_permissions.includes('view_prediction_history') ?? false
        const canViewModels = companyPermissions?.current_permissions.includes('view_models') ?? false
        const modelData = canViewModels
          ? await request<{ models: PredictionModel[] }>(`/organizations/${organizationId}/models`, token)
          : { models: [] }
        if (!active) return
        setPredictionModels(modelData.models)
        setSelectedModelId((current) =>
          modelData.models.some((model) => model.id === current) ? current : modelData.models[0]?.id ?? '',
        )
        if (canViewPredictionHistory) {
          try {
            const runData = await request<{ prediction_runs: PredictionRun[] }>(`/organizations/${organizationId}/predictions`, token)
            if (active) setPredictionRuns(runData.prediction_runs)
          } catch {
            // History failure must not block legitimate prediction access.
            if (active) setPredictionRuns([])
          }
        } else if (active) {
          setPredictionRuns([])
        }
      } catch (requestError) {
        if (active) setError((requestError as Error).message)
      } finally {
        if (active) setModelsBusy(false)
      }
    })()

    return () => {
      active = false
    }
  }, [activePage, organizationId, token, companyPermissions])

  useEffect(() => {
    if (!token || !organizationId || !selectedModelId || activePage !== 'predictions') {
      setSelectedModel(null)
      return
    }

    let active = true
    request<{ model: PredictionModel }>(
      `/organizations/${organizationId}/models/${selectedModelId}`,
      token,
    )
      .then((response) => {
        if (active) setSelectedModel(response.model)
      })
      .catch((requestError: Error) => {
        if (active) {
          setSelectedModel(null)
          setError(requestError.message)
        }
      })

    return () => {
      active = false
    }
  }, [activePage, organizationId, selectedModelId, token])

  useEffect(() => {
    const columns = selectedDataset?.metadata?.columns ?? []
    setTargetColumn((current) => (columns.includes(current) ? current : columns[0] ?? ''))
  }, [selectedDataset])

  useEffect(() => {
    const activeOrganization = organizations.find((organization) => organization.id === organizationId)
    if (!token || !activeOrganization) {
      setMembers([])
      setOrganizationInvitations([])
      setCompanyPermissions(null)
      return
    }

    let active = true
    setMembers([])
    setOrganizationInvitations([])
    setCompanyPermissions(null)

    async function loadOrganizationAccess() {
      try {
        const [memberData, permissionData] = await Promise.all([
          request<CompanyMember[]>(`/organizations/${organizationId}/users`, token),
          request<CompanyPermissions>(`/organizations/${organizationId}/permissions`, token),
        ])
        if (!active) return

        setMembers(memberData)
        setCompanyPermissions(permissionData)
        if (permissionData.current_permissions.includes('manage_users')) {
          const invitationData = await request<OrganizationInvitation[]>(
            `/organizations/${organizationId}/invitations`,
            token,
          )
          if (active) setOrganizationInvitations(invitationData)
        }
      } catch (requestError) {
        if (active) setError((requestError as Error).message)
      }
    }

    void loadOrganizationAccess()
    return () => {
      active = false
    }
  }, [organizationId, organizations, token])

  useEffect(() => {
    if (!companyPermissions) return
    const currentPage = workspacePages.find((page) => page.id === activePage)
    if (currentPage?.permission && !companyPermissions.current_permissions.includes(currentPage.permission)) {
      setActivePage('dashboard')
      if (user && organizationId) {
        localStorage.setItem(`modelforge_page_${user.id}_${organizationId}`, 'dashboard')
      }
    }
  }, [activePage, companyPermissions, organizationId, user])

  async function submitAuth(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const formData = new FormData(event.currentTarget)
    const payload: Record<string, string> = {
      email: String(formData.get('email') ?? ''),
      password: String(formData.get('password') ?? ''),
    }
    if (authMode === 'register') {
      payload.name = String(formData.get('name') ?? '')
      payload.password_confirmation = String(formData.get('password_confirmation') ?? '')
    }

    setError('')
    return runAction('auth', async () => {
      setBusy(true)
      try {
        const result = await request<{ token: string; user: User }>(
          `/${authMode === 'register' ? 'register' : 'login'}`,
          null,
          { method: 'POST', body: JSON.stringify(payload) },
        )
        localStorage.setItem('modelforge_token', result.token)
        setWorkspaceLoaded(false)
        setToken(result.token)
        setUser(result.user)
        setNotice(`Welcome${result.user.name ? `, ${result.user.name}` : ''}.`)
      } catch (requestError) {
        setError((requestError as Error).message)
      } finally {
        setBusy(false)
      }
    })
  }

  async function submitOrganization(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (!token) return
    setError('')
    const form = event.currentTarget
    const formData = new FormData(form)
    return runAction('organization-create', async () => {
      setBusy(true)
      try {
        await request('/organizations', token, {
          method: 'POST',
          body: JSON.stringify({ name: formData.get('name') }),
        })
        form.reset()
        await loadWorkspace(token)
        setNotice('Organization created.')
      } catch (requestError) {
        setError((requestError as Error).message)
      } finally {
        setBusy(false)
      }
    })
  }

  async function resendVerification() {
    if (!token) return
    return runAction('verification-resend', async () => {
      try {
        const result = await request<{ message: string }>('/email/verification-notification', token, { method: 'POST' })
        setNotice(result.message)
        setError('')
      } catch (requestError) {
        setError((requestError as Error).message)
      }
    })
  }

  async function submitCompanyProfile(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (!token || !organizationId) return
    setError('')
    const formData = new FormData(event.currentTarget)
    const payload = Object.fromEntries(
      ['name', 'logo_url', 'description', 'industry', 'contact_email', 'phone', 'address', 'timezone']
        .map((field) => [field, String(formData.get(field) ?? '').trim()]),
    )

    return runAction('company-profile-save', async () => {
      try {
        const result = await request<{ organization: Organization }>(`/organizations/${organizationId}`, token, {
          method: 'PATCH',
          body: JSON.stringify(payload),
        })
        setOrganizations((current) => current.map((organization) =>
          organization.id === organizationId ? result.organization : organization,
        ))
        setNotice('Company profile updated.')
      } catch (requestError) {
        setError((requestError as Error).message)
      }
    })
  }

  async function submitCompanySettings(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (!token || !organizationId) return
    const formData = new FormData(event.currentTarget)

    return runAction('company-settings-save', async () => {
      try {
        const result = await request<{ message: string; registration_policy: string }>(
          `/organizations/${organizationId}/settings`,
          token,
          {
            method: 'PATCH',
            body: JSON.stringify({
              registration_policy: formData.get('registration_policy'),
              announcements_enabled: formData.get('announcements_enabled') === 'on',
              notifications_enabled: formData.get('notifications_enabled') === 'on',
            }),
          },
        )
        setOrganizations((current) => current.map((organization) =>
          organization.id === organizationId
            ? { ...organization, registration_policy: result.registration_policy }
            : organization,
        ))
        setNotice(result.message)
        setError('')
      } catch (requestError) {
        setError((requestError as Error).message)
      }
    })
  }

  async function refreshPermissions() {
    if (!token || !organizationId) return
    const p = await request<CompanyPermissions>(`/organizations/${organizationId}/permissions`, token)
    setCompanyPermissions(p)
  }

  async function submitCreateUser(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (!token || !organizationId) return
    const form = event.currentTarget
    const formData = new FormData(form)
    setError('')
    return runAction('user-create', async () => {
      try {
        await request(`/organizations/${organizationId}/users`, token, {
          method: 'POST',
          body: JSON.stringify({ name: formData.get('name'), email: formData.get('email'), password: formData.get('password'), role: formData.get('role') ?? 'organization_member', status: formData.get('status') ?? 'active' }),
        })
        form.reset()
        const [m, p] = await Promise.all([
          request<CompanyMember[]>(`/organizations/${organizationId}/users`, token),
          request<CompanyPermissions>(`/organizations/${organizationId}/permissions`, token),
        ])
        setMembers(m); setCompanyPermissions(p)
        setUserModalOpen(false); setEditingMember(null)
        setNotice('User created.')
      } catch (e) { setError((e as Error).message) }
    })
  }

  async function submitEditUser(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (!token || !organizationId || !editingMember) return
    const member = editingMember
    const formData = new FormData(event.currentTarget)
    setError('')
    return runAction(`user-edit:${member.id}`, async () => {
      try {
        await request(`/organizations/${organizationId}/users/${member.user_id}`, token, {
          method: 'PATCH',
          body: JSON.stringify({ name: formData.get('name'), email: formData.get('email'), status: formData.get('status') ?? 'active' }),
        })
        const nextRole = String(formData.get('role') ?? member.role)
        if (nextRole !== member.role) await updateMemberRole(member, nextRole)
        const m = await request<CompanyMember[]>(`/organizations/${organizationId}/users`, token)
        setMembers(m)
        setUserModalOpen(false); setEditingMember(null)
        setNotice('User updated.')
      } catch (e) { setError((e as Error).message) }
    })
  }

  async function submitInvitation(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (!token || !organizationId) return
    setError('')
    const form = event.currentTarget
    const formData = new FormData(form)

    return runAction('invitation-send', async () => {
      try {
        await request(`/organizations/${organizationId}/invitations`, token, {
          method: 'POST',
          body: JSON.stringify({
            email: formData.get('email'),
            role: formData.get('role'),
          }),
        })
        const updatedInvitations = await request<OrganizationInvitation[]>(
          `/organizations/${organizationId}/invitations`,
          token,
        )
        setOrganizationInvitations(updatedInvitations)
        form.reset()
        setNotice('Invitation sent.')
      } catch (requestError) {
        setError((requestError as Error).message)
      }
    })
  }

  async function updateMemberRole(member: CompanyMember, role: string) {
    if (!token || !organizationId) return
    setError('')
    return runAction(`member-role:${member.id}`, async () => {
      try {
        await request(`/organizations/${organizationId}/memberships/${member.id}`, token, {
          method: 'PATCH',
          body: JSON.stringify({ role }),
        })
        if (role === 'organization_owner') {
          await loadWorkspace(token)
        } else {
          setMembers((current) => current.map((item) => item.id === member.id ? { ...item, role } : item))
        }
        setNotice(`Updated ${member.name}'s role.`)
      } catch (requestError) {
        setError((requestError as Error).message)
      }
    })
  }

  async function revokeMember(member: CompanyMember) {
    if (!token || !organizationId) return
    setError('')
    return runAction(`member-revoke:${member.id}`, async () => {
      try {
        await request(`/organizations/${organizationId}/memberships/${member.id}`, token, { method: 'DELETE' })
        setMembers((current) => current.map((item) => item.id === member.id ? { ...item, membership_status: 'revoked' } : item))
        setNotice(`${member.name}'s access was revoked.`)
        setMemberDeleteTarget(null)
      } catch (requestError) {
        setError((requestError as Error).message)
      }
    })
  }

  async function revokeInvitation(invitation: OrganizationInvitation) {
    if (!token || !organizationId) return
    setError('')
    return runAction(`invitation-revoke:${invitation.id}`, async () => {
      try {
        await request(`/organizations/${organizationId}/invitations/${invitation.id}`, token, { method: 'DELETE' })
        setOrganizationInvitations((current) => current.filter((item) => item.id !== invitation.id))
        setNotice('Invitation revoked.')
        setInvitationDeleteTarget(null)
      } catch (requestError) {
        setError((requestError as Error).message)
      }
    })
  }

  async function respondToInvitation(invitation: OrganizationInvitation, action: 'accept' | 'reject') {
    const invitationToken = invitationContextRef.current.token
    if (!token || !invitationToken || invitationContextRef.current.id !== invitation.id) {
      setError('Open the secure invitation link from your email to respond.')
      return
    }

    setError('')
    return runAction(`invitation-response:${invitation.id}`, async () => {
      try {
        const result = await request<{ message: string }>(`/invitations/${invitation.id}/${action}`, token, {
          method: 'POST',
          body: JSON.stringify({ token: invitationToken }),
        })
        invitationContextRef.current = { id: '', token: '' }
        const currentUrl = new URL(window.location.href)
        currentUrl.searchParams.delete('invitation')
        currentUrl.searchParams.delete('token')
        window.history.replaceState({}, '', `${currentUrl.pathname}${currentUrl.search}${currentUrl.hash}`)
        setNotice(result.message)
        await loadWorkspace(token)
      } catch (requestError) {
        setError((requestError as Error).message)
      }
    })
  }

  function navigateWorkspace(page: WorkspacePage) {
    const selectedPage = workspacePages.find((item) => item.id === page)
    if (selectedPage?.permission && !hasPermission(selectedPage.permission)) return
    setActivePage(page)
    if (page === 'training-jobs') {
      routerNavigate('/training-jobs')
    } else if (location.pathname.startsWith('/training-jobs')) {
      routerNavigate('/')
    }
    if (user && organizationId) {
      localStorage.setItem(`modelforge_page_${user.id}_${organizationId}`, page)
    }
  }

  async function submitProject(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (!token || !organizationId) return
    setError('')
    const form = event.currentTarget
    const formData = new FormData(form)
    return runAction('project-create', async () => {
      try {
        await request('/projects', token, {
          method: 'POST',
          body: JSON.stringify({
            organization_id: organizationId,
            name: formData.get('name'),
            description: formData.get('description'),
          }),
        })
        form.reset()
        await loadWorkspace(token)
        setNotice('Project created.')
      } catch (requestError) {
        setError((requestError as Error).message)
      }
    })
  }

  async function submitDataset(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (!token || !organizationId) return
    setError('')
    const form = event.currentTarget
    const formData = new FormData(form)
    formData.set('organization_id', organizationId)
    if (projectId) formData.set('project_id', projectId)

    return runAction('dataset-upload', async () => {
      try {
        await request('/datasets', token, { method: 'POST', body: formData })
        form.reset()
        await loadWorkspace(token)
        setNotice('Dataset uploaded and analyzed.')
      } catch (requestError) {
        setError((requestError as Error).message)
      }
    })
  }

  async function deleteDataset(dataset: Dataset) {
    if (!token || !organizationId || dataset.organization_id !== organizationId || !hasPermission('delete_datasets')) {
      setDatasetDeletionFeedback('You are not authorized to delete this dataset.')
      return
    }
    setDatasetDeletionBusy(true)
    setDatasetDeletionFeedback('')
    return runAction(`dataset-delete:${dataset.id}`, async () => {
      try {
        const result = await request<{ message?: string; file_cleanup?: boolean }>(`/organizations/${organizationId}/datasets/${dataset.id}`, token, { method: 'DELETE' })
        await loadWorkspace(token)
        if (datasetId === dataset.id) {
          setDatasetId('')
          setTargetColumn('')
          setSelectedFeatures([])
          setPreparationPreview(null)
          setShowDraftPreview(false)
        }
        setDatasetPendingDelete(null)
        setDatasetDeletionFeedback(result.message ?? 'Dataset deleted.')
        setNotice(result.message ?? 'Dataset deleted.')
      } catch (requestError) {
        setDatasetDeletionFeedback((requestError as Error).message)
        // Keep modal open and reload because dependencies may have changed server-side.
        await loadWorkspace(token).catch(() => undefined)
      } finally {
        setDatasetDeletionBusy(false)
      }
    })
  }

  function currentPreparation(): PreparationConfig {
    return { duplicate_handling: duplicateHandling, missing: missingStrategies, type_overrides: typeOverrides }
  }

  async function refreshPreparationPreview(): Promise<PreparationPreview | null> {
    if (!token || !projectId || !datasetId || !targetColumn) return null
    const selectedFeatureList = (selectedDataset?.metadata?.columns ?? []).filter((column) => column !== targetColumn && selectedFeatures.includes(column))
    if (selectedFeatureList.length === 0) return null
    try {
      const preview = await request<PreparationPreview>(`/projects/${projectId}/prepare`, token, {
        method: 'POST',
        body: JSON.stringify({ dataset_id: datasetId, target_column: targetColumn, algorithm: problemType, features: selectedFeatureList, preparation: currentPreparation() }),
      })
      setPreparationPreview(preview)
      return preview
    } catch (requestError) {
      const preview = { valid: false, errors: [(requestError as Error).message], warnings: [] }
      setPreparationPreview(preview)
      return preview
    }
  }

  function selectedFeatureListForTraining(): string[] {
    return (selectedDataset?.metadata?.columns ?? []).filter((column) => column !== targetColumn && selectedFeatures.includes(column))
  }

  async function submitTraining(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (!token || !projectId || !datasetId || trainingBusy || isPending('training-preview') || isPending('training-submit')) return
    const selectedFeatureList = selectedFeatureListForTraining()
    const targetValid = Boolean(targetColumn) && (selectedDataset?.metadata?.columns ?? []).includes(targetColumn)
    if (!targetValid || selectedFeatureList.length === 0) {
      setError('Select one valid target column and at least one feature column.')
      return
    }
    setError('')
    setNotice('')
    return runAction('training-preview', async () => {
      setTrainingBusy(true)
      try {
        const preview = await refreshPreparationPreview()
        if (!preview?.valid) {
          setError((preview?.errors ?? ['Preparation failed.']).join(' '))
          setShowDraftPreview(false)
          return
        }
        setShowDraftPreview(true)
      } catch (requestError) {
        setError((requestError as Error).message)
        setShowDraftPreview(false)
      } finally {
        setTrainingBusy(false)
      }
    })
  }

  async function submitTrainingJob() {
    if (!token || !projectId || !datasetId || trainingBusy || isPending('training-submit')) return
    const selectedFeatureList = selectedFeatureListForTraining()
    const targetValid = Boolean(targetColumn) && (selectedDataset?.metadata?.columns ?? []).includes(targetColumn)
    if (!targetValid || selectedFeatureList.length === 0) {
      setError('Select one valid target column and at least one feature column.')
      return
    }
    setError('')
    setNotice('')
    return runAction('training-submit', async () => {
      setTrainingBusy(true)
      try {
        const preview = await refreshPreparationPreview()
        if (!preview?.valid) {
          setError((preview?.errors ?? ['Preparation failed.']).join(' '))
          return
        }
        const problemTypeWhy = lastSuggestion?.problemTypeWhy ?? `Based on objective + target '${targetColumn}'; user can override.`
        const algorithmWhy = lastSuggestion?.algorithmWhy ?? 'Compatible algorithm; not guaranteed best.'
        const submission = await request<{ job: MlJob }>(`/projects/${projectId}/train`, token, {
          method: 'POST',
          body: JSON.stringify({
            dataset_id: datasetId,
            model_name: modelName,
            target_column: targetColumn,
            algorithm: problemType,
            params: {
              estimator,
              features: selectedFeatureList,
              preparation: currentPreparation(),
              business_objective: businessObjective || null,
              problem_type_reason: problemTypeWhy,
              algorithm_reason: algorithmWhy,
              suggested_config: lastSuggestion?.suggestedConfig ?? null,
            },
          }),
        })
        const refreshedJobs = await request<MlJob[]>(`/projects/${projectId}/jobs`, token)
        setJobs(refreshedJobs)
        const job = refreshedJobs.find((item) => item.id === submission.job.id) ?? submission.job

        if (job.status === 'failed') {
          setError(job.result?.message ?? 'Training failed. Check the dataset and target column, then try again.')
        } else if (isCompletedWithResults(job)) {
          setNotice('Training completed. Open Training Jobs for structured evaluation and explainability.')
        } else if (job.status === 'completed') {
          setError('The backend marked this job completed without returning valid model metrics.')
        } else {
          setNotice(`Training job status: ${displayJobStatus(job.status)}.`)
        }
        setShowDraftPreview(false)
      } catch (requestError) {
        setError((requestError as Error).message)
      } finally {
        setTrainingBusy(false)
      }
    })
  }

  async function selectPredictionFile(file: File | null) {
    const requestId = ++predictionFileRequestRef.current
    setPredictionFile(file)
    setPredictionPreview([])
    setPredictionFileError('')
    if (!file) return
    if (!file.name.toLowerCase().endsWith('.csv')) {
      setPredictionFile(null)
      setPredictionFileError('Choose a CSV file.')
      return
    }
    if (file.size > 20 * 1024 * 1024) {
      setPredictionFile(null)
      setPredictionFileError('The CSV must be no larger than 20 MB.')
      return
    }

    try {
      const preview = parseCsvPreview(await file.text())
      if (predictionFileRequestRef.current !== requestId) return
      if (preview.length < 2) {
        setPredictionFileError('The CSV must include a header and at least one data row.')
      }
      setPredictionPreview(preview)
      setPredictionName(file.name.replace(/\.csv$/i, ''))
    } catch {
      if (predictionFileRequestRef.current === requestId) {
        setPredictionFileError('The selected CSV could not be read.')
      }
    }
  }

  async function refreshPredictionHistory(pageOverride?: number) {
    if (!token || !organizationId) return
    return runAction('prediction-history-refresh', async () => {
      const requestOrganizationId = organizationId
      const requestToken = token
      setPredictionHistoryBusy(true)
      setPredictionHistoryError('')
      try {
        const page = pageOverride ?? predictionHistoryPage
        const params = new URLSearchParams({
          page: String(page),
          per_page: '50',
          sort: 'created_at',
          order: 'desc',
        })
        if (predictionHistorySearch.trim()) params.set('search', predictionHistorySearch.trim())
        if (predictionHistoryStatus) params.set('status', predictionHistoryStatus)
        if (predictionHistoryModelId) params.set('model_id', predictionHistoryModelId)
        const response = await request<{ prediction_runs: PredictionRun[]; meta?: { current_page?: number; last_page?: number; per_page?: number; total?: number } }>(
          `/organizations/${requestOrganizationId}/predictions?${params.toString()}`,
          requestToken,
        )
        if (
          activeWorkspaceRef.current.organizationId === requestOrganizationId &&
          activeWorkspaceRef.current.token === requestToken
        ) {
          setPredictionRuns(response.prediction_runs)
          setPredictionHistoryMeta({
            current_page: response.meta?.current_page ?? page,
            last_page: response.meta?.last_page ?? 1,
            per_page: response.meta?.per_page ?? 50,
            total: response.meta?.total ?? response.prediction_runs.length,
          })
        }
      } catch (requestError) {
        if (activeWorkspaceRef.current.organizationId === requestOrganizationId && activeWorkspaceRef.current.token === requestToken) {
          setPredictionHistoryError((requestError as Error).message)
        }
        throw requestError
      } finally {
        if (activeWorkspaceRef.current.organizationId === requestOrganizationId && activeWorkspaceRef.current.token === requestToken) setPredictionHistoryBusy(false)
      }
    })
  }

  async function submitPrediction(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (!token || !organizationId || !selectedModel || selectedModel.id !== selectedModelId || !predictionFile || predictionBusyRef.current) return

    const headers = predictionPreview[0]?.map((header) => header.trim()) ?? []
    const missingFeatures = selectedModel.features?.filter((feature) => !headers.includes(feature.name)) ?? []
    if (missingFeatures.length > 0) {
      setPredictionFileError(`Missing required columns: ${missingFeatures.map((feature) => feature.name).join(', ')}`)
      return
    }
    if (predictionFileError || predictionPreview.length < 2) return

    setError('')
    setNotice('')
    predictionBusyRef.current = true
    setPredictionBusy(true)
    const requestId = ++predictionRequestRef.current
    const requestOrganizationId = organizationId
    const formData = new FormData()
    formData.set('model_id', selectedModel.id)
    formData.set('name', predictionName.trim() || predictionFile.name.replace(/\.csv$/i, ''))
    formData.set('file', predictionFile, predictionFile.name)

    try {
      const response = await request<PredictionRunDetails>(
        `/organizations/${requestOrganizationId}/predictions`,
        token,
        { method: 'POST', body: formData },
      )
      if (predictionRequestRef.current !== requestId) return
      setSelectedPrediction(response)
      setNotice('Prediction completed using the saved model.')
      try {
        await refreshPredictionHistory()
      } catch (historyError) {
        if (predictionRequestRef.current === requestId) {
          setNotice(`Prediction completed; history refresh failed: ${(historyError as Error).message}`)
        }
      }
    } catch (requestError) {
      if (predictionRequestRef.current !== requestId) return
      setError((requestError as Error).message)
      try {
        await refreshPredictionHistory()
      } catch (historyError) {
        if (predictionRequestRef.current === requestId) {
          setNotice(`Prediction history could not be refreshed: ${(historyError as Error).message}`)
        }
      }
    } finally {
      if (predictionRequestRef.current === requestId) {
        predictionBusyRef.current = false
        setPredictionBusy(false)
      }
    }
  }

  async function openPredictionRun(run: PredictionRun) {
    if (!token || !organizationId) return
    return runAction(`prediction-detail:${run.id}`, async () => {
      const requestId = ++predictionDetailRequestRef.current
      setPredictionDetailBusy(true)
      try {
        const response = await request<PredictionRunDetails>(
          `/organizations/${organizationId}/predictions/${run.id}`,
          token,
        )
        if (predictionDetailRequestRef.current === requestId) setSelectedPrediction(response)
      } catch (requestError) {
        if (predictionDetailRequestRef.current === requestId) setError((requestError as Error).message)
      } finally {
        if (predictionDetailRequestRef.current === requestId) setPredictionDetailBusy(false)
      }
    })
  }

  async function exportPrediction(run: PredictionRun) {
    if (!token || !organizationId || exportBusy) return
    return runAction('prediction-export', async () => {
      setExportBusy(true)
      try {
        const response = await fetch(
          `${API_URL}/organizations/${organizationId}/predictions/${run.id}/export`,
          { headers: { Accept: 'text/csv', Authorization: `Bearer ${token}` } },
        )
        if (!response.ok) {
          const data = (await response.json().catch(() => ({}))) as ApiError
          throw new Error(data.message ?? `Export failed (${response.status})`)
        }
        const url = URL.createObjectURL(await response.blob())
        const link = document.createElement('a')
        link.href = url
        link.download = `${run.id}-predictions.csv`
        link.click()
        URL.revokeObjectURL(url)
      } catch (requestError) {
        setError((requestError as Error).message)
      } finally {
        setExportBusy(false)
      }
    })
  }

  async function logout() {
    return runAction('logout', async () => {
    predictionRequestRef.current += 1
    predictionDetailRequestRef.current += 1
    predictionBusyRef.current = false
    if (token) {
      try {
        await request('/logout', token, { method: 'POST' })
      } catch (logoutError) {
        setNotice(`Signed out locally; server logout failed: ${(logoutError as Error).message}`)
      }
    }
    localStorage.removeItem('modelforge_token')
    setToken(null)
    setUser(null)
    setOrganizations([])
    setProjects([])
    setDatasets([])
    setJobs([])
    setPredictionModels([])
    setSelectedModelId('')
    setSelectedModel(null)
    setPredictionRuns([])
    setSelectedPrediction(null)
    setPredictionFile(null)
    setPredictionPreview([])
    setPredictionFileError('')
    setPredictionBusy(false)
    setPredictionDetailBusy(false)
    setMembers([])
    setOrganizationInvitations([])
    setUserInvitations([])
    setCompanyPermissions(null)
    setOrganizationId('')
    setWorkspaceLoaded(false)
    })
  }

  if (!token) {
    return (
      <main className="mx-auto flex min-h-screen max-w-lg items-center px-5 py-12">
        <section className="w-full rounded-2xl border border-slate-800 bg-slate-900 p-8 shadow-xl">
          <p className="text-sm uppercase tracking-[0.25em] text-cyan-400">ModelInsight</p>
          <h1 className="mt-3 text-2xl font-semibold text-white">
            {authMode === 'login' ? 'Sign in to your workspace' : 'Create your account'}
          </h1>
          <p className="mt-2 text-sm text-slate-400">Connect to the local Laravel API at {API_URL}.</p>
          <form className="mt-6 space-y-4" onSubmit={submitAuth}>
            {authMode === 'register' && (
              <label className="block text-sm text-slate-300">
                Name
                <input className={inputClass} name="name" required autoComplete="name" />
              </label>
            )}
            <label className="block text-sm text-slate-300">
              Email
              <input className={inputClass} name="email" type="email" required autoComplete="email" />
            </label>
            <label className="block text-sm text-slate-300">
              Password
              <input
                className={inputClass}
                name="password"
                type="password"
                minLength={8}
                required
                autoComplete={authMode === 'login' ? 'current-password' : 'new-password'}
              />
            </label>
            {authMode === 'register' && (
              <label className="block text-sm text-slate-300">
                Confirm password
                <input
                  className={inputClass}
                  name="password_confirmation"
                  type="password"
                  minLength={8}
                  required
                  autoComplete="new-password"
                />
              </label>
            )}
            {error && <p className="text-sm text-rose-300">{error}</p>}
            <button className={`${buttonClass} w-full`} disabled={busy}>
              {busy ? 'Please wait…' : authMode === 'login' ? 'Sign in' : 'Create account'}
            </button>
          </form>
          <button
            className="mt-5 text-sm text-cyan-300 hover:text-cyan-200"
            disabled={busy}
            onClick={() => {
              setAuthMode(authMode === 'login' ? 'register' : 'login')
              setError('')
            }}
            type="button"
          >
            {authMode === 'login' ? 'New here? Create an account' : 'Already registered? Sign in'}
          </button>
        </section>
      </main>
    )
  }

  if (!workspaceLoaded) {
    return (
      <main className="mx-auto flex min-h-screen max-w-xl items-center px-5 py-12">
        <section className="w-full rounded-2xl border border-slate-800 bg-slate-900 p-6">
          <h1 className="text-xl font-semibold text-white">Loading your workspace</h1>
          {error ? (
            <>
              <p className="mt-3 text-sm text-rose-300">{error}</p>
              <button
                className={`${buttonClass} mt-4`}
                disabled={isPending('workspace-retry')}
                onClick={() => void runAction('workspace-retry', async () => {
                  setError('')
                  try {
                    await loadWorkspace(token)
                  } catch (requestError) {
                    setError((requestError as Error).message)
                  }
                })}
              >
                {isPending('workspace-retry') ? 'Loading…' : 'Retry'}
              </button>
            </>
          ) : (
            <p className="mt-3 text-sm text-slate-400">Checking your organization memberships…</p>
          )}
        </section>
      </main>
    )
  }

  const orgProjects = projects.filter((project) => project.organization_id === organizationId)
  const orgDatasets = datasets.filter((dataset) => dataset.organization_id === organizationId)
  const activeOrganization = organizations.find((organization) => organization.id === organizationId)

  function applyDatasetSelection(nextDatasetId: string) {
    const dataset = orgDatasets.find((item) => item.id === nextDatasetId)
    setDatasetId(nextDatasetId)
    setTargetColumn('')
    setSelectedFeatures([...(dataset?.metadata?.columns ?? [])])
    setMissingStrategies({}); setTypeOverrides({}); setPreparationPreview(null)
  }

  function applyTargetSelection(nextTarget: string) {
    const oldTarget = targetColumn
    const columns = selectedDataset?.metadata?.columns ?? []
    setTargetColumn(nextTarget)
    setSelectedFeatures((current) => {
      const next = current.filter((column) => column !== nextTarget)
      if (oldTarget && oldTarget !== nextTarget && columns.includes(oldTarget) && !next.includes(oldTarget)) next.push(oldTarget)
      return next
    })
    setPreparationPreview(null)
  }

  function toggleFeature(column: string) {
    setSelectedFeatures((current) => current.includes(column) ? current.filter((item) => item !== column) : [...current, column])
    setPreparationPreview(null)
  }

  function setAllFeatures(selected: boolean) {
    setSelectedFeatures(selected ? [...(selectedDataset?.metadata?.columns ?? []).filter((column) => column !== targetColumn)] : [])
    setPreparationPreview(null)
  }

  function applySuggestion(suggestion: SuggestedQuestion) {
    setLastSuggestion(suggestion)
    setBusinessObjective(suggestion.objective || businessObjective)
    if (suggestion.kind === 'exploratory') {
      navigateWorkspace('reports')
      return
    }
    if (suggestion.kind !== 'prediction') return
    const columns = selectedDataset?.metadata?.columns ?? []
    if (suggestion.target && columns.includes(suggestion.target)) applyTargetSelection(suggestion.target)
    const nextProblemType = suggestion.problemType === 'regression' ? 'regression' : 'classification'
    setProblemType(nextProblemType)
    const validFeatures = (suggestion.features ?? []).filter((feature) => feature !== suggestion.target && columns.includes(feature))
    if (validFeatures.length > 0) setSelectedFeatures(validFeatures)
    const nextEstimator = suggestion.algorithm ?? 'random_forest'
    setEstimator(estimators[nextProblemType].some((option) => option.value === nextEstimator) ? nextEstimator : estimators[nextProblemType][0].value)
    setPreparationPreview(null)
  }
  const isOrganizationOwner = activeOrganization?.role === 'organization_owner'
  const hasPermission = (permission: string) =>
    companyPermissions?.current_permissions.includes(permission) ?? false
  const pageVisible = (id: WorkspacePage) => {
    const p = workspacePages.find((x) => x.id === id)
    return !!p && (!p.permission || hasPermission(p.permission))
  }
  const predictionHeaders = predictionPreview[0]?.map((heading) => heading.trim()) ?? []
  const missingPredictionFeatures = selectedModel?.id === selectedModelId
    ? (selectedModel.features ?? []).filter((feature) => !predictionHeaders.includes(feature.name))
    : []

  function selectOrganization(nextOrganizationId: string) {
    const selectedOrganization = organizations.find((organization) => organization.id === nextOrganizationId)
    if (!selectedOrganization) return

    setMembers([])
    setOrganizationInvitations([])
    setCompanyPermissions(null)
    setJobs([])
    setPredictionModels([])
    setSelectedModelId('')
    setSelectedModel(null)
    setPredictionRuns([])
    setSelectedPrediction(null)
    setPredictionFile(null)
    setPredictionPreview([])
    setPredictionFileError('')
    predictionRequestRef.current += 1
    predictionDetailRequestRef.current += 1
    predictionBusyRef.current = false
    setPredictionBusy(false)
    setPredictionDetailBusy(false)
    setOrganizationId(selectedOrganization.id)
    if (user) localStorage.setItem(`modelforge_organization_${user.id}`, selectedOrganization.id)
    const savedPage = localStorage.getItem(`modelforge_page_${user?.id}_${selectedOrganization.id}`)
    setActivePage(isWorkspacePage(savedPage) ? savedPage : 'dashboard')
    setProjectId(projects.find((project) => project.organization_id === selectedOrganization.id)?.id ?? '')
    setDatasetId('')
    setTargetColumn('')
    setSelectedFeatures([])
  }

  return (
    <main className="min-h-screen bg-slate-950">
      <div className="mx-auto flex min-h-screen max-w-[1600px] flex-col lg:flex-row">
        <aside className="border-b border-slate-800 bg-slate-900/70 px-4 py-4 sm:px-6 lg:sticky lg:top-0 lg:h-screen lg:w-64 lg:shrink-0 lg:border-b-0 lg:border-r lg:px-5 lg:py-7">
          <a className="inline-flex items-center gap-3 text-white no-underline" href="#" onClick={(event) => {
            event.preventDefault()
            navigateWorkspace('dashboard')
          }}>
            <span className="grid size-9 place-items-center rounded-xl bg-cyan-400 font-bold text-slate-950">M</span>
            <span>
              <span className="block text-sm font-semibold tracking-wide">ModelInsight</span>
              <span className="block text-xs text-slate-400">Intelligence. Insights. Decisions.</span>
            </span>
          </a>
          {organizationId && (
            <nav aria-label="Workspace navigation" className="mt-5 flex gap-2 overflow-x-auto pb-1 lg:flex-col lg:overflow-visible">
              {navGroups.map((group) => {
                const directPages = group.pages.filter(pageVisible)
                const subgroups = (group.subgroups ?? [])
                  .map((sg) => ({ ...sg, pages: sg.pages.filter(pageVisible) }))
                  .filter((sg) => sg.pages.length > 0)
                if (directPages.length === 0 && subgroups.length === 0) return null
                const collapsed = openAccordion !== group.id
                return (
                  <div key={group.id} className="contents">
                    <button
                      type="button"
                      aria-expanded={!collapsed}
                      className="mt-2 shrink-0 px-3 py-1.5 text-left text-xs font-semibold uppercase tracking-wide text-slate-500 hover:text-slate-300"
                      onClick={() => { setOpenAccordion(collapsed ? group.id : null); setOpenSubgroup(null) }}
                    >
                      {group.label} {collapsed ? '▸' : '▾'}
                    </button>
                    {!collapsed && (
                      <>
                        {directPages.map((id) => <NavButton key={id} id={id} label={workspacePages.find((p) => p.id === id)!.label} active={activePage === id} onClick={navigateWorkspace} />)}
                        {subgroups.map((sg) => {
                          const sgKey = `${group.id}:${sg.label}`
                          const sgCollapsed = openSubgroup !== sgKey
                          return (
                            <div key={sg.label} className="contents">
                              <button
                                type="button"
                                aria-expanded={!sgCollapsed}
                                className="px-3 pt-2 text-left text-[11px] font-semibold uppercase tracking-wide text-slate-600 hover:text-slate-400"
                                onClick={() => { setOpenAccordion(group.id); setOpenSubgroup(sgCollapsed ? sgKey : null) }}
                              >
                                {sg.label} {sgCollapsed ? '▸' : '▾'}
                              </button>
                              {!sgCollapsed && sg.pages.map((id) => <NavButton key={id} id={id} label={workspacePages.find((p) => p.id === id)!.label} active={activePage === id} onClick={navigateWorkspace} />)}
                            </div>
                          )
                        })}
                      </>
                    )}
                  </div>
                )
              })}
            </nav>
          )}
        </aside>

        <div className="min-w-0 flex-1 px-4 py-6 sm:px-6 lg:px-8 lg:py-8">
          <header className="mb-7 flex flex-wrap items-center justify-between gap-4 border-b border-slate-800 pb-6">
            <div>
              <p className="text-xs font-medium uppercase tracking-[0.18em] text-cyan-400">
                {activeOrganization?.name ?? 'ModelInsight workspace'}
              </p>
              <h1 className="mt-2 text-2xl font-semibold text-white sm:text-3xl">
                {workspacePages.find((page) => page.id === activePage)?.label ?? 'Workspace'}
              </h1>
              <p className="mt-1 text-sm text-slate-400">
                {activePage === 'dashboard'
                  ? 'Organization activity, datasets, training and predictions.'
                  : 'Workspace tools and organization data.'}
              </p>
            </div>
            <div className="flex items-center gap-3">
              {organizationId && <MLLearningTour />}
              {organizations.length > 1 && (
                <select aria-label="Organization" className="rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-slate-100" value={organizationId} onChange={(e) => selectOrganization(e.target.value)}>
                  {organizations.map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}
                </select>
              )}
              {organizationId && <NotificationCentre token={token} organizationId={organizationId} />}
              <span className="max-w-48 truncate text-sm text-slate-300">{user?.name ?? user?.email}</span>
              <button
                className="rounded-lg border border-slate-700 px-3 py-2 text-sm text-slate-200 hover:bg-slate-800 disabled:cursor-not-allowed disabled:opacity-50"
                disabled={isPending('logout')}
                onClick={() => void logout()}
                type="button"
              >
                {isPending('logout') ? 'Signing out…' : 'Sign out'}
              </button>
            </div>
          </header>

      {error && (
        <div className="mb-4 rounded-lg border border-rose-900 bg-rose-950/60 p-3 text-sm text-rose-200">
          {error}
          <button className="ml-3 underline" onClick={() => setError('')}>Dismiss</button>
        </div>
      )}
      {notice && (
        <div className="mb-4 rounded-lg border border-emerald-900 bg-emerald-950/50 p-3 text-sm text-emerald-200">
          {notice}
          <button className="ml-3 underline" onClick={() => setNotice('')}>Dismiss</button>
        </div>
      )}

      {userInvitations.map((invitation) => (
        <section className="mb-4 rounded-2xl border border-cyan-900 bg-slate-900 p-5" key={invitation.id}>
          <h2 className="font-semibold text-white">Invitation to {invitation.organization_name}</h2>
          <p className="mt-1 text-sm text-slate-400">
            Invited as {invitation.role.replace('organization_', '')} · expires {new Date(invitation.expires_at).toLocaleDateString()}
          </p>
          {invitationContextRef.current.id === invitation.id ? (
            <div className="mt-3 flex gap-3">
              <button
                className={buttonClass}
                disabled={!user?.email_verified_at || isPending(`invitation-response:${invitation.id}`)}
                onClick={() => respondToInvitation(invitation, 'accept')}
              >
                {isPending(`invitation-response:${invitation.id}`) ? 'Processing…' : 'Accept'}
              </button>
              <button
                className="rounded-lg border border-slate-700 px-4 py-2 text-sm text-slate-200"
                disabled={!user?.email_verified_at || isPending(`invitation-response:${invitation.id}`)}
                onClick={() => respondToInvitation(invitation, 'reject')}
              >
                {isPending(`invitation-response:${invitation.id}`) ? 'Processing…' : 'Reject'}
              </button>
            </div>
          ) : (
            <p className="mt-2 text-xs text-slate-500">Open the secure invitation link from your email to respond.</p>
          )}
          {!user?.email_verified_at && (
            <div className="mt-2">
              <p className="text-sm text-amber-300">Verify your email address before responding.</p>
              <button
                className="mt-2 text-sm text-cyan-300 underline disabled:opacity-50"
                disabled={isPending('verification-resend')}
                onClick={resendVerification}
              >
                {isPending('verification-resend') ? 'Sending…' : 'Resend verification email'}
              </button>
            </div>
          )}
        </section>
      ))}

      {organizations.length === 0 ? (
        !user?.email_verified_at ? (
          <section className="max-w-xl rounded-2xl border border-slate-800 bg-slate-900 p-6">
            <h2 className="text-lg font-semibold text-white">Verify your email to continue</h2>
            <p className="mt-2 text-sm text-slate-400">
              We sent a verification link to {user?.email}. Verify your address before creating an organization.
            </p>
            <button
              className={`${buttonClass} mt-4`}
              disabled={isPending('verification-resend')}
              onClick={resendVerification}
            >
              {isPending('verification-resend') ? 'Sending…' : 'Resend verification email'}
            </button>
          </section>
        ) : user?.can_create_organization ? (
        <section className="max-w-xl rounded-2xl border border-slate-800 bg-slate-900 p-6">
          <h2 className="text-lg font-semibold text-white">Set up your company</h2>
          <p className="mt-2 text-sm text-slate-400">Create your organization to finish onboarding. You will be its owner.</p>
          <form className="mt-4 flex gap-3" onSubmit={submitOrganization}>
            <input className={inputClass.replace('mt-1 ', '')} name="name" placeholder="Organization name" required />
            <button className={buttonClass} disabled={busy || isPending('organization-create')}>
              {busy ? 'Creating…' : 'Create Company'}
            </button>
          </form>
        </section>
        ) : (
          <section className="max-w-xl rounded-2xl border border-slate-800 bg-slate-900 p-6">
            <h2 className="text-lg font-semibold text-white">No active company membership</h2>
            <p className="mt-2 text-sm text-slate-400">
              Ask a company owner to restore your access or invite you to an organization. Existing company memberships are not replaced by creating another organization.
            </p>
          </section>
        )
      ) : !organizationId ? (
        <section className="max-w-xl rounded-2xl border border-slate-800 bg-slate-900 p-6">
          <h2 className="text-lg font-semibold text-white">Select an organization</h2>
          <p className="mt-2 text-sm text-slate-400">Choose one of your organization memberships to continue.</p>
          <select
            className={inputClass}
            value=""
            onChange={(event) => selectOrganization(event.target.value)}
          >
            <option value="" disabled>Select organization</option>
            {organizations.map((organization) => (
              <option key={organization.id} value={organization.id}>{organization.name}</option>
            ))}
          </select>
        </section>
      ) : (
        <>
          {activePage === 'dashboard' && organizationId && (
            <Dashboard token={token} organizationId={organizationId} organizationName={activeOrganization?.name} />
          )}

          {activePage === 'process-overview' && (
          <>
          <ProcessOverview hasPermission={hasPermission} navigate={navigateWorkspace} projects={orgProjects} datasets={orgDatasets} models={predictionModels} predictions={predictionRuns} />
          <section className="mb-6 mt-5 grid gap-4 md:grid-cols-3">
              <>
                <label className="block text-sm text-slate-300">
                  Project
                  <select className={inputClass} value={projectId} onChange={(event) => setProjectId(event.target.value)}>
                    <option value="">Select a project</option>
                    {orgProjects.map((project) => (
                      <option key={project.id} value={project.id}>{project.name}</option>
                    ))}
                  </select>
                </label>
                <div className="flex items-end text-sm text-slate-400">
                  {orgDatasets.length} dataset{orgDatasets.length === 1 ? '' : 's'} in this organization
                </div>
              </>
            </section>
          </>
          )}

          {activePage === 'process-overview' && (
          <>
          <section className="grid gap-6 lg:grid-cols-2">
            <div className="flex flex-col gap-6">
              {hasPermission('manage_projects') && (
              <form className="order-last rounded-2xl border border-slate-800 bg-slate-900 p-5" onSubmit={submitProject}>
                <h2 className="text-lg font-semibold text-white">Create project</h2>
                <label className="mt-3 block text-sm text-slate-300">
                  Project name
                  <input className={inputClass} name="name" required />
                </label>
                <label className="mt-3 block text-sm text-slate-300">
                  Description
                  <textarea className={inputClass} name="description" rows={2} />
                </label>
                <button className={`${buttonClass} mt-4`} disabled={!organizationId || isPending('project-create')}>
                  {isPending('project-create') ? 'Creating…' : 'Create project'}
                </button>
              </form>
              )}

              {hasPermission('upload_datasets') && (
              <form className="order-first rounded-2xl border border-slate-800 bg-slate-900 p-5" onSubmit={submitDataset}>
                <h2 className="text-lg font-semibold text-white">Upload dataset</h2>
                <p className="mt-1 text-sm text-slate-400">CSV or Excel, up to 20 MB.</p>
                <label className="mt-3 block text-sm text-slate-300">
                  Dataset name (optional)
                  <input className={inputClass} name="name" />
                </label>
                <label className="mt-3 block text-sm text-slate-300">
                  File
                  <input className={inputClass} name="file" type="file" accept=".csv,.xls,.xlsx" required />
                </label>
                <button className={`${buttonClass} mt-4`} disabled={!organizationId || isPending('dataset-upload')}>
                  {isPending('dataset-upload') ? 'Uploading…' : 'Upload and analyze'}
                </button>
              </form>
              )}
              {!hasPermission('manage_projects') && !hasPermission('upload_datasets') && !hasPermission('train_models') && (
                <p className="rounded-2xl border border-slate-800 bg-slate-900 p-5 text-sm text-slate-400">
                  Your role can view workspace data but does not have permission to create projects, upload datasets, or train models.
                </p>
              )}
            </div>

            <div className="w-full space-y-6 lg:col-span-2">
              {hasPermission('train_models') && (
              <form className="rounded-2xl border border-slate-800 bg-slate-900 p-5" onSubmit={submitTraining}>
                <div className="flex flex-wrap items-start justify-between gap-3">
                  <div><h2 className="text-lg font-semibold text-white">Submit training job</h2><p className="mt-1 text-sm text-slate-400">Configure and confirm training. Browse history in Training Jobs.</p></div>
                  <button type="button" className="rounded-lg border border-slate-700 px-3 py-1.5 text-xs text-cyan-200 hover:bg-slate-800" onClick={() => navigateWorkspace('training-jobs')}>Open Training Jobs</button>
                </div>
                <label className="mt-3 block text-sm text-slate-300">
                  Dataset
                  <select
                    className={inputClass}
                    value={datasetId}
                    onChange={(event) => applyDatasetSelection(event.target.value)}
                    required
                  >
                    <option value="">Select a dataset</option>
                    {orgDatasets.map((dataset) => (
                      <option key={dataset.id} value={dataset.id}>{dataset.name}</option>
                    ))}
                  </select>
                </label>
                {selectedDataset && <DatasetInfoStrip dataset={selectedDataset} projectName={orgProjects.find((project) => project.id === selectedDataset.project_id)?.name} />}
                {selectedDataset && (
                  <div className="mt-3">
                    <BusinessQuestionDiscovery
                      dataset={selectedDataset}
                      objective={businessObjective}
                      onObjectiveChange={setBusinessObjective}
                      onApply={applySuggestion}
                      onExplore={() => navigateWorkspace('reports')}
                    />
                  </div>
                )}
                <label className="mt-3 block text-sm text-slate-300">
                  Target column
                  <InfoHint label="Target vs features" term="Target" text="Target is what the model predicts. Features are inputs used to predict it. The target is never a feature; choose relevant information available before prediction." />
                  <select
                    className={inputClass}
                    value={targetColumn}
                    onChange={(event) => applyTargetSelection(event.target.value)}
                    required
                    disabled={!selectedDataset?.metadata?.columns?.length}
                  >
                    <option value="">Select target</option>
                    {(selectedDataset?.metadata?.columns ?? []).map((column) => (
                      <option key={column} value={column}>{column}</option>
                    ))}
                  </select>
                </label>
                <fieldset className="mt-4 rounded-xl border border-slate-800 p-3" aria-label="Feature columns">
                  <legend className="px-1 text-sm font-semibold text-slate-200">Feature columns <InfoHint label="Feature columns" term="Features" text="Inputs used to predict the target. Keep relevant available columns; avoid ID-like noise and target leakage. Original data is not changed." /></legend>
                  <p className="text-xs text-slate-400">All eligible columns are selected by default; the target is never a feature. ID-like names are suggestions only.</p>
                  {(() => {
                    const columns = selectedDataset?.metadata?.columns ?? []
                    const featureColumns = columns.filter((column) => column !== targetColumn)
                    const selectedFeatureList = featureColumns.filter((column) => selectedFeatures.includes(column))
                    return <>
                      <div className="mt-2 flex gap-2">
                        <button type="button" className="rounded border border-slate-700 px-2 py-1 text-xs text-slate-200" onClick={() => setAllFeatures(true)} disabled={featureColumns.length === 0}>Select all</button>
                        <button type="button" className="rounded border border-slate-700 px-2 py-1 text-xs text-slate-200" onClick={() => setAllFeatures(false)} disabled={selectedFeatureList.length === 0}>Clear</button>
                      </div>
                      <div className="mt-2 max-h-56 space-y-1 overflow-y-auto">
                        {featureColumns.length === 0 ? <p className="text-xs text-amber-300">No eligible feature columns. Select another target.</p> : featureColumns.map((column) => <label key={column} className="flex items-center justify-between gap-2 rounded px-2 py-1 text-sm text-slate-300 hover:bg-slate-800">
                          <span className="flex min-w-0 items-center gap-2"><input type="checkbox" checked={selectedFeatures.includes(column)} onChange={() => toggleFeature(column)} /><span className="truncate">{column}</span></span>
                          {isIdLikeColumn(column) && <span className="shrink-0 text-[11px] text-amber-300">ID-like · consider excluding</span>}
                        </label>)}
                      </div>
                      {featureColumns.length > 0 && selectedFeatureList.length === 0 && <p className="mt-2 text-xs text-rose-300" role="alert">Select at least one feature column.</p>}
                    </>
                  })()}
                </fieldset>
                <fieldset className="mt-4 rounded-xl border border-slate-800 p-3" aria-label="Data preparation">
                  <legend className="px-1 text-sm font-semibold text-slate-200">Data cleaning & preparation <InfoHint label="Data quality and preparation" term="Data preparation" text="Missing values, duplicates, invalid rows, and types can affect reliability. Preparation works on a copy; missing targets are removed and targets are never imputed." /></legend>
                  <p className="text-xs text-slate-400">Applied to a copy for training; original data is never changed. Target rows with missing values are always removed; targets are never imputed.</p>
                  <label className="mt-2 block text-xs text-slate-300">Exact duplicate rows
                    <select className={inputClass} value={duplicateHandling} onChange={(event) => { setDuplicateHandling(event.target.value as 'keep' | 'remove_duplicates'); setPreparationPreview(null) }}>
                      <option value="keep">Keep duplicates</option>
                      <option value="remove_duplicates">Remove exact duplicates (preserve first)</option>
                    </select></label>
                  <div className="mt-3 max-h-64 space-y-2 overflow-y-auto">
                    {[...(selectedDataset?.metadata?.columns ?? [])].map((column) => {
                      const isTarget = column === targetColumn
                      const isFeature = selectedFeatures.includes(column)
                      if (!isTarget && !isFeature) return null
                      const override = typeOverrides[column]
                      const inferred = inferredColumnType(selectedDataset ?? undefined, column)
                      const type = override ?? inferred
                      const defaultStrategy = type === 'numeric' ? 'median' : 'most_frequent'
                      const strategy = missingStrategies[column] ?? defaultStrategy
                      return <div key={column} className="rounded border border-slate-800 p-2 text-xs">
                        <div className="flex flex-wrap items-center justify-between gap-2"><span className="font-semibold text-slate-200">{column}{isTarget ? ' (target)' : ''}</span><span className="text-slate-500">inferred {inferred}</span></div>
                        <div className="mt-1 grid gap-2 sm:grid-cols-2">
                          <label className="text-slate-300">Type
                            <select className={inputClass} value={type} onChange={(event) => { setTypeOverrides((current) => ({ ...current, [column]: event.target.value as 'numeric' | 'categorical' })); setMissingStrategies((current) => { const next = { ...current }; delete next[column]; return next }); setPreparationPreview(null) }}>
                              <option value="numeric">Numeric</option>
                              <option value="categorical">Categorical</option>
                            </select></label>
                          {!isTarget && <label className="text-slate-300">Missing values
                            <select className={inputClass} value={strategy} onChange={(event) => { setMissingStrategies((current) => ({ ...current, [column]: event.target.value })); setPreparationPreview(null) }}>
                              {type === 'numeric' ? <><option value="median">Median</option><option value="mean">Mean</option><option value="remove_rows">Remove rows</option></> : <><option value="most_frequent">Most frequent</option><option value="remove_rows">Remove rows</option></>}
                            </select></label>}
                        </div>
                        {isTarget && <p className="mt-1 text-slate-400">Rows with missing target are removed automatically; no target imputation.</p>}
                      </div>
                    })}
                  </div>
                </fieldset>
                <div className="mt-4 rounded-xl border border-cyan-950 bg-cyan-950/20 p-3">
                  <div className="flex flex-wrap items-center justify-between gap-2"><h3 className="text-sm font-semibold text-white">Preparation preview</h3><button type="button" className="rounded border border-slate-700 px-2 py-1 text-xs text-slate-200" onClick={() => void refreshPreparationPreview()} disabled={!projectId || !datasetId || !targetColumn || (selectedDataset?.metadata?.columns ?? []).filter((column) => column !== targetColumn && selectedFeatures.includes(column)).length === 0}>Preview preparation</button></div>
                  {!preparationPreview ? <p className="mt-2 text-xs text-slate-400">Review before training. Preview uses the same preparation logic as training.</p> : <>
                    <dl className="mt-2 grid grid-cols-2 gap-1 text-xs text-slate-300 sm:grid-cols-4">
                      <div><dt className="text-slate-500">Original rows</dt><dd>{preparationPreview.original_row_count ?? '—'}</dd></div>
                      <div><dt className="text-slate-500">Resulting rows</dt><dd>{preparationPreview.resulting_row_count ?? '—'}</dd></div>
                      <div><dt className="text-slate-500">Duplicates detected</dt><dd>{preparationPreview.duplicate_rows_detected ?? preparationPreview.duplicate_rows ?? '—'}</dd></div>
                      <div><dt className="text-slate-500">Duplicates removed</dt><dd>{preparationPreview.duplicate_rows_removed ?? 0}</dd></div>
                      <div><dt className="text-slate-500">Missing handled</dt><dd>{preparationPreview.missing_values_handled ?? '—'}</dd></div>
                      <div><dt className="text-slate-500">Missing remaining</dt><dd>{preparationPreview.missing_values_remaining ?? '—'}</dd></div>
                      <div><dt className="text-slate-500">Missing target removed</dt><dd>{preparationPreview.missing_target_removed ?? 0}</dd></div>
                      <div><dt className="text-slate-500">Missing rows removed</dt><dd>{preparationPreview.missing_rows_removed ?? 0}</dd></div>
                    </dl>
                    <p className="mt-2 text-xs text-slate-300"><span className="text-slate-500">Target:</span> {targetColumn || '—'} · <span className="text-slate-500">Features:</span> {(preparationPreview.features ?? []).join(', ') || '—'}</p>
                    <p className="mt-1 text-xs text-slate-300"><span className="text-slate-500">Excluded:</span> {(preparationPreview.excluded_columns ?? []).join(', ') || 'None'} · <span className="text-slate-500">Type overrides:</span> {Object.entries(typeOverrides).map(([k, v]) => `${k}=${v}`).join(', ') || 'None'}</p>
                    {(preparationPreview.errors ?? []).length > 0 && <ul className="mt-2 list-disc pl-4 text-xs text-rose-300">{preparationPreview.errors!.map((e, i) => <li key={i}>{e}</li>)}</ul>}
                    {(preparationPreview.warnings ?? []).length > 0 && <ul className="mt-2 list-disc pl-4 text-xs text-amber-300">{preparationPreview.warnings!.map((w, i) => <li key={i}>{w}</li>)}</ul>}
                    {(preparationPreview.preview_rows ?? []).length > 0 && <div className="mt-2 max-h-48 overflow-auto rounded border border-slate-800"><table className="min-w-max text-[11px]"><thead><tr>{(preparationPreview.preview_columns ?? []).map((c) => <th key={c} className="border-b border-slate-800 px-2 py-1 text-left">{c}</th>)}</tr></thead><tbody>{preparationPreview.preview_rows!.map((row, i) => <tr key={i}>{(preparationPreview.preview_columns ?? []).map((c) => <td key={c} className="border-b border-slate-900 px-2 py-1">{String(row[c] ?? '')}</td>)}</tr>)}</tbody></table></div>}
                  </>}
                </div>
                <label className="mt-3 block text-sm text-slate-300">
                  Model name
                  <input className={inputClass} name="model_name" value={modelName} onChange={(event) => setModelName(event.target.value)} required />
                </label>
                <label className="mt-3 block text-sm text-slate-300">
                  Problem type
                  <InfoHint label="Problem type" term="Regression vs Classification" text="Regression predicts a number; Classification predicts a category. The same dataset can support different types with a different target. You stay in control." />
                  <select
                    className={inputClass}
                    value={problemType}
                    onChange={(event) => {
                      const nextProblemType = event.target.value === 'regression' ? 'regression' : 'classification'
                      setProblemType(nextProblemType)
                      if (!estimators[nextProblemType].some((option) => option.value === estimator)) {
                        setEstimator(estimators[nextProblemType][0].value)
                      }
                    }}
                  >
                    <option value="classification">Classification</option>
                    <option value="regression">Regression</option>
                  </select>
                  <span className="mt-2 block rounded-lg border border-slate-800 bg-slate-950 p-2 text-xs leading-5 text-slate-400">
                    {problemType === 'regression' ? 'Regression predicts a numeric value.' : 'Classification predicts a category/label/outcome.'}
                    {targetColumn ? ` Current target '${targetColumn}' is inferred ${inferredColumnType(selectedDataset ?? undefined, targetColumn)}.` : ' Choose a target to see target-specific guidance.'}
                    {' '}The same dataset can support different problem types with a different target and objective; you can override suggestions.
                  </span>
                </label>
                {datasetId && !selectedDataset?.metadata?.columns?.length && (
                  <p className="mt-2 text-sm text-amber-300" role="alert">
                    This dataset has no analyzed columns available for training.
                  </p>
                )}
                <label className="mt-3 block text-sm text-slate-300">
                  Estimator
                  <InfoHint label="Algorithm" term="Training" text="The algorithm learns patterns from historical data. Compatible choices differ by problem type; no choice guarantees best performance. Evaluation uses held-out data." />
                  <select
                    className={inputClass}
                    value={estimator}
                    onChange={(event) => setEstimator(event.target.value)}
                  >
                    {availableEstimators.map((option) => (
                      <option key={option.value} value={option.value}>{option.label}</option>
                    ))}
                  </select>
                </label>
                {(() => {
                  const columns = selectedDataset?.metadata?.columns ?? []
                  const featureColumns = columns.filter((column) => column !== targetColumn)
                  const selectedFeatureList = featureColumns.filter((column) => selectedFeatures.includes(column))
                  const excludedColumns = featureColumns.filter((column) => !selectedFeatures.includes(column))
                  return <section className="mt-4 rounded-xl border border-cyan-950 bg-cyan-950/20 p-3" aria-label="Training summary">
                    <h3 className="text-sm font-semibold text-white">Training summary</h3>
                    <dl className="mt-2 space-y-1 text-xs text-slate-300">
                      <div><dt className="inline font-semibold text-slate-400">Target:</dt> {targetColumn || 'Not selected'}</div>
                      <div><dt className="inline font-semibold text-slate-400">Selected features ({selectedFeatureList.length}):</dt> {selectedFeatureList.join(', ') || 'None'}</div>
                      <div><dt className="inline font-semibold text-slate-400">Excluded columns ({excludedColumns.length}):</dt> {excludedColumns.join(', ') || 'None'}</div>
                      <div><dt className="inline font-semibold text-slate-400">Problem type:</dt> {problemType === 'classification' ? 'Classification' : 'Regression'}</div>
                      <div><dt className="inline font-semibold text-slate-400">Algorithm:</dt> {estimatorLabels[estimator] ?? estimator}</div>
                    </dl>
                  </section>
                })()}
                {showDraftPreview && (
                  <TrainingPreview
                    objective={businessObjective}
                    datasetName={selectedDataset?.name ?? ''}
                    target={targetColumn}
                    targetWhy={lastSuggestion?.target === targetColumn ? lastSuggestion.whyUseful : `Target '${targetColumn}' is selected and present; verify it matches business objective.`}
                    problemType={problemType}
                    problemTypeWhy={lastSuggestion?.problemTypeWhy ?? `Based on objective + target '${targetColumn}'; you can override.`}
                    selectedFeatures={selectedFeatureListForTraining()}
                    excludedColumns={(selectedDataset?.metadata?.columns ?? []).filter((column) => column !== targetColumn && !selectedFeatures.includes(column))}
                    featureReasons={lastSuggestion?.featureReasons ?? {}}
                    preparation={currentPreparation()}
                    preparationPreview={preparationPreview}
                    algorithm={estimatorLabels[estimator] ?? estimator}
                    algorithmWhy={lastSuggestion?.algorithmWhy ?? 'Compatible algorithm; not guaranteed best.'}
                    modelName={modelName}
                    limitations={lastSuggestion?.limitations ?? []}
                    warnings={preparationPreview?.warnings ?? []}
                    confirming={trainingBusy || isPending('training-submit')}
                    onBack={() => setShowDraftPreview(false)}
                    onConfirm={() => void submitTrainingJob()}
                  />
                )}
                {trainingBusy && (
                  <p className="mt-3 text-sm text-cyan-200" role="status">
                    Preparing draft or training request. Waiting for backend result…
                  </p>
                )}
                <button
                  type="submit"
                  className={`${buttonClass} mt-4`}
                  disabled={!projectId || !datasetId || !targetColumn || !(selectedDataset?.metadata?.columns ?? []).includes(targetColumn) || (selectedDataset?.metadata?.columns ?? []).filter((column) => column !== targetColumn && selectedFeatures.includes(column)).length === 0 || trainingBusy || isPending('training-preview')}
                >
                  {trainingBusy ? 'Preparing…' : 'Review draft training'}
                </button>
                {!projectId && <p className="mt-2 text-sm text-amber-300">Create or select a project first.</p>}
              </form>
              )}

              <section className="rounded-2xl border border-slate-800 bg-slate-900 p-5 text-sm text-slate-400" aria-label="Training Jobs workspace">
                Training history is kept separately in <button type="button" className="text-cyan-200 underline" onClick={() => navigateWorkspace('training-jobs')}>Training Jobs</button>. No full job listing is rendered beneath training submission.
              </section>
            </div>
          </section>

          <section className="mt-6 rounded-2xl border border-slate-800 bg-slate-900 p-5">
            <h2 className="text-lg font-semibold text-white">Datasets</h2>
            {datasetDeletionFeedback && <p className="mt-2 rounded-lg border border-slate-800 p-2 text-xs text-slate-200" role="status">{datasetDeletionFeedback}</p>}
            {orgDatasets.length === 0 ? (
              <p className="mt-3 text-sm text-slate-400">No datasets uploaded yet.</p>
            ) : (
              <ul className="mt-3 space-y-3">
                {orgDatasets.map((dataset) => {
                  const canDelete = dataset.can_delete === true && hasPermission('delete_datasets')
                  const restriction = dataset.deletion_reason ?? dataset.usage?.status ?? 'Deletion restricted'
                  return <li className="rounded-xl border border-slate-800 bg-slate-950 p-4" key={dataset.id}>
                    <div className="flex flex-wrap items-center justify-between gap-3">
                      <span className="font-medium text-white">{dataset.name}</span>
                      <span className="rounded-full border border-slate-700 px-2 py-1 text-xs text-emerald-300">{dataset.status}</span>
                    </div>
                    <p className="mt-2 text-sm text-slate-400">
                      {dataset.metadata?.row_count ?? 0} rows · {dataset.metadata?.column_count ?? 0} columns · {dataset.created_at ? new Date(dataset.created_at).toLocaleString() : 'Created date unavailable'} · Project: {dataset.project_name ?? dataset.project ?? 'None'}
                    </p>
                    <p className="mt-1 truncate text-xs text-slate-500">{(dataset.metadata?.columns ?? []).join(', ') || 'No columns detected'}</p>
                    <p className={`mt-2 text-xs ${dataset.usage?.protected ? 'text-amber-200' : 'text-slate-400'}`}>{dataset.usage?.status ?? 'Dependency status unavailable'} · Training {dataset.usage?.training_jobs ?? 0} · Models {dataset.usage?.trained_models ?? 0} · Predictions {dataset.usage?.prediction_activity ?? dataset.usage?.predictions ?? 0} · Reports {dataset.usage?.reports ?? 0}</p>
                    {!canDelete && <p className="mt-1 text-xs text-slate-500">{restriction}</p>}
                    <div className="mt-3 flex flex-wrap items-center gap-2">
                      <DatasetInspection dataset={dataset} />
                      {hasPermission('delete_datasets') && <button type="button" className="rounded-lg border border-rose-900 px-3 py-1.5 text-xs text-rose-200 hover:bg-rose-950 disabled:opacity-50" disabled={!canDelete || datasetDeletionBusy} onClick={() => { setDatasetPendingDelete(dataset); setDatasetDeletionFeedback('') }} aria-label={`Delete dataset ${dataset.name}`}>{canDelete ? 'Delete dataset' : 'Deletion restricted'}</button>}
                    </div>
                  </li>
                })}
              </ul>
            )}
          </section>
          </>
          )}

          {activePage === 'predictions' && (
            <section className="col-span-12 w-full space-y-6">
              <div className="flex flex-col gap-6">
                  <section className="rounded-2xl border border-slate-800 bg-slate-900 p-5">
                    <h2 className="text-xl font-semibold text-white">Prediction Studio</h2>
                    <p className="mt-1 text-sm text-slate-400">
                      Run batch predictions with a completed model from this organization.
                    </p>
                    <label className="mt-4 block text-sm text-slate-300">
                      Trained model
                      <select
                        className={inputClass}
                        value={selectedModelId}
                        onChange={(event) => {
                          predictionDetailRequestRef.current += 1
                          setSelectedModelId(event.target.value)
                          setSelectedPrediction(null)
                          setPredictionDetailBusy(false)
                          setSelectedModel(null)
                        }}
                        disabled={modelsBusy || predictionModels.length === 0}
                      >
                        <option value="">
                          {modelsBusy ? 'Loading models…' : predictionModels.length ? 'Select a model' : 'No completed models'}
                        </option>
                        {predictionModels.map((model) => (
                          <option key={model.id} value={model.id}>
                            {model.name} · {model.algorithm} · {model.problem_type}
                          </option>
                        ))}
                      </select>
                    </label>

                    {selectedModel && (
                      <div className="mt-4 rounded-xl border border-slate-800 bg-slate-950 p-4">
                        <dl className="grid gap-3 text-sm sm:grid-cols-2">
                          <div>
                            <dt className="text-slate-400">Algorithm</dt>
                            <dd className="text-white">{estimatorLabels[selectedModel.algorithm] ?? selectedModel.algorithm}</dd>
                          </div>
                          <div>
                            <dt className="text-slate-400">Problem type</dt>
                            <dd className="capitalize text-white">{selectedModel.problem_type}</dd>
                          </div>
                          <div>
                            <dt className="text-slate-400">Target</dt>
                            <dd className="text-white">{selectedModel.target_column}</dd>
                          </div>
                          <div>
                            <dt className="text-slate-400">Trained</dt>
                            <dd className="text-white">
                              {selectedModel.trained_at ? new Date(selectedModel.trained_at).toLocaleString() : 'Unknown'}
                            </dd>
                          </div>
                          <div className="sm:col-span-2">
                            <dt className="text-slate-400">Training / held-out test samples</dt>
                            <dd className="mt-1 text-white">{selectedModel.training_rows ?? selectedModel.evaluation?.sample_counts?.training_rows ?? '—'} / {selectedModel.test_rows ?? selectedModel.evaluation?.sample_counts?.test_rows ?? '—'}</dd>
                          </div>
                          <div className="sm:col-span-2">
                            <dt className="text-slate-400">Required input features</dt>
                            <dd className="mt-1 flex flex-wrap gap-2">
                              {(selectedModel.features ?? []).map((feature) => (
                                <span className="rounded bg-slate-800 px-2 py-1 text-xs text-slate-200" key={feature.name}>
                                  {feature.name} <span className="text-slate-400">({feature.type})</span>
                                </span>
                              ))}
                            </dd>
                          </div>
                        </dl>
                        <button type="button" className="mt-3 rounded-lg border border-slate-700 px-3 py-1.5 text-xs text-cyan-200 hover:bg-slate-800" onClick={() => setModelHistoryModel(selectedModel)}>History</button>
                        <div className="mt-3"><ModelEvaluation evaluation={selectedModel.evaluation} metrics={selectedModel.metrics} problemType={selectedModel.problem_type} trainingRows={selectedModel.training_rows} testRows={selectedModel.test_rows} explainability={selectedModel.explainability} featureImportance={selectedModel.feature_importance ?? []} /></div>
                      </div>
                    )}
                  </section>

                  {hasPermission('run_predictions') && (
                  <form className="order-first w-full rounded-2xl border border-slate-800 bg-slate-900 p-5" onSubmit={submitPrediction}>
                    <h3 className="font-semibold text-white">Input record / input CSV</h3>
                    <label className="mt-3 block text-sm text-slate-300">
                      Run name
                      <input
                        className={inputClass}
                        value={predictionName}
                        onChange={(event) => setPredictionName(event.target.value)}
                        maxLength={255}
                        placeholder="Optional prediction run name"
                      />
                    </label>
                    <label className="mt-3 block text-sm text-slate-300">
                      CSV file (up to 20 MB)
                      <input
                        className={inputClass}
                        type="file"
                        accept=".csv,text/csv"
                        onChange={(event) => void selectPredictionFile(event.target.files?.[0] ?? null)}
                        disabled={predictionBusy}
                      />
                    </label>
                    {predictionFileError && (
                      <p className="mt-2 text-sm text-rose-300" role="alert">{predictionFileError}</p>
                    )}
                    {predictionPreview.length > 0 && (
                      <div className="mt-4 overflow-x-auto">
                        <p className="mb-2 text-xs text-slate-400">
                          Preview · {predictionFile?.name}
                        </p>
                        <table className="min-w-full text-left text-xs">
                          <thead>
                            <tr>
                              {predictionPreview[0].map((heading, index) => (
                                <th className="border-b border-slate-700 px-2 py-2 text-slate-300" key={`${heading}-${index}`}>
                                  {heading || `Column ${index + 1}`}
                                </th>
                              ))}
                            </tr>
                          </thead>
                          <tbody>
                            {predictionPreview.slice(1).map((row, rowIndex) => (
                              <tr className="border-b border-slate-800" key={rowIndex}>
                                {predictionPreview[0].map((_, columnIndex) => (
                                  <td className="max-w-48 truncate px-2 py-2 text-slate-400" key={columnIndex}>
                                    {row[columnIndex] ?? ''}
                                  </td>
                                ))}
                              </tr>
                            ))}
                          </tbody>
                        </table>
                        {selectedModel && missingPredictionFeatures.length > 0 && (
                          <p className="mt-2 text-sm text-rose-300" role="alert">
                            Missing required feature columns:{' '}
                            {missingPredictionFeatures.map((feature) => feature.name).join(', ')}
                          </p>
                        )}
                      </div>
                    )}
                    {predictionBusy && (
                      <p className="mt-3 text-sm text-cyan-200" role="status">
                        Processing prediction batch…
                      </p>
                    )}
                    <button
                      className={`${buttonClass} mt-4`}
                      disabled={
                        !selectedModel ||
                        !predictionFile ||
                        missingPredictionFeatures.length > 0 ||
                        predictionBusy ||
                        Boolean(predictionFileError) ||
                        predictionPreview.length < 2
                      }
                    >
                      {predictionBusy ? 'Predicting…' : 'Run predictions'}
                    </button>
                  </form>
                  )}
              </div>

            </section>
          )}

          {activePage === 'notifications' && organizationId && (
            <NotificationCentre token={token} organizationId={organizationId} />
          )}

          {activePage === 'notifications-manage' && organizationId && hasPermission('manage_notifications') && (
            <NotificationsManage token={token} organizationId={organizationId} />
          )}

          {activePage === 'announcements' && organizationId && (
            <AnnouncementsPanel token={token} organizationId={organizationId} />
          )}

          {activePage === 'announcements-manage' && organizationId && hasPermission('manage_announcements') && (
            <AnnouncementsManage token={token} organizationId={organizationId} />
          )}

          {activePage === 'prediction-history' && organizationId && hasPermission('view_prediction_history') && (
            <div className="space-y-6">
              <PredictionHistory
                runs={predictionRuns}
                models={predictionModels}
                page={predictionHistoryMeta.current_page}
                lastPage={predictionHistoryMeta.last_page}
                total={predictionHistoryMeta.total}
                busy={predictionHistoryBusy}
                error={predictionHistoryError}
                search={predictionHistorySearch}
                status={predictionHistoryStatus}
                modelId={predictionHistoryModelId}
                onSearch={(value) => { setPredictionHistorySearch(value); setPredictionHistoryPage(1) }}
                onStatus={(value) => { setPredictionHistoryStatus(value); setPredictionHistoryPage(1) }}
                onModel={(value) => { setPredictionHistoryModelId(value); setPredictionHistoryPage(1) }}
                onPage={(value) => { setPredictionHistoryPage(value); void refreshPredictionHistory(value).catch((e: Error) => setPredictionHistoryError(e.message)) }}
                onApply={() => { setPredictionHistoryPage(1); void refreshPredictionHistory(1).catch((e: Error) => setPredictionHistoryError(e.message)) }}
                onRefresh={() => void refreshPredictionHistory().catch((e: Error) => setPredictionHistoryError(e.message))}
                onOpen={(run) => void openPredictionRun(run)}
              />
              {selectedPrediction && (
                <PredictionDetail
                  details={selectedPrediction}
                  busy={predictionDetailBusy}
                  onBack={() => setSelectedPrediction(null)}
                  onExport={() => void exportPrediction(selectedPrediction.prediction_run)}
                  exportBusy={exportBusy || isPending('prediction-export')}
                />
              )}
            </div>
          )}

          {activePage === 'training-jobs' && organizationId && hasPermission('view_models') && (
            <TrainingJobsWorkspace token={token ?? ''} organizationId={organizationId} hasPermission={hasPermission} />
          )}

          {activePage === 'models' && hasPermission('view_models') && (
            <section className="rounded-2xl border border-slate-800 bg-slate-900 p-5">
              <div className="flex items-center justify-between"><h2 className="text-lg font-semibold text-white">Trained models</h2>
                <button type="button" className="rounded-lg border border-slate-700 px-3 py-1.5 text-sm text-slate-200" onClick={() => navigateWorkspace('predictions')}>Open Prediction Studio</button></div>
              {predictionModels.length === 0 ? <p className="mt-3 text-sm text-slate-400">No completed models yet. Train a model first.</p> : (
                <div className="mt-3 overflow-x-auto"><table className="min-w-full text-left text-sm"><thead><tr className="border-b border-slate-800 text-slate-400"><th className="px-2 py-2">Model</th><th className="px-2 py-2">Algorithm</th><th className="px-2 py-2">Problem</th><th className="px-2 py-2">Target</th><th className="px-2 py-2">Project</th><th className="px-2 py-2">Dataset</th><th className="px-2 py-2">Samples train/test</th><th className="px-2 py-2">Key metric</th><th className="px-2 py-2">Trained</th></tr></thead>
                  <tbody>{predictionModels.map((m) => <tr key={m.id} className="border-b border-slate-900"><td className="px-2 py-2 text-white">{m.name}<button type="button" className="mt-1 block text-xs text-cyan-300 hover:text-cyan-200" onClick={() => setModelHistoryModel(m)}>History</button></td><td className="px-2 py-2 text-slate-300">{m.algorithm}</td><td className="px-2 py-2 capitalize text-slate-300">{m.problem_type}</td><td className="px-2 py-2 text-slate-300">{m.target_column}</td><td className="px-2 py-2 text-slate-400">{m.project_name ?? '—'}</td><td className="px-2 py-2 text-slate-400">{m.dataset_name ?? '—'}</td><td className="px-2 py-2 text-slate-400">{m.training_rows ?? '—'} / {m.test_rows ?? '—'}</td><td className="px-2 py-2 text-slate-400">{m.problem_type === 'regression' ? `R² ${Number(m.metrics.r2 ?? NaN).toFixed(3)}` : `F1 ${Number(m.metrics.f1_weighted ?? NaN).toFixed(3)}`}</td><td className="px-2 py-2 text-slate-500">{m.trained_at ? new Date(m.trained_at).toLocaleString() : '—'}</td></tr>)}</tbody></table></div>
              )}
            </section>
          )}

          {activePage === 'reports' && organizationId && hasPermission('view_reports') && (
            <ReportsWorkspace token={token} organizationId={organizationId} datasets={orgDatasets} hasPermission={hasPermission} organizationName={activeOrganization?.name} />
          )}

          {activePage === 'help' && <HelpCenter />}

          {activePage === 'company' && activeOrganization && (
            <section className="rounded-2xl border border-slate-800 bg-slate-900 p-6">
              <h2 className="text-xl font-semibold text-white">Company Profile</h2>
              <p className="mt-1 text-sm text-slate-400">
                Created {new Date(activeOrganization.created_at).toLocaleDateString()} · {activeOrganization.timezone || 'UTC'}
              </p>
              {hasPermission('edit_company_profile') ? (
                <form className="mt-5 grid gap-4 md:grid-cols-2" key={organizationId} onSubmit={submitCompanyProfile}>
                  <label className="text-sm text-slate-300">
                    Company name
                    <input className={inputClass} name="name" defaultValue={activeOrganization.name} required />
                  </label>
                  <label className="text-sm text-slate-300">
                    Logo URL
                    <input className={inputClass} name="logo_url" type="url" defaultValue={activeOrganization.logo_url ?? ''} />
                  </label>
                  <label className="text-sm text-slate-300">
                    Industry
                    <input className={inputClass} name="industry" defaultValue={activeOrganization.industry ?? ''} />
                  </label>
                  <label className="text-sm text-slate-300">
                    Contact email
                    <input className={inputClass} name="contact_email" type="email" defaultValue={activeOrganization.contact_email ?? ''} />
                  </label>
                  <label className="text-sm text-slate-300">
                    Phone
                    <input className={inputClass} name="phone" defaultValue={activeOrganization.phone ?? ''} />
                  </label>
                  <label className="text-sm text-slate-300">
                    Timezone
                    <input className={inputClass} name="timezone" defaultValue={activeOrganization.timezone || 'UTC'} required />
                  </label>
                  <label className="text-sm text-slate-300 md:col-span-2">
                    Address
                    <input className={inputClass} name="address" defaultValue={activeOrganization.address ?? ''} />
                  </label>
                  <label className="text-sm text-slate-300 md:col-span-2">
                    Description
                    <textarea className={inputClass} name="description" rows={4} defaultValue={activeOrganization.description ?? ''} />
                  </label>
                  <div className="md:col-span-2">
                    <button className={buttonClass} disabled={isPending('company-profile-save')}>
                      {isPending('company-profile-save') ? 'Saving…' : 'Save company profile'}
                    </button>
                  </div>
                </form>
              ) : (
                <dl className="mt-5 grid gap-4 text-sm md:grid-cols-2">
                  {activeOrganization.logo_url && (
                    <div className="md:col-span-2">
                      <dt className="text-slate-400">Logo</dt>
                      <dd className="mt-2"><img className="max-h-20 max-w-48 rounded" src={activeOrganization.logo_url} alt={`${activeOrganization.name} logo`} referrerPolicy="no-referrer" /></dd>
                    </div>
                  )}
                  {[
                    ['Industry', activeOrganization.industry],
                    ['Contact email', activeOrganization.contact_email],
                    ['Phone', activeOrganization.phone],
                    ['Address', activeOrganization.address],
                    ['Description', activeOrganization.description],
                  ].map(([label, value]) => (
                    <div key={label}>
                      <dt className="text-slate-400">{label}</dt>
                      <dd className="mt-1 whitespace-pre-wrap text-slate-100">{value || 'Not provided'}</dd>
                    </div>
                  ))}
                </dl>
              )}
            </section>
          )}

          {activePage === 'users' && (
            <section className="space-y-4">
              <div className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-slate-800 bg-slate-900 p-4">
                <div><h2 className="text-xl font-semibold text-white">Users</h2><p className="mt-1 text-sm text-slate-400">Only members of this company are listed here.</p></div>
                {hasPermission('manage_users') && <button type="button" className="rounded-lg bg-cyan-500 px-4 py-2 text-sm font-semibold text-slate-950 hover:bg-cyan-300" onClick={() => { setEditingMember(null); setUserModalOpen(true) }}>Add New User</button>}
              </div>

              <div className="overflow-x-auto rounded-2xl border border-slate-800 bg-slate-900">
                <table className="w-full text-left text-sm">
                  <thead className="border-b border-slate-800 text-xs uppercase tracking-wide text-slate-500"><tr><th className="px-4 py-3">Name</th><th className="px-4 py-3">Email</th><th className="px-4 py-3">Role</th><th className="px-4 py-3">Status</th><th className="px-4 py-3">Actions</th></tr></thead>
                  <tbody className="divide-y divide-slate-800">
                    {members.length === 0 && <tr><td className="px-4 py-4 text-slate-400" colSpan={5}>No users yet.</td></tr>}
                    {members.map((member) => <tr key={member.id}>
                      <td className="px-4 py-3 font-medium text-white">{member.name}</td>
                      <td className="px-4 py-3 text-slate-300">{member.email}</td>
                      <td className="px-4 py-3 capitalize text-slate-300">{member.role.replace('organization_', '').replace('_', ' ')}</td>
                      <td className="px-4 py-3"><span className={member.status === 'active' ? 'text-emerald-300' : 'text-amber-300'}>{member.status === 'active' ? 'Active' : 'Inactive'}</span>{(member.membership_status ?? 'active') !== 'active' && <span className="ml-2 text-xs text-slate-500">{member.membership_status}</span>}</td>
                      <td className="px-4 py-3"><div className="flex flex-wrap gap-2">
                        {hasPermission('manage_users') && <button type="button" className="rounded-lg border border-slate-700 px-3 py-1.5 text-xs text-slate-200 hover:bg-slate-800" onClick={() => { setEditingMember(member); setUserModalOpen(true) }}>Edit</button>}
                        {hasPermission('manage_users') && (member.membership_status ?? 'active') === 'active' && member.role !== 'organization_owner' && (isOrganizationOwner || member.role === 'organization_member') && <button className="rounded-lg border border-rose-900 px-3 py-1.5 text-xs text-rose-300 disabled:cursor-not-allowed disabled:opacity-50" disabled={isPending(`member-revoke:${member.id}`)} onClick={() => setMemberDeleteTarget(member)}>{isPending(`member-revoke:${member.id}`) ? 'Revoking?' : 'Revoke access'}</button>}
                      </div></td>
                    </tr>)}
                  </tbody>
                </table>
              </div>

              {userModalOpen && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog" aria-modal="true" aria-label={editingMember ? 'Edit user' : 'Add new user'}>
                  <form key={editingMember?.id ?? 'new'} onSubmit={editingMember ? submitEditUser : submitCreateUser} className="grid w-full max-w-lg gap-3 rounded-2xl border border-slate-800 bg-slate-900 p-5">
                    <h3 className="font-semibold text-white sm:col-span-2">{editingMember ? 'Edit User' : 'Add New User'}</h3>
                    <label className="text-sm text-slate-300">Name<input className="mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-slate-100" name="name" defaultValue={editingMember?.name ?? ''} required /></label>
                    <label className="text-sm text-slate-300">Email<input className="mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-slate-100" name="email" type="email" defaultValue={editingMember?.email ?? ''} required /></label>
                    {!editingMember && <label className="text-sm text-slate-300">Password<input className="mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-slate-100" name="password" type="password" minLength={8} required autoComplete="new-password" /></label>}
                    {hasPermission('manage_users') && hasPermission('assign_roles') && <label className="text-sm text-slate-300">Role
                      <select className="mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-slate-100" name="role" defaultValue={editingMember?.role ?? 'organization_member'}>
                        <option value="organization_member">Member</option>
                        {isOrganizationOwner && <option value="organization_admin">Administrator</option>}
                        {isOrganizationOwner && <option value="organization_owner">Owner</option>}
                        {(companyPermissions?.roles ?? []).filter((r) => !r.is_system).map((r) => <option key={r.role} value={r.role}>{r.role}</option>)}
                      </select></label>}
                    <label className="text-sm text-slate-300">Status
                      <select className="mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-slate-100" name="status" defaultValue={editingMember?.status ?? 'active'}>
                        <option value="active">Active</option>
                        <option value="inactive">Inactive</option>
                      </select></label>
                    {error && <p className="text-sm text-rose-300" role="alert">{error}</p>}
                    <div className="flex items-center gap-3">
                      <button className="rounded-lg bg-cyan-500 px-4 py-2 text-sm font-semibold text-slate-950 hover:bg-cyan-300 disabled:cursor-not-allowed disabled:opacity-50" disabled={isPending(editingMember ? `user-edit:${editingMember.id}` : 'user-create')} type="submit">{editingMember ? 'Save' : 'Add New User'}</button>
                      <button type="button" className="rounded-lg border border-slate-700 px-4 py-2 text-sm text-slate-200" onClick={() => { setUserModalOpen(false); setEditingMember(null) }}>Cancel</button>
                    </div>
                  </form>
                </div>
              )}
            </section>
          )}

          {activePage === 'users-invitations' && (
            <section className="space-y-6 rounded-2xl border border-slate-800 bg-slate-900 p-6">
              <h2 className="text-xl font-semibold text-white">Invitations</h2>
              {hasPermission('invite_users') && (
                <form className="rounded-xl border border-slate-800 bg-slate-950 p-4" onSubmit={submitInvitation}>
                  <h3 className="font-semibold text-white">Invite a user</h3>
                  <label className="mt-3 block text-sm text-slate-300">Email<input className="mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-slate-100" name="email" type="email" required /></label>
                  <label className="mt-3 block text-sm text-slate-300">Role
                    <select className="mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-slate-100" name="role" defaultValue="organization_member">
                      <option value="organization_member">Member</option>
                      {isOrganizationOwner && <option value="organization_admin">Administrator</option>}
                    </select></label>
                  <button className="mt-4 rounded-lg bg-cyan-500 px-4 py-2 text-sm font-semibold text-slate-950 hover:bg-cyan-300 disabled:cursor-not-allowed disabled:opacity-50" disabled={isPending('invitation-send')}>{isPending('invitation-send') ? 'Sending invitation?' : 'Send invitation'}</button>
                </form>
              )}
              {hasPermission('manage_users') && (
                <div><h3 className="font-semibold text-white">Pending invitations</h3>
                  {organizationInvitations.length === 0 ? <p className="mt-3 text-sm text-slate-400">No pending invitations.</p> : <ul className="mt-3 divide-y divide-slate-800">{organizationInvitations.map((invitation) => <li className="flex items-center justify-between gap-3 py-3" key={invitation.id}><div><p className="text-sm text-white">{invitation.email}</p><p className="text-xs capitalize text-slate-400">{invitation.role.replace('organization_', '').replace('_', ' ')}</p></div><button className="text-sm text-rose-300 disabled:opacity-50" disabled={isPending(`invitation-revoke:${invitation.id}`)} onClick={() => setInvitationDeleteTarget(invitation)}>{isPending(`invitation-revoke:${invitation.id}`) ? 'Revoking?' : 'Revoke'}</button></li>)}</ul>}
                </div>
              )}
            </section>
          )}

          {activePage === 'permissions' && organizationId && hasPermission('assign_roles') && (
            <section className="rounded-2xl border border-slate-800 bg-slate-900 p-6">
              <h2 className="text-xl font-semibold text-white">Roles & Permissions</h2>
              <p className="mt-1 text-sm text-slate-400">
                Your role: <span className="capitalize text-slate-200">{companyPermissions?.current_role.replace('organization_', '').replace('_', ' ') ?? activeOrganization?.role}</span>
              </p>
              <RoleEditor token={token} organizationId={organizationId} roles={companyPermissions?.roles ?? []} permissionModules={companyPermissions?.permission_modules ?? {}} canManage={hasPermission('manage_users') && hasPermission('assign_roles')} onChange={refreshPermissions} />
            </section>
          )}

          {activePage === 'settings' && activeOrganization && (
            <section className="max-w-2xl rounded-2xl border border-slate-800 bg-slate-900 p-6">
              <h2 className="text-xl font-semibold text-white">Company Settings</h2>
              <p className="mt-2 text-sm text-slate-400">
                Organization owners control company registration settings. Current status: {activeOrganization.status}.
              </p>
              {hasPermission('manage_company_settings') ? (
                <form className="mt-5" key={`${organizationId}-${activeOrganization.registration_policy}`} onSubmit={submitCompanySettings}>
                  <label className="block text-sm text-slate-300">
                    Registration policy
                    <select className={inputClass} name="registration_policy" defaultValue={activeOrganization.registration_policy}>
                      <option value="open">Open</option>
                      <option value="admin_approval">Administrator approval</option>
                      <option value="invite_only">Invite only</option>
                    </select>
                  </label>
                  <fieldset className="mt-4 space-y-2">
                    <legend className="text-sm text-slate-300">Features</legend>
                    <label className="flex items-center gap-2 text-sm text-slate-300">
                      <input type="checkbox" name="announcements_enabled" defaultChecked={activeOrganization.settings?.announcements_enabled !== false} />
                      Enable company announcements
                    </label>
                    <label className="flex items-center gap-2 text-sm text-slate-300">
                      <input type="checkbox" name="notifications_enabled" defaultChecked={activeOrganization.settings?.notifications_enabled !== false} />
                      Enable system notifications (essential security notifications are always delivered)
                    </label>
                  </fieldset>
                  <button className={`${buttonClass} mt-4`} disabled={isPending('company-settings-save')}>
                    {isPending('company-settings-save') ? 'Saving…' : 'Save settings'}
                  </button>
                </form>
              ) : (
                <p className="mt-4 text-sm text-slate-400">Only the organization owner can change these settings.</p>
              )}
            </section>
          )}
        </>
      )}
        </div>
      </div>
      {modelHistoryModel && organizationId && hasPermission('view_models') && (
        <ModelHistory
          model={modelHistoryModel}
          token={token ?? ''}
          organizationId={organizationId}
          canViewHistory={hasPermission('view_prediction_history')}
          onClose={() => setModelHistoryModel(null)}
          onOpenTrainingJob={() => { setModelHistoryModel(null); setActivePage('training-jobs'); routerNavigate(`/training-jobs/${encodeURIComponent(modelHistoryModel.id)}`) }}
          onOpenPrediction={(run) => { setModelHistoryModel(null); void openPredictionRun(run) }}
        />
      )}

      {datasetPendingDelete && (
        <DatasetDeletionDialog
          datasetName={datasetPendingDelete.name}
          usage={datasetPendingDelete.usage}
          blockedReason={datasetPendingDelete.can_delete ? null : datasetPendingDelete.deletion_reason ?? datasetPendingDelete.usage?.status ?? 'Deletion restricted.'}
          busy={datasetDeletionBusy}
          error={datasetDeletionFeedback}
          onCancel={() => { if (!datasetDeletionBusy) { setDatasetPendingDelete(null); setDatasetDeletionFeedback('') } }}
          onConfirm={() => void deleteDataset(datasetPendingDelete)}
        />
      )}
      {memberDeleteTarget && <ConfirmationDialog title={`Delete access for ${memberDeleteTarget.name}?`} itemName={memberDeleteTarget.name} description="This member's access will be revoked; existing audit history is retained. This cannot be undone." busy={isPending(`member-revoke:${memberDeleteTarget.id}`)} onCancel={() => setMemberDeleteTarget(null)} onConfirm={() => void revokeMember(memberDeleteTarget)} />}
      {invitationDeleteTarget && <ConfirmationDialog title={`Delete invitation for ${invitationDeleteTarget.email}?`} itemName={invitationDeleteTarget.email} description="This pending invitation will be revoked and can no longer be accepted." busy={isPending(`invitation-revoke:${invitationDeleteTarget.id}`)} onCancel={() => setInvitationDeleteTarget(null)} onConfirm={() => void revokeInvitation(invitationDeleteTarget)} />}
    </main>
  )
}

export default App

