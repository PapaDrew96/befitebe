<?php

declare(strict_types=1);

namespace Befit\Repository;

use PDO;

final class PushNotificationQueueRepository
{
    public function __construct(private readonly PDO $pdo) {}

    public function enqueueForUser(
        int $notificationId,
        int $userId
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO push_notification_queue
                (notification_id, subscription_id, status, available_at)
             SELECT n.id, s.id, :status, CURRENT_TIMESTAMP
             FROM notifications n
             INNER JOIN web_push_subscriptions s
                ON s.user_id = n.user_id
             INNER JOIN users u
                ON u.id = n.user_id
             WHERE n.id = :notification_id
                AND n.user_id = :user_id
                AND u.status = :user_status
             ON DUPLICATE KEY UPDATE id = push_notification_queue.id'
        );

        $stmt->execute([
            'notification_id' => $notificationId,
            'user_id' => $userId,
            'status' => 'pending',
            'user_status' => 'active',
        ]);

        return $stmt->rowCount();
    }

    public function pendingCount(): int
    {
        return (int)$this->pdo->query(
            "SELECT COUNT(*)
             FROM push_notification_queue
             WHERE status = 'pending'"
        )->fetchColumn();
    }
}
