<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class AuthAndOrganizationFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_frontend_origin_is_allowed_for_api_preflight_requests(): void
    {
        $response = $this->call('OPTIONS', '/api/login', [], [], [], [
            'HTTP_ORIGIN' => 'http://localhost:5174',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization,content-type',
        ]);

        $response->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5174');
    }

    public function test_user_can_register_and_login(): void
    {
        $this->seed(RoleSeeder::class);
        Notification::fake();

        $registerResponse = $this->postJson('/api/register', [
            'name' => 'Alice Example',
            'email' => 'alice@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ]);

        $registerResponse->assertStatus(201)
            ->assertJsonPath('user.email', 'alice@example.com')
            ->assertJsonPath('user.name', 'Alice Example');

        $this->assertDatabaseHas('users', [
            'email' => 'alice@example.com',
        ]);
        Notification::assertSentTo(User::where('email', 'alice@example.com')->first(), VerifyEmail::class);

        $loginResponse = $this->postJson('/api/login', [
            'email' => 'alice@example.com',
            'password' => 'secret123',
        ]);

        $loginResponse->assertStatus(200)
            ->assertJsonPath('user.email', 'alice@example.com')
            ->assertJsonPath('message', 'User logged in successfully.');
    }

    public function test_login_is_rate_limited_by_ip_and_normalized_email_with_standard_429(): void
    {
        $user = User::factory()->create([
            'email' => 'alice@example.com',
            'password' => 'secret123',
            'status' => 'active',
        ]);

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            app('auth')->forgetGuards();
            $this->postJson('/api/login', ['email' => 'alice@example.com', 'password' => 'wrong'])->assertUnauthorized();
        }
        app('auth')->forgetGuards();
        $this->postJson('/api/login', ['email' => 'alice@example.com', 'password' => 'wrong'])->assertUnauthorized();

        // Case/whitespace normalization shares the same safe limiter key; IP remains part of the key.
        app('auth')->forgetGuards();
        $this->postJson('/api/login', ['email' => 'ALICE@example.com', 'password' => 'wrong'])->assertStatus(429);
    }

    public function test_registration_is_rate_limited_by_ip_and_normalized_email_with_standard_429(): void
    {
        Notification::fake();

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/register', [
                'name' => 'Alice',
                'email' => 'alice@example.com',
                'password' => 'secret123',
                'password_confirmation' => 'not-the-password',
            ])->assertStatus(422);
        }

        $this->postJson('/api/register', [
            'name' => 'Alice',
            'email' => 'ALICE@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertStatus(429);
    }

    public function test_api_tokens_have_configured_finite_expiration(): void
    {
        Notification::fake();
        $response = $this->postJson('/api/register', [
            'name' => 'Alice Example',
            'email' => 'alice@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertCreated();
        $plainToken = $response->json('token');

        $this->assertSame(10080, config('sanctum.expiration'));
        $token = PersonalAccessToken::query()->firstOrFail();
        $this->assertNotNull($token->expires_at);
        $this->assertEqualsWithDelta(10080 * 60, $token->expires_at->timestamp - now()->timestamp, 5);

        app('auth')->forgetGuards();
        $this->withToken($plainToken)->getJson('/api/user')->assertOk();
        app('auth')->forgetGuards();
        $this->travel(10081)->minutes();
        $this->withToken($plainToken)->getJson('/api/user')->assertUnauthorized();
    }

    public function test_authenticated_unverified_users_cannot_access_protected_routes_but_verification_and_logout_work(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create();
        $token = $user->createToken('test-token')->plainTextToken;
        $organization = Organization::query()->create(['name' => 'Protected', 'slug' => 'protected', 'status' => 'active', 'registration_policy' => 'open']);
        $membership = $organization->memberships()->create(['user_id' => $user->id, 'role' => 'organization_owner', 'status' => 'active']);
        $project = $organization->projects()->create(['name' => 'Protected project', 'status' => 'draft']);

        $protectedGets = [
            '/api/organizations/'.$organization->id,
            '/api/organizations/'.$organization->id.'/users',
            '/api/organizations/'.$organization->id.'/jobs',
            '/api/organizations/'.$organization->id.'/models',
            '/api/organizations/'.$organization->id.'/predictions',
            '/api/organizations/'.$organization->id.'/reports',
            '/api/datasets',
            '/api/projects/'.$project->id,
            '/api/projects/'.$project->id.'/jobs',
        ];
        foreach ($protectedGets as $url) {
            app('auth')->forgetGuards();
            $this->withToken($token)->getJson($url)->assertForbidden();
        }

        app('auth')->forgetGuards();
        $this->withToken($token)->postJson('/api/projects/'.$project->id.'/train', [])->assertForbidden();
        app('auth')->forgetGuards();
        $this->withToken($token)->postJson('/api/organizations/'.$organization->id.'/predictions', [])->assertForbidden();
        app('auth')->forgetGuards();
        $this->withToken($token)->postJson('/api/organizations/'.$organization->id.'/reports', [])->assertForbidden();
        app('auth')->forgetGuards();
        $this->withToken($token)->postJson('/api/organizations/'.$organization->id.'/users', [])->assertForbidden();
        app('auth')->forgetGuards();
        $this->withToken($token)->patchJson('/api/organizations/'.$organization->id.'/memberships/'.$membership->id, ['role' => 'organization_owner'])->assertForbidden();

        // Unverified users can inspect their own account and request verification; no token revocation occurs here.
        app('auth')->forgetGuards();
        $this->withToken($token)->getJson('/api/user')->assertOk()->assertJsonPath('email_verified_at', null);
        app('auth')->forgetGuards();
        $this->withToken($token)->postJson('/api/email/verification-notification')->assertAccepted();
        Notification::assertSentTo($user, VerifyEmail::class);
        $this->assertSame(1, $user->tokens()->count());

        // Signed verification retains the existing workflow; verified users retain access.
        $user->markEmailAsVerified();
        app('auth')->forgetGuards();
        $this->withToken($token)->getJson('/api/organizations/'.$organization->id)->assertOk();
        $this->withToken($token)->getJson('/api/organizations/'.$organization->id.'/users')->assertOk();

        // Logout remains available without verified middleware and revokes tokens through its existing behavior.
        app('auth')->forgetGuards();
        $this->withToken($token)->postJson('/api/logout')->assertOk();
        $this->assertSame(0, $user->fresh()->tokens()->count());
    }

    public function test_authenticated_user_can_create_organization_and_list_it(): void
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $token = $user->createToken('test-token')->plainTextToken;

        $createResponse = $this->withToken($token)->postJson('/api/organizations', [
            'name' => 'Acme Studio',
        ]);

        $createResponse->assertStatus(201)
            ->assertJsonPath('organization.name', 'Acme Studio')
            ->assertJsonPath('organization.role', 'organization_owner');

        $this->assertDatabaseHas('organizations', [
            'name' => 'Acme Studio',
        ]);

        $this->assertDatabaseHas('organization_memberships', [
            'user_id' => $user->id,
            'role' => 'organization_owner',
        ]);

        $listResponse = $this->withToken($token)->getJson('/api/organizations');

        $listResponse->assertOk()->assertJsonFragment(['name' => 'Acme Studio']);
    }

    public function test_revoked_organization_membership_cannot_access_organization_or_projects(): void
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $token = $user->createToken('test-token')->plainTextToken;
        $organization = $this->withToken($token)->postJson('/api/organizations', [
            'name' => 'Revoked Access Test',
        ])->assertCreated()->json('organization');
        $project = $this->withToken($token)->postJson('/api/projects', [
            'organization_id' => $organization['id'],
            'name' => 'Private project',
        ])->assertCreated()->json('project');

        $user->organizationMemberships()->update(['status' => 'revoked']);

        $this->withToken($token)->getJson('/api/organizations')
            ->assertOk()
            ->assertExactJson([]);
        $this->withToken($token)->getJson('/api/organizations/'.$organization['id'])
            ->assertForbidden();
        $this->withToken($token)->getJson('/api/projects')
            ->assertOk()
            ->assertExactJson([]);
        $this->withToken($token)->getJson('/api/projects/'.$project['id'])
            ->assertForbidden();
    }

    public function test_user_without_membership_cannot_access_an_organization(): void
    {
        $this->seed(RoleSeeder::class);

        $owner = User::factory()->create();
        $organization = $this->actingAs($owner, 'sanctum')->postJson('/api/organizations', [
            'name' => 'Private Organization',
        ])->assertCreated()->json('organization');

        $outsider = User::factory()->create();
        $this->actingAs($outsider, 'sanctum')
            ->getJson('/api/organizations/'.$organization['id'])
            ->assertForbidden();
    }
}
