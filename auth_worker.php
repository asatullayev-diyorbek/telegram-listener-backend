#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

(Dotenv\Dotenv::createImmutable(__DIR__))->load();

date_default_timezone_set($_ENV['APP_TIMEZONE'] ?? 'Asia/Tashkent');

$opts = getopt('', ['account:']);
$slug = trim($opts['account'] ?? '');

if ($slug === '') {
    fwrite(STDERR, "Usage: php auth_worker.php --account=<slug>\n");
    exit(1);
}

// ── Helpers ────────────────────────────────────────────────────

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $_ENV['DB_HOST'] ?? 'localhost',
            $_ENV['DB_PORT'] ?? '3306',
            $_ENV['DB_NAME'] ?? 'telegram_listener',
        );
        $pdo = new PDO($dsn, $_ENV['DB_USER'] ?? 'root', $_ENV['DB_PASS'] ?? '', [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }
    return $pdo;
}

function ipcDir(string $slug): string
{
    $dir = __DIR__ . "/storage/auth/$slug";
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    return $dir;
}

function writeStatus(string $slug, string $step, string $msg = ''): void
{
    file_put_contents(
        ipcDir($slug) . '/status.json',
        json_encode(['step' => $step, 'message' => $msg, 'ts' => time()]),
    );
}

function readInput(string $slug): ?array
{
    $file = ipcDir($slug) . '/input.json';
    if (!file_exists($file)) {
        return null;
    }
    $data = json_decode((string) file_get_contents($file), true);
    unlink($file);
    return is_array($data) ? $data : null;
}

function setDbStatus(string $slug, string $status, string $error = ''): void
{
    db()->prepare('UPDATE accounts SET status = ?, error_msg = ? WHERE slug = ?')
        ->execute([$status, $error ?: null, $slug]);
}

function waitInput(string $slug, string $type, int $seconds = 300): ?string
{
    for ($i = 0; $i < $seconds; $i++) {
        sleep(1);
        $input = readInput($slug);
        if ($input && ($input['type'] ?? '') === $type) {
            return (string) $input['value'];
        }
    }
    return null;
}

// ── Main ───────────────────────────────────────────────────────

$stmt = db()->prepare('SELECT * FROM accounts WHERE slug = ?');
$stmt->execute([$slug]);
$account = $stmt->fetch();

if (!$account) {
    fwrite(STDERR, "Account not found: $slug\n");
    exit(1);
}

$sessionPath = __DIR__ . "/sessions/{$slug}.madeline";

$settings = new \danog\MadelineProto\Settings;
$settings->getAppInfo()
    ->setApiId((int) $_ENV['TELEGRAM_API_ID'])
    ->setApiHash($_ENV['TELEGRAM_API_HASH'])
    ->setDeviceModel($_ENV['TELEGRAM_DEVICE_NAME'] ?? 'MadelineProto');
$settings->getLogger()
    ->setType(\danog\MadelineProto\Logger::FILE_LOGGER)
    ->setExtra(__DIR__ . "/storage/logs/auth-{$slug}.log")
    ->setLevel(\danog\MadelineProto\Logger::LEVEL_WARNING);

try {
    $api = new \danog\MadelineProto\API($sessionPath, $settings);

    writeStatus($slug, 'sending_code');
    setDbStatus($slug, 'pending_code');

    $api->phoneLogin($account['phone']);

    writeStatus($slug, 'waiting_code');

    $code = waitInput($slug, 'code');
    if ($code === null) {
        writeStatus($slug, 'error', 'Kod kiritish vaqti tugadi (5 daqiqa)');
        setDbStatus($slug, 'error', 'Code input timeout');
        exit(1);
    }

    try {
        $api->completePhoneLogin($code);
    } catch (\danog\MadelineProto\RPCErrorException $e) {
        if ($e->rpc === 'SESSION_PASSWORD_NEEDED') {
            writeStatus($slug, 'waiting_2fa');
            setDbStatus($slug, 'pending_2fa');

            $password = waitInput($slug, 'password');
            if ($password === null) {
                writeStatus($slug, 'error', '2FA parol kiritish vaqti tugadi');
                setDbStatus($slug, 'error', '2FA timeout');
                exit(1);
            }

            $api->complete2faLogin($password);
        } else {
            throw $e;
        }
    }

    // Get account name
    $self = $api->getSelf();
    $name = trim(($self['first_name'] ?? '') . ' ' . ($self['last_name'] ?? ''));

    db()->prepare('UPDATE accounts SET status = ?, name = ?, error_msg = NULL WHERE slug = ?')
        ->execute(['active', $name, $slug]);

    writeStatus($slug, 'active', $name);
    echo "Auth complete for $slug ($name)\n";

} catch (\Throwable $e) {
    $msg = $e->getMessage();
    writeStatus($slug, 'error', $msg);
    setDbStatus($slug, 'error', $msg);
    fwrite(STDERR, "Auth error for $slug: $msg\n");
    exit(1);
}
