<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationRole;
use App\Models\User;
use App\Services\OrganizationAccessService;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrganizationRoleTest extends TestCase
{
    use RefreshDatabase;

    private function org(string $slug): Organization
    {
        return Organization::create(['name' => $slug, 'slug' => $slug, 'status' => 'active', 'registration_policy' => 'open', 'trial_ends_at' => now()->addDays(14), 'settings' => []]);
    }

    private function member(Organization $org, string $role): User
    {
        $u = User::factory()->create();
        $org->memberships()->create(['user_id' => $u->id, 'role' => $role, 'status' => 'active']);

        return $u;
    }

    public function test_user_creation_with_role_and_org_isolation(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        $orgA = $this->org('a');
        $orgB = $this->org('b');
        $admin = $this->member($orgA, 'organization_admin');
        $member = $this->member($orgA, 'organization_member');
        $other = $this->member($orgB, 'organization_admin');

        // restricted member cannot create
        $this->withToken($member->createToken('t')->plainTextToken)->postJson("/api/organizations/{$orgA->id}/users", ['name' => 'X', 'email' => 'x@example.com', 'password' => 'password123', 'role' => 'organization_member'])->assertForbidden();

        app('auth')->forgetGuards();
        $token = $admin->createToken('t')->plainTextToken;
        $this->withToken($token)->postJson("/api/organizations/{$orgA->id}/users", ['name' => 'New', 'email' => 'new@example.com', 'password' => 'password123', 'role' => 'organization_member', 'organization_id' => $orgB->id])->assertCreated();
        $this->assertDatabaseHas('organization_memberships', ['organization_id' => $orgA->id, 'role' => 'organization_member', 'status' => 'active']);
        $this->assertDatabaseMissing('organization_memberships', ['organization_id' => $orgB->id, 'user_id' => User::where('email', 'new@example.com')->value('id')]);
        // duplicate email rejected
        $this->withToken($token)->postJson("/api/organizations/{$orgA->id}/users", ['name' => 'Dup', 'email' => 'new@example.com', 'password' => 'password123'])->assertStatus(422);
        // cannot assign owner as non-owner
        $this->withToken($token)->postJson("/api/organizations/{$orgA->id}/users", ['name' => 'Y', 'email' => 'y@example.com', 'password' => 'password123', 'role' => 'organization_owner'])->assertForbidden();
        // cross-tenant
        app('auth')->forgetGuards();
        $this->withToken($other->createToken('t')->plainTextToken)->postJson("/api/organizations/{$orgA->id}/users", ['name' => 'Z', 'email' => 'z@example.com', 'password' => 'password123'])->assertForbidden();
    }

    public function test_organization_user_creation_requires_role_assignment_and_cannot_escalate(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        $org = $this->org('secure-user-creation');
        $manager = $this->member($org, 'organization_owner');
        $manager->organizationMemberships()->firstOrFail()->update(['role' => 'organization_member']);
        OrganizationRole::query()->create(['organization_id' => $org->id, 'name' => 'UserManagerOnly', 'permissions' => [...OrganizationAccessService::PERMISSIONS['organization_member'], 'manage_users'], 'is_system' => false]);
        $manager->organizationMemberships()->firstOrFail()->update(['role' => 'UserManagerOnly']);
        OrganizationRole::query()->create(['organization_id' => $org->id, 'name' => 'UserManager', 'permissions' => ['manage_users', 'assign_roles'], 'is_system' => false]);
        OrganizationRole::query()->create(['organization_id' => $org->id, 'name' => 'Reporter', 'permissions' => ['view_reports'], 'is_system' => false]);
        $token = $manager->createToken('t')->plainTextToken;

        // manage_users is always required for user creation.
        app('auth')->forgetGuards();
        $this->withToken($this->member($org, 'organization_member')->createToken('t')->plainTextToken)->postJson("/api/organizations/{$org->id}/users", [
            'name' => 'No', 'email' => 'no@example.test', 'password' => 'password123',
        ])->assertForbidden();

        // Default member creation does not require assign_roles.
        app('auth')->forgetGuards();
        $this->withToken($token)->postJson("/api/organizations/{$org->id}/users", [
            'name' => 'Member', 'email' => 'member@example.test', 'password' => 'password123', 'role' => 'organization_member',
        ])->assertCreated();

        // Non-default/custom roles require assign_roles.
        app('auth')->forgetGuards();
        $this->withToken($token)->postJson("/api/organizations/{$org->id}/users", [
            'name' => 'Reporter', 'email' => 'reporter@example.test', 'password' => 'password123', 'role' => 'Reporter',
        ])->assertForbidden();

        $manager->organizationMemberships()->firstOrFail()->update(['role' => 'UserManager']);
        app('auth')->forgetGuards();
        $this->withToken($token)->postJson("/api/organizations/{$org->id}/users", [
            'name' => 'Reporter', 'email' => 'reporter@example.test', 'password' => 'password123', 'role' => 'Reporter',
        ])->assertForbidden(); // assign_roles + manage_users still cannot grant unheld permissions

        // No inactive account can be created, including as an owner.
        app('auth')->forgetGuards();
        $this->withToken($token)->postJson("/api/organizations/{$org->id}/users", [
            'name' => 'Inactive', 'email' => 'inactive@example.test', 'password' => 'password123', 'status' => 'inactive',
        ])->assertStatus(422);
        $this->withToken($token)->postJson("/api/organizations/{$org->id}/users", [
            'name' => 'Inactive owner', 'email' => 'inactive-owner@example.test', 'password' => 'password123', 'status' => 'inactive', 'role' => 'organization_owner',
        ])->assertStatus(422);
    }

    public function test_only_organization_owner_can_assign_reserved_system_roles_when_creating_users(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        $org = $this->org('reserved-user-roles');
        $owner = $this->member($org, 'organization_owner');
        $admin = $this->member($org, 'organization_admin');
        $ownerToken = $owner->createToken('t')->plainTextToken;

        // Non-owner cannot reserve system roles even with assign_roles.
        app('auth')->forgetGuards();
        $this->withToken($admin->createToken('t')->plainTextToken)->postJson("/api/organizations/{$org->id}/users", [
            'name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password123', 'role' => 'organization_admin',
        ])->assertForbidden();
        app('auth')->forgetGuards();
        $this->withToken($admin->createToken('t')->plainTextToken)->postJson("/api/organizations/{$org->id}/users", [
            'name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'password123', 'role' => 'organization_owner',
        ])->assertForbidden();

        // Existing legitimate owner-creation workflows remain available.
        app('auth')->forgetGuards();
        $this->withToken($ownerToken)->postJson("/api/organizations/{$org->id}/users", [
            'name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password123', 'role' => 'organization_admin',
        ])->assertCreated();
        app('auth')->forgetGuards();
        $this->withToken($ownerToken)->postJson("/api/organizations/{$org->id}/users", [
            'name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'password123', 'role' => 'organization_owner', 'status' => 'active',
        ])->assertCreated();
        $this->assertDatabaseMissing('organization_memberships', ['user_id' => User::where('email', 'owner@example.test')->value('id'), 'status' => 'inactive']);
    }

    public function test_create_role_requires_at_least_one_valid_permission(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        $org = $this->org('a');
        $admin = $this->member($org, 'organization_owner');
        $token = $admin->createToken('t')->plainTextToken;

        $this->withToken($token)->postJson("/api/organizations/{$org->id}/roles", ['name' => 'No permissions'])->assertStatus(422)->assertJsonValidationErrors(['permissions']);
        $this->withToken($token)->postJson("/api/organizations/{$org->id}/roles", ['name' => 'Empty permissions', 'permissions' => []])->assertStatus(422)->assertJsonValidationErrors(['permissions']);
        $this->withToken($token)->postJson("/api/organizations/{$org->id}/roles", ['name' => 'Unknown permissions', 'permissions' => ['not_a_permission']])->assertStatus(422)->assertJsonValidationErrors(['permissions']);
        $this->assertDatabaseCount('organization_roles', 0);

        // Existing authorization is unchanged for empty-permission attempts by non-role managers.
        $member = $this->member($org, 'organization_member');
        app('auth')->forgetGuards();
        $this->withToken($member->createToken('t')->plainTextToken)->postJson("/api/organizations/{$org->id}/roles", ['name' => 'No permissions', 'permissions' => []])->assertForbidden();
    }

    public function test_custom_role_renaming_is_owner_only_and_reserved_names_are_case_insensitive(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        $orgA = $this->org('rename-a');
        $orgB = $this->org('rename-b');
        $owner = $this->member($orgA, 'organization_owner');
        $admin = $this->member($orgA, 'organization_admin');
        $role = OrganizationRole::query()->create(['organization_id' => $orgA->id, 'name' => 'Analyst', 'permissions' => ['view_reports'], 'is_system' => false]);
        $reviewer = OrganizationRole::query()->create(['organization_id' => $orgA->id, 'name' => 'Reviewer', 'permissions' => ['view_reports'], 'is_system' => false]);
        OrganizationRole::query()->create(['organization_id' => $orgB->id, 'name' => 'OtherOrgRole', 'permissions' => ['view_reports'], 'is_system' => false]);
        $ownerToken = $owner->createToken('t')->plainTextToken;
        $adminToken = $admin->createToken('t')->plainTextToken;

        // Normal valid renaming remains available to organization owners.
        $this->withToken($ownerToken)->patchJson("/api/organizations/{$orgA->id}/roles/{$role->id}", ['name' => 'Senior Analyst'])->assertOk();
        $this->assertSame('Senior Analyst', $role->fresh()->name);

        // Organization-level role managers cannot rename custom roles.
        app('auth')->forgetGuards();
        $this->withToken($adminToken)->patchJson("/api/organizations/{$orgA->id}/roles/{$role->id}", ['name' => 'Admin Rename'])->assertForbidden();
        $this->assertSame('Senior Analyst', $role->fresh()->name);

        // Reserved built-in role names are rejected case-insensitively.
        foreach (['organization_owner', 'ORGANIZATION_OWNER', 'Organization_Owner', 'organization_admin', 'ORGANIZATION_ADMIN', 'organization_member', 'ORGANIZATION_MEMBER'] as $reservedName) {
            app('auth')->forgetGuards();
            $this->withToken($ownerToken)->patchJson("/api/organizations/{$orgA->id}/roles/{$role->id}", ['name' => $reservedName])->assertStatus(422);
        }
        $this->assertSame('Senior Analyst', $role->fresh()->name);

        // Existing-role collisions are case-insensitive and scoped to this organization.
        $this->withToken($ownerToken)->patchJson("/api/organizations/{$orgA->id}/roles/{$role->id}", ['name' => 'reviewer'])->assertStatus(422);
        $this->assertSame('Senior Analyst', $role->fresh()->name);
        $this->withToken($ownerToken)->patchJson("/api/organizations/{$orgA->id}/roles/{$role->id}", ['name' => 'otherorgrole'])->assertOk();

        // Creation also rejects reserved names case-insensitively.
        $this->withToken($ownerToken)->postJson("/api/organizations/{$orgA->id}/roles", ['name' => 'ORGANIZATION_OWNER', 'permissions' => ['view_reports']])->assertStatus(422);
        $this->withToken($ownerToken)->postJson("/api/organizations/{$orgA->id}/roles", ['name' => 'organization_admin', 'permissions' => ['view_reports']])->assertStatus(422);

        // Unused reference avoids accidental reliance on role ordering in this focused test.
        $this->assertNotSame($role->id, $reviewer->id);
    }

    public function test_permissions_for_custom_role_never_inherits_builtin_permissions(): void
    {
        $org = $this->org('custom-precedence');
        $access = app(OrganizationAccessService::class);

        $this->assertSame(OrganizationAccessService::PERMISSIONS['organization_admin'], $access->permissionsFor('organization_admin', $org->id));
        $this->assertSame(OrganizationAccessService::PERMISSIONS['organization_owner'], $access->permissionsFor('organization_owner', $org->id));
        $this->assertSame(OrganizationAccessService::PERMISSIONS['organization_member'], $access->permissionsFor('organization_member', $org->id));

        OrganizationRole::query()->create(['organization_id' => $org->id, 'name' => 'ORGANIZATION_ADMIN', 'permissions' => ['view_reports', 'not_a_permission'], 'is_system' => false]);
        $this->assertSame(['view_reports'], $access->permissionsFor('organization_admin', $org->id));
        $this->assertSame(['view_reports'], $access->permissionsFor('ORGANIZATION_ADMIN', $org->id));
    }

    public function test_delete_role_requires_authorization_and_org_scope(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        $orgA = $this->org('a');
        $orgB = $this->org('b');
        $owner = $this->member($orgA, 'organization_owner');
        $member = $this->member($orgA, 'organization_member');
        $other = $this->member($orgB, 'organization_owner');
        $role = OrganizationRole::query()->create(['organization_id' => $orgA->id, 'name' => 'Custom', 'permissions' => ['view_reports'], 'is_system' => false]);

        $this->withToken($member->createToken('t')->plainTextToken)->deleteJson("/api/organizations/{$orgA->id}/roles/{$role->id}")->assertForbidden();
        app('auth')->forgetGuards();
        $this->withToken($other->createToken('t')->plainTextToken)->deleteJson("/api/organizations/{$orgB->id}/roles/{$role->id}")->assertNotFound();
        app('auth')->forgetGuards();
        $this->assertDatabaseHas('organization_roles', ['id' => $role->id]);

        $this->withToken($owner->createToken('t')->plainTextToken)->deleteJson("/api/organizations/{$orgA->id}/roles/{$role->id}")->assertOk();
        $this->assertDatabaseMissing('organization_roles', ['id' => $role->id]);
    }

    public function test_create_edit_permissions_role_persists_and_scoped(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        $orgA = $this->org('a');
        $orgB = $this->org('b');
        $admin = $this->member($orgA, 'organization_owner');
        $member = $this->member($orgA, 'organization_member');
        $other = $this->member($orgB, 'organization_admin');
        $admin = $this->member($orgA, 'organization_admin');
        $member = $this->member($orgA, 'organization_member');
        $other = $this->member($orgB, 'organization_admin');

        // restricted member cannot view or manage roles
        $this->withToken($member->createToken('t')->plainTextToken)->getJson("/api/organizations/{$orgA->id}/roles")->assertForbidden();
        app('auth')->forgetGuards();
        $this->withToken($member->createToken('t')->plainTextToken)->postJson("/api/organizations/{$orgA->id}/roles", ['name' => 'X'])->assertForbidden();

        app('auth')->forgetGuards();
        $token = $admin->createToken('t')->plainTextToken;
        $created = $this->withToken($token)->postJson("/api/organizations/{$orgA->id}/roles", ['name' => 'Analyst', 'permissions' => ['view_reports', 'manage_reports', 'view_datasets', 'not_a_permission', 'organization_owner']])->assertCreated();
        $roleId = $created->json('role.id');
        // permissions sanitized to known + held-by-actor; unknown dropped
        $perms = OrganizationRole::find($roleId)->permissions;
        $this->assertContains('view_reports', $perms);
        $this->assertContains('manage_reports', $perms);
        $this->assertContains('view_datasets', $perms);
        $this->assertNotContains('not_a_permission', $perms);
        $this->assertNotContains('organization_owner', $perms);

        // edit permissions persist
        $this->withToken($token)->patchJson("/api/organizations/{$orgA->id}/roles/{$roleId}", ['permissions' => ['view_reports']])->assertOk();
        $this->assertEquals(['view_reports'], OrganizationRole::find($roleId)->permissions);

        // system roles not editable; cross-tenant not found
        $this->withToken($token)->patchJson("/api/organizations/{$orgA->id}/roles/".$admin->id, ['name' => 'x'])->assertNotFound();
        app('auth')->forgetGuards();
        $this->withToken($other->createToken('t')->plainTextToken)->patchJson("/api/organizations/{$orgB->id}/roles/{$roleId}", ['name' => 'x'])->assertNotFound();

        // assign custom role to a member then permissions apply server-side
        $m = $this->member($orgA, 'organization_member');
        $this->withToken($token)->patchJson("/api/organizations/{$orgA->id}/memberships/{$m->organizationMemberships->first()->id}", ['role' => 'Analyst'])->assertOk();
        app('auth')->forgetGuards();
        $this->withToken($m->createToken('t')->plainTextToken)->getJson("/api/organizations/{$orgA->id}/reports")->assertOk();

        // GET permissions returns modules + custom role
        $this->withToken($token)->getJson("/api/organizations/{$orgA->id}/permissions")->assertOk()->assertJsonPath('permission_modules', OrganizationAccessService::PERMISSION_MODULES);
    }
}
