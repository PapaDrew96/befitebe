<?php

declare(strict_types=1);

namespace Befit\Service;

use Befit\Database\Database;
use Befit\Exception\ApiException;
use Befit\Repository\ActivityLogRepository;
use Befit\Repository\TokenRepository;
use Befit\Repository\UserRepository;
use Befit\Security\PasswordHasher;
use Befit\Support\InputValidator;
use Befit\Support\UserPresenter;
use Befit\Repository\WebPushSubscriptionRepository;
use DateTimeImmutable;

final class AuthService
{
    public function __construct(
        private readonly Database $database,
        private readonly UserRepository $users,
        private readonly TokenRepository $tokens,
        private readonly ActivityLogRepository $activity,
        private readonly PasswordHasher $passwords,
        private readonly int $tokenTtlDays,
        private readonly int $maxActiveTokens,
        private readonly ?WebPushSubscriptionRepository $webPushSubscriptions = null,
        private readonly ?PersistentAuthService $persistentAuth = null,
        private readonly bool $persistentLoginEnabled = false,
        private readonly int $persistentLoginTestUserId = 0
    ) {
    }

    public function login(
    array $input,
    string $tokenName = 'pwa',
    bool $rememberMe = false
    ): array {
        (new InputValidator($input))
            ->requiredString('login', 1, 190)
            ->requiredString('password', 1, 255)
            ->throwIfInvalid();

        $login = trim((string) $input['login']);
        $password = (string) $input['password'];
        $user = $this->users->findByLogin($login);

        if (!$user) {
            $this->passwords->verifyDummy($password);
            throw ApiException::unauthorized('Invalid login credentials.');
        }

        if (!$this->passwords->verify($password, (string) $user['password_hash'])) {
            throw ApiException::unauthorized('Invalid login credentials.');
        }

        if ($user['status'] !== 'active' || !empty($user['deleted_at'])) {
            throw ApiException::forbidden('This account is inactive.');
        }

        $verifiedHash = (string) $user['password_hash'];
        $needsRehash = $this->passwords->needsRehash($verifiedHash);

        return $this->database->transaction(function () use (
            $user,
            $password,
            $verifiedHash,
            $needsRehash,
            $tokenName,
            $rememberMe
        ): array {
            $userId = (int) $user['id'];

            $stmt = $this->database->pdo()->prepare(
                'SELECT * FROM users WHERE id = :id FOR UPDATE'
            );

            $stmt->execute(['id' => $userId]);
            $lockedUser = $stmt->fetch();
            $stmt->closeCursor();

            if (
                !$lockedUser
                || !hash_equals(
                    $verifiedHash,
                    (string) $lockedUser['password_hash']
                )
            ) {
                throw ApiException::unauthorized('Invalid login credentials.');
            }

            if (
                $lockedUser['status'] !== 'active'
                || !empty($lockedUser['deleted_at'])
            ) {
                throw ApiException::forbidden('This account is inactive.');
            }

            $now = new DateTimeImmutable();
            $nowSql = $now->format('Y-m-d H:i:s');

            if ($needsRehash) {
                $this->users->updatePassword(
                    $userId,
                    $this->passwords->hash($password)
                );
            }

            $this->tokens->deleteExpiredForUser($userId, $nowSql);

            $usePersistentLogin =
                $rememberMe
                && $this->persistentLoginEnabled
                && (
                    $this->persistentLoginTestUserId === 0
                    || $this->persistentLoginTestUserId === $userId
                )
                && $this->persistentAuth !== null
                && empty($lockedUser['must_change_password'])
                && in_array($lockedUser['role'], ['member', 'admin'], true);

            if ($usePersistentLogin) {
                $result = $this->persistentAuth->createForAuthenticatedUser(
                    $userId,
                    $tokenName,
                    $this->maxActiveTokens
                );
            } else {
                $rawToken = bin2hex(random_bytes(32));
                $tokenHash = hash('sha256', $rawToken);

                $expiresAt = $now->modify(
                    '+' . $this->tokenTtlDays . ' days'
                );

                $this->tokens->create(
                    $userId,
                    $tokenHash,
                    mb_substr($tokenName, 0, 100),
                    $expiresAt->format('Y-m-d H:i:s')
                );

                $this->tokens->trimForUser(
                    $userId,
                    $this->maxActiveTokens
                );

                $result = [
                    'token' => $rawToken,
                    'token_type' => 'Bearer',
                    'expires_at' => $expiresAt->format(DATE_ATOM),
                ];
            }

            $this->users->updateLastLogin($userId, $nowSql);

            $this->activity->log(
                $userId,
                'auth.login',
                'user',
                $userId,
                [
                    'password_hash_upgraded' => $needsRehash,
                    'persistent_login' => $usePersistentLogin,
                ]
            );

            $fresh = $this->users->findById($userId);

            $result['user'] = UserPresenter::one(
                $fresh ?? $lockedUser
            );

            return $result;
        });
    }

    public function logout(int $userId, string $tokenHash): void
    {
        $this->database->transaction(function () use ($userId, $tokenHash): void {
            $this->tokens->deleteByHash($tokenHash);
            $this->webPushSubscriptions?->deleteForSession(
                $userId,
                $tokenHash
            );
            $this->activity->log($userId, 'auth.logout', 'user', $userId);
        });
    }
}
