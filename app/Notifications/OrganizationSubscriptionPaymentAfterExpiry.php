<?php

namespace App\Notifications;

use App\Models\OrganizationSubscription;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class OrganizationSubscriptionPaymentAfterExpiry extends Notification implements ShouldQueue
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

        return (new MailMessage)
            ->subject("Payment confirmed after {$organization->name} subscription expiry")
            ->greeting("Hello {$notifiable->name},")
            ->line("A payment for {$organization->name} was confirmed after the billing period ended, so the subscription was not activated.")
            ->line('Please contact support to review the charge. Access remains subject to the organization’s current plan.')
            ->action(
                'Manage subscription',
                route('organizations.subscription.show', $organization->id),
            );
    }
}
