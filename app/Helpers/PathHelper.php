<?php

declare(strict_types=1);

namespace App\Helpers;

class PathHelper
{
    private const TYPE_FOLDERS = [
        'photo'   => 'photo',
        'video'   => 'video',
        'voice'   => 'voice',
        'audio'   => 'audio',
        'sticker' => 'stickers',
        'gif'     => 'video',
    ];

    public static function mediaDir(string $baseDir, int $timestamp, string $type): string
    {
        return sprintf(
            '%s/%s/%s',
            rtrim($baseDir, '/'),
            date('Y/m/d', $timestamp),
            self::typeToFolder($type),
        );
    }

    public static function mediaRelativePath(int $timestamp, string $type, string $filename): string
    {
        return sprintf(
            'storage/media/%s/%s/%s',
            date('Y/m/d', $timestamp),
            self::typeToFolder($type),
            $filename,
        );
    }

    public static function mediaFilename(int $messageId, int $timestamp, string $ext): string
    {
        if (!str_starts_with($ext, '.')) {
            $ext = '.' . $ext;
        }
        return sprintf('%d_%d%s', $messageId, $timestamp, $ext);
    }

    public static function jsonLogFile(string $baseDir, ?int $timestamp = null): string
    {
        return $baseDir . '/' . date('Y-m-d', $timestamp ?? time()) . '.json';
    }

    public static function systemLogFile(string $baseDir, string $channel = 'app'): string
    {
        return $baseDir . '/' . $channel . '-' . date('Y-m-d') . '.log';
    }

    private static function typeToFolder(string $type): string
    {
        return self::TYPE_FOLDERS[$type] ?? 'documents';
    }
}
