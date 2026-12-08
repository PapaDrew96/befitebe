<?php

declare(strict_types=1);

namespace Befit\Repository;

use PDO;

final class WebPushSubscriptionRepository
{
    public function __construct(private readonly PDO $pdo) {}

    public function register(
        int $userId,
        string $endpoint,
        string $p256dh,
        string $auth,
        string $language
    ): void {
        $hash = hash('sha256', $endpoint);

        $stmt = $this->pdo->prepare(
            'INSERT INTO web_push_subscriptions
                (user_id, endpoint, endpoint_hash, p256dh, auth, language)
             VALUES
                (:user_id, :endpoint, :endpoint_hash, :p256dh, :auth, :language)
             ON DUPLICATE KEY UPDATE
                user_id = VALUES(user_id),
                p256dh = VALUES(p256dh),
                auth = VALUES(auth),
                language = VALUES(language),
                updated_at = CURRENT_TIMESTAMP'
        );

        $stmt->execute([
            'user_id' => $userId,
            'endpoint' => $endpoint,
            'endpoint_hash' => $hash,
            'p256dh' => $p256dh,
            'auth' => $auth,
            'language' => $language,
        ]);
    }

    public function forUser(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, user_id, endpoint, p256dh, auth, language
             FROM web_push_subscriptions
             WHERE user_id = :user_id
             ORDER BY id ASC'
        );

        $stmt->execute(['user_id' => $userId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT *
             FROM web_push_subscriptions
             WHERE id = :id'
        );

        $stmt->execute(['id' => $id]);

        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function deleteForUserAndEndpoint(
        int $userId,
        string $endpoint
    ): void {
        $stmt = $this->pdo->prepare(
            'DELETE FROM web_push_subscriptions
             WHERE user_id = :user_id
             AND endpoint_hash = :endpoint_hash'
        );

        $stmt->execute([
            'user_id' => $userId,
            'endpoint_hash' => hash('sha256', $endpoint),
        ]);
    }

    public function deleteById(int $id): void
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM web_push_subscriptions
             WHERE id = :id'
        );

        $stmt->execute(['id' => $id]);
    }

    public function deleteForUser(int $userId): void
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM web_push_subscriptions
             WHERE user_id = :user_id'
        );

        $stmt->execute(['user_id' => $userId]);
    }
}
