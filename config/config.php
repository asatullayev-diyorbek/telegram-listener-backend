<?php

declare(strict_types=1);

return [
    'telegram' => [
        'api_id'      => (int) ($_ENV['TELEGRAM_API_ID'] ?? 0),
        'api_hash'    => $_ENV['TELEGRAM_API_HASH'] ?? '',
        'session'     => dirname(__DIR__) . '/' . ($_ENV['TELEGRAM_SESSION'] ?? 'sessions/user.madeline'),
        'device_name' => $_ENV['TELEGRAM_DEVICE_NAME'] ?? 'Xiaomi Redmi 9i',
    ],
    'media' => [
        'max_size'  => (int) ($_ENV['MEDIA_MAX_SIZE_MB'] ?? 30) * 1024 * 1024,
        'base_path' => dirname(__DIR__) . '/storage/media',
    ],
    'storage' => [
        'json_path' => dirname(__DIR__) . '/storage/json',
        'logs_path' => dirname(__DIR__) . '/storage/logs',
    ],
];
