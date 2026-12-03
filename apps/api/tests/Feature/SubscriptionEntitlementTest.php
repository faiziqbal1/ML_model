<?php

namespace Tests\Feature;

use App\Models\Feature;
use App\Models\Organization;
use App\Models\SubscriptionPlan;
use App\Models\UsageEvent;
use App\Models\User;
use App\Services\EntitlementService;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubscriptionEntitlementTest extends TestCase
{
    use RefreshDatabase;

    public function test_subscription_plan_and_entitlements_are_available(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);

        $user = User::factory()->create();
        $organization = Organization::create([
            'name' => 'Beta Org',
            'slug' => 'beta-org',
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

        $plan = SubscriptionPlan::query()->where('slug', 'starter')->first();
        $organization->subscriptions()->create([
            'plan_id' => $plan->id,
            'status' => 'active',
            'started_at' => now(),
            'ends_at' => now()->addMonth(),
            'trial_ends_at' => now()->addDays(14),
            'price' => $plan->price,
            'currency' => 'USD',
        ]);

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withToken($token)->getJson('/api/organizations/'.$organization->id.'/entitlements');

        $response->assertOk()->assertJsonPath('basic_mode.enabled', true)
            ->assertJsonPath('bulk_predictions.enabled', true)
            ->assertJsonPath('advanced_mode.enabled', true);
    }

    public function test_usage_recording_requires_trusted_server_or_appropriate_permission(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $outsider = User::factory()->create();
        $organization = Organization::query()->create(['name' => 'Usage Auth', 'slug' => 'usage-auth', 'status' => 'active', 'registration_policy' => 'open', 'settings' => []]);
        $organization->memberships()->create(['user_id' => $owner->id, 'role' => 'organization_owner', 'status' => 'active']);
        $organization->memberships()->create(['user_id' => $member->id, 'role' => 'organization_member', 'status' => 'active']);
        $this->createStarterSubscription($organization);
        $payload = ['feature_key' => 'bulk_predictions', 'quantity' => 1];

        // Ordinary active member cannot inject usage.
        app('auth')->forgetGuards();
        $this->withToken($member->createToken('t')->plainTextToken)->postJson('/api/organizations/'.$organization->id.'/usage', $payload)->assertForbidden();
        // Outsider cannot inject usage.
        app('auth')->forgetGuards();
        $this->withToken($outsider->createToken('t')->plainTextToken)->postJson('/api/organizations/'.$organization->id.'/usage', $payload)->assertForbidden();
        $this->assertDatabaseCount('usage_events', 0);

        // Appropriately authorized operation remains available.
        app('auth')->forgetGuards();
        $this->withToken($owner->createToken('t')->plainTextToken)->postJson('/api/organizations/'.$organization->id.'/usage', $payload)->assertCreated();
        $this->assertDatabaseCount('usage_events', 1);

        // Trusted server-side callers can use the service directly.
        app(EntitlementService::class)->recordUsage($organization, 'bulk_predictions', 1, ['source' => 'server']);
        $this->assertDatabaseCount('usage_events', 2);
    }

    public function test_usage_recording_validates_active_feature_and_bounded_positive_integer_quantity(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        $user = User::factory()->create();
        $organization = Organization::query()->create(['name' => 'Usage Validation', 'slug' => 'usage-validation', 'status' => 'active', 'registration_policy' => 'open', 'settings' => []]);
        $organization->memberships()->create(['user_id' => $user->id, 'role' => 'organization_owner', 'status' => 'active']);
        $this->createStarterSubscription($organization);
        $token = $user->createToken('t')->plainTextToken;
        $url = '/api/organizations/'.$organization->id.'/usage';

        // Unknown and inactive features are rejected.
        $this->withToken($token)->postJson($url, ['feature_key' => 'not_a_feature', 'quantity' => 1])->assertStatus(422);
        Feature::query()->where('key', 'bulk_predictions')->update(['is_active' => false]);
        $this->withToken($token)->postJson($url, ['feature_key' => 'bulk_predictions', 'quantity' => 1])->assertStatus(422);
        Feature::query()->where('key', 'bulk_predictions')->update(['is_active' => true]);

        $invalidQuantities = [0, -1, 1.5, '1', '1.0', 'abc', true, false, null, 10001, [], '1e2'];
        foreach ($invalidQuantities as $quantity) {
            $this->withToken($token)->postJson($url, ['feature_key' => 'bulk_predictions', 'quantity' => $quantity])->assertStatus(422);
        }
        $this->withToken($token)->postJson($url, ['feature_key' => 'bulk_predictions'])->assertStatus(422);
        $this->assertDatabaseCount('usage_events', 0);

        // Valid positive integer still works.
        $this->withToken($token)->postJson($url, ['feature_key' => 'bulk_predictions', 'quantity' => 1])->assertCreated();
        $this->assertSame(1, UsageEvent::query()->firstOrFail()->quantity);
    }

    public function test_quota_is_enforced_for_usage_events(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);

        $user = User::factory()->create();
        $organization = Organization::create([
            'name' => 'Quota Org',
            'slug' => 'quota-org',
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

        $plan = SubscriptionPlan::query()->where('slug', 'starter')->first();
        $organization->subscriptions()->create([
            'plan_id' => $plan->id,
            'status' => 'active',
            'started_at' => now(),
            'ends_at' => now()->addMonth(),
            'trial_ends_at' => now()->addDays(14),
            'price' => $plan->price,
            'currency' => 'USD',
        ]);

        $token = $user->createToken('test')->plainTextToken;

        $this->withToken($token)->postJson('/api/organizations/'.$organization->id.'/usage', [
            'feature_key' => 'bulk_predictions',
            'quantity' => 500,
        ])->assertStatus(201);

        $this->withToken($token)->postJson('/api/organizations/'.$organization->id.'/usage', [
            'feature_key' => 'bulk_predictions',
            'quantity' => 1,
        ])->assertStatus(429);
    }

    private function createStarterSubscription(Organization $organization): void
    {
        $plan = SubscriptionPlan::query()->where('slug', 'starter')->firstOrFail();
        $organization->subscriptions()->create([
            'plan_id' => $plan->id,
            'status' => 'active',
            'started_at' => now(),
            'ends_at' => now()->addMonth(),
            'trial_ends_at' => now()->addDays(14),
            'price' => $plan->price,
            'currency' => 'USD',
        ]);
    }
}
