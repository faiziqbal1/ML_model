<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\MlPredictionException;
use App\Http\Controllers\Controller;
use App\Models\MlJob;
use App\Models\Organization;
use App\Models\PredictionRun;
use App\Services\MlPredictionService;
use App\Services\OrganizationAccessService;
use App\Support\CsvCell;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PredictionController extends Controller
{
    public function __construct(
        private readonly MlPredictionService $predictionService,
        private readonly OrganizationAccessService $access,
    ) {}

    public function models(Request $request, Organization $organization)
    {
        $this->authorizeOrganization($request, $organization, 'view_models');

        $models = MlJob::query()
            ->where('organization_id', $organization->id)
            ->where('job_type', 'training')
            ->where('status', 'completed')
            ->orderByDesc('finished_at')
            ->get()
            ->filter(fn (MlJob $job) => $this->isUsableModel($job))
            ->map(fn (MlJob $job) => $this->modelSummary($job))
            ->values();

        return response()->json(['models' => $models]);
    }

    public function model(Request $request, Organization $organization, string $modelId)
    {
        $this->authorizeOrganization($request, $organization, 'view_models');
        $model = $this->findModel($organization, $modelId);
        if (! $model) {
            return response()->json(['message' => 'Model not found.'], 404);
        }
        if (! $this->isUsableModel($model)) {
            return response()->json(['message' => 'This model is not completed or usable.'], 422);
        }

        try {
            $metadata = $this->predictionService->modelMetadata($model->id);
        } catch (MlPredictionException $error) {
            return response()->json(['message' => $error->getMessage()], $error->httpStatus);
        }

        if (! $this->isValidFeatureSchema($metadata['feature_schema'] ?? null)) {
            return response()->json(['message' => 'ML service returned an invalid feature schema.'], 502);
        }

        return response()->json([
            'model' => [
                ...$this->modelSummary($model),
                'features' => $metadata['feature_schema'],
                'supports_probabilities' => (bool) ($metadata['supports_probabilities'] ?? false),
            ],
        ]);
    }

    public function history(Request $request, Organization $organization)
    {
        $this->authorizeOrganization($request, $organization, 'view_prediction_history');

        $query = PredictionRun::query()
            ->where('organization_id', $organization->id)
            ->with(['mlJob', 'mlJob.dataset', 'mlJob.project']);

        if ($request->filled('search')) {
            $search = trim((string) $request->query('search'));
            $query->where(function ($query) use ($search): void {
                $query->where('name', 'like', "%{$search}%")
                    ->orWhere('input_filename', 'like', "%{$search}%")
                    ->orWhere('ml_job_id', 'like', "%{$search}%")
                    ->orWhereHas('mlJob', fn ($job) => $job->where('model_name', 'like', "%{$search}%")->orWhere('target_column', 'like', "%{$search}%"))
                    ->orWhereHas('mlJob.dataset', fn ($dataset) => $dataset->where('name', 'like', "%{$search}%"));
            });
        }
        if ($request->filled('status')) {
            $query->where('status', (string) $request->query('status'));
        }
        if ($request->filled('model_id')) {
            $query->where('ml_job_id', (string) $request->query('model_id'));
        }
        if ($request->filled('dataset_id')) {
            $query->whereHas('mlJob', fn ($job) => $job->where('dataset_id', (string) $request->query('dataset_id')));
        }
        if ($request->filled('problem_type')) {
            $query->whereHas('mlJob', fn ($job) => $job->where('result->problem_type', (string) $request->query('problem_type')));
        }
        if ($request->filled('from')) {
            $query->where('created_at', '>=', (string) $request->query('from'));
        }
        if ($request->filled('to')) {
            $query->where('created_at', '<=', (string) $request->query('to'));
        }
        $sort = in_array($request->query('sort'), ['created_at', 'name', 'status', 'row_count', 'completed_at'], true) ? (string) $request->query('sort') : 'created_at';
        $order = $request->query('order') === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sort, $order);
        $perPage = max(1, min(100, (int) $request->query('per_page', 50)));
        $runs = $query->paginate($perPage, ['*'], 'page', max(1, (int) $request->query('page', 1)));
        $runs->setCollection($runs->getCollection()->map(fn (PredictionRun $run) => $this->runSummary($run))->values());

        return response()->json([
            'prediction_runs' => $runs->items(),
            'meta' => [
                'current_page' => $runs->currentPage(),
                'last_page' => $runs->lastPage(),
                'per_page' => $runs->perPage(),
                'total' => $runs->total(),
            ],
        ]);
    }

    public function store(Request $request, Organization $organization)
    {
        $this->authorizeOrganization($request, $organization, 'run_predictions');
        $validated = $request->validate([
            'model_id' => ['required', 'uuid'],
            'name' => ['nullable', 'string', 'max:255'],
            'file' => ['required', 'file', 'max:20480'],
        ]);

        $file = $request->file('file');
        $filename = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'csv') {
            return response()->json(['message' => 'Prediction input must be a CSV file.'], 422);
        }

        $model = $this->findModel($organization, $validated['model_id']);
        if (! $model) {
            return response()->json(['message' => 'Model not found.'], 404);
        }
        if (! $this->isUsableModel($model)) {
            return response()->json(['message' => 'This model is not completed or usable.'], 422);
        }

        $userId = $request->user()->id;
        $name = ($validated['name'] ?? null) ?: pathinfo($filename, PATHINFO_FILENAME);
        $contents = file_get_contents($file->getRealPath());
        $fingerprint = hash('sha256', json_encode([
            'organization_id' => $organization->id,
            'user_id' => $userId,
            'model_id' => $model->id,
            'name' => $name,
            'input_filename' => $filename,
            'options' => ['name' => $validated['name'] ?? null],
            'organization' => $organization->id,
            'user' => $userId,
        ], JSON_THROW_ON_ERROR)."\0".(is_string($contents) ? $contents : ''));
        $idempotencyKey = trim((string) $request->header('Idempotency-Key', ''));
        $idempotencyKey = $idempotencyKey === '' ? null : $idempotencyKey;

        $run = null;

        if ($idempotencyKey !== null) {
            try {
                $existing = DB::transaction(function () use ($organization, $userId, $idempotencyKey, $fingerprint): ?PredictionRun {
                    $existing = PredictionRun::query()
                        ->where('organization_id', $organization->id)
                        ->where('user_id', $userId)
                        ->where('idempotency_key', $idempotencyKey)
                        ->lockForUpdate()
                        ->first();

                    if ($existing !== null && $existing->payload_fingerprint !== $fingerprint) {
                        throw new MlPredictionException('Idempotency key was used with a different payload.', 422);
                    }

                    return $existing;
                });
            } catch (MlPredictionException $error) {
                return response()->json(['message' => $error->getMessage()], $error->httpStatus);
            }

            if ($existing instanceof PredictionRun) {
                return $this->predictionResponse($existing);
            }
        }

        try {
            // Keep the instance before `save()`: a `created` listener can throw after insertion.
            $run = new PredictionRun;
            $run->fill([
                'organization_id' => $organization->id,
                'ml_job_id' => $model->id,
                'user_id' => $userId,
                'name' => $name,
                'input_filename' => $filename,
                'idempotency_key' => $idempotencyKey,
                'payload_fingerprint' => $fingerprint,
                'status' => 'processing',
                'started_at' => now(),
            ]);
            $run->save();

            $prediction = $this->predictionService->predict($model->id, $file);
            $featureSchema = $prediction['metadata']['feature_schema'] ?? null;
            if (! $this->isValidFeatureSchema($featureSchema)) {
                throw new MlPredictionException('ML service returned an invalid feature schema.');
            }

            $supportsProbabilities = ($prediction['metadata']['supports_probabilities'] ?? false) === true;
            foreach ($prediction['predictions'] as $predictionRow) {
                $hasProbabilities = is_array($predictionRow) && array_key_exists('probabilities', $predictionRow) && is_array($predictionRow['probabilities']);
                if (($supportsProbabilities && ! $hasProbabilities) || (! $supportsProbabilities && is_array($predictionRow) && array_key_exists('probabilities', $predictionRow) && $predictionRow['probabilities'] !== null)) {
                    throw new MlPredictionException('ML service returned inconsistent probability metadata.');
                }
            }

            if (! $this->completePredictionRun($run, $prediction, $model)) {
                throw new MlPredictionException('Prediction completion could not be saved.', 500);
            }
        } catch (QueryException $error) {
            if ($idempotencyKey !== null) {
                $existing = PredictionRun::query()
                    ->where('organization_id', $organization->id)
                    ->where('user_id', $userId)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($existing instanceof PredictionRun) {
                    if ($existing->payload_fingerprint !== $fingerprint) {
                        return response()->json(['message' => 'Idempotency key was used with a different payload.'], 422);
                    }

                    return $this->predictionResponse($existing);
                }
            }

            throw $error;
        } catch (MlPredictionException $error) {
            if ($run instanceof PredictionRun) {
                $this->markPredictionRunFailed($run, $error->getMessage());
            }

            try {
                $persisted = $run instanceof PredictionRun ? $this->authoritativePredictionRun($run) : null;
            } catch (\Throwable $readError) {
                report($readError);

                return response()->json(['message' => 'Prediction final state could not be read.'], 500);
            }

            $response = ['message' => $error->getMessage()];
            if ($persisted instanceof PredictionRun) {
                $response['prediction_run'] = $this->runSummary($persisted);
            }

            return response()->json($response, $error->httpStatus);
        } catch (\Throwable $error) {
            report($error);
            if ($run instanceof PredictionRun) {
                $this->markPredictionRunFailed($run, 'Prediction failed due to an internal error.');
            }

            try {
                $persisted = $run instanceof PredictionRun ? $this->authoritativePredictionRun($run) : null;
            } catch (\Throwable $readError) {
                report($readError);
                $persisted = null;
            }

            $response = ['message' => 'Prediction failed due to an internal error.'];
            if ($persisted instanceof PredictionRun) {
                $response['prediction_run'] = $this->runSummary($persisted);
            }

            return response()->json($response, 500);
        }

        try {
            $persisted = $this->authoritativePredictionRun($run);
        } catch (\Throwable $error) {
            report($error);

            return response()->json(['message' => 'Prediction final state could not be read.'], 500);
        }

        if ($persisted->status !== 'completed') {
            return response()->json([
                'message' => $persisted->error_message ?: 'Prediction failed safely.',
                'prediction_run' => $this->runSummary($persisted),
            ], 422);
        }

        return response()->json([
            'message' => 'Prediction completed.',
            'prediction_run' => $this->runSummary($persisted),
            'results' => $persisted->result,
        ], 201);
    }

    private function predictionResponse(PredictionRun $run)
    {
        if ($run->status === 'completed') {
            return response()->json([
                'message' => 'Prediction completed.',
                'prediction_run' => $this->runSummary($run),
                'results' => $run->result,
            ], 201);
        }
        if ($run->status === 'failed') {
            return response()->json([
                'message' => $run->error_message ?: 'Prediction failed safely.',
                'prediction_run' => $this->runSummary($run),
            ], 422);
        }

        return response()->json([
            'message' => 'Prediction is already processing.',
            'prediction_run' => $this->runSummary($run),
        ], 201);
    }

    private function authoritativePredictionRun(PredictionRun $run): PredictionRun
    {
        $persisted = PredictionRun::query()
            ->whereKey($run->id)
            ->where('organization_id', $run->organization_id)
            ->first();

        if ($persisted === null) {
            throw new \RuntimeException('PredictionRun final state is unavailable.');
        }

        return $persisted;
    }

    /** @param array<string, mixed> $prediction */
    private function completePredictionRun(PredictionRun $run, array $prediction, MlJob $model): bool
    {
        $result = [
            'predictions' => $prediction['predictions'],
            'metadata' => [
                'model_id' => $model->id,
                'model_name' => $model->model_name,
                'algorithm' => $model->result['estimator'],
                'model_type' => $model->result['estimator'],
                'problem_type' => $model->result['problem_type'],
                'prediction_type' => $model->result['problem_type'],
                'target_column' => $model->target_column,
                'feature_schema' => $prediction['metadata']['feature_schema'] ?? null,
                'supports_probabilities' => (bool) ($prediction['metadata']['supports_probabilities'] ?? false),
                'ignored_columns' => $prediction['metadata']['ignored_columns'] ?? [],
                'input_columns' => $prediction['metadata']['input_columns'] ?? [],
                'metrics' => $model->result['metrics'] ?? [],
                'evaluation' => $model->result['evaluation'] ?? null,
                'warnings' => array_values(array_merge(
                    is_array($model->result['evaluation']['warnings'] ?? null) ? $model->result['evaluation']['warnings'] : [],
                    is_array($model->result['explainability']['warnings'] ?? null) ? $model->result['explainability']['warnings'] : [],
                )),
            ],
        ];
        $rowCount = $prediction['row_count'];

        try {
            return DB::transaction(function () use ($run, $rowCount, $result): bool {
                $current = PredictionRun::query()
                    ->whereKey($run->id)
                    ->where('status', 'processing')
                    ->lockForUpdate()
                    ->first();

                if ($current === null || $current->status !== 'processing') {
                    return false;
                }

                // Conditional update makes concurrent completion vs. failure safe; terminal states are never rewritten.
                return $current->update([
                    'row_count' => $rowCount,
                    'status' => 'completed',
                    'result' => $result,
                    'completed_at' => now(),
                ]);
            });
        } catch (\Throwable $error) {
            report($error);

            return false;
        }
    }

    private function markPredictionRunFailed(PredictionRun $run, string $message): bool
    {
        try {
            return DB::transaction(function () use ($run, $message): bool {
                $current = PredictionRun::query()
                    ->whereKey($run->id)
                    ->where('status', 'processing')
                    ->lockForUpdate()
                    ->first();

                if ($current === null || $current->status !== 'processing') {
                    return false;
                }

                // Never overwrite `completed` or repeat/overwrite `failed`.
                return $current->update([
                    'status' => 'failed',
                    'error_message' => $message,
                    'completed_at' => now(),
                ]);
            });
        } catch (\Throwable $error) {
            report($error);

            return false;
        }
    }

    public function show(Request $request, Organization $organization, string $predictionId)
    {
        $this->authorizeOrganization($request, $organization, 'view_prediction_history');
        $run = PredictionRun::query()
            ->where('organization_id', $organization->id)
            ->with(['mlJob', 'mlJob.dataset', 'mlJob.project'])
            ->findOrFail($predictionId);

        return response()->json([
            'prediction_run' => $this->runSummary($run),
            'results' => $run->result,
        ]);
    }

    public function export(Request $request, Organization $organization, string $predictionId)
    {
        $this->authorizeOrganization($request, $organization, 'view_prediction_history');
        $run = PredictionRun::query()
            ->where('organization_id', $organization->id)
            ->findOrFail($predictionId);
        if ($run->status !== 'completed' || ! is_array($run->result['predictions'] ?? null)) {
            return response()->json(['message' => 'Only completed prediction runs can be exported.'], 422);
        }

        $predictions = $run->result['predictions'];

        // Original input columns (order preserved); fall back to keys seen on rows.
        $inputColumns = $run->result['metadata']['input_columns'] ?? [];
        if (! is_array($inputColumns) || $inputColumns === []) {
            $inputColumns = [];
            foreach ($predictions as $prediction) {
                foreach (array_keys($prediction['original'] ?? []) as $column) {
                    if (! in_array($column, $inputColumns, true)) {
                        $inputColumns[] = $column;
                    }
                }
            }
        }

        $classes = [];
        foreach ($predictions as $prediction) {
            foreach ($prediction['probabilities'] ?? [] as $probability) {
                $class = (string) ($probability['class'] ?? '');
                if (! in_array($class, $classes, true)) {
                    $classes[] = $class;
                }
            }
        }

        $probabilityColumns = array_map(static fn (string $class): string => 'probability_'.$class, $classes);
        $reserved = ['row', 'prediction', ...$probabilityColumns];
        $outputInputColumns = [];
        foreach ($inputColumns as $column) {
            $originalName = (string) $column;
            $outputName = $originalName;
            while (in_array($outputName, $reserved, true) || str_starts_with($outputName, 'probability_')) {
                $outputName = 'original_'.$outputName;
            }
            $reserved[] = $outputName;
            $outputInputColumns[] = [$originalName, $outputName];
        }

        return response()->streamDownload(static function () use ($predictions, $classes, $outputInputColumns): void {
            $output = fopen('php://output', 'wb');
            $headers = ['row'];
            foreach ($outputInputColumns as [, $outputName]) {
                $headers[] = $outputName;
            }
            $headers[] = 'prediction';
            foreach ($classes as $class) {
                $headers[] = 'probability_'.$class;
            }
            fputcsv($output, array_map(static fn (string $value): string => self::csvCell($value), $headers));

            foreach ($predictions as $prediction) {
                $probabilities = [];
                foreach ($prediction['probabilities'] ?? [] as $item) {
                    $probabilities[(string) ($item['class'] ?? '')] = $item['probability'] ?? '';
                }
                $original = is_array($prediction['original'] ?? null) ? $prediction['original'] : [];
                $cells = [self::csvCell($prediction['row'] ?? '')];
                foreach ($outputInputColumns as [$originalName, $outputName]) {
                    $cells[] = self::csvCell($original[$originalName] ?? '');
                }
                $cells[] = self::csvCell($prediction['prediction'] ?? '');
                foreach ($classes as $class) {
                    $cells[] = self::csvCell($probabilities[$class] ?? '');
                }
                fputcsv($output, $cells);
            }

            fclose($output);
        }, Str::uuid().'-predictions.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private static function csvCell(mixed $value): string
    {
        return CsvCell::sanitize($value);
    }

    private function authorizeOrganization(Request $request, Organization $organization, string $permission): void
    {
        $membership = $this->access->membership($request->user(), $organization);
        abort_unless(
            $membership && $this->access->allows($membership, $permission),
            403,
            'You are not authorized to access predictions for this organization.',
        );
    }

    private function findModel(Organization $organization, string $modelId): ?MlJob
    {
        return MlJob::query()
            ->where('organization_id', $organization->id)
            ->where('job_type', 'training')
            ->whereKey($modelId)
            ->first();
    }

    private function isUsableModel(MlJob $model): bool
    {
        $result = $model->result;

        return $model->status === 'completed'
            && is_array($result)
            && ($result['status'] ?? null) === 'completed'
            && ($result['model_id'] ?? null) === $model->id
            && ($result['artifact_path'] ?? null) === $model->id.'.joblib'
            && in_array($result['problem_type'] ?? null, ['regression', 'classification'], true)
            && is_string($result['estimator'] ?? null)
            && is_string($model->target_column);
    }

    private function isValidFeatureSchema(mixed $schema): bool
    {
        if (! is_array($schema) || $schema === []) {
            return false;
        }

        $names = [];
        foreach ($schema as $feature) {
            if (
                ! is_array($feature)
                || ! is_string($feature['name'] ?? null)
                || trim($feature['name']) === ''
                || ! in_array($feature['type'] ?? null, ['number', 'category'], true)
            ) {
                return false;
            }
            $names[] = $feature['name'];
        }

        return count($names) === count(array_unique($names));
    }

    private function modelSummary(MlJob $model): array
    {
        return [
            'id' => $model->id,
            'name' => $model->model_name,
            'algorithm' => $model->result['estimator'],
            'problem_type' => $model->result['problem_type'],
            'target_column' => $model->target_column,
            'metrics' => $model->result['metrics'] ?? [],
            'evaluation' => $model->result['evaluation'] ?? null,
            'explainability' => $model->result['explainability'] ?? null,
            'feature_importance' => $model->result['feature_importance'] ?? [],
            'training_rows' => $model->result['training_rows'] ?? null,
            'test_rows' => $model->result['test_rows'] ?? null,
            'trained_at' => $model->finished_at?->toISOString(),
            'project_id' => $model->project_id,
            'dataset_id' => $model->dataset_id,
            'project_name' => $model->project?->name,
            'dataset_name' => $model->dataset?->name,
        ];
    }

    private function runSummary(PredictionRun $run): array
    {
        $job = $run->mlJob;
        $jobResult = is_array($job?->result) ? $job->result : [];
        $predictions = is_array($run->result['predictions'] ?? null) ? $run->result['predictions'] : [];
        $successfulRows = $run->status === 'completed' ? count($predictions) : 0;
        $totalRows = $run->row_count ?? count($predictions);
        $failedRows = $run->status === 'failed' ? max(0, $totalRows - $successfulRows) : 0;
        $problemType = $run->result['metadata']['problem_type'] ?? $jobResult['problem_type'] ?? null;
        $algorithm = $run->result['metadata']['algorithm'] ?? $jobResult['estimator'] ?? null;
        $targetColumn = $run->result['metadata']['target_column'] ?? $job?->target_column;
        $startedAt = $run->started_at;
        $completedAt = $run->completed_at;

        return [
            'id' => $run->id,
            'name' => $run->name,
            'organization_id' => $run->organization_id,
            'model_id' => $run->ml_job_id,
            'model_name' => $job?->model_name,
            'model_type' => $algorithm,
            'algorithm' => $algorithm,
            'problem_type' => $problemType,
            'prediction_type' => $problemType,
            'target_column' => $targetColumn,
            'ml_job_id' => $run->ml_job_id,
            'training_job_id' => $run->ml_job_id,
            'dataset_id' => $job?->dataset_id,
            'dataset_name' => $job?->dataset?->name,
            'project_id' => $job?->project_id,
            'project_name' => $job?->project?->name,
            'input_filename' => $run->input_filename,
            'row_count' => $run->row_count,
            'total_input_rows' => $totalRows,
            'total_rows' => $totalRows,
            'successful_rows' => $successfulRows,
            'failed_rows' => $failedRows,
            'status' => $run->status,
            'error_message' => $run->error_message,
            'created_at' => $run->created_at?->toISOString(),
            'started_at' => $startedAt?->toISOString(),
            'completed_at' => $completedAt?->toISOString(),
            'duration_seconds' => $startedAt && $completedAt ? max(0, $startedAt->diffInSeconds($completedAt)) : null,
        ];
    }
}
