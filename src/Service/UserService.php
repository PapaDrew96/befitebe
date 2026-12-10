<?php

declare(strict_types=1);

namespace Befit\Service;

use Befit\Database\Database;
use Befit\Exception\ApiException;
use Befit\Repository\ActivityLogRepository;
use Befit\Repository\TokenRepository;
use Befit\Repository\UserRepository;
use Befit\Security\PasswordHasher;
use Befit\Security\PasswordPolicy;
use Befit\Support\InputValidator;
use Befit\Support\UserPresenter;
use PDOException;

final class UserService
{
    public function __construct(
        private readonly Database $database,
        private readonly UserRepository $users,
        private readonly TokenRepository $tokens,
        private readonly ActivityLogRepository $activity,
        private readonly PasswordHasher $passwords,
        private readonly PasswordPolicy $passwordPolicy
    ) {
    }

    public function get(int $id): array
    {
        $user = $this->users->findById($id);
        if (!$user) {
            throw ApiException::notFound('User not found.');
        }
        return UserPresenter::one($user);
    }

    public function getAdmin(int $id): array
    {
        $user = $this->users->findById($id);
        if (!$user) {
            throw ApiException::notFound('User not found.');
        }
        return UserPresenter::admin($user);
    }

    public function paginate(array $query): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($query['per_page'] ?? 25)));

        $filters = [
            'search' => trim((string) ($query['search'] ?? '')),
            'role' => $query['role'] ?? null,
            'status' => $query['status'] ?? null,
            'sort_by' => trim((string) ($query['sort_by'] ?? 'last_name')),
            'sort_dir' => strtolower(trim((string) ($query['sort_dir'] ?? 'asc'))),
        ];

        if ($filters['role'] && !in_array($filters['role'], ['member', 'admin'], true)) {
            throw ApiException::validation(['role' => ['Invalid role.']]);
        }
        if ($filters['status'] && !in_array($filters['status'], ['active', 'inactive'], true)) {
            throw ApiException::validation(['status' => ['Invalid status.']]);
        }
        if (!in_array($filters['sort_by'], ['first_name', 'last_name', 'email'], true)) {
            throw ApiException::validation(['sort_by' => ['Invalid sort field.']]);
        }
        if (!in_array($filters['sort_dir'], ['asc', 'desc'], true)) {
            throw ApiException::validation(['sort_dir' => ['Invalid sort direction.']]);
        }

        $result = $this->users->paginate($filters, $page, $perPage);

        return [
            'items' => array_map([UserPresenter::class, 'admin'], $result['items']),
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $result['total'],
                'pages' => (int) ceil($result['total'] / $perPage),
            ],
        ];
    }

    public function create(array $input, int $actorUserId): array
    {
        $validator = new InputValidator($input);
        $validator
            ->optionalString('first_name', 0, 100)
            ->optionalString('last_name', 0, 100)
            ->optionalEmail('email')
            ->optionalString('phone', 3, 40)
            ->optionalString('membership_deal', 0, 190)
            ->requiredString('password', 12, 255)
            ->oneOf('role', ['member', 'admin'])
            ->oneOf('status', ['active', 'inactive'])
            ->optionalBool('must_change_password');

        if (empty($input['email']) && empty($input['phone'])) {
            $validator->addError('email', 'Either email or phone is required.');
            $validator->addError('phone', 'Either phone or email is required.');
        }
        if (isset($input['password']) && is_string($input['password'])) {
            foreach ($this->passwordPolicy->errors($input['password']) as $error) {
                $validator->addError('password', $error);
            }
        }
        $validator->throwIfInvalid();

        $data = [
            'role' => $input['role'] ?? 'member',
            'first_name' => $this->nullableTrim($input['first_name'] ?? null),
            'last_name' => $this->nullableTrim($input['last_name'] ?? null),
            'email' => $this->nullableTrim($input['email'] ?? null),
            'phone' => $this->nullableTrim($input['phone'] ?? null),
            'membership_deal' => ($input['role'] ?? 'member') === 'member'
                ? $this->nullableTrim($input['membership_deal'] ?? null)
                : null,
            'password_hash' => $this->passwords->hash((string) $input['password']),
            'status' => $input['status'] ?? 'active',
            'must_change_password' => array_key_exists('must_change_password', $input) ? (filter_var($input['must_change_password'], FILTER_VALIDATE_BOOL) ? 1 : 0) : 1,
        ];

        try {
            $id = $this->database->transaction(function () use ($data, $actorUserId): int {
                $id = $this->users->create($data);
                $this->activity->log(
                    $actorUserId,
                    'user.create',
                    'user',
                    $id,
                    ['role' => $data['role']]
                );
                return $id;
            });
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                throw ApiException::conflict(
                    'A user with that email or phone already exists.'
                );
            }
            throw $exception;
        }

        return $this->getAdmin($id);
    }

    public function updateAdmin(int $id, array $input, int $actorUserId): array
    {
        $existing = $this->users->findById($id);
        if (!$existing) {
            throw ApiException::notFound('User not found.');
        }

        $validator = new InputValidator($input);
        $validator
            ->optionalString('first_name', 0, 100)
            ->optionalString('last_name', 0, 100)
            ->optionalEmail('email')
            ->optionalString('phone', 3, 40)
            ->optionalString('membership_deal', 0, 190)
            ->oneOf('role', ['member', 'admin'])
            ->oneOf('status', ['active', 'inactive'])
            ->optionalString('password', 12, 255)
            ->optionalBool('must_change_password');
        if (isset($input['password']) && $input['password'] !== '' && is_string($input['password'])) {
            foreach ($this->passwordPolicy->errors($input['password']) as $error) {
                $validator->addError('password', $error);
            }
        }
        $validator->throwIfInvalid();

        if (
            $id === $actorUserId
            && (
                ($input['status'] ?? null) === 'inactive'
                || ($input['role'] ?? null) === 'member'
            )
        ) {
            throw ApiException::conflict(
                'You cannot deactivate or demote your own administrator account.'
            );
        }

        $data = $this->normalizeUserUpdate($input);

        $nextRole = array_key_exists('role', $data) ? $data['role'] : $existing['role'];
        if ($nextRole !== 'member') {
            $data['membership_deal'] = null;
        }

        $nextEmail = array_key_exists('email', $data) ? $data['email'] : $existing['email'];
        $nextPhone = array_key_exists('phone', $data) ? $data['phone'] : $existing['phone'];
        if (!$nextEmail && !$nextPhone) {
            throw ApiException::validation([
                'contact' => ['At least one of email or phone must remain available.']
            ]);
        }

        try {
            $this->database->transaction(function () use (
                $id,
                $data,
                $input,
                $actorUserId,
                $existing
            ): void {
                $this->users->update($id, $data);

                if (isset($input['password']) && $input['password'] !== '') {
                    $this->users->updatePassword(
                        $id,
                        $this->passwords->hash((string) $input['password'])
                    );
                    $mustChange = array_key_exists('must_change_password', $input)
                        ? filter_var($input['must_change_password'], FILTER_VALIDATE_BOOL)
                        : false;
                    $this->users->setMustChangePassword($id, $mustChange);
                    $this->tokens->deleteForUser($id);
                }

                if (
                    ($data['status'] ?? $existing['status']) !== 'active'
                    || ($data['role'] ?? $existing['role']) !== $existing['role']
                ) {
                    $this->tokens->deleteForUser($id);
                }

                $this->activity->log(
                    $actorUserId,
                    'user.update',
                    'user',
                    $id,
                    ['fields' => array_keys($input)]
                );
            });
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                throw ApiException::conflict(
                    'A user with that email or phone already exists.'
                );
            }
            throw $exception;
        }

        return $this->getAdmin($id);
    }

    public function updateProfile(int $id, array $input): array
    {
        $validator = new InputValidator($input);
        $validator
            ->optionalString('first_name', 0, 100)
            ->optionalString('last_name', 0, 100)
            ->optionalEmail('email')
            ->optionalString('phone', 3, 40);
        $validator->throwIfInvalid();

        $data = [];

        foreach (['first_name', 'last_name'] as $field) {
            if (array_key_exists($field, $input)) {
                $data[$field] = $this->nullableTrim($input[$field]);
            }
        }
        foreach (['email', 'phone'] as $field) {
            if (array_key_exists($field, $input)) {
                $data[$field] = $this->nullableTrim($input[$field]);
            }
        }

        $existing = $this->users->findById($id);
        if (!$existing) {
            throw ApiException::notFound('User not found.');
        }

        $nextEmail = array_key_exists('email', $data)
            ? $data['email']
            : $existing['email'];
        $nextPhone = array_key_exists('phone', $data)
            ? $data['phone']
            : $existing['phone'];

        if (!$nextEmail && !$nextPhone) {
            throw ApiException::validation([
                'contact' => [
                    'At least one of email or phone must remain available.'
                ]
            ]);
        }

        try {
            $this->database->transaction(function () use ($id, $data): void {
                $this->users->update($id, $data);
                $this->activity->log(
                    $id,
                    'profile.update',
                    'user',
                    $id,
                    ['fields' => array_keys($data)]
                );
            });
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                throw ApiException::conflict(
                    'That email or phone is already being used.'
                );
            }
            throw $exception;
        }

        return $this->get($id);
    }

    public function changePassword(int $id, array $input): void
    {
        $validator = new InputValidator($input);

        $validator
            ->requiredString('current_password', 1, 255)
            ->requiredString('new_password', 12, 255);

        if (isset($input['new_password']) && is_string($input['new_password'])) {
            foreach ($this->passwordPolicy->errors($input['new_password']) as $error) {
                $validator->addError('new_password', $error);
            }
        }

        $validator->throwIfInvalid();

        $user = $this->users->findById($id);

        if (!$user) {
            throw ApiException::notFound('User not found.');
        }

        if ($user['status'] !== 'active' || !empty($user['deleted_at'])) {
            throw ApiException::forbidden('This account is inactive.');
        }

        $verifiedHash = (string) $user['password_hash'];

        if (!$this->passwords->verify(
            (string) $input['current_password'],
            $verifiedHash
        )) {
            throw ApiException::validation([
                'current_password' => ['Current password is incorrect.']
            ]);
        }

        if ($input['current_password'] === $input['new_password']) {
            throw ApiException::validation([
                'new_password' => [
                    'New password must be different from the current password.'
                ]
            ]);
        }

        $newPasswordHash = $this->passwords->hash(
            (string) $input['new_password']
        );

        $this->database->transaction(function () use (
            $id,
            $verifiedHash,
            $newPasswordHash
        ): void {
            $stmt = $this->database->pdo()->prepare(
                'SELECT password_hash, status, deleted_at
                FROM users
                WHERE id = :id
                FOR UPDATE'
            );

            $stmt->execute(['id' => $id]);

            $lockedUser = $stmt->fetch();
            $stmt->closeCursor();

            if (!$lockedUser) {
                throw ApiException::notFound('User not found.');
            }

            if (
                $lockedUser['status'] !== 'active'
                || !empty($lockedUser['deleted_at'])
            ) {
                throw ApiException::forbidden(
                    'This account is inactive.'
                );
            }

            if (!hash_equals(
                $verifiedHash,
                (string) $lockedUser['password_hash']
            )) {
                throw ApiException::conflict(
                    'Your password has changed. Please sign in again.'
                );
            }

            $this->users->updatePassword(
                $id,
                $newPasswordHash
            );

            $this->users->setMustChangePassword($id, false);

            $this->tokens->deleteForUser($id);

            $this->activity->log(
                $id,
                'profile.password_change',
                'user',
                $id
            );
        });
    }

    private function normalizeUserUpdate(array $input): array
    {
        $data = [];

        foreach (['role', 'status'] as $field) {
            if (array_key_exists($field, $input)) {
                $data[$field] = $input[$field];
            }
        }
        foreach (['first_name', 'last_name'] as $field) {
            if (array_key_exists($field, $input)) {
                $data[$field] = $this->nullableTrim($input[$field]);
            }
        }
        foreach (['email', 'phone', 'membership_deal'] as $field) {
            if (array_key_exists($field, $input)) {
                $data[$field] = $this->nullableTrim($input[$field]);
            }
        }
        if (array_key_exists('must_change_password', $input)) {
            $data['must_change_password'] = filter_var($input['must_change_password'], FILTER_VALIDATE_BOOL) ? 1 : 0;
        }

        return $data;
    }

    private function nullableTrim(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }
}
