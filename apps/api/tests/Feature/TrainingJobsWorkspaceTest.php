<?php

namespace Tests\Feature;

use App\Models\Dataset;
use App\Models\MlJob;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TrainingJobsWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_training_job_list_detail_authorization_scoping_and_no_artifact_leak(): void
    {
        $this->seed(RoleSeeder::class);
        [$organization, $project, $dataset, $user, $token] = $this->organizationUserProjectDataset('jobs-labs');
        $other = Organization::create(['name' => 'Other', 'slug' => 'other-jobs', 'status' => 'active', 'registration_policy' => 'open', 'trial_ends_at' => now()->addDays(14), 'settings' => []]);
        $otherProject = $other->projects()->create(['name' => 'Other', 'status' => 'draft']);
        $otherDataset = Dataset::query()->create(['organization_id' => $other->id, 'project_id' => $otherProject->id, 'name' => 'other', 'file_path' => 'datasets/other.csv', 'status' => 'uploaded', 'metadata' => []]);

        $job = MlJob::query()->create([
            'organization_id' => $organization->id,
            'project_id' => $project->id,
            'dataset_id' => $dataset->id,
            'job_type' => 'training',
            'status' => 'completed',
            'model_name' => 'Retention model',
            'target_column' => 'churn',
            'params' => [
                'algorithm' => 'classification',
                'estimator' => 'random_forest',
                'features' => ['signal'],
                'business_objective' => 'Predict customer churn',
                'preparation' => ['duplicate_handling' => 'keep'],
            ],
            'result' => [
                'status' => 'completed',
                'model_id' => 'model-id',
                'artifact_path' => 'model-id.joblib',
                'estimator' => 'random_forest',
                'problem_type' => 'classification',
                'metrics' => ['accuracy' => 0.9, 'f1_weighted' => 0.8],
                'evaluation' => ['warnings' => ['small test set'], 'confusion_matrix' => ['matrix' => [[1, 0], [0, 1]]]],
                'explainability' => ['available' => true, 'not_causation' => 'not proof of causation'],
                'feature_importance' => [],
                'feature_schema' => [['name' => 'signal', 'type' => 'number']],
                'preparation' => ['original_row_count' => 10, 'resulting_row_count' => 10],
                'training_rows' => 8,
                'test_rows' => 2,
            ],
            'queued_at' => now()->subMinutes(3),
            'started_at' => now()->subMinutes(2),
            'finished_at' => now()->subMinute(),
        ]);
        MlJob::query()->create([
            'organization_id' => $other->id,
            'project_id' => $otherProject->id,
            'dataset_id' => $otherDataset->id,
            'job_type' => 'training',
            'status' => 'completed',
            'model_name' => 'Other model',
            'target_column' => 'x',
            'params' => [],
            'result' => ['status' => 'completed', 'artifact_path' => 'other.joblib'],
        ]);

        $list = $this->withToken($token)->getJson("/api/organizations/{$organization->id}/jobs?search=Retention&per_page=10");
        $list->assertOk()
            ->assertJsonPath('data.0.id', $job->id)
            ->assertJsonPath('data.0.name', 'Retention model')
            ->assertJsonPath('data.0.dataset', 'retention')
            ->assertJsonPath('data.0.business_objective', 'Predict customer churn')
            ->assertJsonPath('data.0.problem_type', 'classification')
            ->assertJsonPath('data.0.algorithm', 'random_forest')
            ->assertJsonPath('data.0.key_metrics.accuracy', 0.9)
            ->assertJsonPath('data.0.has_warnings', true)
            ->assertJsonMissingPath('data.0.result')
            ->assertJsonMissingPath('data.0.result.artifact_path');
        $this->assertStringNotContainsString('artifact_path', $list->getContent());
        $this->assertCount(1, $list->json('data'));

        $detail = $this->withToken($token)->getJson("/api/organizations/{$organization->id}/jobs/{$job->id}");
        $detail->assertOk()
            ->assertJsonPath('params.business_objective', 'Predict customer churn')
            ->assertJsonPath('result.metrics.accuracy', 0.9)
            ->assertJsonPath('result.feature_schema.0.name', 'signal')
            ->assertJsonMissingPath('result.artifact_path');
        $this->assertStringNotContainsString('model-id.joblib', $detail->getContent());

        $projectDetail = $this->withToken($token)->getJson("/api/projects/{$project->id}/jobs/{$job->id}");
        $projectDetail->assertOk()->assertJsonPath('id', $job->id)->assertJsonMissingPath('result.artifact_path');

        $this->withToken($token)->getJson("/api/organizations/{$other->id}/jobs")->assertForbidden();
        $this->withToken($token)->getJson("/api/organizations/{$organization->id}/jobs/not-a-job")->assertNotFound();
    }

    public function test_training_submission_persists_objective_without_sending_it_to_ml_or_leaking_artifact(): void
    {
        $this->seed(RoleSeeder::class);
        Storage::fake('local');
        Storage::disk('local')->put('datasets/train.csv', "signal,target\n1,0\n2,0\n3,1\n4,1\n5,0\n6,1\n");
        [$organization, $project, $dataset, $user, $token] = $this->organizationUserProjectDataset('draft-labs', false);
        config(['services.ml.token' => 'test-token']);
        Http::fake(['127.0.0.1:8001/train' => Http::response([
            'status' => 'completed',
            'model_id' => 'model',
            'artifact_path' => 'model.joblib',
            'metrics' => ['accuracy' => 1.0],
            'estimator' => 'random_forest',
            'problem_type' => 'classification',
        ])]);

        $response = $this->withToken($token)->postJson("/api/projects/{$project->id}/train", [
            'dataset_id' => $dataset->id,
            'model_name' => 'Draft model',
            'target_column' => 'target',
            'algorithm' => 'classification',
            'params' => [
                'estimator' => 'random_forest',
                'features' => ['signal'],
                'business_objective' => 'Predict late invoices',
                'problem_type_reason' => 'binary target',
                'algorithm_reason' => 'robust default',
                'suggested_config' => ['target' => 'target'],
            ],
        ]);

        $response->assertCreated()->assertJsonMissingPath('job.result.artifact_path');
        $this->assertStringNotContainsString('model.joblib', $response->getContent());
        $job = MlJob::query()->firstOrFail();
        $this->assertSame('Predict late invoices', $job->params['business_objective']);
        $this->assertSame('binary target', $job->params['problem_type_reason']);
        $this->assertSame('robust default', $job->params['algorithm_reason']);
        $this->assertSame('model.joblib', $job->result['artifact_path']);
        Http::assertSent(function ($request): bool {
            $metadata = json_decode($request->data()['metadata'] ?? '{}', true);

            return ! array_key_exists('business_objective', $metadata['params'] ?? [])
                && ! array_key_exists('problem_type_reason', $metadata['params'] ?? [])
                && ! array_key_exists('algorithm_reason', $metadata['params'] ?? [])
                && ! array_key_exists('suggested_config', $metadata['params'] ?? []);
        });
    }

    /**
     * @return array{Organization, Project, Dataset, User, string}
     */
    private function organizationUserProjectDataset(string $slug, bool $createDataset = true): array
    {
        $organization = Organization::create(['name' => 'Jobs Labs', 'slug' => $slug, 'status' => 'active', 'registration_policy' => 'open', 'trial_ends_at' => now()->addDays(14), 'settings' => []]);
        $user = User::factory()->create();
        $organization->memberships()->create(['user_id' => $user->id, 'role' => 'organization_owner', 'status' => 'active']);
        $project = $organization->projects()->create(['name' => 'Project', 'status' => 'draft']);
        $dataset = Dataset::query()->create([
            'organization_id' => $organization->id,
            'project_id' => $project->id,
            'name' => $createDataset ? 'retention' : 'train',
            'file_path' => $createDataset ? 'datasets/retention.csv' : 'datasets/train.csv',
            'status' => 'uploaded',
            'metadata' => ['columns' => $createDataset ? ['signal', 'churn'] : ['signal', 'target']],
        ]);

        return [$organization, $project, $dataset, $user, $user->createToken('test')->plainTextToken];
    }
}
