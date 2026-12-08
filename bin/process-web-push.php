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

if (!$run) {
    echo "DRY RUN - no delivery or database changes.\n";
    echo 'Web Push enabled: ' . (!empty($web['enabled']) ? 'yes' : 'no') . PHP_EOL;
    foreach ($pdo->query('SELECT status, COUNT(*) AS total FROM push_notification_queue GROUP BY status') as $row) {
        echo $row['status'] . ': ' . $row['total'] . PHP_EOL;
    }
    echo 'Subscriptions: ' . $pdo->query('SELECT COUNT(*) FROM web_push_subscriptions')->fetchColumn() . PHP_EOL;
    exit(0);
}
if (empty($web['enabled'])) {
    echo "Web Push disabled; no work performed.\n";
    exit(0);
}
$directory = dirname($config['logging']['file']);
if (!is_dir($directory)) {
    mkdir($directory, 0775, true);
}
$logger = new Logger('befit-web-push');
$logger->pushHandler(new StreamHandler($config['logging']['file'], Level::Warning));
$service = new WebPushService($web, new WebPushSubscriptionValidator(), new NotificationContentService(), $logger);
if (!$service->isEnabled()) {
    fwrite(STDERR, "Web Push configuration incomplete.\n");
    exit(1);
}
$batch = max(1, min(50, (int)($web['batch_size'] ?? 50)));
$maxAttempts = max(1, min(10, (int)($web['max_attempts'] ?? 3)));
$lock = 'befit-wp-' . substr(hash('sha256', (string)$config['database']['name']), 0, 40);
$stmt = $pdo->prepare('SELECT GET_LOCK(:name, 0)');
$stmt->execute(['name' => $lock]);
if ((int)$stmt->fetchColumn() !== 1) {
    echo "Another worker is running or lock unavailable.\n";
    exit(0);
}
$stats = ['sent' => 0, 'retry' => 0, 'failed' => 0, 'expired' => 0];
$deadline = microtime(true) + 40;
try {
    // Under the exclusive worker lock, remaining processing jobs are interrupted attempts.
    $pdo->exec("UPDATE push_notification_queue SET status='pending', locked_at=NULL, lock_token=NULL WHERE status='processing'");
    $stmt = $pdo->prepare("UPDATE push_notification_queue SET status='failed', last_error='queue_expired_or_attempt_limit' WHERE status='pending' AND (attempts >= :max OR created_at < CURRENT_TIMESTAMP - INTERVAL 1 HOUR)");
    $stmt->execute(['max' => $maxAttempts]);
    $next = $pdo->prepare("SELECT id FROM push_notification_queue WHERE status='pending' AND available_at <= CURRENT_TIMESTAMP ORDER BY available_at,id LIMIT 1");
    $claim = $pdo->prepare("UPDATE push_notification_queue SET status='processing', attempts=attempts+1, locked_at=CURRENT_TIMESTAMP, lock_token=:token WHERE id=:id AND status='pending'");
    $load = $pdo->prepare("SELECT q.id,q.attempts,q.notification_id,q.subscription_id,n.user_id,n.type,n.title,n.body,n.data,s.endpoint,s.endpoint_hash,s.p256dh,s.auth,s.language FROM push_notification_queue q JOIN notifications n ON n.id=q.notification_id JOIN web_push_subscriptions s ON s.id=q.subscription_id AND s.user_id=n.user_id JOIN users u ON u.id=n.user_id AND u.status='active' WHERE q.id=:id AND q.status='processing' AND q.lock_token=:token");
    $finish = $pdo->prepare("UPDATE push_notification_queue SET status=:status, available_at=DATE_ADD(CURRENT_TIMESTAMP, INTERVAL :delay SECOND), sent_at=CASE WHEN :accepted=1 THEN CURRENT_TIMESTAMP ELSE NULL END, last_error=:error, locked_at=NULL, lock_token=NULL WHERE id=:id AND status='processing' AND lock_token=:token");
    $delete = $pdo->prepare('DELETE FROM web_push_subscriptions WHERE id=:id AND user_id=:user AND endpoint_hash=:hash AND p256dh=:p256dh AND auth=:auth');
    for ($i = 0; $i < $batch && microtime(true) < $deadline; $i++) {
        $next->execute();
        $id = $next->fetchColumn();
        $next->closeCursor();
        if ($id === false) break;
        $token = bin2hex(random_bytes(32));
        $claim->execute(['id' => $id, 'token' => $token]);
        if ($claim->rowCount() !== 1) continue;
        $load->execute(['id' => $id, 'token' => $token]);
        $row = $load->fetch();
        $load->closeCursor();
        $status = 'failed';
        $delay = 0;
        $error = 'subscription_owner_changed_or_inactive';
        if ($row !== false) {
            $data = json_decode((string)($row['data'] ?? ''), true);
            $data = is_array($data) ? $data : [];
            $data['notification_id'] = (int)$row['notification_id'];
            $subscription = $row;
            $subscription['id'] = (int)$row['subscription_id'];
            $result = $service->send($subscription, $row['type'], $row['title'], $row['body'], $data);
            if ($result['sent']) {
                $status = 'sent';
                $error = null;
            } elseif ($result['expired']) {
                $delete->execute(['id' => $row['subscription_id'], 'user' => $row['user_id'], 'hash' => $row['endpoint_hash'], 'p256dh' => $row['p256dh'], 'auth' => $row['auth']]);
                if ($delete->rowCount() === 1) {
                    $stats['expired']++;
                    continue; // FK cascade also removes queued deliveries for this subscription.
                }
                $error = 'subscription_changed';
            } else {
                $error = $result['error'] ?? 'web_push_delivery_failed';
                if ($result['status'] !== null) $error .= ':http_' . (int)$result['status'];
                if ($result['retryable'] && (int)$row['attempts'] < $maxAttempts) {
                    $status = 'pending';
                    $delay = (int)$row['attempts'] === 1 ? 60 : 300;
                }
            }
        }
        $finish->execute(['status' => $status, 'delay' => $delay, 'accepted' => (int)($status === 'sent'), 'error' => $error, 'id' => $id, 'token' => $token]);
        $stats[$status === 'pending' ? 'retry' : $status]++;
    }
    echo json_encode($stats, JSON_THROW_ON_ERROR) . PHP_EOL;
} finally {
    $stmt = $pdo->prepare('SELECT RELEASE_LOCK(:name)');
    $stmt->execute(['name' => $lock]);
}
