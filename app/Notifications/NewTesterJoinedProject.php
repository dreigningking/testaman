<?php

namespace App\Notifications;

class NewTesterJoinedProject extends InAppDatabaseNotification
{
    public function __construct(
        private readonly string $testerName,
        private readonly string $projectName,
        private readonly string $membersLink,
    ) {}

    protected function title(): string
    {
        return 'New Crowd Tester Joined';
    }

    protected function message(): string
    {
        return "{$this->testerName} applied and was auto-approved as a tester on {$this->projectName}.";
    }

    protected function link(): ?string
    {
        return $this->membersLink;
    }
}
