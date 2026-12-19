<?php

declare(strict_types=1);

use Befit\Database\Database;
use Befit\Repository\UserRepository;
use Befit\Security\PasswordHasher;
use Befit\Security\PasswordPolicy;
use Befit\Security\ProductionSecurity;
use Dotenv\Dotenv;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

Dotenv::createImmutable($root)->safeLoad();

$config = require $root . '/config/app.php';
ProductionSecurity::assertSafe($config);

date_default_timezone_set('Europe/Athens');

$options = getopt('', ['execute', 'limit:']);
$execute = isset($options['execute']);

$limit = null;

if (isset($options['limit'])) {
    $limit = filter_var(
        $options['limit'],
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($limit === false) {
        fwrite(STDERR, "Invalid limit.\n");
        exit(1);
    }
}

$scheduledAt = '2027-01-01 09:00:00';

$excludedEmails = [
    'andreaskaras20@gmail.com',
    'billvpt@icloud.com',
    'billv.pt@gmail.com',
];

$file = $root . '/storage/import/fitmails.txt';

if (!is_readable($file)) {
    fwrite(STDERR, "Members file not found.\n");
    exit(1);
}

$content = file_get_contents($file);

if ($content === false) {
    fwrite(STDERR, "Cannot read members file.\n");
    exit(1);
}

$emails = preg_split('/[,\r\n]+/', $content);

$emails = array_values(array_unique(array_filter(
    array_map(
        static fn(string $email): string => strtolower(trim($email)),
        $emails
    )
)));

sort($emails);

if ($emails === []) {
    fwrite(STDERR, "Members file is empty.\n");
    exit(1);
}

foreach ($emails as $email) {
    if (
        !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        strlen($email) > 190
    ) {
        fwrite(STDERR, "Invalid email: {$email}\n");
        exit(1);
    }
}

$database = new Database($config['database']);
$pdo = $database->pdo();
$users = new UserRepository($pdo);

$lock = $pdo->query(
    "SELECT GET_LOCK('befit_member_onboarding', 0)"
);

if ((int) $lock->fetchColumn() !== 1) {
    fwrite(STDERR, "Another onboarding process is running.\n");
    exit(1);
}

$existingStmt = $pdo->prepare(
    'SELECT id, role, status, deleted_at
     FROM users
     WHERE email = :email
     LIMIT 1'
);

$queueStmt = $pdo->prepare(
    'SELECT id, status
     FROM member_onboarding_queue
     WHERE email = :email
     LIMIT 1'
);

$newEmails = [];
$existingCount = 0;
$excludedCount = 0;
$queuedCount = 0;

foreach ($emails as $email) {
    if (in_array($email, $excludedEmails, true)) {
        $excludedCount++;
        continue;
    }

    $queueStmt->execute(['email' => $email]);

    if ($queueStmt->fetch()) {
        $queuedCount++;
        continue;
    }

    $existingStmt->execute(['email' => $email]);

    if ($existingStmt->fetch()) {
        $existingCount++;
        continue;
    }

    $newEmails[] = $email;
}
$totalNewMembers = count($newEmails);

if ($limit !== null) {
    $newEmails = array_slice($newEmails, 0, $limit);
}
echo "BE-FIT Member Launch Onboarding\n";
echo "================================\n";
echo "Mode: " . ($execute ? "EXECUTE" : "DRY RUN") . "\n";
echo "Unique emails: " . count($emails) . "\n";
echo "Existing users: {$existingCount}\n";
echo "Excluded emails: {$excludedCount}\n";
echo "Already queued: {$queuedCount}\n";
echo "Total new members: {$totalNewMembers}\n";
echo "Members in current batch: " . count($newEmails) . "\n";
echo "Scheduled at: {$scheduledAt}\n";
echo "Email sending: DISABLED\n";
echo "Must change password: YES\n\n";

if (!$execute) {
    echo "Dry run completed. No changes were made.\n";
    exit(0);
}

if ($newEmails === []) {
    echo "No new members to create.\n";
    exit(0);
}

if (!extension_loaded('sodium')) {
    fwrite(STDERR, "PHP Sodium is required.\n");
    exit(1);
}

umask(0077);

$keyFile = $root . '/storage/secrets/member-onboarding.key';

if (!is_readable($keyFile)) {
    fwrite(STDERR, "Onboarding encryption key not found.\n");
    exit(1);
}

$keyContent = file_get_contents($keyFile);

if ($keyContent === false) {
    fwrite(STDERR, "Cannot read encryption key.\n");
    exit(1);
}

$key = base64_decode(trim($keyContent), true);

if (
    $key === false ||
    strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES
) {
    fwrite(STDERR, "Invalid encryption key.\n");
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

$insertQueue = $pdo->prepare(
    'INSERT INTO member_onboarding_queue
        (user_id, email, encrypted_password, status, scheduled_at)
     VALUES
        (:user_id, :email, :encrypted_password, :status, :scheduled_at)'
);

$created = 0;
$failed = 0;

foreach ($newEmails as $email) {
    $password = null;

    try {
        $password = 'Bf!' . bin2hex(random_bytes(12)) . '7';

        if ($policy->errors($password) !== []) {
            throw new RuntimeException("Password policy failed.");
        }

        $nonce = random_bytes(
            SODIUM_CRYPTO_SECRETBOX_NONCEBYTES
        );

        $encryptedPassword = base64_encode(
            $nonce . sodium_crypto_secretbox(
                $password,
                $nonce,
                $key
            )
        );

        $id = $database->transaction(function () use (
            $users,
            $hasher,
            $insertQueue,
            $email,
            $password,
            $encryptedPassword,
            $scheduledAt
        ): int {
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

            $user = $users->findById($id);

            if (
                !$user ||
                !$hasher->verify(
                    $password,
                    (string) $user['password_hash']
                )
            ) {
                throw new RuntimeException(
                    "Password verification failed."
                );
            }

            $insertQueue->execute([
                'user_id' => $id,
                'email' => $email,
                'encrypted_password' => $encryptedPassword,
                'status' => 'pending',
                'scheduled_at' => $scheduledAt,
            ]);

            return $id;
        });

        $created++;

        echo "CREATED | ID={$id} | {$email}\n";

    } catch (Throwable $e) {
        $failed++;

        fwrite(
            STDERR,
            "FAILED | {$email} | Manual review required.\n"
        );

        break;

    } finally {
        if (is_string($password)) {
            sodium_memzero($password);
        }
    }
}

sodium_memzero($key);

echo "\nOnboarding preparation completed.\n";
echo "Created: {$created}\n";
echo "Failed: {$failed}\n";
echo "Emails sent: 0\n";

exit($failed > 0 ? 1 : 0);