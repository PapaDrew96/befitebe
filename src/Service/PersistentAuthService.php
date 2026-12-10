<?php

declare(strict_types=1);

namespace Befit\Service;

use Befit\Database\Database;
use Befit\Exception\ApiException;
use Befit\Repository\AuthSessionRepository;
use Befit\Repository\RefreshTokenRepository;
use Befit\Repository\TokenRepository;
use Befit\Support\UserPresenter;
use DateTimeImmutable;
use LogicException;

final class PersistentAuthService
{
    public function __construct(
        private readonly Database $database,
        private readonly AuthSessionRepository $sessions,
        private readonly RefreshTokenRepository $refreshTokens,
        private readonly TokenRepository $tokens
    ) {
    }

    private function limits(string $role): array
    {
        return $role === 'admin'
            ? [
                'access_minutes' => 15,
                'idle_days' => 7,
                'absolute_days' => 30,
            ]
            : [
                'access_minutes' => 30,
                'idle_days' => 90,
                'absolute_days' => 365,
            ];
    }

    private function lockUser(int $userId): ?array
    {
        $stmt = $this->database->pdo()->prepare(
            'SELECT * FROM users
             WHERE id = :id
             FOR UPDATE'
        );

        $stmt->execute(['id' => $userId]);

        return $stmt->fetch() ?: null;
    }

    private function isEligible(?array $user): bool
    {
        return $user !== null
            && $user['status'] === 'active'
            && empty($user['deleted_at'])
            && empty($user['must_change_password'])
            && in_array($user['role'], ['member', 'admin'], true);
    }

    private function isValidSession(
        array $session,
        string $now
    ): bool {
        return $session['revoked_at'] === null
            && $session['idle_expires_at'] > $now
            && $session['absolute_expires_at'] > $now;
    }

    public function createForAuthenticatedUser(
    int $userId,
    string $deviceName,
    int $maxActiveSessions = 5
    ): array {
        if (!$this->database->inTransaction()) {
            throw new LogicException(
                'Persistent session creation requires a transaction.'
            );
        }

        $user = $this->lockUser($userId);

        if (!$this->isEligible($user)) {
            throw ApiException::forbidden(
                'Persistent login is unavailable for this account.'
            );
        }

        $now = new DateTimeImmutable();
        $limits = $this->limits($user['role']);

        $this->enforceSessionLimit(
            $userId,
            $maxActiveSessions,
            $now->format('Y-m-d H:i:s')
        );

        $absoluteExpiresAt = $now->modify(
            '+' . $limits['absolute_days'] . ' days'
        );

        $idleExpiresAt = min(
            $now->modify('+' . $limits['idle_days'] . ' days'),
            $absoluteExpiresAt
        );

        $sessionId = $this->sessions->create(
            $userId,
            $deviceName,
            $idleExpiresAt->format('Y-m-d H:i:s'),
            $absoluteExpiresAt->format('Y-m-d H:i:s')
        );

        return $this->issueTokens(
            $user,
            $sessionId,
            $deviceName,
            $now,
            $idleExpiresAt
        );
    }

    public function refresh(string $rawRefreshToken): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $rawRefreshToken)) {
            throw ApiException::unauthorized(
                'Your session is invalid or has expired.'
            );
        }

        $hash = hash('sha256', $rawRefreshToken);

        $candidate = $this->refreshTokens->findByHash($hash);

        if (!$candidate) {
            throw ApiException::unauthorized(
                'Your session is invalid or has expired.'
            );
        }

        $sessionId = (int) $candidate['auth_session_id'];
        $candidateSession = $this->sessions->findById($sessionId);

        if (!$candidateSession) {
            throw ApiException::unauthorized(
                'Your session is invalid or has expired.'
            );
        }

        $result = $this->database->transaction(function () use (
            $hash,
            $sessionId,
            $candidateSession
        ): ?array {
            $user = $this->lockUser(
                (int) $candidateSession['user_id']
            );

            $session = $this->sessions->findByIdForUpdate(
                $sessionId
            );

            $refresh = $this->refreshTokens->findByHashForUpdate(
                $hash
            );

            if (!$session || !$refresh) {
                return null;
            }

            if (
                (int) $refresh['auth_session_id'] !== $sessionId
                || (int) $session['user_id'] !==
                    (int) $candidateSession['user_id']
            ) {
                return null;
            }

            $now = new DateTimeImmutable();
            $nowSql = $now->format('Y-m-d H:i:s');

            if (!$this->isValidSession($session, $nowSql)) {
                return null;
            }

            if (
                !$this->isEligible($user)
                || $refresh['used_at'] !== null
            ) {
                $this->revokeLocked($sessionId, $nowSql);

                return null;
            }

            if ($refresh['expires_at'] <= $nowSql) {
                return null;
            }

            if (!$this->refreshTokens->markUsed(
                (int) $refresh['id'],
                $nowSql
            )) {
                return null;
            }

            $limits = $this->limits($user['role']);

            $absoluteExpiresAt = new DateTimeImmutable(
                $session['absolute_expires_at']
            );

            $idleExpiresAt = min(
                $now->modify('+' . $limits['idle_days'] . ' days'),
                $absoluteExpiresAt
            );

            $this->sessions->touch(
                $sessionId,
                $nowSql,
                $idleExpiresAt->format('Y-m-d H:i:s')
            );

            $this->tokens->deleteForSession($sessionId);

            return $this->issueTokens(
                $user,
                $sessionId,
                $session['device_name'],
                $now,
                $idleExpiresAt
            );
        });

        if ($result === null) {
            throw ApiException::unauthorized(
                'Your session is invalid or has expired.'
            );
        }

        return $result;
    }

    private function issueTokens(
        array $user,
        int $sessionId,
        string $deviceName,
        DateTimeImmutable $now,
        DateTimeImmutable $idleExpiresAt
    ): array {
        $limits = $this->limits($user['role']);

        $accessToken = bin2hex(random_bytes(32));
        $refreshToken = bin2hex(random_bytes(32));

        $accessExpiresAt = min(
            $now->modify(
                '+' . $limits['access_minutes'] . ' minutes'
            ),
            $idleExpiresAt
        );

        $this->tokens->create(
            (int) $user['id'],
            hash('sha256', $accessToken),
            mb_substr($deviceName, 0, 100),
            $accessExpiresAt->format('Y-m-d H:i:s'),
            $sessionId
        );

        $this->refreshTokens->create(
            $sessionId,
            hash('sha256', $refreshToken),
            $idleExpiresAt->format('Y-m-d H:i:s')
        );

        return [
            'token' => $accessToken,
            'token_type' => 'Bearer',
            'expires_at' => $accessExpiresAt->format(DATE_ATOM),
            'refresh_token' => $refreshToken,
            'refresh_expires_at' => $idleExpiresAt->format(DATE_ATOM),
            'auth_session_id' => $sessionId,
            'user' => UserPresenter::one($user),
        ];
    }

    private function revokeLocked(
        int $sessionId,
        string $now
    ): void {
        $this->sessions->revoke($sessionId, $now);

        $this->tokens->deleteForSession($sessionId);

        $stmt = $this->database->pdo()->prepare(
            'DELETE FROM web_push_subscriptions
             WHERE auth_session_id = :session_id'
        );

        $stmt->execute([
            'session_id' => $sessionId,
        ]);
    }

    public function revoke(
        int $userId,
        int $sessionId
    ): void {
        $this->database->transaction(function () use (
            $userId,
            $sessionId
        ): void {
            $this->lockUser($userId);

            $session = $this->sessions->findByIdForUpdate(
                $sessionId
            );

            if (
                !$session
                || (int) $session['user_id'] !== $userId
            ) {
                return;
            }

            $this->revokeLocked(
                $sessionId,
                (new DateTimeImmutable())->format('Y-m-d H:i:s')
            );
        });
    }

    private function enforceSessionLimit(
    int $userId,
    int $maxActiveSessions,
    string $now
    ): void {
        $stmt = $this->database->pdo()->prepare(
            'SELECT id
            FROM auth_sessions
            WHERE user_id = :user_id
            AND revoked_at IS NULL
            AND idle_expires_at > :idle_now
            AND absolute_expires_at > :absolute_now
            ORDER BY last_used_at DESC, id DESC
            FOR UPDATE'
        );

        $stmt->execute([
            'user_id' => $userId,
            'idle_now' => $now,
            'absolute_now' => $now,
        ]);

        $ids = array_map(
            'intval',
            $stmt->fetchAll(\PDO::FETCH_COLUMN)
        );

        $stmt->closeCursor();

        $keep = max(1, $maxActiveSessions) - 1;

        foreach (array_slice($ids, $keep) as $sessionId) {
            $this->revokeLocked($sessionId, $now);
        }
    }

    public function revokeByRefreshToken(string $rawToken): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $rawToken)) {
            return;
        }

        $hash = hash('sha256', $rawToken);
        $candidate = $this->refreshTokens->findByHash($hash);

        if (!$candidate) {
            return;
        }

        $sessionId = (int) $candidate['auth_session_id'];
        $session = $this->sessions->findById($sessionId);

        if (!$session) {
            return;
        }

        $this->revoke(
            (int) $session['user_id'],
            $sessionId
        );
    }
}
