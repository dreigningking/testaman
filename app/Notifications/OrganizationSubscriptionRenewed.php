<?php

namespace App\Notifications;

use App\Models\OrganizationSubscription;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class OrganizationSubscriptionRenewed extends Notification implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public OrganizationSubscription $subscription) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $organization = $this->subscription->organization;
        $periodEnd = $this->subscription->current_period_end?->toFormattedDateString();

        return (new MailMessage)
            ->subject("{$organization->name} subscription renewed")
            ->greeting("Hello {$notifiable->name},")
            ->line("The {$this->subscription->plan->name} subscription for {$organization->name} has been renewed.")
            ->line($periodEnd
                ? "Your organization's access is active through {$periodEnd}."
                : 'Your organization’s subscription is active.')
            ->action(
                'View subscription',
                route('organizations.subscription.show', $organization->id),
            );
    }
}
