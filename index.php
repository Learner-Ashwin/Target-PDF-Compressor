<?php

declare(strict_types=1);

require_once __DIR__ . '/src/UploadConfig.php';
require_once __DIR__ . '/src/PdfCompressor.php';

$maxUploadBytes = UploadConfig::getEffectiveMaxUploadBytes();
$maxUploadLabel = UploadConfig::formatBytes($maxUploadBytes);
$gsVersion = PdfCompressor::getGhostscriptVersion();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Target-Size PDF Compressor</title>
    <link rel="stylesheet" href="assets/style.css">
</head>
<body>
    <main class="container">
        <header class="page-header">
            <div class="header-top">
                <h1>Target-Size PDF Compressor</h1>
                <span class="engine-badge <?php echo $gsVersion !== null ? 'badge-ok' : 'badge-err'; ?>">
                    <?php if ($gsVersion !== null): ?>
                        Ghostscript <?php echo htmlspecialchars($gsVersion, ENT_QUOTES, 'UTF-8'); ?> &middot; PHP <?php echo htmlspecialchars(PHP_VERSION, ENT_QUOTES, 'UTF-8'); ?>
                    <?php else: ?>
                        Ghostscript Unavailable
                    <?php endif; ?>
                </span>
            </div>
            <p class="subtitle">
                Compress a PDF to an exact target size in KB using binary-search Ghostscript optimization while preserving readability.
            </p>
        </header>

        <?php if ($gsVersion === null): ?>
            <div class="alert alert-error" role="alert">
                <strong>Ghostscript not found:</strong> Please install Ghostscript (<code>gs</code>) and ensure it is available on your PATH.
            </div>
        <?php endif; ?>

        <section class="card">
            <form id="compress-form" novalidate data-max-upload="<?php echo htmlspecialchars((string) $maxUploadBytes, ENT_QUOTES, 'UTF-8'); ?>">
                <!-- Drag and drop upload zone -->
                <div id="drop-zone" class="drop-zone" tabindex="0" role="button" aria-label="Upload PDF file by clicking or dragging and dropping">
                    <input type="file" id="pdf-input" name="pdf" accept=".pdf,application/pdf" hidden>
                    <div class="drop-zone-icon" aria-hidden="true">PDF</div>
                    <p class="drop-zone-title">Drag &amp; drop your PDF here</p>
                    <p class="drop-zone-hint">
                        or <button type="button" id="browse-btn" class="link-btn">browse from your computer</button>
                        &middot; Max <?php echo htmlspecialchars($maxUploadLabel, ENT_QUOTES, 'UTF-8'); ?>
                    </p>
                    <div id="selected-file" class="selected-file hidden">
                        <span id="file-name" class="file-name"></span>
                        <span id="file-size" class="file-size"></span>
                        <button type="button" id="clear-file-btn" class="clear-btn" title="Remove selected file">&times;</button>
                    </div>
                </div>

                <!-- Target size controls -->
                <div class="target-section">
                    <div class="target-header">
                        <label for="target-kb" class="field-label">Desired Output Size (KB)</label>
                        <span id="target-bytes-preview" class="bytes-preview">499 KB = 510,976 bytes</span>
                    </div>

                    <div class="input-row">
                        <div class="input-with-unit">
                            <input
                                type="number"
                                id="target-kb"
                                name="target_kb"
                                min="<?php echo UploadConfig::MIN_TARGET_KB; ?>"
                                max="<?php echo UploadConfig::MAX_TARGET_KB; ?>"
                                step="1"
                                value="499"
                                required
                            >
                            <span class="unit">KB</span>
                        </div>
                        <button type="submit" id="compress-btn" class="primary-btn" <?php echo $gsVersion === null ? 'disabled' : ''; ?>>
                            Compress PDF
                        </button>
                    </div>

                    <div class="presets" aria-label="Quick target size presets">
                        <span class="presets-label">Quick targets:</span>
                        <button type="button" class="preset-btn" data-kb="100">100 KB</button>
                        <button type="button" class="preset-btn" data-kb="200">200 KB</button>
                        <button type="button" class="preset-btn active" data-kb="499">499 KB</button>
                        <button type="button" class="preset-btn" data-kb="1024">1 MB</button>
                    </div>
                </div>
            </form>

            <!-- Error display -->
            <div id="error-box" class="alert alert-error hidden" role="alert"></div>

            <!-- Progress / status display -->
            <div id="progress-box" class="progress-box hidden" aria-live="polite">
                <div class="progress-top">
                    <span class="spinner" aria-hidden="true"></span>
                    <span id="progress-text">Uploading and running binary-search compression...</span>
                </div>
                <div class="progress-bar-track">
                    <div id="progress-bar-fill" class="progress-bar-fill"></div>
                </div>
            </div>

            <!-- Result card -->
            <div id="result-box" class="result-box hidden" aria-live="polite">
                <div class="result-header">
                    <div>
                        <span id="result-badge" class="status-badge">Status</span>
                        <p id="result-message" class="result-message"></p>
                    </div>
                    <a id="download-btn" class="download-btn" href="#" download>
                        Download Compressed PDF
                    </a>
                </div>

                <div class="stats-grid">
                    <div class="stat-card">
                        <span class="stat-label">Original Size</span>
                        <strong id="stat-original" class="stat-value">-</strong>
                        <span id="stat-original-bytes" class="stat-sub">-</span>
                    </div>
                    <div class="stat-card">
                        <span class="stat-label">Final Size</span>
                        <strong id="stat-final" class="stat-value">-</strong>
                        <span id="stat-final-bytes" class="stat-sub">-</span>
                    </div>
                    <div class="stat-card">
                        <span class="stat-label">Target Size</span>
                        <strong id="stat-target" class="stat-value">-</strong>
                        <span id="stat-target-bytes" class="stat-sub">-</span>
                    </div>
                    <div class="stat-card">
                        <span class="stat-label">Reduction</span>
                        <strong id="stat-percent" class="stat-value">-</strong>
                        <span id="stat-attempts" class="stat-sub">-</span>
                    </div>
                </div>

                <details id="attempts-details" class="attempts-details hidden">
                    <summary>View compression search log</summary>
                    <div class="table-wrap">
                        <table class="attempts-table">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Stage</th>
                                    <th>DPI</th>
                                    <th>QFactor</th>
                                    <th>Output Size</th>
                                </tr>
                            </thead>
                            <tbody id="attempts-tbody"></tbody>
                        </table>
                    </div>
                </details>
            </div>
        </section>

        <footer class="page-footer">
            1 KB = 1,024 bytes &middot; Temporary uploads are isolated outside the web root and deleted automatically.
        </footer>
    </main>

    <script src="assets/app.js"></script>
</body>
</html>
