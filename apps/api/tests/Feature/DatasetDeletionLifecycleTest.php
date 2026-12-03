<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\DatasetController;
use App\Models\Dataset;
use App\Models\MlJob;
use App\Models\Organization;
use App\Models\PredictionRun;
use App\Models\Project;
use App\Models\SavedReport;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class DatasetDeletionLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_authorized_user_can_delete_eligible_dataset_and_audit_and_files_are_consistent(): void
    {
        $this->seed(RoleSeeder::class);
        Storage::fake('local');
        [$organization, $dataset, $user, $token] = $this->organizationDatasetUser('eligible');
        Storage::disk('local')->put('datasets/data.csv', "a,b\n1,2\n");
        $dataset->update(['file_path' => 'datasets/data.csv']);

        $response = $this->withToken($token)->deleteJson("/api/organizations/{$organization->id}/datasets/{$dataset->id}");
        $response->assertOk()->assertJsonPath('deleted', true)->assertJsonMissingPath('file_path');
        $this->assertStringNotContainsString('datasets/data.csv', $response->getContent());
        $this->assertDatabaseMissing('datasets', ['id' => $dataset->id]);
        $this->assertFalse(Storage::disk('local')->exists('datasets/data.csv'));
        $this->assertSame([], Storage::disk('local')->allFiles('dataset-deletions'));
        $this->assertDatabaseHas('dataset_activity_logs', [
            'organization_id' => $organization->id,
            'dataset_id' => $dataset->id,
            'dataset_name' => 'data',
            'user_id' => $user->id,
            'action' => 'dataset.delete',
            'outcome' => 'success',
        ]);

        $activity = $this->withToken($token)->getJson("/api/organizations/{$organization->id}/dataset-activity?dataset_id={$dataset->id}");
        $activity->assertOk()->assertJsonPath('data.0.outcome', 'success')->assertJsonPath('data.0.organization_id', $organization->id);
        $this->assertStringNotContainsString('datasets/data.csv', $activity->getContent());

        $list = $this->withToken($token)->getJson('/api/datasets');
        $list->assertOk()->assertJsonCount(0);
        $this->assertSame([], $list->json());
    }

    public function test_unauthorized_user_cannot_delete_dataset(): void
    {
        $this->seed(RoleSeeder::class);
        Storage::fake('local');
        [$organization, $dataset, $user, $token] = $this->organizationDatasetUser('unauthorized');
        $organization->memberships()->where('user_id', $user->id)->update(['role' => 'organization_member']);
        Storage::disk('local')->put('datasets/data.csv', "a,b\n1,2\n");
        $dataset->update(['file_path' => 'datasets/data.csv']);

        $this->withToken($token)->deleteJson("/api/organizations/{$organization->id}/datasets/{$dataset->id}")->assertForbidden();
        $this->assertDatabaseHas('datasets', ['id' => $dataset->id]);
        $this->assertTrue(Storage::disk('local')->exists('datasets/data.csv'));
        $this->assertDatabaseHas('dataset_activity_logs', ['outcome' => 'blocked', 'action' => 'dataset.delete']);
        $this->assertDatabaseMissing('dataset_activity_logs', ['outcome' => 'success']);
    }

    public function test_inactive_user_cannot_delete_dataset(): void
    {
        $this->seed(RoleSeeder::class);
        Storage::fake('local');
        [$organization, $dataset, $user, $token] = $this->organizationDatasetUser('inactive');
        $user->update(['status' => 'inactive']);

        $this->withToken($token)->deleteJson("/api/organizations/{$organization->id}/datasets/{$dataset->id}")->assertForbidden();
        $this->assertDatabaseHas('datasets', ['id' => $dataset->id]);
    }

    public function test_user_cannot_delete_dataset_from_another_organization(): void
    {
        $this->seed(RoleSeeder::class);
        Storage::fake('local');
        [$organization, $dataset, $user, $token] = $this->organizationDatasetUser('owner-org');
        $other = Organization::create(['name' => 'Other', 'slug' => 'other-org', 'status' => 'active', 'registration_policy' => 'open', 'trial_ends_at' => now()->addDays(14), 'settings' => []]);
        $otherProject = $other->projects()->create(['name' => 'Other', 'status' => 'draft']);
        $foreign = Dataset::query()->create(['organization_id' => $other->id, 'project_id' => $otherProject->id, 'name' => 'foreign', 'file_path' => 'datasets/foreign.csv', 'status' => 'uploaded', 'metadata' => []]);
        Storage::disk('local')->put('datasets/foreign.csv', "a,b\n1,2\n");

        $this->withToken($token)->deleteJson("/api/organizations/{$organization->id}/datasets/{$foreign->id}")->assertNotFound();
        $this->assertDatabaseHas('datasets', ['id' => $foreign->id]);
        $this->assertTrue(Storage::disk('local')->exists('datasets/foreign.csv'));
    }

    public function test_dataset_with_trained_model_prediction_activity_and_report_is_protected_server_side(): void
    {
        $this->seed(RoleSeeder::class);
        Storage::fake('local');
        [$organization, $dataset, $user, $token] = $this->organizationDatasetUser('protected');
        $project = $organization->projects()->firstOrFail();
        Storage::disk('local')->put('datasets/data.csv', "a,b\n1,2\n");
        $dataset->update(['file_path' => 'datasets/data.csv']);
        $job = MlJob::query()->create([
            'organization_id' => $organization->id,
            'project_id' => $project->id,
            'dataset_id' => $dataset->id,
            'job_type' => 'training',
            'status' => 'completed',
            'model_name' => 'model',
            'target_column' => 'b',
            'params' => [],
            'result' => [
                'status' => 'completed',
                'model_id' => null,
                'artifact_path' => null,
                'estimator' => 'random_forest',
                'problem_type' => 'classification',
            ],
        ]);
        $job->forceFill(['result' => [
            'status' => 'completed',
            'model_id' => $job->id,
            'artifact_path' => $job->id.'.joblib',
            'estimator' => 'random_forest',
            'problem_type' => 'classification',
        ]])->save();
        PredictionRun::query()->create([
            'organization_id' => $organization->id,
            'ml_job_id' => $job->id,
            'user_id' => $user->id,
            'name' => 'prediction',
            'input_filename' => 'input.csv',
            'status' => 'completed',
            'result' => [],
        ]);
        SavedReport::query()->create(['organization_id' => $organization->id, 'user_id' => $user->id, 'name' => 'report', 'source_type' => 'dataset', 'source_id' => $dataset->id]);

        $response = $this->withToken($token)->deleteJson("/api/organizations/{$organization->id}/datasets/{$dataset->id}");
        $response->assertStatus(409)->assertJsonPath('usage.has_trained_model', true)->assertJsonPath('usage.has_prediction_activity', true)->assertJsonPath('usage.has_report', true);
        $this->assertStringContainsString('associated with a trained model and prediction activity', $response->json('message'));
        $this->assertDatabaseHas('datasets', ['id' => $dataset->id]);
        $this->assertDatabaseHas('ml_jobs', ['id' => $job->id, 'dataset_id' => $dataset->id]);
        $this->assertTrue(Storage::disk('local')->exists('datasets/data.csv'));
        $this->assertDatabaseHas('dataset_activity_logs', ['outcome' => 'blocked', 'dataset_id' => $dataset->id]);
        $this->assertDatabaseMissing('dataset_activity_logs', ['outcome' => 'success']);
    }

    public function test_dataset_storage_paths_are_single_files_canonically_inside_datasets_directory(): void
    {
        $this->seed(RoleSeeder::class);
        Storage::fake('local');
        $disk = Storage::disk('local');
        $disk->put('datasets/valid.csv', "a,b\n1,2\n");
        $controller = app(DatasetController::class);
        $method = new \ReflectionMethod($controller, 'safeDatasetPath');
        $safePath = fn (mixed $path): mixed => $method->invoke($controller, $path);

        $this->assertSame('datasets/valid.csv', $safePath('datasets/valid.csv'));
        $this->assertNull($safePath('datasets/missing.csv'));

        $malformed = [
            null,
            '',
            'datasets',
            'datasets/',
            'datasets/.',
            'datasets/..',
            'datasets/foo',
            'datasets/foo/..',
            'datasets/foo/../valid.csv',
            'datasets/foo\\..\\valid.csv',
            'datasets/..\\outside.csv',
            'datasets//valid.csv',
            'datasets/foo\\valid.csv',
            'datasets/valid.csv/',
            'datasets/valid.csv\\',
            'datasets/C:\\outside.csv',
            'datasets/C:/outside.csv',
            'datasets/php://filter',
            '/datasets/valid.csv',
            'datasets\\valid.csv',
            'datasets/%2e%2e%2foutside.csv',
            'datasets/%2e%2e%5coutside.csv',
            'datasets/%252e%252e%252foutside.csv',
            'datasets/%2e%2e',
            'datasets/%00',
            'datasets/foo%00bar',
            'datasets/foo%',
            'datasets/foo%ZZ',
            'datasets/foo%2',
            'datasets/valid.csv ',
            'datasets/valid.csv.',
            'datasets/NUL',
        ];
        foreach ($malformed as $path) {
            $this->assertNull($safePath($path), 'Unsafe path accepted: '.(is_string($path) ? $path : json_encode($path)));
        }

        // Traversal/absolute attempts never touch files outside the datasets directory.
        $outsidePath = $disk->path('outside-secret.csv');
        file_put_contents($outsidePath, 'secret');
        foreach (['datasets/../outside-secret.csv', 'datasets/..\\outside-secret.csv', 'datasets/%2e%2e%2foutside-secret.csv', 'datasets/outside-secret.csv'] as $unsafePath) {
            $this->assertNull($safePath($unsafePath));
        }
        $this->assertSame('secret', file_get_contents($outsidePath));

        // Symlinks are rejected rather than resolved to their target, including targets inside datasets.
        $symlink = $disk->path('datasets/link.csv');
        if (@symlink($disk->path('datasets/valid.csv'), $symlink)) {
            $this->assertNull($safePath('datasets/link.csv'));
        } else {
            $this->markTestSkipped('Symlinks are not supported on this filesystem.');
        }
    }

    public function test_direct_api_call_rechecks_dependencies_and_does_not_trust_ui_status(): void
    {
        $this->seed(RoleSeeder::class);
        Storage::fake('local');
        [$organization, $dataset, $user, $token] = $this->organizationDatasetUser('recheck');
        $project = $organization->projects()->firstOrFail();
        MlJob::query()->create(['organization_id' => $organization->id, 'project_id' => $project->id, 'dataset_id' => $dataset->id, 'job_type' => 'training', 'status' => 'queued', 'model_name' => 'job', 'target_column' => 'b', 'params' => [], 'result' => []]);

        // Simulate a stale UI showing eligible deletion; backend still blocks.
        $this->withToken($token)->deleteJson("/api/organizations/{$organization->id}/datasets/{$dataset->id}")->assertStatus(409);
        $this->assertDatabaseHas('datasets', ['id' => $dataset->id]);
    }

    public function test_database_failure_rolls_back_and_restores_file_without_partial_deletion(): void
    {
        $this->seed(RoleSeeder::class);
        Storage::fake('local');
        [$organization, $dataset, $user, $token] = $this->organizationDatasetUser('rollback');
        Storage::disk('local')->put('datasets/data.csv', "a,b\n1,2\n");
        $dataset->update(['file_path' => 'datasets/data.csv']);
        DB::listen(function ($query): void {
            $sql = strtolower(trim((string) $query->sql));
            if (str_starts_with($sql, 'delete from') && str_contains($sql, 'datasets')) {
                throw new RuntimeException('forced failure');
            }
        });

        $this->withToken($token)->deleteJson("/api/organizations/{$organization->id}/datasets/{$dataset->id}")->assertStatus(500);
        $this->assertDatabaseHas('datasets', ['id' => $dataset->id, 'file_path' => 'datasets/data.csv']);
        $this->assertTrue(Storage::disk('local')->exists('datasets/data.csv'));
        $this->assertSame([], Storage::disk('local')->allFiles('dataset-deletions'));
        $this->assertDatabaseMissing('dataset_activity_logs', ['outcome' => 'success']);
        $this->assertDatabaseHas('dataset_activity_logs', ['outcome' => 'failed']);
    }

    /**
     * @return array{Organization, Dataset, User, string}
     */
    private function organizationDatasetUser(string $slug): array
    {
        $organization = Organization::create(['name' => 'Org', 'slug' => $slug, 'status' => 'active', 'registration_policy' => 'open', 'trial_ends_at' => now()->addDays(14), 'settings' => []]);
        $user = User::factory()->create();
        $organization->memberships()->create(['user_id' => $user->id, 'role' => 'organization_owner', 'status' => 'active']);
        /** @var Project $project */
        $project = $organization->projects()->create(['name' => 'Project', 'status' => 'draft']);
        $dataset = Dataset::query()->create(['organization_id' => $organization->id, 'project_id' => $project->id, 'name' => 'data', 'file_path' => 'datasets/data.csv', 'status' => 'uploaded', 'metadata' => ['columns' => ['a', 'b'], 'row_count' => 1, 'column_count' => 2]]);

        return [$organization, $dataset, $user, $user->createToken('test')->plainTextToken];
    }
}
