#!/usr/bin/env php
<?php

declare(strict_types=1);

use Befit\Database\Database;
use Befit\Security\ProductionSecurity;
use Befit\Service\NotificationContentService;
use Befit\Service\WebPushService;
use Befit\Service\WebPushSubscriptionValidator;
use Dotenv\Dotenv;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

Dotenv::createImmutable($root)->safeLoad();

$config = require $root . '/config/app.php';

ProductionSecurity::assertSafe($config);

date_default_timezone_set($config['app']['timezone']);

$pdo = (new Database($config['database']))->pdo();
$web = $config['web_push'] ?? [];
$run = in_array('--run', $argv, true);

// Dry run: no deliveries or database modifications.
if (!$run) {
    echo "DRY RUN - no delivery or database changes.\n";
    echo 'Web Push enabled: ' . (!empty($web['enabled']) ? 'yes' : 'no') . PHP_EOL;

    foreach ($pdo->query('SELECT status, COUNT(*) AS total FROM push_notification_queue GROUP BY status') as $row) {
        echo $row['status'] . ': ' . $row['total'] . PHP_EOL;
    }

    echo 'Subscriptions: ' . $pdo->query('SELECT COUNT(*) FROM web_push_subscriptions')->fetchColumn() . PHP_EOL;

    exit(0);
}

// Feature flag protection.
if (empty($web['enabled'])) {
    echo "Web Push disabled; no work performed.\n";
    exit(0);
}

$directory = dirname($config['logging']['file']);

if (!is_dir($directory)) {
    mkdir($directory, 0775, true);
}

$logger = new Logger('befit-web-push');
$logger->pushHandler(new StreamHandler(
    $config['logging']['file'],
    Level::Warning
));

$service = new WebPushService(
    $web,
    new WebPushSubscriptionValidator(),
    new NotificationContentService(),
    $logger
);

if (!$service->isEnabled()) {
    fwrite(STDERR, "Web Push configuration incomplete.\n");
    exit(1);
}

$batch = max(1, min(50, (int)($web['batch_size'] ?? 50)));
$maxAttempts = max(1, min(10, (int)($web['max_attempts'] ?? 3)));

// Prevent concurrent queue workers.
$lock = 'befit-wp-' . substr(
    hash('sha256', (string)$config['database']['name']),
    0,
    40
);

$stmt = $pdo->prepare('SELECT GET_LOCK(:name, 0)');
$stmt->execute(['name' => $lock]);

$lockAcquired = (int)$stmt->fetchColumn() === 1;
$stmt->closeCursor();

if (!$lockAcquired) {
    echo "Another worker is running or lock unavailable.\n";
    exit(0);
}

$stats = [
    'sent' => 0,
    'retry' => 0,
    'failed' => 0,
    'expired' => 0,
    'subscriptions_cleaned' => 0,
];

$deadline = microtime(true) + 40;

try {
    // Subscription lifetime is independent of normal API token expiry.
    // Explicit revocation is handled by the authentication/account services.
    $cleanup = $pdo->prepare("
        DELETE s
        FROM web_push_subscriptions s
        LEFT JOIN users u ON u.id = s.user_id
        LEFT JOIN auth_sessions a ON a.id = s.auth_session_id
        WHERE u.id IS NULL
            OR u.status <> 'active'
            OR u.deleted_at IS NOT NULL
            OR u.must_change_password = 1
            OR (
                s.auth_session_id IS NULL
                AND s.auth_token_hash IS NULL
            )
            OR (
                s.auth_session_id IS NOT NULL
                AND (
                    a.id IS NULL
                    OR a.user_id <> s.user_id
                    OR a.revoked_at IS NOT NULL
                    OR a.idle_expires_at <= CURRENT_TIMESTAMP
                    OR a.absolute_expires_at <= CURRENT_TIMESTAMP
                )
            )
    ");
    $cleanup->execute();
    $stats['subscriptions_cleaned'] = $cleanup->rowCount();

    // Recover jobs interrupted by a previous worker.
    $pdo->exec("
        UPDATE push_notification_queue
        SET status = 'pending',
            locked_at = NULL,
            lock_token = NULL
        WHERE status = 'processing'
    ");

    // Expire old jobs and jobs that reached the retry limit.
    $stmt = $pdo->prepare("
        UPDATE push_notification_queue
        SET status = 'failed',
            last_error = 'queue_expired_or_attempt_limit'
        WHERE status = 'pending'
            AND (
                attempts >= :max
                OR created_at < CURRENT_TIMESTAMP - INTERVAL 1 HOUR
            )
    ");

    $stmt->execute(['max' => $maxAttempts]);

    $stats['failed'] += $stmt->rowCount();

    // Find the next available queue item.
    $next = $pdo->prepare("
        SELECT id
        FROM push_notification_queue
        WHERE status = 'pending'
            AND available_at <= CURRENT_TIMESTAMP
        ORDER BY available_at, id
        LIMIT 1
    ");

    // Claim a queue item before processing.
    $claim = $pdo->prepare("
        UPDATE push_notification_queue
        SET status = 'processing',
            attempts = attempts + 1,
            locked_at = CURRENT_TIMESTAMP,
            lock_token = :token
        WHERE id = :id
            AND status = 'pending'
    ");

    // Verify subscription ownership and account status before delivery.
    $load = $pdo->prepare("
        SELECT
            q.id,
            q.attempts,
            q.notification_id,
            q.subscription_id,
            n.user_id,
            n.type,
            n.title,
            n.body,
            n.data,
            s.endpoint,
            s.endpoint_hash,
            s.p256dh,
            s.auth,
            s.language,
            s.auth_token_hash,
            s.auth_session_id
        FROM push_notification_queue q
        INNER JOIN notifications n
            ON n.id = q.notification_id
        INNER JOIN web_push_subscriptions s
            ON s.id = q.subscription_id
            AND s.user_id = n.user_id
        INNER JOIN users u
            ON u.id = n.user_id
            AND u.status = 'active'
            AND u.must_change_password = 0
            AND u.deleted_at IS NULL
            LEFT JOIN auth_sessions a
                ON a.id = s.auth_session_id
            WHERE q.id = :id
            AND q.status = 'processing'
            AND q.lock_token = :token
            AND (
            (
                s.auth_session_id IS NULL
                AND s.auth_token_hash IS NOT NULL
            )
            OR (
                s.auth_session_id IS NOT NULL
                AND a.id IS NOT NULL
                AND a.user_id = s.user_id
                AND a.revoked_at IS NULL
                AND a.idle_expires_at > CURRENT_TIMESTAMP
                AND a.absolute_expires_at > CURRENT_TIMESTAMP
            )
        )
    ");

    // Finalize a queue item or schedule another attempt.
    $finish = $pdo->prepare("
        UPDATE push_notification_queue
        SET status = :status,
            available_at = DATE_ADD(
                CURRENT_TIMESTAMP,
                INTERVAL :delay SECOND
            ),
            sent_at = CASE
                WHEN :accepted = 1 THEN CURRENT_TIMESTAMP
                ELSE NULL
            END,
            last_error = :error,
            locked_at = NULL,
            lock_token = NULL
        WHERE id = :id
            AND status = 'processing'
            AND lock_token = :token
    ");

    // Delete expired subscriptions only if their details have not changed.
    $delete = $pdo->prepare("
        DELETE FROM web_push_subscriptions
        WHERE id = :id
            AND user_id = :user
            AND endpoint_hash = :hash
            AND p256dh = :p256dh
            AND auth = :auth
            AND auth_token_hash <=> :auth_token_hash
            AND auth_session_id <=> :auth_session_id
    ");

    for ($i = 0; $i < $batch && microtime(true) < $deadline; $i++) {
        $next->execute();

        $id = $next->fetchColumn();

        $next->closeCursor();

        if ($id === false) {
            break;
        }

        $token = bin2hex(random_bytes(32));

        $claim->execute([
            'id' => $id,
            'token' => $token,
        ]);

        if ($claim->rowCount() !== 1) {
            continue;
        }

        $load->execute([
            'id' => $id,
            'token' => $token,
        ]);

        $row = $load->fetch();

        $load->closeCursor();

        $status = 'failed';
        $delay = 0;
        $error = 'subscription_or_account_invalid';

        if ($row !== false) {
            $data = json_decode(
                (string)($row['data'] ?? ''),
                true
            );

            $data = is_array($data) ? $data : [];
            $data['notification_id'] = (int)$row['notification_id'];

            $subscription = $row;
            $subscription['id'] = (int)$row['subscription_id'];

            $result = $service->send(
                $subscription,
                $row['type'],
                $row['title'],
                $row['body'],
                $data
            );

            if ($result['sent']) {
                // Successfully accepted by the push provider.
                $status = 'sent';
                $error = null;
            } elseif ($result['expired']) {
                // Remove subscriptions rejected as expired by the provider.
                $delete->execute([
                    'id' => $row['subscription_id'],
                    'user' => $row['user_id'],
                    'hash' => $row['endpoint_hash'],
                    'p256dh' => $row['p256dh'],
                    'auth' => $row['auth'],
                    'auth_token_hash' => $row['auth_token_hash'],
                    'auth_session_id' => $row['auth_session_id'],
                ]);

                if ($delete->rowCount() === 1) {
                    $stats['expired']++;

                    // FK cascade removes associated queue items.
                    continue;
                }

                $error = 'subscription_changed';
            } else {
                $error = $result['error'] ?? 'web_push_delivery_failed';

                if ($result['status'] !== null) {
                    $error .= ':http_' . (int)$result['status'];
                }

                // Retry temporary delivery failures.
                if (
                    $result['retryable']
                    && (int)$row['attempts'] < $maxAttempts
                ) {
                    $status = 'pending';
                    $delay = (int)$row['attempts'] === 1 ? 60 : 300;
                }
            }
        }

        $finish->execute([
            'status' => $status,
            'delay' => $delay,
            'accepted' => (int)($status === 'sent'),
            'error' => $error,
            'id' => $id,
            'token' => $token,
        ]);

        if ($finish->rowCount() === 1) {
            $stats[$status === 'pending' ? 'retry' : $status]++;
        }
    }

    echo json_encode(
        $stats,
        JSON_THROW_ON_ERROR
    ) . PHP_EOL;
} finally {
    // Always release the worker lock.
    $stmt = $pdo->prepare('SELECT RELEASE_LOCK(:name)');
    $stmt->execute(['name' => $lock]);
    $stmt->closeCursor();
}