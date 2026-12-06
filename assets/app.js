(function () {
    'use strict';

    const form = document.getElementById('compress-form');
    const dropZone = document.getElementById('drop-zone');
    const pdfInput = document.getElementById('pdf-input');
    const browseBtn = document.getElementById('browse-btn');
    const selectedFileBox = document.getElementById('selected-file');
    const fileNameEl = document.getElementById('file-name');
    const fileSizeEl = document.getElementById('file-size');
    const clearFileBtn = document.getElementById('clear-file-btn');

    const targetSizeInput = document.getElementById('target-size');
    const targetUnitHeading = document.getElementById('target-unit-heading');
    const unitButtons = Array.from(document.querySelectorAll('.unit-btn'));
    const targetBytesPreview = document.getElementById('target-bytes-preview');
    const presetButtons = Array.from(document.querySelectorAll('.preset-btn'));
    const compressBtn = document.getElementById('compress-btn');

    const errorBox = document.getElementById('error-box');
    const warningBox = document.getElementById('warning-box');
    const warningMessage = document.getElementById('warning-message');
    const proceedLowQualityBtn = document.getElementById('proceed-low-quality-btn');
    const downloadReadableBtn = document.getElementById('download-readable-btn');
    const cancelLowQualityBtn = document.getElementById('cancel-low-quality-btn');
    const progressBox = document.getElementById('progress-box');
    const progressText = document.getElementById('progress-text');

    const resultBox = document.getElementById('result-box');
    const resultBadge = document.getElementById('result-badge');
    const resultMessage = document.getElementById('result-message');
    const downloadBtn = document.getElementById('download-btn');
    const statOriginal = document.getElementById('stat-original');
    const statOriginalBytes = document.getElementById('stat-original-bytes');
    const statFinal = document.getElementById('stat-final');
    const statFinalBytes = document.getElementById('stat-final-bytes');
    const statTarget = document.getElementById('stat-target');
    const statTargetBytes = document.getElementById('stat-target-bytes');
    const statPercent = document.getElementById('stat-percent');
    const statAttempts = document.getElementById('stat-attempts');
    const attemptsDetails = document.getElementById('attempts-details');
    const attemptsTbody = document.getElementById('attempts-tbody');

    const maxUploadBytes = Number(form.dataset.maxUpload || 0);
    const maxTargetKb = Number(targetSizeInput.dataset.maxKb || 51200);
    const maxTargetMb = Math.floor(maxTargetKb / 1024);
    let activeFile = null;
    let targetUnit = 'kb';
    let pendingTarget = null;

    function formatBytes(bytes) {
        if (bytes >= 1048576) {
            return (bytes / 1048576).toFixed(2) + ' MB';
        }
        if (bytes >= 1024) {
            return (bytes / 1024).toFixed(2) + ' KB';
        }
        return bytes.toLocaleString() + ' B';
    }

    function showError(message) {
        errorBox.textContent = message;
        errorBox.classList.remove('hidden');
    }

    function clearError() {
        errorBox.textContent = '';
        errorBox.classList.add('hidden');
    }

    function clearWarning() {
        pendingTarget = null;
        warningMessage.textContent = '';
        downloadReadableBtn.href = '#';
        downloadReadableBtn.classList.add('hidden');
        warningBox.classList.add('hidden');
    }

    function showWarning(data, targetValue, unit) {
        pendingTarget = { value: targetValue, unit };
        warningMessage.textContent = data.message || 'Proceeding may reduce PDF readability.';
        if (data.download_url) {
            downloadReadableBtn.href = data.download_url;
            downloadReadableBtn.textContent = 'Download Readable (' + formatBytes(data.final_size) + ')';
            downloadReadableBtn.classList.remove('hidden');
        } else {
            downloadReadableBtn.classList.add('hidden');
        }
        warningBox.classList.remove('hidden');
    }

    function setSelectedFile(file) {
        clearError();
        clearWarning();
        if (!file) {
            activeFile = null;
            pdfInput.value = '';
            selectedFileBox.classList.add('hidden');
            fileNameEl.textContent = '';
            fileSizeEl.textContent = '';
            return;
        }

        const isPdfMime = file.type === 'application/pdf' || file.type === 'application/x-pdf' || file.type === '';
        const hasPdfExt = file.name.toLowerCase().endsWith('.pdf');
        if (!isPdfMime && !hasPdfExt) {
            showError('Please choose a valid PDF file.');
            return;
        }

        if (maxUploadBytes > 0 && file.size > maxUploadBytes) {
            showError('Selected file exceeds the maximum allowed size of ' + formatBytes(maxUploadBytes) + '.');
            return;
        }

        activeFile = file;
        fileNameEl.textContent = file.name;
        fileSizeEl.textContent = '(' + formatBytes(file.size) + ')';
        selectedFileBox.classList.remove('hidden');
    }

    function parseTargetInput() {
        const raw = targetSizeInput.value.trim();
        if (raw === '') {
            return null;
        }
        if (targetUnit === 'kb') {
            if (!/^\d+$/.test(raw)) {
                return null;
            }
            const kb = parseInt(raw, 10);
            if (kb < 1 || kb > maxTargetKb) {
                return null;
            }
            return { value: kb, unit: 'kb', bytes: kb * 1024 };
        }

        if (!/^\d+(?:\.\d+)?$/.test(raw)) {
            return null;
        }
        const mb = parseFloat(raw);
        const bytes = Math.round(mb * 1048576);
        if (!Number.isFinite(mb) || bytes < 1024 || bytes > maxTargetKb * 1024) {
            return null;
        }
        return { value: mb, unit: 'mb', bytes };
    }

    function setTargetUnit(nextUnit, convertValue = true) {
        if (nextUnit !== 'kb' && nextUnit !== 'mb') {
            return;
        }
        if (nextUnit === targetUnit) {
            return;
        }

        const prevVal = parseFloat(targetSizeInput.value);
        targetUnit = nextUnit;

        unitButtons.forEach((btn) => {
            const isActive = btn.dataset.unit === targetUnit;
            btn.classList.toggle('active', isActive);
            btn.setAttribute('aria-pressed', isActive ? 'true' : 'false');
        });

        targetUnitHeading.textContent = targetUnit.toUpperCase();

        if (targetUnit === 'kb') {
            targetSizeInput.min = '1';
            targetSizeInput.max = String(maxTargetKb);
            targetSizeInput.step = '1';
            if (convertValue && Number.isFinite(prevVal) && prevVal > 0) {
                targetSizeInput.value = String(Math.max(1, Math.min(maxTargetKb, Math.round(prevVal * 1024))));
            }
        } else {
            targetSizeInput.min = '0.01';
            targetSizeInput.max = String(maxTargetMb);
            targetSizeInput.step = 'any';
            if (convertValue && Number.isFinite(prevVal) && prevVal > 0) {
                const converted = prevVal / 1024;
                const decimals = converted < 0.1 ? 3 : 2;
                targetSizeInput.value = String(parseFloat(converted.toFixed(decimals)));
            }
        }

        clearWarning();
        updateTargetPreview();
    }

    function updateTargetPreview() {
        const parsed = parseTargetInput();
        if (parsed) {
            if (parsed.unit === 'mb') {
                const approxKb = Math.round(parsed.bytes / 1024);
                targetBytesPreview.textContent =
                    parsed.value.toLocaleString() +
                    ' MB = ' +
                    approxKb.toLocaleString() +
                    ' KB (' +
                    parsed.bytes.toLocaleString() +
                    ' bytes)';
            } else {
                targetBytesPreview.textContent =
                    parsed.value.toLocaleString() + ' KB = ' + parsed.bytes.toLocaleString() + ' bytes';
            }
        } else {
            targetBytesPreview.textContent =
                targetUnit === 'mb'
                    ? 'Enter a valid size in MB (max ' + maxTargetMb + ' MB)'
                    : 'Enter a whole number in KB (1 – ' + maxTargetKb.toLocaleString() + ')';
        }

        presetButtons.forEach((btn) => {
            const presetVal = parseFloat(btn.dataset.value || '0');
            const presetUnit = btn.dataset.unit || 'kb';
            const matches = Boolean(parsed && presetUnit === parsed.unit && presetVal === parsed.value);
            btn.classList.toggle('active', matches);
        });
    }

    browseBtn.addEventListener('click', (e) => {
        e.stopPropagation();
        pdfInput.click();
    });

    clearFileBtn.addEventListener('click', (e) => {
        e.stopPropagation();
        setSelectedFile(null);
    });

    dropZone.addEventListener('click', (e) => {
        if (e.target === clearFileBtn || e.target === browseBtn) {
            return;
        }
        pdfInput.click();
    });

    dropZone.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            pdfInput.click();
        }
    });

    pdfInput.addEventListener('change', () => {
        if (pdfInput.files && pdfInput.files[0]) {
            setSelectedFile(pdfInput.files[0]);
        }
    });

    ['dragenter', 'dragover'].forEach((eventName) => {
        dropZone.addEventListener(eventName, (e) => {
            e.preventDefault();
            e.stopPropagation();
            dropZone.classList.add('drag-over');
        });
    });

    ['dragleave', 'drop'].forEach((eventName) => {
        dropZone.addEventListener(eventName, (e) => {
            e.preventDefault();
            e.stopPropagation();
            dropZone.classList.remove('drag-over');
        });
    });

    dropZone.addEventListener('drop', (e) => {
        const files = e.dataTransfer && e.dataTransfer.files;
        if (files && files[0]) {
            setSelectedFile(files[0]);
        }
    });

    unitButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            setTargetUnit(btn.dataset.unit || 'kb', true);
            targetSizeInput.focus();
        });
    });

    presetButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            const presetUnit = btn.dataset.unit === 'mb' ? 'mb' : 'kb';
            setTargetUnit(presetUnit, false);
            targetSizeInput.value = btn.dataset.value || '499';
            clearWarning();
            updateTargetPreview();
        });
    });

    targetSizeInput.addEventListener('input', () => {
        clearWarning();
        updateTargetPreview();
    });

    function renderResult(data) {
        resultBadge.className = 'status-badge';
        if (data.readability_hampered || data.status === 'target_unachievable') {
            resultBadge.classList.add('status-warn');
        } else if (data.exact_match) {
            resultBadge.classList.add('status-exact');
        } else {
            resultBadge.classList.add('status-under');
        }

        const labelBase = data.status_label || 'Complete';
        resultBadge.textContent = data.readability_hampered
            ? labelBase + ' (Reduced Readability)'
            : labelBase;
        resultMessage.textContent = data.message || '';
        downloadBtn.href = data.download_url;

        statOriginal.textContent = formatBytes(data.original_size);
        statOriginalBytes.textContent = data.original_size.toLocaleString() + ' bytes';

        statFinal.textContent = formatBytes(data.final_size);
        statFinalBytes.textContent = data.final_size.toLocaleString() + ' bytes';

        statTarget.textContent = data.target_unit === 'mb'
            ? Number(data.target_value).toLocaleString() + ' MB'
            : data.target_kb.toLocaleString() + ' KB';
        statTargetBytes.textContent = data.target_size.toLocaleString() + ' bytes';

        const pct = Number(data.compression_percent || 0);
        statPercent.textContent = (pct >= 0 ? '-' : '+') + Math.abs(pct).toFixed(2) + '%';
        statAttempts.textContent = (data.attempts_count || 0) + ' GS pass(es)';

        attemptsTbody.innerHTML = '';
        if (Array.isArray(data.attempts) && data.attempts.length > 0) {
            data.attempts.forEach((item) => {
                const tr = document.createElement('tr');

                const tdNum = document.createElement('td');
                tdNum.textContent = String(item.attempt ?? '');
                tr.appendChild(tdNum);

                const tdLabel = document.createElement('td');
                tdLabel.textContent = String(item.label ?? '');
                tr.appendChild(tdLabel);

                const tdDpi = document.createElement('td');
                tdDpi.textContent = item.dpi ? String(item.dpi) : 'Lossless';
                tr.appendChild(tdDpi);

                const tdQ = document.createElement('td');
                tdQ.textContent = item.qfactor !== null && item.qfactor !== undefined ? Number(item.qfactor).toFixed(3) : '-';
                tr.appendChild(tdQ);

                const tdSize = document.createElement('td');
                tdSize.textContent = formatBytes(Number(item.size || 0)) + ' (' + Number(item.size || 0).toLocaleString() + ' B)';
                tr.appendChild(tdSize);

                attemptsTbody.appendChild(tr);
            });
            attemptsDetails.classList.remove('hidden');
        } else {
            attemptsDetails.classList.add('hidden');
        }

        resultBox.classList.remove('hidden');
    }

    async function submitCompression(targetValue, unit, allowLowQuality) {
        clearError();
        clearWarning();
        resultBox.classList.add('hidden');

        if (!activeFile) {
            showError('Please select or drag and drop a PDF file first.');
            return;
        }

        const parsed = parseTargetInput();
        const effectiveValue = targetValue ?? (parsed ? parsed.value : NaN);
        const effectiveUnit = unit || targetUnit;

        if (!Number.isFinite(effectiveValue) || effectiveValue <= 0) {
            showError(
                effectiveUnit === 'mb'
                    ? 'Please enter a valid target size in MB (e.g. 1.5).'
                    : 'Please enter a valid whole-number target size in KB.'
            );
            return;
        }

        if (effectiveUnit === 'kb' && !Number.isInteger(effectiveValue)) {
            showError('Please enter a whole number when using KB, or switch to MB for decimals.');
            return;
        }

        const approxBytes = Math.round(effectiveValue * (effectiveUnit === 'mb' ? 1048576 : 1024));
        if (approxBytes < 1024 || approxBytes > maxTargetKb * 1024) {
            showError('Target size must be between 1 KB and ' + maxTargetMb + ' MB.');
            return;
        }

        const formData = new FormData();
        formData.append('pdf', activeFile);
        formData.append('target_value', String(effectiveValue));
        formData.append('target_unit', effectiveUnit);
        formData.append('target_kb', String(Math.max(1, Math.round(approxBytes / 1024))));
        if (allowLowQuality) {
            formData.append('allow_low_quality', '1');
        }

        compressBtn.disabled = true;
        proceedLowQualityBtn.disabled = true;
        progressText.textContent = allowLowQuality
            ? 'Applying aggressive Ghostscript compression (lower DPI / quality)...'
            : 'Uploading PDF and searching optimal Ghostscript compression settings...';
        progressBox.classList.remove('hidden');

        try {
            const response = await fetch('compress.php', {
                method: 'POST',
                body: formData,
            });

            const rawText = await response.text();
            let payload = null;
            try {
                payload = JSON.parse(rawText);
            } catch {
                throw new Error('Unexpected server response (' + response.status + ').');
            }

            if (!response.ok || !payload || !payload.success) {
                throw new Error((payload && payload.error) || 'Compression failed.');
            }

            if (payload.requires_confirmation) {
                showWarning(payload, effectiveValue, effectiveUnit);
                return;
            }

            renderResult(payload);
        } catch (err) {
            showError(err instanceof Error ? err.message : 'Compression request failed.');
        } finally {
            progressBox.classList.add('hidden');
            compressBtn.disabled = false;
            proceedLowQualityBtn.disabled = false;
        }
    }

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const parsed = parseTargetInput();
        if (!parsed) {
            showError(
                targetUnit === 'mb'
                    ? 'Please enter a valid target size in MB between 0.01 and ' + maxTargetMb + ' MB.'
                    : 'Please enter a valid whole-number target size in KB between 1 and ' + maxTargetKb.toLocaleString() + '.'
            );
            return;
        }
        await submitCompression(parsed.value, parsed.unit, false);
    });

    proceedLowQualityBtn.addEventListener('click', async () => {
        if (pendingTarget) {
            await submitCompression(pendingTarget.value, pendingTarget.unit, true);
            return;
        }
        const parsed = parseTargetInput();
        if (parsed) {
            await submitCompression(parsed.value, parsed.unit, true);
        }
    });

    cancelLowQualityBtn.addEventListener('click', () => {
        clearWarning();
    });

    updateTargetPreview();
})();
