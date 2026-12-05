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

$email = 'michalis_arapis@yahoo.com';

$database = new Database($config['database']);
$users = new UserRepository($database->pdo());

if ($users->findByLogin($email)) {
    fwrite(STDERR, "User already exists. Aborting.\n");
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
    fwrite(STDERR, "Mail service is disabled. Aborting.\n");
    exit(1);
}

$policy = new PasswordPolicy(
    $config['auth']['password_min_length']
);

$password = 'Bf!' . bin2hex(random_bytes(12)) . '7';

if ($policy->errors($password) !== []) {
    fwrite(STDERR, "Password policy validation failed.\n");
    exit(1);
}

$hasher = new PasswordHasher(
    $config['auth']['argon_memory_kb'],
    $config['auth']['argon_time_cost'],
    $config['auth']['argon_threads'],
    $config['auth']['bcrypt_cost']
);

$options = getopt('', ['execute']);

echo "BE-FIT Pilot Member Onboarding\n";
echo "=============================\n";
echo "Email: {$email}\n";
echo "Role: member\n";
echo "Status: active\n";
echo "Must change password: YES\n";

if (!isset($options['execute'])) {
    echo "\nDry run only. No changes were made.\n";
    exit(0);
}

try {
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
} catch (Throwable $e) {
    fwrite(STDERR, "User creation failed.\n");
    exit(1);
}

echo "Member created successfully. ID: {$id}\n";

$user = $users->findById($id);

if (!$user || !$hasher->verify(
    $password,
    (string) $user['password_hash']
)) {
    fwrite(STDERR, "Password verification failed.\n");
    exit(1);
}

echo "Password verification: OK\n";

try {
    $sent = $mail->sendHtml(
        $email,
        MemberWelcomeEmail::subject(),
        MemberWelcomeEmail::html($email, $password),
        MemberWelcomeEmail::text($email, $password),
        [
            'andreaskaras20@gmail.com',
            'billvpt@icloud.com'
        ]
    );
} catch (Throwable $e) {
    $sent = false;
}

if (!$sent) {
    fwrite(STDERR, "Email delivery failed.\n");
    fwrite(STDERR, "Member exists with ID: {$id}\n");
    fwrite(STDERR, "Do not rerun. Password recovery is required.\n");
    exit(1);
}

echo "Welcome email sent successfully to {$email}\n";
echo "Pilot onboarding completed.\n";
