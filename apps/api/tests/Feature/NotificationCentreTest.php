<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\AppNotification;
use App\Models\Organization;
use App\Models\User;
use App\Services\NotificationService;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NotificationCentreTest extends TestCase
{
    use RefreshDatabase;

    private function org(string $name, string $slug): Organization
    {
        return Organization::create([
            'name' => $name, 'slug' => $slug, 'status' => 'active',
            'registration_policy' => 'open', 'trial_ends_at' => now()->addDays(14), 'settings' => [],
        ]);
    }

    private function member(Organization $org, string $role = 'organization_owner'): User
    {
        $user = User::factory()->create();
        $org->memberships()->create(['user_id' => $user->id, 'role' => $role, 'status' => 'active']);

        return $user;
    }

    public function test_unread_count_combines_notifications_and_announcements_without_double_counting(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        $org = $this->org('A', 'a');
        $user = $this->member($org);
        $token = $user->createToken('t')->plainTextToken;

        AppNotification::create([
            'organization_id' => $org->id, 'user_id' => $user->id, 'type' => 'system',
            'title' => 'Hello', 'message' => 'x', 'essential' => false, 'read_at' => null,
        ]);
        Announcement::create([
            'organization_id' => $org->id, 'author_id' => $user->id, 'title' => 'News',
            'body' => 'Body', 'status' => 'published', 'published_at' => now(),
        ]);

        $res = $this->withToken($token)->getJson("/api/organizations/{$org->id}/notifications/centre")->assertOk();
        $res->assertJsonPath('unread_notifications', 1);
        $res->assertJsonPath('unread_announcements', 1);
        // no announcement-derived notification exists; count is 1 + 1, not double-counted
        $res->assertJsonPath('unread_count', 2);
        $this->assertCount(1, $res->json('notifications.data'));
        $this->assertCount(1, $res->json('announcements.data'));
    }

    public function test_inactive_notifications_are_hidden_and_activation_requires_permission(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        $org = $this->org('A', 'a');
        $owner = $this->member($org);
        $member = $this->member($org, 'organization_member');
        $notification = AppNotification::create(['organization_id' => $org->id, 'user_id' => $member->id, 'type' => 'system', 'title' => 'Inactive', 'message' => 'x', 'essential' => false, 'active' => false]);
        $ownerToken = $owner->createToken('t')->plainTextToken;
        $memberToken = $member->createToken('t')->plainTextToken;

        $member->notifications = null;
        $this->withToken($memberToken)->getJson("/api/organizations/{$org->id}/notifications/centre")->assertOk()->assertJsonCount(0, 'notifications.data')->assertJsonPath('unread_notifications', 0);
        $this->withToken($memberToken)->getJson("/api/organizations/{$org->id}/notifications/unread-count")->assertOk()->assertJsonPath('unread_count', 0);
        $this->withToken($memberToken)->patchJson("/api/organizations/{$org->id}/notifications/{$notification->id}", ['active' => true])->assertForbidden();
        $this->assertFalse($notification->fresh()->active);

        app('auth')->forgetGuards();
        $this->withToken($ownerToken)->getJson("/api/organizations/{$org->id}/notifications")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.active', false);
        app('auth')->forgetGuards();
        $this->withToken($ownerToken)->patchJson("/api/organizations/{$org->id}/notifications/{$notification->id}", ['active' => true])->assertOk()->assertJsonPath('notification.active', true);
        app('auth')->forgetGuards();
        $this->withToken($memberToken)->getJson("/api/organizations/{$org->id}/notifications/centre")->assertOk()->assertJsonCount(1, 'notifications.data');
    }

    public function test_read_state_is_per_user_and_mark_all_read_is_scoped(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        $org = $this->org('A', 'a');
        $userA = $this->member($org);
        $userB = $this->member($org, 'organization_member');

        $notification = AppNotification::create([
            'organization_id' => $org->id, 'user_id' => $userA->id, 'type' => 'system',
            'title' => 'Hello', 'message' => null, 'essential' => false,
        ]);

        $announcement = Announcement::create([
            'organization_id' => $org->id, 'author_id' => $userA->id, 'title' => 'News',
            'body' => 'Body', 'status' => 'published', 'published_at' => now(),
        ]);

        $tokenA = $userA->createToken('t')->plainTextToken;
        $tokenB = $userB->createToken('t')->plainTextToken;

        // A marks its notification read; B unaffected (B has no such notification).
        $this->withToken($tokenA)->postJson("/api/organizations/{$org->id}/notifications/{$notification->id}/read")->assertOk();
        $this->assertNotNull($notification->fresh()->read_at);
        $this->withToken($tokenB)->getJson("/api/organizations/{$org->id}/notifications/unread-count")->assertJsonPath('unread_count', 1);

        // A marks announcement read; B still sees it unread.
        $this->withToken($tokenA)->postJson("/api/organizations/{$org->id}/announcements/{$announcement->id}/read")->assertOk();
        $this->withToken($tokenA)->getJson("/api/organizations/{$org->id}/notifications/unread-count")->assertJsonPath('unread_count', 0);
        app('auth')->forgetGuards();
        $this->withToken($tokenB)->getJson("/api/organizations/{$org->id}/notifications/unread-count")->assertJsonPath('unread_count', 1);

        // Mark all read affects only current user.
        $this->withToken($tokenB)->postJson("/api/organizations/{$org->id}/announcements/read-all")->assertOk();
        $this->withToken($tokenB)->postJson("/api/organizations/{$org->id}/notifications/read-all")->assertOk();
        $this->withToken($tokenB)->getJson("/api/organizations/{$org->id}/notifications/unread-count")->assertJsonPath('unread_count', 0);
        $this->withToken($tokenA)->getJson("/api/organizations/{$org->id}/notifications/unread-count")->assertJsonPath('unread_count', 0);
    }

    public function test_announcement_management_requires_permission_and_scopes_to_org(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        $orgA = $this->org('A', 'a');
        $orgB = $this->org('B', 'b');
        $adminA = $this->member($orgA, 'organization_admin');
        $memberA = $this->member($orgA, 'organization_member');
        $adminB = $this->member($orgB, 'organization_admin');

        $tokenAdminA = $adminA->createToken('t')->plainTextToken;
        $tokenMemberA = $memberA->createToken('t')->plainTextToken;

        // restricted member cannot manage announcements
        $this->withToken($tokenMemberA)->postJson("/api/organizations/{$orgA->id}/announcements", ['title' => 'x', 'body' => 'y'])->assertForbidden();

        app('auth')->forgetGuards();
        // admin can create; mass-assignment of org/status is ignored
        $created = $this->withToken($tokenAdminA)->postJson("/api/organizations/{$orgA->id}/announcements", [
            'title' => 'Hello', 'body' => 'World', 'organization_id' => $orgB->id, 'status' => 'published', 'author_id' => $adminB->id,
        ])->assertCreated();
        $announcementId = $created->json('id');
        $this->assertDatabaseHas('announcements', ['id' => $announcementId, 'organization_id' => $orgA->id, 'status' => 'draft']);

        // cross-tenant: admin of B cannot touch A's announcement
        app('auth')->forgetGuards();
        $this->withToken($adminB->createToken('t')->plainTextToken)
            ->postJson("/api/organizations/{$orgB->id}/announcements/{$announcementId}/publish")->assertNotFound();
        app('auth')->forgetGuards();

        // publish then deactivate; record not deleted
        $this->withToken($tokenAdminA)->postJson("/api/organizations/{$orgA->id}/announcements/{$announcementId}/publish")->assertOk()->assertJsonPath('status', 'published');
        $this->withToken($tokenAdminA)->postJson("/api/organizations/{$orgA->id}/announcements/{$announcementId}/deactivate")->assertOk()->assertJsonPath('status', 'deactivated');
        $this->assertDatabaseHas('announcements', ['id' => $announcementId, 'organization_id' => $orgA->id]);
    }

    public function test_company_level_feature_toggles_enforced_and_essential_notifications_always_delivered(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        $org = $this->org('A', 'a');
        $owner = $this->member($org);
        $member = $this->member($org, 'organization_member');
        $token = $owner->createToken('t')->plainTextToken;
        $notifications = app(NotificationService::class);

        // member cannot change company settings
        $this->withToken($member->createToken('t')->plainTextToken)
            ->patchJson("/api/organizations/{$org->id}/settings", ['notifications_enabled' => false])->assertForbidden();

        app('auth')->forgetGuards();
        // owner disables notifications + announcements independently
        $this->withToken($token)->patchJson("/api/organizations/{$org->id}/settings", [
            'notifications_enabled' => false, 'announcements_enabled' => false,
        ])->assertOk()->assertJsonPath('notifications_enabled', false)->assertJsonPath('announcements_enabled', false);

        $org->refresh();

        // non-essential notification suppressed; essential security notification still delivered
        $this->assertNull($notifications->notify($owner, $org, 'system', 'Hi', null, null, null, false));
        $essential = $notifications->notify($owner, $org, 'security', 'Security alert', null, null, null, true);
        $this->assertNotNull($essential);
        $this->assertDatabaseCount('app_notifications', 1);

        // announcements disabled -> cannot publish; existing records not deleted
        Announcement::create(['organization_id' => $org->id, 'author_id' => $owner->id, 'title' => 't', 'body' => 'b', 'status' => 'published', 'published_at' => now()]);
        $this->withToken($token)->postJson("/api/organizations/{$org->id}/announcements", ['title' => 'x', 'body' => 'y'])->assertStatus(422);
        $this->assertDatabaseCount('announcements', 1);

        // centre hides announcements when disabled; unread announcements = 0
        $res = $this->withToken($token)->getJson("/api/organizations/{$org->id}/notifications/centre")->assertOk();
        $res->assertJsonPath('unread_announcements', 0);
        $this->assertCount(0, $res->json('announcements.data'));
    }

    public function test_duplicate_event_key_prevents_duplicate_delivery_and_cross_tenant_notification_access(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        $orgA = $this->org('A', 'a');
        $orgB = $this->org('B', 'b');
        $userA = $this->member($orgA);
        $notifications = app(NotificationService::class);

        $n1 = $notifications->notify($userA, $orgA, 'system', 'X', null, null, 'event-1');
        $n2 = $notifications->notify($userA, $orgA, 'system', 'X', null, null, 'event-1');
        $this->assertNotNull($n1);
        $this->assertSame($n1->id, $n2->id);
        $this->assertDatabaseCount('app_notifications', 1);

        // cannot mark read another org's notification
        $foreign = AppNotification::create([
            'organization_id' => $orgB->id, 'user_id' => $userA->id, 'type' => 'system', 'title' => 'B', 'message' => null, 'essential' => false,
        ]);
        $this->withToken($userA->createToken('t')->plainTextToken)
            ->postJson("/api/organizations/{$orgA->id}/notifications/{$foreign->id}/read")->assertNotFound();
    }

    public function test_notification_creation_requires_manage_notifications_and_org_membership(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        $orgA = $this->org('A', 'a');
        $orgB = $this->org('B', 'b');
        $admin = $this->member($orgA, 'organization_admin');
        $member = $this->member($orgA, 'organization_member');
        $recipient = $this->member($orgA, 'organization_member');
        $outsider = $this->member($orgB, 'organization_admin');

        // restricted member cannot create notifications
        app('auth')->forgetGuards();
        $this->withToken($member->createToken('t')->plainTextToken)
            ->postJson("/api/organizations/{$orgA->id}/notifications", ['user_id' => $recipient->id, 'title' => 'x'])->assertForbidden();

        // admin can create; org is server-side; cannot notify a non-member; cannot spoof across orgs
        app('auth')->forgetGuards();
        $adminToken = $admin->createToken('t')->plainTextToken;
        $this->withToken($adminToken)->postJson("/api/organizations/{$orgA->id}/notifications", [
            'user_id' => $recipient->id, 'title' => 'Hi', 'organization_id' => $orgB->id,
        ])->assertCreated();
        $this->assertDatabaseHas('app_notifications', ['organization_id' => $orgA->id, 'user_id' => $recipient->id, 'title' => 'Hi']);
        $this->withToken($adminToken)->postJson("/api/organizations/{$orgA->id}/notifications", ['user_id' => $outsider->id, 'title' => 'x'])->assertStatus(422);

        // cross-tenant: admin of B cannot create in A
        app('auth')->forgetGuards();
        $this->withToken($outsider->createToken('t')->plainTextToken)
            ->postJson("/api/organizations/{$orgA->id}/notifications", ['user_id' => $recipient->id, 'title' => 'x'])->assertForbidden();
    }
}
