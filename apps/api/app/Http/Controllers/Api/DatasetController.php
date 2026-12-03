<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDatasetRequest;
use App\Models\Dataset;
use App\Models\DatasetActivityLog;
use App\Models\MlJob;
use App\Models\Organization;
use App\Models\PredictionRun;
use App\Models\SavedReport;
use App\Services\DatasetAnalysisService;
use App\Services\OrganizationAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class DatasetController extends Controller
{
    public function __construct(
        private readonly DatasetAnalysisService $datasetAnalysisService,
        private readonly OrganizationAccessService $access,
    ) {}

    public function index(Request $request)
    {
        $organizationIds = $request->user()->organizationMemberships()
            ->where('status', 'active')
            ->pluck('organization_id');

        $canDeleteByOrganization = $request->user()->organizationMemberships()
            ->where('status', 'active')
            ->whereIn('organization_id', $organizationIds)
            ->get()
            ->mapWithKeys(fn ($membership) => [$membership->organization_id => $this->access->allows($membership, 'delete_datasets')]);

        $datasets = Dataset::query()
            ->with('project')
            ->whereIn('organization_id', $organizationIds)
            ->orderByDesc('created_at')
            ->get();

        return response()->json($datasets->map(function (Dataset $dataset) use ($canDeleteByOrganization): array {
            $usage = $this->dependencySummary($dataset);
            $canDelete = (bool) ($canDeleteByOrganization[$dataset->organization_id] ?? false) && ! $usage['protected'];

            return [
                'id' => $dataset->id,
                'name' => $dataset->name,
                'status' => $dataset->status,
                'organization_id' => $dataset->organization_id,
                'project_id' => $dataset->project_id,
                'project' => $dataset->project?->name,
                'project_name' => $dataset->project?->name,
                'metadata' => $dataset->metadata,
                'created_at' => $dataset->created_at?->toISOString(),
                'updated_at' => $dataset->updated_at?->toISOString(),
                'usage' => $usage,
                'usage_status' => $usage['status'],
                'can_delete' => $canDelete,
                'deletion_restricted' => ! $canDelete,
                'deletion_reason' => $canDelete ? null : $this->deletionReason($usage, (bool) ($canDeleteByOrganization[$dataset->organization_id] ?? false)),
            ];
        }));
    }

    public function show(Request $request, Dataset $dataset)
    {
        $organizationId = $dataset->organization_id;
        $organization = $dataset->organization;
        if (! is_string($organizationId) || $organizationId === '' || $organization === null || $organization->id !== $organizationId) {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $membership = $this->access->membership($request->user(), $organization);
        if ($membership === null || $membership->organization_id !== $organizationId) {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $usage = $this->dependencySummary($dataset);
        $canDelete = $this->access->allows($membership, 'delete_datasets') && ! $usage['protected'];

        return response()->json([
            'id' => $dataset->id,
            'name' => $dataset->name,
            'status' => $dataset->status,
            'organization_id' => $dataset->organization_id,
            'project_id' => $dataset->project_id,
            'project' => $dataset->project?->name,
            'metadata' => $dataset->metadata,
            'created_at' => $dataset->created_at?->toISOString(),
            'usage' => $usage,
            'can_delete' => $canDelete,
            'deletion_reason' => $canDelete ? null : $this->deletionReason($usage, $membership !== null && $this->access->allows($membership, 'delete_datasets')),
        ]);
    }

    public function store(StoreDatasetRequest $request)
    {
        $organization = Organization::query()->findOrFail($request->input('organization_id'));

        $membership = $this->access->membership($request->user(), $organization);

        if (! $membership || ! $this->access->allows($membership, 'upload_datasets')) {
            return response()->json(['message' => 'You are not authorized to upload datasets.'], 403);
        }

        $projectId = $request->input('project_id');
        if ($projectId !== null && $projectId !== '') {
            $projectBelongsToOrganization = $organization->projects()
                ->whereKey($projectId)
                ->exists();

            if (! $projectBelongsToOrganization) {
                return response()->json(['message' => 'Project does not belong to this organization.'], 422);
            }
        } else {
            $projectId = null;
        }

        $file = $request->file('file');
        $originalName = $file->getClientOriginalName();
        $savedFilename = $this->makeUniqueFilename($originalName);
        $savedPath = 'datasets/'.$savedFilename;
        $disk = Storage::disk('local');
        $targetExisted = $disk->exists($savedPath);
        $storageAttempted = false;

        try {
            // Storage must succeed before a Dataset can be created; never overwrite an existing file.
            if ($targetExisted) {
                throw new RuntimeException('Dataset storage target already exists.');
            }
            $storageAttempted = true;
            $storedPath = $disk->putFileAs('datasets', $file, $savedFilename);
            if (! is_string($storedPath) || $storedPath !== $savedPath) {
                throw new RuntimeException('The uploaded file could not be stored.');
            }

            $analysis = $this->datasetAnalysisService->analyze($disk->path($savedPath));

            $dataset = DB::transaction(fn (): Dataset => Dataset::query()->create([
                'organization_id' => $organization->id,
                'project_id' => $projectId,
                'name' => $request->input('name') ?? pathinfo($originalName, PATHINFO_FILENAME),
                'file_path' => $savedPath,
                'status' => 'uploaded',
                'metadata' => $analysis,
            ]));
        } catch (Throwable $error) {
            // Cleanup only a newly attempted target; never remove a pre-existing file.
            if ($storageAttempted && ! $targetExisted) {
                try {
                    $disk->delete($savedPath);
                } catch (Throwable) {
                    // Preserve the original failure and never expose storage details.
                }
            }

            throw $error;
        }

        return response()->json([
            'message' => 'Dataset uploaded and analyzed successfully.',
            'dataset' => [
                'id' => $dataset->id,
                'name' => $dataset->name,
                'status' => $dataset->status,
                'metadata' => $dataset->metadata,
            ],
        ], 201);
    }

    public function destroy(Request $request, Organization $organization, Dataset $dataset)
    {
        if ($dataset->organization_id !== $organization->id) {
            return response()->json(['message' => 'Dataset not found in this organization.'], 404);
        }

        $membership = $this->access->membership($request->user(), $organization);
        if (! $membership || ! $this->access->allows($membership, 'delete_datasets')) {
            $this->recordActivity($organization->id, $dataset->id, $dataset->name, $request->user()->id, 'dataset.delete', 'blocked', 'Permission denied.');

            return response()->json(['message' => 'You are not authorized to delete datasets.'], 403);
        }

        $organizationId = $organization->id;
        $datasetId = $dataset->id;
        $datasetName = $dataset->name;
        $userId = $request->user()->id;
        $originalPath = $this->safeDatasetPath($dataset->file_path);
        $stagedPath = null;
        $fileStaged = false;
        $disk = Storage::disk('local');

        try {
            DB::beginTransaction();

            // Lock the dataset and re-read protected dependencies on every submission; UI state is never trusted.
            $locked = Dataset::query()->where('organization_id', $organizationId)->whereKey($datasetId)->lockForUpdate()->first();
            if (! $locked) {
                throw new RuntimeException('Dataset no longer exists.');
            }

            $usage = $this->dependencySummary($locked);
            if ($usage['protected']) {
                $reason = $this->deletionReason($usage, true);
                DB::rollBack();
                $this->recordActivity($organizationId, $datasetId, $datasetName, $userId, 'dataset.delete', 'blocked', $reason);

                return response()->json(['message' => $reason, 'reason' => $reason, 'usage' => $usage], 409);
            }

            if ($originalPath !== null && $disk->exists($originalPath)) {
                $stagedPath = 'dataset-deletions/'.$datasetId.'-'.(string) Str::uuid();
                if (! $disk->move($originalPath, $stagedPath)) {
                    throw new RuntimeException('The uploaded file could not be staged safely.');
                }
                $fileStaged = true;
            }

            $locked->delete();
            $this->recordActivity($organizationId, $datasetId, $datasetName, $userId, 'dataset.delete', 'success', null);
            DB::commit();
        } catch (Throwable $error) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            if ($fileStaged && $originalPath !== null && $stagedPath !== null) {
                // Best-effort restoration keeps DB metadata and private uploaded file aligned after rollback.
                $disk->move($stagedPath, $originalPath);
            }

            $this->recordActivity($organizationId, $datasetId, $datasetName, $userId, 'dataset.delete', 'failed', 'Dataset deletion could not complete safely.');

            return response()->json(['message' => 'Dataset could not be deleted safely. No partial dataset record was committed.'], 500);
        }

        $fileCleanup = true;
        if ($stagedPath !== null && ! $disk->delete($stagedPath)) {
            // DB is committed and no dataset points at staged content; never expose the private location.
            $fileCleanup = false;
        }

        return response()->json([
            'message' => $fileCleanup ? 'Dataset deleted.' : 'Dataset record deleted; uploaded-file cleanup needs operator follow-up.',
            'deleted' => true,
            'dataset_id' => $datasetId,
            'file_cleanup' => $fileCleanup,
        ]);
    }

    public function activity(Request $request, Organization $organization)
    {
        $membership = $this->access->membership($request->user(), $organization);
        if (! $membership || ! $this->access->allows($membership, 'view_datasets')) {
            return response()->json(['message' => 'You are not authorized to view dataset activity.'], 403);
        }

        $query = DatasetActivityLog::query()
            ->where('organization_id', $organization->id)
            ->orderByDesc('occurred_at');
        if ($request->filled('dataset_id')) {
            $query->where('dataset_id', (string) $request->query('dataset_id'));
        }

        $perPage = max(1, min(100, (int) $request->query('per_page', 50)));
        $events = $query->paginate($perPage, ['*'], 'page', max(1, (int) $request->query('page', 1)));
        $events->setCollection($events->getCollection()->map(fn (DatasetActivityLog $event) => [
            'id' => $event->id,
            'organization_id' => $event->organization_id,
            'dataset_id' => $event->dataset_id,
            'dataset_name' => $event->dataset_name,
            'user_id' => $event->user_id,
            'action' => $event->action,
            'outcome' => $event->outcome,
            'reason' => $event->reason,
            'occurred_at' => $event->occurred_at?->toISOString(),
        ])->values());

        return response()->json($events);
    }

    /**
     * @return array<string, mixed>
     */
    private function dependencySummary(Dataset $dataset): array
    {
        $organizationId = $dataset->organization_id;
        $datasetId = $dataset->id;
        $trainingJobs = MlJob::query()
            ->where('organization_id', $organizationId)
            ->where('dataset_id', $datasetId)
            ->where('job_type', 'training')
            ->get();
        $trainedModels = $trainingJobs->filter(fn (MlJob $job): bool => $this->isUsableModel($job));
        $predictionActivity = PredictionRun::query()
            ->where('organization_id', $organizationId)
            ->whereHas('mlJob', fn ($query) => $query->where('dataset_id', $datasetId))
            ->count();
        $reportCount = SavedReport::query()
            ->where('organization_id', $organizationId)
            ->where('source_type', 'dataset')
            ->where('source_id', $datasetId)
            ->count();
        $hasTraining = $trainingJobs->isNotEmpty();
        $hasTrainedModel = $trainedModels->isNotEmpty();
        $hasPrediction = $predictionActivity > 0;
        $hasReport = $reportCount > 0;
        $protected = $hasTraining || $hasTrainedModel || $hasPrediction || $hasReport;
        $status = $hasTrainedModel && $hasPrediction ? 'Model/prediction activity — deletion blocked'
            : ($hasTrainedModel ? 'Used for training — deletion restricted'
            : ($hasTraining ? 'Training job recorded — deletion restricted'
            : ($hasReport ? 'Report source — deletion restricted' : 'No protected usage — eligible for deletion')));

        return [
            'training_jobs' => $trainingJobs->count(),
            'trained_models' => $trainedModels->count(),
            'prediction_activity' => $predictionActivity,
            'predictions' => $predictionActivity,
            'reports' => $reportCount,
            'has_training' => $hasTraining,
            'has_trained_model' => $hasTrainedModel,
            'has_prediction_activity' => $hasPrediction,
            'has_report' => $hasReport,
            'protected' => $protected,
            'status' => $status,
        ];
    }

    private function isUsableModel(MlJob $job): bool
    {
        $result = $job->result;

        return $job->status === 'completed'
            && is_array($result)
            && ($result['status'] ?? null) === 'completed'
            && ($result['model_id'] ?? null) === $job->id
            && ($result['artifact_path'] ?? null) === $job->id.'.joblib'
            && in_array($result['problem_type'] ?? null, ['regression', 'classification'], true)
            && is_string($result['estimator'] ?? null)
            && is_string($job->target_column);
    }

    /**
     * @param  array<string, mixed>  $usage
     */
    private function deletionReason(array $usage, bool $hasPermission): string
    {
        if (! $hasPermission) {
            return 'You do not have permission to delete datasets.';
        }
        if (($usage['has_trained_model'] ?? false) && ($usage['has_prediction_activity'] ?? false)) {
            return 'This dataset cannot be deleted because it is associated with a trained model and prediction activity. This data is required to preserve the history and traceability of your ML workflow.';
        }
        if ($usage['has_trained_model'] ?? false) {
            return 'This dataset cannot be deleted because it is used to train a model. Training history must remain traceable.';
        }
        if ($usage['has_prediction_activity'] ?? false) {
            return 'This dataset cannot be deleted because prediction activity is associated with models trained on it.';
        }
        if ($usage['has_training'] ?? false) {
            return 'This dataset cannot be deleted because a training job is recorded for it.';
        }
        if ($usage['has_report'] ?? false) {
            return 'This dataset cannot be deleted because saved reports use it as a source.';
        }

        return 'Dataset deletion is unavailable.';
    }

    private function safeDatasetPath(mixed $path): ?string
    {
        if (! is_string($path) || $path === '' || trim($path) !== $path || str_contains($path, "\0")) {
            return null;
        }
        if (! str_starts_with($path, 'datasets/')) {
            return null;
        }
        if (preg_match('/%(?![0-9A-Fa-f]{2})/', $path)) {
            return null;
        }

        // Validate decoded forms too, including repeated encoding, without trusting a URL decoder to sanitize paths.
        $decodedPath = $path;
        for ($depth = 0; $depth < 5; $depth++) {
            $nextPath = rawurldecode($decodedPath);
            if ($nextPath === $decodedPath) {
                break;
            }
            $decodedPath = $nextPath;
            if ($depth === 4) {
                return null;
            }
        }
        if (str_contains($decodedPath, "\0") || preg_match('/[\x00-\x1F\x7F]/', $decodedPath)) {
            return null;
        }
        if (! preg_match('//u', $decodedPath) || $decodedPath !== trim($decodedPath)) {
            return null;
        }
        if (! str_starts_with($decodedPath, 'datasets/')) {
            return null;
        }

        $filename = substr($decodedPath, strlen('datasets/'));
        $rawFilename = substr($path, strlen('datasets/'));
        foreach ([$filename, $rawFilename] as $candidateFilename) {
            if (
                $candidateFilename === '' || trim($candidateFilename) === '' || trim($candidateFilename) !== $candidateFilename
                || $candidateFilename === '.' || $candidateFilename === '..' || str_ends_with($candidateFilename, '.')
                || str_contains($candidateFilename, '/') || str_contains($candidateFilename, '\\')
                || preg_match('/[<>:"|?*]/', $candidateFilename)
                || preg_match('/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.[^.]*)?$/i', $candidateFilename)
                || ! preg_match('//u', $candidateFilename)
            ) {
                return null;
            }
        }

        $disk = Storage::disk('local');
        $root = $disk->path('datasets');
        $canonicalRoot = realpath($root);
        if ($canonicalRoot === false || ! is_dir($canonicalRoot)) {
            return null;
        }

        // Filenames contain no separators; canonicalize anyway to reject links and platform-specific escapes.
        $candidate = $canonicalRoot.DIRECTORY_SEPARATOR.$rawFilename;
        if (is_link($candidate)) {
            return null;
        }
        $canonicalPath = realpath($candidate);
        if ($canonicalPath === false || ! is_file($canonicalPath) || ! $this->pathInsideDatasetsDirectory($canonicalPath, $canonicalRoot)) {
            return null;
        }

        return 'datasets/'.$rawFilename;
    }

    private function pathInsideDatasetsDirectory(string $path, string $datasetsRoot): bool
    {
        $root = rtrim(str_replace('\\', '/', $datasetsRoot), '/');
        $candidate = str_replace('\\', '/', $path);

        return str_starts_with(strtolower($candidate), strtolower($root.'/'));
    }

    private function recordActivity(string $organizationId, string $datasetId, string $datasetName, ?int $userId, string $action, string $outcome, ?string $reason): void
    {
        DatasetActivityLog::query()->create([
            'organization_id' => $organizationId,
            'dataset_id' => $datasetId,
            'dataset_name' => $datasetName,
            'user_id' => $userId,
            'action' => $action,
            'outcome' => $outcome,
            'reason' => $reason,
            'occurred_at' => now(),
        ]);
    }

    private function makeUniqueFilename(string $originalName): string
    {
        // Client-controlled names and paths never contribute to the storage filename.
        $normalizedName = str_replace('\\', '/', $originalName);
        $extension = strtolower(trim((string) pathinfo($normalizedName, PATHINFO_EXTENSION)));
        if (! in_array($extension, ['csv', 'xlsx', 'xls'], true)) {
            abort(422, 'Only CSV, XLSX and XLS files are supported.');
        }

        return Str::uuid()->toString().'.'.$extension;
    }
}
