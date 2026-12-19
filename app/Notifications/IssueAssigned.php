<?php

namespace App\Notifications;

class IssueAssigned extends InAppDatabaseNotification
{
    public function __construct(
        private readonly string $issueCode,
        private readonly string $issueLink,
    ) {}

    protected function title(): string
    {
        return 'Issue Assigned';
    }

    protected function message(): string
    {
        return "Issue {$this->issueCode} has been assigned to you.";
    }

    protected function link(): ?string
    {
        return $this->issueLink;
    }
}
