<?php

namespace App\Services;

use App\Models\AppNotification;
use App\Models\Organization;
use App\Models\User;

class NotificationService
{
    /**
     * Create a per-user notification. Returns null when disabled.
     * `essential` system/security notifications are always delivered.
     * `event_key` de-duplicates the same event for the same user.
     */
    public function notify(
        User $user,
        Organization $organization,
        string $type,
        string $title,
        ?string $message = null,
        ?array $data = null,
        ?string $eventKey = null,
        bool $essential = false,
    ): ?AppNotification {
        if (! $essential && ! $this->notificationsEnabled($organization)) {
            return null;
        }

        if ($eventKey !== null) {
            $existing = AppNotification::query()
                ->where('user_id', $user->id)
                ->where('organization_id', $organization->id)
                ->where('event_key', $eventKey)
                ->first();

            if ($existing) {
                return $existing; // prevent duplicate delivery of the same event
            }
        }

        return AppNotification::query()->create([
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'type' => $type,
            'title' => $title,
            'message' => $message,
            'data' => $data,
            'event_key' => $eventKey,
            'essential' => $essential,
        ]);
    }

    public function notificationsEnabled(Organization $organization): bool
    {
        return (bool) data_get($organization->settings ?? [], 'notifications_enabled', true);
    }

    public function announcementsEnabled(Organization $organization): bool
    {
        return (bool) data_get($organization->settings ?? [], 'announcements_enabled', true);
    }
}
