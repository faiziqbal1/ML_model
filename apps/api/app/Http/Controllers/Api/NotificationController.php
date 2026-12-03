<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\AppNotification;
use App\Models\Organization;
use App\Services\NotificationService;
use App\Services\OrganizationAccessService;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function __construct(private readonly OrganizationAccessService $access) {}

    /** Unified notification centre: system notifications + company announcements + unread count. */
    public function centre(Request $request, Organization $organization)
    {
        $this->authorizeOrganization($request, $organization);

        $userId = $request->user()->id;
        $type = $request->query('type'); // all | notifications | announcements
        $perPage = min((int) $request->query('per_page', 15), 50);

        $notifications = AppNotification::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $userId)
            ->where('active', true)
            ->orderByDesc('created_at')
            ->paginate($perPage, ['*'], 'notifications_page')
            ->through(fn (AppNotification $n) => $this->notificationPayload($n));

        $announcementsQuery = Announcement::query()
            ->where('organization_id', $organization->id)
            ->where('status', 'published')
            ->orderByDesc('published_at');

        if (! $this->announcementsEnabled($organization)) {
            $announcementsQuery->whereRaw('1 = 0');
        }

        $announcements = $announcementsQuery
            ->paginate($perPage, ['*'], 'announcements_page')
            ->through(fn (Announcement $a) => $this->announcementPayload($a, $userId));

        $unreadNotifications = AppNotification::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $userId)
            ->where('active', true)
            ->whereNull('read_at')
            ->count();

        $unreadAnnouncements = $this->announcementsEnabled($organization)
            ? Announcement::query()
                ->where('organization_id', $organization->id)
                ->where('status', 'published')
                ->whereDoesntHave('reads', fn ($q) => $q->where('user_id', $userId))
                ->count()
            : 0;

        return response()->json([
            'notifications' => $notifications,
            'announcements' => $announcements,
            'unread_notifications' => $unreadNotifications,
            'unread_announcements' => $unreadAnnouncements,
            // No announcement-derived notification is created, so nothing is double-counted.
            'unread_count' => $unreadNotifications + $unreadAnnouncements,
            'filter' => $type ?? 'all',
        ]);
    }

    public function unreadCount(Request $request, Organization $organization)
    {
        $this->authorizeOrganization($request, $organization);
        $userId = $request->user()->id;

        $unreadNotifications = AppNotification::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $userId)
            ->where('active', true)
            ->whereNull('read_at')
            ->count();

        $unreadAnnouncements = $this->announcementsEnabled($organization)
            ? Announcement::query()
                ->where('organization_id', $organization->id)
                ->where('status', 'published')
                ->whereDoesntHave('reads', fn ($q) => $q->where('user_id', $userId))
                ->count()
            : 0;

        return response()->json(['unread_count' => $unreadNotifications + $unreadAnnouncements]);
    }

    public function index(Request $request, Organization $organization)
    {
        $membership = $this->access->membership($request->user(), $organization);
        abort_unless($membership !== null && $this->access->allows($membership, 'manage_notifications'), 403, 'Access denied.');

        $notifications = AppNotification::query()
            ->where('organization_id', $organization->id)
            ->orderByDesc('created_at')
            ->paginate(min((int) $request->query('per_page', 50), 100))
            ->through(fn (AppNotification $n) => $this->notificationPayload($n));

        return response()->json($notifications);
    }

    public function store(Request $request, Organization $organization)
    {
        $membership = $this->access->membership($request->user(), $organization);
        abort_unless($membership !== null && $this->access->allows($membership, 'manage_notifications'), 403, 'Access denied.');

        $validated = $request->validate([
            'user_id' => ['sometimes', 'integer'],
            'type' => ['sometimes', 'string', 'max:50'],
            'title' => ['required', 'string', 'max:255'],
            'message' => ['nullable', 'string', 'max:5000'],
            'data' => ['nullable', 'array'],
            'event_key' => ['nullable', 'string', 'max:255'],
            'essential' => ['sometimes', 'boolean'],
            'active' => ['sometimes', 'boolean'],
        ]);

        // recipient must be an active member of THIS organization; default is the actor; org is server-side
        $recipient = $organization->memberships()
            ->where('status', 'active')
            ->where('user_id', $validated['user_id'] ?? $request->user()->id)
            ->first();
        abort_unless($recipient !== null && $recipient->user->isActive(), 422, 'Recipient is not an active member of this organization.');

        $notification = app(NotificationService::class)->notify(
            $recipient->user,
            $organization,
            $validated['type'] ?? 'system',
            $validated['title'],
            $validated['message'] ?? null,
            $validated['data'] ?? null,
            $validated['event_key'] ?? null,
            (bool) ($validated['essential'] ?? false),
        );

        if ($notification && array_key_exists('active', $validated)) {
            $notification->update(['active' => (bool) $validated['active']]);
        }

        return response()->json(['notification' => $notification ? $this->notificationPayload($notification->fresh()) : null], 201);
    }

    public function update(Request $request, Organization $organization, string $notificationId)
    {
        $membership = $this->access->membership($request->user(), $organization);
        abort_unless($membership !== null && $this->access->allows($membership, 'manage_notifications'), 403, 'Access denied.');

        $notification = AppNotification::query()->where('organization_id', $organization->id)->findOrFail($notificationId);

        $validated = $request->validate([
            'type' => ['sometimes', 'string', 'max:50'],
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'message' => ['nullable', 'string', 'max:5000'],
            'essential' => ['sometimes', 'boolean'],
            'active' => ['sometimes', 'boolean'],
        ]);

        $notification->update($validated);

        return response()->json(['notification' => $this->notificationPayload($notification->fresh())]);
    }

    public function markRead(Request $request, Organization $organization, string $notificationId)
    {
        $this->authorizeOrganization($request, $organization);

        $notification = AppNotification::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $request->user()->id) // per-user only
            ->where('active', true)
            ->findOrFail($notificationId);

        if ($notification->read_at === null) {
            $notification->update(['read_at' => now()]);
        }

        return response()->json(['message' => 'Marked as read.', 'notification' => $this->notificationPayload($notification->fresh())]);
    }

    public function markAllRead(Request $request, Organization $organization)
    {
        $this->authorizeOrganization($request, $organization);

        AppNotification::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $request->user()->id)
            ->where('active', true)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['message' => 'All notifications marked as read.']);
    }

    private function notificationPayload(AppNotification $n): array
    {
        return [
            'id' => $n->id,
            'kind' => 'notification',
            'user_id' => $n->user_id,
            'type' => $n->type,
            'title' => $n->title,
            'message' => $n->message,
            'data' => $n->data,
            'essential' => $n->essential,
            'active' => (bool) $n->active,
            'read' => $n->read_at !== null,
            'read_at' => $n->read_at?->toISOString(),
            'created_at' => $n->created_at?->toISOString(),
        ];
    }

    private function announcementPayload(Announcement $a, int $userId): array
    {
        return [
            'id' => $a->id,
            'kind' => 'announcement',
            'title' => $a->title,
            'body' => $a->body,
            'status' => $a->status,
            'published_at' => $a->published_at?->toISOString(),
            'read' => $a->reads()->where('user_id', $userId)->exists(),
            'created_at' => $a->created_at?->toISOString(),
        ];
    }

    private function announcementsEnabled(Organization $organization): bool
    {
        return (bool) data_get($organization->settings ?? [], 'announcements_enabled', true);
    }

    private function authorizeOrganization(Request $request, Organization $organization): void
    {
        $membership = $this->access->membership($request->user(), $organization);
        abort_unless($membership !== null, 403, 'Access denied.');
    }
}
