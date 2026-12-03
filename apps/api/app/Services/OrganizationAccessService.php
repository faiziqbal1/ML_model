<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OrganizationRole;
use App\Models\User;

class OrganizationAccessService
{
    public const PERMISSIONS = [
        'organization_owner' => [
            'view_company_profile', 'edit_company_profile', 'view_users', 'invite_users', 'manage_users', 'assign_roles',
            'manage_company_settings', 'manage_projects', 'view_datasets', 'upload_datasets', 'delete_datasets', 'train_models', 'view_models',
            'run_predictions', 'view_prediction_history', 'manage_announcements', 'manage_notifications', 'view_reports', 'manage_reports',
        ],
        'organization_admin' => [
            'view_company_profile', 'edit_company_profile', 'view_users', 'invite_users', 'manage_users', 'assign_roles',
            'manage_projects', 'view_datasets', 'upload_datasets', 'delete_datasets', 'train_models', 'view_models', 'run_predictions',
            'view_prediction_history', 'manage_announcements', 'manage_notifications', 'view_reports', 'manage_reports',
        ],
        'organization_member' => [
            'view_company_profile', 'view_users', 'view_datasets', 'view_models', 'run_predictions', 'view_prediction_history', 'view_reports',
        ],
    ];

    public const PERMISSION_KEYS = [
        'view_company_profile', 'edit_company_profile', 'view_users', 'invite_users', 'manage_users', 'assign_roles',
        'manage_company_settings', 'manage_projects', 'view_datasets', 'upload_datasets', 'delete_datasets', 'train_models', 'view_models',
        'run_predictions', 'view_prediction_history', 'manage_announcements', 'manage_notifications', 'view_reports', 'manage_reports',
    ];

    public const RESERVED_ROLE_NAMES = ['organization_owner', 'organization_admin', 'organization_member'];

    /** Module/category grouping for the Roles & Permissions UI. */
    public const PERMISSION_MODULES = [
        'Company' => ['view_company_profile', 'edit_company_profile', 'manage_company_settings'],
        'Users & Roles' => ['view_users', 'invite_users', 'manage_users', 'assign_roles'],
        'Projects & Datasets' => ['manage_projects', 'view_datasets', 'upload_datasets', 'delete_datasets'],
        'Models & Training' => ['train_models', 'view_models'],
        'Predictions' => ['run_predictions', 'view_prediction_history'],
        'Announcements & Notifications' => ['manage_announcements', 'manage_notifications'],
        'Reports' => ['view_reports', 'manage_reports'],
    ];

    public function membership(User $user, Organization $organization): ?OrganizationMembership
    {
        if (! $user->isActive()) {
            return null;
        }

        return $organization->memberships()->where('user_id', $user->id)->where('status', 'active')->first();
    }

    public function allows(OrganizationMembership $membership, string $permission): bool
    {
        return in_array($permission, $this->permissionsFor($membership->role, $membership->organization_id), true);
    }

    public function permissionsFor(string $role, ?string $organizationId = null): array
    {
        $role = trim($role);

        // Organization-scoped custom roles take precedence and can never inherit built-in permissions.
        if ($organizationId !== null) {
            $custom = OrganizationRole::query()
                ->where('organization_id', $organizationId)
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($role)])
                ->first();
            if ($custom) {
                return array_values(array_intersect($custom->permissions ?? [], self::PERMISSION_KEYS));
            }
        }

        if (isset(self::PERMISSIONS[$role])) {
            return self::PERMISSIONS[$role];
        }

        return [];
    }

    public static function isReservedRoleName(string $role): bool
    {
        return in_array(mb_strtolower(trim($role)), self::RESERVED_ROLE_NAMES, true);
    }

    public function roleDefinitions(?string $organizationId = null): array
    {
        $system = [
            ['role' => 'organization_owner', 'permissions' => $this->permissionsFor('organization_owner'), 'is_system' => true],
            ['role' => 'organization_admin', 'permissions' => $this->permissionsFor('organization_admin'), 'is_system' => true],
            ['role' => 'organization_member', 'permissions' => $this->permissionsFor('organization_member'), 'is_system' => true],
        ];

        if ($organizationId !== null) {
            foreach (OrganizationRole::query()->where('organization_id', $organizationId)->orderBy('name')->get() as $r) {
                $system[] = ['role' => $r->name, 'permissions' => array_values(array_intersect($r->permissions ?? [], self::PERMISSION_KEYS)), 'is_system' => false, 'id' => $r->id];
            }
        }

        return $system;
    }

    public function permissionKeys(): array
    {
        return self::PERMISSION_KEYS;
    }

    public function permissionModules(): array
    {
        return self::PERMISSION_MODULES;
    }
}
