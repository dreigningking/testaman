<?php

namespace App\Mail;

use App\Models\Organization;
use App\Models\OrganizationSubscription;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OrganizationSubscriptionExpiring extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Organization $organization,
        public OrganizationSubscription $subscription,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "{$this->organization->name} subscription expires soon",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.organization-subscription-expiring',
        );
    }
}
