<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_cannot_read_or_follow_another_users_notification(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $notification = Notification::create([
            'user_id' => $owner->id,
            'title' => 'Organization Invitation',
            'message' => 'Secret invite link',
            'is_read' => false,
            'link' => route('organization-invitations.show', 'secret-token-123'),
        ]);

        $this->actingAs($otherUser)
            ->post(route('notifications.read', $notification->id))
            ->assertForbidden();

        $this->assertDatabaseHas('notifications', [
            'id' => $notification->id,
            'is_read' => false,
        ]);
    }

    public function test_owner_can_mark_notification_read_and_follow_internal_link(): void
    {
        $owner = User::factory()->create();
        $link = route('organizations.index');
        $notification = Notification::create([
            'user_id' => $owner->id,
            'title' => 'Workspace Update',
            'message' => 'Check your organizations.',
            'is_read' => false,
            'link' => $link,
        ]);

        $this->actingAs($owner)
            ->post(route('notifications.read', $notification->id))
            ->assertRedirect($link);

        $this->assertDatabaseHas('notifications', [
            'id' => $notification->id,
            'is_read' => true,
        ]);
    }

    public function test_owner_can_mark_all_notifications_read(): void
    {
        $owner = User::factory()->create();
        Notification::create([
            'user_id' => $owner->id,
            'title' => 'First',
            'message' => 'Message 1',
            'is_read' => false,
        ]);
        Notification::create([
            'user_id' => $owner->id,
            'title' => 'Second',
            'message' => 'Message 2',
            'is_read' => false,
        ]);

        $this->actingAs($owner)
            ->from(route('notifications.index'))
            ->post(route('notifications.read-all'))
            ->assertRedirect(route('notifications.index'))
            ->assertSessionHas('success');

        $this->assertSame(0, Notification::where('user_id', $owner->id)->where('is_read', false)->count());
    }
}
