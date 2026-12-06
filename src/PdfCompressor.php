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
    private const PROCESS_TIMEOUT_SECONDS = 30;
    private const TOTAL_BUDGET_SECONDS = 90;

    private static bool $gsResolved = false;
    private static ?string $gsBinary = null;
    private static ?string $gsVersion = null;

    // Quality tiers ordered from highest visual fidelity to minimum acceptable readability.
    private const DPI_TIERS = [200, 150, 110, 85, 72];
    private const HIGH_DPI_TIERS = [300, 250];

    // Aggressive tiers used only after explicit user confirmation when readability may be hampered.
    private const LOW_QUALITY_DPI_TIERS = [50, 36, 24, 15];

    // QFactor bounds in Ghostscript pdfwrite (lower = higher JPEG quality, larger file).
    private const QFACTOR_MIN = 0.08;
    private const QFACTOR_MAX = 1.65;
    private const QFACTOR_FLOOR_FALLBACK = 1.80;
    private const QFACTOR_AGGRESSIVE_MIN = 0.50;
    private const QFACTOR_AGGRESSIVE_MAX = 5.00;
    private const QFACTOR_EXTREME_FLOOR = 8.00;
    private const EXTREME_FLOOR_DPI = 12;
    private const BINARY_SEARCH_MAX_ITERS = 7;
    private const BINARY_SEARCH_EPSILON = 0.015;
    private const DPI_BINARY_SEARCH_MAX_ITERS = 4;

    // Safe whitespace padding bounds.
    private const MAX_TRAILING_EOF_PADDING = 900; // Keeps %%EOF inside the last 1024 bytes per PDF spec.
    private const MAX_PRE_STARTXREF_PADDING_BYTES = 5242880; // 5 MB absolute cap.

    private float $startTime = 0.0;
    private int $attemptCounter = 0;

    /** @var array<int, array<string, mixed>> */
    private array $attempts = [];

    /**
     * Checks whether Ghostscript is available and returns its version string.
     */
    public static function getGhostscriptVersion(): ?string
    {
        self::resolveGhostscript();
        return self::$gsVersion;
    }

    /**
     * Resolves and caches the Ghostscript executable path and version.
     */
    private static function resolveGhostscript(): void
    {
        if (self::$gsResolved) {
            return;
        }
        self::$gsResolved = true;

        foreach (self::getGhostscriptCandidates() as $candidate) {
            $result = self::runProcess([$candidate, '--version'], 5);
            if ($result['exit_code'] === 0) {
                $version = trim($result['stdout']);
                if ($version !== '') {
                    self::$gsBinary = $candidate;
                    self::$gsVersion = $version;
                    return;
                }
            }
        }
    }

    /**
     * Returns candidate Ghostscript executable names/paths for the current OS.
     *
     * @return array<int, string>
     */
    private static function getGhostscriptCandidates(): array
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return ['gs'];
        }

        $candidates = ['gswin64c', 'gswin32c', 'gs'];

        $programDirs = [
            getenv('ProgramFiles') ?: 'C:\\Program Files' => 'gswin64c.exe',
            getenv('ProgramFiles(x86)') ?: 'C:\\Program Files (x86)' => 'gswin32c.exe',
        ];

        foreach ($programDirs as $baseDir => $exeName) {
            $pattern = rtrim($baseDir, '\\/') . '\\gs\\gs*\\bin\\' . $exeName;
            $matches = glob($pattern, GLOB_NOSORT);
            if (is_array($matches) && $matches !== []) {
                // Prefer the newest installed version first.
                rsort($matches, SORT_NATURAL);
                foreach ($matches as $match) {
                    $candidates[] = $match;
                }
            }
        }

        return array_values(array_unique($candidates));
    }

    private static function requireGhostscriptBinary(): string
    {
        self::resolveGhostscript();
        if (self::$gsBinary === null) {
            throw new RuntimeException('Ghostscript is not installed or not accessible on this server.');
        }
        return self::$gsBinary;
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
     *     readability_hampered: bool,
     *     padded_bytes: int,
     *     attempts_count: int,
     *     attempts: array<int, array<string, mixed>>,
     *     compression_percent: float
     * }
     */
    public function compressToTarget(
        string $inputPath,
        int $targetBytes,
        string $workDir,
        bool $allowLowQuality = false
    ): array {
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
                paddedBytes: 0,
                readabilityHampered: false
            );
        }

        $bestUnder = null;       // Best candidate with size <= targetBytes (prioritizing highest quality)
        $smallestOverall = null; // Smallest candidate overall (fallback if target is unachievable)
        $usedAggressiveCompression = false;

        // Step 1: Try lossless structural optimization first (no downsampling, no forced JPEG recompression).
        $lossless = $this->runCompressionAttempt($inputPath, $workDir, 'lossless', null, null);
        if ($lossless !== null) {
            $this->updateCandidates($lossless, $targetBytes, $bestUnder, $smallestOverall);
        }

        // Step 2A: If user has NOT yet confirmed readability degradation, search normal readable tiers first.
        if ($bestUnder === null && !$allowLowQuality) {
            $previousProbeSize = null;
            $lastFailedDpi = null;

            foreach (self::DPI_TIERS as $dpi) {
                if ($this->isBudgetExceeded()) {
                    break;
                }

                $tierResult = $this->searchDpiTier(
                    $inputPath,
                    $workDir,
                    $dpi,
                    self::QFACTOR_MIN,
                    self::QFACTOR_MAX,
                    $targetBytes,
                    $bestUnder,
                    $smallestOverall,
                    'dpi'
                );

                if ($tierResult['reached']) {
                    break;
                }

                $lastFailedDpi = $dpi;

                if ($tierResult['probe_size'] !== null) {
                    if (
                        $previousProbeSize !== null
                        && $dpi <= 85
                        && abs($tierResult['probe_size'] - $previousProbeSize) <= 256
                    ) {
                        break;
                    }
                    $previousProbeSize = $tierResult['probe_size'];
                }
            }

            // Preserve maximum detail if we landed noticeably below targetBytes.
            if ($bestUnder !== null) {
                $this->refineQualityUpward(
                    $inputPath,
                    $workDir,
                    $targetBytes,
                    $lastFailedDpi,
                    self::QFACTOR_MIN,
                    self::QFACTOR_MAX,
                    $bestUnder,
                    $smallestOverall,
                    'dpi'
                );
            }

            // One cautious fallback check at minimum acceptable floor (72 DPI, QFactor 1.80) if still over target.
            if ($bestUnder === null && !$this->isBudgetExceeded()) {
                $floor = $this->runCompressionAttempt($inputPath, $workDir, 'floor_72', 72, self::QFACTOR_FLOOR_FALLBACK);
                if ($floor !== null) {
                    $this->updateCandidates($floor, $targetBytes, $bestUnder, $smallestOverall);
                }
            }

            // If readable passes could not reach targetBytes, require explicit confirmation before degrading readability.
            if ($bestUnder === null) {
                $bestReadablePath = $workDir . DIRECTORY_SEPARATOR . 'final_readable_preview.pdf';
                $bestReadableSize = $originalSize;

                if ($smallestOverall !== null && $smallestOverall['size'] < $originalSize) {
                    $bestReadablePath = $smallestOverall['path'];
                    $bestReadableSize = $smallestOverall['size'];
                } elseif (!@copy($inputPath, $bestReadablePath)) {
                    throw new RuntimeException('Failed to prepare preview PDF.');
                }

                $warningMessage = ($bestReadableSize < $originalSize)
                    ? sprintf(
                        'Reaching %s bytes requires aggressive compression below the 72 DPI readability floor (best readable size achieved: %s bytes). Image quality and text legibility in scanned pages will be degraded. Do you want to proceed anyway?',
                        number_format($targetBytes),
                        number_format($bestReadableSize)
                    )
                    : sprintf(
                        'Could not reach %s bytes within normal readability limits (current smallest: %s bytes). Proceeding will apply aggressive low-DPI compression that may severely degrade image quality and text legibility.',
                        number_format($targetBytes),
                        number_format($bestReadableSize)
                    );

                return $this->buildResult(
                    outputPath: $bestReadablePath,
                    originalSize: $originalSize,
                    finalSize: $bestReadableSize,
                    targetBytes: $targetBytes,
                    status: 'confirmation_required',
                    statusLabel: 'Readability Warning',
                    message: $warningMessage,
                    paddedBytes: 0,
                    readabilityHampered: false
                );
            }
        }

        // Step 2B: User confirmed proceeding with readability-hampering compression.
        if ($bestUnder === null && $allowLowQuality) {
            $usedAggressiveCompression = true;

            // First try 72 DPI with higher QFactor [1.80, 5.00] before dropping resolution below 72 DPI.
            if (!$this->isBudgetExceeded()) {
                $this->searchDpiTier(
                    $inputPath,
                    $workDir,
                    72,
                    self::QFACTOR_FLOOR_FALLBACK,
                    self::QFACTOR_AGGRESSIVE_MAX,
                    $targetBytes,
                    $bestUnder,
                    $smallestOverall,
                    'agg'
                );
            }

            // Next step down through aggressive low-DPI tiers.
            if ($bestUnder === null) {
                $previousProbeSize = null;
                $lastFailedDpi = 72;

                foreach (self::LOW_QUALITY_DPI_TIERS as $dpi) {
                    if ($this->isBudgetExceeded()) {
                        break;
                    }

                    $tierResult = $this->searchDpiTier(
                        $inputPath,
                        $workDir,
                        $dpi,
                        self::QFACTOR_AGGRESSIVE_MIN,
                        self::QFACTOR_AGGRESSIVE_MAX,
                        $targetBytes,
                        $bestUnder,
                        $smallestOverall,
                        'agg'
                    );

                    if ($tierResult['reached']) {
                        break;
                    }

                    $lastFailedDpi = $dpi;

                    if ($tierResult['probe_size'] !== null) {
                        if (
                            $previousProbeSize !== null
                            && $dpi <= 24
                            && abs($tierResult['probe_size'] - $previousProbeSize) <= 64
                        ) {
                            break;
                        }
                        $previousProbeSize = $tierResult['probe_size'];
                    }
                }

                if ($bestUnder !== null) {
                    $this->refineQualityUpward(
                        $inputPath,
                        $workDir,
                        $targetBytes,
                        $lastFailedDpi,
                        self::QFACTOR_AGGRESSIVE_MIN,
                        self::QFACTOR_AGGRESSIVE_MAX,
                        $bestUnder,
                        $smallestOverall,
                        'agg'
                    );
                }
            }

            // Final extreme floor attempt if still above target.
            if ($bestUnder === null && !$this->isBudgetExceeded()) {
                $extreme = $this->runCompressionAttempt(
                    $inputPath,
                    $workDir,
                    'agg_floor_' . self::EXTREME_FLOOR_DPI,
                    self::EXTREME_FLOOR_DPI,
                    self::QFACTOR_EXTREME_FLOOR
                );
                if ($extreme !== null) {
                    $this->updateCandidates($extreme, $targetBytes, $bestUnder, $smallestOverall);
                }
            }

            // Last-resort rasterization fallback (renders pages as compressed JPEG/grayscale-JPEG PDF)
            // so even font/vector-heavy PDFs can be compressed down to targetBytes once confirmed.
            if ($bestUnder === null && !$this->isBudgetExceeded()) {
                $this->searchRasterizedCompression(
                    $inputPath,
                    $workDir,
                    $targetBytes,
                    $bestUnder,
                    $smallestOverall
                );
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

            $qualityNote = $usedAggressiveCompression
                ? ' Aggressive low-DPI compression was used, so readability may be reduced.'
                : '';

            $isExact = ($chosenSize === $targetBytes);
            if ($isExact) {
                $message = $paddedBytes > 0
                    ? sprintf(
                        'Exact target reached (%s bytes, including %s bytes of validated PDF whitespace padding).%s',
                        number_format($chosenSize),
                        number_format($paddedBytes),
                        $qualityNote
                    )
                    : sprintf('Exact target reached (%s bytes) without padding.%s', number_format($chosenSize), $qualityNote);

                return $this->buildResult(
                    outputPath: $chosenPath,
                    originalSize: $originalSize,
                    finalSize: $chosenSize,
                    targetBytes: $targetBytes,
                    status: 'exact_match',
                    statusLabel: 'Exact Target Match',
                    message: $message,
                    paddedBytes: $paddedBytes,
                    readabilityHampered: $usedAggressiveCompression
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
                    'Compressed below your target to %s bytes (exact byte padding was skipped because the %s-byte gap exceeded safe PDF padding limits).%s',
                    number_format($chosenSize),
                    number_format($targetBytes - $chosenSize),
                    $qualityNote
                ),
                paddedBytes: 0,
                readabilityHampered: $usedAggressiveCompression
            );
        }

        // Target could not be reached even after aggressive compression.
        if ($smallestOverall !== null && $smallestOverall['size'] < $originalSize) {
            return $this->buildResult(
                outputPath: $smallestOverall['path'],
                originalSize: $originalSize,
                finalSize: $smallestOverall['size'],
                targetBytes: $targetBytes,
                status: 'target_unachievable',
                statusLabel: 'Compressed to Minimum Possible',
                message: sprintf(
                    'Could not reach %s bytes even with aggressive compression (likely due to text/vector/font content). Returning the smallest possible result at %s bytes.',
                    number_format($targetBytes),
                    number_format($smallestOverall['size'])
                ),
                paddedBytes: 0,
                readabilityHampered: $usedAggressiveCompression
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
            message: 'This PDF is already tightly optimized (or dominated by fonts/vectors) and could not be reduced further.',
            paddedBytes: 0,
            readabilityHampered: false
        );
    }

    /**
     * Probes $qMax at $dpi and binary-searches [$qMin, $qMax] if the target size is achievable.
     *
     * @param array{path: string, size: int, dpi: ?int, qfactor: ?float, label: string}|null $bestUnder
     * @param array{path: string, size: int, dpi: ?int, qfactor: ?float, label: string}|null $smallestOverall
     * @return array{reached: bool, probe_size: ?int}
     */
    private function searchDpiTier(
        string $inputPath,
        string $workDir,
        int $dpi,
        float $qMin,
        float $qMax,
        int $targetBytes,
        ?array &$bestUnder,
        ?array &$smallestOverall,
        string $prefix
    ): array {
        $probe = $this->runCompressionAttempt($inputPath, $workDir, "{$prefix}_{$dpi}_probe", $dpi, $qMax);
        if ($probe === null) {
            return ['reached' => false, 'probe_size' => null];
        }

        $this->updateCandidates($probe, $targetBytes, $bestUnder, $smallestOverall);

        if ($probe['size'] > $targetBytes) {
            return ['reached' => false, 'probe_size' => $probe['size']];
        }

        $highQuality = $this->runCompressionAttempt($inputPath, $workDir, "{$prefix}_{$dpi}_hq", $dpi, $qMin);
        if ($highQuality !== null) {
            $this->updateCandidates($highQuality, $targetBytes, $bestUnder, $smallestOverall);
            if ($highQuality['size'] <= $targetBytes) {
                return ['reached' => true, 'probe_size' => $probe['size']];
            }
        }

        $low = $qMin;
        $high = $qMax;

        for ($iter = 0; $iter < self::BINARY_SEARCH_MAX_ITERS; $iter++) {
            if ($this->isBudgetExceeded() || ($high - $low) < self::BINARY_SEARCH_EPSILON) {
                break;
            }

            $mid = round(($low + $high) / 2.0, 3);
            if ($mid <= $low || $mid >= $high) {
                break;
            }

            $candidate = $this->runCompressionAttempt($inputPath, $workDir, "{$prefix}_{$dpi}_bs", $dpi, $mid);
            if ($candidate === null) {
                break;
            }

            $this->updateCandidates($candidate, $targetBytes, $bestUnder, $smallestOverall);

            if ($candidate['size'] === $targetBytes) {
                break;
            }

            if ($candidate['size'] < $targetBytes) {
                $high = $mid;
                if (($targetBytes - $candidate['size']) <= 256) {
                    break;
                }
            } else {
                $low = $mid;
            }
        }

        return ['reached' => true, 'probe_size' => $probe['size']];
    }

    /**
     * When the winning candidate is well below $targetBytes, tries higher DPIs and
     * AutoFilter (no forced JPEG) to preserve as much detail as possible within the budget.
     *
     * @param array{path: string, size: int, dpi: ?int, qfactor: ?float, label: string} $bestUnder
     * @param array{path: string, size: int, dpi: ?int, qfactor: ?float, label: string}|null $smallestOverall
     */
    private function refineQualityUpward(
        string $inputPath,
        string $workDir,
        int $targetBytes,
        ?int $lastFailedDpi,
        float $qMin,
        float $qMax,
        array &$bestUnder,
        ?array &$smallestOverall,
        string $prefix
    ): void {
        if ($bestUnder['dpi'] === null || $this->isBudgetExceeded()) {
            return;
        }

        // If 200 DPI already fits well under target, check if 300 or 250 DPI also fits.
        if ($lastFailedDpi === null && $bestUnder['dpi'] === 200 && $bestUnder['size'] < (int) ($targetBytes * 0.92)) {
            $failedHighDpi = null;
            foreach (self::HIGH_DPI_TIERS as $highDpi) {
                if ($this->isBudgetExceeded()) {
                    break;
                }
                $res = $this->searchDpiTier(
                    $inputPath,
                    $workDir,
                    $highDpi,
                    $qMin,
                    $qMax,
                    $targetBytes,
                    $bestUnder,
                    $smallestOverall,
                    $prefix
                );
                if ($res['reached']) {
                    $lastFailedDpi = $failedHighDpi;
                    break;
                }
                $failedHighDpi = $highDpi;
            }
        }

        // Binary search intermediate DPIs between the passing DPI and the lowest failing DPI.
        if (
            $lastFailedDpi !== null
            && $bestUnder['dpi'] !== null
            && $bestUnder['size'] < (int) ($targetBytes * 0.92)
            && ($lastFailedDpi - $bestUnder['dpi']) >= 8
        ) {
            $lowDpi = $bestUnder['dpi'] + 1;
            $highDpi = $lastFailedDpi - 1;

            for ($iter = 0; $iter < self::DPI_BINARY_SEARCH_MAX_ITERS; $iter++) {
                if ($this->isBudgetExceeded() || $lowDpi > $highDpi || ($highDpi - $lowDpi) < 4) {
                    break;
                }

                $midDpi = intdiv($lowDpi + $highDpi, 2);
                $res = $this->searchDpiTier(
                    $inputPath,
                    $workDir,
                    $midDpi,
                    $qMin,
                    $qMax,
                    $targetBytes,
                    $bestUnder,
                    $smallestOverall,
                    $prefix . '_mid'
                );

                if ($res['reached']) {
                    $lowDpi = $midDpi + 1;
                    if ($bestUnder['size'] >= (int) ($targetBytes * 0.95)) {
                        break;
                    }
                } else {
                    $highDpi = $midDpi - 1;
                }
            }
        }

        // If still under target at the winning DPI, check whether AutoFilter (without forced JPEG)
        // preserves sharper edges while staying within targetBytes.
        if (
            $bestUnder['dpi'] !== null
            && $bestUnder['size'] < (int) ($targetBytes * 0.95)
            && !$this->isBudgetExceeded()
        ) {
            $auto = $this->runCompressionAttempt(
                $inputPath,
                $workDir,
                "{$prefix}_{$bestUnder['dpi']}_auto",
                $bestUnder['dpi'],
                null,
                false
            );
            if ($auto !== null) {
                $this->updateCandidates($auto, $targetBytes, $bestUnder, $smallestOverall);
            }
        }
    }

    /**
     * Validates MIME type, PDF header/EOF signatures, and Ghostscript readability.
     */
    private function validatePdfFile(string $inputPath): void
    {
        if (!is_file($inputPath) || !is_readable($inputPath)) {
            throw new InvalidArgumentException('Uploaded file could not be read.');
        }

        if (class_exists('finfo')) {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->file($inputPath);
            if (!in_array($mime, ['application/pdf', 'application/x-pdf'], true)) {
                throw new InvalidArgumentException('Invalid file type. Please upload a genuine PDF file.');
            }
        } elseif (function_exists('mime_content_type')) {
            $mime = @mime_content_type($inputPath);
            if (is_string($mime) && !in_array($mime, ['application/pdf', 'application/x-pdf'], true)) {
                throw new InvalidArgumentException('Invalid file type. Please upload a genuine PDF file.');
            }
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
            self::requireGhostscriptBinary(),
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
        ?float $qFactor,
        bool $forceJpeg = true
    ): ?array {
        $this->attemptCounter++;
        $outPath = $workDir . DIRECTORY_SEPARATOR . sprintf('attempt_%02d.pdf', $this->attemptCounter);

        $cmd = [
            self::requireGhostscriptBinary(),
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

        if ($dpi === null) {
            // Lossless structural optimization pass.
            $cmd[] = '-dDownsampleColorImages=false';
            $cmd[] = '-dDownsampleGrayImages=false';
            $cmd[] = '-dDownsampleMonoImages=false';
            $cmd[] = '-sOutputFile=' . $outPath;
        } else {
            $monoDpi = $dpi < 72
                ? max(36, min(600, $dpi * 2))
                : max(150, min(600, $dpi * 2));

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

            if ($forceJpeg && $qFactor !== null) {
                $qFormatted = sprintf('%.3f', $qFactor);
                $distillerPs = sprintf(
                    '<< /ColorImageDict << /QFactor %s /Blend 1 /HSamples [2 1 1 2] /VSamples [2 1 1 2] >> '
                    . '/GrayImageDict << /QFactor %s /Blend 1 /HSamples [2 1 1 2] /VSamples [2 1 1 2] >> >> setdistillerparams',
                    $qFormatted,
                    $qFormatted
                );
                $cmd[] = '-dAutoFilterColorImages=false';
                $cmd[] = '-dColorImageFilter=/DCTEncode';
                $cmd[] = '-dAutoFilterGrayImages=false';
                $cmd[] = '-dGrayImageFilter=/DCTEncode';
                $cmd[] = '-sOutputFile=' . $outPath;
                $cmd[] = '-c';
                $cmd[] = $distillerPs;
            } else {
                $cmd[] = '-dAutoFilterColorImages=true';
                $cmd[] = '-dAutoFilterGrayImages=true';
                $cmd[] = '-sOutputFile=' . $outPath;
            }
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
            $padding = $this->buildWhitespacePadding($gap);
            $paddedData = $data . $padding;
        } else {
            // Insert whitespace right before `startxref` so xref offsets stay valid
            // and both `startxref` and `%%EOF` remain at the very end of the file.
            if ($gap > self::MAX_PRE_STARTXREF_PADDING_BYTES) {
                return null;
            }

            $tailSearchStart = max(0, $currentSize - 1024);
            $startXrefPos = strrpos($data, 'startxref', $tailSearchStart);
            if ($startXrefPos === false) {
                return null;
            }

            $padding = $this->buildWhitespacePadding($gap);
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
     * Generates exactly $length bytes of harmless PDF whitespace (spaces and newlines).
     */
    private function buildWhitespacePadding(int $length): string
    {
        if ($length <= 1) {
            return $length === 1 ? "\n" : '';
        }

        $lineLen = 128; // 127 spaces + "\n"
        $fullLines = intdiv($length, $lineLen);
        $remainder = $length % $lineLen;

        $out = $fullLines > 0 ? str_repeat(str_repeat(' ', $lineLen - 1) . "\n", $fullLines) : '';
        if ($remainder === 1) {
            $out .= "\n";
        } elseif ($remainder > 1) {
            $out .= str_repeat(' ', $remainder - 1) . "\n";
        }

        return $out;
    }

    /**
     * Rasterizes PDF pages via Ghostscript JPEG/grayscale-JPEG devices and wraps them into a PDF.
     * Used only after user confirmation when vector/font/pdfwrite passes still exceed $targetBytes.
     *
     * @param array{path: string, size: int, dpi: ?int, qfactor: ?float, label: string}|null $bestUnder
     * @param array{path: string, size: int, dpi: ?int, qfactor: ?float, label: string}|null $smallestOverall
     */
    private function searchRasterizedCompression(
        string $inputPath,
        string $workDir,
        int $targetBytes,
        ?array &$bestUnder,
        ?array &$smallestOverall
    ): void {
        $colorPlans = [
            ['dpi' => 50, 'q' => 35],
            ['dpi' => 36, 'q' => 25],
            ['dpi' => 24, 'q' => 18],
            ['dpi' => 15, 'q' => 12],
        ];

        $grayPlans = [
            ['dpi' => 36, 'q' => 25],
            ['dpi' => 24, 'q' => 18],
            ['dpi' => 15, 'q' => 12],
            ['dpi' => 12, 'q' => 8],
            ['dpi' => 8,  'q' => 5],
            ['dpi' => 6,  'q' => 3],
            ['dpi' => 4,  'q' => 1],
        ];

        foreach ([['jpeg', $colorPlans, 80], ['jpeggray', $grayPlans, 75]] as [$device, $plans, $maxQ]) {
            foreach ($plans as $plan) {
                if ($this->isBudgetExceeded()) {
                    return;
                }

                $dpi = $plan['dpi'];
                $minQ = $plan['q'];

                $probe = $this->runRasterizedAttempt($inputPath, $workDir, $device, $dpi, $minQ);
                if ($probe === null) {
                    continue;
                }

                $this->updateCandidates($probe, $targetBytes, $bestUnder, $smallestOverall);

                if ($probe['size'] <= $targetBytes) {
                    // Maximize JPEG quality at this DPI while remaining <= targetBytes.
                    $lowQ = $minQ;
                    $highQ = $maxQ;
                    for ($iter = 0; $iter < 4; $iter++) {
                        if ($this->isBudgetExceeded() || ($highQ - $lowQ) < 4) {
                            break;
                        }
                        $midQ = intdiv($lowQ + $highQ + 1, 2);
                        $cand = $this->runRasterizedAttempt($inputPath, $workDir, $device, $dpi, $midQ);
                        if ($cand === null) {
                            break;
                        }
                        $this->updateCandidates($cand, $targetBytes, $bestUnder, $smallestOverall);
                        if ($cand['size'] <= $targetBytes) {
                            $lowQ = $midQ;
                            if (($targetBytes - $cand['size']) <= 512) {
                                break;
                            }
                        } else {
                            $highQ = $midQ - 1;
                        }
                    }
                    return;
                }
            }
        }
    }

    /**
     * Renders every page of $inputPath to JPEG using Ghostscript and assembles a compact PDF.
     *
     * @return array{path: string, size: int, dpi: ?int, qfactor: ?float, label: string}|null
     */
    private function runRasterizedAttempt(
        string $inputPath,
        string $workDir,
        string $device,
        int $dpi,
        int $jpegQuality
    ): ?array {
        $this->attemptCounter++;
        $pageDir = $workDir . DIRECTORY_SEPARATOR . sprintf('rast_%02d', $this->attemptCounter);
        if (!is_dir($pageDir) && !@mkdir($pageDir, 0700, true)) {
            return null;
        }

        $outPath = $workDir . DIRECTORY_SEPARATOR . sprintf('attempt_%02d.pdf', $this->attemptCounter);
        $pagePattern = $pageDir . DIRECTORY_SEPARATOR . 'page_%04d.jpg';

        try {
            $cmd = [
                self::requireGhostscriptBinary(),
                '-sDEVICE=' . $device,
                '-dNOPAUSE',
                '-dBATCH',
                '-dQUIET',
                '-dSAFER',
                '-r' . $dpi,
                '-dJPEGQ=' . $jpegQuality,
                '-sOutputFile=' . $pagePattern,
                '-f',
                $inputPath,
            ];

            $proc = self::runProcess($cmd, self::PROCESS_TIMEOUT_SECONDS);
            if ($proc['exit_code'] !== 0) {
                return null;
            }

            $jpgFiles = glob($pageDir . DIRECTORY_SEPARATOR . 'page_*.jpg') ?: [];
            if ($jpgFiles === []) {
                return null;
            }
            sort($jpgFiles, SORT_NATURAL);

            if (!$this->buildPdfFromJpegs($jpgFiles, $dpi, $outPath)) {
                @unlink($outPath);
                return null;
            }

            $size = filesize($outPath);
            if ($size === false || $size <= 0) {
                @unlink($outPath);
                return null;
            }

            $label = sprintf('rast_%s_r%d_q%d', $device, $dpi, $jpegQuality);
            $entry = [
                'path' => $outPath,
                'size' => $size,
                'dpi' => $dpi,
                'qfactor' => null,
                'label' => $label,
            ];

            $this->attempts[] = [
                'attempt' => $this->attemptCounter,
                'dpi' => $dpi,
                'qfactor' => null,
                'size' => $size,
                'label' => $label,
            ];

            return $entry;
        } finally {
            foreach (glob($pageDir . DIRECTORY_SEPARATOR . '*') ?: [] as $tmpFile) {
                @unlink($tmpFile);
            }
            @rmdir($pageDir);
        }
    }

    /**
     * Streams JPEG page files into a valid PDF document with /DCTDecode image XObjects.
     *
     * @param array<int, string> $jpgFiles
     */
    private function buildPdfFromJpegs(array $jpgFiles, int $dpi, string $outPath): bool
    {
        $pageMeta = [];
        foreach ($jpgFiles as $jpgPath) {
            $info = @getimagesize($jpgPath);
            if (!is_array($info) || ($info[2] ?? 0) !== IMAGETYPE_JPEG) {
                return false;
            }
            $widthPx = (int) ($info[0] ?? 0);
            $heightPx = (int) ($info[1] ?? 0);
            $imgSize = filesize($jpgPath);
            if ($widthPx <= 0 || $heightPx <= 0 || $imgSize === false || $imgSize <= 0) {
                return false;
            }
            $channels = (int) ($info['channels'] ?? 3);
            $pageMeta[] = [
                'path' => $jpgPath,
                'width_px' => $widthPx,
                'height_px' => $heightPx,
                'color_space' => $channels === 1 ? '/DeviceGray' : '/DeviceRGB',
                'length' => $imgSize,
            ];
        }

        $fp = @fopen($outPath, 'wb');
        if ($fp === false) {
            return false;
        }

        try {
            $offsets = [];
            fwrite($fp, "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n");

            $pageCount = count($pageMeta);
            $kidsRefs = [];
            for ($i = 0; $i < $pageCount; $i++) {
                $kidsRefs[] = (3 + ($i * 3)) . ' 0 R';
            }

            // Object 1: Catalog
            $offsets[1] = ftell($fp);
            fwrite($fp, "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n");

            // Object 2: Pages
            $offsets[2] = ftell($fp);
            fwrite($fp, "2 0 obj\n<< /Type /Pages /Kids [" . implode(' ', $kidsRefs) . "] /Count {$pageCount} >>\nendobj\n");

            foreach ($pageMeta as $i => $page) {
                $pageObj = 3 + ($i * 3);
                $contentObj = $pageObj + 1;
                $imageObj = $pageObj + 2;

                $pageW = round(($page['width_px'] * 72.0) / $dpi, 2);
                $pageH = round(($page['height_px'] * 72.0) / $dpi, 2);
                $streamContent = sprintf("q %.2F 0 0 %.2F 0 0 cm /Im0 Do Q\n", $pageW, $pageH);

                // Page object
                $offsets[$pageObj] = ftell($fp);
                fwrite(
                    $fp,
                    sprintf(
                        "%d 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] "
                        . "/Resources << /ProcSet [/PDF /ImageB /ImageC /ImageI] /XObject << /Im0 %d 0 R >> >> "
                        . "/Contents %d 0 R >>\nendobj\n",
                        $pageObj,
                        $pageW,
                        $pageH,
                        $imageObj,
                        $contentObj
                    )
                );

                // Page content stream
                $offsets[$contentObj] = ftell($fp);
                fwrite(
                    $fp,
                    sprintf(
                        "%d 0 obj\n<< /Length %d >>\nstream\n%s\nendstream\nendobj\n",
                        $contentObj,
                        strlen($streamContent),
                        $streamContent
                    )
                );

                // Image XObject
                $offsets[$imageObj] = ftell($fp);
                fwrite(
                    $fp,
                    sprintf(
                        "%d 0 obj\n<< /Type /XObject /Subtype /Image /Width %d /Height %d "
                        . "/ColorSpace %s /BitsPerComponent 8 /Filter /DCTDecode /Length %d >>\nstream\n",
                        $imageObj,
                        $page['width_px'],
                        $page['height_px'],
                        $page['color_space'],
                        $page['length']
                    )
                );

                $imgFp = @fopen($page['path'], 'rb');
                if ($imgFp === false) {
                    return false;
                }
                $copied = stream_copy_to_stream($imgFp, $fp);
                fclose($imgFp);
                if ($copied !== $page['length']) {
                    return false;
                }
                fwrite($fp, "\nendstream\nendobj\n");
            }

            $totalObjects = 2 + ($pageCount * 3);
            $xrefOffset = ftell($fp);
            fwrite($fp, "xref\n0 " . ($totalObjects + 1) . "\n");
            fwrite($fp, "0000000000 65535 f \n");
            for ($obj = 1; $obj <= $totalObjects; $obj++) {
                fwrite($fp, sprintf("%010d 00000 n \n", $offsets[$obj]));
            }

            fwrite(
                $fp,
                "trailer\n<< /Size " . ($totalObjects + 1) . " /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n"
            );

            return true;
        } finally {
            fclose($fp);
        }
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
        int $paddedBytes,
        bool $readabilityHampered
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
            'readability_hampered' => $readabilityHampered,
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
        $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $descriptors = [
            0 => ['file', $nullDevice, 'r'],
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
