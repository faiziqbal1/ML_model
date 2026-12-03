<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationRole;
use App\Services\OrganizationAccessService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class RoleController extends Controller
{
    public function __construct(private readonly OrganizationAccessService $access) {}

    public function index(Request $request, Organization $organization)
    {
        $membership = $this->access->membership($request->user(), $organization);
        abort_unless($membership !== null && $this->access->allows($membership, 'assign_roles'), 403, 'Access denied.');

        return response()->json($this->access->roleDefinitions($organization->id));
    }

    public function store(Request $request, Organization $organization)
    {
        $this->authorize($request, $organization);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:50'],
            'permissions' => ['required', 'array', 'min:1'],
            'permissions.*' => ['string', 'distinct'],
        ]);
        $name = trim($validated['name']);
        if ($name === '' || OrganizationAccessService::isReservedRoleName($name)) {
            throw ValidationException::withMessages(['name' => 'Role name is invalid or reserved.']);
        }
        $this->assertRoleNameIsAvailable($organization, $name);
        $actor = $this->access->membership($request->user(), $organization);
        $perms = $this->sanitizePermissions($validated['permissions'], $actor, $organization);
        if ($perms === []) {
            throw ValidationException::withMessages(['permissions' => 'At least one permission is required.']);
        }
        $role = OrganizationRole::query()->create(['organization_id' => $organization->id, 'name' => $name, 'permissions' => $perms, 'is_system' => false]);

        return response()->json(['role' => $this->payload($role)], 201);
    }

    public function update(Request $request, Organization $organization, string $roleId)
    {
        $this->authorize($request, $organization);
        $role = OrganizationRole::query()->where('organization_id', $organization->id)->findOrFail($roleId);
        $validated = $request->validate(['name' => ['sometimes', 'required', 'string', 'max:50'], 'permissions' => ['sometimes', 'array'], 'permissions.*' => ['string']]);
        $actor = $this->access->membership($request->user(), $organization);
        if (array_key_exists('name', $validated)) {
            abort_unless($actor !== null && mb_strtolower($actor->role) === 'organization_owner', 403, 'Only organization owners may rename custom roles.');
            $name = trim($validated['name']);
            if ($name === '' || OrganizationAccessService::isReservedRoleName($name)) {
                throw ValidationException::withMessages(['name' => 'Role name is invalid or reserved.']);
            }
            $this->assertRoleNameIsAvailable($organization, $name, $role->id);
            $role->name = $name;
        }
        if (isset($validated['permissions'])) {
            $role->permissions = $this->sanitizePermissions($validated['permissions'], $actor, $organization);
        }
        $role->save();

        return response()->json(['role' => $this->payload($role->fresh())]);
    }

    public function destroy(Request $request, Organization $organization, string $roleId)
    {
        $this->authorize($request, $organization);
        OrganizationRole::query()->where('organization_id', $organization->id)->findOrFail($roleId)->delete();

        return response()->json(['message' => 'Role deleted.']);
    }

    /** @return string[] */
    private function assertRoleNameIsAvailable(Organization $organization, string $name, ?string $exceptRoleId = null): void
    {
        $query = OrganizationRole::query()
            ->where('organization_id', $organization->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)]);
        if ($exceptRoleId !== null) {
            $query->whereKeyNot($exceptRoleId);
        }
        if ($query->exists()) {
            throw ValidationException::withMessages(['name' => 'A role with this name already exists in this organization.']);
        }
    }

    private function sanitizePermissions(array $perms, ?OrganizationMembership $actor, Organization $organization): array
    {
        $known = OrganizationAccessService::PERMISSION_KEYS;
        $held = $actor ? $this->access->permissionsFor($actor->role, $organization->id) : [];
        $allowedGrant = $actor && $actor->role === 'organization_owner' ? $known : array_values(array_intersect($held, $known));

        return array_values(array_intersect($perms, $allowedGrant));
    }

    private function authorize(Request $request, Organization $organization): void
    {
        $membership = $this->access->membership($request->user(), $organization);
        abort_unless(
            $membership !== null && $this->access->allows($membership, 'manage_users') && $this->access->allows($membership, 'assign_roles'),
            403, 'Access denied.');
    }

    private function payload(OrganizationRole $r): array
    {
        return ['id' => $r->id, 'role' => $r->name, 'name' => $r->name, 'permissions' => $r->permissions ?? [], 'is_system' => false];
    }
}
