<?php
declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';
(Dotenv\Dotenv::createImmutable(__DIR__))->load();

echo "=== DB ulanish ===\n";
try {
    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        $_ENV['DB_HOST'] ?? 'localhost',
        $_ENV['DB_PORT'] ?? '3306',
        $_ENV['DB_NAME'] ?? '');
    $pdo = new PDO($dsn, $_ENV['DB_USER'] ?? '', $_ENV['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    echo "OK\n";
} catch (Throwable $e) {
    echo "XATO: " . $e->getMessage() . "\n";
    exit(1);
}

echo "\n=== Jadvallar ===\n";
$tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
$needed = ['messages', 'dialogs', 'whitelist', 'download_queue'];
foreach ($needed as $t) {
    echo ($t . ': ' . (in_array($t, $tables) ? "✓" : "YO'Q") . "\n");
}

echo "\n=== .env DB o'zgaruvchilari ===\n";
foreach (['DB_HOST','DB_PORT','DB_NAME','DB_USER','DB_PASS'] as $k) {
    echo "$k=" . ($_ENV[$k] ?? '(bo\'sh)') . "\n";
}

echo "\n=== Storage papkalar ===\n";
foreach (['storage/logs','storage/json','storage/media'] as $d) {
    echo "$d: " . (is_dir($d) ? "✓" : "YO'Q") . "\n";
}
