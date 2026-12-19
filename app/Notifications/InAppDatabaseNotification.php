<?php

namespace App\Notifications;

use App\Models\Notification as NotificationRecord;
use Illuminate\Support\Carbon;

abstract class InAppDatabaseNotification
{
    final public function sendTo(int $userId): void
    {
        NotificationRecord::create($this->attributesFor($userId, now()));
    }

    /**
     * @param  iterable<int>  $userIds
     */
    final public function sendToMany(iterable $userIds): void
    {
        $now = now();
        $rows = [];

        foreach ($userIds as $userId) {
            $rows[] = $this->attributesFor($userId, $now);
        }

        if ($rows !== []) {
            NotificationRecord::insert($rows);
        }
    }

    /**
     * @return array{user_id: int, title: string, message: string, is_read: false, link: string|null, created_at: Carbon, updated_at: Carbon}
     */
    private function attributesFor(int $userId, Carbon $timestamp): array
    {
        return [
            'user_id' => $userId,
            'title' => $this->title(),
            'message' => $this->message(),
            'is_read' => false,
            'link' => $this->link(),
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ];
    }

    abstract protected function title(): string;

    abstract protected function message(): string;

    abstract protected function link(): ?string;
}
