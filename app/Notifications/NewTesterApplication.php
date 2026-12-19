<?php

namespace App\Notifications;

class NewTesterApplication extends InAppDatabaseNotification
{
    public function __construct(
        private readonly string $applicantName,
        private readonly string $projectName,
        private readonly string $membersLink,
    ) {}

    protected function title(): string
    {
        return 'New Tester Application';
    }

    protected function message(): string
    {
        return "{$this->applicantName} applied to test {$this->projectName}.";
    }

    protected function link(): ?string
    {
        return $this->membersLink;
    }
}
