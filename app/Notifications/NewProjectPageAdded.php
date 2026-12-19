<?php

namespace App\Notifications;

class NewProjectPageAdded extends InAppDatabaseNotification
{
    public function __construct(
        private readonly string $actorName,
        private readonly string $pageTitle,
        private readonly string $projectName,
        private readonly string $pagesLink,
    ) {}

    protected function title(): string
    {
        return 'New Page Added';
    }

    protected function message(): string
    {
        return "{$this->actorName} added page \"{$this->pageTitle}\" to {$this->projectName}.";
    }

    protected function link(): ?string
    {
        return $this->pagesLink;
    }
}
