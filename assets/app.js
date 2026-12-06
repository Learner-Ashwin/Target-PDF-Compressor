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

    const targetKbInput = document.getElementById('target-kb');
    const targetBytesPreview = document.getElementById('target-bytes-preview');
    const presetButtons = Array.from(document.querySelectorAll('.preset-btn'));
    const compressBtn = document.getElementById('compress-btn');

    const errorBox = document.getElementById('error-box');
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
    let activeFile = null;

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

    function setSelectedFile(file) {
        clearError();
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

    function updateTargetPreview() {
        const val = parseInt(targetKbInput.value, 10);
        if (!Number.isNaN(val) && val > 0) {
            targetBytesPreview.textContent = val.toLocaleString() + ' KB = ' + (val * 1024).toLocaleString() + ' bytes';
        } else {
            targetBytesPreview.textContent = 'Enter a whole number in KB';
        }

        presetButtons.forEach((btn) => {
            const presetKb = parseInt(btn.dataset.kb || '0', 10);
            btn.classList.toggle('active', presetKb === val);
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

    presetButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            targetKbInput.value = btn.dataset.kb || '499';
            updateTargetPreview();
        });
    });

    targetKbInput.addEventListener('input', updateTargetPreview);

    function renderResult(data) {
        resultBadge.className = 'status-badge';
        if (data.exact_match) {
            resultBadge.classList.add('status-exact');
        } else if (data.status === 'target_unachievable') {
            resultBadge.classList.add('status-warn');
        } else {
            resultBadge.classList.add('status-under');
        }

        resultBadge.textContent = data.status_label || 'Complete';
        resultMessage.textContent = data.message || '';
        downloadBtn.href = data.download_url;

        statOriginal.textContent = formatBytes(data.original_size);
        statOriginalBytes.textContent = data.original_size.toLocaleString() + ' bytes';

        statFinal.textContent = formatBytes(data.final_size);
        statFinalBytes.textContent = data.final_size.toLocaleString() + ' bytes';

        statTarget.textContent = data.target_kb.toLocaleString() + ' KB';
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

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        clearError();
        resultBox.classList.add('hidden');

        if (!activeFile) {
            showError('Please select or drag and drop a PDF file first.');
            return;
        }

        const targetKb = parseInt(targetKbInput.value, 10);
        if (Number.isNaN(targetKb) || targetKb < 1) {
            showError('Please enter a valid whole-number target size in KB.');
            return;
        }

        const formData = new FormData();
        formData.append('pdf', activeFile);
        formData.append('target_kb', String(targetKb));

        compressBtn.disabled = true;
        progressText.textContent = 'Uploading PDF and searching optimal Ghostscript compression settings...';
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

            renderResult(payload);
        } catch (err) {
            showError(err instanceof Error ? err.message : 'Compression request failed.');
        } finally {
            progressBox.classList.add('hidden');
            compressBtn.disabled = false;
        }
    });

    updateTargetPreview();
})();
