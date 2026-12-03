<?php

namespace Tests\Feature;

use App\Models\MlJob;
use App\Models\Organization;
use App\Models\PredictionRun;
use App\Models\Project;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private function org(string $slug): Organization
    {
        return Organization::create(['name' => $slug, 'slug' => $slug, 'status' => 'active', 'registration_policy' => 'open', 'trial_ends_at' => now()->addDays(14), 'settings' => []]);
    }

    public function test_organization_scoped_analytics_and_cross_tenant_rejection(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        $orgA = $this->org('a');
        $orgB = $this->org('b');
        $userA = User::factory()->create();
        $orgA->memberships()->create(['user_id' => $userA->id, 'role' => 'organization_owner', 'status' => 'active']);
        $userB = User::factory()->create();
        $orgB->memberships()->create(['user_id' => $userB->id, 'role' => 'organization_owner', 'status' => 'active']);

        $project = Project::create(['organization_id' => $orgA->id, 'name' => 'p', 'status' => 'draft']);
        $job = MlJob::create(['organization_id' => $orgA->id, 'project_id' => $project->id, 'job_type' => 'training', 'status' => 'completed', 'model_name' => 'm', 'target_column' => 't']);
        PredictionRun::create(['organization_id' => $orgA->id, 'ml_job_id' => $job->id, 'user_id' => $userA->id, 'name' => 'r', 'input_filename' => 'f.csv', 'status' => 'completed', 'started_at' => now(), 'completed_at' => now()]);
        // org B has its own activity that must not leak
        $pB = Project::create(['organization_id' => $orgB->id, 'name' => 'pb', 'status' => 'draft']);
        MlJob::create(['organization_id' => $orgB->id, 'project_id' => $pB->id, 'job_type' => 'training', 'status' => 'completed', 'model_name' => 'mb', 'target_column' => 't']);

        $tokenA = $userA->createToken('t')->plainTextToken;
        $res = $this->withToken($tokenA)->getJson("/api/organizations/{$orgA->id}/dashboard?period=last_30_days")->assertOk();
        $res->assertJsonPath('totals.projects', 1)->assertJsonPath('totals.trained_models', 1)->assertJsonPath('totals.prediction_runs', 1)
            ->assertJsonPath('totals.successful_training', 1)->assertJsonPath('totals.successful_predictions', 1)->assertJsonPath('totals.failed_runs', 0);
        $this->assertNotEmpty($res->json('activity'));
        $this->assertNotEmpty($res->json('recent_activity'));
        $this->assertNotEmpty($res->json('insights'));

        // cross-tenant + unauthenticated
        app('auth')->forgetGuards();
        $this->withToken($tokenA)->getJson("/api/organizations/{$orgB->id}/dashboard")->assertForbidden();
        // org B user sees only org B
        app('auth')->forgetGuards();
        $r2 = $this->withToken($userB->createToken('t')->plainTextToken)->getJson("/api/organizations/{$orgB->id}/dashboard")->assertOk();
        $r2->assertJsonPath('totals.projects', 1)->assertJsonPath('totals.prediction_runs', 0);
    }
}
