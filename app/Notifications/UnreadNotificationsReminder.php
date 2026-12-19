<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class UnreadNotificationsReminder extends Notification
{
    public function __construct(public int $unreadCount) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('You have unread updates on Testaman')
            ->greeting("Hello {$notifiable->name},")
            ->line("You have {$this->unreadCount} unread notification(s) on Testaman.")
            ->action('View notifications', route('notifications.index'));
    }
}
