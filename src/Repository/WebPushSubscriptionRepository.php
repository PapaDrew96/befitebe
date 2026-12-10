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

    public function registerForSession(
        int $userId,
        string $tokenHash,
        string $endpoint,
        string $p256dh,
        string $auth,
        string $language,
        bool $rebindOnly = false
    ): bool {
        $stmt = $this->pdo->prepare(
            "SELECT id
            FROM users
            WHERE id = :user_id
            AND status = 'active'
            AND deleted_at IS NULL
            AND must_change_password = 0
            FOR UPDATE"
        );

        $stmt->execute(['user_id' => $userId]);

        $activeUser = $stmt->fetchColumn();
        $stmt->closeCursor();

        if ($activeUser === false) {
            return false;
        }

        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');

        $stmt = $this->pdo->prepare(
            'SELECT id, auth_session_id
            FROM api_tokens
            WHERE user_id = :user_id
            AND token_hash = :token_hash
            AND expires_at > :now
            FOR UPDATE'
        );

        $stmt->execute([
            'user_id' => $userId,
            'token_hash' => $tokenHash,
            'now' => $now,
        ]);

        $validToken = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        if (!$validToken) {
            return false;
        }

        $sessionId = $validToken['auth_session_id'] !== null
            ? (int) $validToken['auth_session_id']
            : null;

        if ($sessionId !== null) {
            $stmt = $this->pdo->prepare(
                'SELECT id
                FROM auth_sessions
                WHERE id = :id
                AND user_id = :user_id
                AND revoked_at IS NULL
                AND idle_expires_at > :idle_now
                AND absolute_expires_at > :absolute_now
                LIMIT 1'
            );

            $stmt->execute([
                'id' => $sessionId,
                'user_id' => $userId,
                'idle_now' => $now,
                'absolute_now' => $now,
            ]);

            $validSession = $stmt->fetchColumn();
            $stmt->closeCursor();

            if ($validSession === false) {
                return false;
            }
        }

        $hash = hash('sha256', $endpoint);
        if ($rebindOnly) {
            $stmt = $this->pdo->prepare(
                'SELECT id
                FROM web_push_subscriptions
                WHERE endpoint_hash = :endpoint_hash
                AND user_id = :user_id
                AND auth_token_hash IS NOT NULL
                FOR UPDATE'
            );

            $stmt->execute([
                'endpoint_hash' => $hash,
                'user_id' => $userId,
            ]);

            $existingId = $stmt->fetchColumn();
            $stmt->closeCursor();

            if ($existingId === false) {
                return false;
            }
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO web_push_subscriptions
                (user_id, auth_session_id, auth_token_hash,
                endpoint, endpoint_hash, p256dh, auth, language)
            VALUES
                (:user_id, :session_id, :token_hash,
                :endpoint, :endpoint_hash, :p256dh, :auth, :language)
            ON DUPLICATE KEY UPDATE id = id'
        );

        $stmt->execute([
            'user_id' => $userId,
            'session_id' => $sessionId,
            'token_hash' => $tokenHash,
            'endpoint' => $endpoint,
            'endpoint_hash' => $hash,
            'p256dh' => $p256dh,
            'auth' => $auth,
            'language' => $language,
        ]);

        $stmt = $this->pdo->prepare(
            'SELECT user_id
            FROM web_push_subscriptions
            WHERE endpoint_hash = :endpoint_hash
            FOR UPDATE'
        );

        $stmt->execute(['endpoint_hash' => $hash]);

        $ownerId = $stmt->fetchColumn();
        $stmt->closeCursor();

        if ((int) $ownerId !== $userId) {
            return false;
        }

        $stmt = $this->pdo->prepare(
            'UPDATE web_push_subscriptions
            SET auth_session_id = :session_id,
                auth_token_hash = :token_hash,
                p256dh = :p256dh,
                auth = :auth,
                language = :language,
                updated_at = CURRENT_TIMESTAMP
            WHERE endpoint_hash = :endpoint_hash
            AND user_id = :user_id'
        );

        $stmt->execute([
            'session_id' => $sessionId,
            'token_hash' => $tokenHash,
            'p256dh' => $p256dh,
            'auth' => $auth,
            'language' => $language,
            'endpoint_hash' => $hash,
            'user_id' => $userId,
        ]);

        return true;
    }

    public function deleteForSession(
        int $userId,
        string $tokenHash
    ): void {
        $stmt = $this->pdo->prepare(
            'DELETE FROM web_push_subscriptions
            WHERE user_id = :user_id
            AND auth_token_hash = :token_hash
            AND auth_session_id IS NULL'
        );

        $stmt->execute([
            'user_id' => $userId,
            'token_hash' => $tokenHash,
        ]);
    }
    public function isRegisteredForUser(
        int $userId,
        string $endpoint
    ): bool {
        $stmt = $this->pdo->prepare(
            'SELECT 1
            FROM web_push_subscriptions
            WHERE user_id = :user_id
            AND endpoint_hash = :endpoint_hash
            AND auth_token_hash IS NOT NULL
            LIMIT 1'
        );

        $stmt->execute([
            'user_id' => $userId,
            'endpoint_hash' => hash('sha256', $endpoint),
        ]);

        return (bool)$stmt->fetchColumn();
    }
}
