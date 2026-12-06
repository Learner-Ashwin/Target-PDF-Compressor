<?php

declare(strict_types=1);

/**
 * Resolves effective upload size limits based on PHP configuration and application cap.
 */
final class UploadConfig
{
    public const APP_MAX_UPLOAD_BYTES = 52_428_800; // 50 MB
    public const MIN_TARGET_KB = 1;
    public const MAX_TARGET_KB = 51_200; // 50 MB in KB

    /**
     * Returns the effective maximum upload size in bytes (minimum of PHP limits and app cap).
     */
    public static function getEffectiveMaxUploadBytes(): int
    {
        $limits = [self::APP_MAX_UPLOAD_BYTES];

        foreach (['upload_max_filesize', 'post_max_size'] as $iniKey) {
            $parsed = self::parseIniSize((string) ini_get($iniKey));
            if ($parsed > 0) {
                $limits[] = $parsed;
            }
        }

        return min($limits);
    }

    /**
     * Parses a PHP ini shorthand size value (e.g., "50M", "8M", "1G") into bytes.
     */
    public static function parseIniSize(string $value): int
    {
        $trimmed = trim($value);
        if ($trimmed === '' || $trimmed === '0' || $trimmed === '-1') {
            return 0;
        }

        $unit = strtolower(substr($trimmed, -1));
        $number = (float) $trimmed;

        return match ($unit) {
            'g' => (int) ($number * 1024 * 1024 * 1024),
            'm' => (int) ($number * 1024 * 1024),
            'k' => (int) ($number * 1024),
            default => (int) $number,
        };
    }

    public static function formatBytes(int $bytes): string
    {
        if ($bytes >= 1_048_576) {
            return number_format($bytes / 1_048_576, 2) . ' MB';
        }
        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 2) . ' KB';
        }
        return number_format($bytes) . ' B';
    }
}
