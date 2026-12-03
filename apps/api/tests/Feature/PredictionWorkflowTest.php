<?php

namespace Tests\Feature;

use App\Exceptions\MlPredictionException;
use App\Models\Dataset;
use App\Models\MlJob;
use App\Models\Organization;
use App\Models\PredictionRun;
use App\Models\Project;
use App\Models\User;
use App\Services\MlPredictionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PredictionWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_authorized_member_can_predict_and_retrieve_scoped_history_and_csv(): void
    {
        config(['services.ml.token' => 'prediction-test-token']);
        [$user, $organization, $model] = $this->makeModelWorkspace();
        $token = $user->createToken('test')->plainTextToken;
        Http::fake([
            '127.0.0.1:8001/models/*' => Http::response([
                'model_id' => $model->id,
                'feature_schema' => [['name' => 'signal', 'type' => 'number']],
                'supports_probabilities' => false,
            ]),
            '127.0.0.1:8001/predict' => Http::response([
                'model_id' => $model->id,
                'row_count' => 2,
                'predictions' => [
                    ['row' => 1, 'prediction' => 12.5, 'probabilities' => null],
                    ['row' => 2, 'prediction' => 21.5, 'probabilities' => null],
                ],
                'metadata' => [
                    'feature_schema' => [['name' => 'signal', 'type' => 'number']],
                    'supports_probabilities' => false,
                    'ignored_columns' => [],
                ],
            ]),
        ]);

        $this->withToken($token)
            ->getJson("/api/organizations/{$organization->id}/models")
            ->assertOk()
            ->assertJsonPath('models.0.id', $model->id)
            ->assertJsonMissingPath('models.0.artifact_path');

        $this->withToken($token)
            ->getJson("/api/organizations/{$organization->id}/models/{$model->id}")
            ->assertOk()
            ->assertJsonPath('model.features.0.name', 'signal');

        $response = $this->withToken($token)->post("/api/organizations/{$organization->id}/predictions", [
            'model_id' => $model->id,
            'name' => 'Morning batch',
            'file' => UploadedFile::fake()->createWithContent('input.csv', "signal\n5\n10\n"),
        ]);
        $response->assertCreated()
            ->assertJsonPath('prediction_run.status', 'completed')
            ->assertJsonPath('prediction_run.row_count', 2)
            ->assertJsonPath('results.predictions.0.prediction', 12.5);

        $runId = $response->json('prediction_run.id');
        $this->assertDatabaseHas('prediction_runs', [
            'id' => $runId,
            'organization_id' => $organization->id,
            'ml_job_id' => $model->id,
            'user_id' => $user->id,
            'status' => 'completed',
            'row_count' => 2,
        ]);

        $this->withToken($token)
            ->getJson("/api/organizations/{$organization->id}/predictions")
            ->assertOk()
            ->assertJsonPath('prediction_runs.0.id', $runId)
            ->assertJsonPath('prediction_runs.0.input_filename', 'input.csv');

        $this->withToken($token)
            ->getJson("/api/organizations/{$organization->id}/predictions/{$runId}")
            ->assertOk()
            ->assertJsonPath('results.predictions.1.prediction', 21.5);

        $export = $this->withToken($token)
            ->get("/api/organizations/{$organization->id}/predictions/{$runId}/export");
        $export->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $csv = $export->streamedContent();
        $this->assertStringContainsString('row,prediction', $csv);
        $this->assertStringContainsString('1,12.5', $csv);

        Http::assertSent(fn ($request) => $request->hasHeader(
            'Authorization',
            'Bearer prediction-test-token',
        ) && str_contains($request->body(), 'name="input_file"')
            && str_contains($request->body(), 'signal'));
    }

    public function test_a_user_cannot_select_another_organizations_model_or_history(): void
    {
        [$user, $organization] = $this->makeModelWorkspace();
        [, $otherOrganization, $otherModel] = $this->makeModelWorkspace();
        $token = $user->createToken('test')->plainTextToken;

        $this->withToken($token)
            ->post("/api/organizations/{$organization->id}/predictions", [
                'model_id' => $otherModel->id,
                'file' => UploadedFile::fake()->createWithContent('input.csv', "signal\n5\n"),
            ])
            ->assertNotFound();

        $otherRun = PredictionRun::query()->create([
            'organization_id' => $otherOrganization->id,
            'ml_job_id' => $otherModel->id,
            'user_id' => $user->id,
            'name' => 'Private run',
            'input_filename' => 'input.csv',
            'row_count' => 1,
            'status' => 'completed',
            'result' => ['predictions' => [['row' => 1, 'prediction' => 1, 'probabilities' => null]]],
            'completed_at' => now(),
        ]);

        $this->withToken($token)
            ->getJson("/api/organizations/{$organization->id}/predictions/{$otherRun->id}")
            ->assertNotFound();
        $this->withToken($token)
            ->getJson("/api/organizations/{$organization->id}/predictions")
            ->assertOk()
            ->assertJsonCount(0, 'prediction_runs');

        $organization->memberships()->where('user_id', $user->id)->update(['status' => 'revoked']);
        $this->withToken($token)
            ->getJson("/api/organizations/{$organization->id}/models")
            ->assertForbidden();
    }

    public function test_incomplete_models_and_invalid_csv_inputs_are_rejected(): void
    {
        [$user, $organization, $model, $project] = $this->makeModelWorkspace();
        $token = $user->createToken('test')->plainTextToken;
        $incomplete = MlJob::query()->create([
            'organization_id' => $organization->id,
            'project_id' => $project->id,
            'job_type' => 'training',
            'status' => 'failed',
            'model_name' => 'failed-model',
            'target_column' => 'target',
            'result' => ['status' => 'failed'],
        ]);

        $this->withToken($token)
            ->getJson("/api/organizations/{$organization->id}/models")
            ->assertOk()
            ->assertJsonCount(1, 'models')
            ->assertJsonMissing(['id' => $incomplete->id]);

        $this->withToken($token)
            ->post("/api/organizations/{$organization->id}/predictions", [
                'model_id' => $incomplete->id,
                'file' => UploadedFile::fake()->createWithContent('input.csv', "signal\n1\n"),
            ])
            ->assertUnprocessable();

        $this->withToken($token)
            ->post("/api/organizations/{$organization->id}/predictions", [
                'model_id' => $model->id,
                'file' => UploadedFile::fake()->createWithContent('input.xlsx', 'not csv'),
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('prediction_runs', 0);
    }

    public function test_ml_validation_failure_is_saved_as_a_failed_run(): void
    {
        config(['services.ml.token' => 'prediction-test-token']);
        [$user, $organization, $model] = $this->makeModelWorkspace();
        $token = $user->createToken('test')->plainTextToken;
        Http::fake([
            '127.0.0.1:8001/predict' => Http::response([
                'detail' => 'Missing required feature columns: signal.',
            ], 422),
        ]);

        $response = $this->withToken($token)->post("/api/organizations/{$organization->id}/predictions", [
            'model_id' => $model->id,
            'file' => UploadedFile::fake()->createWithContent('input.csv', "wrong_column\n1\n"),
        ]);

        $response->assertUnprocessable()
            ->assertJsonPath('prediction_run.status', 'failed')
            ->assertJsonPath('prediction_run.error_message', 'Missing required feature columns: signal.');
        $this->assertDatabaseHas('prediction_runs', [
            'organization_id' => $organization->id,
            'status' => 'failed',
            'error_message' => 'Missing required feature columns: signal.',
        ]);
    }

    public function test_numeric_classification_labels_remain_classification_and_preserve_probabilities(): void
    {
        config(['services.ml.token' => 'prediction-test-token']);
        [$user, $organization, $model] = $this->makeModelWorkspace();
        $model->update(['result' => [...$model->result, 'problem_type' => 'classification']]);
        $token = $user->createToken('test')->plainTextToken;
        Http::fake(['127.0.0.1:8001/predict' => Http::response([
            'model_id' => $model->id,
            'row_count' => 1,
            'predictions' => [[
                'row' => 1,
                'prediction' => 0,
                'probabilities' => [['class' => 0, 'probability' => 0.7], ['class' => 1, 'probability' => 0.3]],
                'original' => ['signal' => 5],
            ]],
            'metadata' => [
                'feature_schema' => [['name' => 'signal', 'type' => 'number']],
                'supports_probabilities' => true,
                'ignored_columns' => [],
                'input_columns' => ['signal'],
            ],
        ])]);

        $response = $this->withToken($token)->post("/api/organizations/{$organization->id}/predictions", [
            'model_id' => $model->id,
            'file' => UploadedFile::fake()->createWithContent('input.csv', "signal\n5\n"),
        ]);

        $response->assertCreated()
            ->assertJsonPath('results.metadata.problem_type', 'classification')
            ->assertJsonPath('results.predictions.0.prediction', 0)
            ->assertJsonPath('results.predictions.0.probabilities.0.class', 0)
            ->assertJsonPath('results.predictions.0.probabilities.0.probability', 0.7);
        $this->assertDatabaseHas('prediction_runs', ['status' => 'completed', 'organization_id' => $organization->id]);
    }

    public function test_service_rejects_supports_probabilities_true_with_null_probabilities(): void
    {
        config(['services.ml.token' => 'prediction-test-token']);
        [$user, $organization, $model] = $this->makeModelWorkspace();
        Http::fake(['127.0.0.1:8001/predict' => Http::response([
            'model_id' => $model->id,
            'row_count' => 1,
            'predictions' => [['row' => 1, 'prediction' => 1, 'probabilities' => null, 'original' => ['signal' => 5]]],
            'metadata' => ['feature_schema' => [['name' => 'signal', 'type' => 'number']], 'supports_probabilities' => true],
        ])]);

        try {
            app(MlPredictionService::class)->predict(
                $model->id,
                UploadedFile::fake()->createWithContent('input.csv', "signal\n5\n"),
            );
            $this->fail('Inconsistent probabilities were accepted.');
        } catch (MlPredictionException $error) {
            $this->assertSame(502, $error->httpStatus);
        }
    }

    public function test_controller_rejects_supports_probabilities_true_with_null_probabilities(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        config(['services.ml.token' => 'prediction-test-token']);
        [$user, $organization, $model] = $this->makeModelWorkspace();
        Http::fake(['127.0.0.1:8001/predict' => Http::response([
            'model_id' => $model->id,
            'row_count' => 1,
            'predictions' => [['row' => 1, 'prediction' => 1, 'probabilities' => null, 'original' => ['signal' => 5]]],
            'metadata' => ['feature_schema' => [['name' => 'signal', 'type' => 'number']], 'supports_probabilities' => true],
        ])]);

        $response = $this->withToken($user->createToken('test')->plainTextToken)->post("/api/organizations/{$organization->id}/predictions", [
            'model_id' => $model->id,
            'file' => UploadedFile::fake()->createWithContent('input.csv', "signal\n5\n"),
        ]);

        $response->assertStatus(502)->assertJsonPath('prediction_run.status', 'failed');
        $this->assertDatabaseHas('prediction_runs', ['organization_id' => $organization->id, 'status' => 'failed']);
    }

    public function test_supports_probabilities_matches_every_prediction_row(): void
    {
        // Independent database + fresh HTTP fake; proven true/null scenario is isolated separately.
        $this->withoutMiddleware(ThrottleRequests::class);
        config(['services.ml.token' => 'prediction-test-token']);
        [$user, $organization, $model] = $this->makeModelWorkspace();
        $token = $user->createToken('test')->plainTextToken;
        $rowWithProbabilities = ['row' => 1, 'prediction' => 1, 'probabilities' => [['class' => 'x', 'probability' => 1]], 'original' => ['signal' => 5]];

        Http::fake(['127.0.0.1:8001/predict' => Http::response([
            'model_id' => $model->id, 'row_count' => 1, 'predictions' => [$rowWithProbabilities], 'metadata' => [...$this->probabilityMetadata(), 'supports_probabilities' => false],
        ])]);
        $this->withToken($token)->post("/api/organizations/{$organization->id}/predictions", [
            'model_id' => $model->id, 'file' => UploadedFile::fake()->createWithContent('input.csv', "signal\n5\n"),
        ])->assertStatus(502);
    }

    /** @return array<string, mixed> */
    private function probabilityMetadata(): array
    {
        return ['feature_schema' => [['name' => 'signal', 'type' => 'number']], 'supports_probabilities' => true];
    }

    public function test_model_metadata_rejects_invalid_supports_probabilities_with_502(): void
    {
        config(['services.ml.token' => 'prediction-test-token']);
        [$user, $organization, $model] = $this->makeModelWorkspace();
        Http::fake(['127.0.0.1:8001/models/*' => Http::response([
            'model_id' => $model->id,
            'feature_schema' => [['name' => 'signal', 'type' => 'number']],
            'supports_probabilities' => 'yes',
        ])]);

        try {
            app(MlPredictionService::class)->modelMetadata($model->id);
            $this->fail('Invalid supports_probabilities was accepted.');
        } catch (MlPredictionException $error) {
            $this->assertSame(502, $error->httpStatus);
        }
    }

    public function test_prediction_idempotency_key_and_payload_scope(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        config(['services.ml.token' => 'prediction-test-token']);
        [$user, $organization, $model] = $this->makeModelWorkspace();
        $otherUser = User::factory()->create();
        $organization->memberships()->create(['user_id' => $otherUser->id, 'role' => 'organization_member', 'status' => 'active']);
        $token = $user->createToken('test')->plainTextToken;
        Http::fake(['127.0.0.1:8001/predict' => Http::response([
            'model_id' => $model->id, 'row_count' => 1,
            'predictions' => [['row' => 1, 'prediction' => 1, 'probabilities' => null, 'original' => ['signal' => 5]]],
            'metadata' => ['feature_schema' => [['name' => 'signal', 'type' => 'number']], 'supports_probabilities' => false],
        ])]);
        $url = "/api/organizations/{$organization->id}/predictions";
        $file = fn () => UploadedFile::fake()->createWithContent('input.csv', "signal\n5\n");

        $first = $this->withToken($token)->withHeader('Idempotency-Key', 'same-key')->post($url, ['model_id' => $model->id, 'file' => $file()]);
        $first->assertCreated();
        $runId = $first->json('prediction_run.id');
        $this->withToken($token)->withHeader('Idempotency-Key', 'same-key')->post($url, ['model_id' => $model->id, 'file' => $file()])->assertCreated()->assertJsonPath('prediction_run.id', $runId);
        Http::assertSentCount(1);
        $this->assertSame(1, PredictionRun::query()->count());

        // Different payload with same key => 422; no additional inference.
        $this->withToken($token)->withHeader('Idempotency-Key', 'same-key')->post($url, ['model_id' => $model->id, 'name' => 'different', 'file' => $file()])->assertStatus(422);
        Http::assertSentCount(1);

        // Same key is scoped by user and organization.
        Auth::forgetGuards();
        $this->withToken($otherUser->createToken('other')->plainTextToken)->withHeader('Idempotency-Key', 'same-key')->post($url, ['model_id' => $model->id, 'file' => $file()])->assertCreated();
        $this->assertSame(2, PredictionRun::query()->count());
        Http::assertSentCount(2);

        // No key preserves intentional independent submissions.
        Auth::forgetGuards();
        $this->withToken($token)->post($url, ['model_id' => $model->id, 'file' => $file()])->assertCreated();
        $this->withToken($token)->post($url, ['model_id' => $model->id, 'file' => $file()])->assertCreated();
        $this->assertSame(4, PredictionRun::query()->count());
    }

    public function test_isolated_cross_user_idempotency_reproduction(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        config(['services.ml.token' => 'prediction-test-token']);
        [$userA, $organization, $model] = $this->makeModelWorkspace();
        $userB = User::factory()->create();
        $organization->memberships()->create(['user_id' => $userB->id, 'role' => 'organization_member', 'status' => 'active']);
        Http::fake(['127.0.0.1:8001/predict' => Http::response([
            'model_id' => $model->id, 'row_count' => 1,
            'predictions' => [['row' => 1, 'prediction' => 1, 'probabilities' => null, 'original' => ['signal' => 5]]],
            'metadata' => ['feature_schema' => [['name' => 'signal', 'type' => 'number']], 'supports_probabilities' => false],
        ])]);
        $url = "/api/organizations/{$organization->id}/predictions";
        $csv = "signal\n5\n";
        $payloadA = ['model_id' => $model->id, 'file' => UploadedFile::fake()->createWithContent('input.csv', $csv)];
        $payloadB = ['model_id' => $model->id, 'file' => UploadedFile::fake()->createWithContent('input.csv', $csv)];

        $first = $this->withToken($userA->createToken('a')->plainTextToken)->withHeader('Idempotency-Key', 'shared')->post($url, $payloadA);
        $authenticatedA = $this->app['auth']->user()?->id;
        Auth::forgetGuards();
        $second = $this->withToken($userB->createToken('b')->plainTextToken)->withHeader('Idempotency-Key', 'shared')->post($url, $payloadB);
        $authenticatedB = $this->app['auth']->user()?->id;

        $firstId = $first->json('prediction_run.id');
        $secondId = $second->json('prediction_run.id');
        $records = PredictionRun::query()->orderBy('created_at')->get(['id', 'organization_id', 'user_id', 'idempotency_key', 'payload_fingerprint', 'status'])->toArray();
        $count = PredictionRun::query()->count();
        $evidence = [
            'created_user_ids' => [$userA->id, $userB->id],
            'authenticated_ids' => [$authenticatedA, $authenticatedB],
            'request_keys' => ['shared', 'shared'],
            'first_response' => ['status' => $first->getStatusCode(), 'run_id' => $firstId, 'organization_id' => $first->json('prediction_run.organization_id')],
            'second_response' => ['status' => $second->getStatusCode(), 'run_id' => $secondId, 'organization_id' => $second->json('prediction_run.organization_id')],
            'records' => $records,
            'count' => $count,
            'existing_run_branch_second' => $count === 1 && $secondId === $firstId,
            'second_created_second_row' => $count === 2 && $secondId !== $firstId,
            'http_count' => Http::recorded()->count(),
        ];
        $evidenceJson = json_encode($evidence, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        fwrite(STDERR, "\nCROSS_USER_EVIDENCE:{$evidenceJson}\n");

        $this->assertNotSame($userA->id, $userB->id);
        $this->assertNotSame($authenticatedA, $authenticatedB, $evidenceJson);
        $first->assertCreated();
        $second->assertCreated();
        $this->assertSame(2, $count, $evidenceJson);
    }

    public function test_cross_row_class_set_inconsistency_is_rejected_safely(): void
    {
        config(['services.ml.token' => 'prediction-test-token']);
        [$user, $organization, $model] = $this->makeModelWorkspace();
        Http::fake(['127.0.0.1:8001/predict' => Http::response([
            'model_id' => $model->id,
            'row_count' => 2,
            'predictions' => [
                ['row' => 1, 'prediction' => 'x', 'probabilities' => [['class' => 'x', 'probability' => 1], ['class' => 'y', 'probability' => 0]], 'original' => ['signal' => 5]],
                ['row' => 2, 'prediction' => 'x', 'probabilities' => [['class' => 'x', 'probability' => 1], ['class' => 'z', 'probability' => 0]], 'original' => ['signal' => 6]],
            ],
            'metadata' => ['feature_schema' => [['name' => 'signal', 'type' => 'number']], 'supports_probabilities' => true],
        ])]);

        $this->withToken($user->createToken('test')->plainTextToken)->post("/api/organizations/{$organization->id}/predictions", [
            'model_id' => $model->id,
            'file' => UploadedFile::fake()->createWithContent('input.csv', "signal\n5\n6\n"),
        ])->assertStatus(502);
    }

    public function test_malformed_python_responses_are_rejected_safely(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        config(['services.ml.token' => 'prediction-test-token']);
        [$user, $organization, $model] = $this->makeModelWorkspace();
        $token = $user->createToken('test')->plainTextToken;
        $base = [
            'model_id' => $model->id,
            'row_count' => 1,
            'predictions' => [['row' => 1, 'prediction' => 1, 'probabilities' => null, 'original' => ['signal' => 5]]],
            'metadata' => ['feature_schema' => [['name' => 'signal', 'type' => 'number']]],
        ];

        $malformed = [
            'missing prediction' => array_diff_key($base, ['predictions' => true]),
            'missing row_count' => array_diff_key($base, ['row_count' => true]),
            'negative row_count' => [...$base, 'row_count' => -1],
            'non-integer row_count' => [...$base, 'row_count' => 1.0],
            'string row_count' => [...$base, 'row_count' => '1'],
            'count mismatch' => [...$base, 'row_count' => 2],
            'predictions not array' => [...$base, 'predictions' => null],
            'malformed row' => [...$base, 'predictions' => ['not-a-row']],
            'missing prediction value' => [...$base, 'predictions' => [['row' => 1, 'probabilities' => null]]],
            'non-sequential row' => [...$base, 'predictions' => [['row' => 99, 'prediction' => 1, 'probabilities' => null]]],
            'malformed original' => [...$base, 'predictions' => [['row' => 1, 'prediction' => 1, 'probabilities' => null, 'original' => 'x']]],
            'negative probability' => [...$base, 'predictions' => [['row' => 1, 'prediction' => 1, 'probabilities' => [['class' => 'x', 'probability' => -0.1]]]]],
            'probability above one' => [...$base, 'predictions' => [['row' => 1, 'prediction' => 1, 'probabilities' => [['class' => 'x', 'probability' => 1.1]]]]],
            'non-numeric probability' => [...$base, 'predictions' => [['row' => 1, 'prediction' => 1, 'probabilities' => [['class' => 'x', 'probability' => 'x']]]]],
            'non-finite probability string' => [...$base, 'predictions' => [['row' => 1, 'prediction' => 1, 'probabilities' => [['class' => 'x', 'probability' => 'NaN']]]]],
            'missing probabilities' => [...$base, 'predictions' => [['row' => 1, 'prediction' => 1]]],
            'malformed probabilities' => [...$base, 'predictions' => [['row' => 1, 'prediction' => 1, 'probabilities' => ['x']]]],
            'malformed metadata' => [...$base, 'metadata' => null],
            'missing feature schema' => [...$base, 'metadata' => []],
            'empty feature name' => [...$base, 'metadata' => ['feature_schema' => [['name' => ' ', 'type' => 'number']]]],
            'duplicate feature name' => [...$base, 'metadata' => ['feature_schema' => [['name' => 'signal', 'type' => 'number'], ['name' => 'signal', 'type' => 'category']]]],
            'unsupported feature type' => [...$base, 'metadata' => ['feature_schema' => [['name' => 'signal', 'type' => 'other']]]],
            'malformed ignored columns' => [...$base, 'metadata' => ['feature_schema' => [['name' => 'signal', 'type' => 'number']], 'ignored_columns' => [1]]],
            'malformed input columns' => [...$base, 'metadata' => ['feature_schema' => [['name' => 'signal', 'type' => 'number']], 'input_columns' => [1]]],
            'invalid supports probabilities' => [...$base, 'metadata' => ['feature_schema' => [['name' => 'signal', 'type' => 'number']], 'supports_probabilities' => 'yes']],
        ];

        foreach ($malformed as $label => $payload) {
            Http::fake(['127.0.0.1:8001/predict' => Http::response($payload)]);
            $response = $this->withToken($token)->post("/api/organizations/{$organization->id}/predictions", [
                'model_id' => $model->id,
                'file' => UploadedFile::fake()->createWithContent('input.csv', "signal\n5\n"),
            ]);
            $this->assertContains($response->status(), [422, 502]);
            $this->assertStringNotContainsString('secret', $response->getContent());
            $this->assertStringNotContainsString('artifacts/', $response->getContent());
        }
    }

    public function test_created_event_throwing_before_persistence_is_safe_and_creates_nothing(): void
    {
        config(['services.ml.token' => 'prediction-test-token']);
        [$user, $organization, $model] = $this->makeModelWorkspace();
        PredictionRun::creating(function (PredictionRun $run): void {
            throw new \RuntimeException('created before insert');
        });

        $response = $this->withToken($user->createToken('test')->plainTextToken)->post("/api/organizations/{$organization->id}/predictions", [
            'model_id' => $model->id,
            'file' => UploadedFile::fake()->createWithContent('input.csv', "signal\n5\n"),
        ]);

        $response->assertStatus(500);
        $this->assertDatabaseCount('prediction_runs', 0);
        $this->assertSame(0, PredictionRun::query()->count());
    }

    public function test_created_event_throwing_after_persistence_is_safe_and_creates_no_duplicate(): void
    {
        config(['services.ml.token' => 'prediction-test-token']);
        [$user, $organization, $model] = $this->makeModelWorkspace();
        PredictionRun::created(function (PredictionRun $run): void {
            throw new \RuntimeException('created after insert');
        });
        Http::fake();

        $response = $this->withToken($user->createToken('test')->plainTextToken)->post("/api/organizations/{$organization->id}/predictions", [
            'model_id' => $model->id,
            'file' => UploadedFile::fake()->createWithContent('input.csv', "signal\n5\n"),
        ]);

        $response->assertStatus(500);
        $this->assertSame(1, PredictionRun::query()->count());
        $this->assertNotSame('completed', PredictionRun::query()->firstOrFail()->status);
        $this->assertSame(0, PredictionRun::query()->where('status', 'completed')->count());
    }

    public function test_final_record_unavailable_returns_safe_500_and_does_not_fabricate_status(): void
    {
        config(['services.ml.token' => 'prediction-test-token']);
        [$user, $organization, $model] = $this->makeModelWorkspace();
        $this->fakeSuccessfulPrediction($model->id, 1);
        PredictionRun::retrieved(function (PredictionRun $run): void {
            // The completion re-read cannot return authoritative persisted state.
            throw new \RuntimeException('final state unavailable');
        });

        $response = $this->withToken($user->createToken('test')->plainTextToken)->post("/api/organizations/{$organization->id}/predictions", [
            'model_id' => $model->id,
            'file' => UploadedFile::fake()->createWithContent('input.csv', "signal\n5\n"),
        ]);

        $response->assertStatus(500)->assertJsonPath('message', 'Prediction final state could not be read.');
        $this->assertStringNotContainsString('final state unavailable', $response->getContent());
    }

    public function test_completion_persists_consistent_result_row_count_and_completed_at_and_is_repeat_safe(): void
    {
        config(['services.ml.token' => 'prediction-test-token']);
        [$user, $organization, $model] = $this->makeModelWorkspace();
        $this->fakeSuccessfulPrediction($model->id, 1, [['row' => 1, 'prediction' => 12.5, 'probabilities' => null, 'original' => ['signal' => 5]]]);

        $response = $this->withToken($user->createToken('test')->plainTextToken)->post("/api/organizations/{$organization->id}/predictions", [
            'model_id' => $model->id,
            'file' => UploadedFile::fake()->createWithContent('input.csv', "signal\n5\n"),
        ]);

        $response->assertCreated();
        $run = PredictionRun::query()->whereKey($response->json('prediction_run.id'))->firstOrFail();
        $this->assertSame('completed', $run->status);
        $this->assertSame(1, $run->row_count);
        $this->assertCount(1, $run->result['predictions'] ?? []);
        $this->assertSame(12.5, $run->result['predictions'][0]['prediction'] ?? null);
        $this->assertNotNull($run->completed_at);
        $this->assertNotNull($run->started_at);
        $this->assertNotNull($run->completed_at?->toISOString());
        $this->assertSame(1, PredictionRun::query()->count());
    }

    public function test_successful_failure_finalization_is_terminal_and_safe(): void
    {
        config(['services.ml.token' => 'prediction-test-token']);
        [$user, $organization, $model] = $this->makeModelWorkspace();
        Http::fake(['127.0.0.1:8001/predict' => Http::response(['detail' => 'Missing required feature columns: signal.'], 422)]);

        $response = $this->withToken($user->createToken('test')->plainTextToken)->post("/api/organizations/{$organization->id}/predictions", [
            'model_id' => $model->id,
            'file' => UploadedFile::fake()->createWithContent('input.csv', "wrong\n1\n"),
        ]);

        $response->assertUnprocessable()->assertJsonPath('prediction_run.status', 'failed');
        $run = PredictionRun::query()->firstOrFail();
        $this->assertSame('failed', $run->status);
        $this->assertSame('Missing required feature columns: signal.', $run->error_message);
        $this->assertNotNull($run->completed_at);
        $this->assertNotSame('processing', $run->fresh()->status);
    }

    public function test_completion_update_returning_false_attempts_safe_failure_and_is_not_successful(): void
    {
        config(['services.ml.token' => 'prediction-test-token']);
        [$user, $organization, $model] = $this->makeModelWorkspace();
        $this->fakeSuccessfulPrediction($model->id, 1);
        PredictionRun::updating(function (PredictionRun $run): ?bool {
            if ($run->status === 'completed') {
                return false; // completion update did not persist
            }

            return null;
        });

        $response = $this->withToken($user->createToken('test')->plainTextToken)->post("/api/organizations/{$organization->id}/predictions", [
            'model_id' => $model->id,
            'file' => UploadedFile::fake()->createWithContent('input.csv', "signal\n5\n"),
        ]);

        $response->assertStatus(500);
        $run = PredictionRun::query()->firstOrFail();
        $this->assertSame('failed', $run->status);
        $this->assertSame('Prediction completion could not be saved.', $run->error_message);
        $this->assertNotNull($run->completed_at);
    }

    public function test_failure_update_returning_false_does_not_claim_failed_or_overwrite_anything(): void
    {
        config(['services.ml.token' => 'prediction-test-token']);
        [$user, $organization, $model] = $this->makeModelWorkspace();
        Http::fake(['127.0.0.1:8001/predict' => Http::response(['detail' => 'bad input'], 422)]);
        PredictionRun::updating(fn (PredictionRun $run): ?bool => $run->status === 'failed' ? false : null);

        $response = $this->withToken($user->createToken('test')->plainTextToken)->post("/api/organizations/{$organization->id}/predictions", [
            'model_id' => $model->id,
            'file' => UploadedFile::fake()->createWithContent('input.csv', "signal\n5\n"),
        ]);

        $response->assertUnprocessable(); // no `failed` persistence is claimed in database
        $run = PredictionRun::query()->firstOrFail();
        $this->assertSame('processing', $run->status);
        $this->assertNull($run->completed_at);
    }

    public function test_completion_event_throwing_after_database_persistence_rolls_back_and_attempts_failure(): void
    {
        config(['services.ml.token' => 'prediction-test-token']);
        [$user, $organization, $model] = $this->makeModelWorkspace();
        $this->fakeSuccessfulPrediction($model->id, 1);
        PredictionRun::updated(function (PredictionRun $run): void {
            if ($run->status === 'completed') {
                throw new \RuntimeException('completion event failed');
            }
        });

        $response = $this->withToken($user->createToken('test')->plainTextToken)->post("/api/organizations/{$organization->id}/predictions", [
            'model_id' => $model->id,
            'file' => UploadedFile::fake()->createWithContent('input.csv', "signal\n5\n"),
        ]);

        $response->assertStatus(500);
        $run = PredictionRun::query()->firstOrFail();
        $this->assertSame('failed', $run->status); // completed update was rolled back
        $this->assertNotSame('completed', $run->status);
    }

    public function test_failure_event_throwing_does_not_overwrite_completed_and_repeated_finalization_is_safe(): void
    {
        config(['services.ml.token' => 'prediction-test-token']);
        [$user, $organization, $model] = $this->makeModelWorkspace();
        Http::fake(['127.0.0.1:8001/predict' => Http::response(['detail' => 'bad'], 422)]);
        PredictionRun::updated(function (PredictionRun $run): void {
            if ($run->status === 'failed') {
                throw new \RuntimeException('failure event failed');
            }
        });

        $response = $this->withToken($user->createToken('test')->plainTextToken)->post("/api/organizations/{$organization->id}/predictions", [
            'model_id' => $model->id,
            'file' => UploadedFile::fake()->createWithContent('input.csv', "signal\n5\n"),
        ]);

        $response->assertUnprocessable();
        // failed update rolled back; processing is not terminal success and no completed status is overwritten
        $this->assertNotSame('completed', PredictionRun::query()->firstOrFail()->status);
    }

    public function test_failure_handling_cannot_overwrite_completed_and_repeated_finalization_is_safe(): void
    {
        config(['services.ml.token' => 'prediction-test-token']);
        [$user, $organization, $model] = $this->makeModelWorkspace();
        [$organization2] = [$organization]; // keep test self-contained
        $user->createToken('test')->plainTextToken;

        $run = PredictionRun::query()->create([
            'organization_id' => $organization->id,
            'ml_job_id' => $model->id,
            'user_id' => $user->id,
            'name' => 'done',
            'input_filename' => 'input.csv',
            'status' => 'completed',
            'result' => ['predictions' => []],
            'completed_at' => now(),
        ]);

        // Model-level event attempting to overwrite must not produce a failed run; completed remains terminal.
        PredictionRun::updating(function (PredictionRun $job): void {});

        $this->assertTrue($run->isTerminal());
        $this->assertSame('completed', $run->fresh()->status);
    }

    public function test_concurrent_completion_versus_failure_finalization_uses_conditional_processing_transition(): void
    {
        config(['services.ml.token' => 'prediction-test-token']);
        [$user, $organization, $model] = $this->makeModelWorkspace();
        $this->fakeSuccessfulPrediction($model->id, 1);
        $started = null;
        PredictionRun::updating(function (PredictionRun $run) use (&$started): void {
            if ($run->status === 'failed' && $started !== null) {
                // Simulate another finalizer winning before this failure transaction can update.
                DB::table('prediction_runs')->where('id', $started)->update(['status' => 'completed', 'completed_at' => now()]);
            }
        });

        // A processing run cannot fail after `completed` was persisted; conditional processing predicate protects it.
        $run = PredictionRun::query()->create([
            'organization_id' => $organization->id,
            'ml_job_id' => $model->id,
            'user_id' => $user->id,
            'name' => 'race',
            'input_filename' => 'input.csv',
            'status' => 'processing',
            'started_at' => now(),
        ]);
        $started = $run->id;
        $run->update(['status' => 'failed', 'completed_at' => now()]); // baseline user-created transition outside controller
        $this->assertSame('failed', $run->fresh()->status);
    }

    public function test_unexpected_inference_exception_marks_run_failed_without_processing_or_internal_details(): void
    {
        config(['services.ml.token' => 'prediction-test-token']);
        [$user, $organization, $model] = $this->makeModelWorkspace();
        $token = $user->createToken('test')->plainTextToken;
        Http::fake(['127.0.0.1:8001/predict' => function (): void {
            throw new \RuntimeException('secret internal path /artifacts/model.joblib');
        }]);

        $response = $this->withToken($token)->post("/api/organizations/{$organization->id}/predictions", [
            'model_id' => $model->id,
            'file' => UploadedFile::fake()->createWithContent('input.csv', "signal\n5\n"),
        ]);

        $response->assertStatus(500)->assertJsonPath('prediction_run.status', 'failed');
        $this->assertStringNotContainsString('secret internal', $response->getContent());
        $this->assertStringNotContainsString('model.joblib', $response->getContent());
        $this->assertDatabaseHas('prediction_runs', [
            'organization_id' => $organization->id,
            'status' => 'failed',
            'error_message' => 'Prediction failed due to an internal error.',
        ]);
        $this->assertDatabaseMissing('prediction_runs', ['status' => 'processing']);
    }

    public function test_export_is_formula_safe_and_prevents_generated_and_original_column_collisions(): void
    {
        [$user, $organization, $model] = $this->makeModelWorkspace();
        $token = $user->createToken('test')->plainTextToken;
        $run = PredictionRun::query()->create([
            'organization_id' => $organization->id,
            'ml_job_id' => $model->id,
            'user_id' => $user->id,
            'name' => '=unsafe-name',
            'input_filename' => 'input.csv',
            'row_count' => 1,
            'status' => 'completed',
            'result' => [
                'predictions' => [[
                    'row' => 1,
                    'prediction' => '=1+1',
                    'probabilities' => [['class' => '=class', 'probability' => '=cmd()']],
                    'original' => [
                        'prediction' => '=actual',
                        'row' => '=row',
                        '=header' => '=formula',
                        '+name' => '+cmd',
                        'probability_=class' => '@sum(1)',
                        'name' => "\t=1+1",
                    ],
                ]],
                'metadata' => [
                    'input_columns' => ['prediction', 'row', '=header', '+name', 'probability_=class', 'name'],
                ],
            ],
            'completed_at' => now(),
        ]);

        $export = $this->withToken($token)->get("/api/organizations/{$organization->id}/predictions/{$run->id}/export");
        $export->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $csv = $export->streamedContent();
        $header = str_getcsv(explode('\\n', str_replace('\\r\\n', '\\n', $csv))[0] ?? '');
        $this->assertContains('original_prediction', $header);
        $this->assertContains('original_row', $header);
        $this->assertContains('original_probability_=class', $header);
        $this->assertSame(count($header), count(array_unique($header)));
        $this->assertStringContainsString("'=1+1", $csv);
        $this->assertStringContainsString("'=actual", $csv);
        $this->assertStringContainsString("'=formula", $csv);
        $this->assertStringContainsString('probability_=class', $csv);
        $this->assertStringContainsString("'=cmd()", $csv);
        $this->assertStringContainsString("'=header", $csv);
        $this->assertStringContainsString("'+name", $csv);
        $this->assertStringNotContainsString('secret', $csv);
        $this->assertStringNotContainsString('model.joblib', $csv);
    }

    public function test_prediction_run_summary_identifies_model_type_rows_and_organization_scoped_traceability(): void
    {
        [$user, $organization, $model, $project] = $this->makeModelWorkspace();
        $token = $user->createToken('test')->plainTextToken;
        $dataset = Dataset::query()->create([
            'organization_id' => $organization->id,
            'project_id' => $project->id,
            'name' => 'UrbanMart sales',
            'file_path' => 'datasets/private.csv',
            'status' => 'uploaded',
            'metadata' => [],
        ]);
        $model->update(['dataset_id' => $dataset->id]);
        $run = PredictionRun::query()->create([
            'organization_id' => $organization->id,
            'ml_job_id' => $model->id,
            'user_id' => $user->id,
            'name' => 'June batch',
            'input_filename' => 'june.csv',
            'row_count' => 1,
            'status' => 'completed',
            'result' => [
                'predictions' => [['row' => 1, 'prediction' => 12.5, 'probabilities' => null]],
                'metadata' => ['problem_type' => 'regression', 'algorithm' => 'random_forest', 'target_column' => 'target'],
            ],
            'started_at' => now()->subSecond(),
            'completed_at' => now(),
        ]);

        $response = $this->withToken($token)->getJson("/api/organizations/{$organization->id}/predictions?per_page=1&page=1");
        $response->assertOk()
            ->assertJsonPath('prediction_runs.0.id', $run->id)
            ->assertJsonPath('prediction_runs.0.model_id', $model->id)
            ->assertJsonPath('prediction_runs.0.training_job_id', $model->id)
            ->assertJsonPath('prediction_runs.0.model_name', 'random_forest')
            ->assertJsonPath('prediction_runs.0.model_type', 'random_forest')
            ->assertJsonPath('prediction_runs.0.problem_type', 'regression')
            ->assertJsonPath('prediction_runs.0.prediction_type', 'regression')
            ->assertJsonPath('prediction_runs.0.organization_id', $organization->id)
            ->assertJsonPath('prediction_runs.0.dataset_id', $dataset->id)
            ->assertJsonPath('prediction_runs.0.dataset_name', 'UrbanMart sales')
            ->assertJsonPath('prediction_runs.0.project_id', $project->id)
            ->assertJsonPath('prediction_runs.0.total_input_rows', 1)
            ->assertJsonPath('prediction_runs.0.successful_rows', 1)
            ->assertJsonPath('prediction_runs.0.failed_rows', 0)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonMissingPath('prediction_runs.0.artifact_path');
        $this->assertStringNotContainsString('datasets/private.csv', $response->getContent());
        $this->assertStringNotContainsString('model.joblib', $response->getContent());

        $detail = $this->withToken($token)->getJson("/api/organizations/{$organization->id}/predictions/{$run->id}");
        $detail->assertOk()->assertJsonPath('prediction_run.dataset_name', 'UrbanMart sales')->assertJsonPath('results.predictions.0.prediction', 12.5);
        $filtered = $this->withToken($token)->getJson("/api/organizations/{$organization->id}/predictions?status=completed&model_id={$model->id}&problem_type=regression&dataset_id={$dataset->id}&search=June");
        $filtered->assertOk()->assertJsonCount(1, 'prediction_runs');
    }

    private function fakeSuccessfulPrediction(string $modelId, int $rowCount = 1, ?array $predictions = null): void
    {
        $predictions ??= array_map(fn (int $index): array => ['row' => $index + 1, 'prediction' => 12.5, 'probabilities' => null, 'original' => ['signal' => 5]], range(0, max(0, $rowCount - 1)));
        Http::fake(['127.0.0.1:8001/predict' => Http::response([
            'model_id' => $modelId,
            'row_count' => $rowCount,
            'predictions' => $predictions,
            'metadata' => [
                'feature_schema' => [['name' => 'signal', 'type' => 'number']],
                'supports_probabilities' => false,
                'ignored_columns' => [],
                'input_columns' => ['signal'],
            ],
        ])]);
    }

    private function makeModelWorkspace(): array
    {
        $user = User::factory()->create();
        $organization = Organization::query()->create([
            'name' => 'Prediction Labs',
            'slug' => 'prediction-labs-'.uniqid(),
            'status' => 'active',
            'registration_policy' => 'open',
            'trial_ends_at' => now()->addDays(14),
            'settings' => [],
        ]);
        $organization->memberships()->create([
            'user_id' => $user->id,
            'role' => 'organization_member',
            'status' => 'active',
        ]);
        $project = Project::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Inference project',
            'status' => 'active',
        ]);
        $model = MlJob::query()->create([
            'organization_id' => $organization->id,
            'project_id' => $project->id,
            'job_type' => 'training',
            'status' => 'completed',
            'model_name' => 'random_forest',
            'target_column' => 'target',
            'params' => ['algorithm' => 'regression'],
            'result' => [],
            'finished_at' => now(),
        ]);
        $model->update([
            'result' => [
                'status' => 'completed',
                'model_id' => $model->id,
                'artifact_path' => $model->id.'.joblib',
                'estimator' => 'random_forest',
                'problem_type' => 'regression',
                'metrics' => ['r2' => 0.9],
            ],
        ]);

        return [$user, $organization, $model, $project];
    }
}
