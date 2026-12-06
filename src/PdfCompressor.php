<?php

declare(strict_types=1);

/**
 * Target-size PDF compression engine powered by Ghostscript.
 *
 * Uses safe process execution (proc_open with argument arrays), multi-tier
 * DPI + binary-search JPEG QFactor optimization, safe PDF whitespace padding
 * when appropriate, and Ghostscript validation on the final output.
 */
final class PdfCompressor
{
    private const GS_BINARY = 'gs';
    private const PROCESS_TIMEOUT_SECONDS = 30;
    private const TOTAL_BUDGET_SECONDS = 90;

    // Quality tiers ordered from highest visual fidelity to minimum acceptable readability.
    private const DPI_TIERS = [200, 150, 110, 85, 72];

    // QFactor bounds in Ghostscript pdfwrite (lower = higher JPEG quality, larger file).
    private const QFACTOR_MIN = 0.08;
    private const QFACTOR_MAX = 1.65;
    private const QFACTOR_FLOOR_FALLBACK = 1.80;
    private const BINARY_SEARCH_MAX_ITERS = 7;
    private const BINARY_SEARCH_EPSILON = 0.015;

    // Safe whitespace padding bounds.
    private const MAX_TRAILING_EOF_PADDING = 900; // Keeps %%EOF inside the last 1024 bytes per PDF spec.
    private const MAX_PRE_STARTXREF_PADDING_BYTES = 131072; // 128 KB absolute cap.
    private const MAX_PRE_STARTXREF_PADDING_RATIO = 0.25;   // At most 25% of target size.

    private float $startTime = 0.0;
    private int $attemptCounter = 0;

    /** @var array<int, array<string, mixed>> */
    private array $attempts = [];

    /**
     * Checks whether Ghostscript is available and returns its version string.
     */
    public static function getGhostscriptVersion(): ?string
    {
        $result = self::runProcess([self::GS_BINARY, '--version'], 5);
        if ($result['exit_code'] !== 0) {
            return null;
        }
        $version = trim($result['stdout']);
        return $version !== '' ? $version : null;
    }

    /**
     * Validates an uploaded file as a genuine, readable PDF and compresses it
     * toward $targetBytes inside $workDir.
     *
     * @return array{
     *     output_path: string,
     *     original_size: int,
     *     final_size: int,
     *     target_size: int,
     *     status: string,
     *     status_label: string,
     *     message: string,
     *     exact_match: bool,
     *     padded_bytes: int,
     *     compression_percent: float,
     *     attempts_count: int,
     *     attempts: array<int, array<string, mixed>>
     * }
     */
    public function compressToTarget(string $inputPath, int $targetBytes, string $workDir): array
    {
        $this->startTime = microtime(true);
        $this->attemptCounter = 0;
        $this->attempts = [];

        if ($targetBytes < 1024) {
            throw new InvalidArgumentException('Target size must be at least 1 KB (1,024 bytes).');
        }

        $this->validatePdfFile($inputPath);

        $originalSize = filesize($inputPath);
        if ($originalSize === false || $originalSize <= 0) {
            throw new InvalidArgumentException('Uploaded PDF file is empty or unreadable.');
        }

        // Case 1: Original file is already at or below the requested target size.
        if ($originalSize <= $targetBytes) {
            $outputPath = $workDir . DIRECTORY_SEPARATOR . 'final_original.pdf';
            if (!@copy($inputPath, $outputPath)) {
                throw new RuntimeException('Failed to prepare output PDF.');
            }

            $isExact = ($originalSize === $targetBytes);
            return $this->buildResult(
                outputPath: $outputPath,
                originalSize: $originalSize,
                finalSize: $originalSize,
                targetBytes: $targetBytes,
                status: $isExact ? 'exact_match' : 'already_under_target',
                statusLabel: $isExact ? 'Exact Target Match' : 'Already Under Target',
                message: $isExact
                    ? 'The uploaded PDF already matches your exact target size.'
                    : 'The uploaded PDF is already smaller than your target size, so it was kept untouched to preserve 100% original quality.',
                paddedBytes: 0
            );
        }

        $bestUnder = null;       // Best candidate with size <= targetBytes (prioritizing highest quality)
        $smallestOverall = null; // Smallest candidate overall (fallback if target is unachievable)

        // Step 1: Try lossless structural optimization first (no downsampling, no forced JPEG recompression).
        $lossless = $this->runCompressionAttempt($inputPath, $workDir, 'lossless', null, null);
        if ($lossless !== null) {
            $this->updateCandidates($lossless, $targetBytes, $bestUnder, $smallestOverall);
        }

        // Step 2: If lossless didn't hit <= targetBytes, search DPI tiers + QFactor via binary search.
        if ($bestUnder === null) {
            $previousProbeSize = null;

            foreach (self::DPI_TIERS as $dpi) {
                if ($this->isBudgetExceeded()) {
                    break;
                }

                // Probe the lowest acceptable quality (highest QFactor) for this DPI tier first.
                $probe = $this->runCompressionAttempt($inputPath, $workDir, "dpi_{$dpi}_probe", $dpi, self::QFACTOR_MAX);
                if ($probe === null) {
                    continue;
                }

                $this->updateCandidates($probe, $targetBytes, $bestUnder, $smallestOverall);

                if ($probe['size'] > $targetBytes) {
                    // If size barely changed compared to the previous lower-compression DPI probe,
                    // PDF size is likely dominated by fonts/vectors rather than raster images.
                    if (
                        $previousProbeSize !== null
                        && $dpi <= 110
                        && abs($probe['size'] - $previousProbeSize) <= 256
                    ) {
                        break;
                    }
                    $previousProbeSize = $probe['size'];
                    continue;
                }

                // This DPI tier can achieve <= targetBytes!
                // Check the highest quality (lowest QFactor) at this DPI tier before binary searching.
                $highQuality = $this->runCompressionAttempt($inputPath, $workDir, "dpi_{$dpi}_hq", $dpi, self::QFACTOR_MIN);
                if ($highQuality !== null) {
                    $this->updateCandidates($highQuality, $targetBytes, $bestUnder, $smallestOverall);
                    if ($highQuality['size'] <= $targetBytes) {
                        // Even high quality at this DPI is under target; no need to degrade further.
                        break;
                    }
                }

                // Binary search QFactor in [QFACTOR_MIN, QFACTOR_MAX] for highest quality <= targetBytes.
                $low = self::QFACTOR_MIN;
                $high = self::QFACTOR_MAX;

                for ($iter = 0; $iter < self::BINARY_SEARCH_MAX_ITERS; $iter++) {
                    if ($this->isBudgetExceeded() || ($high - $low) < self::BINARY_SEARCH_EPSILON) {
                        break;
                    }

                    $mid = round(($low + $high) / 2.0, 3);
                    if ($mid <= $low || $mid >= $high) {
                        break;
                    }

                    $candidate = $this->runCompressionAttempt($inputPath, $workDir, "dpi_{$dpi}_bs", $dpi, $mid);
                    if ($candidate === null) {
                        break;
                    }

                    $this->updateCandidates($candidate, $targetBytes, $bestUnder, $smallestOverall);

                    if ($candidate['size'] === $targetBytes) {
                        break;
                    }

                    if ($candidate['size'] < $targetBytes) {
                        // Target satisfied; try moving toward higher quality (smaller QFactor).
                        $high = $mid;
                        if (($targetBytes - $candidate['size']) <= 256) {
                            break;
                        }
                    } else {
                        // Still too large; move toward stronger compression (larger QFactor).
                        $low = $mid;
                    }
                }

                // Found the highest-DPI tier capable of reaching <= targetBytes.
                break;
            }

            // One cautious fallback check at minimum acceptable floor (72 DPI, QFactor 1.80) if still over target.
            if ($bestUnder === null && !$this->isBudgetExceeded()) {
                $floor = $this->runCompressionAttempt($inputPath, $workDir, 'floor_72', 72, self::QFACTOR_FLOOR_FALLBACK);
                if ($floor !== null) {
                    $this->updateCandidates($floor, $targetBytes, $bestUnder, $smallestOverall);
                }
            }
        }

        // Step 3: Evaluate result & attempt safe exact-byte padding if slightly under target.
        if ($bestUnder !== null) {
            $chosenPath = $bestUnder['path'];
            $chosenSize = $bestUnder['size'];
            $paddedBytes = 0;

            if ($chosenSize < $targetBytes) {
                $paddingResult = $this->trySafePadding($chosenPath, $targetBytes, $workDir);
                if ($paddingResult !== null) {
                    $chosenPath = $paddingResult['path'];
                    $chosenSize = $paddingResult['size'];
                    $paddedBytes = $paddingResult['padded_bytes'];
                }
            }

            $isExact = ($chosenSize === $targetBytes);
            if ($isExact) {
                $message = $paddedBytes > 0
                    ? sprintf(
                        'Exact target reached (%s bytes, including %s bytes of validated PDF whitespace padding).',
                        number_format($chosenSize),
                        number_format($paddedBytes)
                    )
                    : sprintf('Exact target reached (%s bytes) without padding.', number_format($chosenSize));

                return $this->buildResult(
                    outputPath: $chosenPath,
                    originalSize: $originalSize,
                    finalSize: $chosenSize,
                    targetBytes: $targetBytes,
                    status: 'exact_match',
                    statusLabel: 'Exact Target Match',
                    message: $message,
                    paddedBytes: $paddedBytes
                );
            }

            return $this->buildResult(
                outputPath: $chosenPath,
                originalSize: $originalSize,
                finalSize: $chosenSize,
                targetBytes: $targetBytes,
                status: 'under_target',
                statusLabel: 'Compressed Under Target',
                message: sprintf(
                    'Compressed below your target to %s bytes (exact byte padding was skipped because the %s-byte gap exceeded safe PDF padding limits).',
                    number_format($chosenSize),
                    number_format($targetBytes - $chosenSize)
                ),
                paddedBytes: 0
            );
        }

        // Target could not be reached within acceptable readability bounds.
        if ($smallestOverall !== null && $smallestOverall['size'] < $originalSize) {
            return $this->buildResult(
                outputPath: $smallestOverall['path'],
                originalSize: $originalSize,
                finalSize: $smallestOverall['size'],
                targetBytes: $targetBytes,
                status: 'target_unachievable',
                statusLabel: 'Target Not Achievable Without Quality Loss',
                message: sprintf(
                    'Could not reach %s bytes without unacceptable quality loss. Returning the best readable result at %s bytes.',
                    number_format($targetBytes),
                    number_format($smallestOverall['size'])
                ),
                paddedBytes: 0
            );
        }

        // Even Ghostscript could not reduce the file size below the original.
        $fallbackPath = $workDir . DIRECTORY_SEPARATOR . 'final_uncompressed.pdf';
        if (!@copy($inputPath, $fallbackPath)) {
            throw new RuntimeException('Failed to prepare fallback PDF output.');
        }

        return $this->buildResult(
            outputPath: $fallbackPath,
            originalSize: $originalSize,
            finalSize: $originalSize,
            targetBytes: $targetBytes,
            status: 'target_unachievable',
            statusLabel: 'Cannot Compress Further',
            message: 'This PDF is already tightly optimized and could not be reduced further without unacceptable quality loss.',
            paddedBytes: 0
        );
    }

    /**
     * Validates MIME type, PDF header/EOF signatures, and Ghostscript readability.
     */
    private function validatePdfFile(string $inputPath): void
    {
        if (!is_file($inputPath) || !is_readable($inputPath)) {
            throw new InvalidArgumentException('Uploaded file could not be read.');
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($inputPath);
        if (!in_array($mime, ['application/pdf', 'application/x-pdf'], true)) {
            throw new InvalidArgumentException('Invalid file type. Please upload a genuine PDF file.');
        }

        $handle = @fopen($inputPath, 'rb');
        if ($handle === false) {
            throw new InvalidArgumentException('Unable to open uploaded file.');
        }

        $header = fread($handle, 1024);
        $size = filesize($inputPath);
        $tailOffset = ($size !== false && $size > 2048) ? $size - 2048 : 0;
        fseek($handle, $tailOffset);
        $tail = fread($handle, 2048);
        fclose($handle);

        if ($header === false || !str_contains($header, '%PDF-')) {
            throw new InvalidArgumentException('The uploaded file is missing a valid %PDF- header.');
        }

        if ($tail === false || !str_contains($tail, '%%EOF')) {
            throw new InvalidArgumentException('The uploaded PDF appears truncated or corrupted (missing %%EOF marker).');
        }

        if (!$this->validateWithGhostscript($inputPath, $errorDetail)) {
            throw new InvalidArgumentException($errorDetail);
        }
    }

    /**
     * Runs Ghostscript nullpage device to confirm the PDF opens cleanly.
     */
    private function validateWithGhostscript(string $pdfPath, ?string &$errorDetail = null): bool
    {
        $cmd = [
            self::GS_BINARY,
            '-sDEVICE=nullpage',
            '-dBATCH',
            '-dNOPAUSE',
            '-dQUIET',
            '-dSAFER',
            '-f',
            $pdfPath,
        ];

        $result = self::runProcess($cmd, self::PROCESS_TIMEOUT_SECONDS);
        if ($result['exit_code'] === 0) {
            return true;
        }

        $combined = strtolower($result['stderr'] . "\n" . $result['stdout']);
        if (str_contains($combined, 'password') || str_contains($combined, 'encrypted')) {
            $errorDetail = 'This PDF is password-protected or encrypted and cannot be processed.';
        } else {
            $errorDetail = 'Ghostscript could not parse this PDF. The file may be corrupted or invalid.';
        }

        return false;
    }

    /**
     * Executes a single Ghostscript compression pass and measures output size.
     *
     * @return array{path: string, size: int, dpi: ?int, qfactor: ?float, label: string}|null
     */
    private function runCompressionAttempt(
        string $inputPath,
        string $workDir,
        string $label,
        ?int $dpi,
        ?float $qFactor
    ): ?array {
        $this->attemptCounter++;
        $outPath = $workDir . DIRECTORY_SEPARATOR . sprintf('attempt_%02d.pdf', $this->attemptCounter);

        $cmd = [
            self::GS_BINARY,
            '-sDEVICE=pdfwrite',
            '-dCompatibilityLevel=1.4',
            '-dNOPAUSE',
            '-dBATCH',
            '-dQUIET',
            '-dSAFER',
            '-dDetectDuplicateImages=true',
            '-dCompressFonts=true',
            '-dSubsetFonts=true',
            '-dEmbedAllFonts=true',
            '-dUseFlateCompression=true',
        ];

        if ($dpi === null || $qFactor === null) {
            // Lossless structural optimization pass.
            $cmd[] = '-dDownsampleColorImages=false';
            $cmd[] = '-dDownsampleGrayImages=false';
            $cmd[] = '-dDownsampleMonoImages=false';
            $cmd[] = '-sOutputFile=' . $outPath;
        } else {
            $monoDpi = max(150, min(600, $dpi * 2));
            $qFormatted = sprintf('%.3f', $qFactor);
            $distillerPs = sprintf(
                '<< /ColorImageDict << /QFactor %s /Blend 1 /HSamples [2 1 1 2] /VSamples [2 1 1 2] >> '
                . '/GrayImageDict << /QFactor %s /Blend 1 /HSamples [2 1 1 2] /VSamples [2 1 1 2] >> >> setdistillerparams',
                $qFormatted,
                $qFormatted
            );

            $cmd[] = '-dDownsampleColorImages=true';
            $cmd[] = '-dColorImageDownsampleType=/Bicubic';
            $cmd[] = '-dColorImageDownsampleThreshold=1.0';
            $cmd[] = '-dColorImageResolution=' . $dpi;
            $cmd[] = '-dDownsampleGrayImages=true';
            $cmd[] = '-dGrayImageDownsampleType=/Bicubic';
            $cmd[] = '-dGrayImageDownsampleThreshold=1.0';
            $cmd[] = '-dGrayImageResolution=' . $dpi;
            $cmd[] = '-dDownsampleMonoImages=true';
            $cmd[] = '-dMonoImageDownsampleType=/Subsample';
            $cmd[] = '-dMonoImageDownsampleThreshold=1.0';
            $cmd[] = '-dMonoImageResolution=' . $monoDpi;
            $cmd[] = '-dAutoFilterColorImages=false';
            $cmd[] = '-dColorImageFilter=/DCTEncode';
            $cmd[] = '-dAutoFilterGrayImages=false';
            $cmd[] = '-dGrayImageFilter=/DCTEncode';
            $cmd[] = '-sOutputFile=' . $outPath;
            $cmd[] = '-c';
            $cmd[] = $distillerPs;
        }

        $cmd[] = '-f';
        $cmd[] = $inputPath;

        $proc = self::runProcess($cmd, self::PROCESS_TIMEOUT_SECONDS);
        if ($proc['exit_code'] !== 0 || !is_file($outPath)) {
            @unlink($outPath);
            return null;
        }

        $size = filesize($outPath);
        if ($size === false || $size <= 0) {
            @unlink($outPath);
            return null;
        }

        $entry = [
            'path' => $outPath,
            'size' => $size,
            'dpi' => $dpi,
            'qfactor' => $qFactor,
            'label' => $label,
        ];

        $this->attempts[] = [
            'attempt' => $this->attemptCounter,
            'dpi' => $dpi,
            'qfactor' => $qFactor,
            'size' => $size,
            'label' => $label,
        ];

        return $entry;
    }

    /**
     * Pads a compressed PDF with harmless whitespace to reach $targetBytes,
     * then validates that the padded PDF opens cleanly in Ghostscript.
     *
     * @return array{path: string, size: int, padded_bytes: int}|null
     */
    private function trySafePadding(string $sourcePath, int $targetBytes, string $workDir): ?array
    {
        $data = @file_get_contents($sourcePath);
        if ($data === false) {
            return null;
        }

        $currentSize = strlen($data);
        $gap = $targetBytes - $currentSize;
        if ($gap <= 0) {
            return null;
        }

        $paddedData = null;

        if ($gap <= self::MAX_TRAILING_EOF_PADDING) {
            // Small padding after %%EOF keeps %%EOF within the last 1024 bytes (ISO 32000-1 safe).
            $padding = ($gap === 1) ? "\n" : str_repeat(' ', $gap - 1) . "\n";
            $paddedData = $data . $padding;
        } else {
            // For larger gaps (e.g., between discrete JPEG quantization steps), only pad up to
            // the safe cap and insert whitespace right before `startxref` so xref offsets stay valid
            // and both `startxref` and `%%EOF` remain at the very end of the file.
            $maxAllowed = min(
                self::MAX_PRE_STARTXREF_PADDING_BYTES,
                (int) floor($targetBytes * self::MAX_PRE_STARTXREF_PADDING_RATIO)
            );
            if ($gap > $maxAllowed) {
                return null;
            }

            $tailSearchStart = max(0, $currentSize - 1024);
            $startXrefPos = strrpos($data, 'startxref', $tailSearchStart);
            if ($startXrefPos === false) {
                return null;
            }

            $padding = ($gap === 1) ? "\n" : str_repeat(' ', $gap - 1) . "\n";
            $paddedData = substr($data, 0, $startXrefPos) . $padding . substr($data, $startXrefPos);
        }

        if (strlen($paddedData) !== $targetBytes) {
            return null;
        }

        // Verify %%EOF remains within the last 1024 bytes of the padded PDF.
        $lastKb = substr($paddedData, max(0, $targetBytes - 1024));
        if (!str_contains($lastKb, '%%EOF')) {
            return null;
        }

        $paddedPath = $workDir . DIRECTORY_SEPARATOR . 'final_padded.pdf';
        if (@file_put_contents($paddedPath, $paddedData, LOCK_EX) !== $targetBytes) {
            @unlink($paddedPath);
            return null;
        }

        // Validate that Ghostscript still opens the padded PDF without any error.
        if (!$this->validateWithGhostscript($paddedPath)) {
            @unlink($paddedPath);
            return null;
        }

        $actualSize = filesize($paddedPath);
        if ($actualSize !== $targetBytes) {
            @unlink($paddedPath);
            return null;
        }

        return [
            'path' => $paddedPath,
            'size' => $actualSize,
            'padded_bytes' => $gap,
        ];
    }

    /**
     * Tracks the best candidate under/at target and the smallest candidate overall.
     *
     * @param array{path: string, size: int, dpi: ?int, qfactor: ?float, label: string} $candidate
     * @param array{path: string, size: int, dpi: ?int, qfactor: ?float, label: string}|null $bestUnder
     * @param array{path: string, size: int, dpi: ?int, qfactor: ?float, label: string}|null $smallestOverall
     */
    private function updateCandidates(
        array $candidate,
        int $targetBytes,
        ?array &$bestUnder,
        ?array &$smallestOverall
    ): void {
        if ($smallestOverall === null || $candidate['size'] < $smallestOverall['size']) {
            $smallestOverall = $candidate;
        }

        if ($candidate['size'] <= $targetBytes) {
            if ($bestUnder === null) {
                $bestUnder = $candidate;
                return;
            }

            // Prefer exact match; otherwise prefer higher DPI, then lower QFactor (higher quality),
            // and finally closer to targetBytes.
            if ($candidate['size'] === $targetBytes && $bestUnder['size'] !== $targetBytes) {
                $bestUnder = $candidate;
                return;
            }

            $candDpi = $candidate['dpi'] ?? PHP_INT_MAX;
            $bestDpi = $bestUnder['dpi'] ?? PHP_INT_MAX;

            if ($candDpi > $bestDpi) {
                $bestUnder = $candidate;
            } elseif ($candDpi === $bestDpi) {
                $candQ = $candidate['qfactor'] ?? 0.0;
                $bestQ = $bestUnder['qfactor'] ?? 0.0;
                if ($candQ < $bestQ || ($candQ === $bestQ && $candidate['size'] > $bestUnder['size'])) {
                    $bestUnder = $candidate;
                }
            }
        }
    }

    private function isBudgetExceeded(): bool
    {
        return (microtime(true) - $this->startTime) >= self::TOTAL_BUDGET_SECONDS;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildResult(
        string $outputPath,
        int $originalSize,
        int $finalSize,
        int $targetBytes,
        string $status,
        string $statusLabel,
        string $message,
        int $paddedBytes
    ): array {
        $compressionPercent = $originalSize > 0
            ? round((($originalSize - $finalSize) / $originalSize) * 100, 2)
            : 0.0;

        return [
            'output_path' => $outputPath,
            'original_size' => $originalSize,
            'final_size' => $finalSize,
            'target_size' => $targetBytes,
            'status' => $status,
            'status_label' => $statusLabel,
            'message' => $message,
            'exact_match' => ($finalSize === $targetBytes),
            'padded_bytes' => $paddedBytes,
            'compression_percent' => $compressionPercent,
            'attempts_count' => count($this->attempts),
            'attempts' => $this->attempts,
        ];
    }

    /**
     * Executes an external command safely without invoking a shell, enforcing a timeout.
     *
     * @param array<int, string> $command
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    private static function runProcess(array $command, int $timeoutSeconds): array
    {
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = @proc_open($command, $descriptors, $pipes);
        if (!is_resource($process)) {
            return ['exit_code' => -1, 'stdout' => '', 'stderr' => 'Failed to start process.'];
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $timeoutSeconds;
        $timedOut = false;

        while (true) {
            $stdout .= stream_get_contents($pipes[1]) ?: '';
            $stderr .= stream_get_contents($pipes[2]) ?: '';

            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }

            if (microtime(true) >= $deadline) {
                $timedOut = true;
                proc_terminate($process, 9);
                break;
            }

            usleep(20000); // 20 ms polling
        }

        $stdout .= stream_get_contents($pipes[1]) ?: '';
        $stderr .= stream_get_contents($pipes[2]) ?: '';

        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);
        if ($timedOut) {
            return ['exit_code' => -1, 'stdout' => $stdout, 'stderr' => 'Ghostscript timed out.'];
        }

        return [
            'exit_code' => $exitCode,
            'stdout' => $stdout,
            'stderr' => $stderr,
        ];
    }
}
