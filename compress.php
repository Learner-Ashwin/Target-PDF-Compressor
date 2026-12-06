<?php

declare(strict_types=1);

require_once __DIR__ . '/src/UploadConfig.php';
require_once __DIR__ . '/src/TempStorage.php';
require_once __DIR__ . '/src/PdfCompressor.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function jsonError(string $message, int $statusCode = 400): never
{
    http_response_code($statusCode);
    echo json_encode([
        'success' => false,
        'error' => $message,
    ], JSON_THROW_ON_ERROR);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('Method not allowed. Use POST.', 405);
}

@set_time_limit(120);

$maxUploadBytes = UploadConfig::getEffectiveMaxUploadBytes();
$postMaxBytes = UploadConfig::parseIniSize((string) ini_get('post_max_size'));
$contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);

if (empty($_FILES) && empty($_POST) && $contentLength > 0 && $postMaxBytes > 0 && $contentLength > $postMaxBytes) {
    jsonError(sprintf(
        'Uploaded file exceeds the server upload limit (%s).',
        UploadConfig::formatBytes($maxUploadBytes)
    ), 413);
}

if (!isset($_FILES['pdf']) || !is_array($_FILES['pdf'])) {
    jsonError('No PDF file was uploaded.');
}

$file = $_FILES['pdf'];
$uploadError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);

if ($uploadError !== UPLOAD_ERR_OK) {
    $errorMsg = match ($uploadError) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => sprintf(
            'File is too large. Maximum allowed upload size is %s.',
            UploadConfig::formatBytes($maxUploadBytes)
        ),
        UPLOAD_ERR_PARTIAL => 'File upload was interrupted. Please try again.',
        UPLOAD_ERR_NO_FILE => 'Please select a PDF file to compress.',
        UPLOAD_ERR_NO_TMP_DIR => 'Server error: missing temporary upload directory.',
        UPLOAD_ERR_CANT_WRITE => 'Server error: failed to write uploaded file.',
        default => 'File upload failed. Please try again.',
    };
    jsonError($errorMsg, $uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE ? 413 : 400);
}

$tmpUploadPath = (string) ($file['tmp_name'] ?? '');
if ($tmpUploadPath === '' || !is_uploaded_file($tmpUploadPath)) {
    jsonError('Invalid file upload.');
}

$uploadedSize = (int) ($file['size'] ?? 0);
if ($uploadedSize <= 0) {
    jsonError('The uploaded file is empty.');
}

if ($uploadedSize > $maxUploadBytes) {
    jsonError(sprintf(
        'File exceeds maximum upload limit of %s.',
        UploadConfig::formatBytes($maxUploadBytes)
    ), 413);
}

$targetUnit = strtolower(trim((string) ($_POST['target_unit'] ?? 'kb')));
if (!in_array($targetUnit, ['kb', 'mb'], true)) {
    jsonError('Invalid target size unit. Use KB or MB.');
}

$rawTargetValue = trim((string) ($_POST['target_value'] ?? $_POST['target_kb'] ?? ''));
$maxTargetBytes = UploadConfig::MAX_TARGET_KB * 1024;
$minTargetBytes = UploadConfig::MIN_TARGET_KB * 1024;

if ($targetUnit === 'kb') {
    if ($rawTargetValue === '' || !ctype_digit($rawTargetValue)) {
        jsonError('Please enter a valid whole-number target size in KB (e.g. 499).');
    }

    $targetKb = (int) $rawTargetValue;
    if ($targetKb < UploadConfig::MIN_TARGET_KB || $targetKb > UploadConfig::MAX_TARGET_KB) {
        jsonError(sprintf(
            'Target size must be between %d KB and %s KB.',
            UploadConfig::MIN_TARGET_KB,
            number_format(UploadConfig::MAX_TARGET_KB)
        ));
    }

    $targetValue = $targetKb;
    $targetBytes = $targetKb * 1024;
} else {
    if ($rawTargetValue === '' || preg_match('/^\d+(?:\.\d+)?$/', $rawTargetValue) !== 1) {
        jsonError('Please enter a valid target size in MB (e.g. 1.5).');
    }

    $targetMb = (float) $rawTargetValue;
    $targetBytes = (int) round($targetMb * 1048576);
    if ($targetBytes < $minTargetBytes || $targetBytes > $maxTargetBytes) {
        jsonError(sprintf(
            'Target size must be between %d KB and %s MB.',
            UploadConfig::MIN_TARGET_KB,
            number_format(UploadConfig::MAX_TARGET_KB / 1024, 0)
        ));
    }

    $targetValue = $targetMb;
    $targetKb = (int) max(1, round($targetBytes / 1024));
}

if (PdfCompressor::getGhostscriptVersion() === null) {
    jsonError('Ghostscript is not installed or not accessible on this server.', 500);
}

$allowLowQuality = in_array(
    strtolower(trim((string) ($_POST['allow_low_quality'] ?? ''))),
    ['1', 'true', 'yes'],
    true
);

$storage = new TempStorage();
$storage->cleanupExpired();
$workDir = $storage->createWorkDir();

try {
    $inputPath = $workDir . DIRECTORY_SEPARATOR . 'input.pdf';
    if (!move_uploaded_file($tmpUploadPath, $inputPath)) {
        throw new RuntimeException('Failed to move uploaded file into isolated workspace.');
    }

    $compressor = new PdfCompressor();
    $result = $compressor->compressToTarget($inputPath, $targetBytes, $workDir, $allowLowQuality);

    $requiresConfirmation = ($result['status'] === 'confirmation_required');
    $downloadUrl = null;
    if (!$requiresConfirmation || $result['final_size'] < $result['original_size']) {
        $originalFilename = (string) ($file['name'] ?? 'document.pdf');
        $token = $storage->storeOutput($result['output_path'], $originalFilename);
        $downloadUrl = 'download.php?token=' . $token;
    }

    echo json_encode([
        'success' => true,
        'requires_confirmation' => $requiresConfirmation,
        'download_url' => $downloadUrl,
        'original_size' => $result['original_size'],
        'final_size' => $result['final_size'],
        'target_size' => $result['target_size'],
        'target_kb' => $targetKb,
        'target_unit' => $targetUnit,
        'target_value' => $targetValue,
        'compression_percent' => $result['compression_percent'],
        'status' => $result['status'],
        'status_label' => $result['status_label'],
        'message' => $result['message'],
        'exact_match' => $result['exact_match'],
        'readability_hampered' => $result['readability_hampered'],
        'padded_bytes' => $result['padded_bytes'],
        'attempts_count' => $result['attempts_count'],
        'attempts' => $result['attempts'],
    ], JSON_THROW_ON_ERROR);
} catch (InvalidArgumentException $e) {
    jsonError($e->getMessage(), 400);
} catch (Throwable $e) {
    jsonError('Compression failed: ' . $e->getMessage(), 500);
} finally {
    // Immediately delete uploaded original and all intermediate candidate files.
    $storage->removeDirectory($workDir);
}
