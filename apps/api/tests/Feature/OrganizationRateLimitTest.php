<?php

namespace Tests\Feature;

use App\Models\Dataset;
use App\Models\MlJob;
use App\Models\Organization;
use App\Models\PredictionRun;
use App\Models\Project;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OrganizationRateLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_sensitive_organization_routes_have_targeted_limits_without_global_throttling(): void
    {
        $routes = Route::getRoutes()->getRoutes();

        $this->assertRouteMiddleware($routes, 'api/organizations/{organization}/invitations', 'POST', 'throttle:invitation-create');
        $this->assertRouteMiddleware($routes, 'api/organizations/{organization}/invitations/{invitation}', 'DELETE', 'throttle:invitation-revoke');
        $this->assertRouteMiddleware($routes, 'api/invitations/{invitation}/accept', 'POST', 'throttle:invitation-respond');
        $this->assertRouteMiddleware($routes, 'api/invitations/{invitation}/reject', 'POST', 'throttle:invitation-respond');
        $this->assertRouteMiddleware($routes, 'api/organizations/{organization}/users', 'POST', 'throttle:organization-user-create');
        $this->assertRouteMiddleware($routes, 'api/organizations/{organization}/memberships/{membership}', 'PATCH', 'throttle:membership');
        $this->assertRouteMiddleware($routes, 'api/organizations/{organization}/memberships/{membership}', 'DELETE', 'throttle:membership');
        $this->assertRouteMiddleware($routes, 'api/datasets', 'POST', 'throttle:dataset-upload');
        $this->assertRouteMiddleware($routes, 'api/projects/{project}/prepare', 'POST', 'throttle:dataset-prepare');
        $this->assertRouteMiddleware($routes, 'api/projects/{project}/train', 'POST', 'throttle:training');
        $this->assertRouteMiddleware($routes, 'api/organizations/{organization}/predictions', 'POST', 'throttle:prediction');

        // Existing authentication limits remain intact; no global api throttle was introduced.
        $this->assertRouteMiddleware($routes, 'api/login', 'POST', 'throttle:login');
        $this->assertRouteMiddleware($routes, 'api/register', 'POST', 'throttle:register');
        $this->assertRouteMiddleware($routes, 'api/email/verification-notification', 'POST', 'throttle:6,1');
        foreach ($routes as $route) {
            $this->assertNotContains('throttle:api', $route->middleware());
        }
    }

    public function test_organization_user_creation_returns_429_after_targeted_limit_and_normal_requests_succeed(): void
    {
        $this->seed(RoleSeeder::class);
        Notification::fake();
        $owner = User::factory()->create();
        $organization = Organization::query()->create(['name' => 'Limited', 'slug' => 'limited', 'status' => 'active', 'registration_policy' => 'open']);
        $organization->memberships()->create(['user_id' => $owner->id, 'role' => 'organization_owner', 'status' => 'active']);
        $token = $owner->createToken('t')->plainTextToken;
        $url = '/api/organizations/'.$organization->id.'/users';

        // Normal valid request still succeeds.
        $this->withToken($token)->postJson($url, [
            'name' => 'Normal', 'email' => 'normal@example.test', 'password' => 'password123',
        ])->assertCreated();

        // Invalid requests count toward the same targeted limiter; standard 429 is returned.
        for ($attempt = 1; $attempt <= 9; $attempt++) {
            $this->withToken($token)->postJson($url, [])->assertStatus(422);
        }
        $this->withToken($token)->postJson($url, [])->assertStatus(429);
    }

    public function test_dataset_upload_throttle_allows_first_ten_and_returns_429_on_eleventh_valid_upload(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        Storage::fake('local');
        $owner = User::factory()->create();
        $organization = Organization::query()->create(['name' => 'Upload limit', 'slug' => 'upload-limit', 'status' => 'active', 'registration_policy' => 'open']);
        $organization->memberships()->create(['user_id' => $owner->id, 'role' => 'organization_owner', 'status' => 'active']);
        $token = $owner->createToken('t')->plainTextToken;
        $url = '/api/datasets';
        $payload = ['organization_id' => $organization->id];
        $file = fn (): UploadedFile => UploadedFile::fake()->createWithContent('data.csv', "name,value\nAlice,1\n");

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            app('auth')->forgetGuards();
            $this->withToken($token)->postJson($url, [...$payload, 'file' => $file()])->assertCreated();
        }
        $this->assertSame(10, Dataset::query()->count());

        app('auth')->forgetGuards();
        $this->withToken($token)->postJson($url, [...$payload, 'file' => $file()])->assertStatus(429);
        $this->assertSame(10, Dataset::query()->count());
        $this->assertCount(10, Storage::disk('local')->allFiles('datasets'));
    }

    public function test_normal_valid_dataset_upload_succeeds_with_201_record_and_file(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        Storage::fake('local');
        $owner = User::factory()->create();
        $organization = Organization::query()->create(['name' => 'Valid upload', 'slug' => 'valid-upload', 'status' => 'active', 'registration_policy' => 'open']);
        $organization->memberships()->create(['user_id' => $owner->id, 'role' => 'organization_owner', 'status' => 'active']);
        $project = $organization->projects()->create(['name' => 'Project', 'status' => 'draft']);
        $token = $owner->createToken('t')->plainTextToken;

        $response = $this->withToken($token)->postJson('/api/datasets', [
            'organization_id' => $organization->id,
            'project_id' => $project->id,
            'name' => 'Valid CSV',
            'file' => UploadedFile::fake()->createWithContent('valid.csv', "name,value\nAlice,1\n"),
        ]);

        $response->assertCreated()->assertJsonPath('message', 'Dataset uploaded and analyzed successfully.');
        $datasetId = $response->json('dataset.id');
        $this->assertNotNull($datasetId);
        $this->assertDatabaseHas('datasets', [
            'id' => $datasetId,
            'organization_id' => $organization->id,
            'project_id' => $project->id,
            'name' => 'Valid CSV',
            'status' => 'uploaded',
        ]);
        $storedPath = Dataset::query()->whereKey($datasetId)->value('file_path');
        $this->assertIsString($storedPath);
        $this->assertStringStartsWith('datasets/', $storedPath);
        $this->assertTrue(Storage::disk('local')->exists($storedPath));
    }

    public function test_training_throttle_allows_first_five_and_returns_429_on_sixth_valid_submission(): void
    {
        [$organization, $project, $token, $payload] = $this->trainingFixture('training-throttle');

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            app('auth')->forgetGuards();
            $this->withToken($token)
                ->postJson('/api/projects/'.$project->id.'/train', [...$payload, 'model_name' => 'model-'.$attempt])
                ->assertCreated();
        }

        app('auth')->forgetGuards();
        $this->withToken($token)
            ->postJson('/api/projects/'.$project->id.'/train', [...$payload, 'model_name' => 'model-6'])
            ->assertStatus(429);
    }

    public function test_normal_valid_training_submission_succeeds_and_existing_permissions_apply(): void
    {
        [$organization, $project, $token, $payload] = $this->trainingFixture('valid-training');

        app('auth')->forgetGuards();
        $this->withToken($token)->postJson('/api/projects/'.$project->id.'/train', $payload)
            ->assertCreated()
            ->assertJsonPath('job.status', 'completed')
            ->assertJsonPath('job.project_id', $project->id);
        $this->assertDatabaseHas('ml_jobs', ['project_id' => $project->id, 'status' => 'completed']);
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/train'));

        // Existing permissions still apply before the ML request.
        $member = User::factory()->create();
        $organization->memberships()->create(['user_id' => $member->id, 'role' => 'organization_member', 'status' => 'active']);
        app('auth')->forgetGuards();
        $this->withToken($member->createToken('t')->plainTextToken)
            ->postJson('/api/projects/'.$project->id.'/train', $payload)
            ->assertForbidden();
    }

    public function test_expensive_upload_prepare_training_and_prediction_operations_return_429_after_targeted_limits(): void
    {
        $this->seed(RoleSeeder::class);
        $owner = User::factory()->create();
        $organization = Organization::query()->create(['name' => 'Expensive', 'slug' => 'expensive', 'status' => 'active', 'registration_policy' => 'open']);
        $organization->memberships()->create(['user_id' => $owner->id, 'role' => 'organization_owner', 'status' => 'active']);
        $project = $organization->projects()->create(['name' => 'Project', 'status' => 'draft']);
        $token = $owner->createToken('t')->plainTextToken;

        $operations = [
            ['/api/projects/'.$project->id.'/prepare', [], 10],
            ['/api/projects/'.$project->id.'/train', [], 5],
            ['/api/organizations/'.$organization->id.'/predictions', [], 10],
        ];

        foreach ($operations as [$url, $payload, $limit]) {
            for ($attempt = 1; $attempt <= $limit; $attempt++) {
                app('auth')->forgetGuards();
                $this->withToken($token)->postJson($url, $payload)->assertStatus(422);
            }
            app('auth')->forgetGuards();
            $response = $this->withToken($token)->postJson($url, $payload);
            $this->assertSame(429, $response->status(), $url.' '.$response->getContent());
        }
    }

    public function test_prediction_throttle_allows_first_ten_and_returns_429_on_eleventh_valid_prediction(): void
    {
        [$organization, $model, $token] = $this->predictionFixture('prediction-throttle');
        $url = '/api/organizations/'.$organization->id.'/predictions';
        $payload = ['model_id' => $model->id];
        $csv = fn (): UploadedFile => UploadedFile::fake()->createWithContent('input.csv', "signal\n5\n");

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            app('auth')->forgetGuards();
            $response = $this->withToken($token)->post($url, [...$payload, 'file' => $csv()]);
            // Existing prediction success response is HTTP 201 Created (not 200).
            $response->assertCreated()->assertJsonPath('prediction_run.status', 'completed');
            $this->assertNotEmpty($response->json('results.predictions'));
        }
        $this->assertSame(10, PredictionRun::query()->count());

        app('auth')->forgetGuards();
        $this->withToken($token)->post($url, [...$payload, 'file' => $csv()])->assertStatus(429);
        $this->assertSame(10, PredictionRun::query()->count());
    }

    /** @return array{0: Organization, 1: MlJob, 2: string} */
    private function predictionFixture(string $slug): array
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        Storage::fake('local');
        config(['services.ml.token' => 'test-ml-token']);

        $owner = User::factory()->create();
        $organization = Organization::query()->create(['name' => $slug, 'slug' => $slug, 'status' => 'active', 'registration_policy' => 'open']);
        $organization->memberships()->create(['user_id' => $owner->id, 'role' => 'organization_owner', 'status' => 'active']);
        $project = $organization->projects()->create(['name' => 'Project', 'status' => 'draft']);
        $model = MlJob::query()->create([
            'organization_id' => $organization->id,
            'project_id' => $project->id,
            'job_type' => 'training',
            'status' => 'completed',
            'model_name' => 'model',
            'target_column' => 'target',
            'params' => ['algorithm' => 'regression'],
            'result' => [],
            'finished_at' => now(),
        ]);
        $model->update(['result' => [
            'status' => 'completed',
            'model_id' => $model->id,
            'artifact_path' => $model->id.'.joblib',
            'estimator' => 'linear_regression',
            'problem_type' => 'regression',
            'metrics' => [],
        ]]);

        // `model_id` in the ML response must match the requested model.
        Http::fake(['*/predict' => Http::response([
            'model_id' => $model->id,
            'row_count' => 1,
            'predictions' => [['row' => 1, 'prediction' => 12.5, 'probabilities' => null, 'original' => ['signal' => 5]]],
            'metadata' => [
                'feature_schema' => [['name' => 'signal', 'type' => 'number']],
                'supports_probabilities' => false,
                'ignored_columns' => [],
                'input_columns' => ['signal'],
            ],
        ])]);

        return [$organization, $model, $owner->createToken('t')->plainTextToken];
    }

    /** @return array{0: Organization, 1: Project, 2: string, 3: array<string, mixed>} */
    private function trainingFixture(string $slug): array
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        Storage::fake('local');
        Storage::disk('local')->put('datasets/train.csv', "signal,target\n1,0\n2,1\n3,0\n4,1\n5,0\n6,1\n");
        config(['services.ml.token' => 'test-ml-token']);
        Http::fake(['*/train' => Http::response([
            'status' => 'completed',
            'model_id' => 'model',
            'artifact_path' => 'model.joblib',
            'metrics' => [],
        ])]);

        $owner = User::factory()->create();
        $organization = Organization::query()->create(['name' => $slug, 'slug' => $slug, 'status' => 'active', 'registration_policy' => 'open']);
        $organization->memberships()->create(['user_id' => $owner->id, 'role' => 'organization_owner', 'status' => 'active']);
        $project = $organization->projects()->create(['name' => 'Project', 'status' => 'draft']);
        $dataset = $organization->datasets()->create([
            'project_id' => $project->id,
            'name' => 'train',
            'file_path' => 'datasets/train.csv',
            'status' => 'uploaded',
            'metadata' => ['columns' => ['signal', 'target']],
        ]);

        return [$organization, $project, $owner->createToken('t')->plainTextToken, [
            'dataset_id' => $dataset->id,
            'model_name' => 'model',
            'target_column' => 'target',
            'algorithm' => 'classification',
            'params' => ['estimator' => 'logistic_regression', 'features' => ['signal']],
        ]];
    }

    /** @param array<int, \Illuminate\Routing\Route> $routes */
    private function assertRouteMiddleware(array $routes, string $uri, string $method, string $middleware): void
    {
        foreach ($routes as $route) {
            if ($route->uri() === $uri && in_array($method, $route->methods(), true)) {
                $this->assertContains($middleware, $route->middleware());

                return;
            }
        }

        $this->fail("Route {$method} {$uri} was not found.");
    }
}
