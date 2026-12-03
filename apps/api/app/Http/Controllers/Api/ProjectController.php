<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\DuplicateTrainingSubmission;
use App\Http\Controllers\Controller;
use App\Models\Dataset;
use App\Models\MlJob;
use App\Models\Organization;
use App\Models\Project;
use App\Services\MlJobService;
use App\Services\OrganizationAccessService;
use Illuminate\Http\Request;

class ProjectController extends Controller
{
    public function __construct(
        private readonly MlJobService $mlJobService,
        private readonly OrganizationAccessService $access,
    ) {}

    public function index(Request $request)
    {
        $organizationIds = $request->user()->organizationMemberships()
            ->where('status', 'active')
            ->pluck('organization_id');

        $projects = Project::query()
            ->whereIn('organization_id', $organizationIds)
            ->withCount('datasets')
            ->orderByDesc('created_at')
            ->get();

        return response()->json($projects->map(fn (Project $project) => [
            'id' => $project->id,
            'organization_id' => $project->organization_id,
            'name' => $project->name,
            'description' => $project->description,
            'status' => $project->status,
            'dataset_count' => $project->datasets_count,
            'created_at' => $project->created_at?->toISOString(),
        ]));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'organization_id' => ['required', 'exists:organizations,id'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
        ]);

        $organization = Organization::query()->findOrFail($validated['organization_id']);
        $membership = $this->access->membership($request->user(), $organization);

        if (! $membership || ! $this->access->allows($membership, 'manage_projects')) {
            return response()->json(['message' => 'You are not authorized to create projects.'], 403);
        }

        $project = Project::query()->create([
            'organization_id' => $validated['organization_id'],
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'status' => 'draft',
        ]);

        return response()->json([
            'message' => 'Project created successfully.',
            'project' => [
                'id' => $project->id,
                'organization_id' => $project->organization_id,
                'name' => $project->name,
                'description' => $project->description,
                'status' => $project->status,
            ],
        ], 201);
    }

    public function show(Request $request, Project $project)
    {
        if (! $request->user()->organizationMemberships()->where('organization_id', $project->organization_id)->where('status', 'active')->exists()) {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        return response()->json([
            'id' => $project->id,
            'organization_id' => $project->organization_id,
            'name' => $project->name,
            'description' => $project->description,
            'status' => $project->status,
            'dataset_count' => $project->datasets()->count(),
        ]);
    }

    public function jobs(Request $request, Project $project)
    {
        $membership = $this->access->membership($request->user(), $project->organization);
        if (! $membership || ! $this->access->allows($membership, 'view_models')) {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        return response()->json(
            $project->jobs()->with(['dataset', 'project'])->orderByDesc('created_at')->get()->map(fn ($job) => [
                'id' => $job->id,
                'name' => $job->model_name,
                'status' => $job->status,
                'job_type' => $job->job_type,
                'model_name' => $job->model_name,
                'target_column' => $job->target_column,
                'organization_id' => $job->organization_id,
                'project_id' => $job->project_id,
                'dataset_id' => $job->dataset_id,
                'dataset' => $job->dataset?->name,
                'params' => $this->mlJobService->safeParams(is_array($job->params) ? $job->params : []),
                'result' => $this->mlJobService->safeResult($job->result),
                'error_message' => $job->error_message,
                'queued_at' => $job->queued_at?->toISOString(),
                'started_at' => $job->started_at?->toISOString(),
                'finished_at' => $job->finished_at?->toISOString(),
                'created_at' => $job->created_at?->toISOString(),
            ])
        );
    }

    public function organizationJobs(Request $request, Organization $organization)
    {
        $membership = $this->access->membership($request->user(), $organization);
        if (! $membership || ! $this->access->allows($membership, 'view_models')) {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $perPage = max(1, min((int) $request->query('per_page', 20), 100));
        $page = max(1, (int) $request->query('page', 1));
        $query = MlJob::query()->where('organization_id', $organization->id)->where('job_type', 'training')->with(['dataset', 'project']);

        if ($request->filled('search')) {
            $search = trim((string) $request->query('search'));
            $query->where(function ($query) use ($search): void {
                $query->where('model_name', 'like', "%{$search}%")
                    ->orWhere('target_column', 'like', "%{$search}%")
                    ->orWhereHas('dataset', fn ($dataset) => $dataset->where('name', 'like', "%{$search}%"))
                    ->orWhereHas('project', fn ($project) => $project->where('name', 'like', "%{$search}%"));
            });
        }
        if ($request->filled('status')) {
            $query->where('status', (string) $request->query('status'));
        }
        if ($request->filled('problem_type')) {
            $query->where('result->problem_type', (string) $request->query('problem_type'));
        }
        if ($request->filled('algorithm')) {
            $query->where('result->estimator', (string) $request->query('algorithm'));
        }
        if ($request->filled('dataset_id')) {
            $query->where('dataset_id', (string) $request->query('dataset_id'));
        }
        if ($request->filled('project_id')) {
            $query->where('project_id', (string) $request->query('project_id'));
        }
        if ($request->filled('from')) {
            $query->where('created_at', '>=', (string) $request->query('from'));
        }
        if ($request->filled('to')) {
            $query->where('created_at', '<=', (string) $request->query('to'));
        }

        $sort = in_array($request->query('sort'), ['created_at', 'model_name', 'status', 'target_column'], true) ? (string) $request->query('sort') : 'created_at';
        $order = $request->query('order') === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sort, $order)->orderByDesc('id');
        $jobs = $query->paginate($perPage, ['*'], 'page', $page);
        $jobs->setCollection($jobs->getCollection()->map(fn ($job) => $this->mlJobService->summary($job))->values());

        return response()->json($jobs);
    }

    public function organizationJob(Request $request, Organization $organization, string $job)
    {
        $membership = $this->access->membership($request->user(), $organization);
        if (! $membership || ! $this->access->allows($membership, 'view_models')) {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $model = MlJob::query()->where('organization_id', $organization->id)->where('job_type', 'training')->with(['dataset', 'project'])->whereKey($job)->first();
        if (! $model) {
            return response()->json(['message' => 'Training job not found.'], 404);
        }

        return response()->json($this->mlJobService->detail($model));
    }

    public function projectJob(Request $request, Project $project, string $job)
    {
        $membership = $this->access->membership($request->user(), $project->organization);
        if (! $membership || ! $this->access->allows($membership, 'view_models')) {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $model = $project->jobs()->where('job_type', 'training')->with(['dataset', 'project'])->whereKey($job)->first();
        if (! $model) {
            return response()->json(['message' => 'Training job not found.'], 404);
        }

        return response()->json($this->mlJobService->detail($model));
    }

    public function prepare(Request $request, Project $project)
    {
        $membership = $this->access->membership($request->user(), $project->organization);
        if (! $membership || ! $this->access->allows($membership, 'train_models')) {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $validated = $request->validate([
            'dataset_id' => ['required', 'exists:datasets,id'],
            'target_column' => ['required', 'string', 'max:255'],
            'algorithm' => ['nullable', 'string', 'in:classification,regression'],
            'features' => ['nullable', 'array'],
            'features.*' => ['required', 'string'],
            'preparation' => ['nullable', 'array'],
            'preparation.duplicate_handling' => ['sometimes', 'string', 'in:keep,remove_duplicates'],
            'preparation.missing' => ['sometimes', 'array'],
            'preparation.missing.*' => ['string', 'in:mean,median,remove_rows,most_frequent'],
            'preparation.type_overrides' => ['sometimes', 'array'],
            'preparation.type_overrides.*' => ['string', 'in:numeric,categorical'],
            'temporal_validation' => ['nullable', 'array'],
        ]);

        $this->assertPreparationMapsAreObjects($request, 'preparation');

        $dataset = Dataset::query()->where('organization_id', $project->organization_id)->findOrFail($validated['dataset_id']);
        $metadata = is_array($dataset->metadata) ? $dataset->metadata : [];
        $datasetColumns = array_values(array_filter($metadata['columns'] ?? [], fn ($column) => is_string($column) && $column !== ''));
        $targetColumn = $validated['target_column'];
        if ($datasetColumns !== [] && ! in_array($targetColumn, $datasetColumns, true)) {
            return response()->json(['valid' => false, 'errors' => ['The target column is not present in this dataset.'], 'warnings' => []], 422);
        }
        $featureCandidates = array_values(array_diff($datasetColumns, [$targetColumn]));
        $selectedFeatures = $validated['features'] ?? $featureCandidates;
        if (! is_array($selectedFeatures) || $selectedFeatures === [] || in_array($targetColumn, $selectedFeatures, true)) {
            return response()->json(['valid' => false, 'errors' => ['Select at least one valid feature and a target distinct from features.'], 'warnings' => []], 422);
        }
        if ($datasetColumns !== [] && array_diff($selectedFeatures, $featureCandidates) !== []) {
            return response()->json(['valid' => false, 'errors' => ['Unknown or ineligible feature column.'], 'warnings' => []], 422);
        }

        $prepareParams = ['features' => array_values($selectedFeatures), 'preparation' => $validated['preparation'] ?? []];
        if (array_key_exists('temporal_validation', $validated)) {
            $prepareParams['temporal_validation'] = $validated['temporal_validation'];
        }

        return response()->json($this->mlJobService->prepare(
            $project,
            $dataset,
            $targetColumn,
            $prepareParams,
            $validated['algorithm'] ?? null,
        ));
    }

    public function train(Request $request, Project $project)
    {
        $membership = $this->access->membership($request->user(), $project->organization);

        if (! $membership || ! $this->access->allows($membership, 'train_models')) {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $validated = $request->validate([
            'dataset_id' => ['required', 'exists:datasets,id'],
            'model_name' => ['required', 'string', 'max:255'],
            'target_column' => ['required', 'string', 'max:255'],
            'algorithm' => ['nullable', 'string', 'max:255'],
            'params' => ['nullable', 'array'],
            'params.estimator' => ['nullable', 'string', 'max:255'],
            'params.business_objective' => ['nullable', 'string', 'max:2000'],
            'params.problem_type_reason' => ['nullable', 'string', 'max:2000'],
            'params.algorithm_reason' => ['nullable', 'string', 'max:2000'],
            'params.suggested_config' => ['nullable', 'array'],
            'params.features' => ['nullable', 'array'],
            'params.features.*' => ['required', 'string'],
            'params.preparation' => ['nullable', 'array'],
            'params.preparation.duplicate_handling' => ['sometimes', 'string', 'in:keep,remove_duplicates'],
            'params.preparation.missing' => ['sometimes', 'array'],
            'params.preparation.missing.*' => ['string', 'in:mean,median,remove_rows,most_frequent'],
            'params.preparation.type_overrides' => ['sometimes', 'array'],
            'params.preparation.type_overrides.*' => ['string', 'in:numeric,categorical'],
            'params.temporal_validation' => ['nullable', 'array'],
        ]);

        $this->assertPreparationMapsAreObjects($request, 'params.preparation');

        $dataset = Dataset::query()
            ->where('organization_id', $project->organization_id)
            ->findOrFail($validated['dataset_id']);

        $params = $validated['params'] ?? [];
        $targetColumn = $validated['target_column'];
        $metadata = is_array($dataset->metadata) ? $dataset->metadata : [];
        $datasetColumns = array_values(array_filter($metadata['columns'] ?? [], fn ($column) => is_string($column) && $column !== ''));
        $featureCandidates = array_values(array_diff($datasetColumns, [$targetColumn]));
        $selectedFeatures = $featureCandidates;
        $explicitFeatures = array_key_exists('features', $params);

        if ($datasetColumns !== [] && ! in_array($targetColumn, $datasetColumns, true)) {
            return response()->json(['message' => 'The target column is not present in this dataset.'], 422);
        }

        if (array_key_exists('features', $params)) {
            if (! is_array($params['features']) || $params['features'] === []) {
                return response()->json(['message' => 'Select at least one feature column.'], 422);
            }

            $requestedFeatures = array_values(array_unique(array_filter($params['features'], fn ($feature) => is_string($feature) && $feature !== '')));
            if ($requestedFeatures === []) {
                return response()->json(['message' => 'Select at least one feature column.'], 422);
            }
            if (in_array($targetColumn, $requestedFeatures, true)) {
                return response()->json(['message' => 'The target column cannot also be a feature.'], 422);
            }

            if ($datasetColumns !== []) {
                $unknownFeatures = array_values(array_diff($requestedFeatures, $featureCandidates));
                if ($unknownFeatures !== []) {
                    return response()->json(['message' => 'Unknown or ineligible feature column(s): '.implode(', ', $unknownFeatures)], 422);
                }
            }

            $selectedFeatures = $requestedFeatures;
        }

        if ($datasetColumns !== [] && $selectedFeatures === []) {
            return response()->json(['message' => 'Select at least one eligible feature column.'], 422);
        }

        if ($datasetColumns !== [] || $explicitFeatures) {
            $params['features'] = $selectedFeatures;
        }

        try {
            $job = $this->mlJobService->submit(
                $project,
                $dataset,
                $validated['model_name'],
                $targetColumn,
                $params,
                $validated['algorithm'] ?? null,
                $request->user()->id,
            );
        } catch (DuplicateTrainingSubmission $error) {
            return response()->json(['message' => $error->getMessage(), 'duplicate' => true, 'job_id' => $error->jobId], 409);
        }

        $jobData = [
            'id' => $job->id,
            'project_id' => $job->project_id,
            'dataset_id' => $job->dataset_id,
            'status' => $job->status,
            'model_name' => $job->model_name,
            'target_column' => $job->target_column,
            'result' => $this->mlJobService->safeResult($job->result),
        ];

        if ($job->status === 'completed') {
            return response()->json([
                'message' => 'Training job completed successfully.',
                'job' => $jobData,
            ], 201);
        }

        $message = is_string($job->error_message) && $job->error_message !== ''
            ? $job->error_message
            : 'Training failed safely; retry is allowed.';
        $jobData['error_message'] = $message;

        return response()->json([
            'message' => $message,
            'job_id' => $job->id,
            'job' => $jobData,
        ], 422);
    }

    private function assertPreparationMapsAreObjects(Request $request, string $prefix): void
    {
        $raw = json_decode($request->getContent(), false);
        if (! is_object($raw)) {
            return;
        }

        $preparation = data_get($raw, $prefix);
        if (! $preparation instanceof \stdClass) {
            return;
        }

        foreach (['missing', 'type_overrides'] as $key) {
            if (property_exists($preparation, $key) && ! ($preparation->{$key} instanceof \stdClass)) {
                abort(422, $key.' must be an object.');
            }
        }
    }
}
