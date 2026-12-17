        (function () {
            var MONTHS_ID = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
            var certForm = document.getElementById('certIssueForm');
            var programMap = {};
            var nextSeq = parseInt(certForm ? certForm.getAttribute('data-next-seq') : '1', 10) || 1;
            try {
                var progDataEl = document.getElementById('cert-program-data');
                if (progDataEl) {
                    var parsedPrograms = JSON.parse(progDataEl.textContent);
                    parsedPrograms.forEach(function (p) { programMap[p.title] = { code: p.code, unit: p.unit }; });
                }
            } catch (err) {}
            var isManualId = false;

            var cId = document.getElementById('cId');
            var cIdModeBadge = document.getElementById('certIdModeBadge');
            var cIdAutoBtn = document.getElementById('cIdAutoBtn');
            var cHolder = document.getElementById('cHolder');
            var cScheme = document.getElementById('cScheme');
            var cGroup = document.getElementById('cGroup');
            var cIssued = document.getElementById('cIssued');
            var cRegBnsp = document.getElementById('cRegBnsp');
            var cAssessorSelect = document.getElementById('cAssessorSelect');
            var cAssessorValue = document.getElementById('cAssessorValue');
            var cAssessorAddToggle = document.getElementById('cAssessorAddToggle');
            var cCustomBox = document.getElementById('cCustomAssessorBox');
            var cCustomInput = document.getElementById('cCustomAssessorInput');
            var cCustomSave = document.getElementById('cCustomAssessorSave');
            var cCustomCancel = document.getElementById('cCustomAssessorCancel');
            var cBatchId = document.getElementById('cBatchId');
            var cBatchLabel = document.getElementById('cBatchLabel');

            if (cBatchId && cBatchLabel) {
                cBatchId.addEventListener('change', function () {
                    var selected = cBatchId.options[cBatchId.selectedIndex];
                    var lbl = selected ? (selected.getAttribute('data-batch-label') || '') : '';
                    if (lbl !== '') {
                        cBatchLabel.value = lbl;
                    }
                });
            }
            var digestBox = document.getElementById('cDigestPreviewBox');
            var digestLabel = document.getElementById('cDigestLabel');
            var digestValue = document.getElementById('cDigestValue');
            var digestTimer = null;

            function fmtIndo(iso) {
                var m = String(iso || '').match(/^(\d{4})-(\d{2})-(\d{2})$/);
                if (!m) return iso || '—';
                var idx = parseInt(m[2], 10) - 1;
                return parseInt(m[3], 10) + ' ' + (MONTHS_ID[idx] || m[2]) + ' ' + m[1];
            }

            function addYears(iso, yrs) {
                var m = String(iso || '').match(/^(\d{4})-(\d{2})-(\d{2})$/);
                if (!m) return iso || '';
                return (parseInt(m[1], 10) + yrs) + '-' + m[2] + '-' + m[3];
            }

            // Alfabet Crockford Base32 (tanpa I, L, O, U) — harus sama dengan
            // IdentifierService::CERT_SUFFIX_ALPHABET di sisi server.
            var CERT_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

            function randomCertSuffix(len) {
                var out = '';
                var buf = new Uint8Array(len);
                if (window.crypto && window.crypto.getRandomValues) {
                    window.crypto.getRandomValues(buf);
                } else {
                    for (var k = 0; k < len; k++) buf[k] = Math.floor(Math.random() * 256);
                }
                for (var i = 0; i < len; i++) out += CERT_ALPHABET[buf[i] % CERT_ALPHABET.length];
                return out;
            }

            function regenAutoId() {
                var meta = programMap[cScheme.value] || {};
                var code = String(meta.code || 'BN').toUpperCase().replace(/[^A-Z]/g, '').slice(0, 2).padEnd(2, 'X');
                var yr = (cIssued.value || '').slice(0, 4) || String(new Date().getFullYear());
                var seq = String(nextSeq).padStart(4, '0');
                cId.value = 'DMI-BNSP-' + yr + '-' + code + '-' + seq + '-' + randomCertSuffix(8);
                isManualId = false;
                if (cIdModeBadge) cIdModeBadge.textContent = 'Otomatis';
                updateDigestPreview();
            }

            function updateDigestPreview() {
                if (!window.DmiCert || !window.DmiCert.computeDigest) return;
                if (!cHolder.value.trim()) {
                    if (digestBox) digestBox.style.display = 'none';
                    return;
                }
                if (digestBox) digestBox.style.display = 'block';
                var issuedIso = cIssued.value;
                var validIso = addYears(issuedIso, 3);
                var issuedLbl = fmtIndo(issuedIso);
                var validLbl = fmtIndo(validIso);
                if (digestLabel) {
                    digestLabel.textContent = 'Pratinjau Cap SHA-256 (' + issuedLbl + ' s/d ' + validLbl + ')';
                }
                // Cap v2 = HMAC dengan kunci server dan mengikat nama pemegang
                // + masa berlaku + status, jadi tidak bisa dihitung di peramban.
                // Minta ke server (di-debounce) agar yang tampil sama dengan
                // yang akan tercetak.
                if (digestValue) digestValue.textContent = 'menghitung…';
                if (digestTimer) window.clearTimeout(digestTimer);
                digestTimer = window.setTimeout(function () {
                    var meta = document.querySelector('meta[name="csrf-token"]');
                    fetch(certForm.getAttribute('data-digest-url'), {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': meta ? meta.getAttribute('content') : ''
                        },
                        body: JSON.stringify({
                            certId: cId.value.trim(),
                            holder: cHolder.value.trim(),
                            scheme: cScheme.value.trim(),
                            unitGroup: cGroup.value.trim(),
                            issued: cIssued.value,
                            validLabel: validLbl,
                            regBnsp: cRegBnsp.value.trim(),
                            status: 'active'
                        })
                    }).then(function (r) {
                        if (!r.ok) throw new Error('http_' + r.status);
                        return r.json();
                    }).then(function (data) {
                        if (digestValue) digestValue.textContent = data.grouped || 'TIDAK TERSEDIA';
                    }).catch(function () {
                        if (digestValue) digestValue.textContent = 'TIDAK TERSEDIA';
                    });
                }, 350);
            }

            if (cId) {
                cId.addEventListener('input', function () {
                    isManualId = true;
                    if (cIdModeBadge) cIdModeBadge.textContent = 'Manual';
                    updateDigestPreview();
                });
            }
            if (cIdAutoBtn) cIdAutoBtn.addEventListener('click', regenAutoId);
            if (cScheme) {
                cScheme.addEventListener('input', function () {
                    var meta = programMap[cScheme.value];
                    if (meta && meta.unit && cGroup) cGroup.value = meta.unit;
                    if (!isManualId) regenAutoId();
                    else updateDigestPreview();
                });
            }
            [cHolder, cGroup, cIssued, cRegBnsp].forEach(function (el) {
                if (el) el.addEventListener('input', updateDigestPreview);
            });

            function showCustomAssessor(show) {
                if (!cCustomBox) return;
                cCustomBox.style.display = show ? 'block' : 'none';
                if (show && cCustomInput) {
                    cCustomInput.value = '';
                    cCustomInput.focus();
                }
            }

            if (cAssessorSelect) {
                cAssessorSelect.addEventListener('change', function () {
                    if (cAssessorSelect.value === '__CUSTOM__') {
                        showCustomAssessor(true);
                    } else {
                        showCustomAssessor(false);
                        cAssessorValue.value = cAssessorSelect.value;
                    }
                });
            }
            if (cAssessorAddToggle) {
                cAssessorAddToggle.addEventListener('click', function () {
                    if (cAssessorSelect) cAssessorSelect.value = '__CUSTOM__';
                    showCustomAssessor(true);
                });
            }
            if (cCustomSave) {
                cCustomSave.addEventListener('click', function () {
                    var name = (cCustomInput.value || '').trim();
                    if (!name) return;
                    var opt = document.createElement('option');
                    opt.value = name;
                    opt.textContent = name;
                    cAssessorSelect.insertBefore(opt, cAssessorSelect.lastElementChild);
                    cAssessorSelect.value = name;
                    cAssessorValue.value = name;
                    showCustomAssessor(false);
                });
            }
            if (cCustomCancel) {
                cCustomCancel.addEventListener('click', function () {
                    showCustomAssessor(false);
                    if (cAssessorSelect && cAssessorSelect.options.length > 0) {
                        cAssessorSelect.value = cAssessorValue.value || cAssessorSelect.options[0].value;
                    }
                });
            }

            var modal = document.getElementById('adminCertModal');
            var modalTitle = document.getElementById('adminCertModalTitle');
            var modalImg = document.getElementById('adminCertModalImg');
            var modalLoading = document.getElementById('adminCertModalLoading');
            var modalDigest = document.getElementById('adminCertModalDigest');
            var modalDownload = document.getElementById('adminCertModalDownload');
            var modalClose = document.getElementById('adminCertModalClose');
            var lastRendered = null;
            var lastFocus = null;
            var adminShell = document.querySelector('.admin-shell');

            function certModalFocusables() {
                if (!modal) return [];
                return Array.prototype.slice.call(modal.querySelectorAll(
                    'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
                )).filter(function (el) {
                    return el.offsetParent !== null || el === document.activeElement;
                });
            }

            function closeCertModal() {
                // Reset render terakhir agar unduh tidak memakai
                // sertifikat lama setelah modal dibuka lagi.
                lastRendered = null;
                if (modalImg) { modalImg.removeAttribute('src'); modalImg.style.display = 'none'; }
                if (modalLoading) modalLoading.style.display = 'none';
                if (modal) modal.classList.remove('is-open');
                if (adminShell) adminShell.inert = false;
                if (lastFocus && typeof lastFocus.focus === 'function') lastFocus.focus();
                lastFocus = null;
            }
            if (modalClose) modalClose.addEventListener('click', closeCertModal);
            if (modal) {
                modal.addEventListener('click', function (e) {
                    if (e.target === modal) closeCertModal();
                });
            }
            document.addEventListener('keydown', function (e) {
                if (!modal || !modal.classList.contains('is-open')) return;
                if (e.key === 'Escape') {
                    closeCertModal();
                    return;
                }
                if (e.key !== 'Tab') return;
                var items = certModalFocusables();
                if (items.length === 0) return;
                var first = items[0];
                var last = items[items.length - 1];
                if (e.shiftKey && (document.activeElement === first || !modal.contains(document.activeElement))) {
                    e.preventDefault();
                    last.focus();
                } else if (!e.shiftKey && (document.activeElement === last || !modal.contains(document.activeElement))) {
                    e.preventDefault();
                    first.focus();
                }
            });
            if (modalDownload) {
                modalDownload.addEventListener('click', function () {
                    if (lastRendered && window.DmiCert) {
                        window.DmiCert.downloadPdf(lastRendered.certId, lastRendered.dataUrl);
                    }
                });
            }

            document.querySelectorAll('[data-cert-download]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var cert = JSON.parse(btn.getAttribute('data-cert-download'));
                    if (!window.DmiCert) return;
                    btn.disabled = true;
                    window.DmiCert.renderToWebp(cert).then(function (res) {
                        return window.DmiCert.downloadPdf(cert.certId, res.dataUrl);
                    }).catch(function () {
                        // Unduh gagal memberi feedback, bukan diam.
                        btn.title = 'Gagal membuat PDF. Coba lagi.';
                    }).finally(function () {
                        btn.disabled = false;
                    });
                });
            });

            document.querySelectorAll('[data-cert-preview]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var cert = JSON.parse(btn.getAttribute('data-cert-preview'));
                    if (!window.DmiCert || !modal) return;
                    lastFocus = btn;
                    modal.classList.add('is-open');
                    if (adminShell) adminShell.inert = true;
                    if (modalClose) modalClose.focus();
                    modalTitle.textContent = cert.certId + ' — ' + cert.holder;
                    modalImg.style.display = 'none';
                    modalLoading.style.display = 'block';
                    modalDigest.textContent = '';
                    lastRendered = null;

                    window.DmiCert.renderToWebp(cert).catch(function () {
                        modalLoading.style.display = 'none';
                        modalDigest.textContent = 'Gagal merender sertifikat. Coba lagi.';
                        return null;
                    }).then(function (res) {
                        if (!res) return;
                        lastRendered = { certId: cert.certId, dataUrl: res.dataUrl };
                        modalImg.src = res.dataUrl;
                        modalImg.style.display = 'block';
                        modalLoading.style.display = 'none';
                        modalDigest.textContent = 'SHA-256: ' + res.groupedDigest + ' (' + res.sizeKb + ' KB · ' + res.width + 'x' + res.height + ' ' + res.mimeType + ')';
                    });
                });
            });

            updateDigestPreview();
        })();
    
