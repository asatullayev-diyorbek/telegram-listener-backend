<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Services\Database;
use App\Services\DialogCache;
use App\Services\DownloadQueue;
use App\Services\MessageRepository;
use App\Services\MediaDownloader;
use App\Services\SystemLogger;
use App\Services\Whitelist;
use danog\MadelineProto\EventHandler\Attributes\Handler;
use danog\MadelineProto\EventHandler\Message;
use danog\MadelineProto\EventHandler\Message\ChannelMessage;
use danog\MadelineProto\EventHandler\Message\GroupMessage;
use danog\MadelineProto\EventHandler\Message\PrivateMessage;
use danog\MadelineProto\SimpleEventHandler;
use function Amp\async;
use function Amp\delay;

class TelegramEventHandler extends SimpleEventHandler
{
    private MessageRepository $messageRepository;
    private MediaDownloader $mediaDownloader;
    private SystemLogger $sysLogger;
    private Whitelist $whitelist;
    private DialogCache $dialogCache;
    private DownloadQueue $downloadQueue;
    private int $dialogsRefreshedAt = 0;
    private string $refreshTrigger;

    public function onStart(): void
    {
        $baseDir = dirname(__DIR__, 2);

        $this->sysLogger = new SystemLogger($baseDir . '/storage/logs');

        try {
            $db          = Database::getInstance();
            $accountSlug = $_ENV['ACCOUNT_SLUG'] ?? 'default';

            $this->messageRepository = new MessageRepository($db, $accountSlug);
            $this->whitelist         = new Whitelist($db, $accountSlug);
            $this->dialogCache       = new DialogCache($db, $accountSlug);
            $this->downloadQueue     = new DownloadQueue($db, $accountSlug);
            $this->refreshTrigger    = $baseDir . '/storage/.refresh_dialogs';

            $this->mediaDownloader = new MediaDownloader(
                baseDir:    $baseDir . '/storage/media',
                downloadFn: fn ($media, $path) => $this->downloadToFile($media, $path),
                infoFn:     fn ($media) => $this->getDownloadInfo($media),
                logger:     $this->sysLogger,
                maxSize:    (int) ($_ENV['MEDIA_MAX_SIZE_MB'] ?? 30) * 1024 * 1024,
            );

            $this->sysLogger->info('TelegramListener started — listening for incoming messages');
            $this->refreshDialogs();

            async($this->runDownloadLoop(...));
        } catch (\Throwable $e) {
            $this->sysLogger->error('onStart failed', $e);
            throw $e;
        }
    }

    #[Handler]
    public function handleMessage(Message $message): void
    {
        if (empty($message->message) && $message->media === null) {
            return;
        }

        $this->maybeRefreshDialogs();
        $this->processDownloadQueue();

        try {
            $this->processMessage($message);
        } catch (\Throwable $e) {
            $this->sysLogger->error('Unhandled error on message #' . $message->id, $e);
        }
    }

    private function processMessage(Message $message): void
    {
        $isGroupOrChannel = $message instanceof GroupMessage || $message instanceof ChannelMessage;

        if ($isGroupOrChannel) {
            if (!$this->whitelist->isDiscovered($message->chatId)) {
                $this->discoverChat($message);
            }
            if (!$this->whitelist->isAllowed($message->chatId)) {
                return;
            }
        }

        $chatType   = $this->resolveChatType($message);
        $senderInfo = $this->resolveSenderInfo($message);
        $mediaInfo  = $this->mediaDownloader->process(
            $message->media,
            $message->id,
            $message->date,
            skipDownload: $isGroupOrChannel,
        );

        $record = [
            'message_id'  => $message->id,
            'chat_id'     => $message->chatId,
            'chat_type'   => $chatType,
            'sender_id'   => $message->senderId,
            'sender_name' => $senderInfo['name'],
            'username'    => $senderInfo['username'],
            'date'        => date('Y-m-d H:i:s', $message->date),
            'out'         => $message->out ?? false,
            'text'        => $message->message ?? '',
            'media'       => $mediaInfo,
        ];

        $this->messageRepository->append($record);
        $this->sysLogger->info(sprintf(
            'Logged message #%d from chat %d (%s)',
            $message->id,
            $message->chatId,
            $chatType,
        ));
    }

    private function discoverChat(Message $message): void
    {
        $this->whitelist->discover($message->chatId);

        $type     = $this->resolveChatType($message);
        $name     = '';
        $username = null;

        try {
            $info = $this->getInfo($message->chatId);
            if (isset($info['Channel'])) {
                $name     = $info['Channel']['title'] ?? '';
                $username = $info['Channel']['username'] ?? null;
            } elseif (isset($info['Chat'])) {
                $name = $info['Chat']['title'] ?? '';
            } else {
                $this->sysLogger->error(
                    "discoverChat: getInfo({$message->chatId}) returned unknown keys: "
                    . implode(', ', array_keys($info))
                );
            }
        } catch (\Throwable $e) {
            $this->sysLogger->error("discoverChat: getInfo({$message->chatId}) failed: " . $e->getMessage());
        }

        if ($name === '' && $message instanceof GroupMessage) {
            try {
                $result = $this->messages->getChats(id: [abs($message->chatId)]);
                foreach ($result['chats'] ?? [] as $chat) {
                    if (!empty($chat['title'])) {
                        $name = $chat['title'];
                        break;
                    }
                }
            } catch (\Throwable $e) {
                $this->sysLogger->error("discoverChat: getChats({$message->chatId}) failed: " . $e->getMessage());
            }
        }

        if ($name === '' && $message instanceof ChannelMessage) {
            $senderInfo = $this->resolveSenderInfo($message);
            $name       = $senderInfo['name'];
            $username   = $senderInfo['username'];
        }

        $this->dialogCache->addIfNew([
            'chat_id'  => (string) $message->chatId,
            'type'     => $type,
            'name'     => $name ?: (string) $message->chatId,
            'username' => $username,
        ]);

        $this->sysLogger->info(sprintf(
            'Auto-discovered %s %d (%s)',
            $type, $message->chatId, $name ?: 'unknown'
        ));
    }

    private function runDownloadLoop(): void
    {
        while (true) {
            delay(5);
            try {
                while (true) {
                    $item = $this->downloadQueue->pop();
                    if ($item === null) {
                        break;
                    }
                    $this->processDownloadItem($item);
                }
            } catch (\Throwable $e) {
                $this->sysLogger->error('Download loop error', $e);
            }
        }
    }

    private function processDownloadQueue(): void
    {
        $item = $this->downloadQueue->pop();
        if ($item !== null) {
            $this->processDownloadItem($item);
        }
    }

    private function processDownloadItem(array $item): void
    {
        $chatId    = (int) $item['chat_id'];
        $messageId = (int) $item['message_id'];

        $this->sysLogger->info("Processing download: message #{$messageId} from chat {$chatId}");

        try {
            $msg = $this->fetchMessage($chatId, $messageId);

            if ($msg === null) {
                $this->sysLogger->error("Download: message #{$messageId} not found in chat {$chatId}");
                return;
            }

            $media = $msg['media'] ?? null;
            if ($media === null || ($media['_'] ?? '') === 'messageMediaEmpty') {
                $this->sysLogger->error("Download: no media in message #{$messageId}");
                return;
            }

            $mediaInfo = $this->mediaDownloader->process($media, $messageId, $msg['date'] ?? time());
            $this->messageRepository->updateMedia($chatId, $messageId, $mediaInfo);
            $this->sysLogger->download("Downloaded: #{$messageId} from chat {$chatId} → " . ($mediaInfo['path'] ?? 'n/a'));
        } catch (\Throwable $e) {
            $this->sysLogger->error("Download failed for #{$messageId} in chat {$chatId}", $e);
        }
    }

    private function fetchMessage(int $chatId, int $messageId): ?array
    {
        if ($chatId < -1000000000) {
            try {
                $result = $this->channels->getMessages(
                    channel: $chatId,
                    id:      [['_' => 'inputMessageID', 'id' => $messageId]],
                );
                foreach ($result['messages'] ?? [] as $m) {
                    if (($m['id'] ?? null) === $messageId) {
                        return $m;
                    }
                }
            } catch (\Throwable $e) {
                $this->sysLogger->error("fetchMessage channels.getMessages({$chatId}, {$messageId}): " . $e->getMessage());
            }
        }

        try {
            $result = $this->messages->getHistory([
                'peer'        => $chatId,
                'offset_id'   => $messageId + 1,
                'offset_date' => 0,
                'add_offset'  => 0,
                'limit'       => 2,
                'max_id'      => 0,
                'min_id'      => 0,
                'hash'        => 0,
            ]);
            foreach ($result['messages'] ?? [] as $m) {
                if (($m['id'] ?? null) === $messageId) {
                    return $m;
                }
            }
        } catch (\Throwable $e) {
            $this->sysLogger->error("fetchMessage getHistory({$chatId}, {$messageId}): " . $e->getMessage());
        }

        return null;
    }

    private function resolveChatType(Message $message): string
    {
        if ($message instanceof PrivateMessage) {
            return 'private';
        }
        if ($message instanceof GroupMessage) {
            return 'group';
        }
        if ($message instanceof ChannelMessage) {
            try {
                $info = $this->getInfo($message->chatId);
                if (isset($info['Channel'])) {
                    return ($info['Channel']['megagroup'] ?? false) ? 'supergroup' : 'channel';
                }
            } catch (\Throwable) {}
            return 'channel';
        }
        return 'unknown';
    }

    private function resolveSenderInfo(Message $message): array
    {
        $default = ['name' => '', 'username' => null];

        if ($message->senderId === null) {
            return $default;
        }

        try {
            $info = $this->getInfo($message->senderId);

            if (isset($info['User'])) {
                $user = $info['User'];
                $name = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
                return [
                    'name'     => $name !== '' ? $name : ($user['username'] ?? ''),
                    'username' => $user['username'] ?? null,
                ];
            }
            if (isset($info['Channel'])) {
                return [
                    'name'     => $info['Channel']['title'] ?? '',
                    'username' => $info['Channel']['username'] ?? null,
                ];
            }
            if (isset($info['Chat'])) {
                return ['name' => $info['Chat']['title'] ?? '', 'username' => null];
            }
        } catch (\Throwable $e) {
            $this->sysLogger->error('Cannot resolve sender #' . $message->senderId . ': ' . $e->getMessage());
        }

        return $default;
    }

    private function maybeRefreshDialogs(): void
    {
        $triggerExists = file_exists($this->refreshTrigger);
        $hourPassed    = time() - $this->dialogsRefreshedAt > 3600;

        if ($triggerExists || $hourPassed) {
            if ($triggerExists) {
                @unlink($this->refreshTrigger);
            }
            $this->refreshDialogs();
        }
    }

    private function refreshDialogs(): void
    {
        $dialogs = [];
        try {
            foreach ($this->getDialogIds() as $peer) {
                try {
                    $info   = $this->getInfo($peer);
                    $dialog = $this->extractDialogInfo($info);
                    if ($dialog !== null) {
                        $dialogs[] = $dialog;
                    }
                } catch (\Throwable) {}
            }
        } catch (\Throwable $e) {
            $this->sysLogger->error('refreshDialogs failed', $e);
            return;
        }

        usort($dialogs, fn ($a, $b) => strcmp($a['name'], $b['name']));
        $this->dialogCache->save($dialogs);
        $this->dialogsRefreshedAt = time();
        $this->sysLogger->info('Dialog cache updated: ' . count($dialogs) . ' chats');
    }

    private function extractDialogInfo(array $info): ?array
    {
        $chatId = $info['bot_api_id'] ?? null;
        if ($chatId === null) {
            return null;
        }

        if (isset($info['Channel'])) {
            $ch   = $info['Channel'];
            $type = ($ch['megagroup'] ?? false) ? 'supergroup' : 'channel';
            return [
                'chat_id'  => (string) $chatId,
                'type'     => $type,
                'name'     => $ch['title'] ?? '',
                'username' => $ch['username'] ?? null,
            ];
        }

        if (isset($info['Chat'])) {
            $chat = $info['Chat'];
            if ($chat['deactivated'] ?? false) {
                return null;
            }
            return [
                'chat_id'  => (string) $chatId,
                'type'     => 'group',
                'name'     => $chat['title'] ?? '',
                'username' => null,
            ];
        }

        return null;
    }
}
