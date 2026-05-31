<?php

declare(strict_types=1);

namespace App\Services;

class DialogCache
{
    public function __construct(
        private readonly \PDO   $db,
        private readonly string $accountSlug,
    ) {}

    public function save(array $dialogs): void
    {
        $this->db->beginTransaction();
        try {
            $this->db->prepare('DELETE FROM dialogs WHERE account_slug = ?')->execute([$this->accountSlug]);
            $stmt = $this->db->prepare(
                'INSERT INTO dialogs (account_slug, chat_id, type, name, username) VALUES (?, ?, ?, ?, ?)'
            );
            foreach ($dialogs as $d) {
                $stmt->execute([$this->accountSlug, $d['chat_id'], $d['type'], $d['name'], $d['username'] ?? null]);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function addIfNew(array $dialog): void
    {
        $stmt = $this->db->prepare(
            'INSERT IGNORE INTO dialogs (account_slug, chat_id, type, name, username) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$this->accountSlug, $dialog['chat_id'], $dialog['type'], $dialog['name'], $dialog['username'] ?? null]);
    }
}
