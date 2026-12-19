<?php

namespace App\Notifications;

class SubmissionFeedbackReceived extends InAppDatabaseNotification
{
    public function __construct(
        private readonly string $commenterName,
        private readonly string $projectName,
        private readonly string $submissionLink,
    ) {}

    protected function title(): string
    {
        return 'Feedback on Your Test Submission';
    }

    protected function message(): string
    {
        return "{$this->commenterName} commented on your submission in {$this->projectName}.";
    }

    protected function link(): ?string
    {
        return $this->submissionLink;
    }
}
