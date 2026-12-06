<?php

declare(strict_types=1);

require_once __DIR__ . '/src/TempStorage.php';

$token = (string) ($_GET['token'] ?? '');
$storage = new TempStorage();
$storage->cleanupExpired();

$output = $storage->getOutput($token);
if ($output === null) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Download link is invalid or has expired.';
    exit;
}

$filePath = $output['path'];
$filename = $output['filename'];
$fileSize = filesize($filePath);

if ($fileSize === false || !is_readable($filePath)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Compressed file could not be read.';
    exit;
}

while (ob_get_level() > 0) {
    ob_end_clean();
}

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . $fileSize);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate');

readfile($filePath);
exit;
