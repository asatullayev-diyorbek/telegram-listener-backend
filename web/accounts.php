<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

require_once dirname(__DIR__) . '/vendor/autoload.php';
(Dotenv\Dotenv::createImmutable(dirname(__DIR__)))->load();

date_default_timezone_set($_ENV['APP_TIMEZONE'] ?? 'Asia/Tashkent');

session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict']);
session_start();

if (empty($_SESSION['authenticated'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];

function jsonOut(mixed $data): never
{
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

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
    return dirname(__DIR__) . "/storage/auth/$slug";
}

function readIpcStatus(string $slug): array
{
    $file = ipcDir($slug) . '/status.json';
    if (!file_exists($file)) {
        return ['step' => 'starting', 'message' => '', 'ts' => 0];
    }
    return json_decode((string) file_get_contents($file), true) ?? [];
}

function writeIpcInput(string $slug, string $type, string $value): void
{
    $dir = ipcDir($slug);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    file_put_contents("$dir/input.json", json_encode(['type' => $type, 'value' => $value]));
}

function slugify(string $phone): string
{
    return 'acc_' . preg_replace('/[^0-9]/', '', $phone);
}

match (true) {
    $action === 'list'         => handleList(),
    $action === 'start_auth'   => handleStartAuth(),
    $action === 'auth_status'  => handleAuthStatus(),
    $action === 'submit_input' => handleSubmitInput(),
    $action === 'delete'       => handleDelete(),
    default                    => jsonOut(['error' => 'unknown action']),
};

// ── Handlers ───────────────────────────────────────────────────

function handleList(): never
{
    $rows = db()->query('SELECT id, slug, phone, name, status, error_msg, created_at FROM accounts ORDER BY id')
        ->fetchAll();
    jsonOut($rows);
}

function handleStartAuth(): never
{
    $body  = json_decode((string) file_get_contents('php://input'), true) ?? [];
    $phone = trim($body['phone'] ?? '');

    if (!preg_match('/^\+?[0-9]{7,15}$/', $phone)) {
        http_response_code(400);
        jsonOut(['error' => 'Telefon raqam noto\'g\'ri']);
    }

    // Normalize phone
    if ($phone[0] !== '+') {
        $phone = '+' . $phone;
    }

    $slug = slugify($phone);

    // Upsert
    db()->prepare(
        'INSERT INTO accounts (slug, phone, status) VALUES (?, ?, \'pending_code\')
         ON DUPLICATE KEY UPDATE phone = VALUES(phone), status = \'pending_code\', error_msg = NULL',
    )->execute([$slug, $phone]);

    // Clear old IPC files
    $dir = ipcDir($slug);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    foreach (['status.json', 'input.json'] as $f) {
        if (file_exists("$dir/$f")) {
            unlink("$dir/$f");
        }
    }

    // Spawn auth worker in background.
    //
    // IMPORTANT: under PHP-FPM, PHP_BINARY points to the php-fpm binary, NOT
    // the CLI php — running the worker with it does nothing (no code is sent).
    // Use the configured CLI binary, falling back to a sane default.
    $worker  = escapeshellarg(dirname(__DIR__) . '/auth_worker.php');
    $slugArg = escapeshellarg($slug);
    $logFile = escapeshellarg(dirname(__DIR__) . "/storage/logs/auth-worker-{$slug}.log");
    $php     = phpCliBinary();

    // nohup + </dev/null fully detaches so php-fpm doesn't block on the child.
    exec("nohup $php $worker --account=$slugArg < /dev/null > $logFile 2>&1 &");

    jsonOut(['ok' => true, 'slug' => $slug]);
}

function phpCliBinary(): string
{
    // Explicit override wins.
    if (!empty($_ENV['PHP_CLI_BIN'])) {
        return escapeshellarg($_ENV['PHP_CLI_BIN']);
    }
    // PHP_BINARY is the CLI php only when NOT running under FPM.
    if (!str_contains(PHP_BINARY, 'fpm')) {
        return escapeshellarg(PHP_BINARY);
    }
    // Under FPM: try common CLI locations, else rely on PATH.
    foreach (['/usr/bin/php', '/usr/local/bin/php'] as $candidate) {
        if (is_executable($candidate)) {
            return escapeshellarg($candidate);
        }
    }
    return 'php';
}

function handleAuthStatus(): never
{
    $slug = preg_replace('/[^a-z0-9_]/', '', $_GET['slug'] ?? '');
    if (!$slug) {
        http_response_code(400);
        jsonOut(['error' => 'slug required']);
    }
    $status = readIpcStatus($slug);
    $row    = db()->prepare('SELECT status, name, error_msg FROM accounts WHERE slug = ?');
    $row->execute([$slug]);
    $account = $row->fetch() ?: [];
    jsonOut(['ipc' => $status, 'db' => $account]);
}

function handleSubmitInput(): never
{
    $body  = json_decode((string) file_get_contents('php://input'), true) ?? [];
    $slug  = preg_replace('/[^a-z0-9_]/', '', $body['slug'] ?? '');
    $type  = $body['type']  ?? ''; // 'code' | 'password'
    $value = trim($body['value'] ?? '');

    if (!$slug || !in_array($type, ['code', 'password'], true) || $value === '') {
        http_response_code(400);
        jsonOut(['error' => 'slug, type, value required']);
    }

    writeIpcInput($slug, $type, $value);
    jsonOut(['ok' => true]);
}

function handleDelete(): never
{
    $body = json_decode((string) file_get_contents('php://input'), true) ?? [];
    $slug = preg_replace('/[^a-z0-9_]/', '', $body['slug'] ?? '');
    if (!$slug) {
        http_response_code(400);
        jsonOut(['error' => 'slug required']);
    }

    db()->prepare('DELETE FROM accounts WHERE slug = ?')->execute([$slug]);

    // Remove session and IPC files
    $sessionFile = dirname(__DIR__) . "/sessions/$slug.madeline";
    if (file_exists($sessionFile)) {
        unlink($sessionFile);
    }
    $ipcDir = ipcDir($slug);
    if (is_dir($ipcDir)) {
        array_map('unlink', glob("$ipcDir/*") ?: []);
        rmdir($ipcDir);
    }

    jsonOut(['ok' => true]);
}
