<?php

namespace App\Notifications;

use App\Models\OrganizationSubscription;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class OrganizationSubscriptionExpiring extends Notification implements ShouldQueue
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
        $message = (new MailMessage)
            ->subject("{$organization->name} subscription expires in 3 days")
            ->greeting("Hello {$notifiable->name},")
            ->line("The {$this->subscription->plan->name} subscription for {$organization->name} expires in 3 days.");

        if ($this->subscription->auto_renew
            && is_string($this->subscription->provider_authorization_code)
            && $this->subscription->provider_authorization_code !== '') {
            $message->line('Automatic renewal is enabled. The first charge attempt is scheduled 24 hours before expiry, with retries every four hours after a confirmed failure. No charge is initiated at or after expiry. Please keep your payment account funded.');
        } elseif ($this->subscription->auto_renew_consent_at !== null && ! $this->subscription->auto_renew) {
            $message->line('You requested automatic renewal, but the payment provider did not return a verified reusable payment credential. No automatic charge is scheduled; renew manually before the subscription expires to keep access.');
        } else {
            $message->line('Automatic renewal is off. Renew the subscription before it expires to keep access.');
        }

        return $message->action(
            'Manage subscription',
            route('organizations.subscription.show', $organization->id),
        );
    }
}
