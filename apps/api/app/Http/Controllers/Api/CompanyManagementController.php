<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationRole;
use App\Models\User;
use App\Services\OrganizationAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

class CompanyManagementController extends Controller
{
    public function __construct(private readonly OrganizationAccessService $access) {}

    public function updateProfile(Request $request, Organization $organization)
    {
        $actor = $this->access->membership($request->user(), $organization);

        if (! $actor || ! $this->access->allows($actor, 'edit_company_profile')) {
            return response()->json(['message' => 'You are not authorized to edit this company profile.'], 403);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'logo_url' => ['nullable', 'url', 'max:2048'],
            'description' => ['nullable', 'string', 'max:5000'],
            'industry' => ['nullable', 'string', 'max:255'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:255'],
            'timezone' => ['sometimes', 'required', 'timezone'],
        ]);

        $organization->fill($validated)->save();

        return response()->json(['organization' => $this->profileData($organization, $actor)]);
    }

    public function store(Request $request, Organization $organization)
    {
        $actor = $this->access->membership($request->user(), $organization);

        if (! $actor || ! $this->access->allows($actor, 'manage_users')) {
            return response()->json(['message' => 'You are not authorized to create users.'], 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'status' => ['sometimes', 'string', 'in:active'],
            'role' => ['sometimes', 'string', function (string $attribute, mixed $value, \Closure $fail) use ($organization) {
                $known = array_keys(OrganizationAccessService::PERMISSIONS);
                $custom = OrganizationRole::query()->where('organization_id', $organization->id)->where('name', $value)->exists();
                if (! in_array($value, $known, true) && ! $custom) {
                    $fail('The selected role is invalid.');
                }
            }],
        ]);

        $role = trim($validated['role'] ?? 'organization_member');
        $roleKey = mb_strtolower($role);
        $isDefaultRole = $roleKey === 'organization_member';
        $isReservedRole = OrganizationAccessService::isReservedRoleName($roleKey);
        if ($isReservedRole) {
            $role = $roleKey;
        }
        $canAssignRoles = $this->access->allows($actor, 'assign_roles');

        // Non-default/custom roles require assign_roles; reserved system roles retain only their existing owner workflows.
        if (! $isDefaultRole && ! $canAssignRoles) {
            return response()->json(['message' => 'Not authorized to assign this role.'], 403);
        }
        if ($roleKey === 'organization_owner' && mb_strtolower($actor->role) !== 'organization_owner') {
            return response()->json(['message' => 'Only the organization owner can assign owner.'], 403);
        }
        if ($roleKey === 'organization_admin' && mb_strtolower($actor->role) !== 'organization_owner') {
            return response()->json(['message' => 'Only the organization owner can assign administrator roles.'], 403);
        }
        if ($isReservedRole && ! in_array($roleKey, ['organization_member', 'organization_admin', 'organization_owner'], true)) {
            return response()->json(['message' => 'Reserved system roles cannot be assigned.'], 403);
        }

        // Never grant a custom/system role with permissions the caller does not hold.
        $targetPermissions = $this->access->permissionsFor($role, $organization->id);
        $heldPermissions = $this->access->permissionsFor($actor->role, $organization->id);
        if (array_diff($targetPermissions, $heldPermissions) !== []) {
            return response()->json(['message' => 'You cannot assign a role with permissions you do not hold.'], 403);
        }

        $user = User::query()->create([
            'name' => $validated['name'],
            'email' => strtolower($validated['email']),
            'password' => $validated['password'],
            'status' => 'active',
            'email_verified_at' => now(),
        ]);
        $organization->memberships()->create([
            'user_id' => $user->id,
            'role' => $role,
            'status' => 'active',
        ]);

        return response()->json(['message' => 'User created.', 'user' => [
            'id' => $user->id, 'name' => $user->name, 'email' => $user->email,
        ]], 201);
    }

    public function users(Request $request, Organization $organization)
    {
        $actor = $this->access->membership($request->user(), $organization);

        if (! $actor || ! $this->access->allows($actor, 'view_users')) {
            return response()->json(['message' => 'You are not authorized to view company users.'], 403);
        }

        return response()->json(
            $organization->memberships()
                ->with('user:id,name,email,status')
                ->orderBy('created_at')
                ->get()
                ->map(fn (OrganizationMembership $membership) => [
                    'id' => $membership->id,
                    'user_id' => $membership->user_id,
                    'name' => $membership->user->name,
                    'email' => $membership->user->email,
                    'role' => $membership->role,
                    'status' => $membership->user->status ?? 'active',
                    'membership_status' => $membership->status,
                    'joined_at' => $membership->created_at?->toISOString(),
                ])
        );
    }

    public function updateUser(Request $request, Organization $organization, User $user)
    {
        $actor = $this->access->membership($request->user(), $organization);
        if (! $actor || ! $this->access->allows($actor, 'manage_users')) {
            return response()->json(['message' => 'You are not authorized to manage company users.'], 403);
        }

        $membership = $organization->memberships()->where('user_id', $user->id)->where('status', 'active')->first();
        abort_unless($membership !== null && $membership->organization_id === $organization->id, 404, 'Active company membership not found.');

        // Organization administration cannot change global account fields; membership changes use updateMembership/revokeMembership.
        $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'required', 'email', 'max:255', 'unique:users,email,'.$user->id],
            'status' => ['sometimes', 'required', 'string', 'in:active,inactive'],
        ]);

        return response()->json(['message' => 'User updated.', 'user' => [
            'id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'status' => $user->status ?? 'active',
        ]]);
    }

    public function updateMembership(Request $request, Organization $organization, OrganizationMembership $membership)
    {
        $user = $request->user();
        // A cached guard user resolved from a *different* bearer token on a prior
        // request must never authorize this one; re-resolve from this token.
        // An explicitly bound user (no token on this request) is trusted as-is.
        if ($request->bearerToken()) {
            $cachedToken = $user?->currentAccessToken();
            $currentToken = PersonalAccessToken::findToken($request->bearerToken());
            if ($cachedToken instanceof PersonalAccessToken && $currentToken instanceof PersonalAccessToken && $cachedToken->id !== $currentToken->id) {
                app('auth')->forgetGuards();
                $user = $request->user();
            }
        }
        $actor = $this->access->membership($user, $organization);

        if (! $actor || ! $this->access->allows($actor, 'manage_users') || ! $this->access->allows($actor, 'assign_roles')) {
            return response()->json(['message' => 'You are not authorized to manage company users.'], 403);
        }

        if ($membership->organization_id !== $organization->id || $membership->status !== 'active') {
            return response()->json(['message' => 'Active company membership not found.'], 404);
        }

        $validated = $request->validate([
            'role' => ['required', 'string', function (string $attribute, mixed $value, \Closure $fail) use ($organization) {
                $known = array_keys(OrganizationAccessService::PERMISSIONS);
                $custom = OrganizationRole::query()->where('organization_id', $organization->id)->where('name', $value)->exists();
                if (! in_array($value, $known, true) && ! $custom) {
                    $fail('The selected role is invalid.');
                }
            }],
        ]);

        if ($membership->id === $actor->id && $validated['role'] !== $actor->role) {
            return response()->json(['message' => 'You cannot change your own company role.'], 403);
        }

        $role = $validated['role'];
        $isOwner = $actor->role === 'organization_owner';

        if ($role === 'organization_owner') {
            if (! $isOwner || $membership->role === 'organization_owner') {
                return response()->json(['message' => 'Only the current owner can transfer ownership to another member.'], 403);
            }

            DB::transaction(function () use ($organization, $membership, $actor): void {
                // Serialize ownership transfers and recheck all authorization/membership state under row locks.
                $lockedOrganization = Organization::query()->whereKey($organization->id)->lockForUpdate()->firstOrFail();
                $lockedActorMembership = OrganizationMembership::query()
                    ->whereKey($actor->id)
                    ->where('organization_id', $lockedOrganization->id)
                    ->where('status', 'active')
                    ->where('role', 'organization_owner')
                    ->lockForUpdate()
                    ->first();
                $lockedActorUser = User::query()->whereKey($actor->user_id)->lockForUpdate()->first();
                $lockedTarget = OrganizationMembership::query()
                    ->whereKey($membership->id)
                    ->where('organization_id', $lockedOrganization->id)
                    ->where('status', 'active')
                    ->lockForUpdate()
                    ->first();
                $lockedTargetUser = $lockedTarget !== null
                    ? User::query()->whereKey($lockedTarget->user_id)->lockForUpdate()->first()
                    : null;

                abort_unless(
                    $lockedActorMembership !== null
                        && $lockedActorUser !== null
                        && $lockedActorUser->isActive()
                        && $lockedTarget !== null
                        && $lockedTarget->id !== $lockedActorMembership->id
                        && $lockedTarget->role !== 'organization_owner'
                        && $lockedTargetUser !== null
                        && $lockedTargetUser->isActive(),
                    403,
                    'Active organization ownership cannot be transferred to this membership.',
                );

                // Lock the current owners as part of the serialized transfer.
                $lockedOrganization->memberships()
                    ->where('status', 'active')
                    ->where('role', 'organization_owner')
                    ->lockForUpdate()
                    ->get();

                $lockedOrganization->memberships()
                    ->where('status', 'active')
                    ->where('role', 'organization_owner')
                    ->whereHas('user', fn ($query) => $query->where('status', 'active'))
                    ->update(['role' => 'organization_admin']);
                $lockedTarget->update(['role' => 'organization_owner']);

                $activeOwnerExists = $lockedOrganization->memberships()
                    ->where('status', 'active')
                    ->where('role', 'organization_owner')
                    ->whereHas('user', fn ($query) => $query->where('status', 'active'))
                    ->exists();
                abort_unless($activeOwnerExists, 500, 'Organization would be left without an active owner.');
            });

            return response()->json(['message' => 'Company role updated.']);
        }

        if ($membership->role === 'organization_owner') {
            return response()->json(['message' => 'The organization owner role cannot be changed here.'], 403);
        }

        if (! $isOwner) {
            // non-owners cannot grant administrator roles
            if ($role === 'organization_admin') {
                return response()->json(['message' => 'Only the organization owner can assign administrator roles.'], 403);
            }
            // cannot grant permissions you do not hold yourself
            $targetPermissions = $this->access->permissionsFor($role, $organization->id);
            $heldPermissions = $this->access->permissionsFor($actor->role, $organization->id);
            if (array_diff($targetPermissions, $heldPermissions) !== []) {
                return response()->json(['message' => 'You cannot assign a role with permissions you do not hold.'], 403);
            }
        }

        $membership->update(['role' => $role]);

        return response()->json(['message' => 'Company role updated.']);
    }

    public function revokeMembership(Request $request, Organization $organization, OrganizationMembership $membership)
    {
        $actor = $this->access->membership($request->user(), $organization);

        if (! $actor || ! $this->access->allows($actor, 'manage_users')) {
            return response()->json(['message' => 'You are not authorized to manage company users.'], 403);
        }

        if ($membership->organization_id !== $organization->id || $membership->status !== 'active') {
            return response()->json(['message' => 'Active company membership not found.'], 404);
        }

        if ($membership->role === 'organization_owner') {
            return response()->json(['message' => 'The organization owner membership cannot be revoked here.'], 403);
        }

        if ($actor->role !== 'organization_owner' && $membership->role !== 'organization_member') {
            return response()->json(['message' => 'Administrators cannot revoke another administrator.'], 403);
        }

        $membership->update(['status' => 'revoked']);

        return response()->json(['message' => 'Company access revoked.']);
    }

    public function permissions(Request $request, Organization $organization)
    {
        $actor = $this->access->membership($request->user(), $organization);

        if (! $actor) {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        return response()->json([
            'current_role' => $actor->role,
            'current_permissions' => $this->access->permissionsFor($actor->role, $organization->id),
            'roles' => $this->access->allows($actor, 'assign_roles') ? $this->access->roleDefinitions($organization->id) : [],
            'permission_keys' => $this->access->permissionKeys(),
            'permission_modules' => $this->access->permissionModules(),
        ]);
    }

    public function updateSettings(Request $request, Organization $organization)
    {
        $actor = $this->access->membership($request->user(), $organization);

        if (! $actor || ! $this->access->allows($actor, 'manage_company_settings')) {
            return response()->json(['message' => 'Only the organization owner can manage company settings.'], 403);
        }

        $validated = $request->validate([
            'registration_policy' => ['sometimes', 'required', 'in:open,admin_approval,invite_only'],
            'announcements_enabled' => ['sometimes', 'boolean'],
            'notifications_enabled' => ['sometimes', 'boolean'],
        ]);

        $organization->fill(array_intersect_key($validated, ['registration_policy' => true]))->save();

        // Feature toggles stored in organizations.settings; disabling does not delete records.
        $settings = $organization->settings ?? [];
        if (array_key_exists('announcements_enabled', $validated)) {
            $settings['announcements_enabled'] = $validated['announcements_enabled'];
        }
        if (array_key_exists('notifications_enabled', $validated)) {
            $settings['notifications_enabled'] = $validated['notifications_enabled'];
        }
        $organization->settings = $settings;
        $organization->save();

        return response()->json([
            'message' => 'Company settings updated.',
            'registration_policy' => $organization->registration_policy,
            'announcements_enabled' => (bool) data_get($organization->settings, 'announcements_enabled', true),
            'notifications_enabled' => (bool) data_get($organization->settings, 'notifications_enabled', true),
        ]);
    }

    private function profileData(Organization $organization, OrganizationMembership $membership): array
    {
        return [
            'id' => $organization->id,
            'name' => $organization->name,
            'slug' => $organization->slug,
            'logo_url' => $organization->logo_url,
            'description' => $organization->description,
            'industry' => $organization->industry,
            'contact_email' => $organization->contact_email,
            'phone' => $organization->phone,
            'address' => $organization->address,
            'timezone' => $organization->timezone,
            'created_at' => $organization->created_at?->toISOString(),
            'status' => $organization->status,
            'registration_policy' => $organization->registration_policy,
            'role' => $membership->role,
        ];
    }
}
