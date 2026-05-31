<?php

declare(strict_types=1);

namespace App\Services;

use App\Helpers\PathHelper;

class MediaDownloader
{
    public function __construct(
        private readonly string $baseDir,
        private readonly \Closure $downloadFn,
        private readonly \Closure $infoFn,
        private readonly SystemLogger $logger,
        private readonly int $maxSize = 30 * 1024 * 1024,
    ) {}

    public function process(mixed $media, int $messageId, int $timestamp, bool $skipDownload = false): array
    {
        if ($media === null) {
            return ['exists' => false];
        }

        $type = $this->detectType($media);

        if ($skipDownload) {
            $size = 0;
            try {
                $info = ($this->infoFn)($media);
                $size = (int) ($info['size'] ?? 0);
            } catch (\Throwable) {}
            return [
                'exists'       => true,
                'type'         => $type,
                'downloadable' => true,
                'size'         => $size,
            ];
        }

        try {
            $info = ($this->infoFn)($media);
        } catch (\Throwable $e) {
            $this->logger->error("Message {$messageId}: cannot read media info", $e);
            return [
                'exists'  => true,
                'type'    => $type,
                'skipped' => true,
                'reason'  => 'info_unavailable',
            ];
        }

        $size = (int) ($info['size'] ?? 0);

        if ($size > $this->maxSize) {
            $this->logger->skipped(
                "Message {$messageId}: {$type} skipped — {$size} bytes exceeds limit"
            );
            return [
                'exists'  => true,
                'type'    => $type,
                'skipped' => true,
                'reason'  => 'file_too_large',
                'size'    => $size,
            ];
        }

        $ext      = $info['ext'] ?? '.bin';
        $dir      = PathHelper::mediaDir($this->baseDir, $timestamp, $type);
        $filename = PathHelper::mediaFilename($messageId, $timestamp, $ext);
        $filepath = $dir . '/' . $filename;
        $relPath  = PathHelper::mediaRelativePath($timestamp, $type, $filename);

        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        try {
            ($this->downloadFn)($media, $filepath);
            $actualSize = $size ?: (int) @filesize($filepath);

            $this->logger->download(
                "Message {$messageId}: {$type} saved → {$relPath} ({$actualSize} bytes)"
            );

            return [
                'exists' => true,
                'type'   => $type,
                'path'   => $relPath,
                'size'   => $actualSize,
            ];
        } catch (\Throwable $e) {
            $this->logger->error("Message {$messageId}: download failed for {$type}", $e);
            return [
                'exists'  => true,
                'type'    => $type,
                'skipped' => true,
                'reason'  => 'download_failed',
            ];
        }
    }

    /**
     * Detect media category from the TL object.
     *
     * Telegram stores voice, audio, video, stickers, gifs all as messageMediaDocument.
     * We inspect documentAttribute entries to distinguish them.
     */
    private function detectType(mixed $media): string
    {
        $name = $this->constructorName($media);

        if (str_contains($name, 'photo')) {
            return 'photo';
        }

        if (!str_contains($name, 'document')) {
            return 'document';
        }

        $doc   = $this->prop($media, 'document');
        $attrs = $this->prop($doc, 'attributes') ?? [];

        if (!is_iterable($attrs)) {
            return 'document';
        }

        foreach ($attrs as $attr) {
            $attrName = $this->constructorName($attr);
            if (str_contains($attrName, 'sticker'))  return 'sticker';
            if (str_contains($attrName, 'animated')) return 'gif';
            if (str_contains($attrName, 'video'))    return 'video';
            if (str_contains($attrName, 'audio')) {
                return ($this->prop($attr, 'voice') ?? false) ? 'voice' : 'audio';
            }
        }

        return 'document';
    }

    private function constructorName(mixed $obj): string
    {
        if (is_array($obj)) {
            return strtolower((string) ($obj['_'] ?? ''));
        }
        if (is_object($obj)) {
            if (isset($obj->_)) {
                return strtolower((string) $obj->_);
            }
            if (method_exists($obj, 'getConstructorName')) {
                return strtolower($obj->getConstructorName());
            }
            return strtolower(basename(str_replace('\\', '/', get_class($obj))));
        }
        return '';
    }

    private function prop(mixed $obj, string $key): mixed
    {
        if (is_array($obj))  return $obj[$key] ?? null;
        if (is_object($obj)) return $obj->{$key} ?? null;
        return null;
    }
}
