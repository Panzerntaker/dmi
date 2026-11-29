/**
 * Validasi & kompresi logo mitra di sisi klien (disamakan dengan src/utils/partnerLogo.ts).
 */
(function () {
    'use strict';

    var ALLOWED_MIMES = [
        'image/png',
        'image/jpeg',
        'image/webp',
        'image/svg+xml'
    ];
    var MAX_BYTES = 2 * 1024 * 1024; // 2 MB

    function validatePartnerLogoFile(file) {
        if (!file) {
            return { valid: false, error: 'Berkas logo kosong. Pilih gambar lain.' };
        }
        var mime = (file.type || '').toLowerCase();
        var ext = ((file.name || '').toLowerCase().split('.').pop() || '');
        var allowedByMime = ALLOWED_MIMES.indexOf(mime) !== -1;
        var allowedByExt = ['png', 'jpg', 'jpeg', 'webp', 'svg'].indexOf(ext) !== -1;

        if (!allowedByMime && !(mime === '' && allowedByExt)) {
            return { valid: false, error: 'Format logo harus PNG, JPG, WebP, atau SVG.' };
        }
        if (file.size <= 0) {
            return { valid: false, error: 'Berkas logo kosong. Pilih gambar lain.' };
        }
        if (file.size > MAX_BYTES) {
            return { valid: false, error: 'Ukuran logo maksimal 2 MB.' };
        }
        return { valid: true };
    }

    function computeLogoFitDimensions(width, height, maxSize) {
        maxSize = maxSize || 240;
        if (width <= 0 || height <= 0) {
            return { width: maxSize, height: maxSize };
        }
        if (width <= maxSize && height <= maxSize) {
            return { width: Math.round(width), height: Math.round(height) };
        }
        var ratio = Math.min(maxSize / width, maxSize / height);
        return {
            width: Math.max(1, Math.round(width * ratio)),
            height: Math.max(1, Math.round(height * ratio))
        };
    }

    function readFileAsDataUrlRaw(file) {
        return new Promise(function (resolve, reject) {
            var reader = new FileReader();
            reader.onload = function () {
                if (typeof reader.result === 'string') {
                    resolve(reader.result);
                } else {
                    reject(new Error('Gagal membaca berkas gambar.'));
                }
            };
            reader.onerror = function () {
                reject(new Error('Gagal membaca berkas gambar.'));
            };
            reader.readAsDataURL(file);
        });
    }

    function readPartnerLogoAsDataUrl(file) {
        var check = validatePartnerLogoFile(file);
        if (!check.valid) {
            return Promise.reject(new Error(check.error || 'Berkas logo tidak valid.'));
        }

        return readFileAsDataUrlRaw(file).then(function (rawDataUrl) {
            if (file.type === 'image/svg+xml' || (file.name || '').toLowerCase().endsWith('.svg')) {
                return rawDataUrl;
            }

            return new Promise(function (resolve) {
                var img = new Image();
                img.onload = function () {
                    try {
                        var target = computeLogoFitDimensions(img.naturalWidth || img.width, img.naturalHeight || img.height, 240);
                        var canvas = document.createElement('canvas');
                        canvas.width = target.width;
                        canvas.height = target.height;
                        var ctx = canvas.getContext('2d');
                        if (!ctx) {
                            resolve(rawDataUrl);
                            return;
                        }
                        ctx.clearRect(0, 0, target.width, target.height);
                        ctx.drawImage(img, 0, 0, target.width, target.height);

                        var webp = canvas.toDataURL('image/webp', 0.88);
                        if (webp.indexOf('data:image/webp') === 0) {
                            resolve(webp.length < rawDataUrl.length ? webp : rawDataUrl);
                            return;
                        }
                        var png = canvas.toDataURL('image/png');
                        resolve(png.length < rawDataUrl.length ? png : rawDataUrl);
                    } catch (e) {
                        resolve(rawDataUrl);
                    }
                };
                img.onerror = function () {
                    resolve(rawDataUrl);
                };
                img.src = rawDataUrl;
            });
        });
    }

    window.DmiPartnerLogo = {
        validatePartnerLogoFile: validatePartnerLogoFile,
        computeLogoFitDimensions: computeLogoFitDimensions,
        readPartnerLogoAsDataUrl: readPartnerLogoAsDataUrl
    };

    document.querySelectorAll('[data-partner-upload-form]').forEach(function (form) {
        var fileInput = form.querySelector('#partnerLogoFile');
        var hiddenUrl = form.querySelector('[data-partner-logo-url]');
        var pickerLabel = form.querySelector('[data-partner-logo-picker]');
        var pickerText = form.querySelector('[data-partner-logo-picker-text]');
        var previewBox = form.querySelector('[data-partner-logo-preview-wrap]');
        var previewImg = form.querySelector('[data-testid="partner-logo-preview"]');
        var fileNameEl = form.querySelector('[data-partner-logo-filename]');
        var clearBtn = form.querySelector('[data-partner-logo-clear]');
        var errorEl = form.querySelector('[data-partner-logo-error]');
        var hintEl = form.querySelector('[data-partner-logo-hint]');
        var submitBtn = form.querySelector('[data-testid="partner-submit-btn"]');

        if (!fileInput || !hiddenUrl) return;

        var setBusy = function (busy) {
            if (submitBtn) submitBtn.disabled = busy;
            if (pickerText) {
                pickerText.textContent = busy ? 'Memproses logo...' : 'Pilih gambar logo (PNG/JPG/SVG)';
            }
        };

        var showError = function (msg) {
            if (errorEl) {
                errorEl.textContent = msg || '';
                errorEl.hidden = !msg;
            }
            if (hintEl) {
                hintEl.hidden = !!msg;
            }
        };

        var applyPreview = function (dataUrl, name) {
            hiddenUrl.value = dataUrl || '';
            var hasLogo = !!dataUrl;
            if (previewBox) previewBox.hidden = !hasLogo;
            if (pickerLabel) pickerLabel.hidden = hasLogo;
            if (previewImg) {
                if (hasLogo) previewImg.setAttribute('src', dataUrl);
                else previewImg.removeAttribute('src');
            }
            if (fileNameEl) {
                fileNameEl.textContent = name || 'Logo terpilih';
            }
        };

        fileInput.addEventListener('change', function () {
            var file = fileInput.files && fileInput.files[0];
            if (!file) return;

            showError('');
            setBusy(true);

            readPartnerLogoAsDataUrl(file)
                .then(function (dataUrl) {
                    applyPreview(dataUrl, file.name);
                })
                .catch(function (err) {
                    applyPreview('', '');
                    fileInput.value = '';
                    showError(err && err.message ? err.message : 'Gagal memuat gambar logo.');
                })
                .finally(function () {
                    setBusy(false);
                });
        });

        if (clearBtn) {
            clearBtn.addEventListener('click', function () {
                applyPreview('', '');
                showError('');
                fileInput.value = '';
            });
        }
    });
})();
