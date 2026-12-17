<?php
ob_start();
require_once __DIR__ . '/../config/database.php';

if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    exit('Please log in first.');
}

$currentUserId = (int) $_SESSION['user_id'];
$messageId = (int) ($_GET['id'] ?? 0);

if ($messageId <= 0) {
    http_response_code(400);
    exit('Invalid media request.');
}

try {
    $stmt = $conn->prepare(
        "SELECT m.message_body, m.message_type
         FROM messages m
         INNER JOIN chat_members cm
            ON cm.chat_id = m.chat_id
           AND cm.user_id = ?
           AND cm.left_at IS NULL
         WHERE m.id = ?
           AND m.is_deleted = 0
           AND m.message_type IN ('image','video','document','audio','voice')
         LIMIT 1"
    );

    $stmt->execute([$currentUserId, $messageId]);
    $media = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$media) {
        http_response_code(404);
        exit('Media not found or access denied.');
    }

    $body = $media['message_body'];
    $messageType = $media['message_type'];
    $download = isset($_GET['download']) && $_GET['download'] === '1';

    $mimeExtMap = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
        'video/quicktime' => 'mov',
        'audio/webm' => 'webm',
        'audio/ogg' => 'ogg',
        'application/ogg' => 'ogg',
        'audio/mpeg' => 'mp3',
        'audio/mp4' => 'm4a',
        'audio/wav' => 'wav',
        'audio/x-wav' => 'wav',
        'audio/aac' => 'aac',
        'application/pdf' => 'pdf',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.ms-powerpoint' => 'ppt',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'text/plain' => 'txt',
        'text/csv' => 'csv'
    ];

    // =====================================================
    // CASE 1: BASE64 DATA URL (Vercel + TiDB Cloud)
    // =====================================================
    if (strpos($body, 'data:') === 0 && preg_match('/^data:([^;]+);base64,(.*)$/s', $body, $m)) {
        $mimeType = strtolower(trim($m[1]));
        $binary = base64_decode($m[2], true);

        if ($binary === false || strlen($binary) === 0) {
            http_response_code(500);
            exit('Invalid media data.');
        }

        if ($messageType === 'voice' && $mimeType === 'video/webm') {
            $mimeType = 'audio/webm';
        }
        if ($messageType === 'voice' && $mimeType === 'application/ogg') {
            $mimeType = 'audio/ogg';
        }

        $extension = $mimeExtMap[$mimeType] ?? 'bin';
        $safeFilename = 'attachment.' . $extension;
        $disposition = ($download || $messageType === 'document') ? 'attachment' : 'inline';
        $size = strlen($binary);

        $start = 0;
        $end = $size - 1;
        $status = 200;

        if (!empty($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'], $matches)) {
            if ($matches[1] === '' && $matches[2] === '') {
                http_response_code(416);
                header("Content-Range: bytes */$size");
                exit;
            }
            if ($matches[1] === '') {
                $suffixLength = (int) $matches[2];
                $start = max(0, $size - $suffixLength);
            } else {
                $start = (int) $matches[1];
                if ($matches[2] !== '') {
                    $end = min($size - 1, (int) $matches[2]);
                }
            }
            if ($start > $end || $start >= $size) {
                http_response_code(416);
                header("Content-Range: bytes */$size");
                exit;
            }
            $status = 206;
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $length = $end - $start + 1;
        http_response_code($status);
        header('Content-Type: ' . $mimeType);
        header('X-Content-Type-Options: nosniff');
        header('Accept-Ranges: bytes');
        header('Cache-Control: private, no-store');
        header('Content-Disposition: ' . $disposition . '; filename="' . $safeFilename . '"');
        if ($status === 206) {
            header("Content-Range: bytes $start-$end/$size");
        }
        header('Content-Length: ' . $length);

        echo substr($binary, $start, $length);
        exit;
    }

    // =====================================================
    // CASE 2: LOCAL FILE PATH (XAMPP / Localhost)
    // =====================================================
    $relativePath = str_replace('\\', '/', $body);
    $relativePath = ltrim($relativePath, '/');

    if (
        strpos($relativePath, 'uploads/chat_media/') !== 0 ||
        strpos($relativePath, '..') !== false
    ) {
        http_response_code(403);
        exit('Invalid media path.');
    }

    $baseDirectory = realpath(__DIR__ . '/../uploads/chat_media');
    $filePath = realpath(__DIR__ . '/../' . $relativePath);

    if (!$baseDirectory || !$filePath) {
        http_response_code(404);
        exit('Media file not found.');
    }

    $normBase = str_replace('\\', '/', $baseDirectory) . '/';
    $normFile = str_replace('\\', '/', $filePath);

    if (
        strpos($normFile, $normBase) !== 0 ||
        !is_file($filePath) ||
        !is_readable($filePath)
    ) {
        http_response_code(404);
        exit('Media file not found.');
    }

    $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
    $extMimeMap = array_flip($mimeExtMap);
    $extMimeMap['jpg'] = 'image/jpeg';
    $extMimeMap['jpeg'] = 'image/jpeg';
    $extMimeMap['webm'] = ($messageType === 'voice' || $messageType === 'audio') ? 'audio/webm' : 'video/webm';

    if (class_exists('finfo')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($filePath) ?: ($extMimeMap[$extension] ?? 'application/octet-stream');
    } else {
        $mimeType = $extMimeMap[$extension] ?? 'application/octet-stream';
    }

    if ($messageType === 'voice' && $mimeType === 'video/webm') {
        $mimeType = 'audio/webm';
    }
    if ($messageType === 'voice' && $mimeType === 'application/ogg') {
        $mimeType = 'audio/ogg';
    }

    $size = filesize($filePath);
    if ($size === false || $size <= 0) {
        http_response_code(404);
        exit('Empty media file.');
    }

    $safeFilename = 'attachment.' . $extension;
    $disposition = ($download || $messageType === 'document') ? 'attachment' : 'inline';

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    http_response_code(200);
    header('Content-Type: ' . $mimeType);
    header('X-Content-Type-Options: nosniff');
    header('Accept-Ranges: bytes');
    header('Cache-Control: private, no-store');
    header('Content-Disposition: ' . $disposition . '; filename="' . $safeFilename . '"');
    header('Content-Length: ' . $size);

    readfile($filePath);
    exit;

} catch (Throwable $e) {
    error_log('Media view error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to display media.');
}