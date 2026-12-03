<?php

namespace Tests\Feature;

use App\Exceptions\DuplicateTrainingSubmission;
use App\Models\Dataset;
use App\Models\MlJob;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Services\MlJobService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProjectTrainingWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_create_project_and_record_training_results(): void
    {
        $this->seed(RoleSeeder::class);
        Storage::fake('local');
        Storage::disk('local')->put('datasets/retention_data.csv', "signal,churn\n1,0\n2,0\n3,1\n4,1\n");
        config(['services.ml.token' => 'feature-test-token']);
        Http::fakeSequence('127.0.0.1:8001/train')
            ->push([
                'status' => 'completed',
                'model_id' => 'test-model-id',
                'artifact_path' => 'test-model-id.joblib',
                'metrics' => ['accuracy' => 1.0],
                'source' => 'fastapi',
            ])
            ->push(['status' => 'queued']);

        $user = User::factory()->create();
        $organization = Organization::create([
            'name' => 'Vision Labs',
            'slug' => 'vision-labs',
            'status' => 'active',
            'registration_policy' => 'open',
            'trial_ends_at' => now()->addDays(14),
            'settings' => [],
        ]);

        $organization->memberships()->create([
            'user_id' => $user->id,
            'role' => 'organization_owner',
            'status' => 'active',
        ]);

        $token = $user->createToken('test')->plainTextToken;

        $projectResponse = $this->withToken($token)->postJson('/api/projects', [
            'organization_id' => $organization->id,
            'name' => 'Churn prediction',
            'description' => 'Customer retention forecasting model',
        ]);

        $projectResponse->assertStatus(201)
            ->assertJsonPath('project.name', 'Churn prediction')
            ->assertJsonPath('project.organization_id', $organization->id);

        $project = Project::query()->firstOrFail();

        $dataset = Dataset::query()->create([
            'organization_id' => $organization->id,
            'project_id' => $project->id,
            'name' => 'retention_data',
            'file_path' => 'datasets/retention_data.csv',
            'status' => 'uploaded',
            'metadata' => [
                'row_count' => 120,
                'column_count' => 10,
                'columns' => ['signal', 'churn', 'student_id', 'extra'],
            ],
        ]);

        $response = $this->withToken($token)->postJson("/api/projects/{$project->id}/train", [
            'dataset_id' => $dataset->id,
            'model_name' => 'random_forest',
            'target_column' => 'churn',
            'algorithm' => 'classification',
            'params' => ['n_estimators' => 200, 'features' => ['signal']],
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('job.project_id', $project->id)
            ->assertJsonPath('job.status', 'completed')
            ->assertJsonPath('job.model_name', 'random_forest')
            ->assertJsonPath('job.result.metrics.accuracy', 1);

        $this->assertDatabaseHas('ml_jobs', [
            'project_id' => $project->id,
            'dataset_id' => $dataset->id,
            'model_name' => 'random_forest',
            'status' => 'completed',
        ]);

        $unfinishedResponse = $this->withToken($token)->postJson("/api/projects/{$project->id}/train", [
            'dataset_id' => $dataset->id,
            'model_name' => 'random_forest',
            'target_column' => 'churn',
            'algorithm' => 'classification',
        ]);

        $unfinishedResponse->assertStatus(422)
            ->assertJsonPath('message', 'ML service did not return a completed training result.')
            ->assertJsonPath('job_id', $unfinishedResponse->json('job.id'))
            ->assertJsonPath('job.id', $unfinishedResponse->json('job_id'))
            ->assertJsonPath('job.status', 'failed')
            ->assertJsonPath('job.error_message', 'ML service did not return a completed training result.')
            ->assertJsonPath('job.result.message', 'ML service did not return a completed training result.')
            ->assertJsonMissing(['message' => 'Training job queued successfully.']);

        $jobId = $response->json('job.id');
        Http::assertSent(function ($request) use ($dataset, $jobId): bool {
            $body = $request->body();

            return $request->hasHeader('Authorization', 'Bearer feature-test-token')
                && str_contains($body, '"job_id":"'.$jobId.'"')
                && str_contains($body, '"dataset_id":"'.$dataset->id.'"')
                && str_contains($body, 'name="dataset_file"')
                && str_contains($body, 'filename="retention_data.csv"')
                && str_contains($body, 'name="metadata"')
                && str_contains($body, 'signal,churn')
                && str_contains($body, '"features":["signal"]');
        });
    }

    public function test_ml_connection_failure_response_is_not_successful_and_includes_safe_job_id_and_message(): void
    {
        $this->seed(RoleSeeder::class);
        Storage::fake('local');
        Storage::disk('local')->put('datasets/data.csv', "signal,target\n1,0\n2,1\n3,0\n4,1\n");
        config(['services.ml.token' => 'feature-test-token']);
        Http::fake(['127.0.0.1:8001/train' => fn () => throw new ConnectionException('secret connection detail')]);
        $user = User::factory()->create();
        $organization = Organization::create(['name' => 'Responses', 'slug' => 'responses', 'status' => 'active', 'registration_policy' => 'open', 'trial_ends_at' => now()->addDays(14), 'settings' => []]);
        $organization->memberships()->create(['user_id' => $user->id, 'role' => 'organization_owner', 'status' => 'active']);
        $project = $organization->projects()->create(['name' => 'Project', 'status' => 'draft']);
        $dataset = Dataset::query()->create(['organization_id' => $organization->id, 'project_id' => $project->id, 'name' => 'data', 'file_path' => 'datasets/data.csv', 'status' => 'uploaded', 'metadata' => ['columns' => ['signal', 'target']]]);

        $response = $this->withToken($user->createToken('test')->plainTextToken)->postJson("/api/projects/{$project->id}/train", [
            'dataset_id' => $dataset->id,
            'model_name' => 'model',
            'target_column' => 'target',
            'algorithm' => 'classification',
            'params' => ['features' => ['signal']],
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('message', 'Unable to connect to the ML service or training timed out.')
            ->assertJsonPath('job.status', 'failed')
            ->assertJsonPath('job.error_message', 'Unable to connect to the ML service or training timed out.')
            ->assertJsonPath('job_id', $response->json('job.id'))
            ->assertJsonMissing(['message' => 'Training job queued successfully.']);
        $this->assertStringNotContainsString('secret connection detail', $response->getContent());
    }

    public function test_duplicate_concurrent_training_is_scoped_to_user_and_exact_configuration(): void
    {
        $this->seed(RoleSeeder::class);
        Storage::fake('local');
        Storage::disk('local')->put('datasets/data.csv', "signal,target\n1,0\n2,1\n");
        config(['services.ml.token' => 'feature-test-token']);
        Http::fake(['127.0.0.1:8001/train' => Http::response(['status' => 'completed', 'model_id' => 'model', 'artifact_path' => 'model.joblib', 'metrics' => []])]);
        $user = User::factory()->create();
        $organization = Organization::create(['name' => 'Duplicate Labs', 'slug' => 'duplicate-labs', 'status' => 'active', 'registration_policy' => 'open', 'trial_ends_at' => now()->addDays(14), 'settings' => []]);
        $organization->memberships()->create(['user_id' => $user->id, 'role' => 'organization_owner', 'status' => 'active']);
        $project = $organization->projects()->create(['name' => 'Project', 'status' => 'draft']);
        $dataset = Dataset::query()->create(['organization_id' => $organization->id, 'project_id' => $project->id, 'name' => 'data', 'file_path' => 'datasets/data.csv', 'status' => 'uploaded', 'metadata' => []]);
        $params = ['algorithm' => 'classification', 'estimator' => 'random_forest', 'features' => ['signal'], 'preparation' => ['duplicate_handling' => 'keep']];
        $existing = MlJob::query()->create(['organization_id' => $organization->id, 'project_id' => $project->id, 'dataset_id' => $dataset->id, 'user_id' => $user->id, 'job_type' => 'training', 'status' => 'running', 'model_name' => 'model', 'target_column' => 'target', 'params' => $params, 'result' => []]);
        $token = $user->createToken('test')->plainTextToken;
        $payload = ['dataset_id' => $dataset->id, 'model_name' => 'model', 'target_column' => 'target', 'algorithm' => 'classification', 'params' => ['estimator' => 'random_forest', 'features' => ['signal'], 'preparation' => ['duplicate_handling' => 'keep']]];

        $this->withToken($token)->postJson("/api/projects/{$project->id}/train", $payload)->assertStatus(409)->assertJsonPath('duplicate', true)->assertJsonPath('job_id', $existing->id);
        $this->assertDatabaseCount('ml_jobs', 1);
        Http::assertNothingSent();

        // A different configuration is not blocked; it reaches the ML service safely.
        $this->withToken($token)->postJson("/api/projects/{$project->id}/train", [...$payload, 'params' => ['estimator' => 'decision_tree', 'features' => ['signal'], 'preparation' => ['duplicate_handling' => 'keep']]])->assertCreated();
    }

    public function test_params_algorithm_cannot_override_validated_top_level_algorithm(): void
    {
        [$project, $dataset, $userId] = $this->makeSubmissionWorkspace();
        Storage::fake('local');
        Storage::disk('local')->put('datasets/data.csv', "signal,target\n1,0\n2,1\n");
        config(['services.ml.token' => 'feature-test-token']);
        Http::fake(['127.0.0.1:8001/train' => Http::response(['status' => 'completed', 'model_id' => 'model', 'artifact_path' => 'model.joblib', 'metrics' => []])]);

        $job = app(MlJobService::class)->submit(
            $project,
            $dataset,
            'model',
            'target',
            ['features' => ['signal'], 'algorithm' => 'regression'],
            'classification',
            $userId,
        );

        $this->assertSame('classification', $job->params['algorithm']);
        $this->assertSame(['features' => ['signal'], 'algorithm' => 'classification'], $job->params);
        $this->assertDatabaseHas('ml_jobs', ['id' => $job->id, 'params->algorithm' => 'classification']);
        Http::assertSent(fn ($request): bool => str_contains($request->body(), '"algorithm":"classification"')
            && ! str_contains($request->body(), '"algorithm":"regression"'));
    }

    public function test_duplicate_active_matching_is_scoped_by_project_organization_user_job_type_status_and_configuration(): void
    {
        $this->seed(RoleSeeder::class);
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $organization = Organization::create(['name' => 'Atomic', 'slug' => 'atomic', 'status' => 'active', 'registration_policy' => 'open', 'trial_ends_at' => now()->addDays(14), 'settings' => []]);
        $otherOrganization = Organization::create(['name' => 'Other', 'slug' => 'other', 'status' => 'active', 'registration_policy' => 'open', 'trial_ends_at' => now()->addDays(14), 'settings' => []]);
        $organization->memberships()->create(['user_id' => $user->id, 'role' => 'organization_owner', 'status' => 'active']);
        $otherOrganization->memberships()->create(['user_id' => $otherUser->id, 'role' => 'organization_owner', 'status' => 'active']);
        $project = $organization->projects()->create(['name' => 'A', 'status' => 'draft']);
        $otherProject = $organization->projects()->create(['name' => 'B', 'status' => 'draft']);
        $otherProjectInOtherOrg = $otherOrganization->projects()->create(['name' => 'C', 'status' => 'draft']);
        $dataset = Dataset::query()->create(['organization_id' => $organization->id, 'project_id' => $project->id, 'name' => 'data', 'file_path' => 'datasets/data.csv', 'status' => 'uploaded', 'metadata' => []]);
        $otherProjectDataset = Dataset::query()->create(['organization_id' => $organization->id, 'project_id' => $otherProject->id, 'name' => 'data', 'file_path' => 'datasets/other.csv', 'status' => 'uploaded', 'metadata' => []]);
        $otherOrgDataset = Dataset::query()->create(['organization_id' => $otherOrganization->id, 'project_id' => $otherProjectInOtherOrg->id, 'name' => 'data', 'file_path' => 'datasets/org.csv', 'status' => 'uploaded', 'metadata' => []]);
        $params = ['algorithm' => 'classification', 'estimator' => 'random_forest', 'features' => ['signal'], 'preparation' => ['duplicate_handling' => 'keep']];

        $active = MlJob::query()->create(['organization_id' => $organization->id, 'project_id' => $project->id, 'dataset_id' => $dataset->id, 'user_id' => $user->id, 'job_type' => 'training', 'status' => 'running', 'model_name' => 'model', 'target_column' => 'target', 'params' => $params, 'result' => []]);
        $payload = ['features' => ['signal'], 'preparation' => ['duplicate_handling' => 'keep'], 'estimator' => 'random_forest'];

        // Identical active job in same project/org/user/dataset -> duplicate.
        try {
            app(MlJobService::class)->submit($project, $dataset, 'model', 'target', $payload, 'classification', $user->id);
            $this->fail('Identical active submission was not blocked.');
        } catch (DuplicateTrainingSubmission $error) {
            $this->assertSame($active->id, $error->jobId);
        }

        // Different project is allowed.
        app(MlJobService::class)->submit($otherProject, $otherProjectDataset, 'model', 'target', $payload, 'classification', $user->id);
        // Different organization is allowed.
        app(MlJobService::class)->submit($otherProjectInOtherOrg, $otherOrgDataset, 'model', 'target', $payload, 'classification', $otherUser->id);
        // Different user is allowed.
        app(MlJobService::class)->submit($project, $dataset, 'model', 'target', $payload, 'classification', $otherUser->id);
        // Different configuration is allowed.
        app(MlJobService::class)->submit($project, $dataset, 'model', 'target', [...$payload, 'estimator' => 'decision_tree'], 'classification', $user->id);

        $this->assertGreaterThan(1, MlJob::query()->count());
    }

    public function test_duplicate_ignores_non_training_job_types_and_terminal_jobs_remain_retryable(): void
    {
        [$project, $dataset, $userId] = $this->makeSubmissionWorkspace();
        Storage::fake('local');
        Storage::disk('local')->put('datasets/data.csv', "signal,target\n1,0\n2,1\n");
        config(['services.ml.token' => 'feature-test-token']);
        $params = ['algorithm' => 'classification', 'estimator' => 'random_forest', 'features' => ['signal']];
        MlJob::query()->create(['organization_id' => $project->organization_id, 'project_id' => $project->id, 'dataset_id' => $dataset->id, 'user_id' => $userId, 'job_type' => 'other', 'status' => 'running', 'model_name' => 'model', 'target_column' => 'target', 'params' => $params, 'result' => []]);
        MlJob::query()->create(['organization_id' => $project->organization_id, 'project_id' => $project->id, 'dataset_id' => $dataset->id, 'user_id' => $userId, 'job_type' => 'training', 'status' => 'failed', 'model_name' => 'model', 'target_column' => 'target', 'params' => $params, 'result' => []]);
        MlJob::query()->create(['organization_id' => $project->organization_id, 'project_id' => $project->id, 'dataset_id' => $dataset->id, 'user_id' => $userId, 'job_type' => 'training', 'status' => 'completed', 'model_name' => 'model', 'target_column' => 'target', 'params' => $params, 'result' => []]);
        Http::fake(['127.0.0.1:8001/train' => Http::response(['status' => 'completed', 'model_id' => 'model', 'artifact_path' => 'model.joblib', 'metrics' => []])]);
        $payload = ['estimator' => 'random_forest', 'features' => ['signal']];

        // Neither non-training nor terminal jobs block a new training submission/retry.
        app(MlJobService::class)->submit($project, $dataset, 'model', 'target', $payload, 'classification', $userId);
        app(MlJobService::class)->submit($project, $dataset, 'model', 'target', $payload, 'classification', $userId);

        $this->assertSame(5, MlJob::query()->count());
        $this->assertSame(3, MlJob::query()->where('status', 'completed')->count());
    }

    public function test_unexpected_setup_failure_marks_job_failed_with_safe_error_and_finished_at(): void
    {
        [$project, $dataset, $userId] = $this->makeSubmissionWorkspace();
        config(['services.ml.token' => 'feature-test-token']);
        Http::fake();
        Storage::shouldReceive('disk')->with('local')->andThrow(new \RuntimeException('secret storage detail'));

        $job = app(MlJobService::class)->submit($project, $dataset, 'model', 'target', ['features' => ['signal']], 'classification', $userId);

        $this->assertSame('failed', $job->status);
        $this->assertSame('Training failed safely; retry is allowed.', $job->error_message);
        $this->assertSame($job->error_message, $job->result['message'] ?? null);
        $this->assertNotNull($job->finished_at);
        $this->assertStringNotContainsString('secret storage detail', (string) json_encode($job->result));
        $this->assertDatabaseHas('ml_jobs', ['id' => $job->id, 'status' => 'failed', 'error_message' => 'Training failed safely; retry is allowed.']);
        Http::assertNothingSent();
    }

    public function test_running_transition_failure_is_caught_and_marks_job_failed_without_ml_request(): void
    {
        [$project, $dataset, $userId] = $this->makeSubmissionWorkspace();
        Storage::fake('local');
        Storage::disk('local')->put('datasets/data.csv', "signal,target\n1,0\n2,1\n");
        config(['services.ml.token' => 'feature-test-token']);
        Http::fake();
        MlJob::updating(function (MlJob $job): void {
            if ($job->status === 'running') {
                throw new \RuntimeException('forced running transition failure');
            }
        });

        $job = app(MlJobService::class)->submit($project, $dataset, 'model', 'target', ['features' => ['signal']], 'classification', $userId);

        $this->assertSame('failed', $job->status);
        $this->assertSame('Training failed safely; retry is allowed.', $job->error_message);
        $this->assertNotNull($job->finished_at);
        $this->assertDatabaseHas('ml_jobs', ['id' => $job->id, 'status' => 'failed']);
        $this->assertDatabaseMissing('ml_jobs', ['id' => $job->id, 'status' => 'running']);
        Http::assertNothingSent();
    }

    public function test_ml_connection_failure_is_safe_and_does_not_leave_job_running(): void
    {
        [$project, $dataset, $userId] = $this->makeSubmissionWorkspace();
        Storage::fake('local');
        Storage::disk('local')->put('datasets/data.csv', "signal,target\n1,0\n2,1\n");
        config(['services.ml.token' => 'feature-test-token']);
        Http::fake(['127.0.0.1:8001/train' => fn () => throw new ConnectionException('secret connection detail')]);

        $job = app(MlJobService::class)->submit($project, $dataset, 'model', 'target', ['features' => ['signal']], 'classification', $userId);

        $this->assertSame('failed', $job->status);
        $this->assertSame('Unable to connect to the ML service or training timed out.', $job->error_message);
        $this->assertNotNull($job->started_at);
        $this->assertNotNull($job->finished_at);
        $this->assertStringNotContainsString('secret connection detail', (string) json_encode($job->result));
        $this->assertDatabaseHas('ml_jobs', ['id' => $job->id, 'status' => 'failed']);
        $this->assertDatabaseMissing('ml_jobs', ['id' => $job->id, 'status' => 'running']);
    }

    public function test_failed_completed_persistence_cleans_only_current_job_artifact_via_internal_service(): void
    {
        [$project, $dataset, $userId] = $this->makeSubmissionWorkspace();
        Storage::fake('local');
        Storage::disk('local')->put('datasets/data.csv', "signal,target\n1,0\n2,1\n");
        config(['services.ml.token' => 'feature-test-token']);
        Http::fake(['127.0.0.1:8001/train' => Http::response([
            'status' => 'completed',
            'model_id' => 'model',
            'artifact_path' => 'model.joblib',
            'metrics' => [],
        ])]);
        MlJob::updating(function (MlJob $job): ?bool {
            if ($job->status === 'completed') {
                return false; // completed persistence did not happen
            }

            return null;
        });

        $job = app(MlJobService::class)->submit($project, $dataset, 'model', 'target', ['features' => ['signal']], 'classification', $userId);

        $this->assertSame('failed', $job->status);
        $this->assertSame('Training failed safely; retry is allowed.', $job->error_message);
        $this->assertNotNull($job->finished_at);
        Http::assertSent(function ($request) use ($job): bool {
            return $request->method() === 'DELETE'
                && $request->url() === 'http://127.0.0.1:8001/training/'.$job->id.'/artifact/cleanup'
                && $request->hasHeader('Authorization', 'Bearer feature-test-token');
        });
        $this->assertDatabaseHas('ml_jobs', ['id' => $job->id, 'status' => 'failed']);
    }

    public function test_artifact_cleanup_failure_is_safe_and_does_not_recurse_or_overwrite_failed_job(): void
    {
        [$project, $dataset, $userId] = $this->makeSubmissionWorkspace();
        Storage::fake('local');
        Storage::disk('local')->put('datasets/data.csv', "signal,target\n1,0\n2,1\n");
        config(['services.ml.token' => 'feature-test-token']);
        Http::fake(function ($request) {
            if ($request->method() === 'DELETE') {
                return Http::response(['detail' => 'secret storage detail'], 500);
            }

            return Http::response(['status' => 'completed', 'model_id' => 'model', 'artifact_path' => 'model.joblib', 'metrics' => []]);
        });
        MlJob::updating(fn (MlJob $job): ?bool => $job->status === 'completed' ? false : null);

        $job = app(MlJobService::class)->submit($project, $dataset, 'model', 'target', ['features' => ['signal']], 'classification', $userId);

        $this->assertSame('failed', $job->status);
        $this->assertSame('Training failed safely; retry is allowed.', $job->error_message);
        $this->assertStringNotContainsString('secret storage detail', (string) json_encode($job->result));
        $this->assertDatabaseCount('ml_jobs', 1);
        $this->assertDatabaseHas('ml_jobs', ['id' => $job->id, 'status' => 'failed']);
    }

    public function test_late_failure_does_not_overwrite_terminal_completed_job_and_failure_is_not_recursive(): void
    {
        [$project, $dataset, $userId] = $this->makeSubmissionWorkspace();
        Storage::fake('local');
        Storage::disk('local')->put('datasets/data.csv', "signal,target\n1,0\n2,1\n");
        config(['services.ml.token' => 'feature-test-token']);
        Http::fake(['127.0.0.1:8001/train' => Http::response([
            'status' => 'completed',
            'model_id' => 'model',
            'artifact_path' => 'model.joblib',
            'metrics' => [],
        ])]);
        MlJob::updated(function (MlJob $job): void {
            if ($job->status === 'completed') {
                throw new \RuntimeException('late completion listener failure');
            }
        });

        $job = app(MlJobService::class)->submit($project, $dataset, 'model', 'target', ['features' => ['signal']], 'classification', $userId);

        $this->assertSame('completed', $job->status);
        $this->assertNull($job->error_message);
        $this->assertNotNull($job->finished_at);
        $this->assertDatabaseHas('ml_jobs', ['id' => $job->id, 'status' => 'completed', 'error_message' => null]);
        $this->assertDatabaseMissing('ml_jobs', ['id' => $job->id, 'status' => 'failed']);
        $this->assertDatabaseCount('ml_jobs', 1);
    }

    public function test_preparation_preview_is_scoped_and_forwards_configuration(): void
    {
        $this->seed(RoleSeeder::class);
        Storage::fake('local');
        Storage::disk('local')->put('datasets/prepare.csv', "a,b,target\n1,x,0\n1,x,0\n2,,1\n3,y,0\n");
        config(['services.ml.token' => 'feature-test-token']);
        Http::fake(['127.0.0.1:8001/prepare' => Http::response(['valid' => true, 'original_row_count' => 3, 'resulting_row_count' => 2])]);
        $user = User::factory()->create();
        $organization = Organization::create(['name' => 'Prep Labs', 'slug' => 'prep-labs', 'status' => 'active', 'registration_policy' => 'open', 'trial_ends_at' => now()->addDays(14), 'settings' => []]);
        $organization->memberships()->create(['user_id' => $user->id, 'role' => 'organization_owner', 'status' => 'active']);
        $project = $organization->projects()->create(['name' => 'Prep', 'status' => 'draft']);
        $dataset = Dataset::query()->create(['organization_id' => $organization->id, 'project_id' => $project->id, 'name' => 'prepare', 'file_path' => 'datasets/prepare.csv', 'status' => 'uploaded', 'metadata' => ['columns' => ['a', 'b', 'target']]]);
        $token = $user->createToken('test')->plainTextToken;
        $payload = ['dataset_id' => $dataset->id, 'target_column' => 'target', 'algorithm' => 'classification', 'features' => ['a', 'b'], 'preparation' => ['duplicate_handling' => 'remove_duplicates', 'missing' => ['a' => 'mean', 'b' => 'most_frequent'], 'type_overrides' => ['a' => 'numeric']]];

        $this->withToken($token)->postJson("/api/projects/{$project->id}/prepare", $payload)->assertOk()->assertJsonPath('valid', true);
        Http::assertSent(fn ($request) => str_contains($request->body(), '"duplicate_handling":"remove_duplicates"') && str_contains($request->body(), '"type_overrides":{"a":"numeric"}') && str_contains($request->body(), '"features":["a","b"]'));

        $other = Organization::create(['name' => 'Other', 'slug' => 'other-prep', 'status' => 'active', 'registration_policy' => 'open', 'trial_ends_at' => now()->addDays(14), 'settings' => []]);
        $this->withToken($token)->postJson("/api/projects/{$project->id}/prepare", [...$payload, 'dataset_id' => Dataset::query()->create(['organization_id' => $other->id, 'name' => 'x', 'file_path' => 'datasets/x.csv', 'status' => 'uploaded', 'metadata' => []])->id])->assertNotFound();
    }

    public function test_target_and_feature_selection_are_validated(): void
    {
        $this->seed(RoleSeeder::class);
        Http::fake();
        $user = User::factory()->create();
        $organization = Organization::create(['name' => 'Validation Labs', 'slug' => 'validation-labs', 'status' => 'active', 'registration_policy' => 'open', 'trial_ends_at' => now()->addDays(14), 'settings' => []]);
        $organization->memberships()->create(['user_id' => $user->id, 'role' => 'organization_owner', 'status' => 'active']);
        $project = $organization->projects()->create(['name' => 'Validation', 'status' => 'draft']);
        $dataset = Dataset::query()->create(['organization_id' => $organization->id, 'project_id' => $project->id, 'name' => 'data', 'file_path' => 'datasets/data.csv', 'status' => 'uploaded', 'metadata' => ['columns' => ['signal', 'id', 'churn']]]);
        $token = $user->createToken('test')->plainTextToken;
        $base = ['dataset_id' => $dataset->id, 'model_name' => 'model', 'algorithm' => 'classification', 'target_column' => 'churn', 'params' => []];

        $this->withToken($token)->postJson("/api/projects/{$project->id}/train", [...$base, 'target_column' => 'missing'])->assertUnprocessable();
        $this->withToken($token)->postJson("/api/projects/{$project->id}/train", [...$base, 'params' => ['features' => []]])->assertUnprocessable();
        $this->withToken($token)->postJson("/api/projects/{$project->id}/train", [...$base, 'params' => ['features' => ['missing']]])->assertUnprocessable();
        $this->withToken($token)->postJson("/api/projects/{$project->id}/train", [...$base, 'params' => ['features' => ['churn']]])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_default_and_empty_preparation_maps_are_sent_as_json_objects_with_all_features(): void
    {
        $this->seed(RoleSeeder::class);
        Storage::fake('local');
        Storage::disk('local')->put('datasets/prepare.csv', "a,b,target\n1,x,0\n2,y,1\n3,z,0\n4,w,1\n");
        config(['services.ml.token' => 'feature-test-token']);
        Http::fake(['127.0.0.1:8001/train' => Http::response(['status' => 'completed', 'model_id' => 'model', 'artifact_path' => 'model.joblib', 'metrics' => []])]);
        $user = User::factory()->create();
        $organization = Organization::create(['name' => 'Defaults', 'slug' => 'defaults', 'status' => 'active', 'registration_policy' => 'open', 'trial_ends_at' => now()->addDays(14), 'settings' => []]);
        $organization->memberships()->create(['user_id' => $user->id, 'role' => 'organization_owner', 'status' => 'active']);
        $project = $organization->projects()->create(['name' => 'Defaults', 'status' => 'draft']);
        $dataset = Dataset::query()->create(['organization_id' => $organization->id, 'project_id' => $project->id, 'name' => 'prepare', 'file_path' => 'datasets/prepare.csv', 'status' => 'uploaded', 'metadata' => ['columns' => ['a', 'b', 'target']]]);
        $token = $user->createToken('test')->plainTextToken;

        $this->withToken($token)->postJson("/api/projects/{$project->id}/train", [
            'dataset_id' => $dataset->id,
            'model_name' => 'model',
            'target_column' => 'target',
            'algorithm' => 'classification',
            'params' => ['features' => ['a', 'b'], 'preparation' => ['duplicate_handling' => 'keep', 'missing' => (object) [], 'type_overrides' => (object) []]],
        ])->assertCreated();

        Http::assertSent(fn ($request): bool => str_contains($request->body(), '"missing":{}')
            && str_contains($request->body(), '"type_overrides":{}')
            && str_contains($request->body(), '"features":["a","b"]'));
    }

    /** @return array{0: Project, 1: Dataset, 2: int} */
    private function makeSubmissionWorkspace(): array
    {
        $this->seed(RoleSeeder::class);
        $user = User::factory()->create();
        $organization = Organization::create(['name' => 'Reliability', 'slug' => 'reliability', 'status' => 'active', 'registration_policy' => 'open', 'trial_ends_at' => now()->addDays(14), 'settings' => []]);
        $organization->memberships()->create(['user_id' => $user->id, 'role' => 'organization_owner', 'status' => 'active']);
        $project = $organization->projects()->create(['name' => 'Project', 'status' => 'draft']);
        $dataset = Dataset::query()->create([
            'organization_id' => $organization->id,
            'project_id' => $project->id,
            'name' => 'data',
            'file_path' => 'datasets/data.csv',
            'status' => 'uploaded',
            'metadata' => ['columns' => ['signal', 'target']],
        ]);

        return [$project, $dataset, $user->id];
    }
}
