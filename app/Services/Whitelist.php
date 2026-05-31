<?php

declare(strict_types=1);

namespace App\Services;

class Whitelist
{
    public function __construct(
        private readonly \PDO   $db,
        private readonly string $accountSlug,
    ) {}

    public function isAllowed(int $chatId): bool
    {
        $stmt = $this->db->prepare('SELECT enabled FROM whitelist WHERE account_slug = ? AND chat_id = ?');
        $stmt->execute([$this->accountSlug, (string) $chatId]);
        $row = $stmt->fetch();
        return $row !== false && (bool) $row['enabled'];
    }

    public function isDiscovered(int $chatId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM whitelist WHERE account_slug = ? AND chat_id = ?');
        $stmt->execute([$this->accountSlug, (string) $chatId]);
        return $stmt->fetch() !== false;
    }

    public function discover(int $chatId): void
    {
        $stmt = $this->db->prepare(
            'INSERT IGNORE INTO whitelist (account_slug, chat_id, enabled) VALUES (?, ?, 0)'
        );
        $stmt->execute([$this->accountSlug, (string) $chatId]);
    }
}
