<?php

declare(strict_types=1);

namespace Befit\Service;

use Befit\Database\Database;
use Befit\Exception\ApiException;
use Befit\Repository\WebPushSubscriptionRepository;
use InvalidArgumentException;

final class WebPushSubscriptionService
{
    public function __construct(
        private readonly Database $database,
        private readonly WebPushSubscriptionRepository $subscriptions,
        private readonly WebPushSubscriptionValidator $validator,
        private readonly WebPushService $webPush
    ) {}

    public function config(): array
    {
        return [
            'enabled' => $this->webPush->isEnabled(),
            'public_key' => $this->webPush->publicKey(),
        ];
    }

    public function register(
        int $userId,
        string $tokenHash,
        array $input
    ): array {
        if (!$this->webPush->isEnabled()) {
            throw ApiException::forbidden('Web Push is disabled.');
        }

        if (!preg_match('/^[a-f0-9]{64}$/D', $tokenHash)) {
            throw ApiException::unauthorized('Invalid session.');
        }

        $endpoint = is_string($input['endpoint'] ?? null)
            ? $input['endpoint'] : '';

        $keys = is_array($input['keys'] ?? null)
            ? $input['keys'] : [];

        $p256dh = is_string($keys['p256dh'] ?? null)
            ? $keys['p256dh'] : '';

        $auth = is_string($keys['auth'] ?? null)
            ? $keys['auth'] : '';

        $language = is_string($input['language'] ?? null)
            ? strtolower($input['language']) : 'el';

        if (!in_array($language, ['el', 'en'], true)) {
            throw ApiException::validation([
                'language' => ['Language must be el or en.'],
            ]);
        }

        try {
            $this->validator->validateEndpoint($endpoint);
        } catch (InvalidArgumentException $e) {
            throw ApiException::validation([
                'endpoint' => [$e->getMessage()],
            ]);
        }

        try {
            $this->validator->validateKeys($p256dh, $auth);
        } catch (InvalidArgumentException $e) {
            throw ApiException::validation([
                'keys' => [$e->getMessage()],
            ]);
        }
        $rebindOnly = ($input['rebind_only'] ?? false) === true;
        $this->database->transaction(function () use (
            $userId,
            $tokenHash,
            $endpoint,
            $p256dh,
            $auth,
            $language,
            $rebindOnly,
        ): void {
            $registered = $this->subscriptions->registerForSession(
                $userId,
                $tokenHash,
                $endpoint,
                $p256dh,
                $auth,
                $language,
                $rebindOnly
            );

            if (!$registered) {
                throw ApiException::validation([
                    'endpoint' => [
                        'Subscription belongs to another account. Create a new browser subscription.',
                    ],
                ]);
            }
        });

        return [
            'registered' => true,
            'language' => $language,
        ];
    }

    public function unregister(int $userId, array $input): array
    {
        $endpoint = is_string($input['endpoint'] ?? null)
            ? $input['endpoint'] : '';

        if ($endpoint === '' || strlen($endpoint) > 2048) {
            throw ApiException::validation([
                'endpoint' => ['Invalid push endpoint.'],
            ]);
        }

        $this->subscriptions->deleteForUserAndEndpoint(
            $userId,
            $endpoint
        );

        return [
            'registered' => false,
        ];
    }

    public function unregisterSession(
        int $userId,
        string $tokenHash
    ): void {
        $this->subscriptions->deleteForSession(
            $userId,
            $tokenHash
        );
    }

    public function status(int $userId, array $input): array
    {
        $endpoint = is_string($input['endpoint'] ?? null)
            ? $input['endpoint']
            : '';

        try {
            $this->validator->validateEndpoint($endpoint);
        } catch (InvalidArgumentException $e) {
            throw ApiException::validation([
                'endpoint' => [$e->getMessage()],
            ]);
        }

        return [
            'enabled' => $this->webPush->isEnabled(),
            'registered' => $this->subscriptions->isRegisteredForUser(
                $userId,
                $endpoint
            ),
        ];
    }
}
