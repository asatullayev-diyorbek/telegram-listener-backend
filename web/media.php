<?php

declare(strict_types=1);

$path = ltrim($_GET['path'] ?? '', '/');

// Allow only paths inside storage/media/
if (!str_starts_with($path, 'storage/media/')) {
    http_response_code(403);
    exit;
}

// Prevent path traversal
$path     = str_replace(['..', "\0"], '', $path);
$fullPath = dirname(__DIR__) . '/' . $path;

if (!file_exists($fullPath) || !is_file($fullPath)) {
    http_response_code(404);
    exit;
}

$ext   = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
$mimes = [
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png'  => 'image/png',
    'gif'  => 'image/gif',
    'webp' => 'image/webp',
    'mp4'  => 'video/mp4',
    'mov'  => 'video/quicktime',
    'avi'  => 'video/x-msvideo',
    'webm' => 'video/webm',
    'mp3'  => 'audio/mpeg',
    'ogg'  => 'audio/ogg',
    'oga'  => 'audio/ogg',
    'opus' => 'audio/ogg',
    'flac' => 'audio/flac',
    'pdf'  => 'application/pdf',
];

$mime = $mimes[$ext] ?? 'application/octet-stream';

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($fullPath));
header('Content-Disposition: inline; filename="' . basename($fullPath) . '"');
header('Cache-Control: public, max-age=86400');

readfile($fullPath);
