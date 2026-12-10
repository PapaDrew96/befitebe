<?php

declare(strict_types=1);

namespace Befit\Repository;

use PDO;

final class TokenRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function create(
    int $userId,
    string $tokenHash,
    string $name,
    string $expiresAt,
    ?int $authSessionId = null
    ): void {
        $stmt = $this->pdo->prepare(
            'INSERT INTO api_tokens
                (user_id, auth_session_id, token_hash, name, expires_at)
            VALUES
                (:user_id, :auth_session_id, :token_hash, :name, :expires_at)'
        );

        $stmt->execute([
            'user_id' => $userId,
            'auth_session_id' => $authSessionId,
            'token_hash' => $tokenHash,
            'name' => $name,
            'expires_at' => $expiresAt,
        ]);
    }

    public function findValidUserByHash(
    string $tokenHash,
    string $now,
    string $idleCutoff
    ): ?array {
        $stmt = $this->pdo->prepare(
            'SELECT u.*,
                    t.id AS token_id,
                    t.token_hash,
                    t.auth_session_id,
                    t.expires_at AS token_expires_at,
                    t.last_used_at AS token_last_used_at,
                    t.created_at AS token_created_at
            FROM api_tokens t
            INNER JOIN users u ON u.id = t.user_id
            LEFT JOIN auth_sessions s ON s.id = t.auth_session_id
            WHERE t.token_hash = :token_hash
            AND t.expires_at > :now
            AND COALESCE(t.last_used_at, t.created_at) > :idle_cutoff
            AND (
                t.auth_session_id IS NULL
                OR (
                    s.id IS NOT NULL
                    AND s.user_id = t.user_id
                    AND s.revoked_at IS NULL
                    AND s.idle_expires_at > :session_idle_now
                    AND s.absolute_expires_at > :session_absolute_now
                )
            )
            LIMIT 1'
        );

        $stmt->execute([
            'token_hash' => $tokenHash,
            'now' => $now,
            'idle_cutoff' => $idleCutoff,
            'session_idle_now' => $now,
            'session_absolute_now' => $now,
        ]);

        return $stmt->fetch() ?: null;
    }

    public function touch(string $tokenHash, string $dateTime, string $cutoff): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE api_tokens SET last_used_at = :last_used_at
             WHERE token_hash = :token_hash
               AND (last_used_at IS NULL OR last_used_at <= :touch_cutoff)'
        );
        $stmt->execute(['last_used_at' => $dateTime, 'token_hash' => $tokenHash, 'touch_cutoff' => $cutoff]);
    }

    public function deleteByHash(string $tokenHash): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM api_tokens WHERE token_hash = :token_hash');
        $stmt->execute(['token_hash' => $tokenHash]);
    }

    public function deleteForUser(int $userId): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE auth_sessions
            SET revoked_at = CURRENT_TIMESTAMP
            WHERE user_id = :user_id
            AND revoked_at IS NULL'
        );

        $stmt->execute(['user_id' => $userId]);

        $stmt = $this->pdo->prepare(
            'DELETE FROM api_tokens WHERE user_id = :user_id'
        );

        $stmt->execute(['user_id' => $userId]);

        $stmt = $this->pdo->prepare(
            'DELETE FROM web_push_subscriptions WHERE user_id = :user_id'
        );

        $stmt->execute(['user_id' => $userId]);
    }

    public function deleteExpiredForUser(int $userId, string $now): void
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM api_tokens WHERE user_id = :user_id AND expires_at <= :now'
        );
        $stmt->execute(['user_id' => $userId, 'now' => $now]);
    }

    public function trimForUser(int $userId, int $maxActive): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT id FROM api_tokens
            WHERE user_id = :user_id
            AND auth_session_id IS NULL
            ORDER BY created_at DESC, id DESC'
        );

        $stmt->execute(['user_id' => $userId]);

        $ids = array_map(
            'intval',
            $stmt->fetchAll(PDO::FETCH_COLUMN)
        );

        $delete = array_slice($ids, max(1, $maxActive));

        if ($delete === []) {
            return;
        }

        $placeholders = implode(
            ',',
            array_fill(0, count($delete), '?')
        );

        $deleteStmt = $this->pdo->prepare(
            'DELETE FROM api_tokens
            WHERE id IN (' . $placeholders . ')
            AND auth_session_id IS NULL'
        );

        $deleteStmt->execute($delete);
    }

    public function deleteForSession(int $sessionId): void
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM api_tokens
            WHERE auth_session_id = :auth_session_id'
        );

        $stmt->execute([
            'auth_session_id' => $sessionId,
        ]);
    }
}
