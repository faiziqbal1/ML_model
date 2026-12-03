<?php

namespace Tests\Feature;

use App\Models\Dataset;
use App\Models\Organization;
use App\Models\OrganizationInvitation;
use App\Models\User;
use App\Notifications\OrganizationInvitationNotification;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\TestCase;

class OrganizationManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_initial_organization_requires_verified_email_and_is_created_only_once(): void
    {
        Notification::fake();

        $registration = $this->postJson('/api/register', [
            'name' => 'New Owner',
            'email' => 'owner@example.test',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertCreated();

        $user = User::query()->where('email', 'owner@example.test')->firstOrFail();
        $token = $registration->json('token');

        Notification::assertSentTo($user, VerifyEmail::class);
        $this->withToken($token)->postJson('/api/organizations', ['name' => 'First Company'])
            ->assertForbidden();

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addHour(),
            ['id' => $user->id, 'hash' => sha1($user->getEmailForVerification())],
        );
        $this->get($verificationUrl)->assertRedirect('http://localhost:5174/?verified=1');
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->postJson('/api/organizations', ['name' => 'First Company'])
            ->assertCreated()
            ->assertJsonPath('organization.role', 'organization_owner');
        $this->withToken($token)->postJson('/api/organizations', ['name' => 'Duplicate Company'])
            ->assertConflict();
    }

    public function test_company_profile_and_user_management_enforce_roles_and_organization_scope(): void
    {
        Notification::fake();

        $owner = User::factory()->create();
        $ownerToken = $owner->createToken('test-token')->plainTextToken;
        $organization = $this->withToken($ownerToken)->postJson('/api/organizations', [
            'name' => 'Company One',
        ])->assertCreated()->json('organization');

        $admin = User::factory()->create();
        $member = User::factory()->create();
        $adminMembership = $admin->organizationMemberships()->create([
            'organization_id' => $organization['id'],
            'role' => 'organization_admin',
            'status' => 'active',
        ]);
        $memberMembership = $member->organizationMemberships()->create([
            'organization_id' => $organization['id'],
            'role' => 'organization_member',
            'status' => 'active',
        ]);

        $this->actingAs($owner, 'sanctum')->patchJson('/api/organizations/'.$organization['id'], [
            'industry' => 'Technology',
            'timezone' => 'America/New_York',
        ])->assertOk()->assertJsonPath('organization.industry', 'Technology');
        $this->actingAs($admin, 'sanctum')->patchJson('/api/organizations/'.$organization['id'], [
            'description' => 'Managed by an administrator.',
        ])->assertOk();
        $this->actingAs($member, 'sanctum')->patchJson('/api/organizations/'.$organization['id'], [
            'description' => 'Unauthorized change.',
        ])->assertForbidden();

        $this->actingAs($member, 'sanctum')->getJson('/api/organizations/'.$organization['id'].'/users')
            ->assertOk()
            ->assertJsonCount(3);
        $this->actingAs($member, 'sanctum')->postJson('/api/projects', [
            'organization_id' => $organization['id'],
            'name' => 'Not allowed',
        ])->assertForbidden();
        $this->actingAs($admin, 'sanctum')->patchJson(
            '/api/organizations/'.$organization['id'].'/memberships/'.$adminMembership->id,
            ['role' => 'organization_admin'],
        )->assertForbidden();

        $this->actingAs($admin, 'sanctum')->postJson('/api/organizations/'.$organization['id'].'/invitations', [
            'email' => 'invitee@example.test',
            'role' => 'organization_member',
        ])->assertCreated();
        Notification::assertSentOnDemand(OrganizationInvitationNotification::class);
        $this->actingAs($admin, 'sanctum')->postJson('/api/organizations/'.$organization['id'].'/invitations', [
            'email' => 'another@example.test',
            'role' => 'organization_admin',
        ])->assertForbidden();

        $otherOwner = User::factory()->create();
        $otherOrganization = $this->actingAs($otherOwner, 'sanctum')->postJson('/api/organizations', [
            'name' => 'Company Two',
        ])->assertCreated()->json('organization');
        $outsider = User::factory()->create();
        $outsider->organizationMemberships()->create([
            'organization_id' => $otherOrganization['id'],
            'role' => 'organization_member',
            'status' => 'active',
        ]);
        $project = $this->actingAs($owner, 'sanctum')->postJson('/api/projects', [
            'organization_id' => $organization['id'],
            'name' => 'Private project',
        ])->assertCreated()->json('project');
        $dataset = Dataset::query()->create([
            'organization_id' => $organization['id'],
            'project_id' => $project['id'],
            'name' => 'Private dataset',
            'file_path' => 'datasets/private.csv',
            'status' => 'uploaded',
        ]);

        $this->actingAs($outsider, 'sanctum')->getJson('/api/organizations/'.$organization['id'].'/users')
            ->assertForbidden();
        $this->actingAs($member, 'sanctum')->getJson('/api/organizations/'.$organization['id'].'/users')
            ->assertOk()
            ->assertJsonMissing(['email' => $otherOwner->email]);
        $this->actingAs($outsider, 'sanctum')->getJson('/api/projects/'.$project['id'])->assertForbidden();
        $this->actingAs($outsider, 'sanctum')->getJson('/api/projects/'.$project['id'].'/jobs')->assertForbidden();
        $this->actingAs($outsider, 'sanctum')->postJson('/api/projects/'.$project['id'].'/train')->assertForbidden();
        $this->actingAs($outsider, 'sanctum')->getJson('/api/datasets')->assertExactJson([]);
        $this->actingAs($outsider, 'sanctum')->getJson('/api/datasets/'.$dataset->id)->assertForbidden();
        $this->actingAs($outsider, 'sanctum')->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('summary.organization_count', 1)
            ->assertJsonPath('summary.project_count', 0);

        $this->actingAs($owner, 'sanctum')->patchJson(
            '/api/organizations/'.$organization['id'].'/memberships/'.$memberMembership->id,
            ['role' => 'organization_owner'],
        )->assertOk();
        $this->assertDatabaseHas('organization_memberships', [
            'id' => $memberMembership->id,
            'role' => 'organization_owner',
        ]);
        $this->assertDatabaseHas('organization_memberships', [
            'user_id' => $owner->id,
            'role' => 'organization_admin',
        ]);
        $this->actingAs($member, 'sanctum')->patchJson('/api/organizations/'.$organization['id'].'/settings', [
            'registration_policy' => 'invite_only',
        ])->assertOk();
        $this->actingAs($owner, 'sanctum')->patchJson('/api/organizations/'.$organization['id'].'/settings', [
            'registration_policy' => 'open',
        ])->assertForbidden();
        $this->assertDatabaseHas('organization_memberships', [
            'id' => $memberMembership->id,
            'status' => 'active',
        ]);
    }

    public function test_invitation_acceptance_rechecks_stale_invitation_and_locked_token_identity(): void
    {
        $organization = Organization::query()->create(['name' => 'Invite', 'slug' => 'invite-stale', 'status' => 'active', 'registration_policy' => 'open']);
        $user = User::factory()->create(['email' => 'invitee@example.test']);
        $user->markEmailAsVerified();
        $userToken = $user->createToken('t')->plainTextToken;
        $token = Str::random(64);
        $invitation = OrganizationInvitation::query()->create([
            'organization_id' => $organization->id,
            'email' => 'invitee@example.test',
            'role' => 'organization_member',
            'status' => 'pending',
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addDay(),
        ]);
        $url = '/api/invitations/'.$invitation->id.'/accept';
        $auth = fn () => app('auth')->forgetGuards();

        // Stale/non-pending invitation cannot be replayed.
        $invitation->update(['status' => 'accepted']);
        $auth();
        $this->withToken($userToken)->postJson($url, ['token' => $token])->assertStatus(409);

        // Expired invitation cannot be accepted.
        $invitation->update(['status' => 'pending', 'expires_at' => now()->subMinute()]);
        $auth();
        $this->withToken($userToken)->postJson($url, ['token' => $token])->assertStatus(409);

        // Restore a valid invitation; wrong token is rejected.
        $invitation->update(['status' => 'pending', 'expires_at' => now()->addDay()]);
        $auth();
        $this->withToken($userToken)->postJson($url, ['token' => Str::random(64)])->assertForbidden();

        // A token from a different invitation cannot be substituted for this invitation's identity/token.
        $otherToken = Str::random(64);
        OrganizationInvitation::query()->create([
            'organization_id' => $organization->id,
            'email' => 'invitee@example.test',
            'role' => 'organization_member',
            'status' => 'pending',
            'token_hash' => hash('sha256', $otherToken),
            'expires_at' => now()->addDay(),
        ]);
        $auth();
        $this->withToken($userToken)->postJson($url, ['token' => $otherToken])->assertForbidden();
        $this->assertDatabaseMissing('organization_memberships', ['organization_id' => $organization->id, 'user_id' => $user->id]);
    }

    public function test_invitation_acceptance_rechecks_current_recipient_and_token_case_insensitively(): void
    {
        $organization = Organization::query()->create(['name' => 'Invite', 'slug' => 'invite-recipient', 'status' => 'active', 'registration_policy' => 'open']);
        $user = User::factory()->create(['email' => 'invitee@example.test']);
        $user->markEmailAsVerified();
        $userToken = $user->createToken('t')->plainTextToken;
        $token = Str::random(64);
        $invitation = OrganizationInvitation::query()->create([
            'organization_id' => $organization->id,
            'email' => 'Invitee@example.test',
            'role' => 'organization_member',
            'status' => 'pending',
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addDay(),
        ]);
        $url = '/api/invitations/'.$invitation->id.'/accept';

        // Wrong recipient cannot respond.
        $user->update(['email' => 'other@example.test']);
        app('auth')->forgetGuards();
        $this->withToken($userToken)->postJson($url, ['token' => $token])->assertForbidden();

        // Current recipient matching is case-insensitive; token remains mandatory.
        $user->update(['email' => 'INVITEE@example.test']);
        app('auth')->forgetGuards();
        $this->withToken($userToken)->postJson($url, ['token' => Str::random(64)])->assertForbidden();
        app('auth')->forgetGuards();
        $this->withToken($userToken)->postJson($url, ['token' => $token])->assertOk();
    }

    public function test_invitation_acceptance_rejects_inactive_users_and_organizations(): void
    {
        $organization = Organization::query()->create(['name' => 'Invite', 'slug' => 'invite-inactive', 'status' => 'active', 'registration_policy' => 'open']);
        $user = User::factory()->create(['email' => 'invitee@example.test']);
        $user->markEmailAsVerified();
        $userToken = $user->createToken('t')->plainTextToken;
        $token = Str::random(64);
        $invitation = OrganizationInvitation::query()->create([
            'organization_id' => $organization->id,
            'email' => 'invitee@example.test',
            'role' => 'organization_member',
            'status' => 'pending',
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addDay(),
        ]);
        $url = '/api/invitations/'.$invitation->id.'/accept';

        $user->update(['status' => 'inactive']);
        app('auth')->forgetGuards();
        $this->withToken($userToken)->postJson($url, ['token' => $token])->assertForbidden();

        $user->update(['status' => 'active']);
        $organization->update(['status' => 'suspended']);
        app('auth')->forgetGuards();
        $this->withToken($userToken)->postJson($url, ['token' => $token])->assertForbidden();
        $this->assertDatabaseMissing('organization_memberships', ['organization_id' => $organization->id, 'user_id' => $user->id]);
    }

    public function test_invitation_acceptance_never_overwrites_existing_active_owner_or_admin_membership(): void
    {
        $organization = Organization::query()->create(['name' => 'Invite', 'slug' => 'invite-existing', 'status' => 'active', 'registration_policy' => 'open']);

        foreach (['organization_owner', 'organization_admin'] as $existingRole) {
            $token = Str::random(64);
            $user = User::factory()->create(['email' => $existingRole.'@example.test']);
            $user->markEmailAsVerified();
            $userToken = $user->createToken('t')->plainTextToken;
            $membership = $organization->memberships()->create(['user_id' => $user->id, 'role' => $existingRole, 'status' => 'active']);
            $invitation = OrganizationInvitation::query()->create([
                'organization_id' => $organization->id,
                'email' => $user->email,
                'role' => 'organization_member',
                'status' => 'pending',
                'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addDay(),
            ]);

            app('auth')->forgetGuards();
            $this->withToken($userToken)->postJson('/api/invitations/'.$invitation->id.'/accept', ['token' => $token])->assertOk();
            $this->assertDatabaseHas('organization_memberships', [
                'id' => $membership->id,
                'organization_id' => $organization->id,
                'user_id' => $user->id,
                'role' => $existingRole,
                'status' => 'active',
            ]);
        }
    }

    public function test_ownership_transfer_requires_active_same_organization_membership_and_active_target(): void
    {
        $orgA = Organization::query()->create(['name' => 'Owner A', 'slug' => 'owner-a', 'status' => 'active', 'registration_policy' => 'open']);
        $orgB = Organization::query()->create(['name' => 'Owner B', 'slug' => 'owner-b', 'status' => 'active', 'registration_policy' => 'open']);
        $owner = User::factory()->create();
        $inactiveTarget = User::factory()->create(['status' => 'inactive']);
        $revokedTarget = User::factory()->create();
        $crossOrgTarget = User::factory()->create();
        $outsider = User::factory()->create();
        $ownerMembership = $orgA->memberships()->create(['user_id' => $owner->id, 'role' => 'organization_owner', 'status' => 'active']);
        $inactiveMembership = $orgA->memberships()->create(['user_id' => $inactiveTarget->id, 'role' => 'organization_member', 'status' => 'active']);
        $revokedMembership = $orgA->memberships()->create(['user_id' => $revokedTarget->id, 'role' => 'organization_member', 'status' => 'revoked']);
        $crossOrgMembership = $orgB->memberships()->create(['user_id' => $crossOrgTarget->id, 'role' => 'organization_member', 'status' => 'active']);
        $ownerToken = $owner->createToken('t')->plainTextToken;
        $base = '/api/organizations/'.$orgA->id.'/memberships/';

        // Inactive global user cannot receive ownership.
        app('auth')->forgetGuards();
        $this->withToken($ownerToken)->patchJson($base.$inactiveMembership->id, ['role' => 'organization_owner'])->assertForbidden();
        $this->assertSame('organization_member', $inactiveMembership->fresh()->role);
        $this->assertSame('organization_owner', $ownerMembership->fresh()->role);

        // Revoked membership cannot receive ownership.
        app('auth')->forgetGuards();
        $this->withToken($ownerToken)->patchJson($base.$revokedMembership->id, ['role' => 'organization_owner'])->assertNotFound();
        $this->assertSame('revoked', $revokedMembership->fresh()->status);

        // Cross-organization membership cannot receive ownership in this organization.
        app('auth')->forgetGuards();
        $this->withToken($ownerToken)->patchJson($base.$crossOrgMembership->id, ['role' => 'organization_owner'])->assertNotFound();
        $this->assertSame('organization_member', $crossOrgMembership->fresh()->role);

        // Non-member cannot receive ownership.
        app('auth')->forgetGuards();
        $this->withToken($ownerToken)->patchJson($base.$outsider->id, ['role' => 'organization_owner'])->assertNotFound();
        $this->assertSame('organization_owner', $ownerMembership->fresh()->role);

        // A user who belongs only to another organization is not a target member here.
        $this->assertSame($orgB->id, $crossOrgMembership->fresh()->organization_id);
    }

    public function test_organization_user_management_cannot_modify_global_accounts_or_other_organization_memberships(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Organization A',
            'slug' => 'organization-a',
            'status' => 'active',
            'registration_policy' => 'open',
        ]);
        $otherOrganization = Organization::query()->create([
            'name' => 'Organization B',
            'slug' => 'organization-b',
            'status' => 'active',
            'registration_policy' => 'open',
        ]);
        $admin = User::factory()->create();
        $owner = User::factory()->create();
        $target = User::factory()->create([
            'name' => 'Original Name',
            'email' => 'target@example.test',
            'status' => 'active',
        ]);
        $organization->memberships()->create(['user_id' => $admin->id, 'role' => 'organization_admin', 'status' => 'active']);
        $organization->memberships()->create(['user_id' => $owner->id, 'role' => 'organization_owner', 'status' => 'active']);
        $membership = $organization->memberships()->create(['user_id' => $target->id, 'role' => 'organization_member', 'status' => 'active']);
        $otherMembership = $otherOrganization->memberships()->create(['user_id' => $target->id, 'role' => 'organization_owner', 'status' => 'active']);

        $this->actingAs($admin, 'sanctum')->patchJson('/api/organizations/'.$organization->id.'/users/'.$target->id, [
            'name' => 'Cross-Organization Name',
            'email' => 'attacker@example.test',
            'status' => 'inactive',
        ])->assertOk();

        $this->assertSame('Original Name', $target->fresh()->name);
        $this->assertSame('target@example.test', $target->fresh()->email);
        $this->assertSame('active', $target->fresh()->status);
        $this->assertDatabaseHas('organization_memberships', ['id' => $membership->id, 'organization_id' => $organization->id, 'status' => 'active', 'role' => 'organization_member']);
        $this->assertDatabaseHas('organization_memberships', ['id' => $otherMembership->id, 'organization_id' => $otherOrganization->id, 'status' => 'active', 'role' => 'organization_owner']);
        $this->actingAs($target->fresh(), 'sanctum')->getJson('/api/organizations/'.$otherOrganization->id.'/users')->assertOk();

        // Legitimate organization-membership updates remain available in the current organization.
        $this->actingAs($owner, 'sanctum')->patchJson('/api/organizations/'.$organization->id.'/memberships/'.$membership->id, [
            'role' => 'organization_admin',
        ])->assertOk();
        $this->assertDatabaseHas('organization_memberships', ['id' => $membership->id, 'organization_id' => $organization->id, 'status' => 'active', 'role' => 'organization_admin']);

        // A target without an active membership in this organization cannot be touched.
        $outsider = User::factory()->create(['name' => 'Outsider', 'status' => 'active']);
        $this->actingAs($admin, 'sanctum')->patchJson('/api/organizations/'.$organization->id.'/users/'.$outsider->id, [
            'name' => 'Changed',
            'status' => 'inactive',
        ])->assertNotFound();
        $this->assertSame('Outsider', $outsider->fresh()->name);
        $this->assertSame('active', $outsider->fresh()->status);

        // Revoked or cross-organization membership in the target organization is not sufficient.
        $membership->update(['status' => 'revoked']);
        $this->actingAs($admin, 'sanctum')->patchJson('/api/organizations/'.$organization->id.'/users/'.$target->id, [
            'name' => 'Changed',
        ])->assertNotFound();
        $this->assertSame('Original Name', $target->fresh()->name);
    }

    public function test_invitation_requires_matching_verified_email_and_single_use_token(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Invitation Company',
            'slug' => 'invitation-company',
            'status' => 'active',
            'registration_policy' => 'open',
        ]);
        $invitationToken = Str::random(64);
        $invitation = OrganizationInvitation::query()->create([
            'organization_id' => $organization->id,
            'email' => 'invitee@example.test',
            'role' => 'organization_member',
            'status' => 'pending',
            'token_hash' => hash('sha256', $invitationToken),
            'expires_at' => now()->addDay(),
        ]);

        $invitee = User::factory()->unverified()->create(['email' => 'invitee@example.test']);
        $inviteeToken = $invitee->createToken('test-token')->plainTextToken;
        $this->withToken($inviteeToken)->postJson('/api/invitations/'.$invitation->id.'/accept', [
            'token' => $invitationToken,
        ])->assertForbidden();

        $invitee->markEmailAsVerified();
        $this->app['auth']->forgetGuards();
        $this->withToken($inviteeToken)->postJson('/api/invitations/'.$invitation->id.'/accept', [
            'token' => Str::random(64),
        ])->assertForbidden();

        $this->withToken($inviteeToken)->postJson('/api/invitations/'.$invitation->id.'/accept', [
            'token' => $invitationToken,
        ])->assertOk();
        $this->assertDatabaseHas('organization_memberships', [
            'organization_id' => $organization->id,
            'user_id' => $invitee->id,
            'role' => 'organization_member',
            'status' => 'active',
        ]);
        $this->withToken($inviteeToken)->postJson('/api/invitations/'.$invitation->id.'/accept', [
            'token' => $invitationToken,
        ])->assertStatus(409);

        $rejectee = User::factory()->create(['email' => 'rejectee@example.test']);
        $rejectToken = Str::random(64);
        $rejection = OrganizationInvitation::query()->create([
            'organization_id' => $organization->id,
            'email' => $rejectee->email,
            'role' => 'organization_member',
            'status' => 'pending',
            'token_hash' => hash('sha256', $rejectToken),
            'expires_at' => now()->addDay(),
        ]);
        $this->actingAs($rejectee, 'sanctum')->postJson('/api/invitations/'.$rejection->id.'/reject', [
            'token' => $rejectToken,
        ])->assertOk();
        $this->assertDatabaseHas('organization_invitations', [
            'id' => $rejection->id,
            'status' => 'rejected',
        ]);
        $this->assertDatabaseMissing('organization_memberships', [
            'organization_id' => $organization->id,
            'user_id' => $rejectee->id,
        ]);
    }
}
