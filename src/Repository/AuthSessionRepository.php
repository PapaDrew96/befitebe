<?php

declare(strict_types=1);

namespace Befit\Repository;

use PDO;

final class AuthSessionRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function create(
        int $userId,
        string $deviceName,
        string $idleExpiresAt,
        string $absoluteExpiresAt
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO auth_sessions
                (user_id, device_name, idle_expires_at, absolute_expires_at)
             VALUES
                (:user_id, :device_name, :idle_expires_at, :absolute_expires_at)'
        );

        $stmt->execute([
            'user_id' => $userId,
            'device_name' => mb_substr($deviceName, 0, 100),
            'idle_expires_at' => $idleExpiresAt,
            'absolute_expires_at' => $absoluteExpiresAt,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM auth_sessions WHERE id = :id LIMIT 1'
        );

        $stmt->execute(['id' => $id]);

        return $stmt->fetch() ?: null;
    }

    public function findByIdForUpdate(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM auth_sessions
             WHERE id = :id
             FOR UPDATE'
        );

        $stmt->execute(['id' => $id]);

        return $stmt->fetch() ?: null;
    }

    public function touch(
        int $id,
        string $now,
        string $idleExpiresAt
    ): bool {
        $stmt = $this->pdo->prepare(
            'UPDATE auth_sessions
             SET last_used_at = :last_used_at,
                 idle_expires_at = LEAST(:idle_expires_at, absolute_expires_at)
             WHERE id = :id
               AND revoked_at IS NULL
               AND idle_expires_at > :idle_now
               AND absolute_expires_at > :absolute_now'
        );

        $stmt->execute([
            'id' => $id,
            'last_used_at' => $now,
            'idle_expires_at' => $idleExpiresAt,
            'idle_now' => $now,
            'absolute_now' => $now,
        ]);

        return $stmt->rowCount() > 0;
    }

    public function revoke(
        int $id,
        string $now
    ): void {
        $stmt = $this->pdo->prepare(
            'UPDATE auth_sessions
             SET revoked_at = :revoked_at
             WHERE id = :id
               AND revoked_at IS NULL'
        );

        $stmt->execute([
            'id' => $id,
            'revoked_at' => $now,
        ]);
    }

    public function revokeForUser(
        int $userId,
        string $now
    ): void {
        $stmt = $this->pdo->prepare(
            'UPDATE auth_sessions
             SET revoked_at = :revoked_at
             WHERE user_id = :user_id
               AND revoked_at IS NULL'
        );

        $stmt->execute([
            'user_id' => $userId,
            'revoked_at' => $now,
        ]);
    }
}
