<?php

namespace Tests\Feature;

use App\Models\Dataset;
use App\Models\MlJob;
use App\Models\Organization;
use App\Models\PredictionRun;
use App\Models\Project;
use App\Models\User;
use App\Services\MlJobService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

class TenantRelationshipConsistencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_and_dataset_relationships_exclude_cross_organization_records_and_handle_missing_relationships(): void
    {
        [$organizationA, $projectA] = $this->organizationWithProject('tenant-a');
        [$organizationB, $projectB] = $this->organizationWithProject('tenant-b');

        $validDataset = Dataset::query()->create([
            'organization_id' => $organizationA->id,
            'project_id' => $projectA->id,
            'name' => 'valid',
            'status' => 'uploaded',
            'metadata' => [],
        ]);
        $foreignDatasetOnProject = Dataset::query()->create([
            'organization_id' => $organizationB->id,
            'project_id' => $projectA->id,
            'name' => 'foreign-on-project',
            'status' => 'uploaded',
            'metadata' => [],
        ]);
        $foreignProjectOnDataset = Dataset::query()->create([
            'organization_id' => $organizationA->id,
            'project_id' => $projectB->id,
            'name' => 'foreign-project',
            'status' => 'uploaded',
            'metadata' => [],
        ]);
        $unassignedDataset = Dataset::query()->create([
            'organization_id' => $organizationA->id,
            'project_id' => null,
            'name' => 'unassigned',
            'status' => 'uploaded',
            'metadata' => [],
        ]);

        $this->assertSame([$validDataset->id], $projectA->fresh()->datasets()->orderBy('name')->pluck('id')->all());
        $this->assertNull($foreignDatasetOnProject->project()->first());
        $this->assertNull($foreignProjectOnDataset->project()->first());
        $this->assertNull($unassignedDataset->project()->first());
        $this->assertSame($projectA->id, $validDataset->project()->firstOrFail()->id);
        $this->assertSame($organizationA->id, $projectA->fresh()->organization_id);
        $this->assertSame($organizationB->id, $projectB->fresh()->organization_id);
    }

    public function test_ml_job_and_prediction_relationships_exclude_cross_organization_records_and_handle_missing_relationships(): void
    {
        [$organizationA, $projectA] = $this->organizationWithProject('job-tenant-a');
        [$organizationB, $projectB] = $this->organizationWithProject('job-tenant-b');
        $datasetA = $this->dataset($organizationA, $projectA, 'dataset-a');
        $datasetB = $this->dataset($organizationB, $projectB, 'dataset-b');

        $validJob = $this->job($organizationA, $projectA, $datasetA, 'valid');
        $jobWithForeignProject = $this->job($organizationB, $projectA, $datasetB, 'foreign-project');
        $jobWithForeignDataset = $this->job($organizationA, $projectA, $datasetB, 'foreign-dataset');
        $jobWithoutDataset = $this->job($organizationA, $projectA, null, 'no-dataset');

        $this->assertSame($projectA->id, $validJob->project()->firstOrFail()->id);
        $this->assertSame($datasetA->id, $validJob->dataset()->firstOrFail()->id);
        $this->assertNull($jobWithForeignProject->project()->first());
        $this->assertNull($jobWithForeignDataset->dataset()->first());
        $this->assertNull($jobWithoutDataset->dataset()->first());
        $this->assertTrue($projectA->fresh()->jobs()->whereKey($validJob->id)->exists());
        $this->assertFalse($projectA->fresh()->jobs()->whereKey($jobWithForeignProject->id)->exists());
        $this->assertNull($validJob->setAttribute('project_id', Str::uuid()->toString())->project()->first());
        $this->assertNull($validJob->setAttribute('dataset_id', null)->dataset()->first());

        $user = User::factory()->create();
        $validRun = PredictionRun::query()->create([
            'organization_id' => $organizationA->id,
            'ml_job_id' => $validJob->id,
            'user_id' => $user->id,
            'name' => 'valid-run',
            'input_filename' => 'input.csv',
            'status' => 'completed',
            'result' => [],
        ]);
        $foreignRun = PredictionRun::query()->create([
            'organization_id' => $organizationA->id,
            'ml_job_id' => $jobWithForeignProject->id,
            'user_id' => $user->id,
            'name' => 'foreign-run',
            'input_filename' => 'input.csv',
            'status' => 'completed',
            'result' => [],
        ]);

        $this->assertSame($validJob->id, $validRun->mlJob()->firstOrFail()->id);
        $this->assertNull($foreignRun->mlJob()->first());
    }

    public function test_training_submission_requires_matching_non_null_project_and_dataset_organizations(): void
    {
        [$organizationA, $projectA] = $this->organizationWithProject('training-tenant-a');
        [$organizationB, $projectB] = $this->organizationWithProject('training-tenant-b');
        $datasetB = $this->dataset($organizationB, $projectB, 'training-b');
        Http::fake();

        foreach ([$datasetB] as $dataset) {
            try {
                app(MlJobService::class)->submit($projectA, $dataset, 'model', 'target', [], 'classification');
                $this->fail('Cross-organization training submission was accepted.');
            } catch (InvalidArgumentException) {
                $this->assertDatabaseCount('ml_jobs', 0);
            }
        }

        $invalidDataset = new Dataset(['organization_id' => null, 'name' => 'invalid', 'status' => 'uploaded', 'metadata' => []]);
        try {
            app(MlJobService::class)->submit($projectA, $invalidDataset, 'model', 'target', [], 'classification');
            $this->fail('Training submission with null dataset organization was accepted.');
        } catch (InvalidArgumentException) {
            $this->assertDatabaseCount('ml_jobs', 0);
        }

        Http::assertNothingSent();
    }

    /** @return array{Organization, Project} */
    private function organizationWithProject(string $slug): array
    {
        $organization = Organization::query()->create([
            'name' => $slug,
            'slug' => $slug,
            'status' => 'active',
            'registration_policy' => 'open',
            'settings' => [],
        ]);
        $project = $organization->projects()->create(['name' => $slug, 'status' => 'draft']);

        return [$organization, $project];
    }

    private function dataset(Organization $organization, Project $project, string $name): Dataset
    {
        return Dataset::query()->create([
            'organization_id' => $organization->id,
            'project_id' => $project->id,
            'name' => $name,
            'status' => 'uploaded',
            'metadata' => [],
        ]);
    }

    private function job(Organization $organization, Project $project, ?Dataset $dataset, string $name): MlJob
    {
        return MlJob::query()->create([
            'organization_id' => $organization->id,
            'project_id' => $project->id,
            'dataset_id' => $dataset?->id,
            'job_type' => 'training',
            'status' => 'completed',
            'model_name' => $name,
            'target_column' => 'target',
            'params' => [],
            'result' => [],
        ]);
    }
}
