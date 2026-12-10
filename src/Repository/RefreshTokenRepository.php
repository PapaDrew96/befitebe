<?php

declare(strict_types=1);

namespace Befit\Repository;

use PDO;

final class RefreshTokenRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function create(
        int $sessionId,
        string $tokenHash,
        string $expiresAt
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO auth_refresh_tokens
                (auth_session_id, token_hash, expires_at)
             VALUES
                (:auth_session_id, :token_hash, :expires_at)'
        );

        $stmt->execute([
            'auth_session_id' => $sessionId,
            'token_hash' => $tokenHash,
            'expires_at' => $expiresAt,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function findByHash(string $tokenHash): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM auth_refresh_tokens
             WHERE token_hash = :token_hash
             LIMIT 1'
        );

        $stmt->execute([
            'token_hash' => $tokenHash,
        ]);

        return $stmt->fetch() ?: null;
    }

    public function findByHashForUpdate(string $tokenHash): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM auth_refresh_tokens
             WHERE token_hash = :token_hash
             FOR UPDATE'
        );

        $stmt->execute([
            'token_hash' => $tokenHash,
        ]);

        return $stmt->fetch() ?: null;
    }

    public function markUsed(
        int $id,
        string $now
    ): bool {
        $stmt = $this->pdo->prepare(
            'UPDATE auth_refresh_tokens
             SET used_at = :used_at
             WHERE id = :id
               AND used_at IS NULL
               AND expires_at > :expires_now'
        );

        $stmt->execute([
            'id' => $id,
            'used_at' => $now,
            'expires_now' => $now,
        ]);

        return $stmt->rowCount() === 1;
    }
}
