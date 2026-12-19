<?php

namespace App\Notifications;

class OrganizationInvitation extends InAppDatabaseNotification
{
    public function __construct(
        private readonly string $organizationName,
        private readonly string $role,
        private readonly string $invitationLink,
    ) {}

    protected function title(): string
    {
        return 'Organization Invitation';
    }

    protected function message(): string
    {
        return "You have been invited to join {$this->organizationName} as a {$this->role}.";
    }

    protected function link(): ?string
    {
        return $this->invitationLink;
    }
}
