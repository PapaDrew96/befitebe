#!/usr/bin/env php
<?php

declare(strict_types=1);

use Befit\Database\Database;
use Befit\Repository\NotificationRepository;
use Befit\Repository\PushNotificationQueueRepository;
use Befit\Repository\PushDeviceRepository;
use Befit\Security\ProductionSecurity;
use Befit\Service\FcmService;
use Befit\Service\NotificationContentService;
use Befit\Service\NotificationDispatcher;
use Befit\Service\PushNotificationService;
use Dotenv\Dotenv;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
Dotenv::createImmutable($root)->safeLoad();
$config = require $root . '/config/app.php';
ProductionSecurity::assertSafe($config);
date_default_timezone_set($config['app']['timezone']);

$logDirectory = dirname($config['logging']['file']);
if (!is_dir($logDirectory)) {
    mkdir($logDirectory, 0775, true);
}

$levels = [
    'debug' => Level::Debug,
    'info' => Level::Info,
    'notice' => Level::Notice,
    'warning' => Level::Warning,
    'error' => Level::Error,
    'critical' => Level::Critical,
    'alert' => Level::Alert,
    'emergency' => Level::Emergency,
];
$logLevel = $levels[strtolower($config['logging']['level'])] ?? Level::Info;
$logger = new Logger('befit-announcements');
$logger->pushHandler(new StreamHandler($config['logging']['file'], $logLevel));

$database = new Database($config['database']);
$pdo = $database->pdo();
$notificationRepository = new NotificationRepository($pdo);
$pushDeviceRepository = new PushDeviceRepository($pdo);
$fcmService = new FcmService(
    $config['push']['enabled'],
    $config['push']['firebase_credentials_path'],
    $config['push']['firebase_project_id'],
    $logger
);
$pushNotificationService = new PushNotificationService(
    $pushDeviceRepository,
    $fcmService,
    new NotificationContentService(),
    $logger
);
$notifications = new NotificationDispatcher(
    $database,
    $notificationRepository,
    $pushNotificationService,
    !empty($config['web_push']['enabled'])
        ? new PushNotificationQueueRepository($pdo)
        : null
);

$run = in_array('--run', $argv, true);
$now = (new DateTimeImmutable())->format('Y-m-d H:i:s');

$stmt = $pdo->prepare(
    "SELECT id
     FROM announcements
     WHERE is_active = 1
       AND starts_at <= :now_start
       AND (expires_at IS NULL OR expires_at >= :now_end)
       AND notifications_dispatched_at IS NULL
     ORDER BY starts_at ASC, id ASC
     LIMIT 20"
);

$stmt->execute([
    'now_start' => $now,
    'now_end' => $now,
]);

$ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

if (!$run) {
    echo 'Pending announcements: ' . count($ids) . PHP_EOL;
    echo "Dry run. Use --run to dispatch.\n";
    exit(0);
}

$processed = 0;
$created = 0;

foreach ($ids as $announcementId) {
    $count = $database->transaction(function () use (
        $pdo,
        $notifications,
        $announcementId
    ): ?int {
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');

        $stmt = $pdo->prepare(
            "SELECT *
             FROM announcements
             WHERE id = :id
               AND is_active = 1
               AND starts_at <= :now_start
               AND (expires_at IS NULL OR expires_at >= :now_end)
               AND notifications_dispatched_at IS NULL
             FOR UPDATE"
        );

        $stmt->execute([
            'id' => $announcementId,
            'now_start' => $now,
            'now_end' => $now,
        ]);

        $announcement = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$announcement) {
            return null;
        }

        $userIds = $pdo->query(
            "SELECT id
             FROM users
             WHERE status = 'active'
               AND deleted_at IS NULL
               AND must_change_password = 0"
        )->fetchAll(PDO::FETCH_COLUMN);

        foreach ($userIds as $userId) {
            $notifications->create(
                (int) $userId,
                'announcement_published',
                'New BE-FIT announcement',
                'A new announcement is available in BE-FIT.',
                [
                    'announcement_id' => (int) $announcementId,
                    'route' => '#/notifications',
                ]
            );
        }

        $stmt = $pdo->prepare(
            "UPDATE announcements
             SET notifications_dispatched_at = :now
             WHERE id = :id"
        );

        $stmt->execute([
            'now' => $now,
            'id' => $announcementId,
        ]);

        return count($userIds);
    });

    if ($count !== null) {
        $processed++;
        $created += $count;
    }
}

echo json_encode([
    'announcements_processed' => $processed,
    'notifications_created' => $created,
], JSON_UNESCAPED_UNICODE) . PHP_EOL;