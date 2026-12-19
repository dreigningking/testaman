<?php

namespace App\Notifications;

class NewTestingPathAdded extends InAppDatabaseNotification
{
    public function __construct(
        private readonly string $actorName,
        private readonly string $pathName,
        private readonly string $projectName,
        private readonly string $pathLink,
    ) {}

    protected function title(): string
    {
        return 'New Testing Path Added';
    }

    protected function message(): string
    {
        return "{$this->actorName} added testing path \"{$this->pathName}\" to {$this->projectName}.";
    }

    protected function link(): ?string
    {
        return $this->pathLink;
    }
}
