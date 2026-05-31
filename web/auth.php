<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

require_once dirname(__DIR__) . '/vendor/autoload.php';
(Dotenv\Dotenv::createImmutable(dirname(__DIR__)))->load();

date_default_timezone_set($_ENV['APP_TIMEZONE'] ?? 'Asia/Tashkent');

session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => false,
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();

$action = $_GET['action'] ?? '';

function jsonOut(mixed $data): never
{
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

match ($action) {
    'check'  => handleCheck(),
    'login'  => handleLogin(),
    'logout' => handleLogout(),
    default  => jsonOut(['error' => 'unknown action']),
};

function handleCheck(): never
{
    jsonOut(['authenticated' => !empty($_SESSION['authenticated'])]);
}

function handleLogin(): never
{
    $body = json_decode(file_get_contents('php://input'), true) ?? [];
    $user = trim($body['username'] ?? '');
    $pass = $body['password'] ?? '';

    $adminUser = $_ENV['ADMIN_USER'] ?? 'admin';
    $adminPass = $_ENV['ADMIN_PASS'] ?? 'secret';

    if ($user === $adminUser && $pass === $adminPass) {
        session_regenerate_id(true);
        $_SESSION['authenticated'] = true;
        jsonOut(['ok' => true]);
    }

    http_response_code(401);
    jsonOut(['ok' => false, 'error' => 'Login yoki parol noto\'g\'ri']);
}

function handleLogout(): never
{
    $_SESSION = [];
    session_destroy();
    jsonOut(['ok' => true]);
}
