<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

require_once dirname(__DIR__) . '/vendor/autoload.php';

(Dotenv\Dotenv::createImmutable(dirname(__DIR__)))->load();

date_default_timezone_set($_ENV['APP_TIMEZONE'] ?? 'Asia/Tashkent');

$action      = $_GET['action'] ?? '';
$accountSlug = preg_replace('/[^a-z0-9_]/', '', $_GET['account'] ?? 'all');

function jsonOut(mixed $data): never
{
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }
    return $pdo;
}

function buildMediaArray(array $row): array
{
    if (!$row['media_exists']) {
        return ['exists' => false];
    }
    $media = ['exists' => true, 'type' => $row['media_type']];
    if ($row['media_downloadable']) {
        $media['downloadable'] = true;
        $media['size']         = (int) $row['media_size'];
    } elseif ($row['media_skipped']) {
        $media['skipped'] = true;
        $media['reason']  = $row['media_skip_reason'];
        if ($row['media_size']) {
            $media['size'] = (int) $row['media_size'];
        }
    } elseif ($row['media_path']) {
        $media['path'] = $row['media_path'];
        $media['size'] = (int) $row['media_size'];
    }
    return $media;
}

match ($action) {
    'dates'            => handleDates(),
    'chats'            => handleChats(),
    'messages'         => handleMessages(),
    'messages_page'    => handleMessagesPage(),
    'dialogs'          => handleDialogs(),
    'refresh_dialogs'  => handleRefreshDialogs(),
    'queue_download'   => handleQueueDownload(),
    'message_media'    => handleMessageMedia(),
    'whitelist'        => handleWhitelist(),
    'whitelist_toggle'  => handleWhitelistToggle(),
    'delete_message'    => handleDeleteMessage(),
    default             => jsonOut(['error' => 'unknown action']),
};

function accountFilter(): string
{
    global $accountSlug;
    return $accountSlug === 'all' ? '' : "AND account_slug = " . db()->quote($accountSlug);
}

function accountParam(): array
{
    global $accountSlug;
    return $accountSlug === 'all' ? [] : [':account' => $accountSlug];
}

function handleDates(): never
{
    $af   = accountFilter();
    $stmt = db()->query("SELECT DISTINCT DATE(`date`) AS d FROM messages WHERE 1=1 $af ORDER BY d DESC");
    jsonOut($stmt->fetchAll(PDO::FETCH_COLUMN));
}

function handleChats(): never
{
    global $accountSlug;
    $date = preg_replace('/[^0-9\-]/', '', $_GET['date'] ?? '');
    if (!$date) { jsonOut([]); }

    $af      = accountFilter();
    $dlJoin  = $accountSlug === 'all'
        ? "LEFT JOIN dialogs d ON d.chat_id = lm.chat_id"
        : "LEFT JOIN dialogs d ON d.account_slug = lm.account_slug AND d.chat_id = lm.chat_id";

    $stmt = db()->prepare("
        WITH last_msgs AS (
            SELECT *,
                COUNT(*)      OVER (PARTITION BY chat_id)                          AS msg_count,
                ROW_NUMBER()  OVER (PARTITION BY chat_id ORDER BY `date` DESC, id DESC) AS rn
            FROM messages
            WHERE DATE(`date`) = :date $af
        )
        SELECT
            lm.chat_id,
            lm.chat_type,
            lm.sender_name,
            lm.`out`        AS last_out,
            lm.`text`       AS last_text,
            lm.media_type   AS last_media_type,
            lm.`date`       AS last_date,
            lm.msg_count    AS `count`,
            COALESCE(d.name, '') AS dialog_name
        FROM last_msgs lm
        $dlJoin
        WHERE lm.rn = 1
        ORDER BY lm.`date` DESC
    ");
    $stmt->execute([':date' => $date]);

    $chats = [];
    foreach ($stmt->fetchAll() as $row) {
        $chats[] = [
            'chat_id'   => (string) $row['chat_id'],
            'chat_type' => $row['chat_type'],
            'chat_name' => resolveChatName($row),
            'count'     => (int) $row['count'],
            'last_text' => $row['last_text'] ?: ($row['last_media_type'] ?? ''),
            'last_date' => $row['last_date'],
            'last_out'  => (bool) $row['last_out'],
        ];
    }
    jsonOut($chats);
}

function handleMessages(): never
{
    $date   = preg_replace('/[^0-9\-]/', '', $_GET['date'] ?? '');
    $chatId = $_GET['chat'] ?? '';
    if (!$date || $chatId === '') { jsonOut([]); }

    $af   = accountFilter();
    $stmt = db()->prepare("
        SELECT message_id, chat_id, chat_type, sender_id, sender_name, username,
               `date`, `out`, `text`,
               media_exists, media_type, media_path, media_size,
               media_skipped, media_skip_reason, media_downloadable
        FROM messages
        WHERE chat_id = :chat_id AND DATE(`date`) = :date $af
        ORDER BY `date` ASC, id ASC
    ");
    $stmt->execute([':chat_id' => $chatId, ':date' => $date]);

    $messages = [];
    foreach ($stmt->fetchAll() as $row) {
        $messages[] = [
            'message_id'  => (int) $row['message_id'],
            'chat_id'     => (string) $row['chat_id'],
            'chat_type'   => $row['chat_type'],
            'sender_id'   => $row['sender_id'],
            'sender_name' => $row['sender_name'],
            'username'    => $row['username'],
            'date'        => $row['date'],
            'out'         => (bool) $row['out'],
            'text'        => $row['text'],
            'media'       => buildMediaArray($row),
        ];
    }
    jsonOut($messages);
}

function handleMessagesPage(): never
{
    $chatId   = $_GET['chat_id'] ?? '';
    $beforeId = isset($_GET['before_id']) ? (int) $_GET['before_id'] : null;
    $limit    = min((int) ($_GET['limit'] ?? 30), 100);

    if ($chatId === '') {
        http_response_code(400);
        jsonOut(['error' => 'chat_id required']);
    }

    $af   = accountFilter();
    $cols = "id, message_id, chat_id, chat_type, sender_id, sender_name, username,
             `date`, `out`, `text`,
             media_exists, media_type, media_path, media_size,
             media_skipped, media_skip_reason, media_downloadable";

    if ($beforeId !== null) {
        $stmt = db()->prepare("
            SELECT $cols FROM messages
            WHERE chat_id = :chat_id AND id < :before_id $af
            ORDER BY id DESC LIMIT :lim
        ");
        $stmt->bindValue(':chat_id',   $chatId);
        $stmt->bindValue(':before_id', $beforeId, PDO::PARAM_INT);
        $stmt->bindValue(':lim',       $limit,    PDO::PARAM_INT);
    } else {
        $stmt = db()->prepare("
            SELECT $cols FROM messages
            WHERE chat_id = :chat_id $af
            ORDER BY id DESC LIMIT :lim
        ");
        $stmt->bindValue(':chat_id', $chatId);
        $stmt->bindValue(':lim',     $limit, PDO::PARAM_INT);
    }
    $stmt->execute();

    $rows    = $stmt->fetchAll();
    $hasMore = count($rows) === $limit;
    $messages = [];
    foreach (array_reverse($rows) as $row) {
        $messages[] = [
            'row_id'      => (int) $row['id'],
            'message_id'  => (int) $row['message_id'],
            'chat_id'     => (string) $row['chat_id'],
            'chat_type'   => $row['chat_type'],
            'sender_id'   => $row['sender_id'],
            'sender_name' => $row['sender_name'],
            'username'    => $row['username'],
            'date'        => $row['date'],
            'out'         => (bool) $row['out'],
            'text'        => $row['text'],
            'media'       => buildMediaArray($row),
        ];
    }
    jsonOut(['messages' => $messages, 'has_more' => $hasMore]);
}

function handleDialogs(): never
{
    $af   = accountFilter();
    $stmt = db()->query("SELECT chat_id, type, name, username FROM dialogs WHERE 1=1 $af ORDER BY name ASC");
    jsonOut($stmt->fetchAll());
}

function handleMessageMedia(): never
{
    $chatId    = $_GET['chat_id'] ?? '';
    $messageId = (int) ($_GET['message_id'] ?? 0);
    if ($chatId === '' || !$messageId) {
        http_response_code(400);
        jsonOut(['error' => 'chat_id, message_id required']);
    }

    $af   = accountFilter();
    $stmt = db()->prepare("
        SELECT media_exists, media_type, media_path, media_size,
               media_skipped, media_skip_reason, media_downloadable
        FROM messages
        WHERE chat_id = :chat_id AND message_id = :message_id $af
    ");
    $stmt->execute([':chat_id' => $chatId, ':message_id' => $messageId]);
    $row = $stmt->fetch();
    jsonOut(['media' => $row !== false ? buildMediaArray($row) : null]);
}

function handleQueueDownload(): never
{
    global $accountSlug;
    $date      = preg_replace('/[^0-9\-]/', '', $_GET['date'] ?? '');
    $chatId    = (int) ($_GET['chat_id'] ?? 0);
    $messageId = (int) ($_GET['message_id'] ?? 0);

    if (!$date || !$chatId || !$messageId) {
        http_response_code(400);
        jsonOut(['error' => 'date, chat_id, message_id required']);
    }

    $slug = $accountSlug === 'all' ? 'default' : $accountSlug;
    $stmt = db()->prepare(
        'INSERT IGNORE INTO download_queue (account_slug, log_date, chat_id, message_id) VALUES (?, ?, ?, ?)'
    );
    $stmt->execute([$slug, $date, $chatId, $messageId]);
    jsonOut(['ok' => true, 'queued' => $stmt->rowCount() > 0]);
}

function handleRefreshDialogs(): never
{
    touch(dirname(__DIR__) . '/storage/.refresh_dialogs');
    jsonOut(['ok' => true]);
}

function handleWhitelist(): never
{
    $af   = accountFilter();
    $stmt = db()->query("SELECT chat_id, enabled FROM whitelist WHERE 1=1 $af");
    $chats = [];
    foreach ($stmt->fetchAll() as $row) {
        $chats[$row['chat_id']] = (bool) $row['enabled'];
    }
    jsonOut(['chats' => $chats ?: (object) []]);
}

function handleWhitelistToggle(): never
{
    global $accountSlug;
    $chatId = trim($_GET['chat_id'] ?? '');
    if ($chatId === '') {
        http_response_code(400);
        jsonOut(['error' => 'chat_id required']);
    }
    $slug = $accountSlug === 'all' ? 'default' : $accountSlug;
    $db   = db();
    $db->prepare(
        'INSERT INTO whitelist (account_slug, chat_id, enabled) VALUES (?, ?, 1)
         ON DUPLICATE KEY UPDATE enabled = 1 - enabled'
    )->execute([$slug, $chatId]);

    $stmt = $db->prepare('SELECT enabled FROM whitelist WHERE account_slug = ? AND chat_id = ?');
    $stmt->execute([$slug, $chatId]);
    $enabled = (bool) $stmt->fetch()['enabled'];
    jsonOut(['action' => $enabled ? 'added' : 'removed', 'chat_id' => $chatId]);
}

function handleDeleteMessage(): never
{
    $chatId = $_GET['chat_id'] ?? '';
    $rowId  = (int) ($_GET['row_id'] ?? 0);
    if ($chatId === '' || !$rowId) {
        http_response_code(400);
        jsonOut(['error' => 'chat_id and row_id required']);
    }

    $stmt = db()->prepare('DELETE FROM messages WHERE chat_id = :chat_id AND id = :row_id');
    $stmt->execute([':chat_id' => $chatId, ':row_id' => $rowId]);
    jsonOut(['ok' => true, 'deleted' => $stmt->rowCount() > 0]);
}

function resolveChatName(array $row): string
{
    if ($row['dialog_name'] !== '') {
        return $row['dialog_name'];
    }
    if (in_array($row['chat_type'], ['channel', 'private'], true) && $row['sender_name'] !== '') {
        return $row['sender_name'];
    }
    return (string) $row['chat_id'];
}
