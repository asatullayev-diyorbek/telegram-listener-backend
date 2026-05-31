<?php

declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use App\Handlers\TelegramEventHandler;
use danog\MadelineProto\Settings;
use danog\MadelineProto\Logger as MadelineLogger;
use Dotenv\Dotenv;

$dotenv = Dotenv::createImmutable(__DIR__);
$dotenv->load();
$dotenv->required(['TELEGRAM_API_ID', 'TELEGRAM_API_HASH'])->notEmpty();

date_default_timezone_set($_ENV['APP_TIMEZONE'] ?? 'Asia/Tashkent');

// Optional --account=slug runs a specific account's session
$opts         = getopt('', ['account::']);
$accountSlug  = $opts['account'] ?? null;

$config = require __DIR__ . '/config/config.php';

// Override session path when --account is given
if ($accountSlug !== null) {
    $accountSlug = preg_replace('/[^a-z0-9_]/', '', $accountSlug);
    $config['telegram']['session'] = __DIR__ . "/sessions/{$accountSlug}.madeline";

    // A monitoring process must NOT start an interactive login. If the session
    // is missing, the account hasn't been authenticated yet — bail out with a
    // clear message instead of prompting for a phone number (which fails as
    // PHONE_NUMBER_INVALID in a non-interactive context).
    if (!is_dir($config['telegram']['session'])) {
        fwrite(STDERR, sprintf(
            "[%s] Akkaunt '%s' uchun sessiya topilmadi.\n" .
            "Avval web interfeysdan login qiling (Akkauntlar → telefon → kod).\n",
            $accountSlug,
            $accountSlug,
        ));
        exit(1);
    }
}

// Make account slug available to TelegramEventHandler via env
$_ENV['ACCOUNT_SLUG'] = $accountSlug ?? 'default';
putenv('ACCOUNT_SLUG=' . $_ENV['ACCOUNT_SLUG']);

// Ensure all required directories exist before starting
foreach ([
    $config['storage']['json_path'],
    $config['storage']['logs_path'],
    $config['media']['base_path'],
    dirname($config['telegram']['session']),
] as $dir) {
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
}

$settings = new Settings;

$settings->getAppInfo()
    ->setApiId($config['telegram']['api_id'])
    ->setApiHash($config['telegram']['api_hash'])
    ->setDeviceModel($config['telegram']['device_name']);

$logSuffix = $accountSlug ? "-{$accountSlug}" : '';
$settings->getLogger()
    ->setType(MadelineLogger::FILE_LOGGER)
    ->setExtra($config['storage']['logs_path'] . "/madeline{$logSuffix}.log")
    ->setLevel(MadelineLogger::LEVEL_WARNING);

// Retry loop: MadelineProto throws Amp\TimeoutException / CancelledException on
// transient network failures (e.g. getChannelDifference timeout).
// We catch these and restart with exponential back-off instead of crashing.
$attempt = 0;
while (true) {
    try {
        TelegramEventHandler::startAndLoop($config['telegram']['session'], $settings);
        break; // clean exit — should not normally happen
    } catch (\Throwable $e) {
        $msg   = $e->getMessage();
        $class = $e::class;

        // Termination signal (SIGTERM/SIGINT) — supervisor/run.sh asked us to
        // stop. Exit cleanly without dumping a scary stack trace to the log.
        if ($e instanceof \Amp\SignalException
            || str_contains($class, 'SignalException')
            || str_contains($msg, 'SIGTERM')
            || str_contains($msg, 'SIGINT')
        ) {
            fwrite(STDERR, sprintf(
                "[%s] To'xtatish signali qabul qilindi — chiqilmoqda.\n",
                date('Y-m-d H:i:s'),
            ));
            exit(0);
        }

        $isTransient =
            str_contains($msg, 'Timeout')              ||
            str_contains($msg, 'CancelledException')   ||
            str_contains($msg, 'cancelled')            ||
            str_contains($msg, 'ConnectionRefusedError') ||
            str_contains($msg, 'Connection reset');

        if (!$isTransient) {
            // Unrecoverable — let supervisor handle it
            throw $e;
        }

        $attempt++;
        // Back-off: 5 s, 10 s, 20 s, 40 s … max 120 s
        $delay = min(5 * (2 ** min($attempt - 1, 4)), 120);

        fwrite(STDERR, sprintf(
            "[%s] Transient error (attempt %d), restarting in %d s: %s\n",
            date('Y-m-d H:i:s'), $attempt, $delay, $msg,
        ));

        sleep($delay);
    }
}
