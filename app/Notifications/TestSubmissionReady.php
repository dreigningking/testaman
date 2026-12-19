<?php

namespace App\Notifications;

class TestSubmissionReady extends InAppDatabaseNotification
{
    public function __construct(
        private readonly string $testerName,
        private readonly string $pageTitle,
        private readonly string $projectName,
        private readonly string $submissionLink,
    ) {}

    protected function title(): string
    {
        return 'New Test Submission Ready';
    }

    protected function message(): string
    {
        return "{$this->testerName} submitted a test for \"{$this->pageTitle}\" in {$this->projectName}.";
    }

    protected function link(): ?string
    {
        return $this->submissionLink;
    }
}
