<?php

declare(strict_types=1);

namespace App\Services;

class DownloadQueue
{
    public function __construct(
        private readonly \PDO   $db,
        private readonly string $accountSlug,
    ) {}

    public function add(string $date, int $chatId, int $messageId): void
    {
        $stmt = $this->db->prepare(
            'INSERT IGNORE INTO download_queue (account_slug, log_date, chat_id, message_id) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$this->accountSlug, $date, $chatId, $messageId]);
    }

    public function pop(): ?array
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                'SELECT * FROM download_queue WHERE account_slug = ? ORDER BY id ASC LIMIT 1'
            );
            $stmt->execute([$this->accountSlug]);
            $row = $stmt->fetch();
            if ($row === false) {
                $this->db->rollBack();
                return null;
            }
            $this->db->prepare('DELETE FROM download_queue WHERE id = ?')->execute([$row['id']]);
            $this->db->commit();
            return [
                'date'       => $row['log_date'],
                'chat_id'    => (int) $row['chat_id'],
                'message_id' => (int) $row['message_id'],
            ];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
