<?php

declare(strict_types=1);

/**
 * Manages isolated temporary directories and downloadable output files
 * outside the web root so uploaded/temporary PDFs cannot be accessed directly.
 */
final class TempStorage
{
    private const BASE_DIR_NAME = 'pdf_compressor_storage';
    private const OUTPUT_TTL_SECONDS = 900; // 15 minutes
    private const WORK_TTL_SECONDS = 300;   // 5 minutes fallback for crashed runs

    private string $baseDir;
    private string $workDir;
    private string $outputsDir;

    public function __construct(?string $baseDir = null)
    {
        $root = $baseDir ?? (sys_get_temp_dir() . DIRECTORY_SEPARATOR . self::BASE_DIR_NAME);
        $this->baseDir = rtrim($root, DIRECTORY_SEPARATOR);
        $this->workDir = $this->baseDir . DIRECTORY_SEPARATOR . 'work';
        $this->outputsDir = $this->baseDir . DIRECTORY_SEPARATOR . 'outputs';

        $this->ensureDirectory($this->baseDir);
        $this->ensureDirectory($this->workDir);
        $this->ensureDirectory($this->outputsDir);
    }

    /**
     * Creates a unique per-request working directory for input and trial PDFs.
     */
    public function createWorkDir(): string
    {
        $id = bin2hex(random_bytes(16));
        $path = $this->workDir . DIRECTORY_SEPARATOR . $id;
        $this->ensureDirectory($path);
        return $path;
    }

    /**
     * Stores the final compressed PDF under a cryptographic token and returns the token.
     */
    public function storeOutput(string $sourceFile, string $originalFilename): string
    {
        if (!is_file($sourceFile)) {
            throw new RuntimeException('Compressed output file could not be found.');
        }

        $token = bin2hex(random_bytes(16));
        $pdfPath = $this->getOutputPdfPath($token);
        $metaPath = $this->getOutputMetaPath($token);

        if (!@rename($sourceFile, $pdfPath)) {
            if (!@copy($sourceFile, $pdfPath)) {
                throw new RuntimeException('Failed to store compressed PDF for download.');
            }
            @unlink($sourceFile);
        }

        @chmod($pdfPath, 0600);

        $meta = [
            'filename' => $this->sanitizeDownloadFilename($originalFilename),
            'created_at' => time(),
        ];
        file_put_contents($metaPath, json_encode($meta, JSON_THROW_ON_ERROR), LOCK_EX);
        @chmod($metaPath, 0600);

        return $token;
    }

    /**
     * Retrieves the stored PDF path and sanitized download name for a valid token.
     *
     * @return array{path: string, filename: string}|null
     */
    public function getOutput(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            return null;
        }

        $pdfPath = $this->getOutputPdfPath($token);
        $metaPath = $this->getOutputMetaPath($token);

        if (!is_file($pdfPath) || !is_file($metaPath)) {
            return null;
        }

        $rawMeta = @file_get_contents($metaPath);
        if ($rawMeta === false) {
            return null;
        }

        $meta = json_decode($rawMeta, true);
        if (!is_array($meta) || empty($meta['filename'])) {
            return null;
        }

        $createdAt = (int) ($meta['created_at'] ?? 0);
        if ($createdAt > 0 && (time() - $createdAt) > self::OUTPUT_TTL_SECONDS) {
            $this->deleteOutput($token);
            return null;
        }

        return [
            'path' => $pdfPath,
            'filename' => (string) $meta['filename'],
        ];
    }

    /**
     * Deletes a stored downloadable output and its metadata.
     */
    public function deleteOutput(string $token): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            return;
        }

        @unlink($this->getOutputPdfPath($token));
        @unlink($this->getOutputMetaPath($token));
    }

    /**
     * Recursively removes a temporary working directory.
     */
    public function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $realBase = realpath($this->workDir);
        $realDir = realpath($dir);
        if ($realBase === false || $realDir === false || !str_starts_with($realDir, $realBase . DIRECTORY_SEPARATOR)) {
            return;
        }

        $items = scandir($realDir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $realDir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($full)) {
                $this->removeDirectory($full);
            } else {
                @unlink($full);
            }
        }

        @rmdir($realDir);
    }

    /**
     * Removes stale files left behind by expired downloads or interrupted requests.
     */
    public function cleanupExpired(): void
    {
        $now = time();

        $outputEntries = @scandir($this->outputsDir) ?: [];
        foreach ($outputEntries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $this->outputsDir . DIRECTORY_SEPARATOR . $entry;
            $mtime = @filemtime($full);
            if ($mtime !== false && ($now - $mtime) > self::OUTPUT_TTL_SECONDS) {
                @unlink($full);
            }
        }

        $workEntries = @scandir($this->workDir) ?: [];
        foreach ($workEntries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $this->workDir . DIRECTORY_SEPARATOR . $entry;
            $mtime = @filemtime($full);
            if (is_dir($full) && $mtime !== false && ($now - $mtime) > self::WORK_TTL_SECONDS) {
                $this->removeDirectory($full);
            }
        }
    }

    private function getOutputPdfPath(string $token): string
    {
        return $this->outputsDir . DIRECTORY_SEPARATOR . $token . '.pdf';
    }

    private function getOutputMetaPath(string $token): string
    {
        return $this->outputsDir . DIRECTORY_SEPARATOR . $token . '.json';
    }

    private function ensureDirectory(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to initialize temporary storage directory.');
        }
        @chmod($dir, 0700);
    }

    private function sanitizeDownloadFilename(string $originalFilename): string
    {
        $base = pathinfo($originalFilename, PATHINFO_FILENAME);
        $clean = preg_replace('/[^A-Za-z0-9._-]+/', '_', $base) ?? 'document';
        $clean = trim($clean, '._-');
        if ($clean === '') {
            $clean = 'document';
        }
        return substr($clean, 0, 120) . '_compressed.pdf';
    }
}
