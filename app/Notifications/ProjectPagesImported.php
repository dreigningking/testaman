<?php

namespace App\Notifications;

class ProjectPagesImported extends InAppDatabaseNotification
{
    public function __construct(
        private readonly string $actorName,
        private readonly int $pageCount,
        private readonly string $projectName,
        private readonly string $pagesLink,
    ) {}

    protected function title(): string
    {
        return 'New Pages Imported';
    }

    protected function message(): string
    {
        return "{$this->actorName} imported {$this->pageCount} page(s) into {$this->projectName}.";
    }

    protected function link(): ?string
    {
        return $this->pagesLink;
    }
}
