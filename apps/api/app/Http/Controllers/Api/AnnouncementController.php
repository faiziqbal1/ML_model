<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\AnnouncementRead;
use App\Models\Organization;
use App\Services\OrganizationAccessService;
use Illuminate\Http\Request;

class AnnouncementController extends Controller
{
    public function __construct(private readonly OrganizationAccessService $access) {}

    public function index(Request $request, Organization $organization)
    {
        $this->authorizeOrganization($request, $organization, 'manage_announcements');
        $perPage = min((int) $request->query('per_page', 15), 50);
        $userId = $request->user()->id;

        $announcements = Announcement::query()
            ->where('organization_id', $organization->id)
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (Announcement $a) => $this->payload($a, $userId));

        return response()->json($announcements);
    }

    public function store(Request $request, Organization $organization)
    {
        $this->authorizeOrganization($request, $organization, 'manage_announcements');
        abort_unless($this->announcementsEnabled($organization), 422, 'Announcements are disabled for this organization.');

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:10000'],
        ]);

        // Audience is org-wide only; clients cannot set organization_id or audience.
        $announcement = Announcement::query()->create([
            'organization_id' => $organization->id, // server-side, not client-supplied
            'author_id' => $request->user()->id,
            'title' => $validated['title'],
            'body' => $validated['body'],
            'status' => 'draft',
        ]);

        return response()->json($this->payload($announcement->fresh(), $request->user()->id), 201);
    }

    public function update(Request $request, Organization $organization, string $announcementId)
    {
        $this->authorizeOrganization($request, $organization, 'manage_announcements');
        $announcement = $this->findScoped($organization, $announcementId);

        $validated = $request->validate([
            'title' => ['sometimes', 'string', 'max:255'],
            'body' => ['sometimes', 'string', 'max:10000'],
        ]);

        $announcement->update($validated); // only title/body mass-assignable; no org/status change here

        return response()->json($this->payload($announcement->fresh(), $request->user()->id));
    }

    public function publish(Request $request, Organization $organization, string $announcementId)
    {
        $this->authorizeOrganization($request, $organization, 'manage_announcements');
        abort_unless($this->announcementsEnabled($organization), 422, 'Announcements are disabled for this organization.');
        $announcement = $this->findScoped($organization, $announcementId);

        $announcement->update(['status' => 'published', 'published_at' => $announcement->published_at ?? now()]);

        // No separate notification row is created for the announcement itself.
        return response()->json($this->payload($announcement->fresh(), $request->user()->id));
    }

    public function deactivate(Request $request, Organization $organization, string $announcementId)
    {
        $this->authorizeOrganization($request, $organization, 'manage_announcements');
        $announcement = $this->findScoped($organization, $announcementId);
        $announcement->update(['status' => 'deactivated']);

        // Records are not deleted when disabled.
        return response()->json($this->payload($announcement->fresh(), $request->user()->id));
    }

    public function markRead(Request $request, Organization $organization, string $announcementId)
    {
        $this->authorizeOrganization($request, $organization);
        $announcement = Announcement::query()
            ->where('organization_id', $organization->id)
            ->where('status', 'published')
            ->findOrFail($announcementId);

        AnnouncementRead::query()->updateOrCreate(
            ['announcement_id' => $announcement->id, 'user_id' => $request->user()->id],
            ['read_at' => now()],
        );

        return response()->json(['message' => 'Marked as read.']);
    }

    public function markAllRead(Request $request, Organization $organization)
    {
        $this->authorizeOrganization($request, $organization);
        $userId = $request->user()->id;

        $announcements = Announcement::query()
            ->where('organization_id', $organization->id)
            ->where('status', 'published')
            ->get();

        foreach ($announcements as $announcement) {
            AnnouncementRead::query()->updateOrCreate(
                ['announcement_id' => $announcement->id, 'user_id' => $userId],
                ['read_at' => now()],
            );
        }

        return response()->json(['message' => 'All announcements marked as read.']);
    }

    private function payload(Announcement $a, int $userId): array
    {
        return [
            'id' => $a->id,
            'kind' => 'announcement',
            'title' => $a->title,
            'body' => $a->body,
            'status' => $a->status,
            'author_id' => $a->author_id,
            'published_at' => $a->published_at?->toISOString(),
            'read' => $a->reads()->where('user_id', $userId)->exists(),
            'created_at' => $a->created_at?->toISOString(),
            'updated_at' => $a->updated_at?->toISOString(),
        ];
    }

    private function findScoped(Organization $organization, string $announcementId): Announcement
    {
        return Announcement::query()
            ->where('organization_id', $organization->id)
            ->findOrFail($announcementId);
    }

    private function announcementsEnabled(Organization $organization): bool
    {
        return (bool) data_get($organization->settings ?? [], 'announcements_enabled', true);
    }

    private function authorizeOrganization(Request $request, Organization $organization, ?string $permission = null): void
    {
        $membership = $this->access->membership($request->user(), $organization);
        abort_unless(
            $membership !== null && ($permission === null || $this->access->allows($membership, $permission)),
            403,
            'Access denied.',
        );
    }
}
