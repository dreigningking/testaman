<?php

namespace App\Notifications;

class TesterApplicationApproved extends InAppDatabaseNotification
{
    public function __construct(
        private readonly string $projectName,
        private readonly string $projectLink,
    ) {}

    protected function title(): string
    {
        return 'Tester Application Approved';
    }

    protected function message(): string
    {
        return "Your application to test {$this->projectName} was approved.";
    }

    protected function link(): ?string
    {
        return $this->projectLink;
    }
}
