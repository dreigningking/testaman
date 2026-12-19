<?php

namespace Tests\Feature\Console;

use App\Models\Notification as NotificationRecord;
use App\Models\User;
use App\Notifications\UnreadNotificationsReminder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class SendUnreadNotificationRemindersTest extends TestCase
{
    use RefreshDatabase;

    public function test_sends_reminders_only_to_verified_users_with_unread_notifications(): void
    {
        $user = User::factory()->create();
        $user->notifications()->create([
            'title' => 'Unread update',
            'message' => 'Please read this.',
        ]);
        NotificationRecord::create([
            'user_id' => $user->id,
            'title' => 'Read update',
            'message' => 'This was read.',
            'is_read' => true,
        ]);

        $readOnlyUser = User::factory()->create();
        $readOnlyUser->notifications()->create([
            'title' => 'Read update',
            'message' => 'This was read.',
            'is_read' => true,
        ]);

        $unverifiedUser = User::factory()->unverified()->create();
        $unverifiedUser->notifications()->create([
            'title' => 'Unread update',
            'message' => 'Please read this.',
        ]);

        Notification::fake([UnreadNotificationsReminder::class]);
        Artisan::call('app:send-unread-notification-reminders');

        Notification::assertSentTo(
            $user,
            UnreadNotificationsReminder::class,
            fn (UnreadNotificationsReminder $reminder): bool => $reminder->unreadCount === 1,
        );
        Notification::assertNotSentTo(
            [$unverifiedUser, $readOnlyUser],
            UnreadNotificationsReminder::class,
        );
        $this->assertDatabaseCount('notification_email_digests', 1);
    }

    public function test_does_not_send_the_same_unread_notification_set_more_than_once(): void
    {
        $user = User::factory()->create();
        $user->notifications()->createMany([
            ['title' => 'First', 'message' => 'First unread update.'],
            ['title' => 'Second', 'message' => 'Second unread update.'],
        ]);

        Notification::fake([UnreadNotificationsReminder::class]);

        Artisan::call('app:send-unread-notification-reminders');
        Artisan::call('app:send-unread-notification-reminders');

        Notification::assertSentToTimes($user, UnreadNotificationsReminder::class, 1);
        $this->assertDatabaseCount('notification_email_digests', 1);
    }

    public function test_sends_a_new_reminder_when_the_unread_notification_set_changes(): void
    {
        $user = User::factory()->create();
        $user->notifications()->create([
            'title' => 'First',
            'message' => 'First unread update.',
        ]);

        Notification::fake([UnreadNotificationsReminder::class]);
        Artisan::call('app:send-unread-notification-reminders');

        $user->notifications()->create([
            'title' => 'Second',
            'message' => 'Second unread update.',
        ]);

        Artisan::call('app:send-unread-notification-reminders');

        Notification::assertSentToTimes($user, UnreadNotificationsReminder::class, 2);
        $this->assertDatabaseCount('notification_email_digests', 2);
    }
}
