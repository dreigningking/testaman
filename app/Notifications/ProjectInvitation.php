<?php

namespace App\Notifications;

class ProjectInvitation extends InAppDatabaseNotification
{
    public function __construct(
        private readonly string $projectName,
        private readonly string $role,
        private readonly string $invitationLink,
    ) {}

    protected function title(): string
    {
        return 'Project Invitation';
    }

    protected function message(): string
    {
        return "You have been invited to join {$this->projectName} as a {$this->role}.";
    }

    protected function link(): ?string
    {
        return $this->invitationLink;
    }
}
