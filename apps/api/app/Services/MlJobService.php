<?php

namespace App\Services;

use App\Exceptions\DuplicateTrainingSubmission;
use App\Models\Dataset;
use App\Models\MlJob;
use App\Models\Project;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class MlJobService
{
    public function submit(
        Project $project,
        Dataset $dataset,
        string $modelName,
        string $targetColumn,
        array $params = [],
        ?string $algorithm = null,
        ?int $userId = null,
    ): MlJob {
        $projectOrganizationId = $project->organization_id;
        $datasetOrganizationId = $dataset->organization_id;
        if (
            ! is_string($projectOrganizationId) || $projectOrganizationId === ''
            || ! is_string($datasetOrganizationId) || $datasetOrganizationId === ''
            || $projectOrganizationId !== $datasetOrganizationId
        ) {
            throw new \InvalidArgumentException('Project and dataset must belong to the same organization.');
        }

        $params = $this->normalizePreparation($params);
        $problemType = $algorithm ?? 'classification';
        // A nested `params.algorithm` can never override the validated top-level algorithm.
        $params = array_diff_key($params, array_flip(['algorithm']));
        $mlParams = array_diff_key($params, array_flip(['business_objective', 'problem_type_reason', 'algorithm_reason', 'suggested_config']));
        $signature = $this->trainingSignature($problemType, $modelName, $targetColumn, $params);

        // Serialize duplicate checking + insertion on a stable per-project row. No Python work occurs in this transaction.
        $job = DB::transaction(function () use ($project, $dataset, $modelName, $targetColumn, $params, $problemType, $signature, $userId): MlJob {
            Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();

            $existing = MlJob::query()
                ->where('organization_id', $project->organization_id)
                ->where('user_id', $userId)
                ->where('project_id', $project->id)
                ->where('dataset_id', $dataset->id)
                ->where('job_type', 'training')
                ->whereIn('status', ['queued', 'running'])
                ->get()
                ->first(fn (MlJob $job): bool => $this->trainingSignature(
                    (string) ($job->params['algorithm'] ?? 'classification'),
                    $job->model_name,
                    (string) $job->target_column,
                    is_array($job->params) ? $job->params : [],
                ) === $signature);
            if ($existing) {
                throw new DuplicateTrainingSubmission($existing->id);
            }

            return MlJob::query()->create([
                'organization_id' => $project->organization_id,
                'project_id' => $project->id,
                'dataset_id' => $dataset->id,
                'user_id' => $userId,
                'job_type' => 'training',
                'status' => 'queued',
                'model_name' => $modelName,
                'target_column' => $targetColumn,
                'params' => [
                    ...$params,
                    'algorithm' => $problemType,
                ],
                'result' => ['source' => 'laravel'],
                'queued_at' => now(),
            ]);
        });

        $artifactCreated = false;

        try {
            $datasetPath = $dataset->file_path;
            $disk = Storage::disk('local');
            if (
                ! is_string($datasetPath)
                || ! str_starts_with($datasetPath, 'datasets/')
                || basename($datasetPath) !== substr($datasetPath, strlen('datasets/'))
                || ! $disk->exists($datasetPath)
            ) {
                return $this->fail($job, 'The private dataset file could not be found.');
            }

            $token = config('services.ml.token');
            if (! is_string($token) || $token === '') {
                return $this->fail($job, 'ML service authentication is not configured.');
            }

            $payload = [
                'job_id' => $job->id,
                'organization_id' => $project->organization_id,
                'project_id' => $project->id,
                'dataset_id' => $dataset->id,
                'dataset_name' => $dataset->name,
                'model_name' => $modelName,
                'target_column' => $targetColumn,
                'algorithm' => $problemType,
                'params' => $mlParams,
            ];

            if (! $job->update([
                'status' => 'running',
                'started_at' => now(),
            ])) {
                return $this->fail($job, 'Training failed safely; retry is allowed.');
            }

            $baseUrl = rtrim((string) config('services.ml.url'), '/');
            $response = Http::connectTimeout(10)
                ->timeout((int) config('services.ml.timeout_seconds', 600))
                ->withToken($token)
                ->attach(
                    'dataset_file',
                    $disk->get($datasetPath),
                    basename($datasetPath),
                )
                ->post($baseUrl.'/train', [
                    'metadata' => json_encode($payload, JSON_THROW_ON_ERROR),
                ]);

            if (! $response->successful()) {
                $responseDetail = data_get($response->json(), 'detail');
                $message = is_string($responseDetail)
                    ? $responseDetail
                    : 'ML service rejected the training request.';

                return $this->fail($job, $message, [
                    'source' => 'fastapi',
                    'http_status' => $response->status(),
                ]);
            }

            // Python creates a new `<job_id>.joblib` only for this currently unfinished job.
            $artifactCreated = true;
            $data = $response->json();
            if (
                ! is_array($data)
                || ($data['status'] ?? null) !== 'completed'
                || ! is_string($data['model_id'] ?? null)
                || ! is_string($data['artifact_path'] ?? null)
                || ! is_array($data['metrics'] ?? null)
            ) {
                return $this->failWithArtifactCleanup($job, 'ML service did not return a completed training result.', [
                    'source' => 'fastapi',
                ]);
            }

            if (! $job->update([
                'status' => 'completed',
                'result' => $data,
                'finished_at' => now(),
            ])) {
                return $this->failWithArtifactCleanup($job, 'Training failed safely; retry is allowed.');
            }

            return $job->fresh() ?? $job;
        } catch (ConnectionException) {
            return $this->fail(
                $job,
                'Unable to connect to the ML service or training timed out.',
            );
        } catch (\Throwable $error) {
            try {
                report($error);
            } catch (\Throwable) {
                // Failure reporting must not prevent the job from reaching a terminal state.
            }

            if ($artifactCreated) {
                return $this->failWithArtifactCleanup($job, 'Training failed safely; retry is allowed.');
            }

            return $this->fail($job, 'Training failed safely; retry is allowed.');
        }
    }

    private function trainingSignature(string $problemType, string $modelName, string $targetColumn, array $params): string
    {
        $trainingParams = array_diff_key($params, array_flip(['algorithm', 'business_objective', 'problem_type_reason', 'algorithm_reason', 'suggested_config', 'user_id']));
        $trainingParams['algorithm'] = $problemType;
        $this->sortConfiguration($trainingParams);

        return json_encode([$problemType, $modelName, $targetColumn, $trainingParams], JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $value */
    private function sortConfiguration(array &$value): void
    {
        ksort($value);
        foreach ($value as &$item) {
            if (is_array($item)) {
                $this->sortConfiguration($item);
            }
        }
    }

    /**
     * @param  array<string, mixed>|null  $result
     * @return array<string, mixed>|null
     */
    public function safeResult(?array $result): ?array
    {
        if ($result === null) {
            return null;
        }

        unset($result['artifact_path'], $result['artifact'], $result['artifact_url'], $result['file_path']);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function safeParams(array $params): array
    {
        unset($params['artifact_path'], $params['artifact'], $params['artifact_url'], $params['file_path']);

        return $params;
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(MlJob $job): array
    {
        $result = $this->safeResult($job->result) ?? [];
        $params = is_array($job->params) ? $job->params : [];
        $problemType = $result['problem_type'] ?? $params['algorithm'] ?? null;
        $algorithm = $result['estimator'] ?? $params['estimator'] ?? null;
        $metrics = is_array($result['metrics'] ?? null) ? $result['metrics'] : [];
        $keys = $problemType === 'regression' ? ['r2', 'mae', 'rmse'] : ['accuracy', 'precision_weighted', 'recall_weighted', 'f1_weighted'];
        $keyMetrics = [];
        foreach ($keys as $key) {
            $value = $metrics[$key] ?? null;
            $keyMetrics[$key] = is_numeric($value) ? (float) $value : null;
        }
        $evaluation = is_array($result['evaluation'] ?? null) ? $result['evaluation'] : [];
        $explainability = is_array($result['explainability'] ?? null) ? $result['explainability'] : [];
        $preparation = is_array($result['preparation'] ?? null) ? $result['preparation'] : [];
        $warnings = array_values(array_unique(array_filter(array_merge(
            is_array($result['warnings'] ?? null) ? $result['warnings'] : [],
            is_array($evaluation['warnings'] ?? null) ? $evaluation['warnings'] : [],
            is_array($explainability['warnings'] ?? null) ? $explainability['warnings'] : [],
            is_array($preparation['warnings'] ?? null) ? $preparation['warnings'] : [],
            isset($result['message']) && is_string($result['message']) ? [$result['message']] : [],
        ), fn ($warning) => is_string($warning) && $warning !== '')));
        $duration = null;
        if ($job->started_at && $job->finished_at) {
            $duration = max(0, $job->started_at->diffInSeconds($job->finished_at));
        }
        $businessObjective = $params['business_objective'] ?? null;
        $sections = ['Overview', 'Training configuration', 'Dataset and data preparation', 'Features and target', 'Warnings and limitations', 'Technical details'];
        if ($businessObjective) {
            array_splice($sections, 1, 0, ['Business objective']);
        }
        if ($metrics !== [] || $evaluation !== []) {
            $sections[] = 'Evaluation';
        }
        if ($explainability !== [] || ($result['feature_importance'] ?? []) !== []) {
            $sections[] = 'Explainability';
        }
        if (($evaluation['confusion_matrix'] ?? null) || ($evaluation['per_class'] ?? null) || ($evaluation['actual_vs_predicted'] ?? null) || ($evaluation['residual_analysis'] ?? null) || ($evaluation['residuals'] ?? null)) {
            $sections[] = 'Error analysis';
        }

        return [
            'id' => $job->id,
            'name' => $job->model_name,
            'model_name' => $job->model_name,
            'organization_id' => $job->organization_id,
            'project_id' => $job->project_id,
            'dataset_id' => $job->dataset_id,
            'dataset' => $job->dataset?->name,
            'dataset_name' => $job->dataset?->name,
            'project' => $job->project?->name,
            'project_name' => $job->project?->name,
            'business_objective' => $businessObjective,
            'target' => $job->target_column,
            'target_column' => $job->target_column,
            'problem_type' => $problemType,
            'algorithm' => $algorithm,
            'estimator' => $algorithm,
            'status' => $job->status,
            'job_type' => $job->job_type,
            'created_at' => $job->created_at?->toISOString(),
            'created' => $job->created_at?->toISOString(),
            'queued_at' => $job->queued_at?->toISOString(),
            'started_at' => $job->started_at?->toISOString(),
            'finished_at' => $job->finished_at?->toISOString(),
            'duration_seconds' => $duration,
            'duration' => $duration,
            'key_metrics' => $keyMetrics,
            'metrics' => $keyMetrics,
            'training_rows' => $result['training_rows'] ?? null,
            'test_rows' => $result['test_rows'] ?? null,
            'warnings' => $warnings,
            'has_warnings' => $warnings !== [],
            'short_explanation' => $result['message'] ?? ($businessObjective ? 'Training job for objective: '.$businessObjective : 'Training job '.$job->status.' for '.($job->target_column ?? 'selected target').'.'),
            'relevant_sections' => array_values(array_unique($sections)),
            'error_message' => $job->error_message,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(MlJob $job): array
    {
        $job->loadMissing(['dataset', 'project']);
        $summary = $this->summary($job);

        return [
            ...$summary,
            'params' => $this->safeParams(is_array($job->params) ? $job->params : []),
            'result' => $this->safeResult($job->result),
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function prepare(
        Project $project,
        Dataset $dataset,
        string $targetColumn,
        array $params,
        ?string $algorithm,
    ): array {
        $params = $this->normalizePreparation($params);
        $datasetPath = $dataset->file_path;
        $disk = Storage::disk('local');
        if (! is_string($datasetPath) || ! str_starts_with($datasetPath, 'datasets/') || basename($datasetPath) !== substr($datasetPath, strlen('datasets/')) || ! $disk->exists($datasetPath)) {
            return ['valid' => false, 'errors' => ['The private dataset file could not be found.'], 'warnings' => []];
        }

        $token = config('services.ml.token');
        if (! is_string($token) || $token === '') {
            return ['valid' => false, 'errors' => ['ML service authentication is not configured.'], 'warnings' => []];
        }

        $payload = [
            'dataset_id' => $dataset->id,
            'dataset_name' => $dataset->name,
            'organization_id' => $project->organization_id,
            'project_id' => $project->id,
            'target_column' => $targetColumn,
            'algorithm' => $algorithm ?? 'classification',
            'params' => $params,
        ];

        try {
            $baseUrl = rtrim((string) config('services.ml.url'), '/');
            $response = Http::connectTimeout(10)
                ->timeout((int) config('services.ml.timeout_seconds', 600))
                ->withToken($token)
                ->attach('dataset_file', $disk->get($datasetPath), basename($datasetPath))
                ->post($baseUrl.'/prepare', ['metadata' => json_encode($payload, JSON_THROW_ON_ERROR)]);
        } catch (ConnectionException) {
            return ['valid' => false, 'errors' => ['Unable to connect to the ML service.'], 'warnings' => []];
        }

        if (! $response->successful()) {
            return ['valid' => false, 'errors' => [data_get($response->json(), 'detail', 'ML service rejected the preparation request.')], 'warnings' => []];
        }

        $data = $response->json();

        return is_array($data) ? $data : ['valid' => false, 'errors' => ['ML service returned invalid preparation data.'], 'warnings' => []];
    }

    /**
     * PHP represents an empty JSON object as an empty array; FastAPI expects a dictionary.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function normalizePreparation(array $params): array
    {
        if (array_key_exists('temporal_validation', $params)) {
            $temporal = $params['temporal_validation'];
            if ($temporal === [] || $temporal === null) {
                $params['temporal_validation'] = new \stdClass;
            }
        }

        if (! array_key_exists('preparation', $params)) {
            return $params;
        }

        $preparation = $params['preparation'];
        if ($preparation === [] || $preparation === null) {
            $preparation = new \stdClass;
        }

        if (is_array($preparation)) {
            foreach (['missing', 'type_overrides'] as $key) {
                if (array_key_exists($key, $preparation) && ($preparation[$key] === [] || $preparation[$key] === null)) {
                    $preparation[$key] = new \stdClass;
                }
            }
            // Empty nested maps may be represented as [] by PHP/Laravel; emit JSON {}.
            if ($preparation === []) {
                $preparation = new \stdClass;
            }
        }

        $params['preparation'] = $preparation;

        return $params;
    }

    /** @param array<string, mixed> $details */
    private function failWithArtifactCleanup(MlJob $job, string $message, array $details = []): MlJob
    {
        $failed = $this->fail($job, $message, $details);

        // A completed job can never have its artifact removed; `fail()` preserves that terminal state.
        if ($failed->status !== 'completed') {
            $this->cleanupArtifact($job);
        }

        return $failed;
    }

    private function cleanupArtifact(MlJob $job): void
    {
        try {
            $token = config('services.ml.token');
            if (! is_string($token) || $token === '') {
                report(new \RuntimeException('ML artifact cleanup is not configured.'));

                return;
            }

            $baseUrl = rtrim((string) config('services.ml.url'), '/');
            $response = Http::connectTimeout(2)
                ->timeout(5)
                ->withToken($token)
                ->delete($baseUrl.'/training/'.rawurlencode((string) $job->id).'/artifact/cleanup');

            if (! $response->successful()) {
                report(new \RuntimeException('ML artifact cleanup was not successful.'));
            }
        } catch (\Throwable $error) {
            // Cleanup is best-effort and must never recurse into fail(), change job state, or expose storage details.
            try {
                report($error);
            } catch (\Throwable) {
                // Keep artifact cleanup non-throwing.
            }
        }
    }

    private function fail(MlJob $job, string $message, array $details = []): MlJob
    {
        try {
            $current = $job->fresh() ?? $job;

            // Terminal states are final; repeated/failure handling must never rewrite them.
            if ($current->isTerminal()) {
                return $current;
            }

            $result = [
                'source' => $details['source'] ?? 'laravel',
                ...$details,
                'message' => $message,
            ];

            $job->update([
                'status' => 'failed',
                'error_message' => $message,
                'result' => $result,
                'finished_at' => now(),
            ]);
        } catch (\Throwable $persistenceError) {
            // `fail()` is itself safe; callers never recursively invoke `fail()`.
            try {
                report($persistenceError);
            } catch (\Throwable) {
                // Keep failure handling non-throwing.
            }
        }

        try {
            return $job->fresh() ?? $job;
        } catch (\Throwable) {
            return $job;
        }
    }
}
