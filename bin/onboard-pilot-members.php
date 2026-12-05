<?php

declare(strict_types=1);

use Befit\Database\Database;
use Befit\Repository\UserRepository;
use Befit\Security\PasswordHasher;
use Befit\Security\PasswordPolicy;
use Befit\Security\ProductionSecurity;
use Befit\Service\MailService;
use Befit\Support\MemberWelcomeEmail;
use Dotenv\Dotenv;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

Dotenv::createImmutable($root)->safeLoad();

$config = require $root . '/config/app.php';
ProductionSecurity::assertSafe($config);
date_default_timezone_set($config['app']['timezone']);

$options = getopt('', ['execute']);
$execute = isset($options['execute']);

$cc = [
    'andreaskaras20@gmail.com',
    'billvpt@icloud.com',
];

$file = $root . '/storage/import/pilot-members.txt';

if (!is_readable($file)) {
    fwrite(STDERR, "Pilot members file not found.\n");
    exit(1);
}

$lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

if ($lines === false) {
    fwrite(STDERR, "Cannot read pilot members file.\n");
    exit(1);
}

$emails = array_values(array_unique(array_filter(
    array_map(
        static fn(string $email): string => strtolower(trim($email)),
        $lines
    )
)));

if (count($emails) !== 19) {
    fwrite(STDERR, "Expected exactly 19 unique emails.\n");
    exit(1);
}

foreach ($emails as $email) {
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        fwrite(STDERR, "Invalid email: {$email}\n");
        exit(1);
    }

    if (in_array($email, $cc, true)) {
        fwrite(STDERR, "Admin email found in member list.\n");
        exit(1);
    }
}

$database = new Database($config['database']);
$pdo = $database->pdo();
$users = new UserRepository($pdo);

$lock = $pdo->query(
    "SELECT GET_LOCK('befit_pilot_onboarding', 0)"
);

if ((int) $lock->fetchColumn() !== 1) {
    fwrite(STDERR, "Another onboarding process is running.\n");
    exit(1);
}

$mail = new MailService(
    $config['mail']['enabled'],
    $config['mail']['host'],
    $config['mail']['port'],
    $config['mail']['encryption'],
    $config['mail']['username'],
    $config['mail']['password'],
    $config['mail']['from'],
    $config['mail']['from_name']
);

if (!$mail->isEnabled()) {
    fwrite(STDERR, "Mail service is disabled.\n");
    exit(1);
}

$policy = new PasswordPolicy(
    $config['auth']['password_min_length']
);

$hasher = new PasswordHasher(
    $config['auth']['argon_memory_kb'],
    $config['auth']['argon_time_cost'],
    $config['auth']['argon_threads'],
    $config['auth']['bcrypt_cost']
);

$adminCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM users
     WHERE role = 'admin'
     AND status = 'active'
     AND deleted_at IS NULL
     AND id IN (8, 9)"
)->fetchColumn();

$memberCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM users WHERE role = 'member'"
)->fetchColumn();

if ($adminCount !== 2 || $memberCount !== 0) {
    fwrite(STDERR, "Unexpected database state.\n");
    fwrite(STDERR, "Expected 2 active admins and 0 members.\n");
    exit(1);
}

foreach ($emails as $email) {
    if ($users->findByLogin($email)) {
        fwrite(STDERR, "User already exists: {$email}\n");
        exit(1);
    }
}

echo "BE-FIT Pilot Members Onboarding\n";
echo "================================\n";
echo "Mode: " . ($execute ? "EXECUTE" : "DRY RUN") . "\n";
echo "Members: " . count($emails) . "\n";
echo "Role: member\n";
echo "Status: active\n";
echo "Must change password: YES\n";
echo "CC: " . implode(', ', $cc) . "\n\n";

foreach ($emails as $index => $email) {
    printf("%02d. %s\n", $index + 1, $email);
}

if (!$execute) {
    echo "\nDry run completed. No changes were made.\n";
    exit(0);
}

umask(0077);

$logFile = $root . '/storage/logs/pilot-onboarding-'
    . date('Ymd-His') . '.log';

$log = static function (string $message) use ($logFile): void {
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $message;

    if (file_put_contents(
        $logFile,
        $line . PHP_EOL,
        FILE_APPEND | LOCK_EX
    ) === false) {
        throw new RuntimeException("Unable to write onboarding log.");
    }

    echo $line . PHP_EOL;
};

$log("Pilot onboarding started.");

$created = 0;
$sentCount = 0;

foreach ($emails as $index => $email) {
    $id = null;

    try {
        $password = 'Bf!' . bin2hex(random_bytes(12)) . '7';

        if ($policy->errors($password) !== []) {
            throw new RuntimeException("Password policy failed.");
        }

        $id = $users->create([
            'role' => 'member',
            'first_name' => null,
            'last_name' => null,
            'email' => $email,
            'phone' => null,
            'membership_deal' => null,
            'password_hash' => $hasher->hash($password),
            'status' => 'active',
            'must_change_password' => 1,
        ]);

        $created++;

        $log("CREATED | ID={$id} | {$email}");

        $user = $users->findById($id);

        if (
            !$user ||
            !$hasher->verify(
                $password,
                (string) $user['password_hash']
            )
        ) {
            throw new RuntimeException("Password verification failed.");
        }

        $sent = $mail->sendHtml(
            $email,
            MemberWelcomeEmail::subject(),
            MemberWelcomeEmail::html($email, $password),
            MemberWelcomeEmail::text($email, $password),
            $cc
        );

        if (!$sent) {
            throw new RuntimeException("SMTP delivery failed.");
        }

        $sentCount++;

        $log("SENT | ID={$id} | {$email}");

        unset($password, $user);

        if ($index < count($emails) - 1) {
            sleep(2);
        }

    } catch (Throwable $e) {
        $log(
            "FAILED | ID=" . ($id ?? 'NONE') .
            " | {$email} | {$e->getMessage()}"
        );

        $log("Batch stopped. Manual review required.");
        $log("Created: {$created}");
        $log("Emails accepted by SMTP: {$sentCount}");

        exit(1);
    }
}

$log("Pilot onboarding completed.");
$log("Members created: {$created}");
$log("Emails accepted by SMTP: {$sentCount}");

echo "\nLog file: {$logFile}\n";
