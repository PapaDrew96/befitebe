<?php

declare(strict_types=1);

namespace Befit\Service;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Psr\Log\LoggerInterface;
use Throwable;

final class WebPushService
{
    private ?WebPush $client = null;

    public function __construct(
        private readonly array $config,
        private readonly WebPushSubscriptionValidator $validator,
        // Retained for compatibility with the existing bootstrap and worker.
        private readonly NotificationContentService $content,
        private readonly LoggerInterface $logger
    ) {}

    public function isEnabled(): bool
    {
        return !empty($this->config['enabled'])
            && !empty($this->config['subject'])
            && !empty($this->config['public_key'])
            && !empty($this->config['private_key']);
    }

    public function publicKey(): string
    {
        return $this->isEnabled()
            ? (string)$this->config['public_key']
            : '';
    }

    private function client(): WebPush
    {
        if ($this->client !== null) {
            return $this->client;
        }

        $http = new Client([
            'timeout' => 10,
            'connect_timeout' => 5,
            'allow_redirects' => false,
            'verify' => true,
            'http_errors' => false,
        ]);

        $factory = new HttpFactory();

        $this->client = new WebPush(
            [
                'VAPID' => [
                    'subject' => $this->config['subject'],
                    'publicKey' => $this->config['public_key'],
                    'privateKey' => $this->config['private_key'],
                ],
            ],
            [
                'TTL' => (int)($this->config['ttl'] ?? 3600),
                'urgency' => 'normal',
            ],
            $http,
            $factory,
            $factory
        );

        return $this->client;
    }

    public function send(
        array $subscription,
        string $type,
        string $title,
        string $body,
        array $data = []
    ): array {
        $result = [
            'sent' => false,
            'expired' => false,
            'retryable' => false,
            'status' => null,
            'error' => null,
        ];

        if (!$this->isEnabled()) {
            $result['error'] = 'web_push_disabled';
            return $result;
        }

        try {
            $this->validator->validateEndpoint(
                (string)($subscription['endpoint'] ?? '')
            );

            $this->validator->validateKeys(
                (string)($subscription['p256dh'] ?? ''),
                (string)($subscription['auth'] ?? '')
            );
        } catch (\InvalidArgumentException $e) {
            $result['error'] = 'invalid_subscription';
            return $result;
        }

        try {
            $language = ($subscription['language'] ?? 'el') === 'en'
                ? 'en'
                : 'el';

            // Never send personal booking/payment content outside the app.
            // Preserve a generic notification and a safe route for older workers.
            $payload = json_encode([
                'title' => 'BE-FIT Training Center',
                'body' => $language === 'en'
                    ? 'You have a new notification. Open BE-FIT to view it.'
                    : 'Έχεις μια νέα ειδοποίηση. Άνοιξε το BE-FIT για να τη δεις.',
                'route' => '#/notifications',
                'notification_id' => isset($data['notification_id'])
                    ? (int)$data['notification_id']
                    : null,
                'language' => $language,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

            $target = Subscription::create([
                'endpoint' => $subscription['endpoint'],
                'keys' => [
                    'p256dh' => $subscription['p256dh'],
                    'auth' => $subscription['auth'],
                ],
                'contentEncoding' => 'aes128gcm',
            ]);

            $report = $this->client()->sendOneNotification(
                $target,
                $payload
            );

            $status = $report->getResponse()?->getStatusCode();

            $result['sent'] = $report->isSuccess();
            $result['status'] = $status;
            $result['expired'] = $report->isSubscriptionExpired();

            if (!$result['sent']) {
                $result['retryable'] = !$result['expired'] && (
                    $status === null ||
                    $status === 408 ||
                    $status === 429 ||
                    $status >= 500
                );
                $result['error'] = 'web_push_delivery_failed';

                $this->logger->warning('Web Push delivery failed.', [
                    'subscription_id' => $subscription['id'] ?? null,
                    'status' => $status,
                    'expired' => $result['expired'],
                    'retryable' => $result['retryable'],
                ]);
            }
        } catch (Throwable $e) {
            $result['retryable'] = true;
            $result['error'] = 'web_push_exception';

            $this->logger->error('Web Push exception.', [
                'subscription_id' => $subscription['id'] ?? null,
                'exception' => get_class($e),
            ]);
        }

        return $result;
    }
}
