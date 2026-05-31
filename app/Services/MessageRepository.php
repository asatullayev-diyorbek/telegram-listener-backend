<?php

declare(strict_types=1);

namespace App\Services;

class MessageRepository
{
    public function __construct(
        private readonly \PDO   $db,
        private readonly string $accountSlug,
    ) {}

    public function append(array $record): void
    {
        $media = $record['media'] ?? [];

        $stmt = $this->db->prepare('
            INSERT INTO messages
                (account_slug, message_id, chat_id, chat_type, sender_id, sender_name, username,
                 `date`, `out`, `text`,
                 media_exists, media_type, media_path, media_size,
                 media_skipped, media_skip_reason, media_downloadable)
            VALUES
                (:account_slug, :message_id, :chat_id, :chat_type, :sender_id, :sender_name, :username,
                 :date, :out, :text,
                 :media_exists, :media_type, :media_path, :media_size,
                 :media_skipped, :media_skip_reason, :media_downloadable)
            ON DUPLICATE KEY UPDATE id = id
        ');

        $stmt->execute([
            ':account_slug'       => $this->accountSlug,
            ':message_id'         => $record['message_id'],
            ':chat_id'            => $record['chat_id'],
            ':chat_type'          => $record['chat_type'],
            ':sender_id'          => $record['sender_id'],
            ':sender_name'        => $record['sender_name'],
            ':username'           => $record['username'],
            ':date'               => $record['date'],
            ':out'                => (int) ($record['out'] ?? false),
            ':text'               => $record['text'] ?? '',
            ':media_exists'       => (int) ($media['exists'] ?? false),
            ':media_type'         => $media['type'] ?? null,
            ':media_path'         => $media['path'] ?? null,
            ':media_size'         => isset($media['size']) ? (int) $media['size'] : null,
            ':media_skipped'      => (int) ($media['skipped'] ?? false),
            ':media_skip_reason'  => $media['reason'] ?? null,
            ':media_downloadable' => (int) ($media['downloadable'] ?? false),
        ]);
    }

    public function updateMedia(int $chatId, int $messageId, array $mediaInfo): void
    {
        $stmt = $this->db->prepare('
            UPDATE messages SET
                media_exists       = :media_exists,
                media_type         = :media_type,
                media_path         = :media_path,
                media_size         = :media_size,
                media_skipped      = :media_skipped,
                media_skip_reason  = :media_skip_reason,
                media_downloadable = :media_downloadable
            WHERE account_slug = :account_slug AND chat_id = :chat_id AND message_id = :message_id
        ');

        $stmt->execute([
            ':account_slug'       => $this->accountSlug,
            ':media_exists'       => (int) ($mediaInfo['exists'] ?? false),
            ':media_type'         => $mediaInfo['type'] ?? null,
            ':media_path'         => $mediaInfo['path'] ?? null,
            ':media_size'         => isset($mediaInfo['size']) ? (int) $mediaInfo['size'] : null,
            ':media_skipped'      => (int) ($mediaInfo['skipped'] ?? false),
            ':media_skip_reason'  => $mediaInfo['reason'] ?? null,
            ':media_downloadable' => (int) ($mediaInfo['downloadable'] ?? false),
            ':chat_id'            => $chatId,
            ':message_id'         => $messageId,
        ]);
    }
}
