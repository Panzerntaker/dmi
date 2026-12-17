(function () {
    // U-01: tantangan PoW pendaftaran berumur 10 menit. Modul ini melacak
    // `exp` di payload token, menyegarkan lewat GET /daftar/captcha sebelum
    // kedaluwarsa (atau saat submit kedaluwarsa), dan menyediakan tombol
    // "Muat ulang CAPTCHA". Hanya endpoint pendaftaran yang dipakai di sini.
    var CAPTCHA_URL = '/daftar/captcha';
    var REFRESH_MARGIN_MS = 5000;
    var DEFAULT_TTL_MS = 10 * 60 * 1000;

    var decodeExpiry = function (token) {
        if (!token || typeof atob !== 'function') return 0;
        try {
            var payload = String(token).split('.')[0];
            if (!payload) return 0;
            payload = payload.replace(/-/g, '+').replace(/_/g, '/');
            while (payload.length % 4) payload += '=';
            var decoded = JSON.parse(atob(payload));
            var exp = parseInt(decoded && decoded.exp, 10);
            return exp > 0 ? exp * 1000 : 0;
        } catch (e) {
            return 0;
        }
    };

    var boxes = document.querySelectorAll('[data-reg-pow-box]');
    boxes.forEach(function (box) {
        var mode = box.getAttribute('data-reg-pow-mode') || 'pow';
        var status = box.querySelector('[data-reg-pow-status]');
        var answer = box.querySelector('[data-reg-pow-answer]');
        var tokenInput = box.querySelector('input[name="_challenge_token"]');
        var promptLabel = box.querySelector('[data-reg-pow-prompt]');
        var refreshButton = box.querySelector('[data-reg-pow-refresh]');
        var challenge = box.getAttribute('data-reg-pow-challenge') || '';
        var difficulty = parseInt(box.getAttribute('data-reg-pow-difficulty'), 10) || 0;
        var token = tokenInput ? tokenInput.value : '';
        var expiry = decodeExpiry(token) || (token ? Date.now() + DEFAULT_TTL_MS : 0);
        var solved = false;
        var solving = false;
        var bootFailed = false;
        var pendingSubmit = false;
        var pendingSubmitter = null;
        var refreshing = false;
        var refreshTimer = null;
        var bootTimer = null;
        var solveGeneration = 0;
        var waited = 0;

        var form = box.closest('form');
        var errorBox = form ? form.querySelector('[data-reg-pow-error]') : null;
        var lockedButtons = [];

        var setStatus = function (text) {
            if (status) status.textContent = text;
        };
        // Saat submit pra-solve, guard capture theme.js menandai _submitted.
        // Bila penyelesaian/refresh gagal, tanda itu harus dilepas agar klik
        // submit berikutnya tidak ditelan guard.
        var clearSubmitMarker = function () {
            if (form) delete form.dataset._submitted;
        };
        var clearError = function () {
            if (!errorBox) return;
            errorBox.textContent = '';
            errorBox.hidden = true;
        };
        // Hanya tombol yang memang aktif yang dikunci; tombol yang sejak awal
        // disabled (mis. semua batch selesai) tidak ikut diaktifkan lagi.
        var setSubmitDisabled = function (disabled) {
            if (!form) return;
            if (disabled) {
                form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach(function (btn) {
                    if (!btn.disabled) {
                        btn.disabled = true;
                        lockedButtons.push(btn);
                    }
                });
                return;
            }
            lockedButtons.forEach(function (btn) { btn.disabled = false; });
            lockedButtons = [];
        };
        var unlockSubmit = function () { setSubmitDisabled(false); };
        var lockSubmit = function () { setSubmitDisabled(true); };

        var isExpired = function () {
            return expiry > 0 && Date.now() >= expiry;
        };

        var finishSolve = function (generation, nonce) {
            if (generation !== solveGeneration) return;
            solving = false;
            if (!nonce) {
                pendingSubmit = false;
                pendingSubmitter = null;
                clearSubmitMarker();
                unlockSubmit();
                setStatus('Gagal menghitung verifikasi. Klik Muat ulang CAPTCHA lalu coba lagi.');
                return;
            }
            if (answer) answer.value = nonce;
            solved = true;
            setStatus('Verifikasi anti-bot selesai.');
            if (pendingSubmit && form) {
                // Token bisa saja kedaluwarsa selama proses solving; jangan
                // pernah mengirim jawaban untuk token yang sudah mati.
                if (isExpired()) {
                    setStatus('Verifikasi kedaluwarsa. Memuat ulang CAPTCHA…');
                    refreshChallenge();
                    return;
                }
                pendingSubmit = false;
                var submitter = pendingSubmitter;
                pendingSubmitter = null;
                lockSubmit();
                // Guard capture theme.js sudah menandai _submitted
                // pada submit pra-solve; submit internal ini POST pertama yang
                // nyata — lepas tanda agar tidak ditelan guard.
                delete form.dataset._submitted;
                form.requestSubmit(submitter || undefined);
                return;
            }
            unlockSubmit();
        };

        var startSolve = function () {
            if (mode !== 'pow' || solved || solving || !window.DmiPow) return;
            solving = true;
            var generation = solveGeneration;
            var finish = function (nonce) { finishSolve(generation, nonce); };
            if (typeof window.DmiPow.solveAsync === 'function') {
                window.DmiPow.solveAsync(challenge, difficulty, finish);
            } else {
                window.setTimeout(function () {
                    var nonce = null;
                    try {
                        nonce = window.DmiPow.solve(challenge, difficulty);
                    } catch (e) {
                        nonce = null;
                    }
                    finish(nonce);
                }, 0);
            }
        };

        var scheduleRefresh = function () {
            if (refreshTimer) {
                window.clearTimeout(refreshTimer);
                refreshTimer = null;
            }
            if (mode !== 'pow' || expiry <= 0) return;
            var delay = expiry - Date.now() - REFRESH_MARGIN_MS;
            if (delay < 0) delay = 0;
            refreshTimer = window.setTimeout(function () {
                refreshTimer = null;
                if (refreshing) {
                    refreshTimer = window.setTimeout(function () {
                        refreshTimer = null;
                        scheduleRefresh();
                    }, 1000);
                    return;
                }
                if (mode !== 'pow') return;
                setStatus('Menyegarkan CAPTCHA sebelum kedaluwarsa…');
                refreshChallenge();
            }, delay);
        };

        var refreshChallenge = function () {
            if (mode === 'turnstile') {
                window.location.reload();
                return;
            }
            if (refreshing) return;
            if (typeof window.fetch !== 'function') {
                pendingSubmit = false;
                pendingSubmitter = null;
                unlockSubmit();
                setStatus('Gagal memuat ulang CAPTCHA. Muat ulang halaman lalu coba lagi.');
                return;
            }

            refreshing = true;
            if (refreshTimer) {
                window.clearTimeout(refreshTimer);
                refreshTimer = null;
            }
            if (bootTimer) {
                window.clearTimeout(bootTimer);
                bootTimer = null;
            }
            // Batalkan solver lama dan jangan izinkan jawabannya terpakai.
            solveGeneration += 1;
            solving = false;
            solved = false;
            if (answer) answer.value = '';
            clearError();
            setStatus('Memuat ulang CAPTCHA…');
            if (form) lockSubmit();

            window.fetch(CAPTCHA_URL, {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                }
            }).then(function (response) {
                if (!response || !response.ok) {
                    throw new Error('captcha refresh HTTP ' + (response ? response.status : 0));
                }
                return response.json();
            }).then(function (data) {
                refreshing = false;
                if (!data || data.mode === 'turnstile') {
                    // Server beralih ke Turnstile: muat ulang agar widget
                    // Cloudflare dirender ulang oleh halaman.
                    window.location.reload();
                    return;
                }
                if (data.mode !== 'pow' || !data.challenge || !data.token) {
                    throw new Error('captcha refresh payload tidak valid');
                }
                challenge = String(data.challenge);
                difficulty = parseInt(data.difficulty, 10) || 0;
                token = String(data.token);
                box.setAttribute('data-reg-pow-challenge', challenge);
                box.setAttribute('data-reg-pow-difficulty', String(difficulty));
                if (tokenInput) tokenInput.value = token;
                if (answer) answer.value = '';
                if (promptLabel && data.prompt) promptLabel.textContent = data.prompt;
                expiry = decodeExpiry(token) || (Date.now() + DEFAULT_TTL_MS);
                solveGeneration += 1;
                solving = false;
                solved = false;
                bootFailed = false;
                waited = 0;
                scheduleRefresh();
                setStatus(pendingSubmit
                    ? 'Menghitung ulang verifikasi…'
                    : 'CAPTCHA diperbarui. Menghitung verifikasi…');
                boot();
            }).catch(function () {
                refreshing = false;
                pendingSubmit = false;
                pendingSubmitter = null;
                if (answer) answer.value = '';
                clearSubmitMarker();
                unlockSubmit();
                setStatus('Gagal memuat ulang CAPTCHA. Periksa koneksi Anda lalu klik Muat ulang CAPTCHA.');
            });
        };

        var boot = function () {
            if (mode !== 'pow') return;
            if (window.DmiPow) {
                bootFailed = false;
                startSolve();
                return;
            }
            if (bootTimer) return;
            waited += 100;
            if (waited < 10000) {
                bootTimer = window.setTimeout(function () {
                    bootTimer = null;
                    boot();
                }, 100);
            } else {
                bootFailed = true;
                pendingSubmit = false;
                pendingSubmitter = null;
                clearSubmitMarker();
                unlockSubmit();
                setStatus('Gagal memuat penghitung verifikasi. Klik Muat ulang CAPTCHA atau muat ulang halaman.');
            }
        };

        if (refreshButton) {
            refreshButton.addEventListener('click', function () {
                if (mode === 'turnstile') {
                    window.location.reload();
                    return;
                }
                if (refreshing) return;
                clearError();
                clearSubmitMarker();
                refreshChallenge();
            });
        }

        if (mode === 'pow' && form) {
            lockSubmit();
            form.addEventListener('submit', function (event) {
                var expired = isExpired();
                if (solved && !expired) {
                    window.setTimeout(lockSubmit, 0);
                    return;
                }
                if (pendingSubmit) {
                    return;
                }
                if (!expired && answer && answer.value !== '') {
                    solved = true;
                    return;
                }
                event.preventDefault();
                if (!window.DmiPow && bootFailed && !expired) {
                    clearSubmitMarker();
                    unlockSubmit();
                    setStatus('Gagal memuat penghitung verifikasi. Klik Muat ulang CAPTCHA.');
                    return;
                }
                lockSubmit();
                pendingSubmit = true;
                pendingSubmitter = event.submitter || null;
                if (expired) {
                    setStatus('Verifikasi kedaluwarsa. Memuat ulang CAPTCHA…');
                    refreshChallenge();
                    return;
                }
                if (refreshing || !challenge) {
                    setStatus('Memuat ulang CAPTCHA…');
                    refreshChallenge();
                    return;
                }
                setStatus('Menghitung verifikasi…');
                startSolve();
            });
        }

        if (mode === 'pow') {
            if (isExpired()) {
                setStatus('Verifikasi kedaluwarsa. Memuat ulang CAPTCHA…');
                refreshChallenge();
            } else {
                scheduleRefresh();
                boot();
            }
        }
    });
})();
