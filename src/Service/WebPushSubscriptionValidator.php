<?php

declare(strict_types=1);

namespace Befit\Service;

use InvalidArgumentException;

final class WebPushSubscriptionValidator
{
    public function validateEndpoint(string $endpoint): void
    {
        if (strlen($endpoint) > 2048 ||
            preg_match('/[\x00-\x20\x7f]/', $endpoint) ||
            str_contains($endpoint, '\\') ||
            !filter_var($endpoint, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException('Invalid push endpoint.');
        }

        $parts = parse_url($endpoint);

        if ($parts === false ||
            ($parts['scheme'] ?? '') !== 'https' ||
            isset($parts['user']) ||
            isset($parts['pass']) ||
            isset($parts['fragment']) ||
            (isset($parts['port']) && $parts['port'] !== 443)) {
            throw new InvalidArgumentException('Invalid push endpoint.');
        }

        $host = strtolower($parts['host'] ?? '');

        $allowedHosts = [
            'fcm.googleapis.com',
            'updates.push.services.mozilla.com',
            'web.push.apple.com',
        ];

        $allowed = in_array($host, $allowedHosts, true)
            || str_ends_with($host, '.push.apple.com')
            || str_ends_with($host, '.notify.windows.com');

        if (!$allowed) {
            throw new InvalidArgumentException(
                'Unsupported push service.'
            );
        }
    }

    public function validateKeys(
        string $p256dh,
        string $auth
    ): void {
        $publicKey = $this->decode($p256dh);
        $authKey = $this->decode($auth);

        if (strlen($publicKey) !== 65 ||
            ord($publicKey[0]) !== 4) {
            throw new InvalidArgumentException(
                'Invalid subscription public key.'
            );
        }

        if (strlen($authKey) !== 16) {
            throw new InvalidArgumentException(
                'Invalid subscription authentication key.'
            );
        }
    }

    private function decode(string $value): string
    {
        if (strlen($value) > 255 ||
            !preg_match('/^[A-Za-z0-9_-]+={0,2}$/D', $value)) {
            throw new InvalidArgumentException('Invalid push key.');
        }

        $decoded = base64_decode(
            strtr($value, '-_', '+/'),
            true
        );

        if ($decoded === false) {
            throw new InvalidArgumentException('Invalid push key.');
        }

        return $decoded;
    }
}
