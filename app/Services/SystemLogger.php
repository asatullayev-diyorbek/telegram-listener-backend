<?php

declare(strict_types=1);

namespace App\Services;

use App\Helpers\PathHelper;

class SystemLogger
{
    public function __construct(private readonly string $logsDir) {}

    public function info(string $message): void
    {
        $this->write('app', 'INFO', $message);
    }

    public function error(string $message, ?\Throwable $e = null): void
    {
        if ($e !== null) {
            $message .= sprintf(' | %s in %s:%d', $e->getMessage(), $e->getFile(), $e->getLine());
        }
        $this->write('app', 'ERROR', $message);
        $this->write('errors', 'ERROR', $message);
    }

    public function download(string $message): void
    {
        $this->write('downloads', 'INFO', $message);
    }

    public function skipped(string $message): void
    {
        $this->write('skipped', 'SKIP', $message);
        $this->write('app', 'SKIP', $message);
    }

    private function write(string $channel, string $level, string $message): void
    {
        $line = sprintf("[%s] [%s] %s\n", date('Y-m-d H:i:s'), $level, $message);
        $file = PathHelper::systemLogFile($this->logsDir, $channel);
        file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
        fwrite(STDOUT, $line);
    }
}
