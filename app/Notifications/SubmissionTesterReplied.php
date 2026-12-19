<?php

namespace App\Notifications;

class SubmissionTesterReplied extends InAppDatabaseNotification
{
    public function __construct(
        private readonly string $testerName,
        private readonly string $projectName,
        private readonly string $submissionLink,
    ) {}

    protected function title(): string
    {
        return 'Tester Replied on Submission';
    }

    protected function message(): string
    {
        return "{$this->testerName} replied on a test submission in {$this->projectName}.";
    }

    protected function link(): ?string
    {
        return $this->submissionLink;
    }
}
