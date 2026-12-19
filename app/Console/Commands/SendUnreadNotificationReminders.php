<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\UnreadNotificationsReminder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Throwable;

#[Signature('app:send-unread-notification-reminders')]
#[Description('Email users a reminder about their unread notifications')]
class SendUnreadNotificationReminders extends Command
{
    public function handle(): int
    {
        User::query()
            ->whereNotNull('email_verified_at')
            ->whereHas('notifications', fn (Builder $query) => $query->where('is_read', false))
            ->with(['notifications' => fn (HasMany $query) => $query
                ->where('is_read', false)
                ->orderBy('id')
                ->select(['id', 'user_id'])])
            ->chunkById(100, function (Collection $users): void {
                foreach ($users as $user) {
                    $unreadNotificationIds = $user->notifications->pluck('id')->all();
                    if ($unreadNotificationIds === []) {
                        continue;
                    }

                    $fingerprint = hash('sha256', implode(',', $unreadNotificationIds));
                    $now = now();

                    $claimed = DB::table('notification_email_digests')->insertOrIgnore([
                        'user_id' => $user->id,
                        'fingerprint' => $fingerprint,
                        'sent_at' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    if ($claimed !== 1) {
                        continue;
                    }

                    try {
                        $user->notify(new UnreadNotificationsReminder(count($unreadNotificationIds)));
                    } catch (Throwable $exception) {
                        DB::table('notification_email_digests')
                            ->where('user_id', $user->id)
                            ->where('fingerprint', $fingerprint)
                            ->delete();

                        throw $exception;
                    }

                    DB::table('notification_email_digests')
                        ->where('user_id', $user->id)
                        ->where('fingerprint', $fingerprint)
                        ->update([
                            'sent_at' => now(),
                            'updated_at' => now(),
                        ]);
                }
            });

        return self::SUCCESS;
    }
}
