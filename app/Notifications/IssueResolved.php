<?php

namespace App\Notifications;

class IssueResolved extends InAppDatabaseNotification
{
    public function __construct(
        private readonly string $issueCode,
        private readonly string $issueLink,
    ) {}

    protected function title(): string
    {
        return 'Issue Resolved';
    }

    protected function message(): string
    {
        return "Issue {$this->issueCode} was marked as Resolved.";
    }

    protected function link(): ?string
    {
        return $this->issueLink;
    }
}
