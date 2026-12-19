<?php

namespace App\Notifications;

class TesterApplicationRejected extends InAppDatabaseNotification
{
    public function __construct(
        private readonly string $projectName,
        private readonly string $marketplaceLink,
    ) {}

    protected function title(): string
    {
        return 'Tester Application Update';
    }

    protected function message(): string
    {
        return "Your application to test {$this->projectName} was not approved.";
    }

    protected function link(): ?string
    {
        return $this->marketplaceLink;
    }
}
