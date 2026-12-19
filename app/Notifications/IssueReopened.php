<?php

namespace App\Notifications;

class IssueReopened extends InAppDatabaseNotification
{
    public function __construct(
        private readonly string $issueCode,
        private readonly string $issueLink,
    ) {}

    protected function title(): string
    {
        return 'Issue Reopened';
    }

    protected function message(): string
    {
        return "Issue {$this->issueCode} was reopened.";
    }

    protected function link(): ?string
    {
        return $this->issueLink;
    }
}
