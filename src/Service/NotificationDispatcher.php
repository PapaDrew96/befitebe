<?php

declare(strict_types=1);

namespace Befit\Service;

use Befit\Database\Database;
use Befit\Repository\NotificationRepository;
use Befit\Repository\PushNotificationQueueRepository;

final class NotificationDispatcher
{
    public function __construct(
        private readonly Database $database,
        private readonly NotificationRepository $notifications,
        private readonly PushNotificationService $push,
        private readonly ?PushNotificationQueueRepository $webPushQueue = null
    ) {}

    public function create(
        int $userId,
        string $type,
        string $title,
        string $body,
        ?array $data = null
    ): int {
        if ($this->webPushQueue !== null && !$this->database->inTransaction()) {
            return $this->database->transaction(
                fn (): int => $this->create($userId, $type, $title, $body, $data)
            );
        }

        $id = $this->notifications->create(
            $userId,
            $type,
            $title,
            $body,
            $data
        );

        if ($this->webPushQueue !== null) {
            $this->webPushQueue->enqueueForUser($id, $userId);
        }

        $pushData = $data ?? [];
        $pushData['notification_id'] = $id;
        $pushData['type'] = $type;

        $this->database->afterCommit(function () use (
            $userId,
            $title,
            $body,
            $pushData
        ): void {
            $this->push->sendToUser(
                $userId,
                $title,
                $body,
                $pushData
            );
        });

        return $id;
    }

    public function deleteForUser(int $userId): void
    {
        $this->notifications->deleteForUser($userId);
    }
}
