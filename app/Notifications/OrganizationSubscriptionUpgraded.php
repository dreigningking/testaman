<?php

namespace App\Notifications;

use App\Models\OrganizationSubscription;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class OrganizationSubscriptionUpgraded extends Notification implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public OrganizationSubscription $subscription,
        public string $previousPlanName,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $organization = $this->subscription->organization;
        $message = (new MailMessage)
            ->subject("{$organization->name} subscription upgraded")
            ->greeting("Hello {$notifiable->name},")
            ->line("The {$organization->name} subscription has been upgraded from {$this->previousPlanName} to {$this->subscription->plan->name}.");

        if ($this->subscription->current_period_end) {
            $message->line('The current billing period still ends on '.$this->subscription->current_period_end->toFormattedDateString().'.');
        }

        return $message->action(
            'Manage subscription',
            route('organizations.subscription.show', $organization->id),
        );
    }
}
